<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/seo.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';
$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
require_once dirname(__DIR__) . '/seo/review_service.php';
require_once dirname(__DIR__) . '/seo/editor_audit.php';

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
        if ($isAjax) cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($action === 'download_reports') {
        $pdo->beginTransaction();
        if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
            $pdo->rollBack();
            http_response_code(403);
            exit('دسترسی مجاز نیست.');
        }
        $pdo->commit();
        $requestedLimit = filter_var($_POST['report_limit'] ?? 500, FILTER_VALIDATE_INT);
        $requestedOffset = filter_var($_POST['report_offset'] ?? 0, FILTER_VALIDATE_INT);
        $reportPage = cms_seo_review_reports_page(
            $requestedLimit === false ? 500 : $requestedLimit,
            $requestedOffset === false ? 0 : $requestedOffset
        );
        cms_security_audit_log('seo_reports_exported', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="seo-reports-' . gmdate('Ymd-His') . '.json"');
        header('Cache-Control: no-store, private');
        echo json_encode([
            'schema_version' => 1,
            'exported_at' => gmdate(DATE_ATOM),
            'pagination' => [
                'total' => $reportPage['total'],
                'offset' => $reportPage['offset'],
                'limit' => $reportPage['limit'],
                'next_offset' => $reportPage['offset'] + count($reportPage['reports']),
                'has_more' => $reportPage['offset'] + count($reportPage['reports']) < $reportPage['total'],
            ],
            'reports' => $reportPage['reports'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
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
        $ajaxStatus = 422;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('SEO settings update failed: ' . get_class($exception));
        $error = 'ذخیره تنظیمات سئو انجام نشد.';
        $ajaxStatus = 500;
    }
    } elseif ($action === 'save_review_settings') {
        try {
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
                throw new RuntimeException('SEO review settings permission was revoked.');
            }
            $pdo->commit();
            cms_seo_review_settings_save($_POST);
            cms_security_audit_log('seo_review_settings_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            $notice = 'تنظیمات بازنگری خودکار سئو ذخیره شد.';
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('SEO review settings update failed: ' . get_class($exception));
            $error = 'ذخیره تنظیمات بازنگری سئو انجام نشد.';
            $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500;
        }
    } elseif ($action === 'enqueue_editor_audits') {
        try {
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
                throw new RuntimeException('SEO order permission was revoked.');
            }
            $pdo->commit();
            $queued = cms_seo_editor_audit_enqueue_all((int) $actor['id']);
            cms_security_audit_log('seo_editor_audits_queued', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            $notice = 'همه ایرادهای ثبت‌شده در صف ارسال به ChatGPT قرار گرفتند. شناسه اجرا: ' . $queued['run_id'] . ' · تعداد محتوا: ' . (int) $queued['content_count'];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('SEO editor audit queue failed: ' . get_class($exception));
            $error = $exception instanceof RuntimeException ? $exception->getMessage() : 'ارسال ایرادهای سئو انجام نشد.';
        }
    } elseif ($action === 'start_review') {
        try {
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
                throw new RuntimeException('SEO review permission was revoked.');
            }
            $pdo->commit();
            $scope = is_string($_POST['scope'] ?? null) ? $_POST['scope'] : 'all';
            $queued = cms_seo_review_enqueue((int) $actor['id'], $scope);
            cms_security_audit_log('seo_site_review_queued', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            $notice = ($queued['status'] ?? '') === 'already-queued'
                ? 'یک درخواست بازنگری با همین دامنه از قبل در صف یا در حال اجراست. شناسه اجرا: ' . $queued['run_id']
                : 'درخواست بازنگری سئو در صف پردازش قرار گرفت. شناسه اجرا: ' . $queued['run_id'];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('SEO review enqueue failed: ' . get_class($exception));
            $error = 'ثبت درخواست بازنگری سئو انجام نشد.';
        }
    } elseif (in_array($action, ['approve_content_changes', 'reject_content_changes'], true)) {
        try {
            $changeId = is_string($_POST['change_id'] ?? null) ? $_POST['change_id'] : '';
            $pdo->beginTransaction();
            $permission = $action === 'approve_content_changes' ? 'content.manage' : 'settings.manage';
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], $permission)) {
                throw new RuntimeException('SEO content approval permission was revoked.');
            }
            $pdo->commit();
            if ($action === 'approve_content_changes') {
                $result = cms_seo_review_apply_content_changes($pdo, (int) $actor['id'], $changeId);
                $notice = 'اصلاحات محتوایی سئو با کنترل نسخه اعمال شد. تعداد تغییرات: ' . (int) $result['count'];
                cms_security_audit_log('seo_content_changes_approved', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } else {
                cms_seo_review_reject_content_changes($changeId, (int) $actor['id']);
                $notice = 'پیشنهاد اصلاح سئو رد شد و محتوای سایت تغییر نکرد.';
                cms_security_audit_log('seo_content_changes_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('SEO content proposal action failed: ' . get_class($exception));
            $error = 'بررسی پیشنهاد اصلاح سئو انجام نشد. ممکن است نسخه محتوا تغییر کرده باشد یا مقصد لینک قابل تأیید نباشد.';
        }
    }
    if ($isAjax && in_array($action, ['save_settings', 'save_review_settings'], true)) {
        if ($error !== '') cms_admin_json_response(false, $error, $ajaxStatus ?? 422);
        cms_admin_json_response(true, $notice !== '' ? $notice : 'تنظیمات سئو ذخیره شد.');
    }
}
try {
    $seoSettings = cms_seo_settings_get();
} catch (Throwable $exception) {
    error_log('SEO settings read failed: ' . get_class($exception));
    $seoSettings = cms_seo_settings_defaults();
    $error = $error !== '' ? $error : 'فایل تنظیمات عمومی سئو قابل خواندن نیست.';
}

$siteIdentity = cms_settings_repository_get($pdo);

$items = $pdo->query(
    "SELECT public_id, content_type, title, slug, status, seo_title, seo_description, seo_keyword, updated_at
     FROM content_items
     ORDER BY CASE WHEN status = 'published' THEN 0 ELSE 1 END, updated_at DESC, id DESC
     LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);
try {
    $reviewDashboard = cms_seo_review_dashboard();
    $pendingChanges = cms_seo_review_pending_operations(30);
    $recentReports = cms_seo_review_recent_reports(30);
    $editorAudits = cms_seo_editor_audit_list(200);
} catch (Throwable $reviewError) {
    error_log('SEO review dashboard could not be loaded: ' . get_class($reviewError));
    $reviewDashboard = ['published_count' => 0, 'until_next_batch' => 10, 'jobs' => []];
    $pendingChanges = [];
    $recentReports = [];
    $editorAudits = [];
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
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=5-20261223')) ?>">
<style>
.seo-page{width:100%;max-width:none;margin:0;padding:36px;box-sizing:border-box}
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
.seo-audit-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin:16px 0}.seo-audit-stats>div{display:grid;gap:6px;padding:13px;border:1px solid #e5ecef;border-radius:9px;background:#f8fbfc}.seo-audit-stats strong{font-size:22px;color:#24566d}.seo-audit-stats span{font-size:11px;color:#71808a}.seo-panel h3{margin:18px 0 8px;font-size:13px}.seo-panel ul{margin:8px 0;padding-right:20px;font-size:12px;line-height:2}.seo-panel li{overflow-wrap:anywhere}.seo-proposal-list{padding-right:18px;margin:0}.seo-proposal-list li{margin:0 0 8px}.seo-proposal-value{max-width:360px;max-height:90px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;font-size:11px;color:#657780}
@media(max-width:760px){.seo-page{padding:22px 16px 38px}.seo-head{align-items:flex-start;flex-direction:column}.seo-settings-form{grid-template-columns:1fr}.seo-settings-form .wide{grid-column:auto}}
</style>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'seo'; $adminTitle = 'سئو'; require __DIR__ . '/layout-start.php'; ?>
<main class="seo-page">

<?php if ($error !== ''): ?><p class="seo-error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>

<section class="seo-panel">
<h2>هویت سایت و وضعیت سئو</h2>
<p class="seo-hint">نام سایت و شعار مستقیماً از بخش هویت سایت خوانده می‌شوند و در عنوان صفحات و توضیحات پیش‌فرض به کار می‌روند.</p>
<div class="seo-audit-stats">
<div><strong><?= cms_escape((string) ($siteIdentity['site_name'] ?? '')) ?></strong><span>نام سایت</span></div>
<div><strong><?= trim((string) ($siteIdentity['site_tagline'] ?? '')) !== '' ? cms_escape((string) $siteIdentity['site_tagline']) : '—' ?></strong><span>شعار سایت</span></div>
<div><strong dir="ltr"><?= cms_escape((string) ($seoSettings['site_url'] ?? '')) ?></strong><span>دامنه تشخیص‌داده‌شده</span></div>
</div>
<p class="seo-hint">Canonical و Sitemap به‌صورت خودکار از دامنه همین سایت ساخته می‌شوند. Sitemap همیشه فعال است؛ محیط لوکال و آزمایشی برای جلوگیری از ایندکس ناخواسته، noindex خواهد بود.</p>
<p class="seo-hint"><a href="<?= cms_escape(CMS_BASE_PATH . '/robots.txt') ?>" target="_blank" rel="noopener">مشاهده robots.txt</a> · <a href="<?= cms_escape(CMS_BASE_PATH . '/sitemap.xml') ?>" target="_blank" rel="noopener">مشاهده Sitemap</a></p>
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
<h2>ایرادهای ثبت‌شده از ویرایشگر</h2>
<?php $editorAudits = array_values(array_filter($editorAudits, static fn(array $audit): bool => ($audit['content_type'] ?? '') === 'article'));
$pendingEditorAudits = array_values(array_filter($editorAudits, static fn(array $audit): bool => ($audit['status'] ?? '') === 'pending' && !empty($audit['findings']))); ?>
<p class="seo-hint">تحلیل زنده فقط مقالات را بررسی می‌کند. جزئیات فنی ایرادها برای تهیه بسته اصلاحی به ChatGPT ارسال می‌شوند و در این پنل نمایش داده نمی‌شوند. موارد ثبت‌شده تا زمان ارسال در صف باقی می‌مانند.</p>
<div class="seo-audit-stats">
<div><strong><?= number_format(array_sum(array_map(static fn(array $audit): int => (int) ($audit['finding_count'] ?? 0), $pendingEditorAudits))) ?></strong><span><?= number_format(count($pendingEditorAudits)) ?> مقاله دارای ایراد · مجموع ایرادهای آماده ثبت اصلاحات</span></div>
</div>
<?php if ($pendingEditorAudits !== []): ?>
<form method="post" class="seo-settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="enqueue_editor_audits">
<button type="submit">ثبت اصلاحات</button>
</form>
<?php else: ?>
<p class="seo-hint">در حال حاضر ایراد ثبت‌نشده‌ای برای ارسال وجود ندارد.</p>
<?php endif; ?>
<?php if ($editorAudits === []): ?>
<p class="seo-hint">پس از اجرای تحلیل در ابزار سئوی ویرایشگر و ثبت گزارش، نتایج اینجا نمایش داده می‌شوند.</p>
<?php else: ?>
<div class="seo-table-wrap"><table class="seo-table">
<thead><tr><th>مقاله</th><th>امتیاز</th><th>تعداد ایراد</th><th>وضعیت</th><th>ویرایش</th></tr></thead><tbody>
<?php foreach ($editorAudits as $audit): ?>
<?php $auditEditUrl = CMS_BASE_PATH . '/admin/' . (($audit['content_type'] ?? '') === 'article' ? 'article-edit.php' : 'page-edit.php') . '?id=' . rawurlencode((string) ($audit['content_id'] ?? '')); ?>
<tr>
<td><?= cms_escape((string) ($audit['content_title'] ?? '')) ?></td>
<td><?= number_format((int) ($audit['score'] ?? 0)) ?> / ۱۰۰</td>
<td><?= number_format((int) ($audit['finding_count'] ?? 0)) ?></td>
<td><span class="seo-state<?= ($audit['status'] ?? '') === 'pending' ? ' missing' : '' ?>"><?= cms_escape(match ($audit['status'] ?? '') { 'pending' => 'آماده ارسال', 'queued' => 'در صف ChatGPT', 'submitted' => 'سفارش به GitHub ارسال شد', 'clear' => 'بدون ایراد', default => 'نامشخص' }) ?></span><?php if (!empty($audit['queue_run_id'])): ?><small><?= cms_escape((string) $audit['queue_run_id']) ?></small><?php endif; ?></td>
<td class="seo-actions"><a href="<?= cms_escape($auditEditUrl) ?>">ویرایش محتوا</a></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>





<p class="seo-hint">نشانی <a href="<?= cms_escape(CMS_BASE_PATH . '/robots.txt') ?>" target="_blank" rel="noopener">robots.txt</a> و <a href="<?= cms_escape(CMS_BASE_PATH . '/sitemap.xml') ?>" target="_blank" rel="noopener">sitemap.xml</a> از تنظیمات بالا و محتوای منتشرشده ساخته می‌شوند.</p>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/settings-save.js')) ?>" defer></script>
</body>
</html>
