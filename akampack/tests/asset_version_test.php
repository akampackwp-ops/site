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

$assert(cms_public_html_rebase_legacy_paths('<a href="/akampack/about">x</a><img src="/akampack/media/a.webp">', '') === '<a href="/about">x</a><img src="/media/a.webp">', 'legacy public URLs are rebased for a root installation without changing HTML structure');
$assert(cms_public_html_rebase_legacy_paths('<a href="/akampack/about">x</a><img src="/akampack/media/a.webp">', '/cms') === '<a href="/cms/about">x</a><img src="/cms/media/a.webp">', 'legacy public URLs are rebased for a nested installation');
$assert(cms_public_html_rebase_legacy_paths('<a href="https://example.com/akampack/about">x</a><a href="#contact">c</a>', '') === '<a href="https://example.com/akampack/about">x</a><a href="#contact">c</a>', 'external URLs and fragments are not rewritten');
$previewPaths = '<a href="/akampack/about">about</a><img src="/akampack/media/a.webp"><video poster="/akampack/media/poster.webp" data-video-src="/akampack/media/movie.mp4"><source src="/akampack/media/movie.mp4"></video><div data-src="/akampack/media/lazy.webp" style="background-image:url(\'/akampack/media/bg.webp\')"></div>';
$assert(cms_public_html_rebase_legacy_paths($previewPaths, '') === '<a href="/about">about</a><img src="/media/a.webp"><video poster="/media/poster.webp" data-video-src="/media/movie.mp4"><source src="/media/movie.mp4"></video><div data-src="/media/lazy.webp" style="background-image:url(\'/media/bg.webp\')"></div>', 'all supported media and CSS URL attributes are rebased for root installs');
$featuredImageScript = file_get_contents(dirname(__DIR__) . '/admin/assets/featured-image.js');
$assert(is_string($featuredImageScript)
    && str_contains($featuredImageScript, 'const canonicalMediaUrl=item=>')
    && str_contains($featuredImageScript, 'field.dataset.cmsBase')
    && str_contains($featuredImageScript, 'canonicalMediaUrl(item)||validMediaUrl(item.url)'),
    'featured image controls render legacy IDs with the current installation base');
$builderScript = file_get_contents(dirname(__DIR__) . '/admin/assets/builder.js');
$assert(is_string($builderScript)
    && str_contains($builderScript, 'const rebasePreviewMarkup=raw=>')
    && str_contains($builderScript, 'const previewBody=rebasePreviewMarkup(body)')
    && str_contains($builderScript, 'body:previewBody')
    && str_contains($builderScript, 'const featuredMediaUrl=id=>')
    && str_contains($builderScript, 'url:featuredMediaUrl(item.id)'),
    'the visual page-builder iframe rebases saved legacy paths without modifying source JSON');
$previewEndpoint = file_get_contents(dirname(__DIR__) . '/admin/content-preview.php');
$assert(is_string($previewEndpoint)
    && substr_count($previewEndpoint, 'cms_public_html_rebase_legacy_paths(') === 3,
    'private full-page and fragment previews rebase legacy paths');
$assert(cms_asset_url('/admin/assets/admin.css') === '/akampack/admin/assets/admin.css?v=' . CMS_VERSION, 'CSS URL uses central release version');
$assert(cms_asset_url('/admin/assets/builder.js') === '/akampack/admin/assets/builder.js?v=' . CMS_VERSION, 'JavaScript URL uses central release version');
$assert(cms_asset_url('/admin/assets/media.js?v=old-token') === '/akampack/admin/assets/media.js?v=old-token', 'explicit per-file cache version is preserved');
$assert(cms_asset_url('/assets/site.css?theme=dark') === '/akampack/assets/site.css?theme=dark&v=' . CMS_VERSION, 'other query parameters are preserved');
$rejected = false;
try {
    cms_asset_url('https://example.com/unsafe.js');
} catch (InvalidArgumentException) {
    $rejected = true;
}
$assert($rejected, 'external asset URLs are rejected');



$adminPhpFiles = glob(dirname(__DIR__) . '/admin/*.php') ?: [];
foreach ($adminPhpFiles as $adminPhpFile) {
    $source = file_get_contents($adminPhpFile);
    $assert(is_string($source)
        && preg_match("~CMS_BASE_PATH\\s*\\.\\s*['\"][^'\"]+\\.(?:css|js)~i", $source) !== 1,
        'admin asset references use the central helper: ' . basename($adminPhpFile));
}
$cssFiles = array_merge(
    glob(dirname(__DIR__) . '/admin/assets/*.css') ?: [],
    glob(dirname(__DIR__) . '/assets/*.css') ?: []
);
foreach ($cssFiles as $cssFile) {
    $source = file_get_contents($cssFile);
    $assert(is_string($source) && !str_contains($source, '@import'),
        'CSS dependencies are linked explicitly and versioned: ' . basename($cssFile));
}


$syncScript = file_get_contents(dirname(__DIR__) . '/bin/sync-static-assets.php');
$assert(is_string($syncScript)
    && str_contains($syncScript, "['home.html', 'product.html', 'elem.html']")
    && str_contains($syncScript, 'would update to')
    && str_contains($syncScript, 'cms_asset_version_html($current)'),
    'static theme synchronization is allowlisted and requires explicit apply');

$publicCssHash = hash_file('sha256', dirname(__DIR__) . '/assets/public.css');
$publicJsHash = hash_file('sha256', dirname(__DIR__) . '/assets/public.js');
$pageJsHash = hash_file('sha256', dirname(__DIR__) . '/assets/page.js');
$versionedHtml = cms_asset_version_html(
    '<link rel="stylesheet" href="assets/public.css"><script src="../akampack/assets/public.js?v=old"></script>'
    . '<script src="/akampack/assets/page.js?v=stale"></script>'
);
$assert(is_string($publicCssHash) && str_contains($versionedHtml, 'href="/akampack/assets/public.css?v=' . CMS_VERSION . '-' . substr($publicCssHash, 0, 16) . '"'), 'generated HTML CSS uses its content hash');
$assert(is_string($publicJsHash) && str_contains($versionedHtml, 'src="/akampack/assets/public.js?v=' . CMS_VERSION . '-' . substr($publicJsHash, 0, 16) . '"'), 'relative generated JavaScript uses its content hash');
$assert(is_string($pageJsHash) && str_contains($versionedHtml, 'src="/akampack/assets/page.js?v=' . CMS_VERSION . '-' . substr($pageJsHash, 0, 16) . '"'), 'root-relative published JavaScript uses its content hash');
$assert(!str_contains($versionedHtml, 'v=old') && !str_contains($versionedHtml, 'v=stale'), 'generated HTML does not retain stale per-file versions');

echo 'Asset version tests passed (' . $checks . " assertions).\n";
