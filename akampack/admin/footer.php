<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/ui.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/content_renderer.php';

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
$footerHtml = '';
$load = $pdo->query('SELECT footer_html FROM site_settings WHERE id = 1')->fetchColumn();
if (is_string($load)) $footerHtml = $load;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('footer_builder_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $posted = $_POST['footer_html'] ?? null;
    if (!is_string($posted) || strlen($posted) > 524288) {
        $error = 'کد فوتر باید متن HTML معتبر و حداکثر ۵۱۲ کیلوبایت باشد.';
    } else {
        $footerHtml = $posted;
        try {
            $clean = cms_content_render_sanitize_html($posted);
            if (strlen($clean) > 524288) {
                $error = 'حجم HTML فوتر از حد مجاز بیشتر است.';
            } else {
                try {
                    $pdo->beginTransaction();
                    if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'menus.manage')) {
                        throw new RuntimeException('Footer permission was revoked.');
                    }
                    $save = $pdo->prepare(
                        "INSERT INTO site_settings (id, site_name, site_tagline, language, timezone, footer_html, updated_by)
                         VALUES (1, :site_name, '', 'fa', 'UTC', :footer_html, :updated_by)
                         ON DUPLICATE KEY UPDATE footer_html = VALUES(footer_html), updated_by = VALUES(updated_by)"
                    );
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
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ویرایش فوتر</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/visual-editor-base.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/footer-builder.css')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/visual-preview.js?v=shared-preview-10')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/footer-builder.js?v=shared-preview-3')) ?>" defer></script>
</head>
<body class="footer-builder-page">
<header class="footer-topbar">
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">نمای کلی</a>

<button type="submit" form="footer-form" class="save-footer">ذخیره فوتر</button>
</header>
<main class="footer-workspace">
<div class="footer-intro"><div><p>بخش مشترک سایت</p><h1>سازنده فوتر</h1><span>ساختار فوتر را در حالت دیداری ویرایش کنید یا HTML دلخواه را مستقیماً وارد کنید.</span></div><div class="footer-mode" role="group" aria-label="حالت ویرایش"><button type="button" data-mode="visual" aria-pressed="true">دیداری</button><button type="button" data-mode="code" aria-pressed="false">کد HTML</button></div></div>
<?php if ($error !== ''): ?><p class="footer-message error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="footer-message success" role="status"><?= cms_escape($success) ?></p><?php endif; ?>
<form id="footer-form" method="post">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<textarea name="footer_html" id="footer-html" maxlength="524288" spellcheck="false" dir="ltr"><?= cms_escape($footerHtml) ?></textarea>
<section class="footer-visual"><iframe title="پیش‌نمایش دیداری فوتر" referrerpolicy="no-referrer" sandbox="allow-same-origin" data-footer-preview data-theme-base="<?= cms_escape(cms_theme_base_url()) ?>" data-theme-style="<?= cms_escape(cms_asset_url('/assets/style.css')) ?>" data-theme-rtl="<?= cms_escape(cms_asset_url('/assets/rtl.css')) ?>" data-theme-public="<?= cms_escape(cms_asset_url('/assets/public.css')) ?>"></iframe></section>
</form>
</main>
</body>
</html>
