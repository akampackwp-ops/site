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

$actor = cms_require_permission('users.manage');
$canManageRoles = cms_user_has_permission((int) $actor['id'], 'roles.manage');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log('user_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    if ($isAjax) cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}

$pdo = cms_auth_db();
$error = '';
$success = '';
$availableRoles = [];
if ($canManageRoles) {
    $availableRoles = $pdo->query(
        "SELECT id, name FROM roles WHERE slug <> 'super_admin' ORDER BY is_system DESC, name ASC"
    )->fetchAll();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? null;
    if (!is_string($action)) {
        $error = 'درخواست معتبر نیست.';
    } elseif ($action === 'create') {
        $username = $_POST['username'] ?? null;
        $password = $_POST['password'] ?? null;
        if (!is_string($username) || !is_string($password)) {
            $error = 'اطلاعات حساب معتبر نیست.';
        } else {
            $username = trim($username);
            if (preg_match('/\A[a-zA-Z0-9_.@-]{3,64}\z/D', $username) !== 1
                || strlen($password) < 14 || strlen($password) > 4096) {
                $error = 'نام کاربری یا گذرواژه با شرایط امنیتی مطابقت ندارد.';
            } else {
                $selectedRoleIds = [];
                if ($canManageRoles) {
                    $submittedRoles = $_POST['role_ids'] ?? [];
                    $allowedRoleIds = array_fill_keys(
                        array_map(static fn (array $role): int => (int) $role['id'], $availableRoles),
                        true
                    );
                    if (!is_array($submittedRoles) || count($submittedRoles) > count($availableRoles)) {
                        $error = 'فهرست نقش‌های انتخاب‌شده معتبر نیست.';
                    } else {
                        foreach ($submittedRoles as $rawRoleId) {
                            $roleId = filter_var($rawRoleId, FILTER_VALIDATE_INT);
                            if (!$roleId || !isset($allowedRoleIds[$roleId])) {
                                $error = 'یکی از نقش‌های انتخاب‌شده معتبر نیست.';
                                break;
                            }
                            $selectedRoleIds[$roleId] = $roleId;
                        }
                    }
                }
                $hash = password_hash($password, PASSWORD_DEFAULT);
                if ($error === '' && !is_string($hash)) {
                    $error = 'ساخت حساب در حال حاضر ممکن نیست.';
                } elseif ($error === '') {
                    try {
                        $pdo->beginTransaction();
                        if ($selectedRoleIds !== []) {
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
                                throw new RuntimeException('Role-management permission was revoked.');
                            }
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
                            throw new RuntimeException('User-management permission was revoked.');
                        }
                        $insert = $pdo->prepare(
                            "INSERT INTO users (username, password_hash, status) VALUES (:username, :password_hash, 'active')"
                        );
                        $insert->execute(['username' => $username, 'password_hash' => $hash]);
                        $newUserId = (int) $pdo->lastInsertId();
                        if ($selectedRoleIds !== []) {
                            $assign = $pdo->prepare(
                                'INSERT INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)'
                            );
                            foreach ($selectedRoleIds as $roleId) {
                                $assign->execute(['user_id' => $newUserId, 'role_id' => $roleId]);
                            }
                        }
                        $pdo->commit();
                        cms_security_audit_log('user_created', (string) $username, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                        if ($selectedRoleIds !== []) {
                            cms_security_audit_log('user_role_changed', (string) $newUserId . ':' . implode(',', $selectedRoleIds), filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                        }
                        if ($isAjax) cms_admin_json_response(true, 'حساب کاربری ساخته شد.');
                        header('Location: ' . CMS_BASE_PATH . '/admin/users.php?created=1', true, 303);
                        exit;
                    } catch (Throwable $exception) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        error_log('CMS user account creation failed: ' . $exception->getCode());
                        $error = 'ساخت حساب انجام نشد؛ ممکن است نام کاربری تکراری باشد.';
                        $ajaxStatus = 500;
                    }
                }
            }
        }
    } elseif ($action === 'status') {
        $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        $newStatus = $_POST['status'] ?? null;
        if (!$targetId || !is_string($newStatus) || !in_array($newStatus, ['active', 'disabled'], true)) {
            $error = 'اطلاعات تغییر وضعیت معتبر نیست.';
        } elseif ($targetId === (int) $actor['id'] && $newStatus !== 'active') {
            $error = 'امکان غیرفعال‌کردن حسابی که با آن وارد شده‌اید وجود ندارد.';
        } else {
            try {
                $pdo->beginTransaction();
                // Match the role-edit route's lock order so concurrent role removal
                // and account disabling cannot both pass the last-admin check.
                $superRoleLock = $pdo->prepare('SELECT id FROM roles WHERE slug = :slug FOR UPDATE');
                $superRoleLock->execute(['slug' => 'super_admin']);
                $superRoleLock->fetchColumn();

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
                    throw new RuntimeException('User-management permission was revoked.');
                }

                $targetQuery = $pdo->prepare(
                    'SELECT u.id, u.status, EXISTS(
                        SELECT 1 FROM user_roles ur
                        INNER JOIN roles r ON r.id = ur.role_id
                        WHERE ur.user_id = u.id AND r.slug = \'super_admin\'
                    ) AS is_super_admin
                    FROM users u WHERE u.id = :id FOR UPDATE'
                );
                $targetQuery->execute(['id' => $targetId]);
                $target = $targetQuery->fetch();

                if (!$target) {
                    $pdo->rollBack();
                    $error = 'حساب موردنظر پیدا نشد.';
                } elseif ($target['status'] === $newStatus) {
                    $pdo->commit();
                    if ($isAjax) cms_admin_json_response(true, 'وضعیت حساب تغییری نکرد.');
                    header('Location: ' . CMS_BASE_PATH . '/admin/users.php', true, 303);
                    exit;
                } else {
                    if ($newStatus === 'disabled' && (int) $target['is_super_admin'] === 1) {
                        $adminsQuery = $pdo->query(
                            "SELECT u.id FROM users u
                             INNER JOIN user_roles ur ON ur.user_id = u.id
                             INNER JOIN roles r ON r.id = ur.role_id
                             WHERE u.status = 'active' AND r.slug = 'super_admin'
                             FOR UPDATE"
                        );
                        $activeAdmins = $adminsQuery->fetchAll(PDO::FETCH_COLUMN);
                        if (count($activeAdmins) <= 1) {
                            $pdo->rollBack();
                            $error = 'آخرین حساب مدیر کل فعال را نمی‌توان غیرفعال کرد.';
                        }
                    }

                    if ($error === '') {
                        $update = $pdo->prepare('UPDATE users SET status = :status, auth_version = auth_version + 1 WHERE id = :id');
                        $update->execute(['status' => $newStatus, 'id' => $targetId]);
                        $pdo->commit();
                        cms_security_audit_log('user_status_changed', (string) $targetId, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                        if ($isAjax) cms_admin_json_response(true, 'وضعیت حساب به‌روزرسانی شد.', 200, ['status' => $newStatus]);
                        header('Location: ' . CMS_BASE_PATH . '/admin/users.php?updated=1', true, 303);
                        exit;
                    }
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('CMS user status update failed: ' . $exception->getCode());
                $error = 'تغییر وضعیت حساب انجام نشد.';
                $ajaxStatus = 500;
            }
        }
    } else {
        $error = 'عملیات درخواستی پشتیبانی نمی‌شود.';
    }
}

if ($isAjax) {
    if ($error !== '') cms_admin_json_response(false, $error, $ajaxStatus);
    cms_admin_json_response(true, $success !== '' ? $success : 'عملیات کاربر انجام شد.');
}

if (isset($_GET['created'])) {
    $success = 'حساب کاربری ساخته شد.';
} elseif (isset($_GET['updated'])) {
    $success = 'وضعیت حساب به‌روزرسانی شد.';
} elseif (isset($_GET['roles_updated'])) {
    $success = 'نقش حساب به‌روزرسانی شد.';
}

$usersQuery = $pdo->query(
    "SELECT u.id, u.username, u.status, u.created_at,
        EXISTS(
            SELECT 1 FROM user_roles ur
            INNER JOIN roles r ON r.id = ur.role_id
            WHERE ur.user_id = u.id AND r.slug = 'super_admin'
        ) AS is_super_admin
     FROM users u ORDER BY u.id ASC"
);
$users = $usersQuery->fetchAll();
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت کاربران</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/users.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css')) ?>">
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'users'; $adminTitle = 'کاربران'; require __DIR__ . '/layout-start.php'; ?>
<main>
<header>
<h1>مدیریت کاربران</h1>

</header>
<?php if ($error !== ''): ?><div class="notice"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="notice ok"><?= cms_escape($success) ?></div><?php endif; ?>
<div class="layout">
<section class="panel">
<h2>حساب‌های موجود</h2>
<div class="table-wrap">
<table>
<thead><tr><th>نام کاربری</th><th>وضعیت</th><th>عملیات</th></tr></thead>
<tbody>
<?php foreach ($users as $item): ?>
<tr>
<th scope="row"><?= cms_escape((string) $item['username']) ?></th>
<td class="<?= $item['status'] === 'active' ? 'status' : 'disabled' ?>"><?= $item['status'] === 'active' ? 'فعال' : 'غیرفعال' ?></td>
<td class="actions">
<?php if ((int) $item['id'] !== (int) $actor['id']): ?>
<form method="post" data-ajax-save>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="status">
<input type="hidden" name="user_id" value="<?= (int) $item['id'] ?>">
<input type="hidden" name="status" value="<?= $item['status'] === 'active' ? 'disabled' : 'active' ?>">
<button type="submit" data-save-indicator aria-label="<?= cms_escape(($item['status'] === 'active' ? 'غیرفعال‌کردن حساب ' : 'فعال‌کردن حساب ') . (string) $item['username']) ?>"><?= $item['status'] === 'active' ? 'غیرفعال‌کردن' : 'فعال‌کردن' ?></button>
</form>
<?php else: ?>حساب فعلی<?php endif; ?>
<a class="user-edit-link" href="<?= cms_escape(CMS_BASE_PATH . '/admin/user-edit.php?id=' . (int) $item['id']) ?>">مدیریت کاربر</a>
</td>

<?php endforeach; ?>
<?php if ($users === []): ?><tr><td colspan="3">کاربری ثبت نشده است.</td></tr><?php endif; ?>
</tbody>
</table>
</div>
</section>
<section class="panel">
<h2>ایجاد حساب کاربری</h2>
<p class="hint">نام کاربری باید ۳ تا ۶۴ نویسه و شامل حروف لاتین، عدد یا . _ @ - باشد. گذرواژه حداقل ۱۴ نویسه داشته باشد.</p>
<form method="post" autocomplete="off" data-ajax-save>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="create">
<label for="username">نام کاربری</label>
<input id="username" name="username" type="text" minlength="3" maxlength="64" pattern="[A-Za-z0-9_.@-]{3,64}" autocomplete="off" required>
<label for="password">گذرواژه موقت</label>
<input id="password" name="password" type="password" minlength="14" maxlength="4096" autocomplete="new-password" required>
<?php if ($canManageRoles): ?>
<h3 class="role-heading">نقش‌های حساب جدید</h3>
<p class="hint">نقش‌های موردنیاز را همین‌جا تعیین کنید. نقش مدیرکل فقط از فرم مدیریت همان کاربر قابل واگذاری است.</p>
<div class="role-options">
<?php foreach ($availableRoles as $role): ?>
<label class="role-option"><input type="checkbox" name="role_ids[]" value="<?= (int) $role['id'] ?>"><span><?= cms_escape((string) $role['name']) ?></span></label>
<?php endforeach; ?>
</div>
<?php endif; ?>
<button class="primary" type="submit" data-save-indicator>ساخت حساب</button>
</form>
</section>
</div>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/settings-save.js')) ?>" defer></script>
</body>
</html>
