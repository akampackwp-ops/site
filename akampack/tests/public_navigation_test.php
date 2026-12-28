<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$index = file_get_contents($root . '/index.php');
$css = file_get_contents($root . '/assets/public.css');
$js = file_get_contents($root . '/assets/public.js');
$multilingual = file_get_contents($root . '/modules/multilingual/translation_service.php');
$contentRenderer = file_get_contents($root . '/app/content_renderer.php');
$menuRepository = file_get_contents($root . '/app/menu_repository.php');
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Public navigation contract failed: ' . $message);
    }
};

$assert(is_string($index) && str_contains($index, 'use (&$renderMenuItems, $escape, $basePath)'), 'nested menu renderer captures the installation base path');
$assert(str_contains($index, 'aria-controls="public-navigation"') && str_contains($index, 'aria-expanded="false"'), 'mobile menu control exposes its controlled navigation state');
$assert(str_contains($index, 'id="public-navigation"'), 'navigation has the stable control target');
$assert(str_contains($index, 'if ($customMenuHtml !== \'\')') && str_contains($index, '<?= $customMenuHtml ?>') && str_contains($index, 'if ($customFooterHtml !== \'\')') && str_contains($index, '<?= $customFooterHtml ?>') && str_contains($index, 'cms_content_render_sanitize_html'), 'public pages render sanitized custom menu and footer markup');
$assert(str_contains($multilingual, '$customMenuHtml !== \'\' ? $customMenuHtml') && str_contains($multilingual, '$customFooterHtml !== \'\''), 'multilingual shared output renders custom menu and footer markup');
$assert(str_contains($multilingual, "'link_type'] ?? 'static'") && str_contains($multilingual, '$urlPrefix'), 'dynamic menu destinations follow translated page routes');
$assert(str_contains($menuRepository, "CONCAT('/', p.slug, '/')")
    && str_contains($multilingual, "'link_type'] ?? 'static'")
    && str_contains($multilingual, '$urlPrefix'),
    'source and translated dynamic menu links use canonical root-level page URLs with the active locale prefix');
$assert(str_contains($index, 'assets/public.js'), 'public navigation script is loaded from the same origin');
$assert(str_contains($index, "str_contains(\$customMenuRawHtml, '{{KAVEH_LANGUAGE_SWITCHER}}')")
    && str_contains($index, "str_replace('<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->', \$languageSwitcherHtml, \$customMenuHtml)")
    && str_contains($index, "e.status = 'published'")
    && !str_contains($index, 'e.equivalence_verified = 1')
    && str_contains($index, 'class="public-language-switcher"'),
    'custom authored navigation shows every published locale link, including published entries awaiting equivalence verification');
$assert(str_contains($multilingual, 'public-language-control')
    && str_contains($multilingual, '<summary')
    && str_contains($multilingual, 'public-language-dropdown')
    && str_contains($multilingual, 'انتخاب')
    && str_contains($index, 'cms_multilingual_custom_html_ensure_switcher_slot($customMenuHtml)'),
    'the authored website-language button becomes an accessible dropdown and the locale list is moved out of the primary navigation');
$assert(str_contains($css, '.public-language-control:not([open])>.public-language-dropdown')
    && str_contains($css, '.public-language-control[open]>.public-language-dropdown')
    && str_contains($css, '.public-language-dropdown .public-language-switcher'),
    'the language dropdown is hidden until opened and its locale links remain readable and keyboard accessible');

$assert(str_contains($index, 'menu-overlay') && str_contains($index, 'menu-sticky') && str_contains($index, 'class="public-nav"') && !str_contains($index, 'nav-template-'), 'public header renders authored HTML with overlay or sticky positioning only');
$assert(str_contains($index, "if (\$customFooterHtml !== '')") && str_contains($index, '<?= $customFooterHtml ?>') && str_contains($index, 'public-footer-nav') && str_contains($index, '$footerMenuCustomHtml') && !str_contains($index, 'footer-template-'), 'public footer renders authored footer HTML and the selected authored menu without invented presets');
$assert(str_contains($multilingual, 'menu-overlay') && str_contains($multilingual, 'menu-sticky') && str_contains($multilingual, 'class="public-nav"') && !str_contains($multilingual, 'nav-template-'), 'translated shared headers preserve authored menu HTML and positioning settings');
$sharedChromeStart = strpos($multilingual, 'function cms_multilingual_build_shared_chrome');
$menuFetchAt = is_int($sharedChromeStart) ? strpos($multilingual, '$menu = null;', $sharedChromeStart) : false;
$menuClassAt = is_int($sharedChromeStart) ? strpos($multilingual, '$menuDisplayClass =', $sharedChromeStart) : false;
$menuHeaderAt = is_int($sharedChromeStart) ? strpos($multilingual, '$header =', $sharedChromeStart) : false;
$assert(is_int($menuFetchAt) && is_int($menuClassAt) && is_int($menuHeaderAt) && $menuFetchAt < $menuClassAt && $menuClassAt < $menuHeaderAt, 'multilingual overlay/sticky classes are derived only after the selected menu has been loaded');

$menuLookupStart = strpos($menuRepository, 'function cms_menu_repository_find_published_by_slug');
$menuLookupEnd = strpos($menuRepository, 'function cms_menu_repository_list_published');
$menuLookup = is_int($menuLookupStart) && is_int($menuLookupEnd) ? substr($menuRepository, $menuLookupStart, $menuLookupEnd - $menuLookupStart) : '';
$assert(str_contains($menuLookup, '$menu = cms_menu_repository_normalize_appearance($menu);'), 'published menu lookup normalizes conflicting persisted appearance flags before public rendering');
$assert(str_contains($menuRepository, 'function cms_menu_repository_normalize_appearance(array $menu): array'), 'appearance normalization is centralized in the menu repository for standard and multilingual output');

$assert(str_contains($multilingual, 'class="public-footer"') && str_contains($multilingual, 'public-footer-nav') && str_contains($multilingual, '$footerMenuCustomHtml') && !str_contains($multilingual, 'footer-template-'), 'translated shared footers preserve authored footer and menu HTML');
$sharedBuilderStart = strpos($multilingual, 'function cms_multilingual_shared_chrome_uses_builder');
$sharedBuilderEnd = strpos($multilingual, 'function cms_multilingual_build_document', $sharedBuilderStart === false ? 0 : $sharedBuilderStart);
$sharedBuilderCode = $sharedBuilderStart !== false && $sharedBuilderEnd !== false
    ? substr($multilingual, $sharedBuilderStart, $sharedBuilderEnd - $sharedBuilderStart)
    : '';
$assert(str_contains($sharedBuilderCode, 'cms_content_render_html_has_builder_marker($candidate)')
    && !str_contains($sharedBuilderCode, 'new DOMDocument(')
    && str_contains($contentRenderer, 'function cms_content_render_html_has_builder_marker(string $source): bool')
    && str_contains($contentRenderer, "getElementsByTagName('div')")
    && str_contains($contentRenderer, "getAttribute('data-cms-builder') === '1'")
    && str_contains($contentRenderer, '$element->parentNode !== $root')
    && str_contains($contentRenderer, "getAttribute('id') === 'cms-builder-detection-root'")
    && str_contains($contentRenderer, 'LIBXML_NONET')
    && !str_contains($contentRenderer, "str_contains(\$source, 'data-cms-builder')"),
    'shared chrome uses the common DOM parser and recognizes only a real builder wrapper attribute');
$assert(str_contains($index, 'cms_content_render_html_has_builder_marker($customMenuHtml)')
    && str_contains($index, 'cms_content_render_html_has_builder_marker($customFooterHtml)')
    && str_contains($index, 'cms_content_render_html_has_builder_marker($footerMenuCustomHtml)')
    && !str_contains($index, "str_contains(\$customMenuHtml, 'data-cms-builder')"),
    'public asset gate parses all custom chrome HTML instead of searching marker substrings');
$footerRenderStart = strpos($multilingual, '$renderFooterItems = static function');
$footerRenderEnd = strpos($multilingual, '$footer .= \'</footer>\';', $footerRenderStart === false ? 0 : $footerRenderStart);
$footerRenderCode = $footerRenderStart !== false && $footerRenderEnd !== false
    ? substr($multilingual, $footerRenderStart, $footerRenderEnd - $footerRenderStart)
    : '';
$assert(str_contains($footerRenderCode, 'cms_multilingual_shared_value($pdo, $locale, $key')
    && str_contains($footerRenderCode, "'menu:' . (string) \$footerMenu['slug'] . ':item:'"),
    'fallback footer menu item labels resolve translations using the selected footer menu stable key');
$assert(str_contains($multilingual, '$footerMenuCustomHtml =') && str_contains($multilingual, 'cms_content_render_sanitize_html($footerMenu[\'custom_html\'], true)')
    && str_contains($multilingual, 'if ($customFooterHtml === \'\')')
    && str_contains($multilingual, 'if ($footerMenuCustomHtml !== \'\')'),
    'custom footer HTML remains authored, sanitized and rendered ahead of generated menu markup');
$assert(str_contains($css, '.public-site.menu-overlay .public-header{position:absolute') && str_contains($css, '.public-site.menu-sticky .public-header{position:sticky'), 'overlay navigation sits over content while sticky navigation follows scrolling');
$assert(str_contains($index, 'target="_blank" rel="noopener noreferrer"'), 'external new-tab links retain safe relationship attributes');
$assert(is_string($css) && str_contains($css, '.js .public-nav{display:none'), 'mobile navigation collapses only after JavaScript enhancement is active');
$assert(str_contains($css, '.public-header.menu-open .public-nav'), 'mobile navigation visibility is controlled by header state');
$assert(str_contains($css, ':focus-visible'), 'navigation retains visible keyboard focus');
$assert(str_contains($css, 'li:focus-within>ul'), 'desktop submenus are keyboard reachable');
$assert(is_string($js) && str_contains($js, "event.key === 'Escape'"), 'Escape closes the mobile menu');
$assert(str_contains($js, "toggle.setAttribute('aria-expanded', String(open))"), 'expanded state is synchronized with the control');
$assert(str_contains($js, 'window.innerWidth > 760'), 'desktop breakpoint resets mobile menu state');
echo 'Public navigation contract tests passed: ' . $assertions . " assertions\n";
