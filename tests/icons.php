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
echo "Inline SVG icon checks passed.\n";
