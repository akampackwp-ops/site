<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';
$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$ajaxStatus = 422;

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_login();
$canManageUsers = cms_user_has_permission((int) $actor['id'], 'users.manage');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('user_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        if ($isAjax) cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
}
$idSource = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? ($_POST['user_id'] ?? null) : ($_GET['id'] ?? null);
$userId = filter_var($idSource, FILTER_VALIDATE_INT);
if (!$userId || $userId < 1) {
    http_response_code(400);
    exit('شناسه کاربر معتبر نیست.');
}

$pdo = cms_auth_db();
$actorSuperAdminQuery = $pdo->prepare(
    "SELECT 1 FROM user_roles ur
     INNER JOIN roles r ON r.id = ur.role_id
     WHERE ur.user_id = :user_id AND r.slug = 'super_admin'
     LIMIT 1"
);
$actorSuperAdminQuery->execute(['user_id' => (int) $actor['id']]);
$canManageSuperAdmin = $actorSuperAdminQuery->fetchColumn() !== false;
$userQuery = $pdo->prepare('SELECT id, username, first_name, last_name, status FROM users WHERE id = :id');
$userQuery->execute(['id' => $userId]);
$target = $userQuery->fetch();
if (!$target) {
    http_response_code(404);
    exit('کاربر پیدا نشد.');
}
$isSelf = (int) $actor['id'] === $userId;
if (!$isSelf && !$canManageUsers) {
    http_response_code(403);
    exit('اجازه مشاهده یا مدیریت این حساب را ندارید.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'roles' && !$canManageSuperAdmin) {
        http_response_code(403);
        exit('فقط مدیرکل می‌تواند نقش کاربران را تغییر دهد.');
    }
    if (in_array($action, ['profile', 'save'], true) && !$isSelf) {
        http_response_code(403);
        exit('ویرایش اطلاعات شخصی فقط برای صاحب حساب مجاز است.');
    }
    if (!in_array($action, ['roles', 'profile', 'save'], true)) {
        http_response_code(400);
        exit('نوع درخواست معتبر نیست.');
    }
}
$roles = $canManageSuperAdmin
    ? $pdo->query('SELECT id, name, slug FROM roles ORDER BY is_system DESC, name ASC')->fetchAll()
    : $pdo->query("SELECT id, name, slug FROM roles WHERE slug <> 'super_admin' ORDER BY is_system DESC, name ASC")->fetchAll();
$roleIds = array_map(static fn (array $role): int => (int) $role['id'], $roles);
$assignedQuery = $pdo->prepare(
    'SELECT r.id, r.name, r.slug FROM user_roles ur
     INNER JOIN roles r ON r.id = ur.role_id
     WHERE ur.user_id = :user_id ORDER BY r.is_system DESC, r.name ASC'
);
$assignedQuery->execute(['user_id' => $userId]);
$assigned = $assignedQuery->fetchAll();
$assignedIds = array_map(static fn (array $role): int => (int) $role['id'], $assigned);
$error = '';
$success = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array(($_POST['action'] ?? ''), ['profile', 'save'], true) && $isSelf) {
    $firstName = trim((string) ($_POST['first_name'] ?? ''));
    $lastName = trim((string) ($_POST['last_name'] ?? ''));
    $currentPassword = $_POST['current_password'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $validName = static function (string $value): bool {
        $length = preg_match_all('/./us', $value);
        return $value !== '' && $length !== false && $length <= 100
            && strlen($value) <= 400 && preg_match('/[\\x00-\\x1F\\x7F]/', $value) !== 1;
    };
    if (!$validName($firstName) || !$validName($lastName)) {
        $error = 'نام و نام خانوادگی را به‌درستی وارد کنید؛ هرکدام حداکثر ۱۰۰ نویسه باشند.';
    } elseif (!is_string($currentPassword) || !is_string($newPassword)) {
        $error = 'اطلاعات گذرواژه معتبر نیست.';
    } else {
        $changePassword = $currentPassword !== '' || $newPassword !== '';
        if ($changePassword && ($currentPassword === '' || strlen($currentPassword) > 4096
            || strlen($newPassword) < 14 || strlen($newPassword) > 4096)) {
            $error = 'برای تغییر گذرواژه، گذرواژه فعلی و گذرواژه جدید با حداقل ۱۴ نویسه را وارد کنید.';
        } else {
            try {
                $pdo->beginTransaction();
                $lock = $pdo->prepare("SELECT password_hash, auth_version FROM users WHERE id = :id AND status = 'active' FOR UPDATE");
                $lock->execute(['id' => $userId]);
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
                    $save = $pdo->prepare('UPDATE users SET first_name = :first_name, last_name = :last_name, password_hash = :password_hash, auth_version = auth_version + 1 WHERE id = :id AND auth_version = :auth_version');
                    $save->execute(['first_name' => $firstName, 'last_name' => $lastName, 'password_hash' => $newHash, 'id' => $userId, 'auth_version' => (int) $lockedUser['auth_version']]);
                } else {
                    $save = $pdo->prepare('UPDATE users SET first_name = :first_name, last_name = :last_name WHERE id = :id AND auth_version = :auth_version');
                    $save->execute(['first_name' => $firstName, 'last_name' => $lastName, 'id' => $userId, 'auth_version' => (int) $lockedUser['auth_version']]);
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
                cms_security_audit_log($changePassword ? 'profile_and_password_updated' : 'profile_updated', (string) $target['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                if (($_POST['action'] ?? '') !== 'save' || !$canManageSuperAdmin) {
                    if ($isAjax) cms_admin_json_response(true, 'اطلاعات حساب ذخیره شد.', 200, $changePassword ? ['csrf' => cms_csrf_token()] : []);
                    header('Location: ' . CMS_BASE_PATH . '/admin/user-edit.php?id=' . $userId . '&saved=1', true, 303);
                    exit;
                }
            } catch (DomainException $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = $exception->getMessage();
                $ajaxStatus = 422;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('CMS user profile update failed: ' . $exception->getCode());
                $error = 'ذخیره اطلاعات حساب انجام نشد؛ دوباره تلاش کنید.';
                $ajaxStatus = 500;
            }
        }
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $error === '' && in_array(($_POST['action'] ?? ''), ['roles', 'save'], true)) {
    $submitted = $_POST['role_ids'] ?? [];
    if (!is_array($submitted) || count($submitted) > count($roles)) {
        $error = 'فهرست نقش‌های انتخاب‌شده معتبر نیست.';
    } else {
        $selectedIds = [];
        foreach ($submitted as $rawId) {
            $roleId = filter_var($rawId, FILTER_VALIDATE_INT);
            if (!$roleId || !in_array($roleId, $roleIds, true)) {
                $error = 'یکی از نقش‌های انتخاب‌شده معتبر نیست.';
                break;
            }
            $selectedIds[$roleId] = $roleId;
        }
        if ($error === '') {
            $selectedIds = array_values($selectedIds);
            sort($selectedIds);
            try {
                $pdo->beginTransaction();

                // Serialize all role-set changes before locking any target account.
                $superRoleQuery = $pdo->prepare('SELECT id FROM roles WHERE slug = :slug FOR UPDATE');
                $superRoleQuery->execute(['slug' => 'super_admin']);
                $superRoleId = $superRoleQuery->fetchColumn();

                // Revalidate role-management authority while holding the transaction locks.
                $actorPermissionLock = $pdo->prepare(
                    "SELECT 1
                     FROM users u
                     INNER JOIN user_roles ur ON ur.user_id = u.id
                     INNER JOIN role_permissions rp ON rp.role_id = ur.role_id
                     INNER JOIN permissions p ON p.id = rp.permission_id
                     WHERE u.id = :user_id AND u.status = 'active'
                       AND p.slug = 'roles.manage'
                     LIMIT 1 FOR UPDATE"
                );
                $actorPermissionLock->execute(['user_id' => (int) $actor['id']]);
                if ($actorPermissionLock->fetchColumn() === false) {
                    throw new DomainException('مجوز مدیریت نقش‌ها دیگر برای این حساب فعال نیست.');
                }

                $actorUsersPermissionLock = $pdo->prepare(
                    "SELECT 1
                     FROM users u
                     INNER JOIN user_roles ur ON ur.user_id = u.id
                     INNER JOIN role_permissions rp ON rp.role_id = ur.role_id
                     INNER JOIN permissions p ON p.id = rp.permission_id
                     WHERE u.id = :user_id AND u.status = 'active'
                       AND p.slug = 'users.manage'
                     LIMIT 1 FOR UPDATE"
                );
                $actorUsersPermissionLock->execute(['user_id' => (int) $actor['id']]);
                if ($actorUsersPermissionLock->fetchColumn() === false) {
                    throw new DomainException('مجوز مدیریت کاربران دیگر برای این حساب فعال نیست.');
                }

                $actorCanManageSuperAdmin = false;
                if ($superRoleId !== false && $canManageSuperAdmin) {
                    $actorRoleLock = $pdo->prepare(
                        'SELECT 1 FROM user_roles WHERE user_id = :user_id AND role_id = :role_id FOR UPDATE'
                    );
                    $actorRoleLock->execute([
                        'user_id' => (int) $actor['id'],
                        'role_id' => (int) $superRoleId,
                    ]);
                    $actorCanManageSuperAdmin = $actorRoleLock->fetchColumn() !== false;
                }

                $targetLock = $pdo->prepare('SELECT id, status FROM users WHERE id = :id FOR UPDATE');
                $targetLock->execute(['id' => $userId]);
                $lockedTarget = $targetLock->fetch();
                if (!$lockedTarget) {
                    throw new RuntimeException('Target user disappeared.');
                }

                $currentQuery = $pdo->prepare('SELECT role_id FROM user_roles WHERE user_id = :id FOR UPDATE');
                $currentQuery->execute(['id' => $userId]);
                $lockedCurrentIds = array_map('intval', $currentQuery->fetchAll(PDO::FETCH_COLUMN));
                sort($lockedCurrentIds);

                // Only an existing super administrator may grant or revoke that role.
                // For other role managers, preserve an existing assignment unchanged.
                if (!$actorCanManageSuperAdmin && $superRoleId !== false) {
                    $submittedSuperAdmin = in_array((int) $superRoleId, $selectedIds, true);
                    $targetHasSuperAdmin = in_array((int) $superRoleId, $lockedCurrentIds, true);
                    if ($submittedSuperAdmin && !$targetHasSuperAdmin) {
                        throw new DomainException('فقط مدیرکل فعلی می‌تواند نقش مدیرکل را واگذار کند.');
                    }
                    if ($targetHasSuperAdmin) {
                        $selectedIds[] = (int) $superRoleId;
                        $selectedIds = array_values(array_unique($selectedIds));
                        sort($selectedIds);
                    }
                }

                if ($selectedIds === $lockedCurrentIds) {
                    $pdo->commit();
                    $success = 'نقش‌های این حساب تغییری نکردند.';
                } else {
                    $wantsSuperAdmin = $superRoleId !== false && in_array((int) $superRoleId, $selectedIds, true);
                    $hasSuperAdmin = $superRoleId !== false && in_array((int) $superRoleId, $lockedCurrentIds, true);
                    if ($userId === (int) $actor['id'] && $hasSuperAdmin && !$wantsSuperAdmin) {
                        throw new DomainException('نمی‌توانید نقش مدیرکل حساب جاری خود را حذف کنید.');
                    }
                    if ($hasSuperAdmin && !$wantsSuperAdmin && $lockedTarget['status'] === 'active') {
                        $activeAdmins = $pdo->prepare(
                            'SELECT u.id FROM users u INNER JOIN user_roles ur ON ur.user_id = u.id
                             WHERE u.status = :status AND ur.role_id = :role_id
                             ORDER BY u.id ASC FOR UPDATE'
                        );
                        $activeAdmins->execute(['status' => 'active', 'role_id' => (int) $superRoleId]);
                        if (count($activeAdmins->fetchAll(PDO::FETCH_COLUMN)) <= 1) {
                            throw new DomainException('نقش آخرین مدیرکل فعال را نمی‌توان حذف کرد.');
                        }
                    }

                    $delete = $pdo->prepare('DELETE FROM user_roles WHERE user_id = :user_id AND role_id = :role_id');
                    foreach ($lockedCurrentIds as $currentRoleId) {
                        if (!in_array($currentRoleId, $selectedIds, true)) {
                            $delete->execute(['user_id' => $userId, 'role_id' => $currentRoleId]);
                        }
                    }
                    $insert = $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)');
                    foreach ($selectedIds as $selectedRoleId) {
                        if (!in_array($selectedRoleId, $lockedCurrentIds, true)) {
                            $insert->execute(['user_id' => $userId, 'role_id' => $selectedRoleId]);
                        }
                    }
                    $pdo->commit();
                    cms_security_audit_log(
                        'user_role_changed',
                        (string) $actor['username'],
                        filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null,
                        (string) $target['username']
                    );
                    if ($isAjax) cms_admin_json_response(true, 'نقش‌های کاربر به‌روزرسانی شد.');
                    header('Location: ' . CMS_BASE_PATH . '/admin/user-edit.php?id=' . $userId . '&updated=1', true, 303);
                    exit;
                }
            } catch (DomainException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $exception->getMessage();
                $ajaxStatus = 422;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('CMS user role update failed: ' . $exception->getCode());
                $error = 'ذخیره نقش‌های کاربر انجام نشد.';
                $ajaxStatus = 500;
            }
        }
    }
}

if ($isAjax) {
    if ($error !== '') cms_admin_json_response(false, $error, $ajaxStatus);
    cms_admin_json_response(true, $success !== '' ? $success : 'تغییرات حساب ذخیره شد.', 200, ['csrf' => cms_csrf_token()]);
}

if (isset($_GET['updated'])) { $success = 'نقش‌های کاربر با موفقیت به‌روزرسانی شدند.'; }
if (isset($_GET['saved'])) { $success = 'اطلاعات حساب با موفقیت ذخیره شد.'; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $error === '') {
    $assignedQuery->execute(['user_id' => $userId]);
    $assigned = $assignedQuery->fetchAll();
    $assignedIds = array_map(static fn (array $role): int => (int) $role['id'], $assigned);
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت کاربر <?= cms_escape((string) $target['username']) ?></title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/users.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css')) ?>">
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'users'; $adminTitle = 'مدیریت کاربر'; require __DIR__ . '/layout-start.php'; ?>
<main>
<header><h1>مدیریت کاربر</h1><?php if ($canManageUsers): ?><a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/users.php') ?>">بازگشت به کاربران</a><?php else: ?><a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">بازگشت به نمای کلی</a><?php endif; ?></header>
<?php if ($error !== ''): ?><div class="notice" id="form-error" role="alert" aria-live="assertive"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="notice ok" role="status" aria-live="polite"><?= cms_escape($success) ?></div><?php endif; ?>
<section class="panel">
<div class="account-heading"><h2>اطلاعات حساب</h2><span class="account-status<?= $target['status'] === 'active' ? ' is-active' : ' is-inactive' ?>"><?= $target['status'] === 'active' ? 'فعال' : 'غیرفعال' ?></span></div>
<?php if ($isSelf): ?>
<form method="post" autocomplete="off" class="user-profile-form" data-ajax-save>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="user_id" value="<?= (int) $userId ?>">
<input type="hidden" name="action" value="<?= $canManageSuperAdmin ? 'save' : 'profile' ?>">
<h3>اطلاعات شخصی</h3>
<label>نام کاربری<input type="text" value="<?= cms_escape((string) $target['username']) ?>" readonly aria-readonly="true"></label>
<label>ایمیل<input type="email" value="" placeholder="برای این حساب ثبت نشده" readonly aria-readonly="true"></label>
<label>نام<input type="text" name="first_name" maxlength="100" required value="<?= cms_escape((string) ($target['first_name'] ?? '')) ?>"></label>
<label>نام خانوادگی<input type="text" name="last_name" maxlength="100" required value="<?= cms_escape((string) ($target['last_name'] ?? '')) ?>"></label>
<h3>تغییر گذرواژه</h3>
<label>گذرواژه فعلی<input type="password" name="current_password" maxlength="4096" autocomplete="current-password"></label>
<label>گذرواژه جدید<input type="password" name="new_password" minlength="14" maxlength="4096" autocomplete="new-password"></label>
 
 
<?php endif; ?>
<?php if ($canManageSuperAdmin): ?>
<?php if (!$isSelf): ?><form method="post" data-ajax-save><?php endif; ?>
<?php if (!$isSelf): ?>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="user_id" value="<?= (int) $userId ?>">
<input type="hidden" name="action" value="roles">
<?php endif; ?>
<h3>نقش‌های این کاربر</h3>
<p class="hint">نقش‌ها را در همین صفحه انتخاب کنید. مجوزهای هر نقش از تنظیمات داخلی سامانه پیروی می‌کنند.</p>
<div class="role-options">
<?php foreach ($roles as $role): ?>
<label class="role-option"><input type="checkbox" name="role_ids[]" value="<?= (int) $role['id'] ?>"<?= in_array((int) $role['id'], $assignedIds, true) ? ' checked' : '' ?>><span><?= cms_escape((string) $role['name']) ?></span></label>
<?php endforeach; ?>
</div>
<?php if ($isSelf): ?><button class="primary" type="submit" data-save-indicator>ذخیره تغییرات</button></form><?php else: ?><button class="primary" type="submit" data-save-indicator>ذخیره نقش‌های کاربر</button><?php endif; ?>
<?php if (!$isSelf): ?></form><?php endif; ?>
<?php else: ?>
<p>نقش‌های فعلی: <?= cms_escape(implode('، ', array_map(static fn (array $role): string => (string) $role['name'], $assigned)) ?: 'بدون نقش') ?></p>
<?php if ($isSelf): ?><button class="primary" type="submit">ذخیره تغییرات</button></form><?php endif; ?>
<?php endif; ?>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/settings-save.js')) ?>" defer></script>
</body>
</html>
