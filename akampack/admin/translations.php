<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/module_manager.php';

cms_admin_security_headers();
$user = cms_require_permission('settings.manage');
$moduleState = cms_module_state_read();
if (($moduleState['multilingual']['status'] ?? null) !== 'active') {
    http_response_code(404);
    exit('ماژول چندزبانه فعال نیست.');
}
$pdo = cms_auth_db();
$articles = cms_content_repository_list($pdo, 'article', 100, 0, '', 'all');
$pages = cms_content_repository_list($pdo, 'page', 100, 0, '', 'all');
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت ترجمه‌ها</title>
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/admin.css') ?>">
</head>
<body>
<div class="layout">
<aside class="sidebar">
<div class="brand">مدیریت سامانه<small>پنل مدیریت</small></div>
<nav class="nav">
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">نمای کلی</a>
<a class="active" href="<?= cms_escape(CMS_BASE_PATH . '/admin/translations.php') ?>">زبان‌ها و ترجمه‌ها</a>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/modules.php') ?>">ماژول‌ها</a>
</nav>
</aside>
<div class="main">
<header class="topbar"><strong>زبان‌ها و ترجمه‌ها</strong><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">بازگشت به داشبورد</a></header>
<main class="content">
<div class="heading"><div><p class="eyebrow">ماژول چندزبانه</p><h1>مدیریت ترجمه‌ها</h1><p class="subtitle">برای هر محتوا یک بسته قابل‌انتقال بسازید؛ متن اصلی فارسی از فایل JSON خوانده می‌شود.</p></div></div>
<section class="card">
<h2>خروجی گرفتن برای ترجمه</h2>
<p>فایل خروجی شامل متن‌های قابل‌ترجمه، شناسه هر قطعه، نسخه منبع و فراداده لازم است. متن کامل ترجمه در پایگاه داده ذخیره نخواهد شد.</p>
<form method="get" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-export.php') ?>">
<label for="content">محتوای فارسی</label>
<select id="content" name="content" required>
<option value="">انتخاب مقاله یا برگه</option>
<?php foreach (array_merge($articles, $pages) as $item): ?>
<option value="<?= cms_escape((string) $item['public_id']) ?>"><?= cms_escape(($item['content_type'] === 'article' ? 'مقاله — ' : 'برگه — ') . $item['title']) ?></option>
<?php endforeach; ?>
</select>
<label for="locale">زبان مقصد</label>
<select id="locale" name="locale" required>
<option value="en">English</option>
<option value="ar">العربية</option>
</select>
<button type="submit">دریافت فایل ترجمه</button>
</form>
</section>
<section class="card">
<h2>ورود فایل ترجمه</h2>
<p>ورود فایل، اعتبارسنجی نسخه و شناسه قطعه‌ها و تولید HTML مستقل زبان مقصد در مرحله بعدی تکمیل می‌شود.</p>
<span class="state">در حال پیاده‌سازی</span>
</section>
</main>
</div>
</div>
</body>
</html>
