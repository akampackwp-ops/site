<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$globalCss = (string) file_get_contents($root . '/assets/style.css');
$pageCss = (string) file_get_contents($root . '/assets/page.css');
$globalJs = (string) file_get_contents($root . '/assets/script.js');
$pageJs = (string) file_get_contents($root . '/assets/page.js');
$index = (string) file_get_contents($root . '/index.php');
$builder = (string) file_get_contents($root . '/admin/assets/builder.js');
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('Theme asset scope test failed: ' . $message);
};
$assert(str_contains($globalCss, 'body') && str_contains($globalCss, '.primary-nav') && !str_contains($globalCss, '.profile-hero-grid') && !str_contains($globalCss, '.certificate-lightbox') && !str_contains($globalCss, '.background-dark'), 'global stylesheet contains site chrome and excludes page section styles');
$assert(str_contains($pageCss, '.profile-hero-grid') && str_contains($pageCss, '.certificate-lightbox') && str_contains($pageCss, '.background-dark') && str_contains($pageCss, '.content-block.text-list'), 'page stylesheet contains page sections and their RTL adjustments');
$assert(str_contains($globalJs, 'const menuToggle') && !str_contains($globalJs, 'const certificateButtons') && !str_contains($globalJs, 'const processSlider'), 'global script keeps site navigation but excludes page-specific interactions');
$assert(str_contains($pageJs, 'const certificateButtons') && str_contains($pageJs, 'const sectionObserver') && str_contains($pageJs, 'Native mobile navigation'), 'page script contains the current certificate, section and mobile navigation interactions');
$themeScript = (string) file_get_contents(dirname($root) . '/theme/script.js');
$assert(str_contains($globalJs, '.faq-list details > summary') && str_contains($pageJs, '.faq-list details > summary')
    && str_contains($themeScript, '.faq-list details > summary'),
    'both FAQ layouts close the previously opened answer on global and page scripts');
$assert(str_contains($index, '$isPageContent') && str_contains($index, '$loadContentRendererCss') && str_contains($index, '$hasBuilderMenuOrFooter') && str_contains($index, '$loadPageAssets') && str_contains($index, 'faq-indicator-instant-1-20261226') && str_contains($index, 'faq-motion-1-20261226'), 'public rendering scopes page CSS and JS by content type and conditionally loads renderer CSS');
$assetGateStart = strpos($index, '$hasBuilderMenuOrFooter =');
$assetGateEnd = strpos($index, '$pageTitle =', $assetGateStart === false ? 0 : $assetGateStart);
$assetGate = $assetGateStart !== false && $assetGateEnd !== false ? substr($index, $assetGateStart, $assetGateEnd - $assetGateStart) : '';
$assert(str_contains($assetGate, '$loadPageAssets = $isPageContent || $hasBuilderMenuOrFooter;')
    && str_contains($assetGate, '$loadContentRendererCss = $loadPageAssets || $hasStructuredSections;'),
    'public asset gate loads page assets for pages or builder-authored chrome, while renderer CSS also covers structured content');
$assert(str_contains($index, '<?php if ($loadPageAssets): ?><link rel="stylesheet"')
    && str_contains($index, '<?php if ($loadPageAssets): ?><script')
    && str_contains($index, '<?php if ($loadContentRendererCss): ?><link rel="stylesheet"'),
    'public page stylesheet and script share the same conditional gate and renderer CSS has its own narrower gate');
$assert(!str_contains($assetGate, "\$item['content_type'] === 'article'")
    && str_contains($index, "\$isPageContent = is_array(\$item) && (\$item['content_type'] ?? '') === 'page';")
    && str_contains($assetGate, '$loadPageAssets = $isPageContent || $hasBuilderMenuOrFooter;'),
    'ordinary article routes do not independently enable page-only theme assets');
$assert(str_contains($builder, "page.css?v=page-sections-2"), 'shared page, menu and footer builder preview loads page-only section styles');
echo 'Theme asset scope tests passed: ' . $assertions . " assertions\n";
