<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/ui.php';
require_once dirname(__DIR__) . '/app/system_status.php';
require_once dirname(__DIR__) . '/app/version.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$user = cms_require_permission('dashboard.view');
$systemStatus = cms_system_status(cms_auth_db());

$navigation = [
    ['label' => 'نمای کلی', 'icon' => 'layout-dashboard', 'permission' => 'dashboard.view', 'active' => true],
    ['label' => 'برگه‌ها', 'icon' => 'files', 'permission' => 'content.manage', 'target' => 'pages'],
    ['label' => 'مقالات', 'icon' => 'newspaper', 'permission' => 'content.manage', 'target' => 'articles'],
    ['label' => 'رسانه', 'icon' => 'image', 'permission' => 'media.manage'],
    ['label' => 'منو', 'icon' => 'list', 'permission' => 'menus.manage'],
    ['label' => 'فوتر', 'icon' => 'panel-bottom', 'permission' => 'menus.manage', 'target' => 'footer'],
    ['label' => 'کاربران', 'icon' => 'users', 'permission' => 'users.manage'],
    ['label' => 'تنظیمات', 'icon' => 'settings', 'permission' => 'settings.manage'],
    ['label' => 'ماژول‌ها', 'icon' => 'blocks', 'permission' => 'settings.manage', 'target' => 'modules'],
];

$visibleNavigation = array_values(array_filter(
    $navigation,
    static fn (array $item): bool => cms_user_has_permission((int) $user['id'], $item['permission'])
));

$modules = [
    ['title' => 'برگه‌ها', 'icon' => 'files', 'description' => 'مدیریت مستقل برگه‌های سایت', 'permission' => 'content.manage', 'target' => 'pages'],
    ['title' => 'مقالات', 'icon' => 'newspaper', 'description' => 'مدیریت مستقل نوشته‌ها و مقالات', 'permission' => 'content.manage', 'target' => 'articles'],
    ['title' => 'رسانه', 'icon' => 'image', 'description' => 'کتابخانه فایل‌ها و تصاویر', 'permission' => 'media.manage'],
    ['title' => 'منو', 'icon' => 'list', 'description' => 'ساخت و تنظیم منوی سایت', 'permission' => 'menus.manage'],
    ['title' => 'کاربران', 'icon' => 'users', 'description' => 'حساب‌ها و سطح دسترسی', 'permission' => 'users.manage'],
    ['title' => 'تنظیمات', 'icon' => 'settings', 'description' => 'پیکربندی عمومی سامانه', 'permission' => 'settings.manage'],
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
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin.css')) ?>">
</head>
<body class="admin-dashboard">
<div class="layout">
<aside class="sidebar">
<div class="brand">مدیریت سامانه<small>پنل مدیریت</small></div>
<nav class="nav" aria-label="ناوبری مدیریت">
<?php foreach ($visibleNavigation as $item): ?>
<?php if (!empty($item['active'])): ?>
<a class="active" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>" aria-current="page"><?= cms_ui_icon($item['icon']) ?><?= cms_escape($item['label']) ?></a>
<?php elseif ($item['permission'] === 'content.manage'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . ($item['target'] ?? 'pages') . '.php') ?>"><?= cms_ui_icon($item['icon']) ?><?= cms_escape($item['label']) ?></a>
<?php elseif ($item['permission'] === 'media.manage'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php') ?>"><?= cms_ui_icon($item['icon']) ?><?= cms_escape($item['label']) ?></a>
<?php elseif ($item['permission'] === 'users.manage'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/users.php') ?>"><?= cms_ui_icon($item['icon']) ?><?= cms_escape($item['label']) ?></a>
<?php elseif (($item['target'] ?? '') === 'footer'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/footer.php') ?>"><?= cms_ui_icon($item['icon']) ?><?= cms_escape($item['label']) ?></a>
<?php elseif ($item['permission'] === 'menus.manage'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/menus.php') ?>"><?= cms_ui_icon($item['icon']) ?><?= cms_escape($item['label']) ?></a>
<?php elseif (($item['target'] ?? '') === 'translations'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/translations.php') ?>"><?= cms_ui_icon($item['icon']) ?><?= cms_escape($item['label']) ?></a>
<?php elseif (($item['target'] ?? '') === 'modules'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/modules.php') ?>"><?= cms_ui_icon($item['icon']) ?><?= cms_escape($item['label']) ?></a>
<?php elseif ($item['permission'] === 'settings.manage'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/settings.php') ?>"><?= cms_ui_icon($item['icon']) ?><?= cms_escape($item['label']) ?></a>
<?php elseif ($item['permission'] === 'roles.manage'): ?>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/roles.php') ?>"><?= cms_ui_icon($item['icon']) ?><?= cms_escape($item['label']) ?></a>
<?php else: ?>
<span aria-disabled="true" title="این بخش هنوز آماده نشده است"><?= cms_ui_icon($item['icon']) ?><?= cms_escape($item['label']) ?></span>
<?php endif; ?>
<?php endforeach; ?>
</nav>
<div class="sidebar-account">
<span><?= cms_escape((string) (($user['first_name'] ?? '') !== '' ? $user['first_name'] : $user['username'])) ?></span>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/profile.php') ?>">پنل کاربری</a>
</div>

</aside>
<div class="main">
<main class="content">
<div class="heading welcome-box">
<div>
<p class="eyebrow">داشبورد</p>
<h1>خوش آمدید، <?= cms_escape((string) (($user['first_name'] ?? '') !== '' ? $user['first_name'] : $user['username'])) ?></h1>
<p class="subtitle">از این بخش می‌توانید قسمت‌های مختلف سامانه را مدیریت کنید.</p>
</div>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/logout.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<button class="welcome-logout" type="submit">خروج از حساب</button>
</form>
</div>
<section class="system-version" aria-label="نسخه سامانه"><span>نسخه سامانه</span><strong><?= cms_escape(CMS_VERSION) ?></strong><small>کانال انتشار: <?= cms_escape(CMS_UPDATE_CHANNEL) ?> · به‌روزرسانی یکپارچه در نقشه راه</small></section>
<section class="system-status" aria-labelledby="system-status-title">
<div class="system-status-head"><div><p class="eyebrow">پایش فنی</p><h2 id="system-status-title">وضعیت سیستم</h2><p>وضعیت نسخه‌ها، محدودیت‌های PHP، دیتابیس و فضای ذخیره‌سازی</p></div>
<span class="system-state system-state-<?php echo cms_escape($systemStatus['state']); ?>"><i></i><?php echo $systemStatus['state'] === 'ok' ? 'همه‌چیز عادی است' : ($systemStatus['state'] === 'warning' ? 'نیازمند توجه' : 'نیازمند بررسی فوری'); ?></span></div>
<div class="system-status-grid">
<?php foreach ($systemStatus['items'] as $statusItem): ?>
<div class="system-status-item"><span class="status-dot status-dot-<?php echo cms_escape($statusItem['state']); ?>"></span><div><strong><?php echo cms_escape($statusItem['label']); ?></strong><b><?php echo cms_escape($statusItem['value']); ?></b><?php if ($statusItem['detail'] !== ''): ?><small><?php echo cms_escape($statusItem['detail']); ?></small><?php endif; ?></div></div>
<?php endforeach; ?>
</div></section>
<h2 class="section-title">بخش‌های مدیریت</h2>
<?php if ($visibleModules === []): ?>
<div class="empty">در حال حاضر مجوزی برای نمایش بخش‌های مدیریتی در حساب شما تعریف نشده است.</div>
<?php else: ?>
<div class="grid">
<?php foreach ($visibleModules as $module): ?>
<article class="card">
<h3><?php if ($module['permission'] === 'content.manage'): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . ($module['target'] ?? 'pages') . '.php') ?>"><?= cms_ui_icon($module['icon']) ?><?= cms_escape($module['title']) ?></a><?php elseif ($module['permission'] === 'media.manage'): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php') ?>"><?= cms_ui_icon($module['icon']) ?><?= cms_escape($module['title']) ?></a><?php elseif ($module['permission'] === 'menus.manage'): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/menus.php') ?>"><?= cms_ui_icon($module['icon']) ?><?= cms_escape($module['title']) ?></a><?php elseif ($module['permission'] === 'settings.manage'): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/settings.php') ?>"><?= cms_ui_icon($module['icon']) ?><?= cms_escape($module['title']) ?></a><?php elseif ($module['permission'] === 'users.manage'): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/users.php') ?>"><?= cms_ui_icon($module['icon']) ?><?= cms_escape($module['title']) ?></a><?php else: ?><?= cms_ui_icon($module['icon']) ?><?= cms_escape($module['title']) ?><?php endif; ?></h3>
<p><?= cms_escape($module['description']) ?></p>
</article>
<?php endforeach; ?>
</div>
<?php endif; ?>
</main>
</div>
</div>
</body>
</html>
