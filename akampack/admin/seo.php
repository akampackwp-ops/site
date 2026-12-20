<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/seo.php';
require_once dirname(__DIR__) . '/modules/seo/audit_service.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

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
// SEO delivery imports are handled by the background worker, never during page rendering.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('seo_settings_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($action === 'save_settings') {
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
}
try {
    $seoSettings = cms_seo_settings_get();
} catch (Throwable $exception) {
    error_log('SEO settings read failed: ' . get_class($exception));
    $seoSettings = cms_seo_settings_defaults();
    $error = $error !== '' ? $error : 'فایل تنظیمات عمومی سئو قابل خواندن نیست.';
}

$items = $pdo->query(
    "SELECT public_id, content_type, title, slug, status, seo_title, seo_description, seo_keyword, updated_at
     FROM content_items
     ORDER BY CASE WHEN status = 'published' THEN 0 ELSE 1 END, updated_at DESC, id DESC
     LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);

$audit = null;
$auditError = '';
try {
    $audit = cms_seo_audit_inventory($pdo);
} catch (Throwable $exception) {
    error_log('Site-wide SEO audit failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
    $auditError = $exception instanceof RuntimeException ? $exception->getMessage() : 'ممیزی سراسری سئو در این لحظه انجام نشد.';
}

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
.seo-notice{margin:12px 0;padding:11px 14px;border-radius:8px;background:#edf6f0;color:#326344;font-size:12px}
.seo-settings-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin-top:14px}
.seo-settings-form label{display:grid;gap:7px;color:#425763;font-size:12px}
.seo-settings-form input,.seo-settings-form select,.seo-settings-form textarea{width:100%;min-width:0;padding:10px;border:1px solid #d5dfe4;border-radius:7px;background:#fff;color:#243b49;font:inherit}
.seo-settings-form .wide{grid-column:1/-1}
.seo-settings-form .check{display:flex;align-items:center;gap:9px}
.seo-settings-form .check input{width:auto}
.seo-settings-form button{grid-column:1/-1;justify-self:start;min-height:38px;padding:8px 14px;border:0;border-radius:8px;background:#24566d;color:#fff;font:inherit;cursor:pointer}
.seo-error{margin:12px 0;padding:11px 14px;border-radius:8px;background:#fff0ef;color:#9b3530;font-size:12px}
.seo-audit-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin:16px 0}.seo-audit-stats>div{display:grid;gap:6px;padding:13px;border:1px solid #e5ecef;border-radius:9px;background:#f8fbfc}.seo-audit-stats strong{font-size:22px;color:#24566d}.seo-audit-stats span{font-size:11px;color:#71808a}.seo-panel h3{margin:18px 0 8px;font-size:13px}.seo-panel ul{margin:8px 0;padding-right:20px;font-size:12px;line-height:2}.seo-panel li{overflow-wrap:anywhere}
@media(max-width:760px){.seo-page{padding:22px 14px 40px}.seo-head{align-items:flex-start;flex-direction:column}.seo-settings-form{grid-template-columns:1fr}.seo-settings-form .wide{grid-column:auto}}
</style>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'seo'; $adminTitle = 'سئو'; require __DIR__ . '/layout-start.php'; ?>
<main class="seo-page">
<header class="seo-head">
<div><p class="eyebrow">بهینه‌سازی برای موتورهای جست‌وجو</p><h1>مدیریت سئو</h1><p>اطلاعات سئوی برگه‌ها و مقالات را مدیریت کنید. سفارش تکمیل سئو پس از انتشار محتوا به‌صورت خودکار در صف مرکزی ثبت می‌شود.</p></div>

</header>
<?php if ($notice !== ''): ?><p class="seo-notice" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="seo-error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>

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

<section class="seo-panel">
<h2>ممیزی یکپارچه محتوای منتشرشده</h2>
<p class="seo-hint">این گزارش همه برگه‌ها و مقالات منتشرشده را کنار هم بررسی می‌کند. گزارش فقط خواندنی است و هیچ محتوای منتشرشده‌ای را خودکار تغییر نمی‌دهد.</p>
<?php if ($auditError !== ''): ?><p class="seo-error" role="alert"><?= cms_escape($auditError) ?></p><?php elseif (is_array($audit)): ?>
<div class="seo-audit-stats">
<div><strong><?= (int)$audit['total'] ?></strong><span>محتوای بررسی‌شده</span></div>
<div><strong><?= count(array_filter($audit['issues'], static fn(array $i): bool => $i['orphan'])) ?></strong><span>صفحه بدون لینک ورودی</span></div>
<div><strong><?= count(array_filter($audit['issues'], static fn(array $i): bool => $i['missing_alt'] > 0 || $i['weak_alt'] > 0)) ?></strong><span>محتوای دارای تصویر بدون Alt</span></div>
<div><strong><?= count($audit['broken_internal_links']) ?></strong><span>پیوند داخلی خارج از فهرست</span></div>
<div><strong><?= count($audit['external_links']) ?></strong><span>پیوند خارجی شناسایی‌شده</span></div>
</div>
<p class="seo-hint">زمان ممیزی: <?= cms_escape((string)$audit['generated_at']) ?>. وضعیت دسترسی لینک‌های خارجی در این گزارش هنوز آزمایش نشده است؛ فقط ساختار URL و HTTPS بررسی می‌شود.</p>
<div class="seo-table-wrap">
<table class="seo-table">
<thead><tr><th>محتوا</th><th>لینک ورودی</th><th>SEO</th><th>تصاویر</th><th>ساختار تیتر</th><th>خوانایی</th></tr></thead>
<tbody>
<?php foreach ($audit['issues'] as $issue): ?>
<tr>
<td><?= cms_escape((string)$issue['title']) ?></td>
<td><?= $issue['orphan'] ? '<span class="seo-state missing">بدون لینک ورودی</span>' : (int)$issue['internal_inbound'] ?></td>
<td><?php if ($issue['missing_seo_title'] || $issue['missing_seo_description'] || $issue['missing_seo_keyword']): ?><span class="seo-state missing">فیلد ناقص</span><?php else: ?><span class="seo-state">کامل</span><?php endif; ?></td>
<td><?= (int)$issue['missing_alt'] > 0 ? '<span class="seo-state missing">' . (int)$issue['missing_alt'] . ' Alt ناقص</span>' : 'بدون مورد ثبت‌شده' ?></td>
<td><?php if ($issue['missing_h1'] || $issue['multiple_h1'] || $issue['heading_jump']): ?><span class="seo-state missing"><?= $issue['missing_h1'] ? 'H1 ندارد' : '' ?><?= $issue['multiple_h1'] ? 'چند H1' : '' ?><?= ($issue['missing_h1'] || $issue['multiple_h1']) && $issue['heading_jump'] ? ' · ' : '' ?><?= $issue['heading_jump'] ? 'پرش سطح تیتر' : '' ?></span><?php else: ?>ساختار مناسب<?php endif; ?></td>
<td><?= (int)$issue['long_sentences'] ?> جمله بلند · <?= (int)$issue['long_paragraphs'] ?> بند بلند</td>
</tr>
<?php endforeach; ?>
<?php if ($audit['issues'] === []): ?><tr><td colspan="6">محتوای منتشرشده‌ای برای ممیزی وجود ندارد.</td></tr><?php endif; ?>
</tbody>
</table>
</div>
<?php if ($audit['link_opportunities'] !== []): ?>
<h3>پیشنهادهای لینک‌سازی داخلی</h3>
<p class="seo-hint">این موارد بر اساس هم‌پوشانی موضوعی عنوان، خلاصه، کلیدواژه و تیترها پیشنهاد شده‌اند؛ پیش از اعمال، ارتباط معنایی و محل مناسب لینک را بازبینی کنید.</p>
<ul><?php foreach (array_slice($audit['link_opportunities'], 0, 100) as $suggestion): ?><li><strong><?= cms_escape((string)$suggestion['source_title']) ?></strong> ← <a href="<?= cms_escape((string)$suggestion['target_url']) ?>" target="_blank" rel="noopener noreferrer"><?= cms_escape((string)$suggestion['target_title']) ?></a> · ارتباط <?= cms_escape(implode('، ', $suggestion['shared_terms'])) ?></li><?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($audit['broken_internal_links'] !== []): ?>
<h3>پیوندهای داخلی نیازمند اصلاح</h3>
<ul><?php foreach (array_slice($audit['broken_internal_links'], 0, 100) as $link): ?><li><?= cms_escape((string)$link['source']) ?>: <a href="<?= cms_escape((string)$link['url']) ?>" dir="ltr"><?= cms_escape((string)$link['url']) ?></a></li><?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($audit['external_links'] !== []): ?>
<h3>فهرست پیوندهای خارجی</h3>
<ul><?php foreach (array_slice($audit['external_links'], 0, 100) as $link): ?><li><a href="<?= cms_escape((string)$link['url']) ?>" dir="ltr" target="_blank" rel="noopener noreferrer"><?= cms_escape((string)$link['host']) ?></a> · <?= $link['secure'] ? 'HTTPS' : 'HTTP؛ بهتر است به HTTPS تغییر کند' ?> · دسترسی بررسی‌نشده</li><?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($audit['unreadable_sources'] !== []): ?><p class="seo-error"><?= count($audit['unreadable_sources']) ?> منبع JSON قابل خواندن نبود؛ برای این موارد گزارش کامل نیست.</p><?php endif; ?>
<?php endif; ?>
</section>

<p class="seo-hint">نشانی <a href="<?= cms_escape(CMS_BASE_PATH . '/robots.txt') ?>" target="_blank" rel="noopener">robots.txt</a> و <a href="<?= cms_escape(CMS_BASE_PATH . '/sitemap.xml') ?>" target="_blank" rel="noopener">sitemap.xml</a> از تنظیمات بالا و محتوای منتشرشده ساخته می‌شوند.</p>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
