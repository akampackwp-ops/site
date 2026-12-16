<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';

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
                || $opened['size'] > 8388608) {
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
                    || (($lockedPath['mode'] & 0170000) !== 0100000)) {
                    $error = 'فایل گزارش هنگام خواندن تغییر کرده است.';
                } else {
                    $contents = stream_get_contents($handle, 8388609);
                    if (!is_string($contents) || strlen($contents) > 8388608) {
                        $error = 'محتوای گزارش از حد مجاز بیشتر است.';
                    } else {
                        $lines = preg_split('/\\r?\\n/', $contents, -1, PREG_SPLIT_NO_EMPTY);
                        if (is_array($lines)) {
                            foreach ($lines as $line) {
                                try {
                                    $record = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
                                } catch (JsonException) {
                                    continue;
                                }
                                if (!is_array($record)
                                    || !isset($record['time'], $record['event'])
                                    || !is_string($record['time'])
                                    || !is_string($record['event'])
                                    || !isset($eventLabels[$record['event']])
                                    || preg_match('/\\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\\z/D', $record['time']) !== 1
                                    || substr($record['time'], 0, 7) !== $selectedMonth) {
                                    continue;
                                }
                                $records[] = [
                                    'time' => $record['time'],
                                    'event' => $eventLabels[$record['event']],
                                    'user_ref' => isset($record['user_ref']) && is_string($record['user_ref'])
                                        ? $record['user_ref'] : '—',
                                    'ip_ref' => isset($record['ip_ref']) && is_string($record['ip_ref'])
                                        ? $record['ip_ref'] : '—',
                                ];
                            }
                        }
                    }
                }
            }
        } finally {
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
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
<style>
*{box-sizing:border-box}
body{margin:0;background:#f4f7f8;color:#1d2b35;font-family:Tahoma,Arial,sans-serif}
main{width:min(1120px,100%);margin:0 auto;padding:32px 20px 60px}
header{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:24px}
h1{margin:0;font-size:23px}
.back{color:#31566a;text-decoration:none;font-size:13px}
.panel{padding:22px;background:#fff;border:1px solid #e1e8ec;border-radius:12px}
.toolbar{display:flex;align-items:end;gap:12px;margin-bottom:18px}
label{display:grid;gap:7px;font-size:12px}
select{min-width:170px;padding:10px;border:1px solid #d5dfe4;border-radius:8px;background:#fff;font:inherit}
button{padding:10px 15px;border:1px solid #234b60;border-radius:8px;background:#234b60;color:#fff;font:inherit;font-size:12px;cursor:pointer}
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;min-width:650px;font-size:12px}
th,td{padding:12px 10px;border-bottom:1px solid #edf0f2;text-align:right;white-space:nowrap}
th{color:#71808a;font-weight:600}
.empty,.notice{padding:16px;border-radius:8px;background:#f4f7f8;color:#71808a;font-size:12px;line-height:1.9}
.notice{margin-bottom:16px;background:#fff0ef;color:#8b2924}
.hint{margin:14px 0 0;color:#71808a;font-size:11px;line-height:1.9}
@media(max-width:600px){main{padding:22px 14px 40px}header{align-items:flex-start;flex-direction:column}.panel{padding:15px}.toolbar{align-items:stretch;flex-direction:column}select{width:100%}}
</style>
</head>
<body>
<main>
<header>
<h1>گزارش رویدادهای امنیتی</h1>
<a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">بازگشت به داشبورد</a>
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
</body>
</html>
