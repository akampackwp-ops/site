<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

$actor = cms_require_permission('users.manage');
$pdo = cms_auth_db();
$canManageRoles = cms_user_has_permission((int) $actor['id'], 'roles.manage');
$availableRoles = $canManageRoles
    ? $pdo->query('SELECT id, name, slug FROM roles ORDER BY is_system DESC, id ASC')->fetchAll()
    : [];
$error = '';
$success = '';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('user_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }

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
                $hash = password_hash($password, PASSWORD_DEFAULT);
                if (!is_string($hash)) {
                    $error = 'ساخت حساب در حال حاضر ممکن نیست.';
                } else {
                    try {
                        $insert = $pdo->prepare(
                            "INSERT INTO users (username, password_hash, status) VALUES (:username, :password_hash, 'active')"
                        );
                        $insert->execute(['username' => $username, 'password_hash' => $hash]);
                        cms_security_audit_log('user_created', (string) $username, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                        header('Location: ' . CMS_BASE_PATH . '/admin/users.php?created=1', true, 303);
                        exit;
                    } catch (PDOException $exception) {
                        error_log('CMS user account creation failed: ' . $exception->getCode());
                        $error = 'ساخت حساب انجام نشد؛ ممکن است نام کاربری تکراری باشد.';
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
                        $update = $pdo->prepare('UPDATE users SET status = :status WHERE id = :id');
                        $update->execute(['status' => $newStatus, 'id' => $targetId]);
                        $pdo->commit();
                        cms_security_audit_log('user_status_changed', (string) $targetId, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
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
            }
        }
    } elseif ($action === 'role') {
        if (!$canManageRoles) {
            http_response_code(403);
            exit('اجازه مدیریت نقش‌ها را ندارید.');
        }
        $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
        $operation = $_POST['role_operation'] ?? null;
        if (!$targetId || !$roleId || !is_string($operation) || !in_array($operation, ['add', 'remove'], true)) {
            $error = 'اطلاعات واگذاری نقش معتبر نیست.';
        } else {
            try {
                $pdo->beginTransaction();
                $lockRole = $pdo->prepare("SELECT id, slug FROM roles WHERE id = :id FOR UPDATE");
                $lockRole->execute(['id' => $roleId]);
                $selectedRole = $lockRole->fetch();
                $lockUser = $pdo->prepare("SELECT id, status FROM users WHERE id = :id FOR UPDATE");
                $lockUser->execute(['id' => $targetId]);
                $targetUser = $lockUser->fetch();

                if (!$selectedRole || !$targetUser) {
                    $pdo->rollBack();
                    $error = 'حساب یا نقش انتخاب‌شده پیدا نشد.';
                } elseif ($operation === 'remove' && $selectedRole['slug'] === 'super_admin'
                    && $targetId === (int) $actor['id']) {
                    $pdo->rollBack();
                    $error = 'نمی‌توانید نقش مدیرکل حساب جاری خود را حذف کنید.';
                } else {
                    $existsQuery = $pdo->prepare(
                        'SELECT 1 FROM user_roles WHERE user_id = :user_id AND role_id = :role_id'
                    );
                    $existsQuery->execute(['user_id' => $targetId, 'role_id' => $roleId]);
                    $alreadyAssigned = $existsQuery->fetchColumn() !== false;

                    if ($operation === 'remove' && !$alreadyAssigned) {
                        $pdo->commit();
                        header('Location: ' . CMS_BASE_PATH . '/admin/users.php', true, 303);
                        exit;
                    }

                    if ($operation === 'remove' && $selectedRole['slug'] === 'super_admin'
                        && $targetUser['status'] === 'active') {
                        $countQuery = $pdo->prepare(
                            "SELECT COUNT(*) FROM users u
                             INNER JOIN user_roles ur ON ur.user_id = u.id
                             INNER JOIN roles r ON r.id = ur.role_id
                             WHERE u.status = 'active' AND r.slug = 'super_admin'"
                        );
                        $countQuery->execute();
                        if ((int) $countQuery->fetchColumn() <= 1) {
                            $pdo->rollBack();
                            $error = 'نقش آخرین مدیرکل فعال را نمی‌توان حذف کرد.';
                        }
                    }

                    if ($error === '') {
                        if ($operation === 'add' && !$alreadyAssigned) {
                            $insertRole = $pdo->prepare(
                                'INSERT INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)'
                            );
                            $insertRole->execute(['user_id' => $targetId, 'role_id' => $roleId]);
                        } elseif ($operation === 'remove' && $alreadyAssigned) {
                            $deleteRole = $pdo->prepare(
                                'DELETE FROM user_roles WHERE user_id = :user_id AND role_id = :role_id'
                            );
                            $deleteRole->execute(['user_id' => $targetId, 'role_id' => $roleId]);
                        }
                        $pdo->commit();
                        cms_security_audit_log(
                            'user_role_changed',
                            (string) $targetId . ':' . (string) $selectedRole['slug'] . ':' . $operation,
                            filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
                        );
                        header('Location: ' . CMS_BASE_PATH . '/admin/users.php?roles_updated=1', true, 303);
                        exit;
                    }
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('CMS user role assignment failed: ' . $exception->getCode());
                $error = 'تغییر نقش حساب انجام نشد.';
            }
        }
    } else {
        $error = 'عملیات درخواستی پشتیبانی نمی‌شود.';
    }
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
$userRoles = [];
$roleMapQuery = $pdo->query(
    'SELECT ur.user_id, r.id AS role_id, r.name, r.slug
     FROM user_roles ur
     INNER JOIN roles r ON r.id = ur.role_id
     ORDER BY r.is_system DESC, r.name ASC'
);
foreach ($roleMapQuery->fetchAll() as $assignedRole) {
    $userRoles[(int) $assignedRole['user_id']][] = $assignedRole;
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت کاربران</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f4f7f8;color:#1d2b35;font-family:Tahoma,Arial,sans-serif}
main{width:min(1100px,100%);margin:0 auto;padding:32px 22px 60px}
header{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:24px}
h1{margin:0;font-size:23px}
.back{color:#31566a;text-decoration:none;font-size:13px}
.layout{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(260px,1fr);gap:18px;align-items:start}
.panel{padding:22px;background:#fff;border:1px solid #e1e8ec;border-radius:12px}
h2{margin:0 0 18px;font-size:16px}
table{width:100%;border-collapse:collapse;font-size:12px}
th,td{padding:12px 9px;border-bottom:1px solid #edf0f2;text-align:right;vertical-align:middle}
th{color:#71808a;font-weight:400}
.status{color:#32704d}
.disabled{color:#9a5550}
form{margin:0}
label{display:block;margin:15px 0 7px;font-size:12px}
input{width:100%;padding:11px;border:1px solid #d5dfe4;border-radius:8px;font:inherit}
button{padding:8px 12px;border:1px solid #d5dfe4;border-radius:8px;background:#fff;color:#263944;font:inherit;font-size:11px;cursor:pointer}
.primary{width:100%;margin-top:20px;padding:12px;background:#234b60;color:#fff;border-color:#234b60;font-size:13px}
.notice{margin-bottom:18px;padding:12px;border-radius:8px;background:#fff0ef;color:#8b2924;font-size:12px;line-height:1.9}
.ok{background:#edf6f0;color:#326344}
.hint{color:#71808a;font-size:11px;line-height:1.9}
.actions{white-space:nowrap}
@media(max-width:760px){.layout{grid-template-columns:1fr}main{padding:22px 14px 40px}.table-wrap{overflow-x:auto}table{min-width:720px}}
</style>
</head>
<body>
<main>
<header>
<h1>مدیریت کاربران</h1>
<a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">بازگشت به داشبورد</a>
</header>
<?php if ($error !== ''): ?><div class="notice"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="notice ok"><?= cms_escape($success) ?></div><?php endif; ?>
<div class="layout">
<section class="panel">
<h2>حساب‌های موجود</h2>
<div class="table-wrap">
<table>
<thead><tr><th>نام کاربری</th><th>نقش‌ها</th><th>وضعیت</th><th>عملیات حساب</th><?php if ($canManageRoles): ?><th>واگذاری نقش</th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($users as $item): ?>
<tr>
<td><?= cms_escape((string) $item['username']) ?></td>
<td><?= implode('، ', array_map(static fn (array $role): string => cms_escape((string) $role['name']), $userRoles[(int) $item['id']] ?? [])) ?: 'بدون نقش' ?></td>
<td class="<?= $item['status'] === 'active' ? 'status' : 'disabled' ?>"><?= $item['status'] === 'active' ? 'فعال' : 'غیرفعال' ?></td>
<td class="actions">
<?php if ((int) $item['id'] !== (int) $actor['id']): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="status">
<input type="hidden" name="user_id" value="<?= (int) $item['id'] ?>">
<input type="hidden" name="status" value="<?= $item['status'] === 'active' ? 'disabled' : 'active' ?>">
<button type="submit"><?= $item['status'] === 'active' ? 'غیرفعال‌کردن' : 'فعال‌کردن' ?></button>
</form>
<?php else: ?>حساب فعلی<?php endif; ?>
</td>
<?php if ($canManageRoles): ?>
<td>
<form method="post">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="role">
<input type="hidden" name="user_id" value="<?= (int) $item['id'] ?>">
<select name="role_id" required>
<?php foreach ($availableRoles as $availableRole): ?>
<option value="<?= (int) $availableRole['id'] ?>"><?= cms_escape((string) $availableRole['name']) ?></option>
<?php endforeach; ?>
</select>
<select name="role_operation" required>
<option value="add">افزودن نقش</option>
<option value="remove">حذف نقش</option>
</select>
<button type="submit">اعمال</button>
</form>
</td>
<?php endif; ?>
</tr>
<?php endforeach; ?>
<?php if ($users === []): ?><tr><td colspan="<?= $canManageRoles ? 5 : 4 ?>">کاربری ثبت نشده است.</td></tr><?php endif; ?>
</tbody>
</table>
</div>
</section>
<section class="panel">
<h2>ایجاد حساب کاربری</h2>
<p class="hint">نام کاربری باید ۳ تا ۶۴ نویسه و شامل حروف لاتین، عدد یا . _ @ - باشد. گذرواژه حداقل ۱۴ نویسه داشته باشد.</p>
<form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="create">
<label for="username">نام کاربری</label>
<input id="username" name="username" type="text" minlength="3" maxlength="64" pattern="[A-Za-z0-9_.@-]{3,64}" autocomplete="off" required>
<label for="password">گذرواژه موقت</label>
<input id="password" name="password" type="password" minlength="14" maxlength="4096" autocomplete="new-password" required>
<button class="primary" type="submit">ساخت حساب</button>
</form>
</section>
</div>
</main>
</body>
</html>
