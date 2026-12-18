<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('users.manage');
$canManageRoles = cms_user_has_permission((int) $actor['id'], 'roles.manage');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('user_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    if (!$canManageRoles) {
        http_response_code(403);
        exit('اجازه تغییر نقش کاربران را ندارید.');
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
$userQuery = $pdo->prepare('SELECT id, username, status, created_at FROM users WHERE id = :id');
$userQuery->execute(['id' => $userId]);
$target = $userQuery->fetch();
if (!$target) {
    http_response_code(404);
    exit('کاربر پیدا نشد.');
}
$roles = $pdo->query(
    $canManageSuperAdmin
        ? 'SELECT id, name, slug FROM roles ORDER BY is_system DESC, name ASC'
        : "SELECT id, name, slug FROM roles WHERE slug <> 'super_admin' ORDER BY is_system DESC, name ASC"
)->fetchAll();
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
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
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
                        (string) $userId . ':' . implode(',', $selectedIds),
                        filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
                    );
                    header('Location: ' . CMS_BASE_PATH . '/admin/user-edit.php?id=' . $userId . '&updated=1', true, 303);
                    exit;
                }
            } catch (DomainException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $exception->getMessage();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('CMS user role update failed: ' . $exception->getCode());
                $error = 'ذخیره نقش‌های کاربر انجام نشد.';
            }
        }
    }
}

if (isset($_GET['updated'])) { $success = 'نقش‌های کاربر با موفقیت به‌روزرسانی شدند.'; }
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
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'users'; $adminTitle = 'مدیریت کاربر'; require __DIR__ . '/layout-start.php'; ?>
<main>
<header><h1>مدیریت کاربر</h1><a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/users.php') ?>">بازگشت به کاربران</a></header>
<?php if ($error !== ''): ?><div class="notice" id="form-error" role="alert" aria-live="assertive"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="notice ok" role="status" aria-live="polite"><?= cms_escape($success) ?></div><?php endif; ?>
<section class="panel">
<h2><?= cms_escape((string) $target['username']) ?></h2>
<p class="hint">وضعیت حساب: <?= $target['status'] === 'active' ? 'فعال' : 'غیرفعال' ?></p>
<?php if ($canManageRoles): ?>
<form method="post"<?= $error !== '' ? ' aria-describedby="form-error"' : '' ?>>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="user_id" value="<?= (int) $userId ?>">
<h3>نقش‌های این کاربر</h3>
<p class="hint">نقش‌ها را در همین صفحه انتخاب کنید. مجوزهای هر نقش از تنظیمات داخلی سامانه پیروی می‌کنند.</p>
<div class="role-options">
<?php foreach ($roles as $role): ?>
<label class="role-option"><input type="checkbox" name="role_ids[]" value="<?= (int) $role['id'] ?>"<?= in_array((int) $role['id'], $assignedIds, true) ? ' checked' : '' ?>><span><?= cms_escape((string) $role['name']) ?></span></label>
<?php endforeach; ?>
</div>
<button class="primary" type="submit">ذخیره نقش‌های کاربر</button>
</form>
<?php else: ?>
<p>نقش‌های فعلی: <?= cms_escape(implode('، ', array_map(static fn (array $role): string => (string) $role['name'], $assigned)) ?: 'بدون نقش') ?></p>
<p class="hint">برای تغییر نقش این حساب، مجوز مدیریت نقش‌ها لازم است.</p>
<?php endif; ?>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
