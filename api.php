<?php
declare(strict_types=1);
defined('KFP_APP') || exit;

function api_https_url(string $url): void {
    $parts = parse_url($url);
    if (!$parts || !filter_var($url, FILTER_VALIDATE_URL) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f]/', $url)) {
        throw new RuntimeException('API endpoints must be HTTPS URLs without embedded credentials or fragments.');
    }
}

const API_PUSH_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];
const API_PUSH_TOPICS = ['general' => 'Algemeen', 'wekdienst' => 'Wekdienst'];

function api_validate_push(string $method, string $messagePath, string $titlePath, string $idPath = 'id'): void {
    if (!in_array($method, API_PUSH_METHODS, true)) {
        throw new RuntimeException('Select a valid push HTTP method.');
    }
    $paths = [$messagePath, $titlePath, $idPath];
    foreach ($paths as $index => $path) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/D', $path) || strlen($path) > 200) {
            throw new RuntimeException('Enter JSON field paths of up to 200 characters, such as notification.message and notification.title.');
        }
        foreach (array_slice($paths, 0, $index) as $otherPath) {
            if ($path === $otherPath || str_starts_with($path, $otherPath . '.') || str_starts_with($otherPath, $path . '.')) {
                throw new RuntimeException('Title, message and ID JSON field paths must not overlap.');
            }
        }
    }
}

function api_push_payload(string $message, string $title, string $messagePath, string $titlePath, string $id = '', string $idPath = 'id'): array {
    if (trim($message) === '' || strlen($message) > 4000) throw new RuntimeException('Enter a message of up to 4000 bytes.');
    if (trim($title) === '' || strlen($title) > 200) throw new RuntimeException('Enter a title of up to 200 bytes.');
    if (strlen($id) > 200) throw new RuntimeException('Enter an ID of up to 200 bytes.');
    $payload = [];
    $fields = [[$messagePath, $message], [$titlePath, $title]];
    if (trim($id) !== '') $fields[] = [$idPath, $id];
    foreach ($fields as [$path, $value]) {
        $field = &$payload;
        foreach (explode('.', $path) as $key) $field = &$field[$key];
        $field = $value;
        unset($field);
    }
    return $payload;
}

function api_push_url(string $url, string $topic): string {
    api_https_url($url);
    if (!array_key_exists($topic, API_PUSH_TOPICS)) throw new RuntimeException('Select a valid push topic.');
    [$endpoint, $query] = array_pad(explode('?', $url, 2), 2, '');
    $parameters = array_filter(explode('&', $query), static fn(string $parameter): bool => $parameter !== '' && urldecode(explode('=', $parameter, 2)[0]) !== 'topic');
    $parameters[] = 'topic=' . rawurlencode($topic);
    return $endpoint . '?' . implode('&', $parameters);
}

function api_auth_settings(PDO $portal): array {
    $config = [];
    foreach (['api_auth_type', 'api_key_header', 'api_key', 'api_token', 'oauth_token_url', 'oauth_client_id', 'oauth_client_secret', 'oauth_scope', 'oauth_method'] as $name) {
        $config[$name] = setting($portal, $name);
    }
    // Missing authentication settings retain the original authorization behavior.
    $config['api_auth_type'] = $config['api_auth_type'] ?: 'bearer';
    $config['api_key_header'] = $config['api_key_header'] ?: 'X-API-Key';
    $config['oauth_method'] = $config['oauth_method'] ?: 'body';
    return $config;
}

function api_validate_auth(array $config): void {
    if (!in_array($config['api_auth_type'], ['none', 'bearer', 'api_key', 'oauth'], true) || !in_array($config['oauth_method'], ['body', 'basic'], true)) {
        throw new RuntimeException('Select a valid API authentication mode and OAuth credential placement.');
    }
    foreach (['api_key', 'api_token'] as $field) {
        if (preg_match('/[\x00-\x1f\x7f]/', $config[$field])) throw new RuntimeException('API credentials cannot contain control characters.');
    }
    if ($config['api_auth_type'] === 'api_key') {
        $header = $config['api_key_header'];
        if (!preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/D", $header) || strlen($header) > 100 || in_array(strtolower($header), ['host', 'content-type', 'content-length', 'accept', 'connection', 'transfer-encoding', 'expect', 'trailer', 'te', 'upgrade', 'proxy-authorization', 'proxy-connection'], true)) {
            throw new RuntimeException('Enter a valid authentication header name, not a reserved transport or content header.');
        }
        if (trim($config['api_key']) === '') throw new RuntimeException('Enter an API key.');
    }
    if ($config['api_auth_type'] === 'oauth') {
        api_https_url($config['oauth_token_url']);
        if ($config['oauth_client_id'] === '' || $config['oauth_client_secret'] === '') throw new RuntimeException('Enter the OAuth client ID and client secret.');
    }
}

function api_auth_headers(array $config): array {
    api_validate_auth($config);
    if ($config['api_auth_type'] === 'api_key') return [$config['api_key_header'] . ': ' . $config['api_key']];
    if ($config['api_auth_type'] === 'bearer') return $config['api_token'] !== '' ? ['Authorization: Bearer ' . $config['api_token']] : [];
    if ($config['api_auth_type'] !== 'oauth') return [];

    $fields = ['grant_type' => 'client_credentials', 'scope' => $config['oauth_scope']];
    $headers = ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'];
    if ($config['oauth_method'] === 'basic') {
        // OAuth client passwords use form encoding before HTTP Basic encoding (RFC 6749).
        $headers[] = 'Authorization: Basic ' . base64_encode(urlencode($config['oauth_client_id']) . ':' . urlencode($config['oauth_client_secret']));
    } else {
        $fields['client_id'] = $config['oauth_client_id'];
        $fields['client_secret'] = $config['oauth_client_secret'];
    }
    $response = '';
    $curl = curl_init($config['oauth_token_url']);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields, '', '&', PHP_QUERY_RFC1738),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$response): int {
            if (strlen($response) + strlen($data) > 65536) return 0;
            $response .= $data;
            return strlen($data);
        },
    ]);
    $result = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($curl);
    curl_close($curl);
    if ($result === false || $status < 200 || $status >= 300) {
        error_log('OAuth token request failed: cURL error ' . $curlError . ', HTTP status ' . $status);
        throw new RuntimeException('OAuth token request failed. Check the authentication settings and server logs.');
    }
    $token = json_decode($response, true);
    if (!is_array($token) || !is_string($token['access_token'] ?? null) || !preg_match('/^[A-Za-z0-9._~+\/-]+=*$/D', $token['access_token']) || !is_string($token['token_type'] ?? null) || strcasecmp($token['token_type'], 'Bearer') !== 0) {
        throw new RuntimeException('The OAuth response must contain access_token and token_type set to Bearer.');
    }
    return ['Authorization: Bearer ' . $token['access_token']];
}
