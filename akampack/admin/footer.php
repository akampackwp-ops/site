<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/ui.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/content_renderer.php';
require_once dirname(__DIR__) . '/app/menu_repository.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('menus.manage');
$pdo = cms_auth_db();
$initialConfig = require dirname(__DIR__) . '/config.php';
$initialSiteName = is_array($initialConfig) && is_string($initialConfig['site_name'] ?? null)
    ? $initialConfig['site_name'] : 'وب‌سایت شما';
$error = '';
$success = '';
$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$footerHtml = '';
$footerTemplate = 'minimal';
$footerMenuSlug = '';
$footerMenus = cms_menu_repository_list_published($pdo);
$footerAppearanceReady = cms_settings_repository_navigation_appearance_ready($pdo);
$settingsColumns = $footerAppearanceReady ? 'footer_html, footer_menu_slug' : 'footer_html';
$settingsLoad = $pdo->query('SELECT ' . $settingsColumns . ' FROM site_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
if (is_array($settingsLoad)) {
    $footerHtml = is_string($settingsLoad['footer_html'] ?? null) ? $settingsLoad['footer_html'] : '';
    $footerMenuSlug = $footerAppearanceReady && is_string($settingsLoad['footer_menu_slug'] ?? null) ? $settingsLoad['footer_menu_slug'] : '';
}
$footerMenuPreviewHtml = '';
$footerMenuPreviewBySlug = [];
foreach ($footerMenus as $availableMenu) {
    $available = cms_menu_repository_find_published_by_slug($pdo, (string) $availableMenu['slug']);
    if (!is_array($available)) continue;
    $custom = is_string($available['custom_html'] ?? null) ? trim($available['custom_html']) : '';
    if ($custom !== '') {
        $footerMenuPreviewBySlug[(string) $available['slug']] = cms_content_render_sanitize_html($custom, true);
        continue;
    }
    $html = '<ul>';
    foreach ($available['items'] as $availableItem) {
        if (($availableItem['parent_id'] ?? null) !== null) continue;
        $url = (string) $availableItem['url'];
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) $url = rtrim(CMS_BASE_PATH, '/') . $url;
        $target = ($availableItem['target'] ?? '_self') === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
        $html .= '<li><a href="' . cms_escape($url) . '"' . $target . '>' . cms_escape((string) $availableItem['title']) . '</a></li>';
    }
    $footerMenuPreviewBySlug[(string) $available['slug']] = $html . '</ul>';
}
if ($footerMenuSlug !== '') {
    $previewMenu = cms_menu_repository_find_published_by_slug($pdo, $footerMenuSlug);
    if (is_array($previewMenu)) {
        $footerMenuPreviewHtml = '<nav class="public-footer-nav" aria-label="پیوندهای فوتر"><ul>';
        foreach ($previewMenu['items'] as $previewItem) {
            $url = (string) $previewItem['url'];
            if (str_starts_with($url, '/') && !str_starts_with($url, '//')) $url = rtrim(CMS_BASE_PATH, '/') . $url;
            $target = $previewItem['target'] === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
            $footerMenuPreviewHtml .= '<li><a href="' . cms_escape($url) . '"' . $target . '>' . cms_escape((string) $previewItem['title']) . '</a></li>';
        }
        $footerMenuPreviewHtml .= '</ul></nav>';
    }
}

$footerSourceHtml = trim($footerHtml) !== '' ? $footerHtml : '<div></div>';
$footerSourceText = json_encode(['sections' => [['type' => 'html', 'html' => $footerSourceHtml]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('footer_builder_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        if ($isAjax) cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $posted = $_POST['footer_html'] ?? null;
    $postedTemplate = 'minimal';
    $postedMenu = $_POST['footer_menu_slug'] ?? '';
    if (!is_string($posted) || strlen($posted) > 524288
        || !is_string($postedMenu) || ($postedMenu !== '' && !preg_match('/\\A[a-z][a-z0-9_-]{2,63}\\z/D', $postedMenu))) {
        $error = 'کد فوتر باید متن HTML معتبر و حداکثر ۵۱۲ کیلوبایت باشد.';
        if ($isAjax) cms_admin_json_response(false, $error, 422);
    } else {
        $footerHtml = $posted;
        $footerTemplate = $postedTemplate;
        $footerMenuSlug = $postedMenu;
        if ($footerMenuSlug !== '' && !$footerAppearanceReady) {
            $error = 'برای انتخاب منوی فوتر، ابتدا مهاجرت دیتابیس ۰۱۹ را اجرا کنید.';
        } elseif ($footerMenuSlug !== '' && !in_array($footerMenuSlug, array_column($footerMenus, 'slug'), true)) {
            $error = 'فهرست انتخاب‌شده برای فوتر منتشرشده یا معتبر نیست.';
        }
        try {
            $clean = cms_content_render_sanitize_html($posted, true);
            if ($error !== '') {
                // Submitted values remain visible; persisted settings are unchanged.
            } elseif (strlen($clean) > 524288) {
                $error = 'حجم HTML فوتر از حد مجاز بیشتر است.';
            } else {
                try {
                    $pdo->beginTransaction();
                    if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'menus.manage')) {
                        throw new RuntimeException('Footer permission was revoked.');
                    }
                    cms_media_repository_lock_content_references($pdo, ['next_source' => ['footer_html' => $clean]]);
                    if ($footerAppearanceReady) {
                        $save = $pdo->prepare(
                            "INSERT INTO site_settings (id, site_name, site_tagline, language, timezone, footer_html, footer_template_key, footer_menu_slug, updated_by)
                             VALUES (1, :site_name, '', 'fa', 'UTC', :footer_html, 'minimal', :footer_menu_slug, :updated_by)
                             ON DUPLICATE KEY UPDATE footer_html = VALUES(footer_html), footer_menu_slug = VALUES(footer_menu_slug), updated_by = VALUES(updated_by)"
                        );
                        $save->execute(['site_name' => $initialSiteName, 'footer_html' => $clean, 'footer_menu_slug' => $footerMenuSlug !== '' ? $footerMenuSlug : null, 'updated_by' => (int) $actor['id']]);
                    } else {
                        $save = $pdo->prepare(
                            "INSERT INTO site_settings (id, site_name, site_tagline, language, timezone, footer_html, updated_by)
                             VALUES (1, :site_name, '', 'fa', 'UTC', :footer_html, :updated_by)
                             ON DUPLICATE KEY UPDATE footer_html = VALUES(footer_html), updated_by = VALUES(updated_by)"
                        );
                        $save->execute(['site_name' => $initialSiteName, 'footer_html' => $clean, 'updated_by' => (int) $actor['id']]);
                    }
                    if (function_exists('cms_multilingual_queue_shared_refresh')) {
                        try {
                            cms_multilingual_queue_shared_refresh($pdo);
                        } catch (Throwable $queueException) {
                            error_log('Multilingual footer refresh queue failed.');
                        }
                    }
                    $pdo->commit();
                    $footerHtml = $clean;
                    cms_security_audit_log('footer_html_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                    $success = 'ساختار فوتر ذخیره شد.';
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('CMS footer save failed: ' . $exception->getCode());
                    $error = 'ذخیره فوتر انجام نشد؛ دوباره تلاش کنید.';
                }
            }
        } catch (InvalidArgumentException $exception) {
            $error = 'HTML فوتر شامل ساختار یا ویژگی غیرمجاز است؛ کد را بررسی کنید.';
        }
    }
}
if ($isAjax) {
    if ($error !== '') cms_admin_json_response(false, $error, 422);
    if ($success !== '') cms_admin_json_response(true, 'فوتر ذخیره شد.');
    cms_admin_json_response(false, 'ذخیره فوتر انجام نشد؛ دوباره تلاش کنید.', 500);
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ویرایش فوتر</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/visual-editor-base.css?v=visual-editor-tokens-2-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/page-editor.css?v=save-width-1-20261223')) ?>">

<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/footer-builder.css?v=save-width-2-20261223')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=2-20261223')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/visual-preview.js?v=footer-layout-2-20261221')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/builder.js?v=page-builder-shared-1-20261222')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/footer-builder.js?v=footer-topbar-1-20261222')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js?v=2-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/footer-save.js?v=footer-ajax-1-20261223')) ?>" defer></script>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/builder.css?v=editor-builder-8-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/page-builder-workspace.css?v=page-builder-workspace-1-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/editor-workspace.css?v=workspace-9-20261223')) ?>">
</head>
<body class="page-editor footer-builder-page">
<header class="page-workbar editor-workbar">
<div class="page-intro"><div class="page-intro-copy"><h1>ویرایش فوتر</h1></div><?php if ($footerAppearanceReady): ?><label class="footer-menu-select">منوی فوتر<select name="footer_menu_slug" form="footer-form"><option value="">بدون منو</option><?php foreach ($footerMenus as $menu): ?><option value="<?= cms_escape((string) $menu['slug']) ?>" data-preview-html="<?= cms_escape($footerMenuPreviewBySlug[(string) $menu['slug']] ?? '') ?>"<?= $footerMenuSlug === $menu['slug'] ? ' selected' : '' ?>><?= cms_escape((string) $menu['name']) ?></option><?php endforeach; ?></select></label><?php endif; ?></div>
<div class="page-workbar-tools">
<div class="page-workbar-actions"><a class="page-tool-icon" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>" aria-label="بازگشت" title="بازگشت">←</a><button type="submit" form="footer-form" class="primary page-publish" data-save-indicator>بروزرسانی</button></div>
<div class="page-mode" role="group" aria-label="حالت ویرایش"><button type="button" data-mode-visual aria-pressed="true">دیداری</button><button type="button" data-mode-code aria-pressed="false">کد HTML</button></div>
</div>
</header>
<main class="footer-workspace">

<?php if ($error !== ''): ?><p class="footer-message error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($success !== '' && !$isAjax): ?><p class="footer-message success" role="status"><?= cms_escape($success) ?></p><?php endif; ?>
<form id="footer-form" method="post">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">

<textarea name="footer_html" data-footer-html hidden><?= cms_escape($footerSourceHtml) ?></textarea>
<input type="hidden" name="source_json" value="<?= cms_escape($footerSourceText) ?>" disabled>
<div class="builder" data-content-builder data-builder-raw-html data-preview-tail="<?= cms_escape($footerMenuPreviewHtml !== '' ? '<div class="public-footer-nav">' . $footerMenuPreviewHtml . '</div>' : '') ?>" data-preview-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-preview.php') ?>" data-media-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/media-picker.php') ?>" data-section-library-url="<?= cms_escape(CMS_BASE_PATH . '/admin/section-library.php') ?>" data-icon-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/icon-picker.php') ?>" data-theme-base="<?= cms_escape(cms_theme_base_url()) ?>" data-cms-base="<?= cms_escape(CMS_BASE_PATH) ?>" data-cms-version="<?= cms_escape(CMS_VERSION) ?>" aria-label="صفحه‌ساز فوتر">
<label class="builder-html-label" hidden><textarea data-html-source class="builder-html-source" dir="ltr" spellcheck="false" autocapitalize="off" aria-label="ویرایش کد HTML فوتر"><?= cms_escape($footerSourceHtml) ?></textarea></label>
<div class="builder-unified-preview" data-unified-preview-container><iframe data-unified-preview-frame title="پیش‌نمایش یکپارچه فوتر" referrerpolicy="no-referrer" sandbox="allow-same-origin" scrolling="no"></iframe></div>
</div>
</form>
</main>
</body>
</html>
