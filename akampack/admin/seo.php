<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/seo.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/modules/seo/order-chatgpt.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('settings.manage');
$pdo = cms_auth_db();
$notice = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    try {
        $githubSettings = cms_github_repository_settings();
        if ($githubSettings['repository'] !== '' && !empty(cms_github_connection_status()['connected'])) {
            $importResult = cms_order_chatgpt_import_seo();
            if (($importResult['imported'] ?? []) !== []) $notice = count($importResult['imported']) . ' سفارش سئو به‌صورت خودکار دریافت و اعمال شد.';
        }
    } catch (Throwable $syncError) {
        error_log('SEO automatic ChatGPT delivery import failed: ' . get_class($syncError));
        $error = 'بررسی خودکار تحویل سئو انجام نشد؛ اتصال GitHub و صفحه گیت‌هاب را بررسی کنید.';
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('seo_settings_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($action === 'create_chatgpt_orders') {
        try {
            $result = cms_seo_create_chatgpt_orders($pdo, (int) $actor['id']);
            cms_security_audit_log('seo_chatgpt_orders_created', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            $query = http_build_query(['orders_created' => count($result['created']), 'orders_failed' => count($result['failed'])]);
            header('Location: ' . CMS_BASE_PATH . '/admin/seo.php?' . $query, true, 303);
            exit;
        } catch (Throwable $exception) {
            error_log('SEO ChatGPT order creation failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
            $error = $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'ساخت سفارش سئو انجام نشد.';
        }
    } elseif ($action === 'save_settings') {
    try {
        $pdo->beginTransaction();
        if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
            throw new RuntimeException('SEO settings permission was revoked.');
        }
        $pdo->commit();
        cms_seo_settings_save($_POST);
        cms_security_audit_log('seo_settings_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        $notice = 'تنظیمات عمومی سئو ذخیره شد.';
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('SEO settings update failed: ' . get_class($exception));
        $error = 'ذخیره تنظیمات سئو انجام نشد.';
    }
    }
} else {
    http_response_code(400);
    exit('عملیات سئو معتبر نیست.');
}
if (isset($_GET['orders_created']) || isset($_GET['orders_failed'])) {
    $created = max(0, (int) ($_GET['orders_created'] ?? 0));
    $failed = max(0, (int) ($_GET['orders_failed'] ?? 0));
    $notice = $created . ' سفارش سئو در صف مرکزی ChatGPT ثبت شد.' . ($failed > 0 ? ' تعداد سفارش‌های ناموفق: ' . $failed : '');
}
try {
    $seoSettings = cms_seo_settings_get();
} catch (Throwable $exception) {
    error_log('SEO settings read failed: ' . get_class($exception));
    $seoSettings = cms_seo_settings_defaults();
    $error = $error !== '' ? $error : 'فایل تنظیمات عمومی سئو قابل خواندن نیست.';
}

$summary = $pdo->query(
    "SELECT COUNT(*) AS total,
            SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) AS published,
            SUM(CASE WHEN status = 'published' AND (seo_title IS NULL OR TRIM(seo_title) = '') THEN 1 ELSE 0 END) AS missing_title,
            SUM(CASE WHEN status = 'published' AND (seo_description IS NULL OR TRIM(seo_description) = '') THEN 1 ELSE 0 END) AS missing_description,
            SUM(CASE WHEN status = 'published' AND (seo_keyword IS NULL OR TRIM(seo_keyword) = '') THEN 1 ELSE 0 END) AS missing_keyword
     FROM content_items"
)->fetch(PDO::FETCH_ASSOC) ?: [];

$items = $pdo->query(
    "SELECT public_id, content_type, title, slug, status, seo_title, seo_description, seo_keyword, updated_at
     FROM content_items
     ORDER BY CASE WHEN status = 'published' THEN 0 ELSE 1 END, updated_at DESC, id DESC
     LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت سئو</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<style>
.seo-page{width:min(1180px,100%);margin:0 auto;padding:30px 22px 56px}
.seo-head{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:22px}
.seo-head h1{margin:4px 0;font-size:23px}
.seo-head p,.seo-hint{color:#71808a;font-size:12px;line-height:1.9}
.seo-stats{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px;margin:20px 0}
.seo-stat{padding:17px;border:1px solid #e5ecef;border-radius:12px;background:#fff}
.seo-stat span{display:block;color:#71808a;font-size:11px}
.seo-stat strong{display:block;margin-top:8px;color:#294653;font-size:23px}
.seo-panel{margin-top:18px;padding:20px;border:1px solid #e5ecef;border-radius:12px;background:#fff}
.seo-panel h2{margin:0 0 8px;font-size:16px}
.seo-table-wrap{overflow:auto}
.seo-table{width:100%;border-collapse:collapse;font-size:12px}
.seo-table th,.seo-table td{padding:12px 9px;border-bottom:1px solid #edf0f2;text-align:right;vertical-align:top}
.seo-table th{color:#71808a;font-weight:500;white-space:nowrap}
.seo-table a{color:#24566d;text-decoration:none}
.seo-state{display:inline-block;padding:4px 8px;border-radius:6px;background:#edf6f0;color:#326344;font-size:10px}
.seo-state.missing{background:#fff3e5;color:#986020}
.seo-actions{white-space:nowrap}
.seo-tools{display:flex;flex-wrap:wrap;gap:9px;align-items:center}
.seo-tools a,.seo-tools button{display:inline-flex;align-items:center;justify-content:center;min-height:39px;padding:8px 13px;border:1px solid #dce6e9;border-radius:8px;background:#fff;color:#24566d;font:inherit;font-size:12px;text-decoration:none;cursor:pointer}
.seo-tools a.primary{background:#24566d;border-color:#24566d;color:#fff}
.seo-import{display:flex;flex-wrap:wrap;gap:9px;align-items:end;margin-top:12px}
.seo-import label{display:grid;gap:6px;color:#71808a;font-size:11px}
.seo-import input[type=file]{max-width:100%;font:inherit;font-size:11px}
.seo-import button{min-height:36px;padding:7px 13px;border:0;border-radius:8px;background:#e8f4f1;color:#174e50;font:inherit;font-size:12px;cursor:pointer}
.seo-notice{margin:12px 0;padding:11px 14px;border-radius:8px;background:#edf6f0;color:#326344;font-size:12px}
.seo-settings-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin-top:14px}
.seo-settings-form label{display:grid;gap:7px;color:#425763;font-size:12px}
.seo-settings-form input,.seo-settings-form select,.seo-settings-form textarea{width:100%;min-width:0;padding:10px;border:1px solid #d5dfe4;border-radius:7px;background:#fff;color:#243b49;font:inherit}
.seo-settings-form .wide{grid-column:1/-1}
.seo-settings-form .check{display:flex;align-items:center;gap:9px}
.seo-settings-form .check input{width:auto}
.seo-settings-form button{grid-column:1/-1;justify-self:start;min-height:38px;padding:8px 14px;border:0;border-radius:8px;background:#24566d;color:#fff;font:inherit;cursor:pointer}
.seo-error{margin:12px 0;padding:11px 14px;border-radius:8px;background:#fff0ef;color:#9b3530;font-size:12px}
@media(max-width:980px){.seo-stats{grid-template-columns:repeat(3,minmax(0,1fr))}}@media(max-width:760px){.seo-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.seo-page{padding:22px 14px 40px}.seo-head{align-items:flex-start;flex-direction:column}.seo-settings-form{grid-template-columns:1fr}.seo-settings-form .wide{grid-column:auto}}
</style>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'seo'; $adminTitle = 'سئو'; require __DIR__ . '/layout-start.php'; ?>
<main class="seo-page">
<header class="seo-head">
<div><p class="eyebrow">بهینه‌سازی برای موتورهای جست‌وجو</p><h1>مدیریت سئو</h1><p>وضعیت اطلاعات سئوی برگه‌ها و مقالات را بررسی کنید. ویرایش عنوان و توضیحات هر محتوا از صفحه ویرایش همان محتوا انجام می‌شود.</p></div>
<div class="seo-tools">
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/seo.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="create_chatgpt_orders">
<button class="primary" type="submit">ارسال سئو برای ChatGPT</button>
</form>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/github.php') ?>">پیگیری سفارش‌ها در گیت‌هاب</a>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/seo-export.php') ?>">دریافت بسته سئو</a>
</div>
</header>
<?php if ($notice !== ''): ?><p class="seo-notice" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="seo-error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if (isset($_GET['imported']) && ctype_digit((string) $_GET['imported'])): ?><p class="seo-notice"><?= (int) $_GET['imported'] ?> ردیف اطلاعات سئو با موفقیت وارد شد. محتوای برگه‌ها و مقالات تغییر نکرد.</p><?php endif; ?>
<section class="seo-stats" aria-label="خلاصه وضعیت سئو">
<div class="seo-stat"><span>کل محتوا</span><strong><?= (int) ($summary['total'] ?? 0) ?></strong></div>
<div class="seo-stat"><span>محتوای منتشرشده</span><strong><?= (int) ($summary['published'] ?? 0) ?></strong></div>
<div class="seo-stat"><span>عنوان سئو تکمیل‌نشده</span><strong><?= (int) ($summary['missing_title'] ?? 0) ?></strong></div>
<div class="seo-stat"><span>توضیحات سئو تکمیل‌نشده</span><strong><?= (int) ($summary['missing_description'] ?? 0) ?></strong></div>
<div class="seo-stat"><span>کلیدواژه سئو تکمیل‌نشده</span><strong><?= (int) ($summary['missing_keyword'] ?? 0) ?></strong></div>
</section>
<section class="seo-panel">
<h2>تنظیمات عمومی SEO</h2>
<form method="post" class="seo-settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_settings">
<label class="wide">نشانی اصلی سایت برای Canonical و Sitemap
<input type="url" name="site_url" dir="ltr" value="<?= cms_escape((string) $seoSettings['site_url']) ?>" placeholder="https://example.com" autocomplete="url">
</label>
<label>الگوی عنوان صفحات و مقالات
<input type="text" name="title_template" value="<?= cms_escape((string) $seoSettings['title_template']) ?>" maxlength="160" required>
</label>
<label>وضعیت پیش‌فرض Robots
<select name="robots">
<option value="index,follow" <?= $seoSettings['robots'] === 'index,follow' ? 'selected' : '' ?>>Index, Follow</option>
<option value="noindex,nofollow" <?= $seoSettings['robots'] === 'noindex,nofollow' ? 'selected' : '' ?>>Noindex, Nofollow</option>
</select>
</label>
<label class="wide">توضیح پیش‌فرض سایت
<textarea name="default_description" rows="3" maxlength="1000"><?= cms_escape((string) $seoSettings['default_description']) ?></textarea>
</label>
<label class="check wide"><input type="checkbox" name="sitemap_enabled" value="1" <?= !empty($seoSettings['sitemap_enabled']) ? 'checked' : '' ?>> تولید Sitemap برای محتوای منتشرشده</label>
<button type="submit">ذخیره تنظیمات SEO</button>
</form>
<p class="seo-hint">برای فعال‌شدن Canonical و Sitemap، نشانی HTTPS اصلی سایت را وارد کنید. حالت Noindex روی صفحات عمومی با meta robots اعمال می‌شود.</p>
</section>
<section class="seo-panel">
<h2>ورود بسته تکمیل‌شده</h2>
<p class="seo-hint">فایل JSON تکمیل‌شده را بارگذاری کن. فقط عنوان، توضیحات و کلیدواژه سئو به‌روزرسانی می‌شود؛ متن و ساختار برگه‌ها و مقالات دست‌نخورده می‌ماند. بسته‌های قدیمی، در صورت تغییر محتوای اصلی، پذیرفته نمی‌شوند.</p>
<form class="seo-import" method="post" enctype="multipart/form-data" action="<?= cms_escape(CMS_BASE_PATH . '/admin/seo-import.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<label>فایل بسته سئو<input type="file" name="package" accept=".json,application/json" required></label>
<button type="submit">واردکردن اطلاعات سئو</button>
</form>
</section>
<section class="seo-panel">
<h2>بررسی سئوی محتوا</h2>
<p class="seo-hint">برای تکمیل عنوان، توضیحات و کلیدواژه، وارد ویرایش همان برگه یا مقاله شوید. این فهرست حداکثر ۱۰۰ مورد آخر را نشان می‌دهد.</p>
<div class="seo-table-wrap">
<table class="seo-table">
<thead><tr><th>عنوان محتوا</th><th>نوع</th><th>وضعیت انتشار</th><th>عنوان سئو</th><th>توضیحات سئو</th><th>کلیدواژه</th><th>عملیات</th></tr></thead>
<tbody>
<?php if ($items === []): ?><tr><td colspan="7">هنوز محتوایی ثبت نشده است.</td></tr><?php endif; ?>
<?php foreach ($items as $item): ?>
<?php $editUrl = CMS_BASE_PATH . '/admin/' . ($item['content_type'] === 'article' ? 'article-edit.php' : 'page-edit.php') . '?id=' . rawurlencode((string) $item['public_id']); ?>
<tr>
<td><?= cms_escape((string) $item['title']) ?></td>
<td><?= $item['content_type'] === 'article' ? 'مقاله' : 'برگه' ?></td>
<td><?= $item['status'] === 'published' ? 'منتشرشده' : ($item['status'] === 'draft' ? 'پیش‌نویس' : 'بایگانی‌شده') ?></td>
<td><span class="seo-state<?= trim((string) ($item['seo_title'] ?? '')) === '' ? ' missing' : '' ?>"><?= trim((string) ($item['seo_title'] ?? '')) === '' ? 'نیازمند تکمیل' : 'ثبت شده' ?></span></td>
<td><span class="seo-state<?= trim((string) ($item['seo_description'] ?? '')) === '' ? ' missing' : '' ?>"><?= trim((string) ($item['seo_description'] ?? '')) === '' ? 'نیازمند تکمیل' : 'ثبت شده' ?></span></td>
<td><span class="seo-state<?= trim((string) ($item['seo_keyword'] ?? '')) === '' ? ' missing' : '' ?>"><?= trim((string) ($item['seo_keyword'] ?? '')) === '' ? 'ثبت نشده' : 'ثبت شده' ?></span></td>
<td class="seo-actions"><a href="<?= cms_escape($editUrl) ?>">ویرایش محتوا</a></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
</section>
<p class="seo-hint">نشانی <a href="<?= cms_escape(CMS_BASE_PATH . '/robots.txt') ?>" target="_blank" rel="noopener">robots.txt</a> و <a href="<?= cms_escape(CMS_BASE_PATH . '/sitemap.xml') ?>" target="_blank" rel="noopener">sitemap.xml</a> از تنظیمات بالا و محتوای منتشرشده ساخته می‌شوند.</p>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
