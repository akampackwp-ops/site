<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/ui.php';
require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/content_repository.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('content.manage');

$type = $_GET['type'] ?? 'page';
if (!is_string($type) || !in_array($type, ['page', 'article'], true)) {
    $type = 'page';
}
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = $page !== false && $page > 0 && $page <= 33334 ? $page : 1;
$limit = 30;
$search = $_GET['q'] ?? '';
if (!is_string($search)) {
    $search = '';
}
$search = trim($search);
if (preg_match('//u', $search) !== 1 || (function_exists('mb_strlen') ? mb_strlen($search, 'UTF-8') : strlen($search)) > 120) {
    $search = '';
}
$status = $_GET['status'] ?? 'all';
if (!is_string($status) || !in_array($status, ['all', 'draft', 'published', 'archived'], true)) {
    $status = 'all';
}
$pdo = cms_auth_db();
$totalItems = cms_content_repository_count($pdo, $type, $search, $status);
$totalPages = max(1, (int) ceil($totalItems / $limit));
$page = min($page, $totalPages);
$items = cms_content_repository_list($pdo, $type, $limit, ($page - 1) * $limit, $search, $status);
$listPath = $type === 'page' ? 'pages.php' : 'articles.php';
$listUrl = CMS_BASE_PATH . '/admin/' . $listPath
    . '?status=' . rawurlencode($status) . '&q=' . rawurlencode($search);
$notice = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    ? cms_content_admin_flash_take($_SESSION)
    : null;
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $type === 'page' ? 'مدیریت برگه‌ها' : 'مدیریت مقالات' ?></title>
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/admin-common.css') ?>">
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/content.css') ?>">
</head>
<body>
<main>
<header>
<h1><?= $type === 'page' ? 'مدیریت برگه‌ها' : 'مدیریت مقالات' ?></h1>
<a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">بازگشت به داشبورد</a>
</header>
<?php if ($notice === 'created'): ?><div class="notice ok" role="status">پیش‌نویس با موفقیت ایجاد شد.</div><?php elseif ($notice === 'updated'): ?><div class="notice ok" role="status">پیش‌نویس با موفقیت ذخیره شد.</div><?php elseif ($notice === 'archived'): ?><div class="notice ok" role="status">محتوا بایگانی شد.</div><?php elseif ($notice === 'restored'): ?><div class="notice ok" role="status">محتوا به پیش‌نویس بازگردانده شد.</div><?php elseif ($notice === 'published'): ?><div class="notice ok" role="status">محتوا منتشر شد.</div><?php elseif ($notice === 'unpublished'): ?><div class="notice ok" role="status">محتوا از انتشار خارج شد.</div><?php endif; ?>
<div class="content-toolbar">
<a class="primary" href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . ($type === 'page' ? 'page-create.php' : 'article-create.php')) ?>"> <?= cms_ui_icon('plus') ?>ایجاد <?= $type === 'page' ? 'برگه' : 'مقاله' ?> جدید</a>
</div>
<form class="content-filters" method="get" action="<?= cms_escape(CMS_BASE_PATH . '/admin/' . $listPath) ?>">
<label>جست‌وجو در <?= $type === 'article' ? 'عنوان مقاله' : 'عنوان یا نشانی' ?><input type="search" name="q" maxlength="120" value="<?= cms_escape($search) ?>" placeholder="<?= $type === 'article' ? 'عنوان مقاله' : 'عنوان یا slug' ?>"></label>
<label>وضعیت<select name="status"><option value="all"<?= $status === 'all' ? ' selected' : '' ?>>همه وضعیت‌ها</option><option value="draft"<?= $status === 'draft' ? ' selected' : '' ?>>پیش‌نویس</option><option value="published"<?= $status === 'published' ? ' selected' : '' ?>>منتشرشده</option><option value="archived"<?= $status === 'archived' ? ' selected' : '' ?>>بایگانی</option></select></label>
<button class="secondary" type="submit">اعمال فیلتر</button>
<a class="clear-filter" href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . $listPath) ?>">پاک‌کردن</a>
</form>
<section class="panel">
<p class="content-summary" role="status" aria-live="polite">تعداد <?= (int) $totalItems ?> مورد<?= $totalItems > 0 ? ' · صفحه ' . (int) $page . ' از ' . (int) $totalPages : '' ?></p>
<div class="table-wrap">
<table>
<thead><tr><th scope="col">عنوان</th><th scope="col">نشانی</th><th scope="col">وضعیت</th><th scope="col">تاریخ</th><th scope="col">عملیات</th></tr></thead>
<tbody>
<?php foreach ($items as $item): ?>
<tr>
<th scope="row"><?= cms_escape((string) $item['title']) ?></th>
<td dir="ltr"><?= cms_escape((string) $item['slug']) ?></td>
<td><?= $item['status'] === 'draft' ? 'پیش‌نویس' : ($item['status'] === 'published' ? 'منتشرشده' : 'بایگانی') ?></td>
<td><?= cms_escape((string) ($item['status'] === 'published' ? ($item['published_at'] ?? $item['updated_at']) : $item['updated_at'])) ?></td>
<td class="content-actions">
<?php if ($item['status'] === 'draft'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . ($type === 'page' ? 'page-edit.php' : 'article-edit.php') . '?id=' . rawurlencode((string) $item['public_id'])) ?>"> <?= cms_ui_icon('pencil') ?>ویرایش پیش‌نویس</a>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/content-status.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $item['public_id']) ?>">
<input type="hidden" name="content_type" value="<?= cms_escape($type) ?>">
<input type="hidden" name="expected_hash" value="<?= cms_escape((string) $item['source_hash']) ?>">
<input type="hidden" name="action" value="publish">
<button class="text-action" type="submit"> <?= cms_ui_icon('eye') ?>انتشار</button></form>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/content-status.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $item['public_id']) ?>">
<input type="hidden" name="content_type" value="<?= cms_escape($type) ?>">
<input type="hidden" name="expected_hash" value="<?= cms_escape((string) $item['source_hash']) ?>">
<input type="hidden" name="action" value="archive">
<button class="text-action" type="submit"> <?= cms_ui_icon('archive') ?>بایگانی</button></form>
<?php elseif ($item['status'] === 'archived'): ?>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/content-status.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $item['public_id']) ?>">
<input type="hidden" name="content_type" value="<?= cms_escape($type) ?>">
<input type="hidden" name="expected_hash" value="<?= cms_escape((string) $item['source_hash']) ?>">
<input type="hidden" name="action" value="restore">
<button class="text-action" type="submit"> <?= cms_ui_icon('rotate-ccw') ?>بازگردانی به پیش‌نویس</button></form>
<?php elseif ($item['status'] === 'published'): ?>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/content-status.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $item['public_id']) ?>">
<input type="hidden" name="content_type" value="<?= cms_escape($type) ?>">
<input type="hidden" name="expected_hash" value="<?= cms_escape((string) $item['source_hash']) ?>">
<input type="hidden" name="action" value="unpublish">
<button class="text-action" type="submit"> <?= cms_ui_icon('rotate-ccw') ?>خروج از انتشار</button></form>
<?php else: ?>—<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
<?php if ($items === []): ?><tr><td colspan="5"><?= ($search !== '' || $status !== 'all') ? 'محتوایی با فیلترهای انتخاب‌شده پیدا نشد.' : 'هنوز محتوایی در این بخش ثبت نشده است.' ?></td></tr><?php endif; ?>
</tbody>
</table>
</div>
<?php if ($totalPages > 1): ?>
<nav class="pagination" aria-label="صفحه‌بندی">
<?php if ($page > 1): ?><a href="<?= cms_escape($listUrl . '&page=' . ($page - 1)) ?>">صفحه قبل</a><?php endif; ?>
<span>صفحه <?= (int) $page ?> از <?= (int) $totalPages ?></span>
<?php if ($page < $totalPages): ?><a href="<?= cms_escape($listUrl . '&page=' . ($page + 1)) ?>">صفحه بعد</a><?php endif; ?>
</nav>
<?php endif; ?>
</section>
</main>
</body>
</html>
