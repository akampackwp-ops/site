<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/menu_repository.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/content_revisions.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('menus.manage');
$isAjaxRequest = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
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
        if ($isAjaxRequest) cms_admin_json_response(false, 'فیلدهای درخواست مدیریت منو معتبر نیستند.', 400);
        http_response_code(400);
        exit('فیلدهای درخواست مدیریت منو معتبر نیستند.');
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log('menu_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    if ($isAjaxRequest && ($_POST['action'] ?? '') === 'save_html') cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}

$pdo = cms_auth_db();
$navigationAppearanceReady = cms_menu_repository_appearance_ready($pdo);
$error = '';
$success = '';
$errorStatus = 500;
$selectedId = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
$selectedId = is_int($selectedId) && $selectedId > 0 ? $selectedId : 0;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? null;
    try {
        $pdo->beginTransaction();
        if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'menus.manage')) {
            throw new RuntimeException('Menu-management permission was revoked.');
        }
        $revisionMenuId = filter_var($_POST['menu_id'] ?? 0, FILTER_VALIDATE_INT);
        $revisionBefore = is_int($revisionMenuId) && $revisionMenuId > 0
            ? cms_menu_repository_find($pdo, $revisionMenuId) : null;
        if ($action === 'create_menu') {
            $id = cms_menu_repository_create($pdo, $_POST['name'] ?? null, $_POST['slug'] ?? null);
            $pdo->commit();
            if (function_exists('cms_multilingual_build_shared_chrome')) {
                try { cms_multilingual_build_shared_chrome($pdo, 'fa', true); } catch (Throwable $syncException) { error_log('Persian menu shared HTML rebuild failed: ' . $syncException->getMessage()); }
            }
            if (is_array($revisionBefore) && is_int($revisionMenuId) && $revisionMenuId > 0) {
                cms_content_revisions_push('menu', (string) $revisionMenuId, $revisionBefore);
            }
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
            if (function_exists('cms_multilingual_build_shared_chrome')) {
                try { cms_multilingual_build_shared_chrome($pdo, 'fa', true); } catch (Throwable $syncException) { error_log('Persian menu shared HTML rebuild failed: ' . $syncException->getMessage()); }
            }
            if (is_array($revisionBefore) && is_int($revisionMenuId) && $revisionMenuId > 0) {
                cms_content_revisions_push('menu', (string) $revisionMenuId, $revisionBefore);
            }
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
            if (function_exists('cms_multilingual_build_shared_chrome')) {
                try { cms_multilingual_build_shared_chrome($pdo, 'fa', true); } catch (Throwable $syncException) { error_log('Persian menu shared HTML rebuild failed: ' . $syncException->getMessage()); }
            }
            if (is_array($revisionBefore) && is_int($revisionMenuId) && $revisionMenuId > 0) {
                cms_content_revisions_push('menu', (string) $revisionMenuId, $revisionBefore);
            }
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
            if (function_exists('cms_multilingual_build_shared_chrome')) {
                try { cms_multilingual_build_shared_chrome($pdo, 'fa', true); } catch (Throwable $syncException) { error_log('Persian menu shared HTML rebuild failed: ' . $syncException->getMessage()); }
            }
            if (is_array($revisionBefore) && is_int($revisionMenuId) && $revisionMenuId > 0) {
                cms_content_revisions_push('menu', (string) $revisionMenuId, $revisionBefore);
            }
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
            if (function_exists('cms_multilingual_build_shared_chrome')) {
                try { cms_multilingual_build_shared_chrome($pdo, 'fa', true); } catch (Throwable $syncException) { error_log('Persian menu shared HTML rebuild failed: ' . $syncException->getMessage()); }
            }
            if (is_array($revisionBefore) && is_int($revisionMenuId) && $revisionMenuId > 0) {
                cms_content_revisions_push('menu', (string) $revisionMenuId, $revisionBefore);
            }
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
                ) {
                throw new InvalidArgumentException('تنظیمات نمایش منو معتبر نیست.');
            }
            if ($overlay === '1' && $sticky === '1') {
                throw new InvalidArgumentException('حالت پوششی و چسبان را هم‌زمان فعال نکنید.');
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
            if (function_exists('cms_multilingual_build_shared_chrome')) {
                try { cms_multilingual_build_shared_chrome($pdo, 'fa', true); } catch (Throwable $syncException) { error_log('Persian menu shared HTML rebuild failed: ' . $syncException->getMessage()); }
            }
            if (is_array($revisionBefore) && is_int($revisionMenuId) && $revisionMenuId > 0) {
                cms_content_revisions_push('menu', (string) $revisionMenuId, $revisionBefore);
            }
            cms_security_audit_log('menu_appearance_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'menu:' . (string) $id);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&appearance_saved=1', true, 303);
            exit;
        }
        if ($action === 'save_html') {
            $id = filter_var($_POST['menu_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) {
                $id = cms_menu_repository_create($pdo, 'منوی اصلی', 'primary');
            }
            if (!cms_menu_repository_update_html($pdo, $id, $_POST['custom_html'] ?? null)) {
                throw new InvalidArgumentException('HTML منو ذخیره نشد یا منوی موردنظر پیدا نشد.');
            }
            cms_menu_repository_set_status($pdo, $id, 'published');
            $primaryMenuSetting = $pdo->prepare('UPDATE site_settings SET primary_menu_slug = :slug WHERE id = 1');
            $primaryMenuSetting->execute(['slug' => 'primary']);
            if ($navigationAppearanceReady) {
                $overlay = $_POST['overlay_enabled'] ?? '0';
                $sticky = $_POST['sticky_enabled'] ?? '0';
                if (!in_array($overlay, ['0', '1'], true) || !in_array($sticky, ['0', '1'], true)
                    ) {
                    throw new InvalidArgumentException('تنظیمات نمایش منو معتبر نیست.');
                }
                if ($overlay === '1' && $sticky === '1') {
                    throw new InvalidArgumentException('حالت پوششی و چسبان را هم‌زمان فعال نکنید.');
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
            if (function_exists('cms_multilingual_build_shared_chrome')) {
                try { cms_multilingual_build_shared_chrome($pdo, 'fa', true); } catch (Throwable $syncException) { error_log('Persian menu shared HTML rebuild failed: ' . $syncException->getMessage()); }
            }
            if (is_array($revisionBefore) && is_int($revisionMenuId) && $revisionMenuId > 0) {
                cms_content_revisions_push('menu', (string) $revisionMenuId, $revisionBefore);
            }
            cms_security_audit_log('menu_html_and_appearance_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'menu:' . (string) $id);
            if ($isAjaxRequest) cms_admin_json_response(true, 'منو ذخیره شد.', 200, ['menu_id' => $id, 'redirect' => CMS_BASE_PATH . '/admin/menus.php?id=' . $id]);
            header('Location: ' . CMS_BASE_PATH . '/admin/menus.php?id=' . $id . '&html_saved=1', true, 303);
            exit;
        }
        throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $exception->getMessage();
        $errorStatus = 422;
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
if ($isAjaxRequest && ($_POST['action'] ?? '') === 'save_html' && $error !== '') {
    cms_admin_json_response(false, $error, $errorStatus);
}

if (isset($_GET['updated'])) { $success = 'وضعیت منو به‌روزرسانی شد.'; }
elseif (isset($_GET['item_added'])) { $success = 'پیوند به منو اضافه شد.'; }
elseif (isset($_GET['item_deleted'])) { $success = 'پیوند حذف شد.'; }
elseif (isset($_GET['item_updated'])) { $success = 'تنظیمات پیوند ذخیره شد.'; }
elseif (isset($_GET['html_saved'])) { $success = 'HTML منو ذخیره شد.'; }
elseif (isset($_GET['appearance_saved'])) { $success = 'نحوه نمایش منو ذخیره شد.'; }

$menus = cms_menu_repository_list($pdo);
if ($menus === []) {
    $createdMenuId = cms_menu_repository_create($pdo, 'منوی اصلی', 'primary');
    if ($createdMenuId < 1) {
        throw new RuntimeException('ساخت منوی اولیه انجام نشد.');
    }
    $menus = cms_menu_repository_list($pdo);
}
$selectedId = $selectedId > 0 ? $selectedId : (int) ($menus[0]['id'] ?? 0);
$selected = $selectedId > 0 ? cms_menu_repository_find($pdo, $selectedId) : null;
if ($selectedId > 0 && $selected === null) {
    http_response_code(404);
}
$parentOptions = $selected['items'] ?? [];
$publishedPages = cms_content_repository_list($pdo, 'page', 100, 0, '', 'published');
$menuPreviewHtml = '';
if (is_array($selected)) {
    $menuPreviewHtml = '<ul>';
    foreach (($selected['items'] ?? []) as $previewItem) {
        if (($previewItem['parent_id'] ?? null) !== null) continue;
        $previewUrl = (string) $previewItem['url'];
        if (str_starts_with($previewUrl, '/') && !str_starts_with($previewUrl, '//')) $previewUrl = rtrim(CMS_BASE_PATH, '/') . $previewUrl;
        $target = ($previewItem['target'] ?? '_self') === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
        $menuPreviewHtml .= '<li><a href="' . cms_escape($previewUrl) . '"' . $target . '>' . cms_escape((string) $previewItem['title']) . '</a></li>';
    }
    $menuPreviewHtml .= '</ul>';
}
$menuSourceHtml = is_array($selected) && is_string($selected['custom_html'] ?? null) && trim($selected['custom_html']) !== ''
    ? (string) $selected['custom_html'] : ($menuPreviewHtml !== '' ? $menuPreviewHtml : '<ul><li><a href="/">خانه</a></li><li><a href="/about/">درباره ما</a></li><li><a href="/contact/">تماس با ما</a></li></ul>');
$menuSourceText = json_encode(['sections' => $menuSourceHtml !== '' ? [['type' => 'html', 'html' => $menuSourceHtml]] : []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت منو</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/visual-editor-base.css?v=visual-editor-tokens-2-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/page-editor.css?v=editor-close-position-3-20261226')) ?>">

<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/menus.css?v=menu-display-icons-3-20261223')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/footer-builder.css?v=save-width-2-20261223')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=4-20261223')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/builder.css?v=section-tool-icons-refined-1-20261226')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/page-builder-workspace.css?v=page-builder-workspace-1-20261221')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/visual-preview.js?v=shared-preview-22')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/builder.js?v=target-blank-preview-2-20261228')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js?v=2-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/menu-save.js?v=menu-ajax-1-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/content-transfer.js?v=metadata-restore-1-20261226')) ?>" defer></script>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/editor-workspace.css?v=workspace-9-20261223')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/revision-history.css?v=2')) ?>">
</head>
<body class="page-editor footer-builder-page menu-builder-page">
<header class="page-workbar editor-workbar menu-topbar">
<div class="page-intro"><div class="page-intro-copy"><h1><?= is_array($selected) ? cms_escape((string) $selected['name']) : 'مدیریت منو' ?></h1></div><div class="menu-display-controls"><label class="menu-display-option"><input type="hidden" form="menu-html-form" name="overlay_enabled" value="0"<?= !$navigationAppearanceReady ? ' disabled' : '' ?>><input type="checkbox" form="menu-html-form" name="overlay_enabled" value="1"<?= is_array($selected) && !empty($selected['overlay_enabled']) ? ' checked' : '' ?><?= !$navigationAppearanceReady ? ' disabled' : '' ?>><span>پوششی</span></label><label class="menu-display-option"><input type="hidden" form="menu-html-form" name="sticky_enabled" value="0"<?= !$navigationAppearanceReady ? ' disabled' : '' ?>><input type="checkbox" form="menu-html-form" name="sticky_enabled" value="1"<?= is_array($selected) && !empty($selected['sticky_enabled']) ? ' checked' : '' ?><?= !$navigationAppearanceReady ? ' disabled' : '' ?>><span>چسبان</span></label><?php if (!$navigationAppearanceReady): ?><span class="menu-migration-hint" title="از پوشه akampack دستور php bin/migrate.php --apply را اجرا کنید.">برای فعال‌شدن تنظیمات نمایش، بروزرسانی ساختار دیتابیس لازم است.</span><?php endif; ?></div></div>
<div class="page-workbar-tools">
<div class="page-workbar-actions">
<button type="button" class="page-tool-icon" data-revision-history data-revision-type="menu" data-revision-url="<?= cms_escape(CMS_BASE_PATH . '/admin/revisions.php') ?>" aria-label="تاریخچه تغییرات" title="تاریخچه تغییرات"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 2.64-6.36L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/></svg></button>
<button type="button" class="page-tool-icon" data-content-transfer data-transfer-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-transfer.php') ?>" data-transfer-type="menu" aria-label="انتقال محتوا" title="انتقال محتوا"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 7h11m-4-4 4 4-4 4"/><path d="M16 17H5m4-4-4 4 4 4"/></svg></button><a class="page-tool-icon editor-close" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>" data-editor-close aria-label="بستن" title="بستن">×</a>
<button type="submit" form="menu-html-form" class="primary page-publish menu-update-button" data-menu-update data-save-indicator>بروزرسانی</button>
</div>
<div class="page-mode" role="group" aria-label="حالت ویرایش"><button type="button" data-mode-visual aria-pressed="true">دیداری</button><button type="button" data-mode-code aria-pressed="false">کد HTML</button></div>
</div>
</header>
<main class="menu-workspace">

<?php if ($error !== ''): ?><div class="notice" role="alert"><?= cms_escape($error) ?></div><?php endif; ?>

<section class="menu-editor">
<form method="post" id="menu-html-form" class="menu-html-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_html">
<input type="hidden" name="menu_id" value="<?= is_array($selected) ? (int) $selected['id'] : 0 ?>">
<input type="hidden" name="source_json" value="<?= cms_escape($menuSourceText) ?>" disabled>
<textarea name="custom_html" data-menu-html hidden><?= cms_escape($menuSourceHtml) ?></textarea>
<div class="builder" data-content-builder data-builder-raw-html data-preview-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-preview.php') ?>" data-media-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/media-picker.php') ?>" data-icon-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/icon-picker.php') ?>" data-theme-base="<?= cms_escape(cms_theme_base_url()) ?>" data-cms-base="<?= cms_escape(CMS_BASE_PATH) ?>" data-cms-version="<?= cms_escape(CMS_VERSION) ?>" aria-label="صفحه‌ساز منو">
<label class="builder-html-label" hidden><textarea data-html-source class="builder-html-source" dir="ltr" spellcheck="false" autocapitalize="off" aria-label="ویرایش کد HTML منو"><?= cms_escape($menuSourceHtml) ?></textarea></label>
<div class="builder-unified-preview" data-unified-preview-container><iframe data-unified-preview-frame title="پیش‌نمایش یکپارچه منو" referrerpolicy="no-referrer" sandbox="allow-same-origin" scrolling="no"></iframe></div>
</div>
</form>
</section>
</main>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/editor-close.js?v=editor-close-1-20261226')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/revision-history.js?v=3')) ?>" defer></script>
</body>
</html>
