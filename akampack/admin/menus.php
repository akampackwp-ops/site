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
        'create_menu' => ['csrf', 'action', 'name', 'slug'],
        'status' => ['csrf', 'action', 'menu_id', 'status'],
        'add_item' => ['csrf', 'action', 'menu_id', 'title', 'url', 'target', 'parent_id', 'link_type', 'content_id'],
        'update_item' => ['csrf', 'action', 'menu_id', 'item_id', 'title', 'url', 'target', 'status', 'sort_order', 'link_type', 'content_id'],
        'delete_item' => ['csrf', 'action', 'menu_id', 'item_id', 'confirm_delete'],
        'save_html' => ['csrf', 'action', 'menu_id', 'custom_html', 'overlay_enabled', 'sticky_enabled'],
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
        if ($action === 'create_menu') {
            $id = cms_menu_repository_create($pdo, $_POST['name'] ?? null, $_POST['slug'] ?? null);
            $pdo->commit();
            cms_security_audit_log('menu_created', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'menu:' . (string) $id);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id, true, 303);
            exit;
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
            if ($navigationAppearanceReady) {
                $overlay = $_POST['overlay_enabled'] ?? '0';
                $sticky = $_POST['sticky_enabled'] ?? '0';
                if (!in_array($overlay, ['0', '1'], true) || !in_array($sticky, ['0', '1'], true)
                    || ($overlay === '1' && $sticky === '1')) {
                    throw new InvalidArgumentException('فقط یکی از حالت‌های منوی پوششی یا چسبان را می‌توانید فعال کنید.');
                }
                $saveAppearance = $pdo->prepare(
                    'UPDATE site_menus SET overlay_enabled = :overlay_enabled, sticky_enabled = :sticky_enabled WHERE id = :id'
                );
                $saveAppearance->execute([
                    'overlay_enabled' => (int) $overlay,
                    'sticky_enabled' => (int) $sticky,
                    'id' => $id,
                ]);
                cms_menu_repository_notify_multilingual($pdo);
            }
            $pdo->commit();
            cms_security_audit_log('menu_html_and_appearance_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'menu:' . (string) $id);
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
$selected = $selectedId > 0 ? cms_menu_repository_find($pdo, $selectedId) : ($menus[0] ?? null);
if ($selectedId === 0 && is_array($selected)) {
    $selectedId = (int) $selected['id'];
}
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
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/page-editor.css?v=shared-editor-frame-1-20261222')) ?>">

<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/menus.css?v=menu-display-controls-2-20261223')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/builder.css?v=menu-builder-7-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/page-builder-workspace.css?v=page-builder-workspace-1-20261221')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/visual-preview.js?v=shared-preview-21')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/builder.js?v=page-builder-shared-1-20261222')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/menus.js?v=menu-display-save-2-20261223')) ?>" defer></script>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/editor-workspace.css?v=workspace-8-20261223')) ?>">
</head>
<body class="page-editor menu-builder-page">
<header class="page-workbar menu-topbar">
<div class="page-intro"><div class="page-intro-copy"><h1><?= is_array($selected) ? cms_escape((string) $selected['name']) : 'مدیریت منو' ?></h1></div><form class="menu-select-tool" method="get" action="<?= cms_escape(CMS_BASE_PATH . '/admin/menus.php') ?>"><select id="menu-select" name="id" aria-label="انتخاب منو"><option value="">انتخاب منو</option><?php foreach ($menus as $menu): ?><option value="<?= (int) $menu['id'] ?>"<?= (int) $menu['id'] === $selectedId ? ' selected' : '' ?>><?= cms_escape((string) $menu['name']) ?></option><?php endforeach; ?></select></form><?php if (is_array($selected)): ?><fieldset class="menu-display-options menu-topbar-display"><legend>نمایش منو</legend><label class="menu-display-option"><input type="hidden" form="menu-html-form" name="overlay_enabled" value="0"<?= !$navigationAppearanceReady ? ' disabled' : '' ?>><input type="checkbox" form="menu-html-form" name="overlay_enabled" value="1"<?= !empty($selected['overlay_enabled']) ? ' checked' : '' ?><?= !$navigationAppearanceReady ? ' disabled' : '' ?>><span>پوششی</span></label><label class="menu-display-option"><input type="hidden" form="menu-html-form" name="sticky_enabled" value="0"<?= !$navigationAppearanceReady ? ' disabled' : '' ?>><input type="checkbox" form="menu-html-form" name="sticky_enabled" value="1"<?= !empty($selected['sticky_enabled']) ? ' checked' : '' ?><?= !$navigationAppearanceReady ? ' disabled' : '' ?>><span>چسبان</span></label><?php if (!$navigationAppearanceReady): ?><small class="menu-display-notice">نیازمند اجرای مهاجرت دیتابیس ۰۱۹</small><?php endif; ?></fieldset><?php endif; ?></div>
<div class="page-workbar-tools">
<?php if (is_array($selected)): ?>
<div class="page-workbar-actions">
<a class="page-tool-icon" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>" aria-label="بازگشت" title="بازگشت">←</a>
<button type="submit" form="menu-html-form" class="primary page-publish menu-update-button" data-menu-update>بروزرسانی</button>
</div>
<div class="page-mode" role="group" aria-label="حالت ویرایش"><button type="button" data-mode-visual aria-pressed="true">دیداری</button><button type="button" data-mode-code aria-pressed="false">کد HTML</button></div>
<?php else: ?><button type="button" class="primary page-publish" data-open-dialog="create-menu">افزودن منو</button><?php endif; ?>
</div>
</header>
<main class="menu-workspace">

<?php if ($error !== ''): ?><div class="notice" role="alert"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="notice ok" role="status"><?= cms_escape($success) ?></div><?php endif; ?>
<?php if (!is_array($selected)): ?><section class="panel menu-empty-state"><h2>هنوز منویی ساخته نشده است</h2><p class="hint">برای شروع، یک منو بسازید؛ سپس نوشته‌ها و پیوندهای آن را در همین صفحه ویرایش کنید.</p><button type="button" class="primary" data-open-dialog="create-menu">ساخت اولین منو</button></section><?php endif; ?>
<dialog class="menu-dialog" id="create-menu">
<form method="post" class="menu-form dialog-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="create_menu">
<div class="dialog-heading"><div><p class="eyebrow">مدیریت فهرست‌ها</p><h3>ساخت منوی جدید</h3></div><button type="button" class="dialog-close" data-close-dialog>×</button></div>
<label>نام منو<input name="name" maxlength="120" placeholder="منوی اصلی" required></label>
<label>شناسه لاتین<input name="slug" minlength="3" maxlength="64" pattern="[a-z][a-z0-9_-]{2,63}" dir="ltr" placeholder="primary-menu" required><small class="hint">با حرف کوچک لاتین شروع شود؛ فقط حروف کوچک، عدد، خط تیره و زیرخط.</small></label>
<div class="dialog-actions"><button type="submit" class="primary">ساخت منو</button></div>
</form>
</dialog>
<?php if (is_array($selected)): ?>
<section class="menu-editor">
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
<form method="post" id="menu-html-form" class="menu-html-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="save_html"><input type="hidden" name="menu_id" value="<?= (int) $selected['id'] ?>">
<?php if ($navigationAppearanceReady): ?>
<?php endif; ?>
<textarea name="custom_html" data-menu-html hidden><?= cms_escape($menuSourceHtml) ?></textarea>
<input type="hidden" name="source_json" value="<?= cms_escape($menuSourceText) ?>" disabled>
<div class="builder" data-content-builder data-builder-raw-html data-preview-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-preview.php') ?>" data-media-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/media-picker.php') ?>" data-section-library-url="<?= cms_escape(CMS_BASE_PATH . '/admin/section-library.php') ?>" data-icon-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/icon-picker.php') ?>" data-theme-base="<?= cms_escape(cms_theme_base_url()) ?>" data-cms-base="<?= cms_escape(CMS_BASE_PATH) ?>" data-cms-version="<?= cms_escape(CMS_VERSION) ?>" aria-label="صفحه‌ساز منو">
<label class="builder-html-label" hidden><textarea data-html-source class="builder-html-source" dir="ltr" spellcheck="false" autocapitalize="off" aria-label="ویرایش کد HTML منو"><?= cms_escape($menuSourceHtml) ?></textarea></label>
<div class="builder-unified-preview" data-unified-preview-container><iframe data-unified-preview-frame title="پیش‌نمایش یکپارچه منو" referrerpolicy="no-referrer" sandbox="allow-same-origin" scrolling="no"></iframe></div>
</div>
</form>
</section>
<?php endif; ?>
</main>
</body>
</html>
