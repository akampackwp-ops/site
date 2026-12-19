<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/github.php';
require_once dirname(__DIR__) . '/app/order_chatgpt.php';
require_once dirname(__DIR__) . '/modules/google_reports/order-chatgpt.php';
require_once dirname(__DIR__) . '/app/module_manager.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('settings.manage');
$notice = '';
$error = '';
$syncSummary = ['checked' => 0, 'deliveries' => 0, 'statuses' => 0, 'errors' => []];
$repositorySettings = cms_github_repository_settings();

$runSync = static function () use (&$syncSummary): void {
    cms_order_chatgpt_storage_bootstrap();
    $orders = cms_order_chatgpt_local_orders();
    $modules = [];
    foreach ($orders as $order) {
        $module = (string) ($order['module'] ?? '');
        if ($module !== '') $modules[$module] = true;
    }
    $moduleRoot = dirname(__DIR__) . '/modules';
    foreach (glob($moduleRoot . '/*/order-chatgpt.php') ?: [] as $adapterPath) {
        $moduleDirectory = dirname($adapterPath);
        $module = basename($moduleDirectory);
        if (!is_link($moduleDirectory) && !is_link($adapterPath) && cms_order_chatgpt_module_valid($module)) $modules[$module] = true;
    }
    foreach (array_keys($modules) as $module) {
        if (!cms_order_chatgpt_module_valid($module)) continue;
        try {
            $moduleDirectory = dirname(__DIR__) . '/modules/' . $module;
            $adapter = $moduleDirectory . '/order-chatgpt.php';
            if (is_link($moduleDirectory) || is_link($adapter) || (file_exists($adapter) && !is_file($adapter))) {
                throw new RuntimeException('مسیر adapter ماژول معتبر نیست.');
            }
            if (is_file($adapter)) {
                require_once $adapter;
            }
            $handler = 'cms_order_chatgpt_import_' . $module;
            if (function_exists($handler)) {
                $synced = $handler();
                $syncSummary['deliveries'] += count($synced['imported'] ?? []);
                $syncSummary['statuses'] += count($synced['statuses'] ?? []);
            } else {
                $synced = cms_order_chatgpt_sync_module($module);
                $syncSummary['deliveries'] += count($synced['deliveries'] ?? []);
                $syncSummary['statuses'] += count($synced['statuses'] ?? []);
            }
            $syncSummary['checked']++;
        } catch (Throwable $moduleError) {
            $syncSummary['errors'][$module] = get_class($moduleError);
            error_log('Central GitHub order sync failed for ' . $module . ': ' . get_class($moduleError));
        }
    }
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('github_admin_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    try {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if ($action === 'save_github') {
            $token = $_POST['github_token'] ?? null;
            if (!is_string($token)) throw new InvalidArgumentException('توکن GitHub معتبر نیست.');
            $result = cms_github_connection_save($token);
            $notice = 'اتصال GitHub با حساب ' . $result['account'] . ' برقرار و در فضای خصوصی ذخیره شد.';
            cms_security_audit_log('github_connection_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'test_github') {
            $result = cms_github_connection_test();
            $notice = 'اتصال GitHub فعال است؛ حساب متصل: ' . $result['login'];
            cms_security_audit_log('github_connection_tested', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'disconnect_github') {
            if (($_POST['confirm_disconnect'] ?? '') !== 'yes') throw new InvalidArgumentException('برای قطع اتصال، تأیید صریح لازم است.');
            cms_github_connection_disconnect();
            $notice = 'توکن مرکزی GitHub حذف شد. تنظیم مخزن برای اتصال بعدی باقی می‌ماند.';
            cms_security_audit_log('github_connection_removed', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'save_repository') {
            $repository = $_POST['repository'] ?? '';
            $branch = $_POST['branch'] ?? 'main';
            if (!is_string($repository) || !is_string($branch)) throw new InvalidArgumentException('مخزن یا شاخه معتبر نیست.');
            $saved = cms_github_repository_settings_save($repository, $branch, true);
            $repositorySettings = $saved;
            $notice = 'مخزن مرکزی سفارش‌ها با موفقیت بررسی و ذخیره شد.';
            cms_security_audit_log('github_repository_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'refresh_orders') {
            $runSync();
            $notice = 'بررسی سفارش‌ها انجام شد؛ ' . $syncSummary['deliveries'] . ' تحویل جدید و ' . $syncSummary['statuses'] . ' تغییر وضعیت دریافت شد.' . (count($syncSummary['errors']) > 0 ? ' همگام‌سازی ' . count($syncSummary['errors']) . ' ماژول با خطا مواجه شد؛ سایر ماژول‌ها مستقل بررسی شدند.' : '');
        } else {
            throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
        }
    } catch (InvalidArgumentException | RuntimeException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('CMS GitHub dashboard operation failed: ' . get_class($exception));
        $error = 'عملیات GitHub انجام نشد؛ گزارش خطای سرور را بررسی کنید.';
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && (isset($_GET['seo_orders_created']) || isset($_GET['seo_orders_failed']))) {
    $created = max(0, (int) ($_GET['seo_orders_created'] ?? 0));
    $failed = max(0, (int) ($_GET['seo_orders_failed'] ?? 0));
    $notice = $created . ' سفارش سئو در صف مرکزی ChatGPT ثبت شد.' . ($failed > 0 ? ' تعداد سفارش‌های ناموفق: ' . $failed . '.' : '');
}

$status = ['connected' => false, 'account' => '', 'updated_at' => '', 'last_checked_at' => ''];
try {
    $status = cms_github_connection_status();
    $repositorySettings = cms_github_repository_settings();
    if ($status['connected'] && $repositorySettings['repository'] !== '') {
        $githubConfig = cms_github_config_read();
        if (empty($githubConfig['repository_verified_at'])) {
            $repositorySettings = cms_github_repository_settings_save($repositorySettings['repository'], $repositorySettings['branch'], true);
        }
    }
    cms_order_chatgpt_storage_bootstrap();
    if ($status['connected'] && $repositorySettings['repository'] !== '' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        $runSync();
        if ($syncSummary['errors'] !== []) $error = 'همگام‌سازی برخی ماژول‌ها انجام نشد؛ سایر سفارش‌ها بررسی شدند. گزارش خطای سرور را بررسی کنید.';
    }
} catch (Throwable $exception) {
    error_log('CMS GitHub dashboard data unavailable: ' . get_class($exception));
    if ($error === '') $error = 'وضعیت اتصال یا سفارش‌ها قابل خواندن نیست؛ فضای خصوصی و تنظیمات GitHub را بررسی کنید.';
}

$orders = [];
try {
    $orders = cms_order_chatgpt_local_orders();
} catch (Throwable $exception) {
    error_log('CMS ChatGPT order list unavailable: ' . get_class($exception));
    $error = $error !== '' ? $error : 'فهرست سفارش‌ها قابل خواندن نیست.';
}
$labels = [
    'pending' => 'در انتظار انجام',
    'processing' => 'در حال انجام',
    'needs_revision' => 'نیازمند اصلاح',
    'delivery_received' => 'تحویل دریافت شد؛ در حال اعتبارسنجی',
    'completed' => 'تکمیل‌شده',
    'failed' => 'دارای خطا',
    'send_failed' => 'ارسال ناموفق',
];
$moduleLabels = [
    'google_reports' => 'گزارش و تحلیل گوگل',
    'multilingual' => 'زبان‌ها و ترجمه‌ها',
    'seo' => 'سئو',
    'content_studio' => 'استودیو محتوا و مقالات',
    'languages' => 'مدیریت زبان‌ها',
    'articles' => 'مقالات',
];
$counts = array_fill_keys(array_keys($labels), 0);
foreach ($orders as $order) {
    $state = (string) ($order['status'] ?? 'pending');
    if (isset($counts[$state])) $counts[$state]++;
}
$csrf = cms_csrf_token();
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>گیت‌هاب</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/settings.css')) ?>">
<style>
.github-page{max-width:1180px;margin:0 auto}.github-head{display:flex;align-items:flex-end;justify-content:space-between;gap:20px;margin:0 0 24px}.github-head h1{margin:0}.github-head p{margin:8px 0 0;color:var(--muted,#687386)}.github-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.github-card{background:var(--panel,#fff);border:1px solid var(--border,#e5e9ef);border-radius:14px;padding:22px;min-width:0}.github-card h2{font-size:17px;margin:0 0 16px}.github-card-wide{grid-column:1/-1}.github-fields{display:grid;grid-template-columns:1fr 1fr;gap:14px}.github-fields label{display:grid;gap:7px;font-size:13px}.github-fields input{width:100%;min-width:0;box-sizing:border-box}.github-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:16px}.github-status{display:inline-flex;align-items:center;gap:7px;padding:7px 12px;border-radius:20px;background:#eef8f1;color:#16743a;font-size:13px}.github-status.off{background:#fff1f0;color:#a52a22}.github-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(125px,1fr));gap:10px}.github-stat{padding:14px;border:1px solid var(--border,#e5e9ef);border-radius:10px}.github-stat strong{display:block;font-size:23px;margin-bottom:4px}.github-stat span{font-size:12px;color:var(--muted,#687386)}.github-order{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:12px;align-items:center;padding:15px 0;border-bottom:1px solid var(--border,#e5e9ef)}.github-order:last-child{border-bottom:0}.github-order strong{display:block;direction:ltr;text-align:right;font-size:13px}.github-order small{display:block;color:var(--muted,#687386);margin-top:5px}.github-order-state{font-size:12px;padding:6px 10px;border-radius:20px;background:#f1f3f6;white-space:nowrap}.github-order-state.completed{background:#eaf7ee;color:#176b37}.github-order-state.processing{background:#edf4ff;color:#2457a6}.github-order-state.failed,.github-order-state.needs_revision{background:#fff0ee;color:#a52a22}.github-empty{padding:24px;text-align:center;color:var(--muted,#687386)}.github-order details{margin-top:8px;font-size:12px}.github-order details summary{cursor:pointer;color:var(--muted,#687386)}.github-order details p{overflow-wrap:anywhere}.github-notice{padding:12px 15px;border-radius:9px;margin:12px 0;background:#eef8f1}.github-notice.error{background:#fff0ee;color:#a52a22}@media(max-width:760px){.github-grid{grid-template-columns:1fr}.github-card-wide{grid-column:auto}.github-fields{grid-template-columns:1fr}.github-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.github-head{display:block}.github-order{grid-template-columns:1fr}}
</style>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'github'; $adminTitle = 'گیت‌هاب'; require __DIR__ . '/layout-start.php'; ?>
<main class="settings-page github-page">
<header class="github-head"><div><h1>گیت‌هاب</h1><p>اتصال مرکزی و مدیریت سفارش‌های ارسالی به ChatGPT</p></div><span class="github-status <?= $status['connected'] ? '' : 'off' ?>"><?= $status['connected'] ? 'اتصال برقرار است' : 'اتصال برقرار نیست' ?></span></header>
<?php if ($error !== ''): ?><p class="github-notice error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="github-notice" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
<div class="github-grid">
<section class="github-card">
<h2>اتصال حساب GitHub</h2>
<?php if ($status['connected']): ?>
<p>حساب متصل: <strong dir="ltr"><?= cms_escape((string) $status['account']) ?></strong></p>
<?php if ($status['updated_at'] !== ''): ?><p class="hint">آخرین تغییر اتصال: <?= cms_escape((string) $status['updated_at']) ?></p><?php endif; ?>
<?php if ($status['last_checked_at'] !== ''): ?><p class="hint">آخرین بررسی موفق: <?= cms_escape((string) $status['last_checked_at']) ?></p><?php endif; ?>
<form method="post" class="github-actions"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="test_github"><button type="submit">بررسی اتصال</button></form>
<form method="post" class="github-actions" onsubmit="return confirm('اتصال مرکزی GitHub قطع شود؟ سفارش‌ها و آرشیو محلی حذف نمی‌شوند، اما همگام‌سازی متوقف می‌شود.')"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="disconnect_github"><label class="hint"><input type="checkbox" name="confirm_disconnect" value="yes" required> قطع اتصال را تأیید می‌کنم</label><button type="submit" class="danger-button">قطع اتصال</button></form>
<?php endif; ?>
<form method="post" class="github-fields"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="save_github"><label style="grid-column:1/-1">توکن دسترسی GitHub<input type="password" name="github_token" dir="ltr" autocomplete="new-password" spellcheck="false" maxlength="4096" required placeholder="<?= $status['connected'] ? 'برای جایگزینی اتصال، توکن جدید را وارد کنید' : 'توکن با دسترسی Contents مخزن مقصد' ?>"></label><div class="github-actions" style="grid-column:1/-1"><button type="submit"><?= $status['connected'] ? 'جایگزینی توکن' : 'اتصال GitHub' ?></button></div></form>
</section>
<section class="github-card">
<h2>مخزن مرکزی سفارش‌ها</h2>
<p class="hint">همه ماژول‌ها از همین مخزن و شاخه استفاده می‌کنند؛ تنظیم مقصد در صفحه ماژول‌ها وجود ندارد. برای حفاظت از داده‌های گزارش و محتوای منتشرنشده، مخزن باید Private باشد.</p>
<form method="post" class="github-fields"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="save_repository"><label>مخزن<input name="repository" value="<?= cms_escape($repositorySettings['repository']) ?>" placeholder="owner/repository" dir="ltr" required></label><label>شاخه<input name="branch" value="<?= cms_escape($repositorySettings['branch']) ?>" dir="ltr" required></label><div class="github-actions" style="grid-column:1/-1"><button type="submit" <?= !$status['connected'] ? 'disabled' : '' ?>>بررسی و ذخیره مخزن</button></div></form>
<?php if ($repositorySettings['repository'] !== ''): ?><p class="hint" dir="ltr"><?= cms_escape($repositorySettings['repository']) ?> · <?= cms_escape($repositorySettings['branch']) ?></p><?php endif; ?>
<p class="hint">مسیر سفارش‌ها در مخزن: <code>akampack/order-chatgpt/</code></p>
<p class="hint">برای شروع پردازش کافی است به ChatGPT بگویی پوشه <code>akampack/order-chatgpt</code> را بررسی کند؛ پس از تحویل معتبر، سایت خودش خروجی را دریافت و ثبت می‌کند.</p>
<p class="hint">دسترسی ChatGPT به مخزن باید جداگانه از طریق اتصال GitHub خود ChatGPT برقرار باشد؛ توکن این صفحه فقط برای اتصال سایت استفاده می‌شود.</p>
</section>
<section class="github-card github-card-wide">
<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap"><h2>وضعیت سفارش‌ها</h2><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="refresh_orders"><button type="submit" <?= (!$status['connected'] || $repositorySettings['repository'] === '') ? 'disabled' : '' ?>>به‌روزرسانی سفارش‌ها</button></form></div>
<div class="github-stats">
<div class="github-stat"><strong><?= count($orders) ?></strong><span>کل سفارش‌ها</span></div>
<div class="github-stat"><strong><?= $counts['pending'] ?></strong><span>در انتظار انجام</span></div>
<div class="github-stat"><strong><?= $counts['processing'] ?></strong><span>در حال انجام</span></div>
<div class="github-stat"><strong><?= $counts['delivery_received'] ?></strong><span>تحویل دریافتی</span></div>
<div class="github-stat"><strong><?= $counts['needs_revision'] ?></strong><span>نیازمند اصلاح</span></div>
<div class="github-stat"><strong><?= $counts['failed'] + $counts['send_failed'] ?></strong><span>ناموفق</span></div>
<div class="github-stat"><strong><?= $counts['completed'] ?></strong><span>تکمیل‌شده</span></div>
</div>
<?php if (!$orders): ?><div class="github-empty">هنوز سفارشی در صف مرکزی ثبت نشده است.</div><?php else: ?>
<?php foreach ($orders as $order): $state = (string) ($order['status'] ?? 'pending'); $stateLabel = $labels[$state] ?? $state; $module = (string) ($order['module'] ?? ''); $orderId=(string)($order['order_id']??''); $orderPath=is_string($order['order_path']??null)?(string)$order['order_path']:'';if(!str_starts_with($orderPath,'akampack/order-chatgpt/')&&!str_starts_with($orderPath,'.kaveh/'))$orderPath=cms_order_chatgpt_remote_directory($module,'orders').'/'.$orderId.'.json'; $repoParts=explode('/',(string)$repositorySettings['repository']); $orderUrl=$repositorySettings['repository']!==''?'https://github.com/'.rawurlencode($repoParts[0]??'').'/'.rawurlencode($repoParts[1]??'').'/blob/'.rawurlencode((string)$repositorySettings['branch']).'/'.implode('/',array_map('rawurlencode',explode('/',$orderPath))):''; ?>
<article class="github-order"><div><strong><?= cms_escape($orderId) ?></strong><small><?= cms_escape($moduleLabels[$module] ?? $module) ?> · <?= cms_escape((string) ($order['task_title'] ?? 'سفارش ChatGPT')) ?> · <?= cms_escape(cms_content_admin_tehran_datetime($order['created_at'] ?? null)) ?> <?php if($orderUrl!==''):?> · <a href="<?= cms_escape($orderUrl) ?>" target="_blank" rel="noopener noreferrer">مشاهده سفارش در GitHub</a><?php endif;?></small>
<?php if (!empty($order['status_note']) || !empty($order['error'])): ?><details><summary>جزئیات وضعیت</summary><p><?= cms_escape((string) ($order['status_note'] ?? $order['error'])) ?></p></details><?php endif; ?>
</div><span class="github-order-state <?= cms_escape($state) ?>"><?= cms_escape($stateLabel) ?></span></article>
<?php endforeach; endif; ?>
</section>
</div>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
