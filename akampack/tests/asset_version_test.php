<?php
declare(strict_types=1);

define('CMS_BASE_PATH', '/akampack');
require_once dirname(__DIR__) . '/app/assets.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Asset version test failed: ' . $message);
    }
};

$assert(cms_asset_url('/admin/assets/admin.css') === '/akampack/admin/assets/admin.css?v=' . CMS_VERSION, 'CSS URL uses central release version');
$assert(cms_asset_url('/admin/assets/builder.js') === '/akampack/admin/assets/builder.js?v=' . CMS_VERSION, 'JavaScript URL uses central release version');
$assert(cms_asset_url('/admin/assets/media.js?v=old-token') === '/akampack/admin/assets/media.js?v=' . CMS_VERSION, 'legacy per-file version is replaced');
$assert(cms_asset_url('/assets/site.css?theme=dark') === '/akampack/assets/site.css?theme=dark&v=' . CMS_VERSION, 'other query parameters are preserved');
$rejected = false;
try {
    cms_asset_url('https://example.com/unsafe.js');
} catch (InvalidArgumentException) {
    $rejected = true;
}
$assert($rejected, 'external asset URLs are rejected');


$versionedHtml = cms_asset_version_html(
    '<link rel="stylesheet" href="assets/public.css"><script src="../akampack/assets/public.js?v=old"></script>'
);
$assert(str_contains($versionedHtml, 'href="assets/public.css?v=' . CMS_VERSION . '"'), 'generated HTML CSS uses the central release version');
$assert(str_contains($versionedHtml, 'src="../akampack/assets/public.js?v=' . CMS_VERSION . '"'), 'generated HTML JavaScript replaces its old version');
$assert(!str_contains($versionedHtml, 'v=old'), 'generated HTML does not retain per-file versions');

echo 'Asset version tests passed (' . $checks . " assertions).\n";
