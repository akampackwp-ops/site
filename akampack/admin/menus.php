<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/menu_repository.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('menus.manage');
$allowedQueryKeys = ['id', 'updated', 'item_added', 'item_deleted', 'item_updated', 'html_saved', 'appearance_saved'];
if (array_diff(array_keys($_GET), $allowedQueryKeys) !== []) {
    http_response_code(400);
    exit('پارامترهای نشانی مدیریت منو معتبر نیستند.');
}
foreach ($_GET as $queryValue) {
    if (!is_string($queryValue)) {
        http_response_code(400);
        exit('مقدار پارامتر نشانی مدیریت منو معتبر نیست.');
    }
}
foreach (['updated', 'item_added', 'item_deleted', 'item_updated', 'html_saved', 'appearance_saved'] as $flag) {
    if (isset($_GET[$flag]) && $_GET[$flag] !== '1') {
        http_response_code(400);
        exit('وضعیت عملیات منو معتبر نیست.');
    }
}
if (isset($_GET['id']) && (preg_match('/\\A[1-9][0-9]{0,8}\\z/D', $_GET['id']) !== 1)) {
    http_response_code(400);
    exit('شناسه منو معتبر نیست.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $actionFields = [
        'status' => ['csrf', 'action', 'menu_id', 'status'],
        'add_item' => ['csrf', 'action', 'menu_id', 'title', 'url', 'target', 'parent_id', 'link_type', 'content_id'],
        'update_item' => ['csrf', 'action', 'menu_id', 'item_id', 'title', 'url', 'target', 'status', 'sort_order', 'link_type', 'content_id'],
        'delete_item' => ['csrf', 'action', 'menu_id', 'item_id', 'confirm_delete'],
        'save_html' => ['csrf', 'action', 'menu_id', 'custom_html'],
        'save_appearance' => ['csrf', 'action', 'menu_id', 'overlay_enabled', 'sticky_enabled'],
    ];
    $submittedAction = $_POST['action'] ?? null;
    if (!is_string($submittedAction) || !isset($actionFields[$submittedAction])
        || array_diff(array_keys($_POST), $actionFields[$submittedAction]) !== []) {
        http_response_code(400);
        exit('فیلدهای درخواست مدیریت منو معتبر نیستند.');
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log('menu_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}

$pdo = cms_auth_db();
$navigationAppearanceReady = cms_menu_repository_appearance_ready($pdo);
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
        if ($action === 'status') {
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            $status = $_POST['status'] ?? null;
            if (!$id || !cms_menu_repository_set_status($pdo, $id, $status)) {
                throw new InvalidArgumentException('منوی موردنظر پیدا نشد.');
            }
            $pdo->commit();
            cms_security_audit_log('menu_status_changed', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'menu:' . (string) $id . ':' . (string) $status);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&updated=1', true, 303);
            exit;
        }
        if ($action === 'add_item') {
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || cms_menu_repository_find($pdo, $id) === null) {
                throw new InvalidArgumentException('منو موردنظر پیدا نشد.');
            }
            $itemId = cms_menu_repository_add_item(
                $pdo,
                $id,
                $_POST['title'] ?? null,
                $_POST['url'] ?? null,
                $_POST['target'] ?? '_self',
                $_POST['parent_id'] ?? null,
                $_POST['link_type'] ?? 'static', $_POST['content_id'] ?? null
            );
            $pdo->commit();
            cms_security_audit_log('menu_item_created', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'menu:' . (string) $id . ':item:' . (string) $itemId);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&item_added=1', true, 303);
            exit;
        }
        if ($action === 'update_item') {
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            $itemId = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || !$itemId || !cms_menu_repository_update_item(
                $pdo, $id, $itemId, $_POST['title'] ?? null, $_POST['url'] ?? null,
                $_POST['target'] ?? null, $_POST['status'] ?? null, $_POST['sort_order'] ?? null,
                $_POST['link_type'] ?? 'static', $_POST['content_id'] ?? null
            )) {
                throw new InvalidArgumentException('پیوند موردنظر پیدا نشد یا تغییرات آن ذخیره نشد.');
            }
            $pdo->commit();
            cms_security_audit_log('menu_item_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'menu:' . (string) $id . ':item:' . (string) $itemId);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&item_updated=1', true, 303);
            exit;
        }
        if ($action === 'delete_item') {
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            $itemId = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
            if (($_POST['confirm_delete'] ?? null) !== 'yes') {
                throw new InvalidArgumentException('برای حذف پیوند، تأیید صریح لازم است.');
            }
            if (!$id || !$itemId || !cms_menu_repository_delete_item($pdo, $id, $itemId)) {
                throw new InvalidArgumentException('پیوند موردنظر پیدا نشد.');
            }
            $pdo->commit();
            cms_security_audit_log('menu_item_deleted', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'menu:' . (string) $id . ':item:' . (string) $itemId);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&item_deleted=1', true, 303);
            exit;
        }
        if ($action === 'save_appearance') {
            if (!$navigationAppearanceReady) throw new RuntimeException('برای فعال‌کردن تنظیمات پوششی و چسبان، ابتدا مهاجرت دیتابیس ۰۱۹ را اجرا کنید.');
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            $overlay = $_POST['overlay_enabled'] ?? '0';
            $sticky = $_POST['sticky_enabled'] ?? '0';
            if (!$id || !in_array($overlay, ['0', '1'], true) || !in_array($sticky, ['0', '1'], true)
                || ($overlay === '1' && $sticky === '1')) {
                throw new InvalidArgumentException('تنظیمات نمایش منو معتبر نیست؛ حالت پوششی و چسبان را هم‌زمان فعال نکنید.');
            }
            $saveAppearance = $pdo->prepare(
                'UPDATE site_menus SET overlay_enabled = :overlay_enabled, sticky_enabled = :sticky_enabled WHERE id = :id'
            );
            $saveAppearance->execute(['overlay_enabled' => (int) $overlay, 'sticky_enabled' => (int) $sticky, 'id' => $id]);
            cms_menu_repository_notify_multilingual($pdo);
            if ($saveAppearance->rowCount() < 1 && cms_menu_repository_find($pdo, $id) === null) {
                throw new InvalidArgumentException('منوی موردنظر پیدا نشد.');
            }
            $pdo->commit();
            cms_security_audit_log('menu_appearance_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'menu:' . (string) $id);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&appearance_saved=1', true, 303);
            exit;
        }
        if ($action === 'save_html') {
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || !cms_menu_repository_update_html($pdo, $id, $_POST['custom_html'] ?? null)) {
                throw new InvalidArgumentException('HTML منو ذخیره نشد یا منوی موردنظر پیدا نشد.');
            }
            $pdo->commit();
            cms_security_audit_log('menu_html_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'menu:' . (string) $id);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&html_saved=1', true, 303);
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
        $error = 'ذخیره تغییرات انجام نشد؛ شناسه منو ممکن است تکراری باشد.';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('CMS menu operation failed: ' . $exception->getCode());
        $error = 'عملیات منو انجام نشد.';
    }
}

if (isset($_GET['updated'])) { $success = 'وضعیت منو به‌روزرسانی شد.'; }
elseif (isset($_GET['item_added'])) { $success = 'پیوند به منو اضافه شد.'; }
elseif (isset($_GET['item_deleted'])) { $success = 'پیوند حذف شد.'; }
elseif (isset($_GET['item_updated'])) { $success = 'تنظیمات پیوند ذخیره شد.'; }
elseif (isset($_GET['html_saved'])) { $success = 'HTML منو ذخیره شد.'; }
elseif (isset($_GET['appearance_saved'])) { $success = 'نحوه نمایش منو ذخیره شد.'; }

$menus = cms_menu_repository_list($pdo);
$selected = $selectedId > 0 ? cms_menu_repository_find($pdo, $selectedId) : null;
if ($selectedId > 0 && $selected === null) {
    http_response_code(404);
}
$parentOptions = $selected['items'] ?? [];
$publishedPages = cms_content_repository_list($pdo, 'page', 100, 0, '', 'published');
$menuPreviewHtml = '';
if (is_array($selected)) {
    $menuPreviewHtml = '<ul>';
    foreach ($selected['items'] as $previewItem) {
        if (($previewItem['parent_id'] ?? null) !== null) continue;
        $previewUrl = (string) $previewItem['url'];
        if (str_starts_with($previewUrl, '/') && !str_starts_with($previewUrl, '//')) $previewUrl = rtrim(CMS_BASE_PATH, '/') . $previewUrl;
        $target = ($previewItem['target'] ?? '_self') === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
        $menuPreviewHtml .= '<li><a href="' . cms_escape($previewUrl) . '"' . $target . '>' . cms_escape((string) $previewItem['title']) . '</a></li>';
    }
    $menuPreviewHtml .= '</ul>';
}
$menuSourceHtml = is_array($selected) && is_string($selected['custom_html'] ?? null) && trim($selected['custom_html']) !== ''
    ? (string) $selected['custom_html'] : ($menuPreviewHtml !== '' ? $menuPreviewHtml : '<ul></ul>');
$menuSourceText = json_encode(['sections' => $menuSourceHtml !== '' ? [['type' => 'html', 'html' => $menuSourceHtml]] : []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت منو</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/visual-editor-base.css?v=visual-editor-tokens-2-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/menus.css?v=menu-tokens-2-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/builder.css?v=menu-builder-7-20261221')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/visual-preview.js?v=menu-appearance-2-20261221')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/builder.js?v=menu-builder-7-20261221')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/menus.js?v=menu-builder-7-20261221')) ?>" defer></script>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/editor-workspace.css?v=workspace-3-20261221')) ?>">
</head>
<body class="menu-builder-page">
<header class="page-workbar menu-topbar">
<a class="page-tool-icon" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>" aria-label="بازگشت به مدیریت" title="بازگشت">←</a>
<div class="page-intro"><div class="page-intro-copy"><h1><?= is_array($selected) ? cms_escape((string) $selected['name']) : 'مدیریت منو' ?></h1><span><?= is_array($selected) ? 'ویرایش ساختار و تنظیمات نمایش منو' : 'انتخاب یا ویرایش فهرست‌های سایت' ?></span></div></div>
<?php if (is_array($selected)): ?><div class="page-workbar-tools">
<div class="page-workbar-actions menu-topbar-actions">
<form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="status"><input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>"><input type="hidden" name="status" value="<?= $selected['status'] === 'published' ? 'draft' : 'published' ?>"><button type="submit" class="<?= $selected['status'] === 'published' ? 'quiet' : 'primary' ?>"><?= $selected['status'] === 'published' ? 'پیش‌نویس' : 'انتشار' ?></button></form>
<?php if ($navigationAppearanceReady): ?><button type="submit" form="menu-appearance-form" class="primary">ذخیره تنظیمات</button><?php endif; ?><button type="submit" form="menu-html-form">ذخیره HTML</button>
</div>
<div class="page-mode menu-html-tabs" role="group" aria-label="حالت ویرایش"><button type="button" data-menu-html-mode="visual" data-mode-visual aria-pressed="true">دیداری</button><button type="button" data-menu-html-mode="code" data-mode-code aria-pressed="false">کد HTML</button></div>
</div><?php endif; ?>
</header>
<main class="menu-workspace">

<?php if ($error !== ''): ?><div class="notice" role="alert"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="notice ok" role="status"><?= cms_escape($success) ?></div><?php endif; ?>
<div class="menu-layout">
<section class="panel">
<h2>انتخاب منو</h2>
<?php if ($menus === []): ?><p class="hint">هنوز منوی ساخته نشده است.</p><?php else: ?>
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

</div>
<?php if (is_array($selected)): ?>
<section class="panel menu-editor">
<form method="post" id="menu-appearance-form" class="menu-appearance-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_appearance">
<input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>">
<?php if ($navigationAppearanceReady): ?>
<label class="menu-appearance-check"><input type="hidden" name="overlay_enabled" value="0"><input type="checkbox" name="overlay_enabled" value="1"<?= !empty($selected['overlay_enabled']) ? ' checked' : '' ?>> منوی پوششی؛ شفاف روی سکشن ابتدایی</label>
<label class="menu-appearance-check"><input type="hidden" name="sticky_enabled" value="0"><input type="checkbox" name="sticky_enabled" value="1"<?= !empty($selected['sticky_enabled']) ? ' checked' : '' ?>> منوی چسبان هنگام پیمایش</label>
<?php else: ?><p class="hint">برای فعال‌کردن منوی پوششی و چسبان، مهاجرت دیتابیس ۰۱۹ باید اجرا شود.</p><?php endif; ?>

</form>
<div class="menu-items">
<div class="items-heading"><h3>نوشته‌های منو</h3><button type="button" class="primary" data-open-dialog="add-menu-item">افزودن نوشته</button></div>
<?php if ($selected['items'] === []): ?><p class="hint">هنوز نوشته‌ای به این منو اضافه نشده است.</p><?php else: ?>
<div class="menu-item-cards">
<?php foreach ($selected['items'] as $item): ?>
<article class="menu-item-card">
<div><strong><?= cms_escape((string) $item['title']) ?></strong><small><?= ($item['link_type'] ?? 'static') === 'dynamic' ? 'پیوند پویا به برگه' : 'پیوند ثابت' ?></small></div>
<code dir="ltr"><?= cms_escape((string) $item['url']) ?></code>
<button type="button" data-open-dialog="edit-menu-item-<?= (int) $item['id'] ?>">ویرایش</button>
</article>
<dialog class="menu-dialog" id="edit-menu-item-<?= (int) $item['id'] ?>">
<form method="post" class="menu-form dialog-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="update_item"><input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>"><input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
<div class="dialog-heading"><div><p class="eyebrow">ویرایش نوشته منو</p><h3><?= cms_escape((string) $item['title']) ?></h3></div><button type="button" class="dialog-close" data-close-dialog>×</button></div>
<label>متن نمایشی<input name="title" maxlength="120" value="<?= cms_escape((string) $item['title']) ?>" required></label>
<label>نوع پیوند<select name="link_type" data-link-type><option value="static"<?= ($item['link_type'] ?? 'static') === 'static' ? ' selected' : '' ?>>ثابت</option><option value="dynamic"<?= ($item['link_type'] ?? 'static') === 'dynamic' ? ' selected' : '' ?>>پویا؛ انتخاب برگه</option></select></label>
<label data-static-url>نشانی پیوند ثابت<input name="url" maxlength="2048" dir="ltr" value="<?= cms_escape((string) $item['url']) ?>"<?= ($item['link_type'] ?? 'static') === 'dynamic' ? ' disabled' : '' ?>></label>
<label data-dynamic-page>انتخاب برگه<select name="content_id"<?= ($item['link_type'] ?? 'static') === 'dynamic' ? ' required' : ' disabled' ?>><option value="">انتخاب برگه منتشرشده</option><?php foreach ($publishedPages as $page): ?><option value="<?= (int) $page['id'] ?>"<?= (int) ($item['content_id'] ?? 0) === (int) $page['id'] ? ' selected' : '' ?>><?= cms_escape((string) $page['title']) ?></option><?php endforeach; ?></select></label>

<div class="dialog-grid"><label>ترتیب<input type="number" name="sort_order" min="0" max="1000000" value="<?= (int) $item['sort_order'] ?>" required></label><label>باز شدن<select name="target"><option value="_self"<?= $item['target'] === '_self' ? ' selected' : '' ?>>همان پنجره</option><option value="_blank"<?= $item['target'] === '_blank' ? ' selected' : '' ?>>پنجره جدید</option></select></label><label>وضعیت<select name="status"><option value="active"<?= $item['status'] === 'active' ? ' selected' : '' ?>>نمایش</option><option value="disabled"<?= $item['status'] === 'disabled' ? ' selected' : '' ?>>مخفی</option></select></label></div>
<div class="dialog-actions"><button type="submit" class="primary">ذخیره نوشته</button></div>
</form>
<form method="post" class="dialog-delete"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="delete_item"><input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>"><input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>"><label><input type="checkbox" name="confirm_delete" value="yes" required> حذف این پیوند را تأیید می‌کنم.</label><button class="danger" type="submit">حذف نوشته</button></form>
</dialog>
<?php endforeach; ?>
</div>
<?php endif; ?>
<dialog class="menu-dialog" id="add-menu-item">
<form method="post" class="menu-form dialog-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="add_item"><input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>">
<div class="dialog-heading"><div><p class="eyebrow">افزودن به منو</p><h3>نوشته جدید</h3></div><button type="button" class="dialog-close" data-close-dialog>×</button></div>
<label>متن نمایشی<input name="title" maxlength="120" required></label>
<label>نوع پیوند<select name="link_type" data-link-type><option value="static">ثابت</option><option value="dynamic">پویا؛ انتخاب برگه</option></select></label>
<label data-static-url>نشانی پیوند<input name="url" maxlength="2048" dir="ltr" placeholder="/about-us/" required></label>
<label data-dynamic-page>انتخاب برگه<select name="content_id" disabled><option value="">انتخاب برگه منتشرشده</option><?php foreach ($publishedPages as $page): ?><option value="<?= (int) $page['id'] ?>"><?= cms_escape((string) $page['title']) ?></option><?php endforeach; ?></select></label>
<label>زیرمجموعه<select name="parent_id"><option value="">پیوند اصلی</option><?php foreach ($parentOptions as $option): ?><option value="<?= (int) $option['id'] ?>"><?= cms_escape((string) $option['title']) ?></option><?php endforeach; ?></select></label>
<label>باز شدن پیوند<select name="target"><option value="_self">همان پنجره</option><option value="_blank">پنجره جدید</option></select></label>
<div class="dialog-actions"><button class="primary" type="submit">افزودن به منو</button></div>
</form>
</dialog>
</div>
<section class="menu-html-editor">
<div class="items-heading"><div><h3>ساختار HTML منو</h3><p class="hint">می‌توانید ساختار اختصاصی منو را وارد کنید و پیش‌نمایش آن را ببینید.</p></div></div>
<form method="post" id="menu-html-form" class="menu-html-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="save_html"><input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>">
<textarea name="custom_html" data-menu-html hidden><?= cms_escape($menuSourceHtml) ?></textarea>
<input type="hidden" name="source_json" value="<?= cms_escape($menuSourceText) ?>" disabled>
<div class="builder" data-content-builder data-builder-raw-html data-preview-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-preview.php') ?>" data-media-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/media-picker.php') ?>" data-section-library-url="<?= cms_escape(CMS_BASE_PATH . '/admin/section-library.php') ?>" data-icon-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/icon-picker.php') ?>" data-theme-base="<?= cms_escape(cms_theme_base_url()) ?>" data-cms-base="<?= cms_escape(CMS_BASE_PATH) ?>" data-cms-version="<?= cms_escape(CMS_VERSION) ?>" aria-label="صفحه‌ساز منو">
<label class="builder-html-label" hidden><textarea data-html-source class="builder-html-source" dir="ltr" spellcheck="false" autocapitalize="off" aria-label="ویرایش کد HTML منو"><?= cms_escape($menuSourceHtml) ?></textarea></label>
<div class="builder-unified-preview" data-unified-preview-container><iframe data-unified-preview-frame title="پیش‌نمایش یکپارچه منو" referrerpolicy="no-referrer" sandbox="allow-same-origin" scrolling="no"></iframe></div>
</div>
</form>
</section>

</section>
<?php endif; ?>
</main>
</body>
</html>
