<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/site_maintenance.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('settings.manage');
$pdo = cms_auth_db();
$error = '';
$notice = '';
$details = [];
$summary = null;

if (isset($_GET['download'])) {
    $name = is_string($_GET['download']) ? $_GET['download'] : '';
    if (preg_match('/\Abackup-[0-9]{8}-[0-9]{6}-[a-f0-9]{32}\.zip\z/D', $name) !== 1) {
        http_response_code(404);
        exit('فایل پشتیبان پیدا نشد.');
    }
    $directory = cms_maintenance_backup_directory();
    $path = $directory . DIRECTORY_SEPARATOR . $name;
    if (is_link($path) || !is_file($path) || realpath($path) === false
        || dirname(realpath($path)) !== $directory) {
        http_response_code(404);
        exit('فایل پشتیبان پیدا نشد.');
    }
    header('Content-Type: application/zip');
    header('Content-Length: ' . (string) filesize($path));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('maintenance_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    try {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        if ($action === 'purge_revisions') {
            if (($_POST['confirm'] ?? '') !== 'yes' || ($_POST['backup_confirm'] ?? '') !== 'yes'
                || ($_POST['confirmation'] ?? '') !== 'پاکسازی نسخه‌ها') {
                throw new InvalidArgumentException('برای پاکسازی، وجود بکاپ، دو تیک تأیید و عبارت «پاکسازی نسخه‌ها» لازم است.');
            }
            if (cms_maintenance_backup_list() === []) {
                throw new InvalidArgumentException('ابتدا یک بکاپ کامل بساز؛ بدون وجود بکاپ، پاکسازی تاریخچه مجاز نیست.');
            }
        }
        if (!in_array($action, ['create_backup', 'optimize_database', 'purge_revisions'], true)) {
            throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
        }
        $pdo->beginTransaction();
        if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
            throw new RuntimeException('دسترسی نگهداری لغو شده است.');
        }
        $pdo->commit();

        if ($action === 'create_backup') {
            $result = cms_maintenance_backup_create($pdo);
            $notice = 'بکاپ کامل با موفقیت ساخته شد.';
            $details = [$result];
            cms_security_audit_log('full_site_backup_created', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'optimize_database') {
            $details = cms_maintenance_database_optimize($pdo);
            $notice = 'بررسی و بهینه‌سازی جدول‌های دیتابیس به پایان رسید. هیچ ردیفی حذف نشده است.';
            cms_security_audit_log('database_tables_optimized', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } else {
            $summary = cms_maintenance_purge_all_revisions($pdo, (int) $actor['id']);
            $notice = 'عملیات پاکسازی نسخه‌های محتوا به پایان رسید.';
            cms_security_audit_log('content_revision_history_purged', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        }
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('CMS maintenance operation failed: ' . $exception->getMessage());
        $error = 'عملیات انجام نشد یا کامل نشد. جزئیات فنی در گزارش خطای سرور ثبت شده است.';
    }
}

$backups = [];
try {
    $backups = cms_maintenance_backup_list();
} catch (Throwable $exception) {
    $error = $error !== '' ? $error : 'فهرست بکاپ‌ها در دسترس نیست.';
}
$formatBytes = static function (int $bytes): string {
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
};
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>نگهداری و پشتیبان‌گیری</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/maintenance.css')) ?>">
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'maintenance'; $adminTitle = 'نگهداری'; require __DIR__ . '/layout-start.php'; ?>
<main class="maintenance-page">
<header><div><p class="eyebrow">سلامت و حفاظت اطلاعات</p><h1>نگهداری سایت</h1><p class="hint">پشتیبان‌گیری، بهینه‌سازی دیتابیس و مدیریت نسخه‌های قدیمی محتوا.</p></div></header>
<?php if ($error !== ''): ?><p class="notice error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="notice success" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>

<section class="maintenance-panel">
<div><h2>پشتیبان‌گیری کامل</h2><p>یک فایل ZIP شامل فایل‌های نصب، قالب، ماژول‌ها، رسانه‌ها، فضای خصوصی و خروجی‌ها به‌همراه نسخه کامل دیتابیس می‌سازد. فایل فقط در فضای خصوصی نگهداری می‌شود و از همین پنل دریافت می‌شود.</p><p class="hint">پوشه بکاپ درون بکاپ قرار نمی‌گیرد. فایل پیکربندی نیز داخل بسته است و باید مانند رمز عبور محرمانه نگهداری شود.</p>
<?php if (!class_exists(ZipArchive::class)): ?><p class="maintenance-warning">افزونه ZIP در PHP فعال نیست؛ برای ساخت بکاپ باید ZipArchive را در php.ini فعال کنی.</p><?php endif; ?></div>
<form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="create_backup"><button type="submit" <?= class_exists(ZipArchive::class) ? '' : 'disabled' ?>>ساخت بکاپ کامل</button></form>
<?php if ($backups !== []): ?>
<div class="backup-list"><h3>بکاپ‌های موجود</h3>
<?php foreach ($backups as $backup): ?>
<div class="backup-row"><div><strong><?= cms_escape($backup['name']) ?></strong><small><?= cms_escape(gmdate('Y-m-d H:i:s', strtotime($backup['modified']))) ?> UTC · <?= cms_escape($formatBytes((int) $backup['size'])) ?></small></div><a href="?download=<?= rawurlencode($backup['name']) ?>">دریافت فایل</a></div>
<?php endforeach; ?>
</div>
<?php else: ?><p class="hint">هنوز بکاپی ساخته نشده است.</p><?php endif; ?>
</section>

<section class="maintenance-panel">
<div><h2>بهینه‌سازی دیتابیس</h2><p>جدول‌های دیتابیس را بررسی و در صورت پشتیبانی موتور جدول بهینه می‌کند. این عملیات برای حذف محتوا یا کاربران طراحی نشده و هیچ دستور حذف ردیف یا جدول اجرا نمی‌کند. بهتر است پیش از اجرا یک بکاپ کامل بگیری.</p></div>
<form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="optimize_database"><button type="submit">بررسی و بهینه‌سازی جدول‌ها</button></form>
<?php if ($details !== [] && $summary === null): ?><div class="maintenance-results"><h3>نتیجه جدول‌ها</h3><?php foreach ($details as $item): ?><?php if (isset($item['name'])): ?><p>فایل بکاپ: <strong><?= cms_escape((string) $item['name']) ?></strong> · حجم <?= cms_escape($formatBytes((int) $item['size'])) ?></p><?php else: ?><p><strong><?= cms_escape((string) ($item['table'] ?? '')) ?></strong> — <?= cms_escape((string) ($item['status'] ?? '')) ?> — <?= cms_escape((string) ($item['message'] ?? '')) ?></p><?php endif; ?><?php endforeach; ?></div><?php endif; ?>
</section>

<section class="maintenance-panel danger-panel">
<div><h2>پاکسازی رونوشت‌ها و نسخه‌های پشتیبان محتوا</h2><p>تمام نسخه‌های تاریخچه برگه‌ها و نوشته‌ها را حذف می‌کند؛ فایل JSON جاری و محتوای منتشرشده دست‌نخورده می‌ماند. بکاپ‌های کامل ZIP نیز هرگز حذف نمی‌شوند.</p><p class="hint">در صورت قفل بودن یک محتوا یا ناسازگاری فایل‌ها، آن مورد رد می‌شود و در گزارش نمایش داده می‌شود. برای ایمنی، بکاپ کامل بگیر پیش از اجرا.</p></div>
<form method="post" class="danger-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="purge_revisions">
<label class="confirm-check"><input type="checkbox" name="backup_confirm" value="yes" required> بکاپ کامل سایت را ساخته‌ام و آن را در فهرست بالا می‌بینم.</label>
<label class="confirm-check"><input type="checkbox" name="confirm" value="yes" required> متوجه‌ام که تاریخچه نسخه‌ها برای همیشه حذف می‌شود.</label>
<label>برای تأیید، عبارت «پاکسازی نسخه‌ها» را وارد کن<input name="confirmation" autocomplete="off" required></label>
<button type="submit" class="danger-button">حذف همه نسخه‌های قدیمی</button>
</form>
<?php if (is_array($summary)): ?>
<div class="maintenance-results"><h3>گزارش پاکسازی</h3><p>محتواهای پردازش‌شده: <?= (int) $summary['processed'] ?></p><p>فایل‌های نسخه حذف‌شده: <?= (int) $summary['deleted_files'] ?></p><p>فضای آزادشده: <?= cms_escape($formatBytes((int) $summary['deleted_bytes'])) ?></p><p>موارد قفل‌شده: <?= (int) $summary['skipped'] ?></p><p>موارد باقی‌مانده برای اجرای بعدی: <?= (int) $summary['remaining'] ?></p>
<?php foreach ($summary['errors'] as $item): ?><p class="result-error">شناسه محتوا <?= (int) $item['title'] ?>: <?= cms_escape((string) $item['message']) ?></p><?php endforeach; ?></div>
<?php endif; ?>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
