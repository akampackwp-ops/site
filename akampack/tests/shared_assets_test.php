<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Shared asset test failed: ' . $message);
    }
};

$versionSource = file_get_contents($root . '/akampack/app/version.php');
if (!is_string($versionSource) || preg_match("/const CMS_VERSION = '([^']+)';/", $versionSource, $versionMatch) !== 1) {
    throw new RuntimeException('Central CMS version is unavailable to the shared asset test.');
}
$cmsVersion = $versionMatch[1];
$themeCssPath = $root . '/theme/style.css';
$sharedCssPath = $root . '/akampack/assets/site.css';
$typographyPath = $root . '/akampack/assets/typography.css';
$themeJsPath = $root . '/theme/script.js';
$sharedJsPath = $root . '/akampack/assets/site.js';
$themeCss = file_get_contents($themeCssPath);
$sharedCss = file_get_contents($sharedCssPath);
$typography = file_get_contents($typographyPath);
$themeJs = file_get_contents($themeJsPath);
$sharedJs = file_get_contents($sharedJsPath);

$assert(is_string($themeCss) && is_string($sharedCss), 'source and shared CSS files exist');
$assert(is_string($typography) && substr_count($typography, '@font-face') === 10, 'shared typography declares all ten Dana font weights');
$stripFontFaces = static fn (string $css): string => implode("\n", array_values(array_filter(
    explode("\n", $css),
    static fn (string $line): bool => !str_starts_with($line, '@font-face{')
        && !str_starts_with($line, '@import url("typography.css");')
)));
$assert($stripFontFaces((string) $themeCss) === $stripFontFaces((string) $sharedCss), 'shared stylesheet retains the theme rules exactly after typography extraction');
$assert(is_string($themeJs) && is_string($sharedJs) && hash('sha256', $themeJs) === hash('sha256', $sharedJs), 'shared JavaScript matches the theme source byte-for-byte');

$fontFiles = glob($root . '/akampack/assets/fonts/*.woff2') ?: [];
$themeFontFiles = glob($root . '/theme/fonts/*.woff2') ?: [];
$assert(count($fontFiles) === 10 && count($themeFontFiles) === 10, 'all ten Dana font files are present in both locations');
foreach ($themeFontFiles as $themeFont) {
    $name = basename($themeFont);
    $sharedFont = $root . '/akampack/assets/fonts/' . $name;
    $assert(is_file($sharedFont) && hash_file('sha256', $themeFont) === hash_file('sha256', $sharedFont), 'font file is identical in shared assets: ' . $name);
}

foreach (['home.html', 'product.html', 'elem.html'] as $page) {
    $html = file_get_contents($root . '/theme/' . $page);
    $assert(is_string($html)
        && str_contains($html, '../akampack/assets/site.css?v=' . $cmsVersion)
        && str_contains($html, '../akampack/assets/rtl.css?v=' . $cmsVersion)
        && str_contains($html, '../akampack/assets/typography.css?v=' . $cmsVersion)
        && str_contains($html, '../akampack/assets/site.js?v=' . $cmsVersion)
        && str_contains($html, '../akampack/assets/site.css?v=' . $cmsVersion)
        && str_contains($html, '../akampack/assets/rtl.css?v=' . $cmsVersion)
        && str_contains($html, '../akampack/assets/typography.css?v=' . $cmsVersion), 'active theme page uses centrally versioned shared CSS and JavaScript: ' . $page);
}

echo 'Shared asset tests passed (' . $assertions . " assertions).\n";
