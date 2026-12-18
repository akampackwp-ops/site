<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$user = cms_require_permission('settings.manage');

// Module pages and their assets are dispatched through the authenticated admin
// entry point. Executable files and static assets remain inside the module folder.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && ($_GET['module'] ?? '') === 'content_studio') {
    $moduleState = cms_module_state_read();
    if (($moduleState['content_studio']['status'] ?? null) !== 'active') {
        http_response_code(404);
        exit('ماژول استودیو محتوا فعال نیست.');
    }
    if (isset($_GET['module_asset'])) {
        require dirname(__DIR__) . '/modules/content_studio/asset.php';
        exit;
    }
    require dirname(__DIR__) . '/modules/content_studio/admin.php';
    exit;
}

$error = '';
$success = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $csrf = $_POST['csrf'] ?? null;
    if (!cms_csrf_valid($csrf)) {
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $slug = $_POST['module'] ?? null;
    $action = $_POST['action'] ?? null;
    if (!is_string($slug) || !is_string($action)) {
        http_response_code(400);
        exit('درخواست معتبر نیست.');
    }
    try {
        if ($action === 'install') cms_module_install($slug);
        elseif ($action === 'activate') cms_module_activate($slug);
        elseif ($action === 'deactivate') cms_module_deactivate($slug);
        elseif ($action === 'update') throw new RuntimeException('به‌روزرسانی ماژول فقط از طریق سرویس یکپارچه سامانه انجام خواهد شد.');
        else throw new RuntimeException('عملیات ماژول معتبر نیست.');
        $success = 'عملیات ماژول با موفقیت انجام شد.';
    } catch (Throwable $exception) {
        // Lifecycle exceptions may contain private paths or database details.
        // Keep diagnostics server-side and show only a generic panel message.
        error_log('CMS module lifecycle operation failed (' . get_class($exception) . ').');
        $error = 'عملیات ماژول انجام نشد. گزارش خطای سرور را بررسی کنید.';
    }
}
$catalog = cms_modules_catalog();
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت ماژول‌ها</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin.css')) ?>">
</head>
<body>
<?php $adminUser = $user; $activeSection = 'modules'; $adminTitle = 'ماژول‌ها'; require __DIR__ . '/layout-start.php'; ?>
<main>
<div class="heading"><div><p class="eyebrow">گسترش‌پذیری هسته</p><h1>مدیریت ماژول‌ها</h1><p class="subtitle">ماژول‌ها مستقل از قالب نصب و مدیریت می‌شوند.</p></div></div>
<?php if ($success !== ''): ?><div class="empty"><?= cms_escape($success) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="empty"><?= cms_escape($error) ?></div><?php endif; ?>
<div class="grid">
<?php foreach ($catalog as $item): $manifest = $item['manifest']; ?>
<article class="card">
<h3><?= cms_escape((string) $manifest['name']) ?></h3>
<p>شناسه: <?= cms_escape((string) $manifest['slug']) ?> · نسخه: <?= cms_escape((string) $manifest['version']) ?></p>
<p>وضعیت: <?= $item['status'] === 'active' ? 'فعال' : ($item['status'] === 'inactive' ? 'غیرفعال' : ($item['status'] === 'not_installed' ? 'نصب‌نشده' : 'نامعتبر')) ?></p>
<?php if ($item['status'] !== 'invalid'): ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="module" value="<?= cms_escape((string) $manifest['slug']) ?>">
<?php if (!$item['installed']): ?><button type="submit" name="action" value="install">نصب</button>
<?php elseif ($item['status'] === 'active'): ?><button type="submit" name="action" value="deactivate">غیرفعال‌سازی</button>
<?php else: ?><button type="submit" name="action" value="activate">فعال‌سازی</button><?php endif; ?>

</form>
<?php endif; ?>
</article>
<?php endforeach; ?>
</div>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
