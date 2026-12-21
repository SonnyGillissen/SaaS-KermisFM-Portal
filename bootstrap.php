<?php
declare(strict_types=1);

ob_start();
ini_set('display_errors', '0');
session_set_cookie_params(['httponly' => true, 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'samesite' => 'Lax']);
session_start();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; img-src 'self' https:; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

const PERMISSIONS = [
    'streams.view' => 'View streams',
    'streams.manage' => 'Manage streams',
    'streams.live' => 'Set streams live/offline',
    'channels.view' => 'View channels',
    'channels.manage' => 'Manage channels',
    'days.view' => 'View days',
    'days.manage' => 'Manage days',
    'messages.view' => 'View messages',
    'messages.redact' => 'Redact messages',
    'messages.delete' => 'Delete messages',
    'parking.view' => 'View parking',
    'parking.manage' => 'Set parking status',
    'push.send' => 'Send push notifications',
];

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function icon(string $name): string {
    return '<svg class="icon" aria-hidden="true" focusable="false"><use href="#' . h($name) . '"></use></svg>';
}
function icon_sprite(): string {
    $sprite = file_get_contents(__DIR__ . '/icons.svg');
    if ($sprite === false) throw new RuntimeException('Unable to load the portal SVG icons.');
    return str_replace('<svg ', '<svg class="icon-sprite" aria-hidden="true" focusable="false" ', $sprite);
}
function db(array $config): PDO {
    $host = $config['host'] ?? '';
    $name = $config['name'] ?? '';
    $port = (int)($config['port'] ?? 3306);
    if ($host === '' || $name === '' || strpbrk($host . $name, ";\r\n") !== false || $port < 1 || $port > 65535) {
        throw new RuntimeException('Invalid database connection settings.');
    }
    return new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $config['user'] ?? '', $config['password'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);
}
function csrf(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">';
}
function check_csrf(): void {
    if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid request token.');
    }
}
function redirect(string $page = ''): void {
    header('Location: index.php' . ($page !== '' ? '?page=' . rawurlencode($page) : ''));
    exit;
}
function flash(string $message): void {
    $_SESSION['flash'] = $message;
}
function setting(PDO $db, string $key): string {
    $stmt = $db->prepare('SELECT value FROM kfp_settings WHERE name = ?');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? '' : (string)$value;
}
function save_setting(PDO $db, string $key, string $value): void {
    $stmt = $db->prepare('INSERT INTO kfp_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
    $stmt->execute([$key, $value]);
}
function allowed(array $user, string $permission): bool {
    return (int)$user['is_admin'] === 1 || in_array($permission, json_decode($user['permissions'], true) ?: [], true);
}
function require_permission(array $user, string $permission): void {
    if (!allowed($user, $permission)) {
        http_response_code(403);
        exit('Permission denied.');
    }
}
function id_list($value): array {
    if (!is_array($value) || count($value) > 500) {
        throw new RuntimeException('Select up to 500 records.');
    }
    $ids = [];
    foreach ($value as $id) {
        if (!is_scalar($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$id)) {
            throw new RuntimeException('Invalid record selection.');
        }
        $ids[] = (int)$id;
    }
    if (!$ids) {
        throw new RuntimeException('Select at least one record.');
    }
    return array_values(array_unique($ids));
}
function placeholders(array $values): string {
    return implode(',', array_fill(0, count($values), '?'));
}
function input(string $name): string {
    return trim(is_string($_POST[$name] ?? null) ? $_POST[$name] : '');
}
function layout_start(string $title): void {
    global $portal;
    $logo = icon('wheel');
    $brandTitle = 'Kermis FM';
    $hideTitle = false;
    $hidePortal = false;
    if (isset($portal) && $portal instanceof PDO) {
        $savedTitle = setting($portal, 'brand_title');
        if ($savedTitle !== '') $brandTitle = $savedTitle;
        $hideTitle = setting($portal, 'hide_brand_title') === '1';
        $hidePortal = setting($portal, 'hide_portal_label') === '1';
        $source = setting($portal, 'logo_source');
        $image = $source === 'url' ? setting($portal, 'logo_url') : ($source === 'upload' ? setting($portal, 'logo_upload') : '');
        if ($image !== '') $logo = '<img class="header-logo" src="' . h($image) . '" alt="' . ($hideTitle ? h($brandTitle) : '') . '">';
    }
    $accessibleTitle = $hideTitle ? ' aria-label="' . h($brandTitle) . '"' : '';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($title) . ' - ' . h($brandTitle) . '</title><link rel="stylesheet" href="style.css"><script src="app.js" defer></script></head><body>' . icon_sprite() . '<header><strong' . $accessibleTitle . '>' . $logo . ($hideTitle ? '' : ' ' . h($brandTitle)) . ($hidePortal ? '' : ' <small>PORTAL</small>') . '</strong>';
}
function layout_end(): void {
    echo '</main></body></html>';
}
