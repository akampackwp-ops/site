<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

$actor = cms_require_permission('roles.manage');
$pdo = cms_auth_db();
$error = '';
$success = '';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$permissionQuery = $pdo->query(
    "SELECT id, name, slug FROM permissions
     WHERE slug <> 'roles.manage' ORDER BY id ASC"
);
$permissions = $permissionQuery->fetchAll();
$allowedPermissionIds = array_fill_keys(
    array_map(static fn (array $permission): int => (int) $permission['id'], $permissions),
    true
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('role_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }

    $action = $_POST['action'] ?? null;
    $submittedPermissions = $_POST['permissions'] ?? [];
    if (!is_array($submittedPermissions) || count($submittedPermissions) > count($permissions)) {
        $error = 'فهرست مجوزهای انتخاب‌شده معتبر نیست.';
    } else {
        $selectedIds = [];
        foreach ($submittedPermissions as $submittedId) {
            $permissionId = filter_var($submittedId, FILTER_VALIDATE_INT);
            if (!$permissionId || !isset($allowedPermissionIds[$permissionId])) {
                $error = 'یکی از مجوزهای انتخاب‌شده معتبر نیست.';
                break;
            }
            $selectedIds[$permissionId] = $permissionId;
        }

        if ($error === '' && !is_string($action)) {
            $error = 'عملیات درخواستی معتبر نیست.';
        } elseif ($error === '' && $action === 'create') {
            $name = $_POST['name'] ?? null;
            $slug = $_POST['slug'] ?? null;
            if (!is_string($name) || !is_string($slug)) {
                $error = 'نام و شناسه نقش معتبر نیست.';
            } else {
                $name = trim($name);
                $slug = trim($slug);
                if ($name === '' || strlen($name) > 360
                    || preg_match('/\A[a-z][a-z0-9_-]{2,63}\z/D', $slug) !== 1
                    || $slug === 'super_admin') {
                    $error = 'نام یا شناسه نقش با شرایط مجاز مطابقت ندارد.';
                } else {
                    try {
                        $pdo->beginTransaction();
                        $insertRole = $pdo->prepare(
                            'INSERT INTO roles (name, slug, is_system) VALUES (:name, :slug, 0)'
                        );
                        $insertRole->execute(['name' => $name, 'slug' => $slug]);
                        $roleId = (int) $pdo->lastInsertId();
                        if ($selectedIds !== []) {
                            $insertPermission = $pdo->prepare(
                                'INSERT INTO role_permissions (role_id, permission_id) VALUES (:role_id, :permission_id)'
                            );
                            foreach ($selectedIds as $permissionId) {
                                $insertPermission->execute(['role_id' => $roleId, 'permission_id' => $permissionId]);
                            }
                        }
                        $pdo->commit();
                        cms_security_audit_log('role_created', $slug, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                        header('Location: ' . CMS_BASE_PATH . '/admin/roles.php?created=1', true, 303);
                        exit;
                    } catch (Throwable $exception) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        error_log('CMS role creation failed: ' . $exception->getCode());
                        $error = 'ساخت نقش انجام نشد؛ ممکن است شناسه نقش تکراری باشد.';
                    }
                }
            }
        } elseif ($error === '' && $action === 'save') {
            $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$roleId) {
                $error = 'شناسه نقش معتبر نیست.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $roleQuery = $pdo->prepare('SELECT id, slug, is_system FROM roles WHERE id = :id FOR UPDATE');
                    $roleQuery->execute(['id' => $roleId]);
                    $role = $roleQuery->fetch();
                    if (!$role || (int) $role['is_system'] === 1 || $role['slug'] === 'super_admin') {
                        $pdo->rollBack();
                        $error = 'نقش سیستمی یا نقش موردنظر قابل ویرایش نیست.';
                    } else {
                        $delete = $pdo->prepare('DELETE FROM role_permissions WHERE role_id = :role_id');
                        $delete->execute(['role_id' => $roleId]);
                        if ($selectedIds !== []) {
                            $insertPermission = $pdo->prepare(
                                'INSERT INTO role_permissions (role_id, permission_id) VALUES (:role_id, :permission_id)'
                            );
                            foreach ($selectedIds as $permissionId) {
                                $insertPermission->execute(['role_id' => $roleId, 'permission_id' => $permissionId]);
                            }
                        }
                        $pdo->commit();
                        cms_security_audit_log('role_permissions_updated', (string) $role['slug'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                        header('Location: ' . CMS_BASE_PATH . '/admin/roles.php?updated=1', true, 303);
                        exit;
                    }
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('CMS role permission update failed: ' . $exception->getCode());
                    $error = 'ذخیره مجوزهای نقش انجام نشد.';
                }
            }
        } elseif ($error === '') {
            $error = 'عملیات درخواستی پشتیبانی نمی‌شود.';
        }
    }
}

if (isset($_GET['created'])) {
    $success = 'نقش جدید ساخته شد.';
} elseif (isset($_GET['updated'])) {
    $success = 'مجوزهای نقش ذخیره شد.';
}

$rolesQuery = $pdo->query(
    "SELECT r.id, r.name, r.slug, r.is_system, COUNT(DISTINCT ur.user_id) AS user_count
     FROM roles r
     LEFT JOIN user_roles ur ON ur.role_id = r.id
     GROUP BY r.id, r.name, r.slug, r.is_system
     ORDER BY r.is_system DESC, r.id ASC"
);
$roles = $rolesQuery->fetchAll();
$rolePermissions = [];
$mappingQuery = $pdo->query(
    "SELECT rp.role_id, rp.permission_id
     FROM role_permissions rp
     INNER JOIN permissions p ON p.id = rp.permission_id
     WHERE p.slug <> 'roles.manage'"
);
foreach ($mappingQuery->fetchAll() as $mapping) {
    $rolePermissions[(int) $mapping['role_id']][] = (int) $mapping['permission_id'];
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت نقش‌ها</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f4f7f8;color:#1d2b35;font-family:Tahoma,Arial,sans-serif}
main{width:min(1120px,100%);margin:0 auto;padding:32px 20px 60px}
header{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:24px}
h1{margin:0;font-size:23px}
h2{margin:0 0 16px;font-size:16px}
.back{color:#31566a;text-decoration:none;font-size:13px}
.layout{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(270px,.7fr);gap:18px;align-items:start}
.panel{padding:22px;background:#fff;border:1px solid #e1e8ec;border-radius:12px}
.role{padding:18px 0;border-bottom:1px solid #edf0f2}
.role:first-child{padding-top:0}
.role:last-child{border-bottom:0;padding-bottom:0}
.role-head{display:flex;justify-content:space-between;gap:12px;align-items:center;margin-bottom:12px}
.role-head strong{font-size:13px}
.meta,.hint{color:#71808a;font-size:11px;line-height:1.9}
.checks{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px 14px}
.check{display:flex;align-items:center;gap:7px;font-size:11px;line-height:1.7}
.check input{width:auto;margin:0}
label.field{display:block;margin:15px 0 7px;font-size:12px}
input[type=text]{width:100%;padding:11px;border:1px solid #d5dfe4;border-radius:8px;font:inherit}
button{padding:9px 13px;border:1px solid #d5dfe4;border-radius:8px;background:#fff;color:#263944;font:inherit;font-size:11px;cursor:pointer}
.primary{width:100%;margin-top:20px;padding:12px;background:#234b60;color:#fff;border-color:#234b60;font-size:13px}
.save{margin-top:14px}
.notice{margin-bottom:18px;padding:12px;border-radius:8px;background:#fff0ef;color:#8b2924;font-size:12px;line-height:1.9}
.notice.ok{background:#edf6f0;color:#326344}
@media(max-width:780px){.layout{grid-template-columns:1fr}main{padding:22px 14px 40px}}
@media(max-width:480px){.checks{grid-template-columns:1fr}.role-head{align-items:flex-start;flex-direction:column}}
</style>
</head>
<body>
<main>
<header>
<h1>مدیریت نقش‌ها و مجوزها</h1>
<a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">بازگشت به داشبورد</a>
</header>
<?php if ($error !== ''): ?><div class="notice"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="notice ok"><?= cms_escape($success) ?></div><?php endif; ?>
<div class="layout">
<section class="panel">
<h2>نقش‌های موجود</h2>
<?php foreach ($roles as $role): ?>
<div class="role">
<div class="role-head">
<strong><?= cms_escape((string) $role['name']) ?> <span class="meta">(<?= cms_escape((string) $role['slug']) ?>)</span></strong>
<span class="meta"><?= (int) $role['user_count'] ?> حساب</span>
</div>
<?php if ((int) $role['is_system'] === 1 || $role['slug'] === 'super_admin'): ?>
<p class="hint">نقش سیستمی است و مجوزهای آن از این صفحه قابل تغییر نیست.</p>
<?php else: ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save">
<input type="hidden" name="role_id" value="<?= (int) $role['id'] ?>">
<div class="checks">
<?php foreach ($permissions as $permission): ?>
<label class="check">
<input type="checkbox" name="permissions[]" value="<?= (int) $permission['id'] ?>" <?= in_array((int) $permission['id'], $rolePermissions[(int) $role['id']] ?? [], true) ? 'checked' : '' ?>>
<?= cms_escape((string) $permission['name']) ?>
</label>
<?php endforeach; ?>
</div>
<button class="save" type="submit">ذخیره مجوزها</button>
</form>
<?php endif; ?>
</div>
<?php endforeach; ?>
<?php if ($roles === []): ?><p class="hint">هنوز نقشی ثبت نشده است.</p><?php endif; ?>
</section>
<section class="panel">
<h2>ساخت نقش جدید</h2>
<p class="hint">مجوز حساس مدیریت نقش‌ها به نقش‌های جدید قابل واگذاری نیست. نقش‌های سیستمی نیز از این بخش تغییر نمی‌کنند.</p>
<form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="create">
<label class="field" for="role-name">نام نقش</label>
<input id="role-name" type="text" name="name" maxlength="360" required>
<label class="field" for="role-slug">شناسه انگلیسی نقش</label>
<input id="role-slug" type="text" name="slug" minlength="3" maxlength="64" pattern="[a-z][a-z0-9_-]{2,63}" required>
<p class="hint">نمونه: content_editor</p>
<div class="checks">
<?php foreach ($permissions as $permission): ?>
<label class="check">
<input type="checkbox" name="permissions[]" value="<?= (int) $permission['id'] ?>">
<?= cms_escape((string) $permission['name']) ?>
</label>
<?php endforeach; ?>
</div>
<button class="primary" type="submit">ایجاد نقش</button>
</form>
</section>
</div>
</main>
</body>
</html>
