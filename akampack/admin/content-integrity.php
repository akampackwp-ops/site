<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_json.php';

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
    'checked' => 0,
    'match' => 0,
    'mismatch' => 0,
    'missing' => 0,
    'invalid' => 0,
    'items' => [],
];
$error = '';
try {
    if (!defined('CMS_PRIVATE_PATH') || !defined('CMS_JSON_PATH')) {
        throw new RuntimeException('مسیر ذخیره‌سازی خصوصی پیکربندی نشده است.');
    }
    $privateRoot = realpath(CMS_PRIVATE_PATH);
    $jsonRoot = realpath(CMS_JSON_PATH);
    if ($privateRoot === false || $jsonRoot === false
        || is_link(CMS_PRIVATE_PATH) || is_link(CMS_JSON_PATH)
        || dirname($jsonRoot) !== $privateRoot || !is_dir($jsonRoot)) {
        throw new RuntimeException('ریشهٔ ذخیره‌سازی JSON امن یا در دسترس نیست.');
    }

    $pdo = cms_auth_db();
    $report['database'] = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $rows = $pdo->query(
        "SELECT public_id, content_type, slug, title, source_json_path, source_hash
         FROM content_items
         WHERE status = 'published'
         ORDER BY content_type, slug, public_id"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $report['checked']++;
        $id = (string) ($row['public_id'] ?? '');
        $type = (string) ($row['content_type'] ?? '');
        $expectedPath = ($type === 'page' ? 'pages/' : ($type === 'article' ? 'articles/' : '')) . $id . '.json';
        $dbPath = (string) ($row['source_json_path'] ?? '');
        $dbHash = (string) ($row['source_hash'] ?? '');
        $item = [
            'title' => (string) ($row['title'] ?? ''),
            'slug' => (string) ($row['slug'] ?? ''),
            'type' => $type,
            'database_path' => $dbPath,
            'database_hash' => preg_match('/\A[a-f0-9]{64}\z/D', $dbHash) === 1 ? substr($dbHash, 0, 16) . '…' : 'نامعتبر',
            'file_hash' => '—',
            'status' => 'invalid',
            'detail' => 'شناسه، نوع، مسیر یا هش دیتابیس معتبر نیست.',
        ];
        if (!cms_content_json_type_is_valid($type)
            || !cms_content_json_id_is_valid($id)
            || !hash_equals($expectedPath, $dbPath)
            || preg_match('/\A[a-f0-9]{64}\z/D', $dbHash) !== 1) {
            $report['invalid']++;
            $report['items'][] = $item;
            continue;
        }

        $folder = $jsonRoot . DIRECTORY_SEPARATOR . ($type === 'page' ? 'pages' : 'articles');
        $filePath = $folder . DIRECTORY_SEPARATOR . $id . '.json';
        $folderInfo = @lstat($folder);
        if (!is_array($folderInfo) || (($folderInfo['mode'] & 0170000) !== 0040000)
            || is_link($folder) || realpath($folder) === false
            || dirname((string) realpath($folder)) !== $jsonRoot
            || is_link($filePath) || !is_file($filePath)) {
            $item['status'] = 'missing';
            $item['detail'] = 'فایل یا پوشهٔ JSON وجود ندارد یا مسیر آن امن نیست.';
            $report['missing']++;
            $report['items'][] = $item;
            continue;
        }

        try {
            $file = cms_content_json_read_path($filePath);
            $item['file_hash'] = substr($file['hash'], 0, 16) . '…';
            if (hash_equals($dbHash, $file['hash'])) {
                $item['status'] = 'match';
                $item['detail'] = 'هش فایل و دیتابیس یکسان است.';
                $report['match']++;
            } else {
                $item['status'] = 'mismatch';
                $item['detail'] = 'هش فایل فعلی با هش دیتابیس متفاوت است.';
                $report['mismatch']++;
            }
        } catch (Throwable $readError) {
            $item['status'] = 'missing';
            $item['detail'] = 'فایل قابل خواندن یا تأیید نیست: ' . get_class($readError);
            $report['missing']++;
        }
        $report['items'][] = $item;
    }
} catch (Throwable $exception) {
    $error = 'بررسی کامل نشد: ' . $exception->getMessage();
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>سلامت فایل‌های محتوا</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<style>
.integrity-summary{display:flex;flex-wrap:wrap;gap:12px;margin:16px 0}
.integrity-summary span{padding:10px 14px;border:1px solid var(--border-color,#ddd);border-radius:7px}
.integrity-table{width:100%;border-collapse:collapse}
.integrity-table th,.integrity-table td{padding:10px;text-align:right;border-bottom:1px solid var(--border-color,#ddd);vertical-align:top}
.integrity-ok{color:#16834a}.integrity-bad{color:#b45309}.integrity-muted{color:#777}
.integrity-table code{direction:ltr;unicode-bidi:embed;font-size:12px}
</style>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'integrity'; $adminTitle = 'سلامت فایل‌های محتوا'; require __DIR__ . '/layout-start.php'; ?>
<main>
<header></header>
<section class="panel">
<h2>بررسی تطابق فایل‌های JSON و دیتابیس</h2>
<p>این گزارش فقط محتوای منتشرشده را می‌خواند. هیچ فایل، هش، مجوز یا رکورد دیتابیسی تغییر نمی‌کند.</p>
<?php if ($error !== ''): ?>
<div class="notice"><?= cms_escape($error) ?></div>
<?php else: ?>
<p class="hint">پایگاه داده: <code><?= cms_escape($report['database'] ?? 'نامشخص') ?></code></p>
<div class="integrity-summary">
<span>بررسی‌شده: <?= (int) $report['checked'] ?></span>
<span class="integrity-ok">مطابق: <?= (int) $report['match'] ?></span>
<span class="integrity-bad">مغایرت: <?= (int) $report['mismatch'] ?></span>
<span>مفقود/غیرقابل‌خواندن: <?= (int) $report['missing'] ?></span>
<span>اطلاعات نامعتبر: <?= (int) $report['invalid'] ?></span>
</div>
<?php if ($report['items'] === []): ?><div class="empty">محتوای منتشرشده‌ای برای بررسی وجود ندارد.</div><?php else: ?>
<div class="table-wrap">
<table class="integrity-table">
<thead><tr><th>محتوا</th><th>نوع</th><th>مسیر دیتابیس</th><th>هش دیتابیس</th><th>هش فایل</th><th>نتیجه</th></tr></thead>
<tbody>
<?php foreach ($report['items'] as $item): ?>
<tr>
<td><?= cms_escape($item['title']) ?><small class="integrity-muted"><?= cms_escape($item['slug']) ?></small></td>
<td><?= $item['type'] === 'page' ? 'برگه' : ($item['type'] === 'article' ? 'مقاله' : cms_escape($item['type'])) ?></td>
<td><code><?= cms_escape($item['database_path']) ?></code></td>
<td><code><?= cms_escape($item['database_hash']) ?></code></td>
<td><code><?= cms_escape($item['file_hash']) ?></code></td>
<td class="<?= $item['status'] === 'match' ? 'integrity-ok' : 'integrity-bad' ?>"><?= cms_escape($item['detail']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
<p class="hint">برای امنیت، فقط ۱۶ نویسهٔ اول هر هش نمایش داده می‌شود. در صورت مشاهدهٔ مغایرت، هیچ اصلاح خودکاری انجام ندهید؛ ابتدا نسخهٔ پشتیبان SQL و ذخیره‌سازی خصوصی را با هم تطبیق دهید.</p>
<?php endif; ?>
<form method="get"><button type="submit">اجرای دوبارهٔ بررسی</button></form>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
