<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$assets = $root . '/akampack/assets';
$typography = file_get_contents($assets . '/typography.css');
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Shared asset test failed: ' . $message);
    }
};

$assert(is_string($typography) && substr_count($typography, 'font-family:DanaFaNum;') === 10, 'shared typography declares all ten Persian Dana font weights alongside Latin subsets');
foreach (['style.css', 'rtl.css', 'typography.css', 'page.css', 'script.js', 'page.js'] as $asset) {
    $assert(is_file($assets . '/' . $asset), 'shared public asset exists: ' . $asset);
}

$fontFiles = glob($assets . '/fonts/*.woff2') ?: [];
$themeFontFiles = glob($root . '/theme/fonts/*.woff2') ?: [];
$assert(count($fontFiles) === 10 && count($themeFontFiles) === 10, 'all ten Dana font files are present in both locations');
foreach ($themeFontFiles as $themeFont) {
    $name = basename($themeFont);
    $sharedFont = $assets . '/fonts/' . $name;
    $assert(is_file($sharedFont) && hash_file('sha256', $themeFont) === hash_file('sha256', $sharedFont), 'font file is identical in shared assets: ' . $name);
}

foreach (['home.html', 'product.html', 'elem.html'] as $page) {
    $html = file_get_contents($root . '/theme/' . $page);
    $assert(is_string($html)
        && str_contains($html, '../akampack/assets/style.css?v=')
        && str_contains($html, '../akampack/assets/rtl.css?v=')
        && str_contains($html, '../akampack/assets/typography.css?v=')
        && str_contains($html, '../akampack/assets/script.js?v=')
        && str_contains($html, '../akampack/assets/page.css?v=')
        && str_contains($html, '../akampack/assets/page.js?v='), 'active theme page loads the shared global, RTL, typography and page assets: ' . $page);
}

echo 'Shared asset tests passed (' . $assertions . " assertions).\\n";
