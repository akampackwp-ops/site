<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';
$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

cms_admin_security_headers();

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$user = cms_require_login();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log('password_change_csrf_rejected', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    if ($isAjax) cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}

$pdo = cms_auth_db();
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $currentPassword = $_POST['current_password'] ?? null;
    $newPassword = $_POST['new_password'] ?? null;
    $confirmation = $_POST['new_password_confirm'] ?? null;

    if (!is_string($currentPassword) || !is_string($newPassword) || !is_string($confirmation)
        || $currentPassword === '' || strlen($currentPassword) > 4096
        || strlen($newPassword) < 14 || strlen($newPassword) > 4096
        || !hash_equals($newPassword, $confirmation)) {
        $error = 'ورودی‌ها معتبر نیستند یا گذرواژه جدید با تکرار آن یکسان نیست.';
    } else {
        $statement = $pdo->prepare(
            "SELECT password_hash FROM users WHERE id = :id AND status = 'active' LIMIT 1"
        );
        $statement->execute(['id' => (int) $user['id']]);
        $storedHash = $statement->fetchColumn();

        if (!is_string($storedHash) || !password_verify($currentPassword, $storedHash)) {
            cms_security_audit_log('password_change_failed', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            $error = 'گذرواژه فعلی صحیح نیست.';
        } elseif (password_verify($newPassword, $storedHash)) {
            $error = 'گذرواژه جدید باید با گذرواژه فعلی متفاوت باشد.';
        } else {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            if (!is_string($newHash)) {
                $error = 'تغییر گذرواژه در حال حاضر ممکن نیست.';
            } else {
                $update = $pdo->prepare(
                    "UPDATE users SET password_hash = :new_hash, auth_version = auth_version + 1
                     WHERE id = :id AND status = 'active' AND password_hash = :old_hash
                       AND auth_version = :auth_version"
                );
                $update->execute([
                    'new_hash' => $newHash,
                    'id' => (int) $user['id'],
                    'old_hash' => $storedHash,
                    'auth_version' => (int) ($_SESSION['cms_auth_version'] ?? 0),
                ]);

                if ($update->rowCount() !== 1) {
                    $error = 'اطلاعات حساب هم‌زمان تغییر کرده است؛ صفحه را تازه‌سازی و دوباره تلاش کنید.';
                    cms_security_audit_log('password_change_conflict', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                } elseif (!session_regenerate_id(true)) {
                    cms_auth_clear_session();
                    http_response_code(503);
                    exit('گذرواژه تغییر کرد، اما نوسازی نشست ناموفق بود؛ دوباره وارد شوید.');
                } else {
                    $_SESSION['cms_auth_version'] = (int) ($_SESSION['cms_auth_version'] ?? 0) + 1;
                    unset($_SESSION['cms_csrf']);
                    $_SESSION['cms_session_rotated_at'] = time();
                    $_SESSION['cms_last_activity'] = time();
                    cms_security_audit_log('password_change_success', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                    if ($isAjax) cms_admin_json_response(true, 'گذرواژه با موفقیت تغییر کرد.', 200, ['csrf' => cms_csrf_token()]);
                    header('Location: ' . CMS_BASE_PATH . '/admin/password.php?changed=1', true, 303);
                    exit;
                }
            }
        }
    }
}

if ($isAjax) {
    if ($error !== '') cms_admin_json_response(false, $error, 422);
    cms_admin_json_response(true, 'گذرواژه با موفقیت تغییر کرد.', 200, ['csrf' => cms_csrf_token()]);
}

if (isset($_GET['changed'])) {
    $success = 'گذرواژه با موفقیت تغییر کرد.';
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>تغییر گذرواژه</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/password.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css')) ?>">
</head>
<body>
<?php $adminUser = $user; $activeSection = ''; $adminTitle = 'تغییر گذرواژه'; require __DIR__ . '/layout-start.php'; ?>
<main>

<section class="panel">
<h1>تغییر گذرواژه</h1>
<p>برای تغییر گذرواژه، ابتدا گذرواژه فعلی را وارد کنید. گذرواژه جدید باید حداقل ۱۴ نویسه داشته باشد.</p>
<?php if ($error !== ''): ?><div class="notice"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="notice ok"><?= cms_escape($success) ?></div><?php endif; ?>
<form method="post" autocomplete="off" data-ajax-save>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<label for="current-password">گذرواژه فعلی</label>
<input id="current-password" name="current_password" type="password" maxlength="4096" autocomplete="current-password" required>
<label for="new-password">گذرواژه جدید</label>
<input id="new-password" name="new_password" type="password" minlength="14" maxlength="4096" autocomplete="new-password" required>
<label for="new-password-confirm">تکرار گذرواژه جدید</label>
<input id="new-password-confirm" name="new_password_confirm" type="password" minlength="14" maxlength="4096" autocomplete="new-password" required>
<button type="submit" data-save-indicator>ذخیره گذرواژه جدید</button>
</form>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/settings-save.js')) ?>" defer></script>
</body>
</html>
