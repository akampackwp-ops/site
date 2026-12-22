<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/site_maintenance.php';
require_once dirname(__DIR__) . '/app/openai.php';
require_once dirname(__DIR__) . '/cloudflare/settings.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('settings.manage');
$pdo = cms_auth_db();
$publishedPages = cms_settings_repository_published_pages($pdo);
$error = '';
$notice = '';
$maintenanceError = '';
$maintenanceNotice = '';
$maintenanceDetails = [];
$maintenanceSummary = null;
if (isset($_GET['download'])) {
    $name = is_string($_GET['download']) ? $_GET['download'] : '';
    if (preg_match('/\\Abackup-[0-9]{8}-[0-9]{6}-[a-f0-9]{32}\\.zip\\z/D', $name) !== 1) {
        http_response_code(404);
        exit('فایل پشتیبان پیدا نشد.');
    }
    $directory = cms_maintenance_backup_directory();
    $path = $directory . DIRECTORY_SEPARATOR . $name;
    if (is_link($path) || !is_file($path) || realpath($path) === false || dirname(realpath($path)) !== $directory) {
        http_response_code(404);
        exit('فایل پشتیبان پیدا نشد.');
    }
    cms_security_audit_log('backup_download_requested', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    header('Content-Type: application/zip');
    header('Content-Length: ' . (string) filesize($path));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('settings_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : 'save';
    if ($action === 'save_cloudflare') {
        try {
            cms_cloudflare_settings_save($_POST);
            $notice = 'تنظیمات اتصالات Cloudflare با موفقیت ذخیره شد.';
            cms_security_audit_log('cloudflare_connections_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'ذخیره تنظیمات Cloudflare انجام نشد.';
            error_log('Cloudflare connection settings save failed: ' . get_class($exception));
        }
    } elseif ($action === 'save_openai') {
        try {
            $config = cms_openai_config_read();
            $key = $_POST['openai_api_key'] ?? '';
            if (!is_string($key) || strlen($key) > 4096) throw new InvalidArgumentException('کلید OpenAI معتبر نیست.');
            $keyChanged = trim($key) !== '';
            if ($keyChanged) $config['api_key'] = cms_github_encrypt_token(trim($key));
            $model = is_string($_POST['openai_model'] ?? null) ? $_POST['openai_model'] : '';
            if (!isset(cms_openai_models()[$model])) throw new InvalidArgumentException('مدل انتخاب‌شده معتبر نیست.');
            $modelChanged = $model !== (string)($config['model'] ?? 'gpt-6-luna');
            $config['model'] = $model;
            if ($keyChanged || $modelChanged) { $config['tested_at'] = null; $config['enabled'] = false; }
            else $config['enabled'] = ($_POST['openai_enabled'] ?? '') === '1';
            if ($config['enabled'] && (empty($config['api_key']) || empty($config['tested_at']))) throw new InvalidArgumentException('برای فعال‌کردن OpenAI ابتدا کلید را ذخیره و اتصال را آزمایش کن.');
            cms_openai_config_write($config);
            $notice = ($keyChanged || $modelChanged) ? 'کلید یا مدل تغییر کرد؛ برای امنیت، OpenAI موقتاً خاموش شد. اتصال را دوباره آزمایش کن و سپس فعالش کن.' : 'تنظیمات OpenAI ذخیره شد.';
            cms_security_audit_log('openai_settings_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) { $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'ذخیره تنظیمات OpenAI انجام نشد.'; }
    } elseif ($action === 'test_openai') {
        try {
            $result = cms_openai_test_connection();
            $notice = 'اتصال OpenAI با مدل ' . $result['model'] . ' با موفقیت آزمایش شد.';
            cms_security_audit_log('openai_connection_tested', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) { $error = $exception->getMessage(); }
    } elseif (in_array($action, ['create_backup', 'optimize_database', 'purge_revisions'], true)) {
        try {
            if (function_exists('set_time_limit')) { @set_time_limit(0); }
            if ($action === 'purge_revisions') {
                if (($_POST['confirm'] ?? '') !== 'yes' || ($_POST['backup_confirm'] ?? '') !== 'yes'
                    || ($_POST['confirmation'] ?? '') !== 'پاکسازی نسخه‌ها') {
                    throw new InvalidArgumentException('برای پاکسازی، وجود بکاپ، دو تیک تأیید و عبارت «پاکسازی نسخه‌ها» لازم است.');
                }
                if (cms_maintenance_backup_list() === []) {
                    throw new InvalidArgumentException('ابتدا یک بکاپ کامل بساز؛ بدون وجود بکاپ، پاکسازی تاریخچه مجاز نیست.');
                }
            }
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
                throw new RuntimeException('Maintenance permission was revoked.');
            }
            $pdo->commit();
            if ($action === 'create_backup') {
                $maintenanceDetails = [cms_maintenance_backup_create($pdo)];
                $maintenanceNotice = 'بکاپ کامل با موفقیت ساخته شد.';
                cms_security_audit_log('full_site_backup_created', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } elseif ($action === 'optimize_database') {
                $maintenanceDetails = cms_maintenance_database_optimize($pdo);
                $maintenanceNotice = 'بررسی و بهینه‌سازی جدول‌های دیتابیس به پایان رسید. هیچ ردیفی حذف نشده است.';
                cms_security_audit_log('database_tables_optimized', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } else {
                $maintenanceSummary = cms_maintenance_purge_all_revisions($pdo, (int) $actor['id']);
                $maintenanceNotice = 'عملیات پاکسازی نسخه‌های محتوا به پایان رسید.';
                cms_security_audit_log('content_revision_history_purged', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            }
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $maintenanceError = $exception->getMessage();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('CMS maintenance operation failed: ' . $exception->getMessage());
            $maintenanceError = 'عملیات انجام نشد یا کامل نشد. جزئیات فنی در گزارش خطای سرور ثبت شده است.';
        }
    } else {
        try {
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
                throw new RuntimeException('Settings-management permission was revoked.');
            }
            $settings = cms_settings_repository_update($pdo, $_POST, (int) $actor['id']);
            $pdo->commit();
            cms_security_audit_log('site_settings_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            $notice = 'تنظیمات سایت ذخیره شد.';
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $error = $exception->getMessage();
            $submitted = array_intersect_key($_POST, array_flip(['site_name', 'site_tagline', 'homepage_page_id', 'blog_homepage_page_id']));
            $submitted = array_filter($submitted, static fn (mixed $value): bool => is_string($value));
            $settings = array_merge(cms_settings_repository_get($pdo), $submitted);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('CMS site settings update failed: ' . $exception->getCode());
            $error = 'ذخیره تنظیمات انجام نشد. دوباره تلاش کنید.';
            $settings = cms_settings_repository_get($pdo);
        }
    }
} else {
    $settings = cms_settings_repository_get($pdo);
}
if (!isset($settings) || !is_array($settings)) {
    $settings = cms_settings_repository_get($pdo);
}
$backups = cms_maintenance_backup_list();
$openaiConfig = cms_openai_config_read();
$openaiUsage = cms_openai_usage_summary();
$cloudflareConfig = cms_cloudflare_settings_read();
$formatBytes = static function (int $bytes): string {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $size = max(0, $bytes);
    $unit = 0;
    while ($size >= 1024 && $unit < count($units) - 1) {
        $size /= 1024;
        $unit++;
    }
    return number_format($size, $unit === 0 ? 0 : 2) . ' ' . $units[$unit];
};

if (($settings['updated_at'] ?? null) === null) {
    $initialConfig = require dirname(__DIR__) . '/config.php';
    if (is_array($initialConfig) && is_string($initialConfig['site_name'] ?? null)) {
        $settings['site_name'] = $initialConfig['site_name'];
    }
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>تنظیمات سایت</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/settings.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/maintenance.css')) ?>">
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'settings'; $adminTitle = 'تنظیمات'; require __DIR__ . '/layout-start.php'; ?>
<main class="settings-page">
<header><div><p class="eyebrow">پیکربندی عمومی</p><h1>تنظیمات سایت</h1></div></header>
<?php if ($error !== ''): ?><p class="notice error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="notice success" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
<nav class="settings-tabs" aria-label="دسته‌بندی تنظیمات">
<button type="button" class="settings-tab is-active" data-settings-tab="general" aria-selected="true">تنظیمات عمومی</button>
<button type="button" class="settings-tab" data-settings-tab="connections" aria-selected="false">اتصالات</button>
</nav>
<div class="settings-tab-panel" data-settings-panel="general">
<section class="panel" style="margin-bottom:20px">
<h2>اتصال OpenAI API</h2>
<p class="hint">این اتصال مستقل از اشتراک ChatGPT است و هزینه مصرف API جداگانه محاسبه می‌شود. کلید فقط در فضای خصوصی سرور و به‌صورت رمزنگاری‌شده نگهداری می‌شود.</p>
<form method="post" class="settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_openai">
<div class="fields">
<label>کلید API جدید (برای حفظ کلید فعلی خالی بگذار)
<input type="password" name="openai_api_key" dir="ltr" autocomplete="new-password" maxlength="4096" placeholder="<?= empty($openaiConfig['api_key']) ? 'کلید OpenAI' : 'کلید ذخیره شده است؛ برای جایگزینی وارد کن' ?>"></label>
<label>مدل اجرا
<select name="openai_model">
<?php foreach (cms_openai_models() as $modelId => $modelLabel): ?>
<option value="<?= cms_escape($modelId) ?>" <?= ($openaiConfig['model'] ?? 'gpt-6-luna') === $modelId ? 'selected' : '' ?>><?= cms_escape($modelLabel) ?> · <?= cms_escape($modelId) ?></option>
<?php endforeach; ?>
</select></label>
</div>
<label class="check-row"><input type="checkbox" name="openai_enabled" value="1" <?= !empty($openaiConfig['enabled']) ? 'checked' : '' ?>> اجازه استفاده از OpenAI در حالت خودکار GitHub</label>
<p class="hint"><?= !empty($openaiConfig['api_key']) ? 'کلید API ذخیره شده است.' : 'هنوز کلیدی ذخیره نشده است.' ?> <?= !empty($openaiConfig['tested_at']) ? 'آخرین آزمایش موفق: ' . cms_escape((string)$openaiConfig['tested_at']) : 'اتصال هنوز آزمایش نشده است.' ?></p>
<div class="actions"><button type="submit">ذخیره تنظیمات OpenAI</button></div>
</form>
<form method="post" class="actions">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="test_openai">
<button type="submit" class="secondary-button" <?= empty($openaiConfig['api_key']) ? 'disabled' : '' ?>>تست اتصال API</button>
</form>
<div class="hint">مصرف ثبت‌شده: <?= (int)$openaiUsage['requests'] ?> درخواست · ورودی <?= number_format((int)$openaiUsage['input_tokens']) ?> توکن · خروجی <?= number_format((int)$openaiUsage['output_tokens']) ?> توکن · هزینه تخمینی <?= number_format((float)$openaiUsage['estimated_usd'], 6) ?> دلار</div>
<p class="hint">هزینه بر اساس توکن‌های گزارش‌شده و نرخ استاندارد مدل محاسبه می‌شود؛ صورتحساب نهایی را در داشبورد OpenAI بررسی کن.</p>
</section>
<form method="post" class="panel settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save">
<section>
<h2>هویت سایت</h2>
<p class="hint">این اطلاعات برای معرفی سایت و تنظیمات عمومی استفاده می‌شوند.</p>
<div class="fields">
<label>نام سایت<input name="site_name" maxlength="160" value="<?= cms_escape((string) $settings['site_name']) ?>" required></label>
<label>شعار یا توضیح کوتاه<input name="site_tagline" maxlength="240" value="<?= cms_escape((string) $settings['site_tagline']) ?>"></label>
</div>
</section>

<section>
<h2>صفحات ورودی سایت</h2>
<p class="hint">مشخص کن بازدیدکننده هنگام ورود به دامنه و بخش بلاگ چه برگه‌ای را ببیند. فقط برگه‌های منتشرشده قابل انتخاب هستند.</p>
<div class="fields">
<label>برگه صفحه اصلی دامنه
<select name="homepage_page_id">
<option value="">نمایش پیش‌فرض سایت</option>
<?php foreach ($publishedPages as $page): ?>
<option value="<?= (int) $page['id'] ?>" <?= (string) ($settings['homepage_page_id'] ?? '') === (string) $page['id'] ? 'selected' : '' ?>><?= cms_escape((string) $page['title']) ?></option>
<?php endforeach; ?>
</select>
</label>
<label>برگه صفحه اصلی بلاگ
<select name="blog_homepage_page_id">
<option value="">نمایش فهرست پیش‌فرض بلاگ</option>
<?php foreach ($publishedPages as $page): ?>
<option value="<?= (int) $page['id'] ?>" <?= (string) ($settings['blog_homepage_page_id'] ?? '') === (string) $page['id'] ? 'selected' : '' ?>><?= cms_escape((string) $page['title']) ?></option>
<?php endforeach; ?>
</select>
</label>
</div>
<?php if ($publishedPages === []): ?><p class="hint">هنوز برگه منتشرشده‌ای برای انتخاب وجود ندارد. ابتدا یک برگه را منتشر کن.</p><?php endif; ?>
</section>

<footer><span class="hint">اطلاعات حساس مانند رمز عبور یا کلیدهای API در این بخش ذخیره نمی‌شوند.</span><button type="submit">ذخیره تنظیمات</button></footer>
</form>
</div>
<section class="settings-tab-panel" data-settings-panel="connections" hidden>
<section class="panel connection-panel">
<h2>اتصال تلگرام از طریق Cloudflare</h2>
<p class="hint">آدرس Worker و نام کاربری ربات را ثبت کن. کلید Gateway به‌صورت رمزنگاری‌شده در فضای خصوصی سرور نگهداری می‌شود؛ برای حفظ کلید فعلی، فیلد آن را خالی بگذار.</p>
<form method="post" class="settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_cloudflare">
<div class="fields">
<label>آدرس Worker تلگرام
<input name="telegram_worker_url" type="url" dir="ltr" value="<?= cms_escape((string)$cloudflareConfig['telegram_worker_url']) ?>" placeholder="https://your-worker.workers.dev" maxlength="500">
<small>آدرس اصلی Worker با HTTPS؛ بدون مسیر انتهایی.</small></label>
<label>نام کاربری ربات تلگرام
<input name="telegram_bot_username" dir="ltr" value="<?= cms_escape((string)$cloudflareConfig['telegram_bot_username']) ?>" placeholder="YourTelegramBot" maxlength="32">
<small>بدون علامت @ وارد کن.</small></label>
<label class="connection-secret">کلید Gateway تلگرام
<span class="secret-input-wrap"><input id="telegram-gateway-key" name="telegram_gateway_key" type="password" dir="ltr" autocomplete="new-password" spellcheck="false" maxlength="4096" placeholder="<?= $cloudflareConfig['telegram_gateway_key'] !== '' ? 'کلید ذخیره شده است؛ برای جایگزینی وارد کن' : 'مقدار Secret با نام GATEWAY_KEY در Cloudflare' ?>"><button type="button" class="api-key-toggle" data-toggle-password="telegram-gateway-key" aria-label="نمایش کلید" title="نمایش یا مخفی کردن کلید">◉</button></span>
<small><?= $cloudflareConfig['telegram_gateway_key'] !== '' ? 'کلید Gateway ذخیره شده است.' : 'هنوز کلیدی ذخیره نشده است.' ?></small></label>
</div>
<hr>
<h2>پراکسی گزارش‌های گوگل</h2>
<p class="hint">این بخش برای Worker اختصاصی Google Analytics و Search Console است. کلید آن مستقل از کلید تلگرام است. در حال حاضر فقط تنظیمات اتصال ذخیره می‌شوند؛ پس از آماده‌شدن مسیر Google Proxy، ماژول گزارش‌گیری به آن متصل خواهد شد.</p>
<div class="fields">
<label>آدرس Worker گوگل
<input name="google_proxy_url" type="url" dir="ltr" value="<?= cms_escape((string)$cloudflareConfig['google_proxy_url']) ?>" placeholder="https://google-proxy.workers.dev" maxlength="500">
<small>آدرس اصلی Worker اختصاصی گوگل با HTTPS.</small></label>
<label class="connection-secret">کلید اختصاصی Google Proxy
<span class="secret-input-wrap"><input id="google-proxy-key" name="google_proxy_key" type="password" dir="ltr" autocomplete="new-password" spellcheck="false" maxlength="4096" placeholder="<?= $cloudflareConfig['google_proxy_key'] !== '' ? 'کلید ذخیره شده است؛ برای جایگزینی وارد کن' : 'مقدار Secret با نام GOOGLE_PROXY_KEY در Cloudflare' ?>"><button type="button" class="api-key-toggle" data-toggle-password="google-proxy-key" aria-label="نمایش کلید" title="نمایش یا مخفی کردن کلید">◉</button></span>
<small><?= $cloudflareConfig['google_proxy_key'] !== '' ? 'کلید Google Proxy ذخیره شده است.' : 'هنوز کلیدی ذخیره نشده است.' ?></small></label>
</div>
<footer><span class="hint">کلیدها در خروجی صفحه نمایش داده نمی‌شوند و فقط هنگام جایگزینی دریافت می‌شوند.</span><button type="submit">ذخیره تنظیمات اتصالات</button></footer>
</form>
</section>
</section>

</main>
<main id="maintenance" class="maintenance-page settings-maintenance">
<header><div><p class="eyebrow">ابزارهای مدیریتی</p><h2>پشتیبان‌گیری و نگهداری</h2><p class="hint">امکانات حفاظتی و بهینه‌سازی سایت در همین صفحه تنظیمات.</p></div></header>
<?php if ($maintenanceError !== ''): ?><p class="notice error" role="alert"><?= cms_escape($maintenanceError) ?></p><?php endif; ?>
<?php if ($maintenanceNotice !== ''): ?><p class="notice success" role="status"><?= cms_escape($maintenanceNotice) ?></p><?php endif; ?>
<section class="maintenance-panel"><div><h2>پشتیبان‌گیری کامل سایت</h2><p>فایل‌های سایت، فضای خصوصی و دیتابیس در یک فایل ZIP قرار می‌گیرند. فایل پیکربندی هم داخل بسته است؛ بکاپ را محرمانه نگه دار.</p>
<?php if (!class_exists(ZipArchive::class)): ?><p class="maintenance-warning">افزونه ZIP در PHP فعال نیست؛ برای ساخت بکاپ باید ZipArchive را در php.ini فعال کنی.</p><?php endif; ?></div>
<form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="create_backup"><button type="submit" <?= class_exists(ZipArchive::class) ? '' : 'disabled' ?>>ساخت بکاپ کامل</button></form>
<?php if ($backups !== []): ?><div class="backup-list"><h3>بکاپ‌های موجود</h3><?php foreach ($backups as $backup): ?><div class="backup-row"><div><strong><?= cms_escape($backup['name']) ?></strong><small><?= cms_escape(gmdate('Y-m-d H:i:s', strtotime($backup['modified']))) ?> UTC · <?= cms_escape($formatBytes((int) $backup['size'])) ?></small></div><a href="?download=<?= rawurlencode($backup['name']) ?>">دریافت فایل</a></div><?php endforeach; ?></div><?php else: ?><p class="hint">هنوز بکاپی ساخته نشده است.</p><?php endif; ?></section>
<section class="maintenance-panel"><div><h2>بهینه‌سازی دیتابیس</h2><p>جدول‌ها بررسی و در صورت پشتیبانی بهینه می‌شوند؛ هیچ ردیف یا جدولی حذف نمی‌شود. بهتر است پیش از اجرا بکاپ بگیری.</p></div><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="optimize_database"><button type="submit">بررسی و بهینه‌سازی جدول‌ها</button></form>
<?php if ($maintenanceDetails !== [] && $maintenanceSummary === null): ?><div class="maintenance-results"><h3>نتیجه عملیات</h3><?php foreach ($maintenanceDetails as $item): ?><?php if (isset($item['name'])): ?><p>فایل بکاپ: <strong><?= cms_escape((string) $item['name']) ?></strong> · حجم <?= cms_escape($formatBytes((int) $item['size'])) ?></p><?php else: ?><p><strong><?= cms_escape((string) ($item['table'] ?? '')) ?></strong> — <?= cms_escape((string) ($item['status'] ?? '')) ?> — <?= cms_escape((string) ($item['message'] ?? '')) ?></p><?php endif; ?><?php endforeach; ?></div><?php endif; ?></section>
<section class="maintenance-panel danger-panel"><div><h2>حذف تاریخچه نسخه‌های برگه‌ها و نوشته‌ها</h2><p>فقط نسخه‌های قدیمی حذف می‌شوند؛ فایل JSON جاری و محتوای منتشرشده باقی می‌ماند. بکاپ‌های کامل ZIP حذف نمی‌شوند.</p></div><form method="post" class="danger-form"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="purge_revisions"><label class="confirm-check"><input type="checkbox" name="backup_confirm" value="yes" required> بکاپ کامل ساخته‌ام و در فهرست بالا موجود است.</label><label class="confirm-check"><input type="checkbox" name="confirm" value="yes" required> از حذف دائمی تاریخچه نسخه‌ها مطمئنم.</label><label>عبارت «پاکسازی نسخه‌ها» را وارد کن<input name="confirmation" autocomplete="off" required></label><button type="submit" class="danger-button">حذف همه نسخه‌های قدیمی</button></form>
<?php if (is_array($maintenanceSummary)): ?><div class="maintenance-results"><h3>گزارش پاکسازی</h3><p>محتواهای پردازش‌شده: <?= (int) $maintenanceSummary['processed'] ?></p><p>فایل‌های حذف‌شده: <?= (int) $maintenanceSummary['deleted_files'] ?></p><p>فضای آزادشده: <?= cms_escape($formatBytes((int) $maintenanceSummary['deleted_bytes'])) ?></p><p>موارد قفل‌شده: <?= (int) $maintenanceSummary['skipped'] ?></p><p>موارد باقی‌مانده: <?= (int) $maintenanceSummary['remaining'] ?></p><?php foreach ($maintenanceSummary['errors'] as $item): ?><p class="result-error">شناسه محتوا <?= (int) $item['title'] ?>: <?= cms_escape((string) $item['message']) ?></p><?php endforeach; ?></div><?php endif; ?></section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const tabs = document.querySelectorAll('[data-settings-tab]');
    const panels = document.querySelectorAll('[data-settings-panel]');
    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            const selected = tab.getAttribute('data-settings-tab');
            tabs.forEach(function (item) {
                const active = item === tab;
                item.classList.toggle('is-active', active);
                item.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            panels.forEach(function (panel) {
                panel.hidden = panel.getAttribute('data-settings-panel') !== selected;
            });
        });
    });
    document.querySelectorAll('[data-toggle-password]').forEach(function (button) {
        button.addEventListener('click', function () {
            const input = document.getElementById(button.getAttribute('data-toggle-password'));
            if (!input) return;
            const visible = input.type === 'password';
            input.type = visible ? 'text' : 'password';
            button.setAttribute('aria-label', visible ? 'مخفی کردن کلید' : 'نمایش کلید');
            button.setAttribute('title', visible ? 'مخفی کردن کلید' : 'نمایش کلید');
        });
    });
    if (<?= json_encode(($_POST['action'] ?? '') === 'save_cloudflare') ?>) {
        const connectionTab = document.querySelector('[data-settings-tab="connections"]');
        if (connectionTab) connectionTab.click();
    }
});
</script>
</body>
</html>
