<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

$user = cms_require_login();
$pdo = cms_auth_db();
$error = '';
$success = '';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('password_change_csrf_rejected', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }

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
                    "UPDATE users SET password_hash = :new_hash
                     WHERE id = :id AND status = 'active' AND password_hash = :old_hash"
                );
                $update->execute([
                    'new_hash' => $newHash,
                    'id' => (int) $user['id'],
                    'old_hash' => $storedHash,
                ]);

                if ($update->rowCount() !== 1) {
                    $error = 'اطلاعات حساب هم‌زمان تغییر کرده است؛ صفحه را تازه‌سازی و دوباره تلاش کنید.';
                    cms_security_audit_log('password_change_conflict', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                } elseif (!session_regenerate_id(true)) {
                    cms_auth_clear_session();
                    http_response_code(503);
                    exit('گذرواژه تغییر کرد، اما نوسازی نشست ناموفق بود؛ دوباره وارد شوید.');
                } else {
                    unset($_SESSION['cms_csrf']);
                    $_SESSION['cms_session_rotated_at'] = time();
                    $_SESSION['cms_last_activity'] = time();
                    cms_security_audit_log('password_change_success', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                    header('Location: ' . CMS_BASE_PATH . '/admin/password.php?changed=1', true, 303);
                    exit;
                }
            }
        }
    }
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
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;background:#f4f7f8;color:#1d2b35;font-family:Tahoma,Arial,sans-serif}
main{width:min(520px,100%);margin:0 auto;padding:42px 20px}
.panel{padding:26px;background:#fff;border:1px solid #e1e8ec;border-radius:12px}
h1{margin:0 0 10px;font-size:22px}
p{color:#71808a;font-size:12px;line-height:1.9}
label{display:block;margin:18px 0 7px;font-size:12px}
input{width:100%;padding:12px;border:1px solid #d5dfe4;border-radius:8px;font:inherit}
button{width:100%;margin-top:22px;padding:12px;border:0;border-radius:8px;background:#234b60;color:#fff;font:inherit;cursor:pointer}
.notice{padding:11px;border-radius:8px;background:#fff0ef;color:#8b2924;font-size:12px;line-height:1.9}
.notice.ok{background:#edf6f0;color:#326344}
.back{display:inline-block;margin-bottom:18px;color:#31566a;text-decoration:none;font-size:12px}
</style>
</head>
<body>
<main>
<a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">بازگشت به داشبورد</a>
<section class="panel">
<h1>تغییر گذرواژه</h1>
<p>برای تغییر گذرواژه، ابتدا گذرواژه فعلی را وارد کنید. گذرواژه جدید باید حداقل ۱۴ نویسه داشته باشد.</p>
<?php if ($error !== ''): ?><div class="notice"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="notice ok"><?= cms_escape($success) ?></div><?php endif; ?>
<form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<label for="current-password">گذرواژه فعلی</label>
<input id="current-password" name="current_password" type="password" maxlength="4096" autocomplete="current-password" required>
<label for="new-password">گذرواژه جدید</label>
<input id="new-password" name="new_password" type="password" minlength="14" maxlength="4096" autocomplete="new-password" required>
<label for="new-password-confirm">تکرار گذرواژه جدید</label>
<input id="new-password-confirm" name="new_password_confirm" type="password" minlength="14" maxlength="4096" autocomplete="new-password" required>
<button type="submit">ذخیره گذرواژه جدید</button>
</form>
</section>
</main>
</body>
</html>
