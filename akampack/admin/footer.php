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
$footerAppearanceReady = cms_settings_repository_navigation_appearance_ready($pdo);
$settingsLoad = $pdo->query('SELECT footer_html FROM site_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
if (is_array($settingsLoad)) {
    $footerHtml = is_string($settingsLoad['footer_html'] ?? null) ? $settingsLoad['footer_html'] : '';
}
$footerSourceHtml = trim($footerHtml) !== '' ? $footerHtml : '<div></div>';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('footer_builder_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        if ($isAjax) cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }

    $posted = $_POST['footer_html'] ?? null;
    if (!is_string($posted) || strlen($posted) > 524288) {
        $error = 'کد فوتر باید متن HTML معتبر و حداکثر ۵۱۲ کیلوبایت باشد.';
    } else {
        $footerHtml = $posted;
        try {
            $clean = cms_content_render_sanitize_html($posted, true);
            if (strlen($clean) > 524288) {
                $error = 'حجم HTML فوتر از حد مجاز بیشتر است.';
            } else {
                $pdo->beginTransaction();
                if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'menus.manage')) {
                    throw new RuntimeException('Footer permission was revoked.');
                }
                cms_media_repository_lock_content_references($pdo, ['next_source' => ['footer_html' => $clean]]);
                if ($footerAppearanceReady) {
                    $save = $pdo->prepare(
                        "INSERT INTO site_settings (id, site_name, site_tagline, language, timezone, footer_html, footer_template_key, footer_menu_slug, updated_by)
                         VALUES (1, :site_name, '', 'fa', 'UTC', :footer_html, 'minimal', NULL, :updated_by)
                         ON DUPLICATE KEY UPDATE footer_html = VALUES(footer_html), footer_menu_slug = NULL, updated_by = VALUES(updated_by)"
                    );
                } else {
                    $save = $pdo->prepare(
                        "INSERT INTO site_settings (id, site_name, site_tagline, language, timezone, footer_html, updated_by)
                         VALUES (1, :site_name, '', 'fa', 'UTC', :footer_html, :updated_by)
                         ON DUPLICATE KEY UPDATE footer_html = VALUES(footer_html), updated_by = VALUES(updated_by)"
                    );
                }
                $save->execute(['site_name' => $initialSiteName, 'footer_html' => $clean, 'updated_by' => (int) $actor['id']]);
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
            }
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'HTML فوتر شامل ساختار یا ویژگی غیرمجاز است؛ کد را بررسی کنید.';
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('CMS footer save failed: ' . $exception->getCode());
            $error = 'ذخیره فوتر انجام نشد؛ دوباره تلاش کنید.';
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
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=4-20261223')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js?v=2-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/footer-save.js?v=footer-ajax-1-20261223')) ?>" defer></script>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/editor-workspace.css?v=workspace-9-20261223')) ?>">
</head>
<body class="page-editor footer-builder-page">
<header class="page-workbar editor-workbar">
<div class="page-intro"><div class="page-intro-copy"><h1>ویرایش فوتر</h1></div></div>
<div class="page-workbar-tools">
<div class="page-workbar-actions"><a class="page-tool-icon" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>" aria-label="بازگشت" title="بازگشت">←</a><button type="submit" form="footer-form" class="primary page-publish" data-save-indicator>بروزرسانی</button></div>

</div>
</header>
<main class="footer-workspace">

<?php if ($error !== ''): ?><p class="footer-message error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>

<form id="footer-form" method="post">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">

<label class="footer-html-label" for="footer-html-source">کد HTML فوتر</label>
<textarea id="footer-html-source" name="footer_html" class="footer-html-source" dir="ltr" spellcheck="false" autocapitalize="off"><?= cms_escape($footerSourceHtml) ?></textarea>
</form>
</main>
</body>
</html>
