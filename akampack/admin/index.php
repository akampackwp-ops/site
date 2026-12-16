<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
$user = cms_require_permission('dashboard.view');

$navigation = [
    ['label' => 'نمای کلی', 'permission' => 'dashboard.view', 'active' => true],
    ['label' => 'صفحات و نوشته‌ها', 'permission' => 'content.manage'],
    ['label' => 'رسانه', 'permission' => 'media.manage'],
    ['label' => 'فهرست‌ها', 'permission' => 'menus.manage'],
    ['label' => 'کاربران و نقش‌ها', 'permission' => 'users.manage'],
    ['label' => 'مدیریت نقش‌ها', 'permission' => 'roles.manage'],
    ['label' => 'گزارش امنیتی', 'permission' => 'roles.manage'],
    ['label' => 'صفحه‌ساز', 'permission' => 'builder.manage'],
    ['label' => 'تنظیمات', 'permission' => 'settings.manage'],
];

$visibleNavigation = array_values(array_filter(
    $navigation,
    static fn (array $item): bool => cms_user_has_permission((int) $user['id'], $item['permission'])
));

$modules = [
    ['title' => 'صفحات و نوشته‌ها', 'description' => 'مدیریت محتوای سایت', 'permission' => 'content.manage'],
    ['title' => 'رسانه', 'description' => 'کتابخانه فایل‌ها و تصاویر', 'permission' => 'media.manage'],
    ['title' => 'فهرست‌ها', 'description' => 'ساخت و تنظیم فهرست‌های سایت', 'permission' => 'menus.manage'],
    ['title' => 'صفحه‌ساز', 'description' => 'ویرایش زنده و مدیریت سکشن‌ها', 'permission' => 'builder.manage'],
    ['title' => 'کاربران و نقش‌ها', 'description' => 'حساب‌ها و سطح دسترسی', 'permission' => 'users.manage'],
    ['title' => 'تنظیمات', 'description' => 'پیکربندی عمومی سامانه', 'permission' => 'settings.manage'],
];
$visibleModules = array_values(array_filter(
    $modules,
    static fn (array $item): bool => cms_user_has_permission((int) $user['id'], $item['permission'])
));
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت سامانه</title>
<style>
*{box-sizing:border-box}
:root{color-scheme:light;--ink:#1d2b35;--muted:#71808a;--line:#e2e8ec;--surface:#fff;--canvas:#f4f7f8;--accent:#234b60}
body{margin:0;background:var(--canvas);color:var(--ink);font-family:Tahoma,Arial,sans-serif}
button{font:inherit}
.layout{min-height:100vh;display:grid;grid-template-columns:250px minmax(0,1fr)}
.sidebar{display:flex;flex-direction:column;gap:28px;padding:26px 18px;background:#fff;border-left:1px solid var(--line)}
.brand{padding:4px 10px 20px;border-bottom:1px solid var(--line);font-size:17px;font-weight:700}
.brand small{display:block;margin-top:8px;color:var(--muted);font-size:11px;font-weight:400}
.nav{display:grid;gap:6px}
.nav a,.nav span{display:flex;align-items:center;min-height:44px;padding:0 12px;border-radius:9px;color:#52636e;text-decoration:none;font-size:13px}
.nav a.active{background:#eaf1f4;color:var(--accent);font-weight:700}
.nav span{color:#a1abb1;cursor:not-allowed}
.sidebar-note{margin-top:auto;padding:12px;color:var(--muted);font-size:11px;line-height:1.9}
.main{min-width:0}
.topbar{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:18px 30px;background:#fff;border-bottom:1px solid var(--line)}
.topbar strong{font-size:13px}
.account{display:flex;align-items:center;gap:14px;color:var(--muted);font-size:12px}
.account form{margin:0}
.logout{padding:8px 13px;border:1px solid var(--line);border-radius:8px;background:#fff;color:var(--ink);cursor:pointer}
.content{width:min(1120px,100%);margin:0 auto;padding:36px 30px 60px}
.heading{display:flex;align-items:flex-end;justify-content:space-between;gap:20px;margin-bottom:26px}
.eyebrow{margin:0 0 8px;color:var(--muted);font-size:11px}
h1{margin:0;font-size:25px}
.subtitle{margin:10px 0 0;color:var(--muted);font-size:13px;line-height:1.9}
.section-title{margin:30px 0 14px;font-size:15px}
.grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.card{min-height:140px;padding:20px;background:var(--surface);border:1px solid var(--line);border-radius:12px}
.card h3{margin:0 0 10px;font-size:14px}
.card p{margin:0;color:var(--muted);font-size:12px;line-height:1.9}
.state{display:inline-flex;margin-top:18px;padding:5px 9px;border-radius:20px;background:#f1f3f4;color:#75828a;font-size:10px}
.empty{padding:22px;background:#fff;border:1px dashed #d5dfe4;border-radius:12px;color:var(--muted);font-size:13px;line-height:1.9}
@media(max-width:900px){.layout{grid-template-columns:200px minmax(0,1fr)}.grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:650px){.layout{display:block}.sidebar{gap:14px;padding:16px;border-left:0;border-bottom:1px solid var(--line)}.brand{padding-bottom:12px}.nav{grid-template-columns:repeat(2,minmax(0,1fr))}.sidebar-note{display:none}.topbar{padding:14px 18px}.content{padding:26px 18px 40px}.heading{display:block}.grid{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="layout">
<aside class="sidebar">
<div class="brand">مدیریت سامانه<small>پنل مدیریت</small></div>
<nav class="nav" aria-label="ناوبری مدیریت">
<?php foreach ($visibleNavigation as $item): ?>
<?php if (!empty($item['active'])): ?>
<a class="active" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>" aria-current="page"><?= cms_escape($item['label']) ?></a>
<?php elseif ($item['permission'] === 'users.manage'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/users.php') ?>"><?= cms_escape($item['label']) ?></a>
<?php elseif ($item['label'] === 'گزارش امنیتی' && $item['permission'] === 'roles.manage'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/audit.php') ?>"><?= cms_escape($item['label']) ?></a>
<?php elseif ($item['permission'] === 'roles.manage'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/roles.php') ?>"><?= cms_escape($item['label']) ?></a>
<?php else: ?>
<span aria-disabled="true" title="این بخش هنوز آماده نشده است"><?= cms_escape($item['label']) ?></span>
<?php endif; ?>
<?php endforeach; ?>
</nav>
<div class="sidebar-note">بخش‌های مدیریتی به‌تدریج و بر اساس مجوزهای حساب شما فعال می‌شوند.</div>
</aside>
<div class="main">
<header class="topbar">
<strong>نمای کلی</strong>
<div class="account">
<span><?= cms_escape((string) $user['username']) ?></span>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/password.php') ?>" style="color:#52636e;text-decoration:none">تغییر گذرواژه</a>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/logout.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<button class="logout" type="submit">خروج امن</button>
</form>
</div>
</header>
<main class="content">
<div class="heading">
<div>
<p class="eyebrow">داشبورد</p>
<h1>خوش آمدید، <?= cms_escape((string) $user['username']) ?></h1>
<p class="subtitle">از این بخش می‌توانید قسمت‌های مختلف سامانه را مدیریت کنید.</p>
</div>
</div>
<h2 class="section-title">بخش‌های مدیریت</h2>
<?php if ($visibleModules === []): ?>
<div class="empty">در حال حاضر مجوزی برای نمایش بخش‌های مدیریتی در حساب شما تعریف نشده است.</div>
<?php else: ?>
<div class="grid">
<?php foreach ($visibleModules as $module): ?>
<article class="card">
<h3><?= cms_escape($module['title']) ?></h3>
<p><?= cms_escape($module['description']) ?></p>
<span class="state">در حال آماده‌سازی</span>
</article>
<?php endforeach; ?>
</div>
<?php endif; ?>
</main>
</div>
</div>
</body>
</html>
