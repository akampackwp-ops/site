<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/audit_record.php';

cms_admin_security_headers();

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('roles.manage');
$securityDirectory = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'security';
$directory = $securityDirectory . DIRECTORY_SEPARATOR . 'audit';
$monthPattern = '/\\A[0-9]{4}-(0[1-9]|1[0-2])\\z/D';
$selectedMonth = $_GET['month'] ?? gmdate('Y-m');
if (!is_string($selectedMonth) || preg_match($monthPattern, $selectedMonth) !== 1) {
    $selectedMonth = gmdate('Y-m');
}

$months = [];
$records = [];
$error = '';
$eventLabels = [
    'login_success' => 'ورود موفق',
    'login_session_regeneration_failed' => 'خطای نوسازی نشست هنگام ورود',
    'login_failure' => 'ورود ناموفق',
    'login_rate_limited' => 'محدودیت دفعات ورود',
    'login_csrf_rejected' => 'رد توکن امنیتی ورود',
    'login_invalid_input' => 'ورودی نامعتبر ورود',
    'login_rehash_conflict' => 'تعارض هنگام به‌روزرسانی hash گذرواژه',
    'login_rehash_failed' => 'خطا در بازسازی امن hash گذرواژه',
    'logout_success' => 'خروج موفق',
    'logout_csrf_rejected' => 'رد توکن امنیتی خروج',
    'user_created' => 'ساخت حساب کاربری',
    'user_status_changed' => 'تغییر وضعیت حساب',
    'user_management_csrf_rejected' => 'رد توکن امنیتی مدیریت کاربران',
    'password_change_csrf_rejected' => 'رد توکن امنیتی تغییر گذرواژه',
    'password_change_failed' => 'تغییر ناموفق گذرواژه',
    'password_change_conflict' => 'تعارض هنگام تغییر گذرواژه',
    'password_change_success' => 'تغییر موفق گذرواژه',
    'role_created' => 'ساخت نقش',
    'role_permissions_updated' => 'تغییر مجوزهای نقش',
    'role_management_csrf_rejected' => 'رد توکن امنیتی مدیریت نقش',
    'user_role_changed' => 'تغییر نقش حساب',
    'content_management_csrf_rejected' => 'رد توکن امنیتی مدیریت محتوا',
    'content_draft_created' => 'ایجاد پیش‌نویس محتوا',
    'content_draft_updated' => 'ویرایش پیش‌نویس محتوا',
    'content_published_updated' => 'ویرایش محتوای منتشرشده',
    'content_status_changed_to_draft' => 'بازگردانی محتوای منتشرشده به پیش‌نویس',
    'content_deleted' => 'حذف محتوا',
    'content_bulk_action' => 'عملیات گروهی محتوا',
    'content_archived' => 'بایگانی محتوا',
    'content_restored' => 'بازگردانی محتوا به پیش‌نویس',
    'content_published' => 'انتشار محتوا',
    'content_unpublished' => 'لغو انتشار محتوا',
    'media_upload_success' => 'بارگذاری رسانه',
    'media_alt_updated' => 'ویرایش متن جایگزین تصویر',
    'media_deleted' => 'حذف رسانه',
    'media_management_csrf_rejected' => 'رد توکن امنیتی مدیریت رسانه',
    'menu_management_csrf_rejected' => 'رد توکن امنیتی مدیریت منو',
    'menu_created' => 'ساخت منو',
    'menu_status_changed' => 'تغییر وضعیت منو',
    'menu_item_created' => 'افزودن پیوند به منو',
    'menu_item_updated' => 'ویرایش پیوند منو',
    'menu_item_deleted' => 'حذف پیوند منو',
    'menu_deleted' => 'حذف منو',
    'settings_management_csrf_rejected' => 'رد توکن امنیتی تنظیمات',
    'site_settings_updated' => 'به‌روزرسانی تنظیمات سایت',
    'profile_updated' => 'به‌روزرسانی نمایه کاربر',
    'profile_and_password_updated' => 'به‌روزرسانی نمایه و گذرواژه',
    'media_directory_import' => 'درون‌ریزی پوشه رسانه',
    'menu_html_updated' => 'به‌روزرسانی کد HTML منو',
    'menu_html_and_appearance_updated' => 'به‌روزرسانی کد HTML و نمایش منو',
    'github_connection_csrf_rejected' => 'رد توکن امنیتی اتصال GitHub',
    'github_connection_updated' => 'به‌روزرسانی اتصال GitHub',
    'github_connection_tested' => 'آزمایش اتصال GitHub',
    'github_connection_removed' => 'حذف اتصال GitHub',
    'module_management_csrf_rejected' => 'رد توکن امنیتی مدیریت ماژول‌ها',
    'module_installed' => 'نصب ماژول',
    'module_activated' => 'فعال‌سازی ماژول',
    'module_deactivated' => 'غیرفعال‌سازی ماژول',
    'module_emergency_deactivated' => 'غیرفعال‌سازی اضطراری ماژول',
    'module_lifecycle_failed' => 'خطا در چرخه عمر ماژول',
    'seo_settings_csrf_rejected' => 'رد توکن امنیتی تنظیمات سئو',
    'seo_settings_updated' => 'به‌روزرسانی تنظیمات سئو',
    'full_site_backup_created' => 'ایجاد پشتیبان کامل سایت',
    'backup_download_requested' => 'درخواست دریافت فایل پشتیبان',
    'database_tables_optimized' => 'بهینه‌سازی جدول‌های پایگاه داده',
    'content_revision_history_purged' => 'پاک‌سازی تاریخچه بازبینی محتوا',
    'multilingual_target_languages_updated' => 'به‌روزرسانی زبان‌های مقصد',
    'multilingual_translation_robots_updated' => 'تغییر robots ترجمه',
    'system_update_release_created' => 'ساخت نسخه جدید سامانه',
    'system_update_package_imported' => 'درون‌ریزی نسخه سامانه',
];

if (is_dir($directory) && !is_link($directory) && is_readable($directory)
    && is_dir($securityDirectory) && !is_link($securityDirectory)) {
    $resolvedDirectory = realpath($directory);
    $expectedParent = realpath($securityDirectory);
    $privateRoot = realpath(CMS_PRIVATE_PATH);
    if ($resolvedDirectory === false || $expectedParent === false || $privateRoot === false
        || $expectedParent !== $privateRoot . DIRECTORY_SEPARATOR . 'security'
        || dirname($resolvedDirectory) !== $expectedParent) {
        $error = 'مسیر گزارش امنیتی قابل تأیید نیست.';
    } elseif (PHP_OS_FAMILY !== 'Windows'
        && (($securityDirectoryInfo = @stat($securityDirectory)) === false
            || (($securityDirectoryInfo['mode'] & 0077) !== 0)
            || ($auditDirectoryInfo = @stat($directory)) === false
            || (($auditDirectoryInfo['mode'] & 0077) !== 0))) {
        $error = 'مجوزهای پوشه گزارش امنیتی بیش از حد باز است.';
    } else {
        $entries = scandir($directory);
        if ($entries === false) {
            $error = 'فهرست گزارش‌ها قابل خواندن نیست.';
        } else {
            foreach ($entries as $entry) {
                if (preg_match('/\\A[0-9]{4}-(0[1-9]|1[0-2])\\.jsonl\\z/D', $entry) !== 1) {
                    continue;
                }
                $candidate = $directory . DIRECTORY_SEPARATOR . $entry;
                if (is_link($candidate) || !is_file($candidate)) {
                    continue;
                }
                $months[] = substr($entry, 0, 7);
            }
            rsort($months, SORT_STRING);
        }
    }
} elseif (file_exists($directory) || is_link($directory)) {
    $error = 'پوشه گزارش امنیتی معتبر نیست.';
}

if ($error === '' && in_array($selectedMonth, $months, true)) {
    $path = $directory . DIRECTORY_SEPARATOR . $selectedMonth . '.jsonl';
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        $error = 'گزارش انتخاب‌شده قابل باز شدن نیست.';
    } else {
        try {
            $opened = fstat($handle);
            clearstatcache(true, $path);
            $pathInfo = @lstat($path);
            $resolvedPath = realpath($path);
            if (!is_array($opened) || !is_array($pathInfo)
                || (($opened['mode'] & 0170000) !== 0100000)
                || (($pathInfo['mode'] & 0170000) !== 0100000)
                || $opened['dev'] !== $pathInfo['dev']
                || $opened['ino'] !== $pathInfo['ino']
                || $resolvedPath === false
                || dirname($resolvedPath) !== $resolvedDirectory
                || !isset($opened['size']) || !is_int($opened['size'])
                || $opened['size'] > 8388608
                || (PHP_OS_FAMILY !== 'Windows' && (($opened['mode'] & 0077) !== 0))) {
                $error = 'هویت یا اندازه فایل گزارش معتبر نیست.';
            } elseif (!flock($handle, LOCK_SH)) {
                $error = 'قفل خواندن گزارش برقرار نشد.';
            } else {
                clearstatcache(true, $path);
                $locked = fstat($handle);
                $lockedPath = @lstat($path);
                if (!is_array($locked) || !is_array($lockedPath)
                    || $locked['dev'] !== $lockedPath['dev']
                    || $locked['ino'] !== $lockedPath['ino']
                    || (($lockedPath['mode'] & 0170000) !== 0100000)
                    || !isset($locked['size']) || !is_int($locked['size'])
                    || $locked['size'] > 8388608
                    || (PHP_OS_FAMILY !== 'Windows' && (($locked['mode'] & 0077) !== 0))) {
                    $error = 'فایل گزارش هنگام خواندن تغییر کرده است.';
                } else {
                    $lockedSize = $locked['size'];
                    $contents = stream_get_contents($handle, 8388609);
                    if (!is_string($contents) || strlen($contents) > 8388608) {
                        $error = 'محتوای گزارش از حد مجاز بیشتر است.';
                    } else {
                        clearstatcache(true, $path);
                        $afterReadHandle = fstat($handle);
                        $afterReadPath = @lstat($path);
                        $afterReadResolved = @stat($path);
                        $readMetadataMatches = is_array($afterReadHandle)
                            && is_array($afterReadPath)
                            && is_array($afterReadResolved)
                            && (($afterReadHandle['mode'] & 0170000) === 0100000)
                            && (($afterReadPath['mode'] & 0170000) === 0100000)
                            && (($afterReadResolved['mode'] & 0170000) === 0100000)
                            && $afterReadHandle['dev'] === $locked['dev']
                            && $afterReadHandle['ino'] === $locked['ino']
                            && $afterReadPath['dev'] === $locked['dev']
                            && $afterReadPath['ino'] === $locked['ino']
                            && $afterReadResolved['dev'] === $locked['dev']
                            && $afterReadResolved['ino'] === $locked['ino']
                            && isset($afterReadHandle['size'], $afterReadPath['size'], $afterReadResolved['size'])
                            && $afterReadHandle['size'] === $lockedSize
                            && $afterReadPath['size'] === $lockedSize
                            && $afterReadResolved['size'] === $lockedSize
                            && (PHP_OS_FAMILY === 'Windows'
                                || ((($afterReadHandle['mode'] & 0077) === 0)
                                    && (($afterReadPath['mode'] & 0077) === 0)
                                    && (($afterReadResolved['mode'] & 0077) === 0)));
                        if (!$readMetadataMatches) {
                            $error = 'فایل گزارش هنگام خواندن تغییر کرده است.';
                        } else {
                            $lines = preg_split('/\\r?\\n/', $contents, -1, PREG_SPLIT_NO_EMPTY);
                        }
                        if (is_array($lines ?? null)) {
                            foreach ($lines as $line) {
                                try {
                                    $record = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
                                } catch (JsonException) {
                                    continue;
                                }
                                $normalizedRecord = cms_audit_record_normalize(
                                    $record,
                                    $eventLabels,
                                    $selectedMonth
                                );
                                if ($normalizedRecord === null) {
                                    continue;
                                }
                                $records[] = $normalizedRecord;
                            }
                        }
                    }
                }
            }
        } finally {
            cms_audit_record_close_handle($handle);
        }
    }
}
$records = array_slice(array_reverse($records), 0, 100);
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>گزارش امنیتی</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/audit.css')) ?>">
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'audit'; $adminTitle = 'گزارش امنیتی'; require __DIR__ . '/layout-start.php'; ?>
<main>
<header>


</header>
<?php if ($error !== ''): ?><div class="notice"><?= cms_escape($error) ?></div><?php endif; ?>
<section class="panel">
<form class="toolbar" method="get">
<label for="month">ماه گزارش
<select id="month" name="month">
<?php foreach ($months as $month): ?>
<option value="<?= cms_escape($month) ?>" <?= $month === $selectedMonth ? 'selected' : '' ?>><?= cms_escape($month) ?></option>
<?php endforeach; ?>
</select>
</label>
<button type="submit">نمایش گزارش</button>
</form>
<?php if ($months === [] && $error === ''): ?>
<div class="empty">هنوز گزارشی ثبت نشده است.</div>
<?php elseif (!in_array($selectedMonth, $months, true) && $error === ''): ?>
<div class="empty">برای این ماه گزارشی وجود ندارد.</div>
<?php elseif ($records === [] && $error === ''): ?>
<div class="empty">رویداد معتبری در این گزارش پیدا نشد.</div>
<?php elseif ($records !== []): ?>
<div class="table-wrap">
<table>
<thead><tr><th>زمان (UTC)</th><th>رویداد</th><th>شناسه ناشناس کاربر</th><th>شناسه ناشناس IP</th></tr></thead>
<tbody>
<?php foreach ($records as $record): ?>
<tr>
<td><?= cms_escape($record['time']) ?></td>
<td><?= cms_escape($record['event']) ?></td>
<td><?= cms_escape($record['user_ref']) ?></td>
<td><?= cms_escape($record['ip_ref']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<p class="hint">فقط ۱۰۰ رویداد آخر نمایش داده می‌شود. شناسه‌های کاربر و IP به‌صورت HMAC ناشناس‌سازی شده‌اند؛ این صفحه هیچ گذرواژه، نشانی IP خام یا محتوای خصوصی را نمایش نمی‌دهد.</p>
<?php endif; ?>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
