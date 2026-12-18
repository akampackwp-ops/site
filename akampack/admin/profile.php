<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$user = cms_require_login();
$pdo = cms_auth_db();
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('profile_update_csrf_rejected', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }

    $firstNameInput = $_POST['first_name'] ?? null;
    $lastNameInput = $_POST['last_name'] ?? null;
    $currentPassword = $_POST['current_password'] ?? null;
    $newPassword = $_POST['new_password'] ?? null;
    $passwordConfirmation = $_POST['new_password_confirm'] ?? null;

    if (!is_string($firstNameInput) || !is_string($lastNameInput)
        || !is_string($currentPassword) || !is_string($newPassword) || !is_string($passwordConfirmation)) {
        $error = 'اطلاعات واردشده معتبر نیست.';
    } else {
        $firstName = trim($firstNameInput);
        $lastName = trim($lastNameInput);
        $nameLength = static function (string $value): int {
            $length = preg_match_all('/./us', $value);
            return $length === false ? PHP_INT_MAX : $length;
        };
        if ($firstName === '' || $lastName === ''
            || $nameLength($firstName) > 100 || $nameLength($lastName) > 100
            || strlen($firstName) > 400 || strlen($lastName) > 400
            || preg_match('/[\x00-\x1F\x7F]/', $firstName . $lastName) === 1) {
            $error = 'نام و نام خانوادگی را به‌درستی وارد کنید؛ هرکدام حداکثر ۱۰۰ نویسه باشند.';
        } else {
            $changePassword = $currentPassword !== '' || $newPassword !== '' || $passwordConfirmation !== '';
            if ($changePassword && ($currentPassword === '' || strlen($currentPassword) > 4096
                || strlen($newPassword) < 14 || strlen($newPassword) > 4096
                || !hash_equals($newPassword, $passwordConfirmation))) {
                $error = 'برای تغییر گذرواژه، گذرواژه فعلی و گذرواژه جدید معتبر را همراه با تکرار یکسان وارد کنید.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $lock = $pdo->prepare(
                        "SELECT password_hash, auth_version FROM users
                         WHERE id = :id AND status = 'active' FOR UPDATE"
                    );
                    $lock->execute(['id' => (int) $user['id']]);
                    $lockedUser = $lock->fetch(PDO::FETCH_ASSOC);
                    if (!is_array($lockedUser) || !is_string($lockedUser['password_hash'] ?? null)) {
                        throw new RuntimeException('Active account is unavailable.');
                    }

                    $newHash = null;
                    if ($changePassword) {
                        if (!password_verify($currentPassword, $lockedUser['password_hash'])) {
                            throw new DomainException('گذرواژه فعلی صحیح نیست.');
                        }
                        if (password_verify($newPassword, $lockedUser['password_hash'])) {
                            throw new DomainException('گذرواژه جدید باید با گذرواژه فعلی متفاوت باشد.');
                        }
                        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                        if (!is_string($newHash)) {
                            throw new RuntimeException('Password hashing failed.');
                        }
                    }

                    if ($changePassword) {
                        $update = $pdo->prepare(
                            "UPDATE users SET first_name = :first_name, last_name = :last_name,
                                password_hash = :password_hash, auth_version = auth_version + 1
                             WHERE id = :id AND status = 'active' AND auth_version = :auth_version"
                        );
                        $update->execute([
                            'first_name' => $firstName,
                            'last_name' => $lastName,
                            'password_hash' => $newHash,
                            'id' => (int) $user['id'],
                            'auth_version' => (int) $lockedUser['auth_version'],
                        ]);
                    } else {
                        $update = $pdo->prepare(
                            "UPDATE users SET first_name = :first_name, last_name = :last_name
                             WHERE id = :id AND status = 'active' AND auth_version = :auth_version"
                        );
                        $update->execute([
                            'first_name' => $firstName,
                            'last_name' => $lastName,
                            'id' => (int) $user['id'],
                            'auth_version' => (int) $lockedUser['auth_version'],
                        ]);
                    }
                    $pdo->commit();

                    if ($changePassword) {
                        if (!session_regenerate_id(true)) {
                            cms_auth_clear_session();
                            http_response_code(503);
                            exit('اطلاعات ذخیره شد، اما نوسازی نشست ناموفق بود؛ دوباره وارد شوید.');
                        }
                        $_SESSION['cms_auth_version'] = (int) $lockedUser['auth_version'] + 1;
                        unset($_SESSION['cms_csrf']);
                        $_SESSION['cms_session_rotated_at'] = time();
                        $_SESSION['cms_last_activity'] = time();
                    }

                    cms_security_audit_log(
                        $changePassword ? 'profile_and_password_updated' : 'profile_updated',
                        (string) $user['id'],
                        filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
                    );
                    header('Location: ' . CMS_BASE_PATH . '/admin/profile.php?saved=1', true, 303);
                    exit;
                } catch (DomainException $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $error = $exception->getMessage();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('CMS profile update failed: ' . $exception->getCode());
                    $error = 'ذخیره اطلاعات حساب انجام نشد؛ دوباره تلاش کنید.';
                }
            }
        }
    }
}

$user = cms_require_login();
$avatarName = (string) (($user['first_name'] ?? '') !== '' ? $user['first_name'] : $user['username']);
$avatarInitial = preg_match('/^./us', $avatarName, $avatarMatch) === 1 ? $avatarMatch[0] : 'ک';
if (isset($_GET['saved'])) {
    $success = 'اطلاعات حساب با موفقیت ذخیره شد.';
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>پنل کاربری</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/profile.css')) ?>">
</head>
<body>
<?php $adminUser = $user; $activeSection = ''; $adminTitle = 'پنل کاربری'; require __DIR__ . '/layout-start.php'; ?>
<main class="profile-page">
    <div class="profile-heading">
        <span class="profile-mark"><?= cms_escape($avatarInitial) ?></span>
        <div><p>حساب شخصی</p><h1>پنل کاربری</h1><span>اطلاعات فردی و امنیت حساب خود را مدیریت کنید.</span></div>
    </div>
    <?php if ($error !== ''): ?><div class="profile-notice error" role="alert"><?= cms_escape($error) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="profile-notice success" role="status"><?= cms_escape($success) ?></div><?php endif; ?>
    <form class="profile-card" method="post" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
        <section>
            <div class="profile-section-title"><h2>اطلاعات شخصی</h2><p>نامی که در پنل مدیریت نمایش داده می‌شود.</p></div>
            <div class="profile-fields">
                <label>نام<input name="first_name" type="text" maxlength="100" value="<?= cms_escape((string) ($user['first_name'] ?? '')) ?>" autocomplete="given-name" required></label>
                <label>نام خانوادگی<input name="last_name" type="text" maxlength="100" value="<?= cms_escape((string) ($user['last_name'] ?? '')) ?>" autocomplete="family-name" required></label>
            </div>
        </section>
        <section>
            <div class="profile-section-title"><h2>تغییر گذرواژه</h2><p>اگر قصد تغییر گذرواژه ندارید، این سه فیلد را خالی بگذارید.</p></div>
            <div class="profile-fields password-fields">
                <label>گذرواژه فعلی<input name="current_password" type="password" maxlength="4096" autocomplete="current-password"></label>
                <label>گذرواژه جدید<input name="new_password" type="password" minlength="14" maxlength="4096" autocomplete="new-password"></label>
                <label>تکرار گذرواژه جدید<input name="new_password_confirm" type="password" minlength="14" maxlength="4096" autocomplete="new-password"></label>
            </div>
            <p class="profile-hint">گذرواژه جدید باید حداقل ۱۴ نویسه داشته باشد.</p>
        </section>
        <div class="profile-actions"><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">بازگشت به نمای کلی</a><button type="submit">ذخیره تغییرات</button></div>
    </form>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
