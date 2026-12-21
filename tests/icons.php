<?php
declare(strict_types=1);
require_once __DIR__ . '/../bootstrap.php';

ob_start();
layout_start('Icons');
echo '</header><main><button aria-label="Edit">' . icon('edit') . '</button><button aria-label="Delete">' . icon('delete') . '</button>';
layout_end();
$html = ob_get_clean();
$document = new DOMDocument();
libxml_use_internal_errors(true);
$document->loadHTML($html);
libxml_clear_errors();
libxml_use_internal_errors(false);
$xpath = new DOMXPath($document);
if ($xpath->query('//*[local-name()="svg" and @class="icon-sprite"]')->length !== 1) throw new RuntimeException('Expected one inline SVG sprite per page.');
foreach ($xpath->query('//*[local-name()="use"]') as $use) {
    $reference = $use->getAttribute('href');
    if (!str_starts_with($reference, '#') || !$document->getElementById(substr($reference, 1))) {
        throw new RuntimeException('An icon does not resolve to an embedded symbol.');
    }
}
preg_match_all('/icon\([\'"]([a-z]+)[\'"]\)/', file_get_contents(__DIR__ . '/../app.js'), $matches);
foreach ($matches[1] as $name) {
    if (!$document->getElementById($name)) throw new RuntimeException('Missing JavaScript icon symbol: ' . $name);
}
if (str_contains(file_get_contents(__DIR__ . '/../app.js'), 'icons.svg#')) throw new RuntimeException('JavaScript icons still require a separate asset request.');
$portal = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$portal->exec('CREATE TABLE kfp_settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
$insert = $portal->prepare('INSERT OR REPLACE INTO kfp_settings VALUES (?, ?)');
foreach (['', 'Other & <Station>'] as $brandTitle) {
    foreach ([false, true] as $hideTitle) {
        foreach ([false, true] as $hidePortal) {
            foreach (['default', 'url'] as $source) {
                foreach (['brand_title' => $brandTitle, 'hide_brand_title' => $hideTitle ? '1' : '0', 'hide_portal_label' => $hidePortal ? '1' : '0', 'logo_source' => $source, 'logo_url' => 'https://example.com/logo.png'] as $key => $value) {
                    $insert->execute([$key, $value]);
                }
                ob_start();
                layout_start('Settings');
                echo '</header>';
                $rendered = ob_get_clean();
                $document = new DOMDocument();
                libxml_use_internal_errors(true);
                $document->loadHTML($rendered);
                libxml_clear_errors();
                libxml_use_internal_errors(false);
                $xpath = new DOMXPath($document);
                $name = $brandTitle !== '' ? $brandTitle : 'Kermis FM';
                $header = $xpath->query('//header/strong')->item(0);
                $text = trim($header->textContent);
                $expected = trim(($hideTitle ? '' : $name) . ($hidePortal ? '' : ' PORTAL'));
                if ($text !== $expected) throw new RuntimeException('Incorrect header title/label visibility.');
                if ($document->getElementsByTagName('title')->item(0)->textContent !== 'Settings - ' . $name) throw new RuntimeException('Browser title did not use configured branding.');
                if ($hideTitle && $header->getAttribute('aria-label') !== $name) throw new RuntimeException('Hidden title lost its accessible name.');
                if ($source === 'url') {
                    $image = $xpath->query('//header//img')->item(0);
                    if (!$image || $image->getAttribute('alt') !== ($hideTitle ? $name : '')) throw new RuntimeException('Image branding is not accessible.');
                }
                if ($xpath->query('//header//station')->length) throw new RuntimeException('Custom branding was not escaped.');
            }
        }
    }
}
echo "Inline SVG icon checks passed.\n";
echo "Header title and visibility checks passed.\n";
