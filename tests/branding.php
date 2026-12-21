<?php
declare(strict_types=1);
define('KFP_APP', true);
require_once __DIR__ . '/../branding.php';

foreach (['https://example.com/logo.png', 'https://example.com/logo.svg?v=2', 'https://example.com:8443/brand.webp'] as $url) {
    validate_logo_url($url);
}
foreach (['', 'http://example.com/logo.png', '//example.com/logo.png', 'javascript:alert(1)', 'data:image/png;base64,abc', 'https://user:password@example.com/logo.png', "https://example.com/logo\n.png", 'https://example.com/' . str_repeat('x', 2000)] as $url) {
    try {
        validate_logo_url($url);
    } catch (RuntimeException $e) {
        continue;
    }
    throw new RuntimeException('Invalid logo URL was accepted.');
}
foreach ([
    [],
    ['error' => UPLOAD_ERR_INI_SIZE],
    ['error' => UPLOAD_ERR_PARTIAL],
    ['error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__],
] as $file) {
    try {
        store_logo_upload($file);
    } catch (RuntimeException $e) {
        continue;
    }
    throw new RuntimeException('Invalid logo upload was accepted.');
}
echo "Logo URL and upload validation checks passed.\n";
