<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/seo.php';
require_once dirname(__DIR__) . '/app/redirects.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';
$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
require_once dirname(__DIR__) . '/seo/review_service.php';
require_once dirname(__DIR__) . '/seo/editor_audit.php';
require_once dirname(__DIR__) . '/seo/package_service.php';
require_once dirname(__DIR__) . '/seo/order-chatgpt.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('settings.manage');
$pdo = cms_auth_db();
try {
    $googleReportsContext = cms_seo_report_get();
} catch (Throwable $reportReadError) {
    error_log('Core SEO report read failed: ' . get_class($reportReadError) . ' / ' . $reportReadError->getMessage());
    $googleReportsContext = cms_seo_report_default();
}

// One-time compatibility import: migrate an existing module archive into core SEO storage.
// After this succeeds, the dashboard reads only the core-owned file; the optional module
// is never needed again to display or consume the report on this installation.
if (empty($googleReportsContext['available'])) {
    $legacyGoogleReportsLibrary = dirname(__DIR__) . '/modules/google_reports/lib.php';
    if (is_file($legacyGoogleReportsLibrary) && !is_link($legacyGoogleReportsLibrary)) {
        try {
            require_once $legacyGoogleReportsLibrary;
            if (function_exists('google_reports_recent_context')) {
                $legacyGoogleReportsContext = google_reports_recent_context(5);
                if (!empty($legacyGoogleReportsContext['available'])) {
                    cms_seo_report_store($legacyGoogleReportsContext);
                    $googleReportsContext = cms_seo_report_get();
                }
            }
        } catch (Throwable $legacyImportError) {
            error_log('Legacy Google Reports to core SEO migration failed: ' . get_class($legacyImportError) . ' / ' . $legacyImportError->getMessage());
        }
    }
}
$googleSeoKeywordAnalysis = is_array($googleReportsContext['seo_keyword_analysis'] ?? null)
    ? $googleReportsContext['seo_keyword_analysis']
    : cms_seo_report_default()['seo_keyword_analysis'];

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
    } elseif ($action === 'save_redirect') {
        try {
            cms_redirect_rule_save(
                is_string($_POST['redirect_source'] ?? null) ? $_POST['redirect_source'] : '',
                is_string($_POST['redirect_target'] ?? null) ? $_POST['redirect_target'] : '',
                (int) ($_POST['redirect_status'] ?? 301),
                false
            );
            cms_security_audit_log('seo_redirect_created', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            $notice = 'قانون ریدایرکت ذخیره شد.';
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'ذخیره ریدایرکت انجام نشد.';
        }
    } elseif ($action === 'delete_redirect') {
        try {
            cms_redirect_rule_delete(is_string($_POST['redirect_source'] ?? null) ? $_POST['redirect_source'] : '');
            $notice = 'قانون ریدایرکت حذف شد.';
        } catch (Throwable $exception) { $error = 'حذف قانون ریدایرکت انجام نشد.'; }
    } elseif ($action === 'toggle_redirect') {
        try {
            cms_redirect_rule_toggle(is_string($_POST['redirect_source'] ?? null) ? $_POST['redirect_source'] : '', ($_POST['enabled'] ?? '') === '1');
            $notice = 'وضعیت ریدایرکت تغییر کرد.';
        } catch (Throwable $exception) { $error = 'تغییر وضعیت ریدایرکت انجام نشد.'; }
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
    } elseif ($action === 'enqueue_page_seo_orders') {
        try {
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
                throw new RuntimeException('Page SEO order permission was revoked.');
            }
            $pdo->commit();
            $pageQuery = $pdo->query(
                "SELECT public_id FROM content_items
                 WHERE content_type = 'page' AND status = 'published'
                   AND (TRIM(COALESCE(seo_title, '')) = ''
                     OR TRIM(COALESCE(seo_description, '')) = ''
                     OR TRIM(COALESCE(seo_keyword, '')) = '')
                 ORDER BY updated_at DESC, id DESC"
            );
            $pageIds = array_values(array_filter(array_map('strval', $pageQuery->fetchAll(PDO::FETCH_COLUMN)), 'cms_content_json_id_is_valid'));
            $created = [];
            $alreadyQueued = 0;
            $failed = [];
            foreach ($pageIds as $pageId) {
                try {
                    $result = cms_seo_create_auto_chatgpt_order($pdo, $pageId, (int) $actor['id']);
                    if (($result['status'] ?? '') === 'seo-order-created') $created[] = (string) $result['order_id'];
                    elseif (($result['status'] ?? '') === 'already-queued') $alreadyQueued++;
                } catch (Throwable $pageOrderError) {
                    $failed[] = ['content_id' => $pageId, 'message' => substr($pageOrderError->getMessage(), 0, 500)];
                }
            }
            cms_security_audit_log('seo_page_orders_queued', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            $notice = 'سفارش سئوی برگه‌ها ثبت شد. سفارش جدید: ' . count($created) . ' · از قبل در صف: ' . $alreadyQueued . ' · ناموفق: ' . count($failed);
            if ($failed !== []) error_log('Page SEO order failures: ' . json_encode($failed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Page SEO orders enqueue failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
            $error = 'ثبت سفارش سئوی برگه‌ها انجام نشد.';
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

$contentRows = $pdo->query(
    "SELECT public_id, content_type, title, slug, excerpt, source_hash, status,
            seo_title, seo_description, seo_keyword, updated_at
     FROM content_items
     WHERE content_type IN ('page', 'article')
     ORDER BY CASE WHEN status = 'published' THEN 0 ELSE 1 END, updated_at DESC, id DESC"
)->fetchAll(PDO::FETCH_ASSOC);

$latestAudits = [];
try {
    foreach (cms_seo_editor_audit_list(10000) as $audit) {
        $auditId = (string) ($audit['content_id'] ?? '');
        if ($auditId !== '' && !isset($latestAudits[$auditId])) $latestAudits[$auditId] = $audit;
    }
} catch (Throwable $exception) {
    error_log('SEO editor audit summary unavailable: ' . get_class($exception));
}

// Page-builder pages are categorized only by their three SEO metadata fields.
$seoCounts = ['not_done' => 0, 'weak' => 0, 'correction' => 0, 'good' => 0];
$seoPendingOrderCount = 0;
$seoPendingPageCount = 0;
$items = [];
foreach ($contentRows as $contentRow) {
    $metadataValues = [
        trim((string) ($contentRow['seo_title'] ?? '')),
        trim((string) ($contentRow['seo_description'] ?? '')),
        trim((string) ($contentRow['seo_keyword'] ?? '')),
    ];
    $filledMetadata = count(array_filter($metadataValues, static fn(string $value): bool => $value !== ''));
    if (($contentRow['content_type'] ?? '') === 'page'
        && ($contentRow['status'] ?? '') === 'published'
        && $filledMetadata < 3) {
        $seoPendingPageCount++;
    }
    $audit = $latestAudits[(string) $contentRow['public_id']] ?? null;
    $auditIsCurrent = is_array($audit)
        && hash_equals((string) ($audit['source_sha256'] ?? ''), (string) ($contentRow['source_hash'] ?? ''))
        && hash_equals((string) ($audit['source_metadata_sha256'] ?? ''), cms_seo_source_metadata_hash($contentRow));
    if (($contentRow['content_type'] ?? '') === 'page') {
        // Pages use SEO metadata and image accessibility only; page-builder text is never scored.
        $seoCategory = $filledMetadata === 0
            ? 'not_done'
            : ($filledMetadata < 3 ? 'weak' : ((!$auditIsCurrent || !empty($audit['findings']) || (int) ($audit['score'] ?? 0) < 80) ? 'correction' : 'good'));
        $pageMetrics = is_array($audit['metrics'] ?? null) ? $audit['metrics'] : [];
        $contentRow['seo_image_audit_checked'] = $auditIsCurrent;
        $contentRow['seo_featured_image'] = $auditIsCurrent && !empty($pageMetrics['featured_image']);
        $contentRow['seo_image_count'] = $auditIsCurrent ? (int) ($pageMetrics['image_count'] ?? 0) : 0;
        $contentRow['seo_missing_alt_count'] = $auditIsCurrent ? (int) ($pageMetrics['missing_alt_count'] ?? 0) : 0;
    } elseif ($filledMetadata === 0) {
        $seoCategory = 'not_done';
    } elseif ($filledMetadata < 3) {
        $seoCategory = 'weak';
    } elseif ($auditIsCurrent && ((int) ($audit['score'] ?? 0) < 50)) {
        $seoCategory = 'weak';
    } elseif ($auditIsCurrent && (!empty($audit['findings']) || (int) ($audit['score'] ?? 0) < 80)) {
        $seoCategory = 'correction';
    } else {
        $seoCategory = 'good';
    }
    $seoCounts[$seoCategory]++;
    if ($auditIsCurrent && ($audit['status'] ?? '') === 'pending'
        && ($contentRow['content_type'] ?? '') === 'article' && !empty($audit['findings'])) {
        $seoPendingOrderCount++;
    }
    if ($seoCategory !== 'good') {
        $contentRow['seo_category'] = $seoCategory;
        $items[] = $contentRow;
    }
}
$seoIssueCount = count($items);
$requestedSeoTab = $_GET['tab'] ?? (in_array($_POST['action'] ?? '', ['save_redirect', 'delete_redirect', 'toggle_redirect'], true) ? 'redirects' : 'overview');
$activeSeoTab = in_array($requestedSeoTab, ['overview', 'redirects'], true) ? (string) $requestedSeoTab : 'overview';
$redirectRules = cms_redirect_rules_read();

?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت سئو</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/settings.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=5-20261223')) ?>">
<style>
.seo-page{width:100%;max-width:none;margin:0;padding:36px;box-sizing:border-box}
.seo-head{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:22px}
.seo-head h1{margin:4px 0;font-size:23px}
.seo-head p,.seo-hint{color:#71808a;font-size:12px;line-height:1.9}
.seo-page .settings-tabs{margin-top:4px}.seo-page .settings-tab-panel[hidden]{display:none!important}.seo-redirect-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.seo-redirect-form label{display:grid;gap:7px;color:#425763;font-size:12px}.seo-redirect-form input,.seo-redirect-form select{width:100%;min-width:0;padding:10px;border:1px solid #d5dfe4;border-radius:7px;background:#fff;color:#243b49;font:inherit}.seo-redirect-form button{grid-column:1/-1;justify-self:start;min-height:38px;padding:8px 16px;border:0;border-radius:8px;background:#24566d;color:#fff;font:inherit;cursor:pointer}.seo-redirect-source{direction:ltr;text-align:left;overflow-wrap:anywhere}.seo-panel{margin-top:18px;padding:20px;border:1px solid #e5ecef;border-radius:12px;background:#fff}
.seo-panel h2{margin:0;font-size:16px}
.seo-section-head{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:12px}
.seo-score-cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin:16px 0 18px}
.seo-score-card{display:flex;align-items:center;justify-content:space-between;gap:8px;min-width:0;padding:13px 15px;border:1px solid #e5ecef;border-radius:10px;background:#f8fafb;color:#52636d}
.seo-score-card strong{font-size:24px;line-height:1;font-weight:700;font-variant-numeric:tabular-nums;color:#354b58}
.seo-score-card span{font-size:12px;line-height:1.7}
.seo-score-card.not-done{background:#f5f6f7;border-color:#e4e7e9}
.seo-score-card.weak{background:#fff8ed;border-color:#f0dfc2;color:#8a642c}
.seo-score-card.weak strong{color:#986b25}
.seo-score-card.correction{background:#fff3f0;border-color:#f0d7d1;color:#995247}
.seo-score-card.correction strong{color:#a64e42}
.seo-score-card.good{background:#eff8f1;border-color:#d2e8d7;color:#367348}
.seo-score-card.good strong{color:#28713f}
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
.seo-order-action{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-top:16px;padding-top:15px;border-top:1px solid #edf0f2}
.seo-order-action p{margin:0;color:#71808a;font-size:11px;line-height:1.8}
.seo-order-button{flex:none;min-height:40px;padding:9px 18px;border:0;border-radius:8px;background:#24566d;color:#fff;font:inherit;font-size:12px;cursor:pointer}
.seo-order-button:disabled{background:#aab8bf;border:1px solid #d5dde1;color:#e8edef;cursor:not-allowed;opacity:.65}
.seo-audit-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin:16px 0}.seo-audit-stats>div{display:grid;gap:6px;padding:13px;border:1px solid #e5ecef;border-radius:9px;background:#f8fbfc}.seo-audit-stats strong{font-size:22px;color:#24566d}.seo-audit-stats span{font-size:11px;color:#71808a}.seo-panel h3{margin:18px 0 8px;font-size:13px}.seo-panel ul{margin:8px 0;padding-right:20px;font-size:12px;line-height:2}.seo-panel li{overflow-wrap:anywhere}.seo-proposal-list{padding-right:18px;margin:0}.seo-proposal-list li{margin:0 0 8px}.seo-proposal-value{max-width:360px;max-height:90px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;font-size:11px;color:#657780}
.seo-google-keywords{margin-top:22px}.seo-google-meta{display:flex;flex-wrap:wrap;gap:8px 18px;margin:10px 0 14px;color:#687780;font-size:11px}.seo-google-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(125px,1fr));gap:9px;margin:12px 0}.seo-google-stats>div{padding:12px;border:1px solid #e4eaed;border-radius:8px;background:#f8fafb;display:grid;gap:5px}.seo-google-stats strong{font-size:20px;color:#24566d}.seo-google-stats span{font-size:11px;color:#71808a}.seo-keyword-groups{display:grid;gap:15px;margin-top:16px}.seo-keyword-group{border:1px solid #e5ecef;border-radius:9px;padding:13px;background:#fff}.seo-keyword-group-head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:10px}.seo-keyword-group-head h3{margin:0;font-size:13px;color:#34434c}.seo-keyword-group-head span{font-size:11px;color:#7a8790}.seo-keyword-list{display:flex;flex-wrap:wrap;gap:8px;margin:0;padding:0;list-style:none}.seo-keyword-list li{display:flex;align-items:center;gap:8px;max-width:100%;padding:7px 10px;border:1px solid #e7ecef;border-radius:7px;background:#fafcfd;font-size:12px}.seo-keyword-list li>span:first-child{overflow-wrap:anywhere}.seo-keyword-status{flex:none;padding:2px 7px;border-radius:20px;font-size:10px;background:#edf1f3;color:#52636d}.seo-keyword-status.opportunity{background:#fff0e8;color:#9a4c20}.seo-keyword-status.improve{background:#fff7df;color:#80621b}.seo-keyword-status.good{background:#eaf5ee;color:#326847}.seo-keyword-status.monitor{background:#edf1f3;color:#65737c}.seo-google-limitations{margin:12px 0;padding-right:18px;color:#77848b;font-size:11px;line-height:1.9}.seo-google-empty{padding:14px;border:1px solid #e5ecef;border-radius:8px;background:#f8fafb;color:#687780;font-size:12px}
@media(max-width:900px){.seo-score-cards{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:760px){.seo-page{padding:22px 16px 38px}.seo-head{align-items:flex-start;flex-direction:column}.seo-section-head{align-items:flex-start;flex-wrap:wrap}.seo-score-cards{gap:8px}.seo-score-card{padding:11px}.seo-score-card strong{font-size:21px}.seo-order-action{align-items:stretch;flex-direction:column}.seo-order-button{width:100%}.seo-settings-form{grid-template-columns:1fr}.seo-settings-form .wide{grid-column:auto}.seo-redirect-form{grid-template-columns:1fr}.seo-redirect-form button{grid-column:auto}}
</style>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'seo'; $adminTitle = 'سئو'; require __DIR__ . '/layout-start.php'; ?>
<main class="seo-page">

<?php if ($error !== ''): ?><p class="seo-error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="seo-notice" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>

<nav class="settings-tabs" aria-label="بخش‌های سئو">
<a class="settings-tab <?= $activeSeoTab === 'overview' ? 'is-active' : '' ?>" href="?tab=overview">بررسی سئو</a>
<a class="settings-tab <?= $activeSeoTab === 'redirects' ? 'is-active' : '' ?>" href="?tab=redirects">ریدایرکت</a>
</nav>
<section class="settings-tab-panel" <?= $activeSeoTab === 'overview' ? '' : 'hidden' ?>>
<section class="seo-panel">
<div class="seo-section-head"><h2>حضور در موتورهای جست‌وجو</h2></div>
<form method="post" class="seo-settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_settings">
<input type="hidden" name="site_url" value="<?= cms_escape((string) ($seoSettings['site_url'] ?? '')) ?>">
<input type="hidden" name="discourage_search_engines" value="0">
<label class="check wide"><input type="checkbox" name="discourage_search_engines" value="1" <?= !empty($seoSettings['discourage_search_engines']) ? 'checked' : '' ?>> از موتورهای جست‌وجو درخواست می‌کنم فعلاً محتوای سایت را ایندکس نکنند.</label>
<p class="seo-hint wide">با فعال‌کردن این گزینه، صفحات عمومی سایت با دستور noindex,nofollow ارائه می‌شوند، robots.txt دسترسی خزنده‌ها را مسدود می‌کند و نقشه سایت از دسترس خارج می‌شود. با غیرفعال‌کردن آن، ایندکس و نقشه سایت به حالت عادی برمی‌گردند. این گزینه درخواست به موتورهای جست‌وجو است و حذف فوری نشانی‌های قبلاً ایندکس‌شده را تضمین نمی‌کند.</p>
<button type="submit">ذخیره تنظیمات</button>
</form>
</section>
<section class="seo-panel">
<div class="seo-section-head">
<h2>بررسی سئوی محتوا</h2>
</div>
<div class="seo-score-cards" aria-label="آمار وضعیت سئوی محتوا">
<div class="seo-score-card not-done"><span>سئو نشده</span><strong><?= number_format($seoCounts['not_done']) ?></strong></div>
<div class="seo-score-card weak"><span>سئو ضعیف</span><strong><?= number_format($seoCounts['weak']) ?></strong></div>
<div class="seo-score-card correction"><span>نیاز به اصلاح</span><strong><?= number_format($seoCounts['correction']) ?></strong></div>
<div class="seo-score-card good"><span>سئو خوب</span><strong><?= number_format($seoCounts['good']) ?></strong></div>
</div>
<p class="seo-hint">جدول فقط محتواهای نیازمند تکمیل یا اصلاح را نشان می‌دهد؛ موارد دارای سئوی خوب در جدول نمایش داده نمی‌شوند.</p>
<div class="seo-table-wrap">
<table class="seo-table">
<thead><tr><th>عنوان محتوا</th><th>نوع</th><th>وضعیت انتشار</th><th>عنوان سئو</th><th>توضیحات سئو</th><th>کلیدواژه</th><th>وضعیت تصاویر</th><th>عملیات</th></tr></thead>
<tbody>
<?php if ($items === []): ?><tr><td colspan="8">محتوای دارای ایراد سئویی وجود ندارد.</td></tr><?php endif; ?>
<?php foreach ($items as $item): ?>
<?php $editUrl = CMS_BASE_PATH . '/admin/' . ($item['content_type'] === 'article' ? 'article-edit.php' : 'page-edit.php') . '?id=' . rawurlencode((string) $item['public_id']); ?>
<tr>
<td><?= cms_escape((string) $item['title']) ?></td>
<td><?= $item['content_type'] === 'article' ? 'مقاله' : 'برگه' ?></td>
<td><?= $item['status'] === 'published' ? 'منتشرشده' : ($item['status'] === 'draft' ? 'پیش‌نویس' : 'بایگانی‌شده') ?></td>
<td><span class="seo-state<?= trim((string) ($item['seo_title'] ?? '')) === '' ? ' missing' : '' ?>"><?= trim((string) ($item['seo_title'] ?? '')) === '' ? 'نیازمند تکمیل' : 'ثبت شده' ?></span></td>
<td><span class="seo-state<?= trim((string) ($item['seo_description'] ?? '')) === '' ? ' missing' : '' ?>"><?= trim((string) ($item['seo_description'] ?? '')) === '' ? 'نیازمند تکمیل' : 'ثبت شده' ?></span></td>
<td><span class="seo-state<?= trim((string) ($item['seo_keyword'] ?? '')) === '' ? ' missing' : '' ?>"><?= trim((string) ($item['seo_keyword'] ?? '')) === '' ? 'ثبت نشده' : 'ثبت شده' ?></span></td>
<td><?php if ($item['content_type'] === 'page'): ?><?php if (empty($item['seo_image_audit_checked'])): ?><span class="seo-state missing">بررسی نشده</span><?php else: ?><span class="seo-state<?= empty($item['seo_featured_image']) || (int) ($item['seo_missing_alt_count'] ?? 0) > 0 ? ' missing' : '' ?>">شاخص: <?= !empty($item['seo_featured_image']) ? 'دارد' : 'ندارد' ?> · Alt ناقص: <?= number_format((int) ($item['seo_missing_alt_count'] ?? 0)) ?></span><?php endif; ?><?php else: ?><span class="seo-state">بررسی مقاله</span><?php endif; ?></td>
<td class="seo-actions"><a href="<?= cms_escape($editUrl) ?>">ویرایش محتوا</a></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<div class="seo-order-action">
<div>
<p>مقاله‌ها با ارزیابی کامل محتوا بررسی می‌شوند؛ برگه‌ها فقط از نظر متادیتای سئو، تصویر شاخص و Alt تصاویر ارزیابی می‌شوند و محتوای صفحه‌ساز در امتیاز آن‌ها دخالت ندارد. تعداد مقاله‌های دارای ایراد آماده سفارش: <?= number_format($seoPendingOrderCount) ?></p>
<form method="post">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="enqueue_editor_audits">
<button class="seo-order-button" type="submit"<?= $seoPendingOrderCount < 1 ? ' disabled' : '' ?>>ارسال سفارش سئوی مقاله‌ها</button>
</form>
</div>
<div>
<p>برگه‌های منتشرشده‌ای که کلمه کلیدی، عنوان سئو یا توضیحات متا ندارند، با سفارش مستقل و بدون دست‌کاری محتوای صفحه‌ساز به ChatGPT ارسال می‌شوند.</p>
<form method="post">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="enqueue_page_seo_orders">
<button class="seo-order-button" type="submit"<?= $seoPendingPageCount < 1 ? ' disabled' : '' ?>>ساخت سفارش سئوی برگه‌ها</button>
</form>
</div>
</div>
</section>
<section class="seo-panel seo-google-keywords">
<div class="seo-section-head"><h2>وضعیت کلیدواژه‌های گزارش گوگل</h2></div>
<?php if (!empty($googleSeoKeywordAnalysis['available'])): ?>
<div class="seo-google-meta">
<span>شناسه گزارش: <bdi dir="ltr"><?= cms_escape((string) ($googleSeoKeywordAnalysis['snapshot_id'] ?? '')) ?></bdi></span>
<span>بازه آماری: <bdi dir="ltr"><?= cms_escape((string) (($googleSeoKeywordAnalysis['period']['start_date'] ?? 'نامشخص') . ' تا ' . ($googleSeoKeywordAnalysis['period']['end_date'] ?? 'نامشخص'))) ?></bdi></span>
<span>کل عبارت‌های پردازش‌شده: <?= number_format((int) ($googleSeoKeywordAnalysis['keywords_analyzed'] ?? 0)) ?></span>
</div>
<div class="seo-google-stats">
<div><strong><?= number_format((int) ($googleSeoKeywordAnalysis['high_priority_count'] ?? 0)) ?></strong><span>فرصت مهم</span></div>
<div><strong><?= number_format((int) ($googleSeoKeywordAnalysis['medium_priority_count'] ?? 0)) ?></strong><span>نیازمند بهبود</span></div>
<div><strong><?= number_format((int) ($googleSeoKeywordAnalysis['good_performance_count'] ?? 0)) ?></strong><span>عملکرد خوب</span></div>
<div><strong><?= number_format((int) ($googleSeoKeywordAnalysis['monitor_count'] ?? 0)) ?></strong><span>در حال پایش</span></div>
</div>
<?php
$seoKeywordGroups = [
    ['status' => 'opportunity', 'title' => 'فرصت‌های مهم', 'description' => 'عبارت‌هایی با نمایش قابل‌توجه و بدون کلیک'],
    ['status' => 'improve', 'title' => 'نیازمند بهبود', 'description' => 'عبارت‌هایی که برای جذب کلیک یا بهبود جایگاه نیاز به بررسی دارند'],
    ['status' => 'good', 'title' => 'عملکرد خوب', 'description' => 'عبارت‌هایی که کلیک گرفته‌اند و جایگاه گزارش‌شده مناسبی دارند'],
    ['status' => 'monitor', 'title' => 'در حال پایش', 'description' => 'داده فعلی برای نتیجه‌گیری قطعی کافی نیست یا روند نیازمند پایش است'],
];
$seoKeywords = is_array($googleSeoKeywordAnalysis['keywords'] ?? null) ? $googleSeoKeywordAnalysis['keywords'] : [];
$seoRenderedKeywordCount = 0;
?>
<div class="seo-keyword-groups">
<?php foreach ($seoKeywordGroups as $group): ?>
<?php $groupKeywords = array_values(array_filter($seoKeywords, static fn($keyword): bool => is_array($keyword) && ($keyword['status'] ?? 'monitor') === $group['status'])); ?>
<?php if ($groupKeywords !== []): $seoRenderedKeywordCount += count($groupKeywords); ?>
<section class="seo-keyword-group">
<div class="seo-keyword-group-head"><div><h3><?= cms_escape($group['title']) ?></h3><span><?= cms_escape($group['description']) ?></span></div><span><?= number_format(count($groupKeywords)) ?> عبارت</span></div>
<ul class="seo-keyword-list">
<?php foreach ($groupKeywords as $keyword): ?>
<li><span><?= cms_escape((string) ($keyword['query'] ?? '')) ?></span><span class="seo-keyword-status <?= cms_escape($group['status']) ?>"><?= cms_escape((string) ($keyword['status_label'] ?? 'پایش')) ?></span></li>
<?php endforeach; ?>
</ul>
</section>
<?php endif; ?>
<?php endforeach; ?>
</div>
<?php if ($seoRenderedKeywordCount !== count($seoKeywords)): ?>
<p class="seo-google-empty">برخی عبارت‌ها به دلیل وضعیت ناشناخته در گروه پایش قرار می‌گیرند؛ هیچ عبارت دریافت‌شده‌ای عمداً حذف نمی‌شود.</p>
<?php endif; ?>
<?php else: ?>
<p class="seo-google-empty">در حال حاضر گزارش معتبر عبارت‌های جست‌وجو در دسترس نیست؛ تا دریافت گزارش معتبر، وضعیت کلیدواژه‌ای حدس زده نمی‌شود.</p>
<?php endif; ?>
<?php if (!empty($googleSeoKeywordAnalysis['query_rows_truncated'])): ?>
<p class="seo-google-empty">فهرست به سقف دریافت گوگل رسیده است؛ همه <?= number_format((int) ($googleSeoKeywordAnalysis['keywords_analyzed'] ?? 0)) ?> عبارت دریافت‌شده نمایش داده شده‌اند، اما ممکن است گوگل عبارت‌های بیشتری را در اختیار نگذاشته باشد.</p>
<?php endif; ?>
<?php if (!empty($googleSeoKeywordAnalysis['limitations']) && is_array($googleSeoKeywordAnalysis['limitations'])): ?>
<ul class="seo-google-limitations"><?php foreach ($googleSeoKeywordAnalysis['limitations'] as $limitation): ?><li><?= cms_escape((string) $limitation) ?></li><?php endforeach; ?></ul>
<?php endif; ?>
<p class="seo-hint">تمام عبارت‌های موجود در جدیدترین گزارش ذخیره‌شده نمایش داده می‌شوند. اعداد تفصیلی در گزارش گوگل باقی می‌مانند؛ اینجا فقط وضعیت و فرصت هر کلیدواژه را می‌بینی. عبارت‌های دارای داده کم به‌جای برچسب بحرانی، در گروه پایش قرار می‌گیرند.</p>
</section>
</section>
<section class="settings-tab-panel" <?= $activeSeoTab === 'redirects' ? '' : 'hidden' ?>>
<section class="seo-panel">
<div class="seo-section-head"><h2>مدیریت ریدایرکت‌ها</h2></div>
<p class="seo-hint">آدرس مبدأ و مقصد را به‌صورت مسیر داخلی وارد کن؛ برای نمونه <bdi dir="ltr">/shrink-film/</bdi>. تغییر آدرس محتوای منتشرشده نیز به‌صورت خودکار با انتقال ۳۰۱ ثبت می‌شود.</p>
<form method="post" class="seo-redirect-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="save_redirect">
<label>آدرس مبدأ<input name="redirect_source" type="text" required maxlength="2048" placeholder="/shrink-film/" dir="ltr"></label>
<label>آدرس مقصد<input name="redirect_target" type="text" required maxlength="2048" placeholder="/فیلم-شرینک/" dir="ltr"></label>
<label>نوع انتقال<select name="redirect_status"><option value="301">301 — دائمی</option><option value="302">302 — موقت</option></select></label>
<button type="submit">افزودن ریدایرکت</button></form>
<div class="seo-table-wrap" style="margin-top:22px"><table class="seo-table">
<thead><tr><th>مبدأ</th><th>مقصد</th><th>نوع</th><th>منبع</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>
<?php if ($redirectRules === []): ?><tr><td colspan="6">هنوز ریدایرکتی ثبت نشده است.</td></tr><?php endif; ?>
<?php foreach (array_reverse($redirectRules) as $redirect): ?>
<tr><td class="seo-redirect-source"><bdi dir="ltr"><?= cms_escape($redirect['source']) ?></bdi></td><td class="seo-redirect-source"><bdi dir="ltr"><?= cms_escape($redirect['target']) ?></bdi></td><td><?= (int) $redirect['status'] ?></td><td><?= $redirect['automatic'] ? 'خودکار' : 'دستی' ?></td><td><?= $redirect['enabled'] ? 'فعال' : 'غیرفعال' ?></td>
<td><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="toggle_redirect"><input type="hidden" name="redirect_source" value="<?= cms_escape($redirect['source']) ?>"><input type="hidden" name="enabled" value="<?= $redirect['enabled'] ? '0' : '1' ?>"><button type="submit"><?= $redirect['enabled'] ? 'غیرفعال‌کردن' : 'فعال‌کردن' ?></button></form>
<form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="delete_redirect"><input type="hidden" name="redirect_source" value="<?= cms_escape($redirect['source']) ?>"><button type="submit">حذف</button></form></td></tr>
<?php endforeach; ?>
</tbody></table></div></section></section>


</main>
<?php require __DIR__ . '/layout-end.php'; ?>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/settings-save.js')) ?>" defer></script>
</body>
</html>
