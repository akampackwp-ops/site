<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_repository.php';

$actor = cms_require_permission('content.manage');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$type = $_GET['type'] ?? 'page';
if (!is_string($type) || !in_array($type, ['page', 'article'], true)) {
    $type = 'page';
}
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = $page !== false && $page > 0 && $page <= 33334 ? $page : 1;
$limit = 30;
$items = cms_content_repository_list(cms_auth_db(), $type, $limit, ($page - 1) * $limit);
$created = ($_GET['created'] ?? null) === '1';
$updated = ($_GET['updated'] ?? null) === '1';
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
<?php if ($created): ?><div class="notice ok">پیش‌نویس با موفقیت ایجاد شد.</div><?php endif; ?>
<?php if ($updated): ?><div class="notice ok">پیش‌نویس با موفقیت ذخیره شد.</div><?php endif; ?>
<div class="content-toolbar">
<nav class="content-tabs" aria-label="نوع محتوا">
<a class="<?= $type === 'page' ? 'selected' : '' ?>" href="<?= cms_escape(CMS_BASE_PATH . '/admin/content.php?type=page') ?>">برگه‌ها</a>
<a class="<?= $type === 'article' ? 'selected' : '' ?>" href="<?= cms_escape(CMS_BASE_PATH . '/admin/content.php?type=article') ?>">مقالات</a>
</nav>
<a class="primary" href="<?= cms_escape(CMS_BASE_PATH . '/admin/content-create.php?type=' . $type) ?>">ایجاد <?= $type === 'page' ? 'برگه' : 'مقاله' ?> جدید</a>
</div>
<section class="panel">
<div class="table-wrap">
<table>
<thead><tr><th scope="col">عنوان</th><th scope="col">نشانی</th><th scope="col">وضعیت</th><th scope="col">آخرین تغییر</th><th scope="col">عملیات</th></tr></thead>
<tbody>
<?php foreach ($items as $item): ?>
<tr>
<th scope="row"><?= cms_escape((string) $item['title']) ?></th>
<td dir="ltr"><?= cms_escape((string) $item['slug']) ?></td>
<td><?= $item['status'] === 'draft' ? 'پیش‌نویس' : ($item['status'] === 'published' ? 'منتشرشده' : 'بایگانی') ?></td>
<td><?= cms_escape((string) $item['updated_at']) ?></td>
<td><?php if ($item['status'] === 'draft'): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/content-edit.php?id=' . rawurlencode((string) $item['public_id'])) ?>">ویرایش پیش‌نویس</a><?php else: ?>—<?php endif; ?></td>
</tr>
<?php endforeach; ?>
<?php if ($items === []): ?><tr><td colspan="5">هنوز محتوایی در این بخش ثبت نشده است.</td></tr><?php endif; ?>
</tbody>
</table>
</div>
<?php if ($page > 1 || count($items) === $limit): ?>
<nav class="pagination" aria-label="صفحه‌بندی">
<?php if ($page > 1): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/content.php?type=' . $type . '&page=' . ($page - 1)) ?>">صفحه قبل</a><?php endif; ?>
<span>صفحه <?= (int) $page ?></span>
<?php if (count($items) === $limit): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/content.php?type=' . $type . '&page=' . ($page + 1)) ?>">صفحه بعد</a><?php endif; ?>
</nav>
<?php endif; ?>
</section>
</main>
</body>
</html>
