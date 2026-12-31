<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('settings.manage');
header('Cache-Control: no-store, private, max-age=0, must-revalidate');
header('Pragma: no-cache');

$report = [
    'checked' => 0, 'match' => 0, 'mismatch' => 0, 'missing' => 0,
    'legacy' => 0, 'invalid' => 0, 'skipped' => 0, 'items' => [], 'truncated' => false,
    'bytes_processed' => 0,
];
$error = '';
$favicon = ['status' => 'unknown', 'public_id' => '', 'detail' => 'تنظیم فایکون بررسی نشده است.'];

try {
    if (!defined('CMS_PRIVATE_PATH')) {
        throw new RuntimeException('مسیر ذخیره‌سازی خصوصی پیکربندی نشده است.');
    }
    $privateRoot = realpath(CMS_PRIVATE_PATH);
    if ($privateRoot === false || is_link(CMS_PRIVATE_PATH) || !is_dir($privateRoot)) {
        throw new RuntimeException('ریشه ذخیره‌سازی خصوصی امن یا در دسترس نیست.');
    }

    $publicRootPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'media';
    $publicRoot = realpath($publicRootPath);
    if ($publicRoot === false || is_link($publicRootPath) || !is_dir($publicRoot)) {
        $publicRoot = null;
    }
    $privateMediaPath = $privateRoot . DIRECTORY_SEPARATOR . 'media';
    $privateRoots = [];
    foreach ([$privateMediaPath . DIRECTORY_SEPARATOR . 'files', $privateMediaPath] as $candidate) {
        $real = realpath($candidate);
        if ($real !== false && !is_link($candidate) && is_dir($real)
            && dirname($real) === ($candidate === $privateMediaPath ? $privateRoot : $privateMediaPath)) {
            $privateRoots[] = $real;
        }
    }

    $pdo = cms_auth_db();
    $report['database'] = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $total = (int) $pdo->query('SELECT COUNT(*) FROM media_items')->fetchColumn();
    $report['total'] = $total;
    $limit = 2000;
    $byteBudget = 536870912;
    $rows = $pdo->query(
        'SELECT public_id, stored_name, content_sha256, mime_type, file_size
         FROM media_items ORDER BY id LIMIT ' . $limit
    )->fetchAll(PDO::FETCH_ASSOC);
    $report['truncated'] = $total > count($rows);
    $report['row_truncated'] = $report['truncated'];

    $safeName = static fn (string $name): bool =>
        preg_match('/\\A[A-Za-z0-9_\\p{L}\\p{N}][A-Za-z0-9._ \\p{L}\\p{N}-]{0,254}\\.(?:jpg|jpeg|png|webp|mp4|webm)\\z/uD', $name) === 1
        && !str_contains($name, '..');
    $resolveExisting = static function (string $name) use ($privateRoots, $publicRoot, $safeName): ?string {
        $roots = preg_match('/\\A[a-f0-9]{64}\\z/D', $name) === 1
            ? $privateRoots
            : ($safeName($name) && $publicRoot !== null ? [$publicRoot] : []);
        foreach ($roots as $root) {
            $candidate = $root . DIRECTORY_SEPARATOR . $name;
            clearstatcache(true, $candidate);
            $info = @lstat($candidate);
            $real = realpath($candidate);
            if (is_array($info) && (($info['mode'] & 0170000) === 0100000)
                && !is_link($candidate) && $real !== false
                && dirname($real) === $root && is_readable($real)) {
                return $real;
            }
        }
        return null;
    };

    foreach ($rows as $row) {
        $report['checked']++;
        $name = (string) ($row['stored_name'] ?? '');
        $expected = (string) ($row['content_sha256'] ?? '');
        $item = [
            'public_id' => (string) ($row['public_id'] ?? ''),
            'stored_name' => $name,
            'mime_type' => (string) ($row['mime_type'] ?? ''),
            'database_hash' => preg_match('/\\A[a-f0-9]{64}\\z/D', $expected) === 1 ? substr($expected, 0, 16) . '…' : '—',
            'file_hash' => '—', 'status' => 'invalid', 'detail' => '',
        ];
        if ($name === '' || (preg_match('/\\A[a-f0-9]{64}\\z/D', $name) !== 1 && !$safeName($name))
            || preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $item['public_id']) !== 1) {
            $item['detail'] = 'شناسه یا نام فایل ثبت‌شده معتبر نیست.';
            $report['invalid']++;
            $report['items'][] = $item;
            continue;
        }
        $file = $resolveExisting($name);
        if ($file === null) {
            $item['status'] = 'missing';
            $item['detail'] = 'فایل در مسیر مجاز ذخیره‌سازی پیدا نشد.';
            $report['missing']++;
            $report['items'][] = $item;
            continue;
        }
        $actualSize = @filesize($file);
        if (is_int($actualSize) && $actualSize > ($byteBudget - $report['bytes_processed'])) {
            $item['status'] = 'skipped';
            $item['detail'] = 'برای جلوگیری از فشار زیاد به سرور، این فایل از سقف ۵۱۲ مگابایت پردازش این نوبت عبور می‌کند.';
            $report['skipped']++;
            $report['truncated'] = true;
            $report['items'][] = $item;
            continue;
        }
        $actualHash = is_int($actualSize) ? @hash_file('sha256', $file) : false;
        $actualMime = class_exists(finfo::class) ? (new finfo(FILEINFO_MIME_TYPE))->file($file) : false;
        if (!is_int($actualSize) || !is_string($actualHash)
            || $actualSize !== (int) ($row['file_size'] ?? -1)
            || !is_string($actualMime) || $actualMime !== $item['mime_type']) {
            $item['status'] = 'mismatch';
            $item['detail'] = 'اندازه یا نوع واقعی فایل با metadata دیتابیس تطبیق ندارد.';
            $report['mismatch']++;
            $report['items'][] = $item;
            continue;
        }
        $report['bytes_processed'] += $actualSize;
        $item['file_hash'] = substr($actualHash, 0, 16) . '…';
        if ($expected === '') {
            $item['status'] = 'legacy';
            $item['detail'] = 'فایل سالم و قابل‌خواندن است، اما رکورد هنوز SHA-256 ذخیره‌شده ندارد.';
            $report['legacy']++;
        } elseif (preg_match('/\\A[a-f0-9]{64}\\z/D', $expected) !== 1) {
            $item['status'] = 'invalid';
            $item['detail'] = 'مقدار SHA-256 دیتابیس معتبر نیست.';
            $report['invalid']++;
        } elseif (!hash_equals($expected, $actualHash)) {
            $item['status'] = 'mismatch';
            $item['detail'] = 'SHA-256 فایل با مقدار ذخیره‌شده در دیتابیس متفاوت است.';
            $report['mismatch']++;
        } else {
            $item['status'] = 'match';
            $item['detail'] = 'فایل، اندازه، MIME و SHA-256 مطابق هستند.';
            $report['match']++;
        }
        $report['items'][] = $item;
    }

    try {
        $setting = $pdo->query('SELECT favicon_media_public_id FROM site_settings LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $faviconId = is_array($setting) ? (string) ($setting['favicon_media_public_id'] ?? '') : '';
        $favicon['public_id'] = $faviconId;
        if ($faviconId === '') {
            $favicon['status'] = 'unset';
            $favicon['detail'] = 'فایکون اختصاصی در تنظیمات سایت انتخاب نشده است.';
        } elseif (preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $faviconId) !== 1) {
            $favicon['status'] = 'invalid';
            $favicon['detail'] = 'شناسه فایکون در تنظیمات معتبر نیست.';
        } else {
            $lookup = $pdo->prepare('SELECT stored_name, mime_type FROM media_items WHERE public_id = :id LIMIT 1');
            $lookup->execute(['id' => $faviconId]);
            $icon = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!is_array($icon) || !in_array((string) ($icon['mime_type'] ?? ''), ['image/png', 'image/jpeg', 'image/webp'], true)) {
                $favicon['status'] = 'invalid';
                $favicon['detail'] = 'رسانه انتخاب‌شده وجود ندارد یا نوع آن برای فایکون مجاز نیست.';
            } elseif ($resolveExisting((string) $icon['stored_name']) === null) {
                $favicon['status'] = 'missing';
                $favicon['detail'] = 'رکورد فایکون وجود دارد اما فایل آن پیدا نشد.';
            } else {
                $favicon['status'] = 'match';
                $favicon['detail'] = 'رکورد فایکون و فایل تصویر در مسیر مجاز موجود است.';
            }
        }
    } catch (Throwable $faviconError) {
        $favicon['status'] = 'schema';
        $favicon['detail'] = 'ستون تنظیم فایکون در دسترس نیست یا قابل‌خواندن نیست: ' . get_class($faviconError);
    }

    $manifestPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'site-favicon.html';
    $manifestInfo = @lstat($manifestPath);
    $manifest = is_array($manifestInfo) && (($manifestInfo['mode'] & 0170000) === 0100000)
        && !is_link($manifestPath) ? @file_get_contents($manifestPath) : false;
    $favicon['manifest'] = is_string($manifest) && preg_match('/\\A<link rel="icon" href="\\/[^"]+" type="image\\/(?:png|jpeg|webp)">\\z/D', trim($manifest)) === 1
        ? 'valid'
        : 'missing_or_invalid';
} catch (Throwable $exception) {
    $error = 'بررسی کامل نشد: ' . $exception->getMessage();
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>سلامت رسانه و فایکون</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<style>
.media-integrity-summary{display:flex;flex-wrap:wrap;gap:10px;margin:16px 0}
.media-integrity-summary span{padding:9px 12px;border:1px solid var(--border-color,#ddd);border-radius:7px}
.media-integrity-table{width:100%;border-collapse:collapse}
.media-integrity-table th,.media-integrity-table td{padding:9px;text-align:right;border-bottom:1px solid var(--border-color,#ddd);vertical-align:top}
.media-integrity-ok{color:#16834a}.media-integrity-bad{color:#b45309}.media-integrity-muted{color:#777}
.media-integrity-table code{direction:ltr;unicode-bidi:embed;font-size:11px}
</style>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'media-integrity'; $adminTitle = 'سلامت رسانه و فایکون'; require __DIR__ . '/layout-start.php'; ?>
<main>
<section class="panel">
<h2>بررسی فایل‌های رسانه در برابر دیتابیس</h2>
<p>این صفحه فقط‌خواندنی است: فایل‌ها و رکوردهای رسانه را بررسی می‌کند و هیچ فایل، هش، مجوز یا رکوردی را تغییر نمی‌دهد.</p>
<?php if ($error !== ''): ?>
<div class="notice"><?= cms_escape($error) ?></div>
<?php else: ?>
<p class="hint">پایگاه داده: <code><?= cms_escape($report['database'] ?? 'نامشخص') ?></code></p>
<div class="media-integrity-summary">
<span>رکوردها: <?= (int) ($report['total'] ?? 0) ?></span>
<span>بررسی‌شده: <?= (int) $report['checked'] ?></span>
<span class="media-integrity-ok">مطابق: <?= (int) $report['match'] ?></span>
<span class="media-integrity-bad">مغایرت: <?= (int) $report['mismatch'] ?></span>
<span>مفقود: <?= (int) $report['missing'] ?></span>
<span class="media-integrity-muted">بدون هش (اطلاع‌رسانی): <?= (int) $report['legacy'] ?></span>
<span>نامعتبر: <?= (int) $report['invalid'] ?></span>
<span>ردشده به‌علت سقف حجم: <?= (int) $report['skipped'] ?></span>
<span>حجم پردازش‌شده: <?= number_format((int) $report['bytes_processed'] / 1048576, 1) ?> مگابایت</span>
</div>
<?php if ($report['row_truncated'] ?? false): ?><div class="notice">به علت محدودیت تعداد، فقط ۲۰۰۰ رکورد اول بررسی شد.</div><?php endif; ?>
<?php if ($report['skipped'] > 0): ?><div class="notice">به سقف پردازش ۵۱۲ مگابایت رسیدیم؛ <?= (int) $report['skipped'] ?> فایل در این نوبت هش‌گیری نشد و گزارش کامل نیست.</div><?php endif; ?>
<h3>وضعیت فایکون</h3>
<p><?= cms_escape($favicon['detail']) ?> <small class="media-integrity-muted">شناسه: <?= cms_escape($favicon['public_id'] ?: '—') ?> | فایل manifest: <?= cms_escape($favicon['manifest'] ?? 'نامشخص') ?></small></p>
<?php if ($report['items'] === []): ?><div class="empty">رکورد رسانه‌ای برای بررسی وجود ندارد.</div><?php else: ?>
<div class="table-wrap">
<table class="media-integrity-table">
<thead><tr><th>شناسه رسانه</th><th>نام ذخیره‌شده</th><th>MIME</th><th>هش دیتابیس</th><th>هش فایل</th><th>نتیجه</th></tr></thead>
<tbody>
<?php foreach ($report['items'] as $item): ?>
<tr>
<td><code><?= cms_escape($item['public_id']) ?></code></td>
<td><?= cms_escape($item['stored_name']) ?></td>
<td><code><?= cms_escape($item['mime_type']) ?></code></td>
<td><code><?= cms_escape($item['database_hash']) ?></code></td>
<td><code><?= cms_escape($item['file_hash']) ?></code></td>
<td class="<?= $item['status'] === 'match' ? 'media-integrity-ok' : (in_array($item['status'], ['legacy', 'skipped'], true) ? 'media-integrity-muted' : 'media-integrity-bad') ?>"><?= cms_escape($item['detail']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
<p class="hint">برای امنیت، فقط ۱۶ نویسهٔ اول هش نمایش داده می‌شود. موارد «بدون هش قدیمی» به معنی خرابی فایل نیستند؛ فقط هش در دیتابیس ثبت نشده است. هیچ تعمیر خودکاری انجام نمی‌شود. در هر نوبت حداکثر ۵۱۲ مگابایت داده برای محاسبه هش خوانده می‌شود.</p>
<?php endif; ?>
<form method="get"><button type="submit">اجرای دوبارهٔ بررسی</button></form>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
