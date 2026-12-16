<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
$user = cms_require_permission('dashboard.view');
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت سامانه</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f2f5f7;color:#1c2932;font-family:Tahoma,Arial,sans-serif}.top{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:20px 5%;background:#fff;border-bottom:1px solid #dfe6ea}main{max-width:1100px;margin:48px auto;padding:0 24px}.panel{padding:28px;background:#fff;border:1px solid #dfe6ea;border-radius:14px}h1{margin-top:0;font-size:24px}p{line-height:1.9;color:#64747e}button{padding:9px 16px;border:1px solid #ccd6dc;border-radius:8px;background:#fff;color:#1c2932;font:inherit;cursor:pointer}
</style>
</head>
<body>
<header class="top">
<strong>مدیریت سامانه</strong>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/logout.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<button type="submit">خروج</button>
</form>
</header>
<main>
<section class="panel">
<h1>خوش آمدید، <?= cms_escape((string) $user['username']) ?></h1>
<p>ورود مدیر با موفقیت انجام شد. زیرساخت احراز هویت فعال است؛ امکانات داشبورد در مرحله بعد اضافه می‌شوند.</p>
</section>
</main>
</body>
</html>
