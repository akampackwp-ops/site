<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$index = file_get_contents($root . '/index.php');
$css = file_get_contents($root . '/assets/public.css');
$js = file_get_contents($root . '/assets/public.js');
$static = file_get_contents($root . '/static.php');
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
$assert(str_contains($index, '$customMenuRawHtml')
    && str_contains($index, '{{KAVEH_LANGUAGE_SWITCHER}}')
    && str_contains($index, '<div class="hem2-actions">')
    && str_contains($index, '<details class="hem2-language">')
    && str_contains($index, '<div class="hem2-language-menu">')
    && str_contains($index, 'class="hem2-language-option"')
    && str_contains($index, 'FROM mod_multilingual_languages')
    && str_contains($index, 'language.is_public_ready = 1')
    && str_contains($index, 'entry.source_content_id = :source_id')
    && str_contains($index, 'entry.slug AS translated_slug')
    && str_contains($index, 'entry.html_path AS translated_html_path')
    && str_contains($index, '$currentLocale = is_string($documentLanguage ?? null)')
    && str_contains($index, "if (\$currentLocale !== '' && strcasecmp(\$locale, \$currentLocale) === 0)")
    && str_contains($index, 'continue;')
    && !str_contains($index, 'aria-current="true"')
    && str_contains($index, 'foreach ($enabledLanguages as $enabledLanguage)')
    && str_contains($index, "entry.status = 'published'")
    && str_contains($index, 'translated_slug')
    && str_contains($index, '$targetSlug = $isSourceLanguage')
    && str_contains($index, '\'/media/\' . $flagCode . \'.webp\''),
    'the explicit language placeholder renders only ready locales with a published translation slug for this exact source page');
$assert(str_contains($index, '$customMenuHasSwitcherToken && $customMenuHtml !==')
    && str_contains($index, "'{{KAVEH_LANGUAGE_SWITCHER}}'")
    && str_contains($multilingual, 'return $html;'),
    'the language dropdown is inserted only at the explicit placeholder without rewriting authored header HTML');
$sharedEnglishHeader = file_get_contents($root . '/published/en/_shared/header.html');
$assert(is_string($static)
    && str_contains($static, '$switcherSlot = \'<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->\';')
    && str_contains($static, 'str_replace($switcherSlot, $languageSwitcher, $sharedHeader)')
    && is_string($sharedEnglishHeader)
    && str_contains($sharedEnglishHeader, '<details class="hem2-language">')
    && str_contains($sharedEnglishHeader, '<div class="hem2-language-menu"><!--KAVEH_LANGUAGE_SWITCHER_SLOT-->'),
    'page-specific language options are injected into the expandable dropdown shell owned by the shared locale header');
$assert(str_contains($index, '<button class="hem2-language-option" type="button" data-href="')
    && str_contains($index, 'lang="')
    && str_contains(file_get_contents($root . '/assets/public.js'), "option.dataset.href")
    && str_contains(file_get_contents($root . '/assets/public.js'), 'window.location.assign(destination)'),
    'language options retain the authored button markup and navigate to their matching published locale');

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
