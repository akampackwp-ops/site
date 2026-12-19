<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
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

?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت سامانه</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
</head>
<body class="admin-dashboard">
<?php
$adminUser = $user;
$activeSection = 'dashboard';
$adminTitle = 'نمای کلی';
require __DIR__ . '/layout-start.php';
?>
<main class="content">
<div class="heading welcome-box">
<div>
<p class="eyebrow">داشبورد</p>
<h1>خوش آمدید، <?= cms_escape((string) (($user['first_name'] ?? '') !== '' ? $user['first_name'] : $user['username'])) ?></h1>
<p class="subtitle">حساب کاربری شما با نام «<?= cms_escape((string) $user['username']) ?>» فعال است.</p>
</div>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/logout.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<button class="welcome-logout" type="submit">خروج از حساب</button>
</form>
</div>
<section class="system-version" aria-label="نسخه سامانه">
<div class="version-current"><span>نسخه فعلی سامانه</span><strong><?= cms_escape(CMS_VERSION) ?></strong></div>
<div class="version-update is-current"><span class="version-indicator"></span><b>سامانه به‌روز است</b></div>
</section>
<section class="system-status" aria-labelledby="system-status-title">
<div class="system-status-head">
<div>
<p class="eyebrow">پایش فنی</p>
<h2 id="system-status-title">وضعیت سیستم</h2>
<p>موارد فنی مهمی که می‌توانند روی عملکرد سایت و بارگذاری فایل‌ها اثر بگذارند.</p>
</div>
<span class="system-state system-state-<?= cms_escape($systemStatus['state']) ?>"><i></i><?= $systemStatus['state'] === 'ok' ? 'همه‌چیز عادی است' : ($systemStatus['state'] === 'warning' ? 'نیازمند توجه' : 'نیازمند بررسی فوری') ?></span>
</div>
<div class="system-status-grid">
<?php foreach ($systemStatus['items'] as $statusItem): ?>
<div class="system-status-item">
<span class="status-dot status-dot-<?= cms_escape($statusItem['state']) ?>"></span>
<div>
<strong><?= cms_escape($statusItem['label']) ?></strong>
<b><?= cms_escape($statusItem['value']) ?></b>
<?php if ($statusItem['detail'] !== ''): ?><small><?= cms_escape($statusItem['detail']) ?></small><?php endif; ?>
</div>
</div>
<?php endforeach; ?>
</div>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
