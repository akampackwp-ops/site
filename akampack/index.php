<?php
declare(strict_types=1);

if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: SAMEORIGIN');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; img-src 'self' https: data:; media-src 'self' https:; style-src 'self' 'unsafe-inline'; font-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
header('Cache-Control: public, max-age=0, must-revalidate');
header('Content-Type: text/html; charset=utf-8');

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
try {
    // Bootstrap and asset helpers must be inside the diagnostic boundary too:
    // failures while loading them otherwise bypass the public 503 error log.
    require_once __DIR__ . '/app/bootstrap.php';
    require_once __DIR__ . '/app/assets.php';

    if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
        http_response_code(503);
        echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>راه‌اندازی سایت</title><body><main><h1>راه‌اندازی سایت کامل نشده است</h1><p>برای ادامه، راهنمای نصب سامانه را دنبال کنید.</p></main></body></html>';
        exit;
    }

    require_once __DIR__ . '/app/module_manager.php';
    cms_modules_public_boot();

    require_once __DIR__ . '/app/auth.php';
    require_once __DIR__ . '/app/authorization.php';
    $publicAdminUser = cms_current_user();
    $showPublicAdminTools = is_array($publicAdminUser)
        && cms_user_has_permission((int) $publicAdminUser['id'], 'content.manage');

    require_once __DIR__ . '/app/content_json.php';
    require_once __DIR__ . '/app/content_repository.php';
    require_once __DIR__ . '/app/content_renderer.php';
    require_once __DIR__ . '/app/settings_repository.php';
    require_once __DIR__ . '/app/seo.php';
    require_once __DIR__ . '/app/redirects.php';
    $redirectResponse = cms_redirect_dispatch_request();
    if (is_array($redirectResponse)) {
        header('Location: ' . $redirectResponse['location'], true, $redirectResponse['status']);
        exit;
    }
    require_once __DIR__ . '/app/menu_repository.php';
    require_once __DIR__ . '/app/media_repository.php';

    $pdo = cms_db($config);
    $settings = cms_settings_repository_get($pdo);
    $faviconItem = null;
    $faviconUrl = '';
    if (is_string($settings['favicon_media_public_id'] ?? null) && $settings['favicon_media_public_id'] !== '') {
        try {
            $faviconItem = cms_media_repository_find($pdo, $settings['favicon_media_public_id']);
            if (is_array($faviconItem) && in_array((string) ($faviconItem['mime_type'] ?? ''), ['image/png', 'image/jpeg', 'image/webp'], true)) $faviconUrl = cms_media_public_url($faviconItem);
        } catch (Throwable $faviconException) { error_log('Public favicon could not be resolved: ' . get_class($faviconException)); }
    }
    try {
        $seoSettings = cms_seo_settings_get();
    } catch (Throwable $seoException) {
        error_log('SEO settings unavailable on public request: ' . get_class($seoException));
        $seoSettings = cms_seo_settings_defaults();
    }
    $language = ($settings['language'] ?? 'fa') === 'en' ? 'en' : 'fa';
    $direction = $language === 'fa' ? 'rtl' : 'ltr';
    $siteName = is_string($settings['site_name'] ?? null) ? $settings['site_name'] : 'وب‌سایت شما';
    if (($settings['updated_at'] ?? null) === null && is_string($config['site_name'] ?? null)) {
        $siteName = $config['site_name'];
    }
    $tagline = is_string($settings['site_tagline'] ?? null) ? $settings['site_tagline'] : '';
    $primaryMenuSlug = is_string($settings['primary_menu_slug'] ?? null)
        ? $settings['primary_menu_slug']
        : (($settings['updated_at'] ?? null) === null ? 'primary' : '');
    $primaryMenu = $primaryMenuSlug !== ''
        ? cms_menu_repository_find_published_by_slug($pdo, $primaryMenuSlug)
        : null;
    $customMenuRawHtml = is_array($primaryMenu) && is_string($primaryMenu['custom_html'] ?? null)
        ? $primaryMenu['custom_html'] : '';
    $customMenuHasSwitcherToken = str_contains($customMenuRawHtml, '{{KAVEH_LANGUAGE_SWITCHER}}');
    $customMenuHtml = trim($customMenuRawHtml) !== ''
        ? cms_public_html_rebase_legacy_paths(cms_content_render_sanitize_html($customMenuRawHtml, true)) : '';
    if ($customMenuHasSwitcherToken) {
        $customMenuHtml = str_contains($customMenuHtml, '{{KAVEH_LANGUAGE_SWITCHER}}')
            ? str_replace('{{KAVEH_LANGUAGE_SWITCHER}}', '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->', $customMenuHtml)
            : $customMenuHtml . '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->';
    }
    $customFooterHtml = is_string($settings['footer_html'] ?? null) && trim($settings['footer_html']) !== ''
        ? cms_public_html_rebase_legacy_paths(cms_content_render_sanitize_html($settings['footer_html'], true)) : '';
    $footerMenuSlug = is_string($settings['footer_menu_slug'] ?? null) ? $settings['footer_menu_slug'] : '';
    $footerMenu = $footerMenuSlug !== '' ? cms_menu_repository_find_published_by_slug($pdo, $footerMenuSlug) : null;
$footerMenuCustomHtml = is_array($footerMenu) && is_string($footerMenu['custom_html'] ?? null) && trim($footerMenu['custom_html']) !== '' ? cms_public_html_rebase_legacy_paths(cms_content_render_sanitize_html($footerMenu['custom_html'], true)) : '';
    $menuDisplayClass = is_array($primaryMenu) && !empty($primaryMenu['overlay_enabled']) ? ' menu-overlay' : (is_array($primaryMenu) && !empty($primaryMenu['sticky_enabled']) ? ' menu-sticky' : '');
    // Use the canonical installation URL prefix; SCRIPT_NAME may describe the rewritten dispatcher.
    $basePath = defined('CMS_BASE_PATH')
        ? rtrim((string) CMS_BASE_PATH, '/')
        : rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/');

    // Publish the actual active locale on the document so browser validation
    // and assistive technology use the translated page's language.
    $documentLanguage = $language;
    try {
        if (function_exists('cms_multilingual_content_url_path')) {
            $requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            if (is_string($requestPath)) {
                $relativePath = $requestPath;
                if ($basePath !== '' && str_starts_with($relativePath, $basePath . '/')) {
                    $relativePath = substr($relativePath, strlen($basePath) + 1);
                } else {
                    $relativePath = ltrim($relativePath, '/');
                }
                $firstSegment = explode('/', trim($relativePath, '/'))[0] ?? '';
                $localeRows = $pdo->query(
                    "SELECT locale, url_prefix, is_source
                     FROM mod_multilingual_languages
                     WHERE is_enabled = 1"
                )->fetchAll(PDO::FETCH_ASSOC);
                $sourceLocale = '';
                foreach ($localeRows as $localeRow) {
                    $candidateLocale = is_string($localeRow['locale'] ?? null) ? trim($localeRow['locale']) : '';
                    $candidatePrefix = is_string($localeRow['url_prefix'] ?? null) ? trim($localeRow['url_prefix'], '/') : '';
                    if ($candidateLocale === '' || preg_match('/\\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\\z/iD', $candidateLocale) !== 1) continue;
                    if ((int) ($localeRow['is_source'] ?? 0) === 1) $sourceLocale = $candidateLocale;
                    if ($candidatePrefix !== '' && hash_equals($candidatePrefix, $firstSegment)) {
                        $documentLanguage = $candidateLocale;
                        break;
                    }
                }
                if ($firstSegment === '' && $sourceLocale !== '') $documentLanguage = $sourceLocale;
            }
        }
    } catch (Throwable $localeException) {
        error_log('Public document locale could not be resolved: ' . get_class($localeException));
    }
    $documentLanguage = preg_match('/\\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\\z/iD', $documentLanguage) === 1
        ? $documentLanguage : $language;
    $documentLanguageBase = strtolower(substr($documentLanguage, 0, 2));
    $direction = in_array($documentLanguageBase, ['fa', 'ar', 'ur', 'he'], true) ? 'rtl' : 'ltr';
    $pageSlug = $_GET['page'] ?? null;
    $articleSlug = $_GET['article'] ?? null;
    if (($pageSlug !== null && !is_string($pageSlug))
        || ($articleSlug !== null && !is_string($articleSlug))
        || ($pageSlug !== null && $articleSlug !== null)) {
        http_response_code(400);
        exit('مسیر درخواست معتبر نیست.');
    }

    $item = null;
    if (is_string($pageSlug) || is_string($articleSlug)) {
        $type = is_string($pageSlug) ? 'page' : 'article';
        $slug = is_string($pageSlug) ? $pageSlug : $articleSlug;
        if (!cms_content_slug_is_valid($slug)) {
            http_response_code(404);
            header('X-Robots-Tag: noindex, nofollow', true);
        } else {
            $item = cms_content_repository_find_published_by_slug($pdo, $type, $slug);
        }
        if ($item === null) {
            http_response_code(404);
            header('X-Robots-Tag: noindex, nofollow', true);
        }
    }

    // Resolve the configured domain homepage only for the bare root request.
    // Explicit page/article URLs always take precedence over this site setting.
    if (!is_array($item) && $pageSlug === null && $articleSlug === null
        && !empty($settings['homepage_page_id'])) {
        $homepageQuery = $pdo->prepare(
            "SELECT slug FROM content_items
             WHERE id = :id AND content_type = 'page' AND status = 'published'
             LIMIT 1"
        );
        $homepageQuery->execute(['id' => (int) $settings['homepage_page_id']]);
        $homepageSlug = $homepageQuery->fetchColumn();
        if (is_string($homepageSlug) && $homepageSlug !== '') {
            $item = cms_content_repository_find_published_by_slug($pdo, 'page', $homepageSlug);
        }
    }

    $pageBuilderHasSwitcherToken = false;
    $languageSwitcherHtml = '';
    if (is_array($item)) {
        $pageBuilderSections = $item['source_document']['content']['sections'] ?? [];
        if (is_array($pageBuilderSections)) {
            foreach ($pageBuilderSections as $pageBuilderSection) {
                if (is_array($pageBuilderSection)
                    && ($pageBuilderSection['type'] ?? '') === 'html'
                    && is_string($pageBuilderSection['html'] ?? null)
                    && str_contains($pageBuilderSection['html'], '{{KAVEH_LANGUAGE_SWITCHER}}')) {
                    $pageBuilderHasSwitcherToken = true;
                    break;
                }
            }
        }
    }

    // The authored header controls placement; only an explicit placeholder renders the picker.
    if ($customMenuHasSwitcherToken && $customMenuHtml !== '') {
        $customMenuHtml = str_replace(
            '{{KAVEH_LANGUAGE_SWITCHER}}',
            '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->',
            $customMenuHtml
        );
    }
    if ($customMenuHtml !== '') {
        // Keep generated locale links inside the authored "Select Website Language" control.
        $customMenuHtml = function_exists('cms_multilingual_custom_html_ensure_switcher_slot')
            ? cms_multilingual_custom_html_ensure_switcher_slot($customMenuHtml)
            : (str_contains($customMenuHtml, '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->')
                ? $customMenuHtml
                : $customMenuHtml . '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->');
    }
    if ($customMenuHtml !== '' || $pageBuilderHasSwitcherToken || is_array($item)) {
        if (function_exists('cms_multilingual_content_url_path') && is_array($item)
            && ($item['status'] ?? '') === 'published' && !empty($item['public_id'])) {
            try {
                $currentLocale = is_string($documentLanguage ?? null) ? trim($documentLanguage) : '';
                $enabledLanguageQuery = $pdo->prepare(
                    "SELECT language.locale, language.native_name, language.url_prefix,
                            language.is_source, entry.slug AS translated_slug,
                            entry.html_path AS translated_html_path
                     FROM mod_multilingual_languages language
                     LEFT JOIN mod_multilingual_entries entry
                       ON entry.locale = language.locale
                      AND entry.source_content_id = :source_id
                      AND entry.status = 'published'
                      AND entry.slug IS NOT NULL AND entry.slug <> ''
                      AND entry.html_path IS NOT NULL AND entry.html_path <> ''
                     WHERE language.is_source = 1
                        OR (language.is_enabled = 1 AND language.is_public_ready = 1
                            AND entry.source_content_id IS NOT NULL)
                     ORDER BY language.is_source DESC, language.native_name"
                );
                $enabledLanguageQuery->execute(['source_id' => (string) $item['public_id']]);
                $enabledLanguages = $enabledLanguageQuery->fetchAll(PDO::FETCH_ASSOC);
                $languageOptions = [];
                $isSelectedHomepage = !empty($settings['homepage_page_id'])
                    && (int) $settings['homepage_page_id'] === (int) ($item['id'] ?? 0);
                foreach ($enabledLanguages as $enabledLanguage) {
                    $locale = (string) ($enabledLanguage['locale'] ?? '');
                    if ($currentLocale !== '' && strcasecmp($locale, $currentLocale) === 0) {
                        continue;
                    }
                    $prefix = (string) ($enabledLanguage['url_prefix'] ?? '');
                    $isSourceLanguage = (int) ($enabledLanguage['is_source'] ?? 0) === 1;
                    $targetSlug = $isSourceLanguage
                        ? (string) $item['slug']
                        : (string) ($enabledLanguage['translated_slug'] ?? '');
                    if ($targetSlug === '') {
                        continue;
                    }
                    $targetPath = $isSourceLanguage && $isSelectedHomepage
                        ? rtrim($basePath, '/') . '/'
                        : rtrim($basePath, '/') . '/' . cms_multilingual_content_url_path(
                            $isSourceLanguage ? '' : $prefix,
                            (string) $item['content_type'],
                            $targetSlug
                        );
                    $localeCode = strtolower(substr($locale, 0, 2));
                    $flagCode = in_array($localeCode, ['fa', 'en', 'ar'], true) ? $localeCode : '';
                    $flag = $flagCode !== ''
                        ? '<img src="' . $escape(rtrim($basePath, '/') . '/media/' . $flagCode . '.webp')
                            . '" alt="" loading="lazy">'
                        : '';
                    $languageOptions[] = '<button class="hem2-language-option" type="button" data-href="'
                        . $escape($targetPath) . '" lang="' . $escape($locale) . '">'
                        . $flag . $escape((string) ($enabledLanguage['native_name'] ?? $locale)) . '</button>';
                }
                if ($languageOptions !== []) {
                    $languageSwitcherHtml = '<div class="hem2-actions">'
                        . '<details class="hem2-language">'
                        . '<summary class="button outline">انتخاب زبان سایت<b>↗</b></summary>'
                        . '<div class="hem2-language-menu">' . implode('', $languageOptions) . '</div>'
                        . '</details></div>';
                }
            } catch (Throwable $languageSwitcherException) {
                error_log('Public language switcher render failed: ' . $languageSwitcherException->getMessage());
            }
        }
        $customMenuHtml = str_replace('<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->', $languageSwitcherHtml, $customMenuHtml);
        if ($pageBuilderHasSwitcherToken && is_array($item)
            && is_array($item['source_document']['content']['sections'] ?? null)) {
            foreach ($item['source_document']['content']['sections'] as $sectionIndex => $pageBuilderSection) {
                if (is_array($pageBuilderSection)
                    && ($pageBuilderSection['type'] ?? '') === 'html'
                    && is_string($pageBuilderSection['html'] ?? null)
                    && str_contains($pageBuilderSection['html'], '{{KAVEH_LANGUAGE_SWITCHER}}')) {
                    $item['source_document']['content']['sections'][$sectionIndex]['html'] = str_replace(
                        '{{KAVEH_LANGUAGE_SWITCHER}}',
                        $customMenuHtml === '' ? $languageSwitcherHtml : '',
                        $pageBuilderSection['html']
                    );
                }
            }
        }
    }
    $isPageContent = is_array($item) && ($item['content_type'] ?? '') === 'page';
    $hasStructuredSections = false;
    $sourceDocument = is_array($item['source_document'] ?? null) ? $item['source_document'] : [];
    $documentContent = is_array($sourceDocument['content'] ?? null) ? $sourceDocument['content'] : [];
    $sections = is_array($documentContent['sections'] ?? null) ? $documentContent['sections'] : [];
    foreach ($sections as $section) {
        if (is_array($section) && ($section['type'] ?? '') !== 'html') {
            $hasStructuredSections = true;
            break;
        }
    }
    $builderHtml = $customMenuHtml . $customFooterHtml . $footerMenuCustomHtml;
    $hasBuilderMenuOrFooter = preg_match('/<div\\b[^>]*\\bdata-cms-builder\\s*=\\s*(["\\x27])1\\1/i', $builderHtml) === 1
        || cms_content_render_html_has_builder_marker($customMenuHtml)
        || cms_content_render_html_has_builder_marker($customFooterHtml)
        || cms_content_render_html_has_builder_marker($footerMenuCustomHtml);
    $loadPageAssets = $isPageContent || $hasBuilderMenuOrFooter;
    $loadContentRendererCss = $loadPageAssets || $hasStructuredSections;

    $pageTitle = is_array($item)
        ? ((string) (($item['seo_title'] ?? '') !== '' ? $item['seo_title'] : cms_seo_title((string) $item['title'], $siteName, $seoSettings)))
        : $siteName;
    $socialType = is_array($item) && $item['content_type'] === 'article' ? 'article' : 'website';
    $contactEmail = is_string($settings['contact_email'] ?? null) ? $settings['contact_email'] : '';
    $contactPhone = is_string($settings['contact_phone'] ?? null) ? $settings['contact_phone'] : '';
    $phoneLink = preg_replace('/[^+0-9]/', '', $contactPhone) ?: '';
    $description = is_array($item) && is_string($item['seo_description'] ?? null)
        && $item['seo_description'] !== ''
        ? $item['seo_description']
        : ((string) ($seoSettings['default_description'] ?? '') !== '' ? (string) $seoSettings['default_description'] : $tagline);
    $canonicalType = is_array($item) ? (string) ($item['content_type'] ?? 'home') : 'home';
    $canonicalSlug = is_array($item) ? (string) ($item['slug'] ?? '') : '';
    if (is_array($item) && $canonicalType === 'page'
        && !empty($settings['homepage_page_id'])
        && (int) ($item['id'] ?? 0) === (int) $settings['homepage_page_id']) {
        $canonicalType = 'home';
        $canonicalSlug = '';
    }
    $canonicalUrl = cms_seo_canonical_url($seoSettings, $canonicalType, $canonicalSlug);
    $ogImageUrl = '';
    $featuredImage = $sourceDocument['featured_image'] ?? null;
    if (is_array($item) && is_array($featuredImage) && is_string($featuredImage['id'] ?? null)
        && $featuredImage['id'] !== '' && $canonicalUrl !== '') {
        try {
            $mediaItem = cms_media_repository_find($pdo, $featuredImage['id']);
            if (is_array($mediaItem)
                && in_array((string) ($mediaItem['mime_type'] ?? ''), ['image/jpeg', 'image/png', 'image/webp'], true)) {
                $mediaPath = cms_media_public_url($mediaItem);
                $canonicalParts = parse_url($canonicalUrl);
                $mediaPathOnly = parse_url($mediaPath, PHP_URL_PATH);
                if (is_array($canonicalParts)
                    && in_array(strtolower((string) ($canonicalParts['scheme'] ?? '')), ['http', 'https'], true)
                    && is_string($canonicalParts['host'] ?? null)
                    && is_string($mediaPathOnly) && str_starts_with($mediaPathOnly, '/')
                    && !str_starts_with($mediaPathOnly, '//')
                    && cms_content_render_image_url_is_valid($mediaPathOnly)) {
                    $origin = strtolower((string) $canonicalParts['scheme']) . '://' . $canonicalParts['host']
                        . (isset($canonicalParts['port']) ? ':' . (int) $canonicalParts['port'] : '');
                    $ogImageUrl = $origin . $mediaPathOnly;
                }
            }
        } catch (Throwable $imageException) {
            error_log('Public social image unavailable: ' . get_class($imageException));
        }
    }
    $twitterCard = $ogImageUrl !== '' ? 'summary_large_image' : 'summary';
    $robotsDirective = cms_seo_robots_directive($seoSettings);
    if (!is_array($item) && ($pageSlug !== null || $articleSlug !== null)) {
        $robotsDirective = 'noindex,nofollow';
    }
    if ($robotsDirective === 'noindex,nofollow') {
        header('X-Robots-Tag: noindex, nofollow', true);
    }
    $rendered = is_array($item)
        ? cms_content_render_document($item['source_document']['content'])
        : '';
    $rendered = cms_public_html_rebase_legacy_paths($rendered);

    $published = [];
    if (!is_array($item)) {
        $statement = $pdo->query(
            "SELECT public_id, content_type, slug, title, excerpt, published_at
             FROM content_items WHERE status = 'published'
             ORDER BY published_at DESC, id DESC LIMIT 50"
        );
        $published = $statement->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $exception) {
    // Keep diagnostics server-side and encode them as one JSON log line so
    // exception messages and traces cannot forge additional log entries.
    error_log('Public site request failed: ' . json_encode([
        'type' => get_class($exception),
        'message' => $exception->getMessage(),
        'file' => $exception->getFile(),
        'line' => $exception->getLine(),
        'trace' => $exception->getTraceAsString(),
    ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
    http_response_code(503);
    exit('در حال حاضر نمایش سایت ممکن نیست. لطفاً بعداً دوباره تلاش کنید.');
}
?>
<!doctype html>
<html lang="<?= $escape($documentLanguage) ?>" dir="<?= $direction ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $escape($pageTitle) ?></title>
<?php if ($faviconUrl !== '' && is_array($faviconItem)): ?><link rel="icon" href="<?= $escape($faviconUrl) ?>" type="<?= $escape((string) $faviconItem['mime_type']) ?>"><?php endif; ?>
<?php if ($description !== ''): ?><meta name="description" content="<?= $escape($description) ?>"><?php endif; ?>
<meta name="robots" content="<?= $escape($robotsDirective) ?>">
<?php if ($canonicalUrl !== ''): ?><link rel="canonical" href="<?= $escape($canonicalUrl) ?>"><?php endif; ?>
<meta property="og:site_name" content="<?= $escape($siteName) ?>">
<meta property="og:title" content="<?= $escape($pageTitle) ?>">
<?php if ($canonicalUrl !== ''): ?><meta property="og:url" content="<?= $escape($canonicalUrl) ?>"><?php endif; ?>
<meta property="og:type" content="<?= $socialType ?>">
<?php if ($description !== ''): ?><meta property="og:description" content="<?= $escape($description) ?>"><?php endif; ?>
<?php if ($ogImageUrl !== ''): ?><meta property="og:image" content="<?= $escape($ogImageUrl) ?>"><?php endif; ?>
<meta name="twitter:card" content="<?= $escape($twitterCard) ?>">
<?php if ($ogImageUrl !== ''): ?><meta name="twitter:image" content="<?= $escape($ogImageUrl) ?>"><?php endif; ?>
<link rel="stylesheet" href="<?= $escape(cms_asset_url('/assets/style.css?v=dana-fa-num-digits-20261230')) ?>">
<link rel="stylesheet" href="<?= $escape(cms_asset_url('/assets/rtl.css')) ?>">
<?php if ($loadPageAssets): ?><link rel="stylesheet" href="<?= $escape(cms_asset_url('/assets/page.css?v=portrait-hero-top-bottom-plus6-20261228')) ?>"><?php endif; ?>
<?php if ($loadContentRendererCss): ?><link rel="stylesheet" href="<?= $escape(cms_asset_url('/assets/content-renderer.css?v=video-3')) ?>"><?php endif; ?>
<link rel="stylesheet" href="<?= $escape(cms_asset_url('/assets/public.css?v=menu-template-1')) ?>">

</head>
<body class="public-site<?= $escape($menuDisplayClass) ?>">
<?php if ($showPublicAdminTools): ?>
<details class="public-admin-tools" dir="rtl">
  <summary aria-label="ابزارهای مدیریت" title="ابزارهای مدیریت"><span aria-hidden="true"></span></summary>
  <div class="public-admin-tools-menu">
    <a href="<?= $escape(CMS_BASE_PATH . '/admin/') ?>">داشبورد</a>
    <?php if (is_array($item)): ?>
    <a href="<?= $escape(CMS_BASE_PATH . '/admin/' . ($item['content_type'] === 'article' ? 'article-edit.php' : 'page-edit.php') . '?id=' . rawurlencode((string) $item['public_id'])) ?>">ویرایش صفحه</a>
    <?php endif; ?>
  </div>
</details>
<?php endif; ?>
<?php if ($customMenuHtml !== ''): ?>
<?= $customMenuHtml ?>
<?php else: ?>
<header class="public-header">
  <a class="public-brand" href="<?= $escape($basePath . '/') ?>"><?= $escape($siteName) ?></a>
  <?php if (is_array($primaryMenu) && $primaryMenu['items'] !== []): ?>
  <?php
    $menuItemsByParent = [];
    foreach ($primaryMenu['items'] as $menuItem) {
        $parentKey = $menuItem['parent_id'] === null ? 'root' : (string) $menuItem['parent_id'];
        $menuItemsByParent[$parentKey][] = $menuItem;
    }
    $renderMenuItems = static function (array $items, array $grouped) use (&$renderMenuItems, $escape, $basePath): string {
        $html = '<ul>';
        foreach ($items as $menuItem) {
            $url = (string) $menuItem['url'];
            if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
                $url = $basePath . $url;
            }
            $target = $menuItem['target'] === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
            $html .= '<li><a href="' . $escape($url) . '"' . $target . '>' . $escape((string) $menuItem['title']) . '</a>';
            $children = $grouped[(string) $menuItem['id']] ?? [];
            if ($children !== []) {
                $html .= $renderMenuItems($children, $grouped);
            }
            $html .= '</li>';
        }
        return $html . '</ul>';
    };
    echo '<button class="public-menu-toggle" type="button" aria-controls="public-navigation" aria-expanded="false">فهرست سایت</button>';
    echo '<nav class="public-nav" id="public-navigation" aria-label="ناوبری اصلی">' . $renderMenuItems($menuItemsByParent['root'] ?? [], $menuItemsByParent) . '</nav>';
  ?>
  <?php endif; ?>
  <?php if (!$pageBuilderHasSwitcherToken): ?><?= $languageSwitcherHtml ?><?php endif; ?>
  <?php if ($tagline !== ''): ?><p><?= $escape($tagline) ?></p><?php endif; ?>
</header>
<?php endif; ?>
<main>
<?php if (is_array($item)): ?>
  <article class="public-content"><?= $rendered ?></article>
<?php elseif (isset($pageSlug) || isset($articleSlug)): ?>
  <section class="public-empty"><h1>صفحه پیدا نشد</h1><p>این محتوا وجود ندارد یا هنوز منتشر نشده است.</p><a href="./">بازگشت به صفحه اصلی</a></section>
<?php else: ?>
  <section class="public-intro"><span>وب‌سایت</span><h1><?= $escape($siteName) ?></h1><?php if ($tagline !== ''): ?><p><?= $escape($tagline) ?></p><?php endif; ?></section>
  <section class="public-list" aria-labelledby="published-title">
    <h2 id="published-title">مطالب منتشرشده</h2>
    <?php if ($published === []): ?><p>هنوز محتوای منتشرشده‌ای وجود ندارد.</p><?php else: ?>
    <div class="public-items">
      <?php foreach ($published as $entry): ?>
        <?php $entryType = ($entry['content_type'] ?? '') === 'article' ? 'article' : 'page'; ?>
        <article class="public-item">
          <span><?= $entryType === 'article' ? 'مقاله' : 'برگه' ?></span>
          <h3><a href="<?= $escape($basePath . '/' . ($entryType === 'article' ? 'article/' : '') . rawurlencode((string) $entry['slug']) . '/') ?>"><?= $escape((string) $entry['title']) ?></a></h3>
          <?php if (is_string($entry['excerpt'] ?? null) && $entry['excerpt'] !== ''): ?><p><?= $escape($entry['excerpt']) ?></p><?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>
<?php endif; ?>
</main>

<?php if ($customFooterHtml !== ''): ?><?= $customFooterHtml ?><?php else: ?><span><?= $escape($siteName) ?></span>
<?php if ($contactEmail !== ''): ?><a href="mailto:<?= $escape($contactEmail) ?>"><?= $escape($contactEmail) ?></a><?php endif; ?>
<?php if ($phoneLink !== ''): ?><a href="tel:<?= $escape($phoneLink) ?>"><?= $escape($contactPhone) ?></a><?php endif; ?><?php endif; ?>
<?php if ($footerMenuCustomHtml !== ''): ?><div class="public-footer-nav"><?= $footerMenuCustomHtml ?></div><?php elseif (is_array($footerMenu) && $footerMenu['items'] !== []): ?>
<?php
$footerItemsByParent = [];
foreach ($footerMenu['items'] as $footerItem) {
    $parentKey = $footerItem['parent_id'] === null ? 'root' : (string) $footerItem['parent_id'];
    $footerItemsByParent[$parentKey][] = $footerItem;
}
$renderFooterItems = static function (array $items) use (&$renderFooterItems, $footerItemsByParent, $escape, $basePath): string {
    $html = '<ul>';
    foreach ($items as $footerItem) {
        $footerUrl = (string) $footerItem['url'];
        if (str_starts_with($footerUrl, '/') && !str_starts_with($footerUrl, '//')) $footerUrl = $basePath . $footerUrl;
        $target = $footerItem['target'] === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
        $html .= '<li><a href="' . $escape($footerUrl) . '"' . $target . '>' . $escape((string) $footerItem['title']) . '</a>';
        $children = $footerItemsByParent[(string) $footerItem['id']] ?? [];
        if ($children !== []) $html .= $renderFooterItems($children);
        $html .= '</li>';
    }
    return $html . '</ul>';
};
?>
<nav class="public-footer-nav" aria-label="پیوندهای فوتر"><?= $renderFooterItems($footerItemsByParent['root'] ?? []) ?></nav>
<?php endif; ?>
<script src="<?= $escape(cms_asset_url('/assets/script.js?v=portrait-slider-fix-1-20261228')) ?>" defer></script>
<?php if ($hasBuilderMenuOrFooter && !str_contains($rendered, 'assets/site.js')): ?>
<script src="<?= $escape(cms_asset_url('/assets/site.js')) ?>" defer></script>
<?php endif; ?>
<?php if ($loadPageAssets): ?><script src="<?= $escape(cms_asset_url('/assets/page.js?v=profile-video-popup-slider-sync-2-20261228')) ?>" defer></script><?php endif; ?>
<script src="<?= $escape(cms_asset_url('/assets/public.js?v=contact-form-handler-locale-digits-3-20261228')) ?>" defer></script>
</body>
</html>
