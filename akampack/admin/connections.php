<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/github.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('settings.manage');
$notice = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('github_connection_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    try {
        $action = $_POST['action'] ?? '';
        if ($action === 'save_github') {
            $token = $_POST['github_token'] ?? null;
            if (!is_string($token)) {
                throw new InvalidArgumentException('توکن GitHub معتبر نیست.');
            }
            $result = cms_github_connection_save($token);
            $notice = 'اتصال GitHub با حساب ' . $result['account'] . ' برقرار و در فضای خصوصی ذخیره شد.';
            cms_security_audit_log('github_connection_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'test_github') {
            $result = cms_github_connection_test();
            $notice = 'اتصال GitHub فعال است؛ حساب متصل: ' . $result['login'];
            cms_security_audit_log('github_connection_tested', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'disconnect_github') {
            if (($_POST['confirm_disconnect'] ?? '') !== 'yes') {
                throw new InvalidArgumentException('برای قطع اتصال، تأیید صریح لازم است.');
            }
            cms_github_connection_disconnect();
            $notice = 'توکن مرکزی GitHub از فضای خصوصی این نصب حذف شد.';
            cms_security_audit_log('github_connection_removed', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } else {
            throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
        }
    } catch (InvalidArgumentException | RuntimeException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('CMS GitHub connection operation failed: ' . get_class($exception));
        $error = 'عملیات اتصال GitHub انجام نشد.';
    }
}

$status = ['connected' => false, 'account' => '', 'updated_at' => ''];
try {
    $status = cms_github_connection_status();
} catch (Throwable $exception) {
    error_log('CMS GitHub connection status unavailable: ' . get_class($exception));
    $error = $error !== '' ? $error : 'وضعیت اتصال GitHub قابل خواندن نیست؛ فضای خصوصی را بررسی کنید.';
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>اتصالات سامانه</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/settings.css')) ?>">
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'connections'; $adminTitle = 'اتصالات'; require __DIR__ . '/layout-start.php'; ?>
<main class="settings-page">
<header><div><h1>اتصالات</h1></div></header>
<?php if ($error !== ''): ?><p class="notice error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="notice success" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
<section class="panel settings-form">
<section>
<div class="settings-section-head">
<h2>GitHub</h2>
<p class="hint">وضعیت اتصال: <strong><?= $status['connected'] ? 'متصل' : 'متصل نیست' ?></strong></p>
</div>
<?php if ($status['connected']): ?>
<?php if ($status['account'] !== ''): ?><p>حساب متصل: <strong dir="ltr"><?= cms_escape((string) $status['account']) ?></strong></p><?php endif; ?>
<?php if ($status['updated_at'] !== ''): ?><p class="hint">آخرین تغییر اتصال: <?= cms_escape((string) $status['updated_at']) ?></p><?php endif; ?><?php if ($status['last_checked_at'] !== ''): ?><p class="hint">آخرین بررسی موفق: <?= cms_escape((string) $status['last_checked_at']) ?></p><?php endif; ?>
<form method="post" class="settings-inline-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="test_github">
<button type="submit">بررسی اتصال</button>
</form>
<form method="post" class="settings-inline-form" onsubmit="return confirm('اتصال مرکزی GitHub از این نصب قطع شود؟ ماژول‌ها دیگر به مخزن دسترسی نخواهند داشت.')">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="disconnect_github">
<label class="hint"><input type="checkbox" name="confirm_disconnect" value="yes" required> قطع اتصال GitHub از این نصب را تأیید می‌کنم.</label>
<button type="submit" class="danger-button">قطع اتصال GitHub</button>
</form>
<?php endif; ?>
<form method="post" class="fields">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_github">
<label>توکن دسترسی GitHub
<input type="password" name="github_token" dir="ltr" autocomplete="new-password" spellcheck="false" maxlength="4096" required placeholder="<?= $status['connected'] ? 'برای جایگزینی اتصال، توکن جدید را وارد کنید' : 'توکن با دسترسی لازم به مخزن' ?>">
</label>
<button type="submit"><?= $status['connected'] ? 'جایگزینی اتصال' : 'اتصال GitHub' ?></button>
</form>
</section>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
