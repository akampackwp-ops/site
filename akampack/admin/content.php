<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/ui.php';
require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$allowedQueryKeys = ['type', 'page', 'q', 'status', 'category'];
foreach (array_keys($_GET) as $queryKey) {
    if (!is_string($queryKey) || !in_array($queryKey, $allowedQueryKeys, true)) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        exit('پارامتر درخواست معتبر نیست.');
    }
}
foreach (['type', 'page', 'q', 'status', 'category'] as $queryKey) {
    if (array_key_exists($queryKey, $_GET) && !is_string($_GET[$queryKey])) {
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        exit('مقدار پارامتر درخواست معتبر نیست.');
    }
}

$actor = cms_require_permission('content.manage');

$type = $_GET['type'] ?? 'page';
if (!in_array($type, ['page', 'article'], true)) {
    http_response_code(400);
    exit('نوع محتوای درخواستی معتبر نیست.');
}
$pageValue = $_GET['page'] ?? '1';
if (!is_string($pageValue) || preg_match('/\\A[1-9][0-9]{0,5}\\z/D', $pageValue) !== 1) {
    http_response_code(400);
    exit('شماره صفحه معتبر نیست.');
}
$page = min((int) $pageValue, 33334);
$limit = 30;
$search = trim($_GET['q'] ?? '');
if (preg_match('//u', $search) !== 1
    || (function_exists('mb_strlen') ? mb_strlen($search, 'UTF-8') : strlen($search)) > 120
    || preg_match('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/', $search) === 1) {
    http_response_code(400);
    exit('عبارت جست‌وجو معتبر نیست.');
}
$status = $_GET['status'] ?? 'all';
if (!in_array($status, ['all', 'draft', 'published', 'archived'], true)) {
    http_response_code(400);
    exit('فیلتر وضعیت معتبر نیست.');
}
$categoryValue = $_GET['category'] ?? '0';
if (!is_string($categoryValue) || preg_match('/\\A(?:0|[1-9][0-9]{0,18})\\z/D', $categoryValue) !== 1
    || ($type !== 'article' && $categoryValue !== '0')) {
    http_response_code(400);
    exit('فیلتر دسته‌بندی معتبر نیست.');
}
$categoryId = (int) $categoryValue;
$pdo = cms_auth_db();
if ($type === 'article') cms_content_admin_require_category_schema($pdo, $actor);
$categories = $type === 'article' ? cms_content_category_list($pdo) : [];
if ($categoryId > 0 && !in_array($categoryId, array_map(static fn (array $category): int => (int) $category['id'], $categories), true)) {
    http_response_code(400);
    exit('دسته‌بندی انتخاب‌شده وجود ندارد.');
}
$totalItems = cms_content_repository_count($pdo, $type, $search, $status, $categoryId);
$totalPages = max(1, (int) ceil($totalItems / $limit));
$page = min($page, $totalPages);
$items = cms_content_repository_list($pdo, $type, $limit, ($page - 1) * $limit, $search, $status, $categoryId);
$homepageSettings = $type === 'page' ? cms_settings_repository_get($pdo) : [];
$homepagePageId = (int) ($homepageSettings['homepage_page_id'] ?? 0);
$listPath = $type === 'page' ? 'pages.php' : 'articles.php';
$listUrl = CMS_BASE_PATH . '/admin/' . $listPath
    . '?status=' . rawurlencode($status) . '&q=' . rawurlencode($search)
    . ($categoryId > 0 ? '&category=' . $categoryId : '');
$notice = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    ? cms_content_admin_flash_take($_SESSION)
    : null;
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $type === 'page' ? 'مدیریت برگه‌ها' : 'مدیریت مقالات' ?></title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/content.css?v=duplicate-icon-state-20261226')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=5-20261223')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js?v=5-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/settings-save.js?v=2-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/content-list.js?v=page-status-duplicate-fix-20261226')) ?>" defer></script>
</head>
<body class="<?= $type === 'page' ? 'pages-list' : 'articles-list pages-list' ?>">
<?php $adminUser = $actor; $activeSection = $type === 'page' ? 'pages' : 'articles'; $adminTitle = $type === 'page' ? 'برگه‌ها' : 'مقالات'; require __DIR__ . '/layout-start.php'; ?>
<main>
<header>


</header>
<?php if ($notice === 'created'): ?><div class="notice ok" role="status">پیش‌نویس با موفقیت ایجاد شد.</div><?php elseif ($notice === 'updated'): ?><div class="notice ok" role="status">تغییرات با موفقیت ذخیره شد.</div><?php elseif ($notice === 'archived'): ?><div class="notice ok" role="status">محتوا بایگانی شد.</div><?php elseif ($notice === 'restored'): ?><div class="notice ok" role="status">محتوا به پیش‌نویس بازگردانده شد.</div><?php elseif ($notice === 'published'): ?><div class="notice ok" role="status">محتوا منتشر شد.</div><?php elseif ($notice === 'deleted'): ?><div class="notice ok" role="status">محتوا حذف شد.</div><?php elseif ($notice === 'duplicated'): ?><div class="notice ok" role="status">یک پیش‌نویس کپی از محتوا ساخته شد.</div><?php elseif ($notice === 'bulk_completed'): ?><div class="notice ok" role="status">عملیات گروهی انجام شد.</div><?php elseif ($notice === 'bulk_partial'): ?><div class="notice" role="status">بعضی موارد انجام نشدند؛ وضعیت یا نسخه آن‌ها تغییر کرده بود.</div><?php endif; ?>
<form id="<?= $type === 'page' ? 'pages-filter-form' : 'articles-filter-form' ?>" class="content-filters" method="get" action="<?= cms_escape(CMS_BASE_PATH . '/admin/' . $listPath) ?>">
<div class="pages-filter-topline">
<div class="content-summary" role="status" aria-live="polite">
<span class="content-summary-item content-summary-total"><span class="content-summary-label">مجموع <?= $type === 'page' ? 'برگه‌ها' : 'مقالات' ?></span><strong><?= (int) $totalItems ?></strong></span>
<span class="content-summary-divider" aria-hidden="true"></span>
<?php if ($totalItems > 0): ?><span class="content-summary-item content-summary-pagination"><span class="content-summary-label">صفحه جاری</span><strong><?= (int) $page ?><span class="content-summary-of">از</span><?= (int) $totalPages ?></strong></span><?php endif; ?>
</div>
<div class="pages-filter-actions">
<a class="primary content-filter-create" href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . ($type === 'page' ? 'page-edit.php' : 'article-edit.php')) ?>"><?= cms_ui_icon('plus') ?>ایجاد <?= $type === 'page' ? 'برگه' : 'مقاله' ?> جدید</a>
<?php if ($type === 'article'): ?><a class="category-manage-link" href="<?= cms_escape(CMS_BASE_PATH . '/admin/categories.php') ?>"><?= cms_ui_icon('files') ?><span>مدیریت دسته‌بندی‌ها</span></a><?php endif; ?>
</div>
</div>
</form>
<section class="panel">
<form class="content-bulk-form" method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/content-actions.php') ?>" data-content-list-form data-edit-base="<?= cms_escape(CMS_BASE_PATH . '/admin/' . ($type === 'page' ? 'page-edit.php' : 'article-edit.php')) ?>" data-status-action="<?= cms_escape(CMS_BASE_PATH . '/admin/content-status.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="content_type" value="<?= cms_escape($type) ?>">
<input type="hidden" name="return_q" value="<?= cms_escape($search) ?>">
<input type="hidden" name="return_status" value="<?= cms_escape($status) ?>">
<input type="hidden" name="return_page" value="<?= (int) $page ?>">
<input type="hidden" name="return_category" value="<?= (int) $categoryId ?>">
<div class="content-bulk-toolbar">
<div class="pages-filter-controls">
<?php if ($type === 'page'): ?>
<label><span class="visually-hidden">جست‌وجو در عنوان یا نشانی برگه</span><input form="pages-filter-form" type="search" name="q" aria-label="جست‌وجو در عنوان یا نشانی برگه" maxlength="120" value="<?= cms_escape($search) ?>" placeholder="عنوان یا نشانی برگه"></label>
<label><span class="visually-hidden">وضعیت</span><select form="pages-filter-form" name="status" aria-label="وضعیت"><option value="all"<?= $status === 'all' ? ' selected' : '' ?>>همه وضعیت‌ها</option><option value="draft"<?= $status === 'draft' ? ' selected' : '' ?>>پیش‌نویس</option><option value="published"<?= $status === 'published' ? ' selected' : '' ?>>منتشرشده</option><option value="archived"<?= $status === 'archived' ? ' selected' : '' ?>>بایگانی</option></select></label>
<button form="pages-filter-form" class="secondary" type="submit">اعمال فیلتر</button>
<?php if ($search !== '' || $status !== 'all'): ?><a class="clear-filter" href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . $listPath) ?>">پاک‌کردن</a><?php endif; ?>
<?php else: ?>
<label><span class="visually-hidden">جست‌وجو در عنوان مقاله</span><input form="articles-filter-form" type="search" name="q" aria-label="جست‌وجو در عنوان مقاله" maxlength="120" value="<?= cms_escape($search) ?>" placeholder="عنوان مقاله"></label>
<label><span class="visually-hidden">دسته‌بندی</span><select form="articles-filter-form" name="category" aria-label="دسته‌بندی"><option value="0">همه دسته‌ها</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>"<?= $categoryId === (int) $category['id'] ? ' selected' : '' ?>><?= cms_escape((string) $category['name']) ?></option><?php endforeach; ?></select></label>
<label><span class="visually-hidden">وضعیت</span><select form="articles-filter-form" name="status" aria-label="وضعیت"><option value="all"<?= $status === 'all' ? ' selected' : '' ?>>همه وضعیت‌ها</option><option value="draft"<?= $status === 'draft' ? ' selected' : '' ?>>پیش‌نویس</option><option value="published"<?= $status === 'published' ? ' selected' : '' ?>>منتشرشده</option><option value="archived"<?= $status === 'archived' ? ' selected' : '' ?>>بایگانی</option></select></label>
<button form="articles-filter-form" class="secondary" type="submit">اعمال فیلتر</button>
<?php if ($search !== '' || $status !== 'all' || $categoryId > 0): ?><a class="clear-filter" href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . $listPath) ?>">پاک‌کردن</a><?php endif; ?>
<?php endif; ?>
</div>
<label class="content-bulk-select"><span class="visually-hidden">عملیات گروهی</span>
<select name="bulk_action" aria-label="عملیات گروهی">
<option value="">انتخاب عملیات</option>
<option value="delete">حذف موارد انتخاب‌شده</option>
<option value="publish">انتشار پیش‌نویس‌ها</option>
<option value="archive">بایگانی پیش‌نویس‌ها</option>
<option value="restore">بازگردانی موارد بایگانی‌شده</option>
</select>
</label>
<button class="secondary content-bulk-submit" type="submit">اجرا</button>
</div>
<div class="table-wrap">
<table>
<thead><tr><th scope="col" class="content-select-cell"><input type="checkbox" data-select-all aria-label="انتخاب همه موارد این صفحه"></th><th scope="col">عنوان</th><th scope="col">وضعیت</th><th scope="col">تاریخ و ساعت</th><th scope="col" class="content-delete-heading"><span class="visually-hidden">عملیات</span></th></tr></thead>
<tbody>
<?php foreach ($items as $item): ?>
<?php
$editUrl = CMS_BASE_PATH . '/admin/' . ($type === 'page' ? 'page-edit.php' : 'article-edit.php') . '?id=' . rawurlencode((string) $item['public_id']);
$isSelectedHomepage = $type === 'page' && $homepagePageId > 0
    && (int) ($item['id'] ?? 0) === $homepagePageId;
$viewUrl = $item['status'] === 'published'
    ? ($isSelectedHomepage
        ? CMS_BASE_PATH . '/'
        : CMS_BASE_PATH . '/' . ($type === 'page' ? 'page/' : 'article/') . rawurlencode((string) $item['slug']) . '/')
    : CMS_BASE_PATH . '/admin/content-preview.php?id=' . rawurlencode((string) $item['public_id']);
$statusFormId = 'content-status-' . substr(hash('sha256', (string) $item['public_id']), 0, 20);
$displayDate = $item['status'] === 'published'
    ? ($item['published_at'] ?? $item['updated_at'])
    : ($item['updated_at'] ?? null);
?>
<tr data-status-form="<?= cms_escape($statusFormId) ?>">
<td class="content-select-cell"><input type="checkbox" name="selected_ids[]" value="<?= cms_escape((string) $item['public_id']) ?>" data-select-item aria-label="انتخاب <?= cms_escape((string) $item['title']) ?>"><input type="hidden" name="source_hash[<?= cms_escape((string) $item['public_id']) ?>]" value="<?= cms_escape((string) $item['source_hash']) ?>"></td>
<th scope="row" class="content-title-cell">
<a class="content-title-edit" href="<?= cms_escape($editUrl) ?>"><?= cms_ui_icon('pencil') ?><?= cms_escape((string) $item['title']) ?></a>

</th>
<td class="content-status-cell<?= $item['status'] === 'published' ? ' content-status-published' : ($item['status'] === 'draft' ? ' content-status-draft' : '') ?>"><?= $item['status'] === 'draft' ? 'پیش‌نویس' : ($item['status'] === 'published' ? 'منتشرشده' : 'بایگانی') ?>
<?php if ($item['status'] === 'draft' && $type !== 'page'): ?><button type="submit" form="<?= cms_escape($statusFormId) ?>" name="action" value="publish" class="content-status-action" data-save-indicator>انتشار</button><button type="submit" form="<?= cms_escape($statusFormId) ?>" name="action" value="archive" class="content-status-action" data-save-indicator><?= cms_ui_icon('archive') ?>بایگانی</button><?php elseif ($item['status'] === 'published' && $type !== 'page'): ?><button type="submit" form="<?= cms_escape($statusFormId) ?>" name="action" value="unpublish" class="content-status-action" data-save-indicator>لغو انتشار</button><?php elseif ($item['status'] === 'archived'): ?><button type="submit" form="<?= cms_escape($statusFormId) ?>" name="action" value="restore" class="content-status-action" data-save-indicator><?= cms_ui_icon('rotate-ccw') ?>بازیابی</button><?php endif; ?>
</td>
<td class="content-date" dir="rtl"><?= cms_escape(cms_content_admin_tehran_datetime($displayDate)) ?></td>
<td class="content-delete-cell"><button type="submit" class="content-duplicate-button" name="duplicate_one" value="<?= cms_escape((string) $item['public_id']) ?>" aria-label="تکثیر <?= cms_escape((string) $item['title']) ?>" title="تکثیر"><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h3"/></svg></button><a class="content-view-icon" href="<?= cms_escape($viewUrl) ?>" target="_blank" rel="noopener" aria-label="نمایش <?= cms_escape((string) $item['title']) ?>" title="مشاهده"><?= cms_ui_icon('eye') ?></a><button type="submit" class="content-delete-button" name="delete_one" value="<?= cms_escape((string) $item['public_id']) ?>" aria-label="حذف <?= cms_escape((string) $item['title']) ?>" title="حذف"><?= cms_ui_icon('trash') ?></button></td>
</tr>
<?php endforeach; ?>
<?php if ($items === []): ?><tr><td colspan="5"><?= ($search !== '' || $status !== 'all') ? 'محتوایی با فیلترهای انتخاب‌شده پیدا نشد.' : 'هنوز محتوایی در این بخش ثبت نشده است.' ?></td></tr><?php endif; ?>
</tbody>
</table>
</div>
</form>
<?php foreach ($items as $statusItem): ?>
<?php $statusFormId = 'content-status-' . substr(hash('sha256', (string) $statusItem['public_id']), 0, 20); ?>
<form id="<?= cms_escape($statusFormId) ?>" method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/content-status.php') ?>" hidden data-content-status-form>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $statusItem['public_id']) ?>">
<input type="hidden" name="content_type" value="<?= cms_escape($type) ?>">
<input type="hidden" name="expected_hash" value="<?= cms_escape((string) $statusItem['source_hash']) ?>">
</form>
<?php endforeach; ?>
<?php if ($totalPages > 1): ?>
<nav class="pagination" aria-label="صفحه‌بندی">
<?php if ($page > 1): ?><a href="<?= cms_escape($listUrl . '&page=' . ($page - 1)) ?>">صفحه قبل</a><?php endif; ?>
<span>صفحه <?= (int) $page ?> از <?= (int) $totalPages ?></span>
<?php if ($page < $totalPages): ?><a href="<?= cms_escape($listUrl . '&page=' . ($page + 1)) ?>">صفحه بعد</a><?php endif; ?>
</nav>
<?php endif; ?>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
