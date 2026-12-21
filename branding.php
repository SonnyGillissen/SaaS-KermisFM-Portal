<?php
declare(strict_types=1);
defined('KFP_APP') || exit;

function validate_logo_url(string $url): void {
    $parts = parse_url($url);
    if (strlen($url) > 2000 || !$parts || !filter_var($url, FILTER_VALIDATE_URL) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\x7f]/', $url)) {
        throw new RuntimeException('Enter an HTTPS logo image URL without embedded credentials.');
    }
}

function store_logo_upload(array $file): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Logo upload failed. Choose an image up to 2 MB and check the server upload limits.');
    }
    $temporary = $file['tmp_name'] ?? '';
    if (!is_string($temporary) || !is_uploaded_file($temporary)) throw new RuntimeException('Invalid logo upload.');
    $size = filesize($temporary);
    if ($size === false || $size === 0 || $size > 2 * 1024 * 1024) throw new RuntimeException('Choose a logo image up to 2 MB.');
    $image = getimagesize($temporary);
    $extensions = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
    if (!$image || !isset($extensions[$image[2]]) || $image[0] > 4096 || $image[1] > 4096) {
        throw new RuntimeException('Choose a PNG, JPEG, GIF or WebP logo up to 4096 by 4096 pixels. SVG uploads are not supported.');
    }
    $directory = __DIR__ . '/uploads';
    if (!is_dir($directory) && !mkdir($directory, 0755) && !is_dir($directory)) throw new RuntimeException('Unable to create the logo upload directory. Check server permissions.');
    $path = 'uploads/logo-' . bin2hex(random_bytes(16)) . '.' . $extensions[$image[2]];
    if (!move_uploaded_file($temporary, __DIR__ . '/' . $path)) throw new RuntimeException('Unable to store the logo. Check upload directory permissions.');
    return $path;
}

function remove_logo_upload(string $path): void {
    if (preg_match('/^uploads\/logo-[a-f0-9]{32}\.(png|jpg|gif|webp)$/D', $path) && is_file(__DIR__ . '/' . $path)) {
        if (!unlink(__DIR__ . '/' . $path)) error_log('Unable to remove unused uploaded logo: ' . $path);
    }
}
