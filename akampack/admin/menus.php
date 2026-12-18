<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/menu_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('menus.manage');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log('menu_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}

$pdo = cms_auth_db();
$error = '';
$success = '';
$selectedId = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
$selectedId = is_int($selectedId) && $selectedId > 0 ? $selectedId : 0;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? null;
    try {
        $pdo->beginTransaction();
        if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'menus.manage')) {
            throw new RuntimeException('Menu-management permission was revoked.');
        }
        if ($action === 'create') {
            $id = cms_menu_repository_create($pdo, $_POST['name'] ?? null, $_POST['slug'] ?? null);
            $pdo->commit();
            cms_security_audit_log('menu_created', (string) $id, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&created=1', true, 303);
            exit;
        }
        if ($action === 'status') {
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            $status = $_POST['status'] ?? null;
            if (!$id || !cms_menu_repository_set_status($pdo, $id, $status)) {
                throw new InvalidArgumentException('فهرست موردنظر پیدا نشد.');
            }
            $pdo->commit();
            cms_security_audit_log('menu_status_changed', (string) $id . ':' . (string) $status, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&updated=1', true, 303);
            exit;
        }
        if ($action === 'add_item') {
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || cms_menu_repository_find($pdo, $id) === null) {
                throw new InvalidArgumentException('فهرست موردنظر پیدا نشد.');
            }
            $itemId = cms_menu_repository_add_item(
                $pdo,
                $id,
                $_POST['title'] ?? null,
                $_POST['url'] ?? null,
                $_POST['target'] ?? '_self',
                $_POST['parent_id'] ?? null
            );
            $pdo->commit();
            cms_security_audit_log('menu_item_created', (string) $id . ':' . $itemId, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&item_added=1', true, 303);
            exit;
        }
        if ($action === 'update_item') {
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            $itemId = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || !$itemId || !cms_menu_repository_update_item(
                $pdo, $id, $itemId, $_POST['title'] ?? null, $_POST['url'] ?? null,
                $_POST['target'] ?? null, $_POST['status'] ?? null, $_POST['sort_order'] ?? null
            )) {
                throw new InvalidArgumentException('پیوند موردنظر پیدا نشد یا تغییرات آن ذخیره نشد.');
            }
            $pdo->commit();
            cms_security_audit_log('menu_item_updated', (string) $id . ':' . $itemId, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&item_updated=1', true, 303);
            exit;
        }
        if ($action === 'delete_item') {
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            $itemId = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || !$itemId || !cms_menu_repository_delete_item($pdo, $id, $itemId)) {
                throw new InvalidArgumentException('پیوند موردنظر پیدا نشد.');
            }
            $pdo->commit();
            cms_security_audit_log('menu_item_deleted', (string) $id . ':' . $itemId, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&item_deleted=1', true, 303);
            exit;
        }
        if ($action === 'delete_menu') {
            if (($_POST['confirm_delete'] ?? null) !== '1') {
                throw new InvalidArgumentException('برای حذف فهرست، تأیید حذف الزامی است.');
            }
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || !cms_menu_repository_delete($pdo, $id)) {
                throw new InvalidArgumentException('فهرست موردنظر پیدا نشد.');
            }
            $pdo->commit();
            cms_security_audit_log('menu_deleted', (string) $id, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?deleted=1', true, 303);
            exit;
        }
        throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('CMS menu operation failed: ' . $exception->getCode());
        $error = 'ذخیره تغییرات انجام نشد؛ شناسه فهرست ممکن است تکراری باشد.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('CMS menu operation failed: ' . $exception->getCode());
        $error = 'عملیات فهرست انجام نشد.';
    }
}

if (isset($_GET['created'])) { $success = 'فهرست ساخته شد.'; }
elseif (isset($_GET['updated'])) { $success = 'وضعیت فهرست به‌روزرسانی شد.'; }
elseif (isset($_GET['item_added'])) { $success = 'پیوند به فهرست اضافه شد.'; }
elseif (isset($_GET['item_deleted'])) { $success = 'پیوند حذف شد.'; }
elseif (isset($_GET['item_updated'])) { $success = 'تنظیمات پیوند ذخیره شد.'; }
elseif (isset($_GET['deleted'])) { $success = 'فهرست حذف شد.'; }

$menus = cms_menu_repository_list($pdo);
$selected = $selectedId > 0 ? cms_menu_repository_find($pdo, $selectedId) : null;
if ($selectedId > 0 && $selected === null) {
    http_response_code(404);
}
$parentOptions = $selected['items'] ?? [];
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت فهرست‌ها</title>
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/admin-common.css') ?>">
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/menus.css') ?>">
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'menus'; $adminTitle = 'فهرست‌ها'; require __DIR__ . '/layout-start.php'; ?>
<main>
<header><h1>مدیریت فهرست‌ها</h1><a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">بازگشت به داشبورد</a></header>
<?php if ($error !== ''): ?><div class="notice" role="alert"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="notice ok" role="status"><?= cms_escape($success) ?></div><?php endif; ?>
<div class="menu-layout">
<section class="panel">
<h2>فهرست‌های سایت</h2>
<?php if ($menus === []): ?><p class="hint">هنوز فهرستی ساخته نشده است.</p><?php else: ?>
<div class="menu-list">
<?php foreach ($menus as $menu): ?>
<a class="menu-row<?= (int) $menu['id'] === $selectedId ? ' active' : '' ?>" href="<?= cms_escape(CMS_BASE_PATH . '/admin/menus.php?id=' . (int) $menu['id']) ?>">
<span><strong><?= cms_escape((string) $menu['name']) ?></strong><small dir="ltr"><?= cms_escape((string) $menu['slug']) ?></small></span>
<span class="menu-count"><?= (int) $menu['item_count'] ?> پیوند</span>
<small class="menu-state"><?= $menu['status'] === 'published' ? 'منتشرشده' : 'پیش‌نویس' ?></small>
</a>
<?php endforeach; ?>
</div>
<?php endif; ?>
</section>
<section class="panel">
<h2>ساخت فهرست جدید</h2>
<p class="hint">برای هر بخش ناوبری سایت یک فهرست مستقل بسازید. شناسه فهرست فقط حروف کوچک لاتین، عدد، خط تیره و زیرخط دارد.</p>
<form method="post" class="menu-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="create">
<label>نام فهرست<input name="name" maxlength="120" required></label>
<label>شناسه فهرست<input name="slug" minlength="3" maxlength="64" pattern="[a-z][a-z0-9_-]{2,63}" dir="ltr" required></label>
<button class="primary" type="submit">ساخت فهرست</button>
</form>
</section>
</div>
<?php if (is_array($selected)): ?>
<section class="panel menu-editor">
<div class="menu-heading"><div><p class="eyebrow">ویرایش فهرست</p><h2><?= cms_escape((string) $selected['name']) ?></h2><p class="hint" dir="ltr"><?= cms_escape((string) $selected['slug']) ?></p></div>
<form method="post">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="status">
<input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>">
<input type="hidden" name="status" value="<?= $selected['status'] === 'published' ? 'draft' : 'published' ?>">
<button type="submit" class="<?= $selected['status'] === 'published' ? 'quiet' : 'primary' ?>"><?= $selected['status'] === 'published' ? 'بازگرداندن به پیش‌نویس' : 'انتشار فهرست' ?></button>
</form>
</div>
<div class="menu-items">
<h3>پیوندهای فهرست</h3>
<?php if ($selected['items'] === []): ?><p class="hint">هنوز پیوندی به این فهرست اضافه نشده است.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>عنوان</th><th>نشانی</th><th>جایگاه</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>
<?php foreach ($selected['items'] as $item): ?>
<tr><td colspan="5"><form method="post" class="menu-item-edit">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="update_item"><input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>"><input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
<label>عنوان<input name="title" maxlength="120" value="<?= cms_escape((string) $item['title']) ?>" required></label>
<label>نشانی<input name="url" maxlength="2048" dir="ltr" value="<?= cms_escape((string) $item['url']) ?>" required></label>
<label>ترتیب<input type="number" name="sort_order" min="0" max="1000000" value="<?= (int) $item['sort_order'] ?>" required></label>
<label>باز شدن<select name="target"><option value="_self"<?= $item['target'] === '_self' ? ' selected' : '' ?>>همان پنجره</option><option value="_blank"<?= $item['target'] === '_blank' ? ' selected' : '' ?>>پنجره جدید</option></select></label>
<label>وضعیت<select name="status"><option value="active"<?= $item['status'] === 'active' ? ' selected' : '' ?>>فعال</option><option value="disabled"<?= $item['status'] === 'disabled' ? ' selected' : '' ?>>غیرفعال</option></select></label>
<button type="submit">ذخیره</button></form>
<form method="post" class="menu-item-delete"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="delete_item"><input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>"><input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>"><button class="danger" type="submit">حذف</button></form></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div>
<form method="post" class="menu-form item-form">
<h3>افزودن پیوند</h3>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="add_item">
<input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>">
<label>عنوان پیوند<input name="title" maxlength="120" required></label>
<label>نشانی پیوند<input name="url" maxlength="2048" dir="ltr" placeholder="/about-us/" required></label>
<label>زیرمجموعه<select name="parent_id"><option value="">پیوند اصلی</option><?php foreach ($parentOptions as $option): ?><option value="<?= (int) $option['id'] ?>"><?= cms_escape((string) $option['title']) ?></option><?php endforeach; ?></select></label>
<label>باز شدن پیوند<select name="target"><option value="_self">همان پنجره</option><option value="_blank">پنجره جدید</option></select></label>
<button class="primary" type="submit">افزودن به فهرست</button>
</form>
<form method="post" class="delete-menu">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="delete_menu">
<input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>">
<label class="delete-confirm"><input type="checkbox" name="confirm_delete" value="1" required> حذف این فهرست و تمام پیوندهای آن را تأیید می‌کنم</label>
<button class="danger" type="submit">حذف کامل فهرست</button>
</form>
</section>
<?php endif; ?>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
