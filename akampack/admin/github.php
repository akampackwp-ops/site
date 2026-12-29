<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/github.php';
require_once dirname(__DIR__) . '/app/seo.php';
require_once dirname(__DIR__) . '/app/order_chatgpt.php';
require_once dirname(__DIR__) . '/app/module_manager.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/openai.php';

require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('settings.manage');
try {
    cms_modules_sync();
} catch (Throwable $exception) {
    error_log('CMS module synchronization before admin page failed: ' . get_class($exception));
}
$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$notice = '';
$error = '';
$ajaxExtra = [];
$repositorySettings = cms_github_repository_settings();
$githubConfig = cms_github_config_read();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('github_admin_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        if ($isAjax) cms_admin_json_response(false, 'درخواست معتبر نیست.', 403);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    try {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if ($action === 'publish_multilingual_orders') {
            // Publish only translation outbox entries; do not run SEO automation,
            // Google Reports retries, or any other module's queue.
            if (function_exists('set_time_limit')) @set_time_limit(90);
            $moduleState = cms_module_state_read();
            if (($moduleState['multilingual']['status'] ?? '') !== 'active') {
                throw new RuntimeException('ماژول ترجمه فعال نیست؛ ارسال سفارش‌های ترجمه متوقف شد.');
            }
            // A rejected delivery is immutable. Before sending, regenerate only
            // the missing/invalid deltas from its source packages and approved memory.
            // This makes the next send action self-healing without resaving languages.
            require_once dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php';
            $translationRepair = ['created' => [], 'failed' => [], 'checked' => 0];
            try {
                $translationRepair = cms_multilingual_requeue_needs_revision_orders(
                    cms_auth_db(),
                    (int) ($actor['id'] ?? 0)
                );
            } catch (Throwable $repairError) {
                $translationRepair['failed'][] = ['message' => substr($repairError->getMessage(), 0, 1000)];
                error_log('Multilingual needs-revision reconciliation failed: ' . get_class($repairError));
            }
            $multilingualKeys = [];
            foreach (cms_order_chatgpt_local_orders('multilingual') as $translationOrder) {
                $translationId = (string) ($translationOrder['order_id'] ?? '');
                if (!cms_order_chatgpt_id_valid($translationId)
                    || empty($translationOrder['local_outbox'])
                    || !in_array(($translationOrder['status'] ?? ''), ['queued', 'send_failed'], true)) continue;
                $multilingualKeys[] = 'multilingual/' . $translationId;
            }
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $publishResult = cms_order_chatgpt_publish_queued(1, $multilingualKeys);
            $publishedCount = count($publishResult['published'] ?? []);
            $failedCount = count($publishResult['failed'] ?? []);
            $failedOrderDetails = [];
            if ($failedCount > 0) {
                $failedIds = array_fill_keys(array_filter(
                    $publishResult['failed'] ?? [],
                    static fn($id): bool => is_string($id) && cms_order_chatgpt_id_valid($id)
                ), true);
                foreach (cms_order_chatgpt_local_orders('multilingual') as $failedOrder) {
                    $failedId = (string) ($failedOrder['order_id'] ?? '');
                    if (!isset($failedIds[$failedId])) continue;
                    $failedOrderDetails[] = [
                        'order_id' => $failedId,
                        'request_id' => (string) ($failedOrder['request_id'] ?? ''),
                        'error' => substr((string) ($failedOrder['send_error'] ?? 'خطای ارسال ثبت شد اما شرح آن در سفارش موجود نیست.'), 0, 1000),
                    ];
                }
            }
            $remaining = array_filter(cms_order_chatgpt_local_orders('multilingual'), static fn(array $order): bool =>
                !empty($order['local_outbox']) && in_array(($order['status'] ?? ''), ['queued', 'send_failed'], true)
            );
            $hasMore = $failedCount === 0 && $publishedCount > 0 && $remaining !== [];
            $ajaxExtra = [
                'has_more' => $hasMore,
                'published_count' => $publishedCount,
                'failed_count' => $failedCount,
                'failed_orders' => $failedOrderDetails,
            ];
            $repairCreated = count($translationRepair['created'] ?? []);
            $repairFailed = count($translationRepair['failed'] ?? []);
            $ajaxExtra['repair_created_count'] = $repairCreated;
            $ajaxExtra['repair_failed_count'] = $repairFailed;
            $notice = $publishedCount . ' سفارش ترجمه در این مرحله به GitHub ارسال شد.'
                . ($repairCreated > 0 ? ' ' . $repairCreated . ' سفارش اصلاحی نیز به‌صورت خودکار ساخته شد.' : '')
                . ($repairFailed > 0 ? ' بازسازی ' . $repairFailed . ' مورد به بررسی نیاز دارد.' : '')
                . ($failedCount > 0 ? ' خطای ارسال: ' . (string) ($failedOrderDetails[0]['error'] ?? 'شرح خطا در سفارش ثبت نشده است.') : '');
            if ($publishedCount === 0 && $failedCount === 0 && $remaining !== []) {
                $notice = 'سفارش‌های ترجمه باقی‌مانده در حال پردازش یا نیازمند بررسی هستند؛ کمی بعد دوباره تلاش کنید.';
            } elseif ($publishedCount === 0 && $failedCount === 0) {
                $notice = 'سفارش آماده‌ای برای ارسال در صف ترجمه وجود ندارد.';
            }
            cms_security_audit_log('github_multilingual_orders_published', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'publish_queued_orders') {
            // Publish a bounded batch in this single admin action. Each order is still
            // written as its own GitHub file/commit; this also works when browser
            // JavaScript is unavailable and the form falls back to normal POST.
            if (function_exists('set_time_limit')) @set_time_limit(90);
            // In manual mode, the send button also advances the durable content
            // automation outbox. This keeps translation/SEO order creation usable
            // without a separately installed Windows CLI worker.
            require_once dirname(__DIR__) . '/app/content_repository.php';
            require_once dirname(__DIR__) . '/app/order_chatgpt_automation.php';
            $autoEventResult = ['processed' => 0, 'waiting' => 0, 'failed' => 0];
            try {
                $autoEventResult = cms_order_chatgpt_process_auto_events(cms_auth_db(), 50, true);
            } catch (Throwable $autoEventError) {
                $autoEventResult = [
                    'processed' => 0,
                    'waiting' => 0,
                    'failed' => 1,
                    'seo_order_reconciliation' => ['error' => $autoEventError->getMessage()],
                ];
                error_log('Manual GitHub order action could not process content automation events: ' . get_class($autoEventError));
            }
            if (!empty($autoEventResult['seo_order_reconciliation']['error'])) {
                throw new RuntimeException('بررسی سفارش‌های خودکار سئوی برگه‌های تکمیل‌شده ناموفق بود؛ برای جلوگیری از ارسال سفارش اشتباه، انتشار صف متوقف شد.');
            }
            $googleReportsLib = dirname(__DIR__) . '/modules/google_reports/lib.php';
            if (is_file($googleReportsLib) && !is_link($googleReportsLib)) require_once $googleReportsLib;
            // Rebuild at most one pre-outbox Google Reports failure per request.
            // New failures already have a central outbox and need no module-specific path.
            if (function_exists('google_reports_retry_local_order')) {
                foreach (cms_order_chatgpt_local_orders('google_reports') as $legacyGoogleOrder) {
                    if (($legacyGoogleOrder['status'] ?? '') !== 'send_failed' || !empty($legacyGoogleOrder['local_outbox'])) continue;
                    try {
                        google_reports_retry_local_order((string) ($legacyGoogleOrder['order_id'] ?? ''));
                    } catch (Throwable $legacyRetryError) {
                        error_log('Legacy Google Reports order could not be rebuilt locally: ' . get_class($legacyRetryError));
                    }
                    break;
                }
            }
            $contentStudioLib = dirname(__DIR__) . '/modules/content_studio/lib.php';
            if (is_file($contentStudioLib) && !is_link($contentStudioLib)) require_once $contentStudioLib;
            if (function_exists('content_studio_requeue_legacy_failed_order')) {
                foreach (cms_order_chatgpt_local_orders('content_studio') as $legacyContentOrder) {
                    if (($legacyContentOrder['status'] ?? '') !== 'send_failed' || !empty($legacyContentOrder['local_outbox'])) continue;
                    try {
                        content_studio_requeue_legacy_failed_order((string) ($legacyContentOrder['order_id'] ?? ''));
                    } catch (Throwable $legacyRetryError) {
                        error_log('Legacy Content Studio order could not be rebuilt locally: ' . get_class($legacyRetryError));
                    }
                    break;
                }
            }
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            if (($_POST['prepare_shared_indexes'] ?? '1') === '1') {
                $contentStudioQueue = cms_order_chatgpt_local_orders('content_studio');
                $hasContentStudioOutbox = false;
                foreach ($contentStudioQueue as $queuedContentOrder) {
                    if (!empty($queuedContentOrder['local_outbox']) && in_array(($queuedContentOrder['status'] ?? ''), ['queued', 'send_failed'], true)) {
                        $hasContentStudioOutbox = true;
                        break;
                    }
                }
                if ($hasContentStudioOutbox) {
                    $contentStudioLib = dirname(__DIR__) . '/modules/content_studio/lib.php';
                    if (is_link($contentStudioLib) || !is_file($contentStudioLib)) throw new RuntimeException('ماژول استودیو محتوا برای آماده‌سازی فایل‌های مرجع در دسترس نیست.');
                    require_once $contentStudioLib;
                    content_studio_publish_shared_indexes(cms_auth_db());
                }
            }
            $otherOrderKeys = [];
            foreach (cms_order_chatgpt_local_orders() as $otherOrder) {
                $otherModule = (string) ($otherOrder['module'] ?? '');
                $otherId = (string) ($otherOrder['order_id'] ?? '');
                if ($otherModule === 'multilingual' || !cms_order_chatgpt_module_valid($otherModule)
                    || !cms_order_chatgpt_id_valid($otherId)
                    || empty($otherOrder['local_outbox'])
                    || !in_array(($otherOrder['status'] ?? ''), ['queued', 'send_failed'], true)) continue;
                $otherOrderKeys[] = $otherModule . '/' . $otherId;
            }
            $publishResult = cms_order_chatgpt_publish_queued(1, $otherOrderKeys);
            foreach (($publishResult['published_keys'] ?? []) as $publishedKey) {
                if (!is_string($publishedKey) || !str_starts_with($publishedKey, 'google_reports/')) continue;
                $publishedOrderId = substr($publishedKey, strlen('google_reports/'));
                if (function_exists('google_reports_update_order_transport')) {
                    try { google_reports_update_order_transport($publishedOrderId, 'sent'); }
                    catch (Throwable $stateError) { error_log('Google Reports sent state update failed: ' . get_class($stateError)); }
                }
            }
            foreach (($publishResult['published_keys'] ?? []) as $publishedKey) {
                if (!is_string($publishedKey) || !str_starts_with($publishedKey, 'content_studio/')) continue;
                $publishedOrderId = substr($publishedKey, strlen('content_studio/'));
                if (function_exists('content_studio_update_order_transport')) {
                    try { content_studio_update_order_transport($publishedOrderId, 'sent'); }
                    catch (Throwable $stateError) { error_log('Content Studio sent state update failed: ' . get_class($stateError)); }
                }
            }
            foreach (($publishResult['failed_keys'] ?? []) as $failedKey) {
                if (!is_string($failedKey) || !str_starts_with($failedKey, 'google_reports/')) continue;
                $failedOrderId = substr($failedKey, strlen('google_reports/'));
                if (function_exists('google_reports_update_order_transport')) {
                    try { google_reports_update_order_transport($failedOrderId, 'send_failed'); }
                    catch (Throwable $stateError) { error_log('Google Reports failed state update failed: ' . get_class($stateError)); }
                }
            }
            foreach (($publishResult['failed_keys'] ?? []) as $failedKey) {
                if (!is_string($failedKey) || !str_starts_with($failedKey, 'content_studio/')) continue;
                $failedOrderId = substr($failedKey, strlen('content_studio/'));
                if (function_exists('content_studio_update_order_transport')) {
                    try { content_studio_update_order_transport($failedOrderId, 'send_failed'); }
                    catch (Throwable $stateError) { error_log('Content Studio failed state update failed: ' . get_class($stateError)); }
                }
            }
            $publishedCount = count($publishResult['published'] ?? []);
            $failedCount = count($publishResult['failed'] ?? []);
            $remaining = array_filter(cms_order_chatgpt_local_orders(), static fn(array $order): bool =>
                ($order['module'] ?? '') !== 'multilingual'
                && !empty($order['local_outbox'])
                && in_array(($order['status'] ?? ''), ['queued', 'send_failed'], true)
            );
            $hasMore = $failedCount === 0 && $publishedCount > 0 && $remaining !== [];
            $ajaxExtra = [
                'has_more' => $hasMore,
                'published_count' => $publishedCount,
                'failed_count' => $failedCount,
            ];
            $notice = $publishedCount . ' سفارش در این مرحله ثبت شد.'
                . ($failedCount > 0 ? ' ارسال یک سفارش ناموفق بود؛ برای تلاش دوباره همین دکمه را بزنید.' : '');
            if ($publishedCount === 0 && $failedCount === 0 && $remaining !== []) $notice = 'سفارش‌های باقی‌مانده در حال پردازش یا نیازمند بررسی هستند؛ کمی بعد دوباره تلاش کنید.';
            elseif ($publishedCount === 0 && $failedCount === 0 && !$hasMore) $notice = 'سفارش آماده‌ای برای ارسال به GitHub وجود ندارد.';
        } elseif ($action === 'refresh_multilingual_orders') {
            // Translation refresh is deliberately isolated from SEO reports,
            // Google Reports, and content automation. It imports only this module.
            if (function_exists('set_time_limit')) @set_time_limit(180);
            cms_order_chatgpt_storage_bootstrap();
            $moduleState = cms_module_state_read();
            $adapterPath = dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php';
            if (($moduleState['multilingual']['status'] ?? '') !== 'active'
                || is_link(dirname($adapterPath)) || is_link($adapterPath) || !is_file($adapterPath)) {
                throw new RuntimeException('ماژول ترجمه فعال یا در دسترس نیست.');
            }
            require_once $adapterPath;
            if (!function_exists('cms_order_chatgpt_import_multilingual')) {
                throw new RuntimeException('مسیر دریافت سفارش‌های ترجمه به‌درستی بارگذاری نشد.');
            }
            $syncResult = cms_order_chatgpt_import_multilingual();
            $returnedImportIssues = cms_order_chatgpt_capture_returned_import_issues('multilingual', $syncResult);
            $downloadedCount = count($syncResult['downloaded_deliveries'] ?? []);
            if ($downloadedCount === 0 && isset($syncResult['deliveries'])) {
                $downloadedCount = count($syncResult['deliveries']);
            }
            $importedCount = count($syncResult['imported'] ?? []);
            $openTranslationOrderIds = [];
            foreach (cms_order_chatgpt_local_orders('multilingual') as $openTranslationOrder) {
                $openTranslationOrderId = (string) ($openTranslationOrder['order_id'] ?? '');
                if (!cms_order_chatgpt_id_valid($openTranslationOrderId)
                    || in_array(($openTranslationOrder['status'] ?? ''), ['completed', 'received', 'returned', 'superseded', 'cancelled', 'rejected'], true)
                    || ($openTranslationOrder['queue_status'] ?? '') === 'completed') continue;
                $openTranslationOrderIds[$openTranslationOrderId] = true;
            }
            $openTranslationOrderCount = count($openTranslationOrderIds);
            // Count only unique delivery records; returned issues are reported separately.
            $ignoredCount = 0;
            $deferredCount = count($syncResult['deferred'] ?? []);
            $moduleIssues = [];
            foreach (['failures', 'sync_errors', 'errors'] as $issueGroup) {
                foreach (($syncResult[$issueGroup] ?? []) as $issue) {
                    if (!is_array($issue)) continue;
                    $issueId = (string) ($issue['order_id'] ?? $issue['file'] ?? $issue['path'] ?? $issue['remote_path'] ?? '');
                    if (isset($returnedImportIssues['keys'][$issueId]) || isset($returnedImportIssues['keys'][basename($issueId)])) continue;
                    $issueType = (string) ($issue['type'] ?? 'خطای دریافت ترجمه');
                    $issueMessage = trim((string) ($issue['message'] ?? ''));
                    $issueMessage = preg_replace('/(?:github_pat_[A-Za-z0-9_]+|gh[pousr]_[A-Za-z0-9_]+)/i', '[REDACTED]', $issueMessage) ?? '';
                    $moduleIssues[] = 'ترجمه محتوا' . ($issueId !== '' ? ' · ' . $issueId : '')
                        . ': ' . $issueType . ($issueMessage !== '' ? ' — ' . $issueMessage : '');
                }
            }
            $revisionOrderCount = count(array_unique(array_filter(
                is_array($syncResult['revision_orders_created'] ?? null) ? $syncResult['revision_orders_created'] : [],
                static fn($id): bool => is_string($id) && $id !== ''
            )));
            $revisionReturnedCount = count(array_unique(array_filter(
                is_array($syncResult['revision_orders_returned'] ?? null) ? $syncResult['revision_orders_returned'] : [],
                static fn($id): bool => is_string($id) && $id !== ''
            )));
            $returnedCount = max((int) $returnedImportIssues['count'], $revisionReturnedCount);
            $replacementLinks = [];
            foreach (($syncResult['revision_order_links'] ?? []) as $replacementLink) {
                if (!is_array($replacementLink)
                    || !is_string($replacementLink['returned_order_id'] ?? null)
                    || !is_string($replacementLink['replacement_order_id'] ?? null)) continue;
                $replacementLinks[] = (string) $replacementLink['returned_order_id']
                    . ' → ' . (string) $replacementLink['replacement_order_id'];
            }
            $replacementLinks = array_values(array_unique($replacementLinks));
            $ignoredDetailLines = [];
            $ignoredDetailPayload = [];
            $ignoredDetailSeen = [];
            $ignoredDeliveryCount = 0;
            foreach (($syncResult['ignored_details'] ?? []) as $ignoredDetail) {
                if (!is_array($ignoredDetail) || ($ignoredDetail['kind'] ?? '') !== 'deliveries') continue;
                $ignoredFile = trim((string) ($ignoredDetail['file'] ?? ''));
                $ignoredOrderId = trim((string) ($ignoredDetail['order_id'] ?? ''));
                if (isset($returnedImportIssues['keys'][$ignoredOrderId])
                    || isset($returnedImportIssues['keys'][$ignoredFile])
                    || isset($returnedImportIssues['keys'][basename($ignoredFile)])) continue;
                $ignoredReason = trim((string) ($ignoredDetail['reason'] ?? ''));
                $ignoredReason = preg_replace('/(?:github_pat_[A-Za-z0-9_]+|gh[pousr]_[A-Za-z0-9_]+)/i', '[REDACTED]', $ignoredReason) ?? '';
                $ignoredReason = substr($ignoredReason, 0, 1000);
                $ignoredCode = trim((string) ($ignoredDetail['reason_code'] ?? 'unknown'));
                $ignoredClass = (string) ($ignoredDetail['classification'] ?? 'unknown');
                if (!in_array($ignoredClass, ['intentional', 'recoverable', 'terminal', 'unknown'], true)) $ignoredClass = 'unknown';
                if ($ignoredFile === '' && $ignoredOrderId === '') continue;
                $ignoredKey = $ignoredOrderId . "\0" . $ignoredFile;
                if (isset($ignoredDetailSeen[$ignoredKey])) continue;
                $ignoredDetailSeen[$ignoredKey] = true;
                // Keep the factual ignored-delivery total separate from actionable warning details.
                $ignoredDeliveryCount++;
                // Only actionable delivery problems belong in the recurring admin notice.
                // Expected duplicates and terminal history remain excluded from warning counts.
                if (!in_array($ignoredClass, ['recoverable', 'unknown'], true)) continue;
                $ignoredIdentity = $ignoredOrderId !== '' ? $ignoredOrderId . ' / ' . $ignoredFile : $ignoredFile;
                $noticeReason = preg_replace('/[\\s\\p{Z}]+/u', ' ', $ignoredReason) ?? $ignoredReason;
                if (preg_match('/^(.{0,180})/us', $noticeReason, $noticeMatch) === 1 && strlen($noticeMatch[1]) < strlen($noticeReason)) {
                    $noticeReason = $noticeMatch[1] . '…';
                }
                $ignoredDetailPayload[] = [
                    'file' => $ignoredFile,
                    'order_id' => $ignoredOrderId,
                    'reason_code' => $ignoredCode,
                    'reason' => $ignoredReason,
                    'classification' => in_array($ignoredClass, ['intentional', 'recoverable', 'terminal', 'unknown'], true) ? $ignoredClass : 'unknown',
                ];
                if (count($ignoredDetailLines) < 15) {
                    $classLabel = $ignoredClass === 'recoverable' ? 'قابل بازیابی'
                        : ($ignoredClass === 'terminal' ? 'نهایی'
                        : ($ignoredClass === 'intentional' ? 'کنارگذاری مجاز' : 'نامشخص'));
                    $ignoredDetailLines[] = $ignoredIdentity . ' [' . $classLabel . '، ' . $ignoredCode . ']'
                        . ($noticeReason !== '' ? ': ' . $noticeReason : '');
                }
            }
            $ignoredCount = $ignoredDeliveryCount;
            $ignoredStatusFiles = [];
            foreach (($syncResult['ignored_details'] ?? []) as $ignoredStatusDetail) {
                if (!is_array($ignoredStatusDetail)
                    || ($ignoredStatusDetail['kind'] ?? '') !== 'status'
                    || !in_array(($ignoredStatusDetail['classification'] ?? 'unknown'), ['recoverable', 'unknown'], true)) continue;
                $statusFile = trim((string) ($ignoredStatusDetail['file'] ?? ''));
                if ($statusFile !== '') $ignoredStatusFiles[$statusFile] = true;
            }
            // Terminal and intentional stale markers are expected immutable history,
            // not actionable synchronization failures to repeat in every admin notice.
            $ignoredStatusFileCount = count($ignoredStatusFiles);
            $ignoredDetailsSuffix = $ignoredDetailLines !== []
                ? ' جزئیات فایل‌های کنارگذاشته‌شده: ' . implode(' | ', $ignoredDetailLines)
                    . (count($ignoredDetailPayload) > count($ignoredDetailLines)
                        ? ' | و ' . (count($ignoredDetailPayload) - count($ignoredDetailLines)) . ' مورد دیگر؛ جزئیات کامل در پاسخ ساختاری همگام‌سازی موجود است.'
                        : '')
                : '';
            $downloadSummary = $downloadedCount > 0
                ? $downloadedCount . ' فایل تحویل تازه از GitHub دریافت شد'
                : ($openTranslationOrderCount > 0
                    ? 'در این نوبت تحویل تازه‌ای از GitHub ثبت نشده؛ ' . $openTranslationOrderCount . ' سفارش باز برای ادامه پردازش حفظ شد'
                    : 'در این نوبت تحویل تازه‌ای در GitHub ثبت نشده است');
            $notice = 'همگام‌سازی سفارش‌های ترجمه انجام شد. ' . $downloadSummary . ' و '
                . $importedCount . ' سفارش وارد شد؛ ' . $ignoredCount . ' تحویل ترجمه با علت مشخص کنار گذاشته شد'
                . ($ignoredStatusFileCount > 0 ? ' و ' . $ignoredStatusFileCount . ' فایل وضعیت قدیمی/نامعتبر کنار گذاشته شد' : '')
                . '؛ ' . $deferredCount . ' مورد معوق و ' . $returnedCount . ' مرجوعی ثبت شد.'
                . $ignoredDetailsSuffix
                . ($revisionOrderCount > 0 ? ' ' . $revisionOrderCount . ' سفارش اصلاحی جدید نیز ساخته شد؛ اکنون آن‌ها را ارسال کنید.' : '')
                . ($replacementLinks !== [] ? ' فهرست مرجوعی ← جایگزین: ' . implode(' | ', $replacementLinks) : '');
            // Keep the complete issue list visible; do not silently truncate status details.
            $partialProblems = $moduleIssues;
            $ajaxExtra = [
                'has_updates' => $importedCount > 0 || $downloadedCount > 0 || $revisionOrderCount > 0 || $returnedCount > 0 || !empty($syncResult['statuses']) || !empty($syncResult['deliveries']),
                'has_failures' => $partialProblems !== [],
                'ignored_details' => $ignoredDetailPayload,
            ];
            cms_security_audit_log('github_multilingual_orders_refreshed', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            if ($partialProblems !== []) {
                $error = 'برخی سفارش‌های ترجمه نیازمند بررسی هستند: ' . implode(' | ', $partialProblems);
            }
        } elseif ($action === 'refresh_all_orders') {
            if (function_exists('set_time_limit')) @set_time_limit(300);
            cms_order_chatgpt_storage_bootstrap();
            $moduleState = cms_module_state_read();
            $modulesToSync = [];
            // SEO is a core service and is always included.
            $seoAdapter = dirname(__DIR__) . '/seo/order-chatgpt.php';
            if (!is_link($seoAdapter) && is_file($seoAdapter)) $modulesToSync['seo'] = $seoAdapter;
            // Optional order pipelines are included only when their modules are active.
            foreach (glob(dirname(__DIR__) . '/modules/*/order-chatgpt.php') ?: [] as $adapterPath) {
                $moduleName = basename(dirname($adapterPath));
                // Multilingual deliveries have their own isolated receive action.
                if ($moduleName === 'multilingual') continue;
                if (!cms_order_chatgpt_module_valid($moduleName)
                    || ($moduleState[$moduleName]['status'] ?? '') !== 'active'
                    || is_link(dirname($adapterPath)) || is_link($adapterPath) || !is_file($adapterPath)) continue;
                $modulesToSync[$moduleName] = $adapterPath;
            }
            $results = [];
            $totalImported = 0;
            $totalDownloaded = 0;
            $totalIgnored = 0;
            $totalDeferred = 0;
            $totalReturned = 0;
            $failedModules = [];
            $moduleIssues = [];
            foreach ($modulesToSync as $moduleName => $adapterPath) {
                try {
                    require_once $adapterPath;
                    $handler = 'cms_order_chatgpt_import_' . $moduleName;
                    if (function_exists($handler)) {
                        $syncResult = $handler();
                        $returnedImportIssues = cms_order_chatgpt_capture_returned_import_issues($moduleName, $syncResult);
                        $imported = count($syncResult['imported'] ?? []);
                        $downloadedCount = count($syncResult['downloaded_deliveries'] ?? []);
                        if ($downloadedCount === 0 && isset($syncResult['deliveries'])) $downloadedCount = count($syncResult['deliveries']);
                        $ignoredItems = array_values(array_filter(
                            is_array($syncResult['ignored'] ?? null) ? $syncResult['ignored'] : [],
                            static function ($item) use ($returnedImportIssues): bool {
                                $identity = is_string($item) ? $item : (is_array($item)
                                    ? (string) ($item['order_id'] ?? $item['file'] ?? $item['path'] ?? '') : '');
                                return !isset($returnedImportIssues['keys'][$identity])
                                    && !isset($returnedImportIssues['keys'][basename($identity)]);
                            }
                        ));
                        $ignored = count($ignoredItems);
                        $deferred = count($syncResult['deferred'] ?? []);
                    } else {
                        $syncResult = cms_order_chatgpt_sync_module($moduleName);
                        $returnedImportIssues = cms_order_chatgpt_capture_returned_import_issues($moduleName, $syncResult);
                        $imported = 0;
                        $downloadedCount = count($syncResult['deliveries'] ?? []);
                        $ignoredItems = array_values(array_filter(
                            is_array($syncResult['ignored'] ?? null) ? $syncResult['ignored'] : [],
                            static function ($item) use ($returnedImportIssues): bool {
                                $identity = is_string($item) ? $item : (is_array($item)
                                    ? (string) ($item['order_id'] ?? $item['file'] ?? $item['path'] ?? '') : '');
                                return !isset($returnedImportIssues['keys'][$identity])
                                    && !isset($returnedImportIssues['keys'][basename($identity)]);
                            }
                        ));
                        $ignored = count($ignoredItems);
                        $deferred = count($syncResult['deferred'] ?? []);
                    }
                    $totalImported += $imported;
                    $totalDownloaded += $downloadedCount;
                    $totalIgnored += $ignored;
                    $totalDeferred += $deferred;
                    $totalReturned += (int) ($returnedImportIssues['count'] ?? 0);
                    foreach (['failures', 'sync_errors', 'errors'] as $issueGroup) {
                        foreach (($syncResult[$issueGroup] ?? []) as $issue) {
                            if (!is_array($issue)) continue;
                            $issueId = (string) ($issue['order_id'] ?? $issue['file'] ?? $issue['path'] ?? $issue['remote_path'] ?? '');
                            if (isset($returnedImportIssues['keys'][$issueId]) || isset($returnedImportIssues['keys'][basename($issueId)])) continue;
                            $issueType = (string) ($issue['type'] ?? 'خطای همگام‌سازی');
                            $issueMessage = trim((string) ($issue['message'] ?? ''));
                            $issueMessage = preg_replace('/(?:github_pat_[A-Za-z0-9_]+|gh[pousr]_[A-Za-z0-9_]+)/i', '[REDACTED]', $issueMessage) ?? '';
                            $moduleIssues[] = ($moduleLabels[$moduleName] ?? $moduleName) . ($issueId !== '' ? ' · ' . $issueId : '') . ': ' . $issueType . ($issueMessage !== '' ? ' — ' . $issueMessage : '');
                        }
                    }
                    $results[] = ($moduleLabels[$moduleName] ?? $moduleName) . ': ' . $downloadedCount . ' فایل دانلودشده، ' . $imported . ' مورد واردشده، ' . $ignored . ' تحویل نادیده‌گرفته‌شده، ' . $deferred . ' مورد معوق و ' . (int) ($returnedImportIssues['count'] ?? 0) . ' مرجوعی';
                } catch (Throwable $moduleError) {
                    $moduleErrorMessage = trim($moduleError->getMessage());
                    $moduleErrorMessage = preg_replace('/(?:github_pat_[A-Za-z0-9_]+|gh[pousr]_[A-Za-z0-9_]+)/i', '[REDACTED]', $moduleErrorMessage) ?? '';
                    $failedModules[] = $moduleName . ' (' . get_class($moduleError) . ')' . ($moduleErrorMessage !== '' ? ' — ' . substr($moduleErrorMessage, 0, 220) : '');
                    $results[] = ($moduleLabels[$moduleName] ?? $moduleName) . ': خطا';
                    error_log('Manual GitHub refresh failed for ' . $moduleName . ': ' . get_class($moduleError) . ' / ' . $moduleError->getMessage());
                }
            }
            try {
                $seoReportSync = cms_seo_report_pull_from_github();
                if (($seoReportSync['status'] ?? '') === 'imported') {
                    $results[] = 'گزارش مستقل سئو: گزارش جدید دریافت و در هسته سئو ذخیره شد.';
                    $hasSeoReportUpdate = true;
                } elseif (in_array(($seoReportSync['status'] ?? ''), ['not_found', 'local_newer'], true)) {
                    $localSeoReport = cms_seo_report_get_safe();
                    if (!empty($localSeoReport['available'])) {
                        $seoReportPublish = cms_seo_report_publish_to_github();
                        $hasSeoReportUpdate = in_array(($seoReportPublish['status'] ?? ''), ['published', 'already_current'], true);
                        $results[] = ($seoReportPublish['status'] ?? '') === 'published'
                            ? 'گزارش مستقل سئو: نسخه لوکال در GitHub ثبت شد.'
                            : 'گزارش مستقل سئو: نسخه لوکال جدیدتر است و برای همگام‌سازی نگهداری شد.';
                    } else {
                        $results[] = 'گزارش مستقل سئو: هنوز گزارشی در GitHub یا این نصب ثبت نشده است.';
                        $hasSeoReportUpdate = false;
                    }
                } else {
                    $results[] = 'گزارش مستقل سئو: آخرین نسخه از قبل ثبت شده است.';
                    $hasSeoReportUpdate = false;
                }
            } catch (Throwable $seoReportSyncError) {
                $failedModules[] = 'گزارش مستقل سئو (' . get_class($seoReportSyncError) . ')';
                $results[] = 'گزارش مستقل سئو: همگام‌سازی ناموفق';
                error_log('Core SEO report GitHub refresh failed: ' . get_class($seoReportSyncError));
                $hasSeoReportUpdate = false;
            }
            $hasReceiveUpdates = $totalImported > 0 || !empty($hasSeoReportUpdate);
            try {
                require_once dirname(__DIR__) . '/app/order_chatgpt_automation.php';
                $autoEventResult = cms_order_chatgpt_process_auto_events(cms_auth_db(), 50, true);
                $results[] = 'صف خودکار محتوا: ' . (int) ($autoEventResult['processed'] ?? 0)
                    . ' رویداد پردازش شد، ' . (int) ($autoEventResult['waiting'] ?? 0)
                    . ' مورد در انتظار و ' . (int) ($autoEventResult['failed'] ?? 0) . ' خطا.';
                if (!empty($autoEventResult['seo_order_reconciliation']['error'])) {
                    $failedModules[] = 'پاک‌سازی سفارش‌های سئوی برگه‌ها';
                }
                $hasReceiveUpdates = $hasReceiveUpdates
                    || (int) ($autoEventResult['processed'] ?? 0) > 0
                    || !empty($autoEventResult['seo_order_reconciliation']['superseded']);
                $ajaxExtra['has_updates'] = $hasReceiveUpdates;
            } catch (Throwable $autoEventError) {
                $failedModules[] = 'صف خودکار محتوا (' . get_class($autoEventError) . ')';
                $results[] = 'صف خودکار محتوا: پردازش ناموفق';
                error_log('Manual GitHub refresh could not process local content automation events: ' . get_class($autoEventError));
            }
            cms_security_audit_log('github_all_orders_refreshed', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            $notice = 'دریافت سفارش‌ها انجام شد. ' . $totalDownloaded . ' فایل دانلود و ' . $totalImported . ' مورد وارد شد؛ ' . $totalIgnored . ' مورد نادیده‌گرفته‌شده، ' . $totalDeferred . ' مورد معوق و ' . $totalReturned . ' مرجوعی ثبت شد. ' . implode('؛ ', $results);
            $partialProblems = array_slice(array_merge($failedModules, $moduleIssues), 0, 8);
            // Re-listed or re-downloaded files may already be known locally; only a newly imported order counts as a receive update.
            $hasReceiveFailures = $partialProblems !== [];
            $ajaxExtra = ['has_updates' => $hasReceiveUpdates, 'has_failures' => $hasReceiveFailures];
            // The receive button remains available; an empty sync is reported without locking the next manual check.
            if ($partialProblems !== []) $error = 'بروزرسانی کامل نبود؛ موارد نیازمند بررسی: ' . implode(' | ', $partialProblems);
        } elseif ($action === 'save_execution_mode') {
            $mode = is_string($_POST['execution_mode'] ?? null) ? $_POST['execution_mode'] : 'manual';
            if (!in_array($mode, ['manual', 'openai'], true)) throw new InvalidArgumentException('روش اجرای سفارش معتبر نیست.');
            if ($mode === 'openai') {
                $ai = cms_openai_config_read();
                if (empty($ai['enabled']) || empty($ai['tested_at']) || cms_openai_api_key() === '') throw new InvalidArgumentException('برای فعال‌کردن حالت خودکار، ابتدا کلید OpenAI را در تنظیمات اصلی ذخیره، فعال و آزمایش کن.');
            }
            $githubConfig = cms_github_config_update(static function (array $current) use ($mode): array {
                $current['order_execution_mode'] = $mode;
                return $current;
            });
            $notice = $mode === 'openai' ? 'اجرای خودکار OpenAI فعال شد؛ GitHub و آرشیو سفارش‌ها همچنان فعال می‌مانند.' : 'حالت دستی فعال شد؛ سفارش‌ها برای انجام توسط ChatGPT در GitHub قرار می‌گیرند.';
            cms_security_audit_log('order_execution_mode_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'toggle_github_connection') {
            $connection = cms_github_connection_status();
            if (!empty($connection['connected'])) {
                cms_github_connection_disconnect();
                $notice = 'اتصال GitHub قطع شد؛ تنظیم مخزن برای اتصال بعدی باقی می‌ماند.';
                cms_security_audit_log('github_connection_removed', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } else {
                $token = $_POST['github_token'] ?? null;
                if (!is_string($token)) throw new InvalidArgumentException('توکن GitHub معتبر نیست.');
                $result = cms_github_connection_save($token);
                $notice = 'اتصال GitHub با موفقیت برقرار شد؛ حساب متصل: ' . $result['account'];
                cms_security_audit_log('github_connection_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            }
        } elseif ($action === 'save_github') {
            $token = $_POST['github_token'] ?? null;
            if (!is_string($token)) throw new InvalidArgumentException('توکن GitHub معتبر نیست.');
            $result = cms_github_connection_save($token);
            $notice = 'توکن حساب ' . $result['account'] . ' به‌صورت رمزنگاری‌شده ذخیره شد؛ برای تأیید دسترسی مخزن خصوصی و شاخه اصلی، «تست اتصال» را اجرا کنید.';
            cms_security_audit_log('github_connection_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'test_github') {
            $result = cms_github_connection_test();
            $notice = 'اتصال حساب، دسترسی نوشتن مخزن خصوصی و شاخه main با موفقیت تأیید شد؛ حساب متصل: ' . $result['login'];
            cms_security_audit_log('github_connection_tested', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'disconnect_github') {
            if (($_POST['confirm_disconnect'] ?? '') !== 'yes') throw new InvalidArgumentException('برای قطع اتصال، تأیید صریح لازم است.');
            cms_github_connection_disconnect();
            $notice = 'توکن مرکزی GitHub حذف شد. تنظیم مخزن برای اتصال بعدی باقی می‌ماند.';
            cms_security_audit_log('github_connection_removed', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } else {
            throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
        }
    } catch (InvalidArgumentException | RuntimeException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('CMS GitHub dashboard operation failed: ' . get_class($exception));
        $error = 'عملیات GitHub انجام نشد؛ گزارش خطای سرور را بررسی کنید.';
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['return_to_settings'] ?? '') === '1'
    && in_array(($action ?? ''), ['toggle_github_connection', 'save_github', 'test_github', 'disconnect_github'], true)) {
    if ($error !== '') $_SESSION['github_connection_error'] = $error;
    else $_SESSION['github_connection_notice'] = $notice !== '' ? $notice : 'اتصال GitHub به‌روزرسانی شد.';
    header('Location: '.CMS_BASE_PATH.'/admin/settings.php?tab=connections', true, 303);
    exit;
}
if ($isAjax) {
    // A dashboard refresh may successfully import some modules while another
    // optional module reports a recoverable failure. Keep the AJAX action
    // successful so the button does not show a false total-failure mark; retain
    // the module diagnostics in the status message and structured response.
    if (in_array(($action ?? ''), ['refresh_all_orders', 'refresh_multilingual_orders'], true) && $error !== '' && !empty($partialProblems) && $notice !== '') {
        cms_admin_json_response(true, $notice . ' ' . $error, 200, [
            'partial' => true,
            'module_errors' => array_values($partialProblems),
            'has_updates' => (bool) ($ajaxExtra['has_updates'] ?? false),
            'has_failures' => true,
        ]);
    }
    if ($error !== '') cms_admin_json_response(false, $error, 422);
    cms_admin_json_response(true, $notice !== '' ? $notice : 'عملیات انجام شد.', 200, $ajaxExtra);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && (isset($_GET['seo_orders_created']) || isset($_GET['seo_orders_failed']))) {
    $created = max(0, (int) ($_GET['seo_orders_created'] ?? 0));
    $failed = max(0, (int) ($_GET['seo_orders_failed'] ?? 0));
    $notice = $created . ' سفارش سئو در صف مرکزی ChatGPT ثبت شد.' . ($failed > 0 ? ' تعداد سفارش‌های ناموفق: ' . $failed . '.' : '');
}

$status = ['connected' => false, 'account' => '', 'updated_at' => '', 'last_checked_at' => '', 'api_retry_after' => 0, 'api_last_failure_at' => '', 'api_last_failure_reason' => ''];
try {
    $status = cms_github_connection_status();
    $repositorySettings = cms_github_repository_settings();
    // Never decrypt or render the stored credential in the admin page.
    cms_order_chatgpt_storage_bootstrap();
    // Remote order synchronization is handled by the background worker, never during page rendering.
} catch (Throwable $exception) {
    error_log('CMS GitHub dashboard data unavailable: ' . get_class($exception));
    if ($error === '') $error = 'وضعیت اتصال یا سفارش‌ها قابل خواندن نیست؛ فضای خصوصی و تنظیمات GitHub را بررسی کنید.';
}

$orders = [];
try {
    // Optional modules may be removed; reconcile Content Studio slots only while its code exists.
    if (function_exists('content_studio_ensure_open_slots')) {
        content_studio_ensure_open_slots();
    }
    require_once dirname(__DIR__) . '/seo/order-chatgpt.php';
    try {
        cms_seo_reconcile_unsent_page_orders(cms_auth_db());
    } catch (Throwable $seoReconcileError) {
        error_log('SEO page-order reconciliation failed: ' . get_class($seoReconcileError));
    }
    $orders = cms_order_chatgpt_local_orders();
    // Superseded Content Studio duplicates stay in private storage for audit,
    // but are excluded from the active GitHub order list.
    $orders = array_values(array_filter($orders, static fn(array $order): bool =>
        !(in_array(($order['status'] ?? ''), ['superseded', 'completed', 'cancelled', 'rejected'], true)
            || (in_array(($order['module'] ?? ''), ['content_studio', 'google_reports'], true) && ($order['status'] ?? '') === 'delivery_received')
            || ($order['queue_status'] ?? '') === 'completed')
    ));
} catch (Throwable $exception) {
    error_log('CMS ChatGPT order list unavailable: ' . get_class($exception) . ' / ' . $exception->getMessage());
    $error = $error !== '' ? $error : 'فهرست سفارش‌ها قابل خواندن نیست.';
}
$labels = [
    'queued' => 'ارسال نشده',
    'pending' => 'ارسال شده',
    'processing' => 'در حال انجام',
    'needs_revision' => 'نیازمند اصلاح',
    'delivery_received' => 'تحویل دریافت شد؛ در حال اعتبارسنجی',
    'completed' => 'تکمیل‌شده',
    'failed' => 'دارای خطا',
    'send_failed' => 'ارسال ناموفق',
    'returned' => 'مرجوعی',
];
$moduleLabels = [
    'google_reports' => 'گزارش و تحلیل گوگل',
    'multilingual' => 'ترجمه محتوا',
    'seo' => 'سئو',
    'content_studio' => 'استودیو محتوا و مقالات',
    'languages' => 'مدیریت زبان‌ها',
    'articles' => 'مقالات',
];
// Valid package folders are the module availability switch; legacy state is not.
$modulePackages = [];
foreach (cms_modules_catalog() as $modulePackage) {
    $packageSlug = $modulePackage['manifest']['slug'] ?? '';
    if (is_string($packageSlug) && $packageSlug !== '' && ($modulePackage['status'] ?? '') !== 'invalid') {
        $modulePackages[$packageSlug] = true;
    }
}
$moduleDefinitions = [
    'content_studio' => ['label' => 'تولید مقاله', 'always' => false],
    'seo' => ['label' => 'سئو', 'always' => true],
    'multilingual' => ['label' => 'ترجمه محتوا', 'always' => false],
    'google_reports' => ['label' => 'گزارش گوگل', 'always' => false],
];
$moduleCounts = [];
foreach ($moduleDefinitions as $module => $definition) {
    $packageSlug = (string) ($definition['package'] ?? $module);
    $hasReturnedRecords = cms_order_chatgpt_list_returned_deliveries($module) !== [];
    $hasRejectedOrders = count(array_filter($orders, static fn(array $order): bool => ($order['module'] ?? '') === $module
        && in_array(($order['status'] ?? ''), ['returned', 'needs_revision'], true))) > 0;
    if (!$definition['always'] && !isset($modulePackages[$packageSlug]) && !$hasReturnedRecords && !$hasRejectedOrders) continue;
    $moduleCounts[$module] = ['label' => $definition['label'], 'unsent' => 0, 'sent' => 0, 'returned' => 0];
}
foreach ($orders as $order) {
    $module = (string) ($order['module'] ?? '');
    $countModule = $module;
    if (!isset($moduleCounts[$countModule])) continue;
    $units = $module === 'content_studio' ? max(1, (int) ($order['quantity'] ?? 1)) : 1;
    $orderStatus = (string) ($order['status'] ?? 'pending');
    if (in_array($orderStatus, ['returned', 'needs_revision'], true)) {
        $moduleCounts[$countModule]['returned'] += $units;
        continue;
    }
    if (in_array($orderStatus, ['completed', 'superseded', 'cancelled', 'rejected'], true)
        || ($order['queue_status'] ?? '') === 'completed'
        || (in_array($module, ['content_studio', 'google_reports'], true) && $orderStatus === 'delivery_received')) continue;
    $hasPublishableOutbox = !empty($order['local_outbox'])
        && in_array($orderStatus, ['queued', 'send_failed'], true);
    $hasLegacyRetryPath = $orderStatus === 'send_failed'
        && empty($order['local_outbox'])
        && in_array($module, ['google_reports', 'content_studio'], true);
    if ($hasPublishableOutbox || $hasLegacyRetryPath) {
        // The summary must use the same eligibility rules as the send button.
        $moduleCounts[$countModule]['unsent'] += $units;
    } elseif (cms_order_chatgpt_commit_is_valid($order['github_commit'] ?? null)) {
        $moduleCounts[$countModule]['sent'] += $units;
    }
}
function cms_github_order_readable_datetime(mixed $value): string {
    if(!is_string($value)||trim($value)==='')return '';
    try{
        $date=(new DateTimeImmutable($value,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tehran'));
        [$year,$month,$day]=cms_content_admin_gregorian_to_jalali((int)$date->format('Y'),(int)$date->format('n'),(int)$date->format('j'));
        $months=[1=>'فروردین',2=>'اردیبهشت',3=>'خرداد',4=>'تیر',5=>'مرداد',6=>'شهریور',7=>'مهر',8=>'آبان',9=>'آذر',10=>'دی',11=>'بهمن',12=>'اسفند'];
        $formatted=sprintf('%d %s %d ساعت %s',$day,$months[$month]??'', $year,$date->format('H:i'));
        return strtr($formatted,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    }catch(Throwable){return '';}
}
$publishableOrderCount = count(array_filter($orders, static fn(array $order): bool =>
    !empty($order['local_outbox'])
    && in_array(($order['status'] ?? ''), ['queued', 'send_failed'], true)
));
$legacyRetryableCount = count(array_filter($orders, static fn(array $order): bool =>
    ($order['status'] ?? '') === 'send_failed'
    && empty($order['local_outbox'])
    && in_array(($order['module'] ?? ''), ['google_reports', 'content_studio'], true)
));
$canPublishOrders = ($publishableOrderCount + $legacyRetryableCount) > 0;
$canPublishMultilingualOrders = count(array_filter($orders, static fn(array $order): bool =>
    ($order['module'] ?? '') === 'multilingual'
    && !empty($order['local_outbox'])
    && in_array(($order['status'] ?? ''), ['queued', 'send_failed'], true)
)) > 0;
$canPublishOtherOrders = count(array_filter($orders, static fn(array $order): bool =>
    ($order['module'] ?? '') !== 'multilingual'
    && !empty($order['local_outbox'])
    && in_array(($order['status'] ?? ''), ['queued', 'send_failed'], true)
)) + $legacyRetryableCount > 0;
$csrf = cms_csrf_token();
$postedAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$activeTab = in_array($postedAction, ['save_github', 'test_github', 'disconnect_github', 'save_execution_mode'], true)
    ? 'settings'
    : (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? 'orders' : (($_GET['tab'] ?? 'orders') === 'settings' ? 'settings' : 'orders'));
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>گیت‌هاب</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=5-20261223')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js?v=3-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/settings-save.js?v=2-20261223')) ?>" defer></script>
<style>
.github-page{width:100%;max-width:none;margin:0}
.github-head{display:flex;align-items:flex-end;justify-content:space-between;gap:20px;margin:0 0 22px}
.github-head h1{margin:0}.github-head p{margin:8px 0 0;color:var(--muted,#687386)}
.github-tabs{display:flex;gap:7px;margin:0 0 20px;padding:6px;border:1px solid #e1e9ec;border-radius:12px;background:#edf3f4}
.github-tabs a{display:inline-flex;align-items:center;justify-content:center;min-width:118px;min-height:42px;padding:8px 18px;border:1px solid transparent;border-radius:8px;color:#60737d;font-size:13px;font-weight:600;text-decoration:none;transition:background .16s ease,color .16s ease,border-color .16s ease}
.github-tabs a:hover{color:#245b62;background:#fff}
.github-tabs a.active{border-color:#dce8e7;background:#fff;color:#205d5b;box-shadow:0 2px 7px rgba(27,65,75,.06)}
.github-tab-panel{min-width:0}
.github-settings-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}
.github-card{min-width:0;padding:24px;border:1px solid #e1e9ec;border-radius:14px;background:#fff}
.github-card h2{margin:0 0 16px;color:#203e4a;font-size:16px}
.github-card-wide{width:100%}
.github-order-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:8px}
.github-order-title{display:flex;align-items:center;gap:12px;min-width:0}
.github-order-heading h2{margin:0}
.github-order-heading>.github-actions{margin-top:0;justify-content:flex-end}
.github-retry-form{margin:0}
.github-retry-button{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:38px;padding:8px 14px;border:1px solid #cbdde8;border-radius:8px;background:#f1f7fc;color:#285d83;font:inherit;font-size:12px;font-weight:700;cursor:pointer;transition:background .15s ease,border-color .15s ease,color .15s ease}
.github-action-refresh .github-retry-button{
  border-color:#fdf3e5;
  background:#fdf3e5;
  color:#a95a0a;
}
.github-action-refresh .github-retry-button:hover:not(:disabled){
  border-color:#fdf3e5;
  background:#fdf3e5;
  color:#a95a0a;
  opacity:.9;
}
.github-action-publish .github-retry-button{border-color:#bfe3d6;background:#edf9f4;color:#217455}
 .github-action-publish .github-retry-button:hover:not(:disabled){border-color:#e0e4e7;background:#f4f5f6!important}
.github-action-retry .github-retry-button{border-color:#f0d7a8;background:#fff8e9;color:#92600c}
.github-action-retry .github-retry-button:hover:not(:disabled){border-color:#e0e4e7;background:#f4f5f6!important}
.github-retry-button:disabled{border-color:#e3e8ec;background:#f4f6f8;color:#a0a9b1;cursor:not-allowed;opacity:1}
.github-retry-button:disabled:hover{
  border-color:#e3e8ec;
  background:#f4f6f8;
  color:#a0a9b1;
  cursor:not-allowed;
  opacity:1;
}
.github-status.github-execution-mode{flex:0 0 auto;padding:0;border:0;border-radius:0;background:transparent;color:#18834b;font-size:12px;font-weight:700}.github-execution-mode::before{content:'|';display:inline-block;margin-inline:0 9px;color:#8a9891;font-weight:400}

.github-fields{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.github-fields label{display:grid;gap:7px}
.github-fields .field-wide{grid-column:1/-1}
.github-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:15px}
.github-actions label{display:flex;align-items:center;gap:8px}
.github-status{display:inline-flex;align-items:center;gap:7px;padding:7px 12px;border-radius:20px;background:#eaf7ef;color:#16743a;font-size:12px}
.github-status.off{background:#fff1f0;color:#a52a22}
.github-module-summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin:18px 0 22px}
.github-module-summary>span{display:grid;grid-template-columns:1fr 1fr;gap:10px;padding:16px;border:1px solid #e3eaec;border-radius:12px;background:#fbfdfd;color:#21434e}
.github-module-summary>span>strong{grid-column:1/-1;display:flex;align-items:center;justify-content:space-between;gap:10px;margin:0 0 4px;color:#21434e;font-size:14px;font-weight:700}
.github-module-summary-card>strong>span{min-width:0}
.github-chatgpt-prompt{display:inline-grid;place-items:center;flex:0 0 30px;width:30px;height:30px;padding:0;border:1px solid #dce8e7;border-radius:8px;background:#fff;color:#245f5b;text-decoration:none;cursor:pointer;transition:background .15s ease,border-color .15s ease,color .15s ease}
.github-chatgpt-prompt:hover{border-color:#b9d8d2;background:#edf7f5}
.github-chatgpt-prompt-wrap{position:relative;display:inline-flex;flex:0 0 auto;width:auto;height:30px;align-items:center;gap:8px;direction:ltr;vertical-align:middle}
.github-chatgpt-prompt:disabled{opacity:.65;cursor:wait}
.github-chatgpt-prompt svg{width:17px;height:17px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round;direction:ltr}
.github-chatgpt-prompt.is-done{border-color:#bfe3d6;background:#edf9f4;color:#217455}
.github-chatgpt-prompt.is-error{border-color:#f0c5c2;background:#fff2f1;color:#b42318}
.github-chatgpt-prompt-feedback.is-error{color:#b42318}
.github-chatgpt-prompt-feedback{position:static;align-items:center;gap:5px;white-space:nowrap;color:#217455;font-size:11px;font-weight:700;opacity:0;transform:translateX(4px);transition:opacity .18s ease,transform .18s ease;pointer-events:none}
.github-chatgpt-prompt-feedback[hidden]{display:none!important}
.github-chatgpt-prompt-feedback.is-visible{display:inline-flex;opacity:1;transform:translateX(0)}

.github-chatgpt-prompt-feedback svg{width:14px;height:14px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.github-module-summary>span>span{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:10px;border-radius:8px;font-size:11px;font-weight:600}
.github-module-summary>span>span:nth-child(2){background:#f1f2f3;color:#555b62}
.github-module-summary>span>span:nth-child(3){background:#eaf7ee;color:#18713a}
@media(max-width:520px){.github-module-summary{grid-template-columns:1fr}}
.github-order{display:grid;grid-template-columns:38px minmax(0,1fr) auto;gap:14px;align-items:center;padding:16px 4px;border-top:1px solid #edf1f2;color:inherit;transition:background .15s ease,padding .15s ease}
.github-order:hover{padding-inline:10px;background:#f8fbfb}
.github-order-icon{width:36px;height:36px;display:grid;place-items:center;border-radius:10px;background:#edf5f4;color:#34716c;font-size:17px}
.github-order-copy{display:grid;gap:6px;min-width:0}
.github-order strong{display:block;direction:ltr;text-align:right;overflow-wrap:anywhere;color:#2c414b;font-size:13px}
.github-order small{display:block;color:#7a8990;font-size:11px;line-height:1.8}
.github-returned-count{color:#b45309!important;font-weight:800}.github-order-state.returned{background:#fff0e5;color:#b45309;border:1px solid #f4c89e}
.github-order-state{padding:5px 8px;border-radius:6px;background:#f0f5f5;color:#60777b;font-size:10px;white-space:nowrap}
.github-order-state.completed{background:#eaf7ee;color:#176b37}
.github-order-side{display:flex;align-items:center;justify-content:flex-end;gap:8px;white-space:nowrap}
.github-order-view{display:inline-flex;align-items:center;justify-content:center;min-height:30px;padding:5px 10px;border:1px solid #dce8e7;border-radius:7px;background:#fff;color:#245f5b;text-decoration:none;font-size:10px;font-weight:700;transition:background .15s ease,border-color .15s ease}
.github-order-view:hover{background:#edf7f5;border-color:#b9d8d2}
.github-delete-order-form{display:inline-flex;margin:0}
.github-delete-order{width:32px;height:30px;display:inline-grid;place-items:center;border:1px solid #f0d7d4;border-radius:7px;background:#fff;color:#a52a22;cursor:pointer}
.github-delete-order:hover{background:#fff0ee;border-color:#e8b8b2}
.github-delete-order svg{width:16px;height:16px;fill:none;stroke:currentColor;stroke-width:1.7;stroke-linecap:round;stroke-linejoin:round}
.github-order-state.pending{background:#fff3e5;color:#a95a0a}
.github-order-state.queued{background:#edf4ff;color:#2457a6}.github-order-state.unsent{background:#f1f2f3;color:#555b62}
.github-order-state.failed{background:#fff0ee;color:#a52a22}
.github-order-state.processing{background:#edf4ff;color:#2457a6}
.github-order-state.pending{background:#eaf7ee;color:#18713a}
.github-order-state.failed,.github-order-state.needs_revision{background:#fff0ee;color:#a52a22}
.github-order-state.completed{background:#eaf7ee;color:#176b37}
.github-order-state.processing{background:#edf4ff;color:#2457a6}
.github-order-state.failed,.github-order-state.needs_revision{background:#fff0ee;color:#a52a22}
.github-empty{padding:28px;text-align:center;color:#71818a}
.github-notice{margin:12px 0;padding:12px 15px;border:1px solid #dcebe1;border-radius:9px;background:#eef8f1;color:#28633c;font-size:12px}
.github-notice.error{border-color:#f1d9d6;background:#fff0ee;color:#a52a22}
.github-card .hint{color:#71818a;font-size:11px;line-height:1.9}
.github-card code{padding:2px 6px;border-radius:5px;background:#f0f4f5;direction:ltr}
.github-order details{margin-top:8px;font-size:12px}
.github-order details summary{cursor:pointer;color:#71818a}
.github-order details p{overflow-wrap:anywhere}
.github-settings-grid .github-card{height:100%}
.github-settings-grid .github-card form+form{margin-top:14px}
@media(max-width:800px){.github-settings-grid{grid-template-columns:1fr}}
@media(max-width:650px){.github-head{align-items:flex-start;flex-direction:column}.github-tabs{display:grid;grid-template-columns:1fr 1fr}.github-tabs a{min-width:0;padding:8px}.github-fields{grid-template-columns:1fr}.github-fields .field-wide{grid-column:auto}.github-card{padding:18px}.github-order{grid-template-columns:34px minmax(0,1fr);gap:10px}.github-order-side{grid-column:2;justify-self:start;flex-wrap:wrap}.github-order-state{grid-column:auto;justify-self:start}}
</style>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'github'; $adminTitle = 'گیت‌هاب'; require __DIR__ . '/layout-start.php'; ?>
<main class="github-page">
<?php if ($error !== ''): ?><p class="github-notice error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="github-notice" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
<p class="github-notice" data-github-ajax-status role="status" aria-live="polite" hidden></p>
<nav class="github-tabs" aria-label="بخش‌های گیت‌هاب">
<a href="?tab=orders" class="<?= $activeTab === 'orders' ? 'active' : '' ?>"<?= $activeTab === 'orders' ? ' aria-current="page"' : '' ?>>سفارش‌ها</a>
<a href="?tab=settings" class="<?= $activeTab === 'settings' ? 'active' : '' ?>"<?= $activeTab === 'settings' ? ' aria-current="page"' : '' ?>>تنظیمات</a>
</nav>
<?php if ($activeTab === 'orders'): ?>
<section class="github-tab-panel">
<section class="github-card github-card-wide">
<div class="github-order-heading"><div class="github-order-title"><h2>سفارش‌ها</h2><span class="github-status github-execution-mode"><?= ($githubConfig['order_execution_mode'] ?? 'manual') === 'openai' ? 'روش خودکار' : 'روش دستی' ?></span></div><div class="github-actions"><form method="post" class="github-retry-form github-action-refresh"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="refresh_multilingual_orders"><button type="submit" class="github-retry-button">دریافت سفارش‌های ترجمه</button></form><form method="post" class="github-retry-form github-action-refresh"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="refresh_all_orders"><button type="submit" class="github-retry-button">دریافت سایر سفارش‌ها</button></form><form method="post" class="github-retry-form github-action-publish"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="publish_multilingual_orders"><button type="submit" class="github-retry-button"<?= $canPublishMultilingualOrders ? ' data-has-publishable="1"' : ' disabled' ?>>ارسال سفارش‌های ترجمه</button></form><form method="post" class="github-retry-form github-action-publish"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="publish_queued_orders"><input type="hidden" name="prepare_shared_indexes" value="1"><button type="submit" class="github-retry-button"<?= $canPublishOtherOrders ? ' data-has-publishable="1"' : ' disabled' ?>>ارسال سایر سفارش‌ها</button></form></div></div>

<?php if (count($moduleCounts) > 0): ?>
<div class="github-module-summary" aria-label="خلاصه سفارش‌ها بر اساس ماژول">
<?php foreach ($moduleCounts as $moduleSlug => $moduleCount): ?>
<?php
$promptOrders = [];
$revisionPromptOrders = [];
$promptActualModule = $moduleSlug;
$localPromptOrdersById = [];
foreach (cms_order_chatgpt_local_orders($promptActualModule) as $localPromptOrder) {
    $localPromptId = (string) ($localPromptOrder['order_id'] ?? '');
    if ($localPromptId !== '') $localPromptOrdersById[$localPromptId] = $localPromptOrder;
}
foreach ($orders as $promptOrder) {
    if (($promptOrder['module'] ?? '') !== $promptActualModule) continue;
    $promptStatus = (string) ($promptOrder['status'] ?? 'pending');
    if ($promptActualModule === 'multilingual' && $promptStatus === 'needs_revision') {
        $revisionPromptOrders[] = $promptOrder;
        continue;
    }
    if ($promptStatus === 'returned' || in_array($promptStatus, ['completed', 'superseded', 'cancelled', 'rejected'], true)
        || ($promptOrder['queue_status'] ?? '') === 'completed'
        || (in_array($moduleSlug, ['content_studio', 'google_reports'], true) && $promptStatus === 'delivery_received')) continue;
    $promptOrderId = (string) ($promptOrder['order_id'] ?? '');
    if ($promptOrderId === '') continue;
    $promptOrderPath = is_string($promptOrder['order_path'] ?? null) ? (string) $promptOrder['order_path'] : '';
    if (!str_starts_with($promptOrderPath, 'akampack/order-chatgpt/') && !str_starts_with($promptOrderPath, '.kaveh/')) {
        $promptOrderPath = cms_order_chatgpt_remote_directory($promptActualModule, 'orders') . '/' . $promptOrderId . '.json';
    }
    $promptSlotFilename = $promptOrder['remote_order_filename'] ?? null;
    $promptRequestId = is_string($promptOrder['request_id'] ?? null) ? $promptOrder['request_id'] : null;
    $promptSlotPrefix = cms_order_chatgpt_readable_order_prefix($promptActualModule, $promptRequestId);
    $promptSlotPattern = in_array($moduleSlug, ['content_studio', 'google_reports'], true) ? '[1-5]' : '[1-9][0-9]{0,8}';
    if (is_string($promptSlotFilename) && preg_match('/\\A' . preg_quote($promptSlotPrefix, '/') . '-' . $promptSlotPattern . '\\.json\\z/D', $promptSlotFilename) === 1) {
        $promptOrderPath = cms_order_chatgpt_remote_directory($promptActualModule, 'orders') . '/' . $promptSlotFilename;
    }
    $promptOrders[] = [
        'id' => $promptOrderId,
        'request_id' => is_string($promptOrder['request_id'] ?? null) ? $promptOrder['request_id'] : '',
        'internal_order_id' => is_string($promptOrder['internal_order_id'] ?? null) ? $promptOrder['internal_order_id'] : $promptOrderId,
        'title' => (string) ($promptOrder['task_title'] ?? $promptOrder['title'] ?? $moduleCount['label']),
        'status' => $labels[$promptStatus] ?? $promptStatus,
        'status_note' => is_string($promptOrder['status_note'] ?? null) ? $promptOrder['status_note'] : (is_string($promptOrder['note'] ?? null) ? $promptOrder['note'] : ''),
        'send_error' => is_string($promptOrder['send_error'] ?? null) ? $promptOrder['send_error'] : '',
        'return_reason' => is_string($promptOrder['return_reason'] ?? null) ? $promptOrder['return_reason'] : '',
        'return_error_type' => is_string($promptOrder['return_error_type'] ?? null) ? $promptOrder['return_error_type'] : '',
        'path' => $promptOrderPath,
        'status_path' => is_string($promptOrder['status_path'] ?? null) ? (string) $promptOrder['status_path'] : '',
        'delivery_path' => is_string($promptOrder['expected_delivery_path'] ?? null) ? (string) $promptOrder['expected_delivery_path'] : '',
    ];
}
$returnedPromptRecords = cms_order_chatgpt_list_returned_deliveries($promptActualModule);
$promptSensitiveRedactor = static function (mixed $value) use (&$promptSensitiveRedactor): mixed {
    if (!is_array($value)) return $value;
    $safe = [];
    foreach ($value as $key => $item) {
        if (is_string($key) && preg_match('/(?:token|secret|password|authorization|credential|private[_-]?key|api[_-]?key)/i', $key) === 1) {
            $safe[$key] = '[REDACTED]';
        } else {
            $safe[$key] = $promptSensitiveRedactor($item);
        }
    }
    return $safe;
};
$promptJson = static function (mixed $value) use ($promptSensitiveRedactor): string {
    try {
        return json_encode($promptSensitiveRedactor($value), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        return '[JSON details could not be encoded safely]';
    }
};
$moduleSourcePath = $promptActualModule === 'seo' ? 'akampack/seo/' : 'akampack/modules/' . $promptActualModule . '/';
$promptLines = [
    '# دستورکار انجام سفارش‌های Kaveh CMS',
    '',
    'مخزن: akampackwp-ops/site',
    'شاخه: main',
    'ماژول: ' . $moduleCount['label'] . ' (' . $promptActualModule . ')',
    'مسیر کد ماژول برای بررسی: ' . $moduleSourcePath,
    '',
    '## روش استفاده و هدف این دستورکار',
    'این متن از پنل نصب محلی تولید شده و باید به‌تنهایی برای بررسی تمام سفارش‌های همین ماژول کافی باشد. تمام خطاها، علت‌های مرجوعی، وضعیت‌ها و اطلاعات سفارش‌های جایگزین درج‌شده در ادامه را بررسی کن؛ از کاربر نخواه دوباره شناسه، متن خطا یا فایل سفارش را دستی پیدا و ارسال کند.',
    'برای سفارش‌های جایگزین، ابتدا JSON کامل پیوست‌شده در همین دستورکار را بخوان. اگر سفارش قبلاً در GitHub نیز منتشر شده، نسخه GitHub و status_path را دوباره بخوان و تطبیق بده. اگر سفارش محلی هنوز ارسال نشده، از همین JSON پیوست‌شده استفاده کن و آن را به‌عنوان سفارش تازه و مستقل پردازش کن؛ هرگز فرض نکن فایل آن از قبل در GitHub موجود است.',
    'هیچ سفارش مرجوعی یا نیازمند اصلاح را دوباره در مسیر تحویل قبلی بازنویسی نکن. خطای هر سفارش را مستقل تحلیل کن و فقط سفارش جایگزین معتبر را پردازش کن.',
    '',
    '## سفارش‌های فعال این ماژول',
];
foreach ($promptOrders as $promptOrder) {
    $promptLines[] = '- نام سفارش: ' . $promptOrder['title'];
    if ($promptOrder['request_id'] !== '') $promptLines[] = '  شناسه درخواست: ' . $promptOrder['request_id'];
    $promptLines[] = '  شناسه داخلی: ' . $promptOrder['internal_order_id'];
    $promptLines[] = '  وضعیت: ' . $promptOrder['status'];
    if (!empty($promptOrder['status_note'])) $promptLines[] = '  جزئیات وضعیت/خطا: ' . (string) $promptOrder['status_note'];
    if (!empty($promptOrder['send_error'])) $promptLines[] = '  خطای ارسال: ' . (string) $promptOrder['send_error'];
    if (!empty($promptOrder['return_reason'])) $promptLines[] = '  علت مرجوعی ثبت‌شده: ' . (string) $promptOrder['return_reason'];
    if (!empty($promptOrder['return_error_type'])) $promptLines[] = '  نوع خطای مرجوعی: ' . (string) $promptOrder['return_error_type'];
    $promptLines[] = '  مسیر کامل فایل سفارش در مخزن: ' . $promptOrder['path'];
    if ($promptOrder['status_path'] !== '') $promptLines[] = '  مسیر کامل فایل وضعیت در مخزن: ' . $promptOrder['status_path'];
    if ($promptOrder['delivery_path'] !== '') $promptLines[] = '  مسیر کامل فایل تحویل در مخزن: ' . $promptOrder['delivery_path'];
}
if ($promptOrders === []) $promptLines[] = 'در حال حاضر سفارش فعالی برای این ماژول در فهرست محلی وجود ندارد.';
if ($moduleSlug === 'multilingual') {
    $promptLines[] = 'پیش از پردازش هر سفارش فعال، فایل status_path همان سفارش را مستقیماً از GitHub دوباره بخوان. وضعیت needs_revision به معنی رد تحویل و ورود به چرخه مرجوعی/اصلاح است؛ سفارش اصلی دیگر فعال نیست، تحویل تازه در مسیر قبلی نساز و فقط سفارش جایگزین با شناسه جدید را پردازش کن.';
}
if ($revisionPromptOrders !== []) {
    $promptLines[] = '';
    $promptLines[] = '## سفارش‌های ترجمه نیازمند مرجوعی و جایگزینی';
    $promptLines[] = 'این سفارش‌ها نباید دوباره ترجمه یا در مسیر تحویل قبلی بازنویسی شوند. ابتدا سفارش جایگزین را از صف محلی/فهرست سفارش‌ها پیدا کن؛ اگر هنوز ساخته نشده، چرخه بازسازی CMS باید آن را در اجرای دریافت ترجمه ایجاد کند.';
    foreach ($revisionPromptOrders as $revisionPromptOrder) {
        $revisionId = (string) ($revisionPromptOrder['order_id'] ?? '');
        $revisionLocal = $localPromptOrdersById[$revisionId] ?? [];
        $promptLines[] = '- سفارش نیازمند مرجوعی: ' . $revisionId;
        if (!empty($revisionPromptOrder['request_id'])) $promptLines[] = '  شناسه درخواست: ' . (string) $revisionPromptOrder['request_id'];
        if (!empty($revisionPromptOrder['status_path'])) $promptLines[] = '  مسیر وضعیت برای تأیید: ' . (string) $revisionPromptOrder['status_path'];
        if (!empty($revisionPromptOrder['expected_delivery_path'])) $promptLines[] = '  مسیر تحویل قبلی: ' . (string) $revisionPromptOrder['expected_delivery_path'];
        if (!empty($revisionLocal['revision_replacement_order_id'])) $promptLines[] = '  شناسه جایگزین ثبت‌شده: ' . (string) $revisionLocal['revision_replacement_order_id'];
        if (!empty($revisionPromptOrder['status_note'])) $promptLines[] = '  علت نیاز به اصلاح: ' . (string) $revisionPromptOrder['status_note'];
        foreach (['note', 'error', 'error_message', 'error_type', 'error_code', 'failure_context', 'failure_details', 'validation_errors', 'errors', 'issues', 'failed_segments', 'segment_errors'] as $detailKey) {
            if (!array_key_exists($detailKey, $revisionPromptOrder) || $revisionPromptOrder[$detailKey] === '' || $revisionPromptOrder[$detailKey] === null || $revisionPromptOrder[$detailKey] === []) continue;
            $promptLines[] = '  جزئیات ' . $detailKey . ': ' . (is_scalar($revisionPromptOrder[$detailKey])
                ? (string) $revisionPromptOrder[$detailKey]
                : $promptJson($revisionPromptOrder[$detailKey]));
        }
        $promptLines[] = '  اطلاعات خطای ثبت‌شده در سفارش محلی:';
        $promptLines[] = '  ' . $promptJson(array_intersect_key($revisionLocal, array_flip([
            'status', 'status_note', 'return_reason', 'return_error_type', 'send_error',
            'error', 'error_message', 'error_type', 'error_code', 'failure_context',
            'failure_details', 'validation_errors', 'errors', 'issues', 'failed_segments',
            'segment_errors', 'revision_replacement_order_id',
        ])));
    }
}
if ($returnedPromptRecords !== []) {
    $promptLines[] = '';
    $promptLines[] = 'پوشه مرجوعی در GitHub: ' . cms_order_chatgpt_remote_directory($promptActualModule, 'deliveries') . '/returned/';
    $promptLines[] = '## پوشه مرجوعی و تحویل‌های نیازمند اصلاح';
    $promptLines[] = $moduleSlug === 'multilingual'
        ? 'در ماژول ترجمه، سفارش مرجوعی immutable است و هرگز نباید فایل سفارش یا expected_delivery_path قبلی آن را اصلاح/بازنویسی کنی. تحویل ردشده فقط برای ممیزی در returned/ نگهداری می‌شود؛ CMS پس از ساخت موفق سفارش جایگزین، سفارش قبلی را returned می‌کند. فقط سفارش جایگزین با شناسه و مسیر تازه قابل پردازش است.'
        : 'این موارد به‌دلیل خطای دائمی یا ناسازگاری در دریافت/اعتبارسنجی به چرخه مرجوعی منتقل شده‌اند. علت و مسیر منبع هر مورد را بررسی کن و فقط همان فایل مربوط را اصلاح کن؛ هیچ شناسه، مسیر، source hash یا فیلد ساختاری سفارش اصلی را تغییر نده.';
    foreach ($returnedPromptRecords as $returnedRecord) {
        $returnedOrderId = (string) ($returnedRecord['order_id'] ?? '');
        $returnedLocalOrder = $localPromptOrdersById[$returnedOrderId] ?? [];
        $replacementOrderId = (string) ($returnedLocalOrder['revision_replacement_order_id'] ?? '');
        $promptLines[] = '- سفارش مرجوعی: ' . $returnedOrderId;
        if (!empty($returnedRecord['orphan'])) {
            $promptLines[] = '  نوع مرجوعی: فایل ناشناس یا بدون اتصال قطعی به سفارش محلی.';
            $promptLines[] = '  دستور اصلاح: شناسه سفارش یا مسیر مقصد نساز و هیچ سفارش دیگری را بازنویسی نکن. فقط فایل دقیق مسیر منبع را بررسی کن؛ اگر اتصال آن به سفارش اصلی قابل اثبات نیست، علت و راه بازیابی را گزارش بده و هیچ فایل دیگری را تغییر نده.';
        } elseif ($moduleSlug === 'multilingual') {
            $promptLines[] = '  دستور: این سفارش فقط سابقه مرجوعی است؛ آن را ترجمه یا در مسیر قبلی بازنویسی نکن. سفارش جایگزین را با شناسه مستقل پردازش کن.';
            if ($replacementOrderId !== '') {
                $promptLines[] = '  شناسه سفارش جایگزین: ' . $replacementOrderId;
                $replacementLocalOrder = $localPromptOrdersById[$replacementOrderId] ?? [];
                if ($replacementLocalOrder !== []) {
                    $promptLines[] = '  شناسه نمایشی سفارش جایگزین: ' . (string) ($replacementLocalOrder['request_id'] ?? 'ثبت نشده');
                    $promptLines[] = '  وضعیت سفارش جایگزین: ' . (string) ($replacementLocalOrder['status'] ?? 'نامشخص');
                    foreach (['order_path', 'status_path', 'expected_delivery_path', 'send_error', 'status_note'] as $replacementField) {
                        if (!empty($replacementLocalOrder[$replacementField])) {
                            $promptLines[] = '  ' . $replacementField . ' سفارش جایگزین: ' . (string) $replacementLocalOrder[$replacementField];
                        }
                    }
                    $replacementStatus = (string) ($replacementLocalOrder['status'] ?? '');
                    $replacementIsRemote = !empty($replacementLocalOrder['github_commit'])
                        || in_array($replacementStatus, ['sent', 'processing', 'completed', 'delivery_received'], true);
                    if ($replacementIsRemote) {
                        $promptLines[] = '  سفارش جایگزین در GitHub منتشر شده است؛ JSON کامل را فقط از order_path دقیق بالا دریافت کن و با status_path تطبیق بده. از درج دوباره bundle و segmentها در این دستورکار خودداری شده است.';
                    } else {
                        $promptLines[] = '  سفارش جایگزین هنوز در GitHub منتشر نشده است؛ چون فایل مرجع فقط در فضای محلی موجود است، JSON کامل آن در ادامه آمده است.';
                        $replacementJson = $promptJson($replacementLocalOrder);
                        if (strlen($replacementJson) <= 720000) {
                            $promptLines[] = '[BEGIN ORDER JSON]';
                            $promptLines[] = $replacementJson;
                            $promptLines[] = '[END ORDER JSON]';
                        } else {
                            $promptLines[] = '  JSON سفارش محلی از حد مجاز متن دستورکار بزرگ‌تر است؛ ابتدا آن را از مسیر امن محلی در دسترس پردازشگر قرار بده و تا دریافت کامل آن ترجمه را شروع نکن.';
                        }
                    }
                } else {
                    $promptLines[] = '  فایل کامل سفارش جایگزین در فضای خصوصی محلی پیدا نشد؛ فقط با شناسه و مسیر بالا آن را از منبع معتبر بررسی کن و محتوای آن را حدس نزن.';
                }
            } else {
                $promptLines[] = '  سفارش جایگزین هنوز در اطلاعات محلی ثبت نشده؛ سفارش جدید نساز و موضوع را برای اجرای بازسازی CMS گزارش کن.';
            }
        } else {
            $promptLines[] = '  دستور اصلاح: فایل تحویل آرشیوشده را اصلاح کن و نسخه معتبر را فقط در expected_delivery_path اصلی همین سفارش ثبت کن.';
        }
        if (!empty($returnedRecord['request_id'])) $promptLines[] = '  شناسه درخواست: ' . (string) $returnedRecord['request_id'];
        if (!empty($returnedRecord['error_type'])) $promptLines[] = '  نوع دقیق خطا: ' . (string) $returnedRecord['error_type'];
        if (!empty($returnedRecord['returned_at'])) $promptLines[] = '  زمان مرجوعی: ' . (string) $returnedRecord['returned_at'];
        if (!empty($returnedRecord['delivery_sha256'])) $promptLines[] = '  SHA-256 تحویل معیوب: ' . (string) $returnedRecord['delivery_sha256'];
        $promptLines[] = '  فایل تحویل هنگام مرجوعی قابل خواندن بود: ' . (!empty($returnedRecord['delivery_available']) ? 'بله' : 'خیر');
        if (!empty($returnedRecord['archive_error'])) $promptLines[] = '  خطای آرشیو: ' . (string) $returnedRecord['archive_error'];
        $promptLines[] = '  گزارش کامل مرجوعی و payload تحویل عمداً در پرامت کپی نمی‌شود؛ برای بررسی جزئیات، فایل علت مرجوعی و مسیر تحویل آرشیوشده/منبع را مستقیماً از GitHub بخوان.';
        if (!empty($returnedRecord['reason_file'])) $promptLines[] = '  فایل محلی گزارش مرجوعی: ' . (string) $returnedRecord['reason_file'];
        if (!empty($returnedRecord['order_path'])) $promptLines[] = '  مسیر سفارش اصلی: ' . (string) $returnedRecord['order_path'];
        if (!empty($returnedRecord['status_path'])) $promptLines[] = '  مسیر وضعیت سفارش: ' . (string) $returnedRecord['status_path'];
        $promptLines[] = '  علت مرجوعی: ' . (string) ($returnedRecord['reason'] ?? 'علت در فایل مرجوعی ثبت نشده است.');
        $originalSourcePath = is_string($returnedRecord['source_path'] ?? null) && $returnedRecord['source_path'] !== ''
            ? $returnedRecord['source_path'] : (string) ($returnedRecord['source_delivery_path'] ?? '');
        if (!empty($returnedRecord['returned_delivery_path'])) $promptLines[] = '  فایل تحویل مرجوعی در GitHub: ' . (string) $returnedRecord['returned_delivery_path'];
        if (!empty($returnedRecord['returned_reason_path'])) $promptLines[] = '  فایل علت مرجوعی در GitHub: ' . (string) $returnedRecord['returned_reason_path'];
        if ($originalSourcePath !== '') $promptLines[] = ($moduleSlug === 'multilingual'
            ? '  مسیر تحویل اصلی برای ممیزی (بدون بازنویسی): '
            : '  مسیر فایل اصلی GitHub برای اصلاح: ') . $originalSourcePath;
        if (!empty($returnedRecord['archive_error'])) $promptLines[] = '  وضعیت آرشیو: ' . (string) $returnedRecord['archive_error'];
        if (empty($returnedRecord['returned_delivery_path']) && empty($returnedRecord['orphan'])) {
            $promptLines[] = empty($returnedRecord['delivery_available'])
                ? ($moduleSlug === 'multilingual'
                    ? '  payload تحویل قابل آرشیو نبود؛ سفارش قدیمی را بازنویسی نکن و فقط وضعیت آرشیو/جایگزین را گزارش کن.'
                    : '  فایل تحویل JSON قابل خواندن و آرشیو نبود؛ فایل اصلی را از مسیر بالا دریافت و اصلاح کن.')
                : ($moduleSlug === 'multilingual'
                    ? '  آرشیو تحویل مرجوعی هنوز ثبت نشده؛ آن را فقط برای ممیزی پیگیری کن و مسیر تحویل اصلی را تغییر نده.'
                    : '  آرشیو تحویل در GitHub هنوز ثبت نشده؛ فایل اصلی را از مسیر بالا بررسی کن.');
        }
    }
}
if ($moduleSlug === 'multilingual') {
    $promptLines = array_merge($promptLines, [
        '',
        '## قرارداد شناسه‌ها و تفکیک سفارش‌ها',
        'سفارش محتوایی مستقل فقط یک محتوای منتشرشده و یک زبان مقصد دارد. شناسه خوانا و نام فایل سفارش به‌شکل multilingual-<locale>-<number> است؛ برای localeهای منطقه‌ای مانند fr-FR، ru-RU و tr-TR کل locale را بدون کوتاه‌سازی حفظ کن. سفارش اجزای مشترک به‌شکل multilingual-join-<locale>-<number> نام‌گذاری می‌شود و همچنان زیرمجموعه همین ماژول و همین باکس «ترجمه محتوا» است.',
        'سفارش‌های مستقل و تجمیعی را از روی package_type و ساختار واقعی bundle تشخیص بده. محدودیت یک محتوا برای سفارش مستقل است؛ سفارش join ممکن است چند content_package و shared_package داشته باشد و تمام آن‌ها باید جداگانه پردازش شوند. chunkهای سفارش‌های مختلف را با هم ادغام نکن.',
        'request_id شناسه خوانا و نام فایل سفارش را مشخص می‌کند. internal_order_id شناسه فنی یکتا و ثابت است و order_id نیز باید دقیقاً برابر internal_order_id باشد. این شناسه‌ها را جایگزین یکدیگر نکن. هر شناسه‌ای که در سفارش وجود دارد باید عیناً در تحویل و وضعیت بازگردانده شود.',
        'نام فایل سفارش، وضعیت و تحویل را حدس نزن. مسیرهای order_path، status_path و expected_delivery_path را از JSON همان سفارش بخوان و دقیقاً همان مسیرها را مبنا قرار بده. request_id و remote_order_filename را نیز عیناً حفظ کن. قرارداد README و schemaهای جاری بر هر الگوی نام‌گذاری حدسی اولویت دارند.',
        'تمام سفارش‌های برگه، مقاله و اجزای مشترک در یک ماژول و یک شمارنده قرار دارند؛ برای shared_packages باکس یا شمارنده مستقل نساز.',
        '',
        '## چرخه مرجوعی و سفارش جایگزین',
        'پیش از ترجمه هر سفارش، status_path همان سفارش را مستقیماً از GitHub دوباره بخوان؛ وضعیت محلی یا فهرست خلاصه به‌تنهایی مرجع نهایی نیست. اگر وضعیت remote برابر needs_revision است، سفارش اصلی ردشده محسوب می‌شود و نباید برای آن تحویل تازه بسازی یا expected_delivery_path قبلی را بازنویسی کنی.',
        'در Kaveh، needs_revision و returned هر دو در یک چرخه مرجوعی/اصلاح قرار دارند: needs_revision نشانگر رد از سمت پردازشگر در فایل status مجاز GitHub است و CMS پس از ساخت/تأیید سفارش جایگزین، تحویل معیوب را در deliveries/returned/ آرشیو و وضعیت داخلی سفارش قدیمی را returned می‌کند. CMS باید از منبع جاری و حافظه ترجمه delta کامل را دوباره استخراج کند. اگر یک سفارش فعال/ارسال‌شده با همان locale تمام content، metadata و shared segmentهای لازم را دقیقاً پوشش می‌دهد، فقط همان سفارش را به‌عنوان جایگزین پیوند بده؛ شباهت عنوان یا locale به‌تنهایی کافی نیست. در غیر این صورت سفارش جایگزین مستقل با internal_order_id و request_id تازه بساز.',
        'اگر ساخت یا انتشار سفارش جایگزین شکست خورد، نشانگر remote نیازمند اصلاح را حفظ کن تا CMS در اجرای بعدی همان چرخه مرجوعی/اصلاح را retry کند؛ وضعیت داخلی returned را پیش از ثبت موفق آرشیو و پیوند جایگزین جعل نکن و تحویل قبلی را دوباره پردازش نکن. وقتی سفارش جایگزین در فهرست فعال ظاهر شد، فقط همان سفارش تازه را طبق bundle خودش ترجمه کن.',
        'سفارش مرجوعی تغییرناپذیر و صرفاً سابقه ممیزی است؛ فایل سفارش اصلی، bundle، شناسه‌ها، hashها، مسیرها و تحویل آرشیوشده را اصلاح نکن. سفارش جایگزین، چه از قبل موجود و چه تازه‌ساخته، باید با snapshot جاری CMS و تمام packageها/segmentهای لازم همان locale تطبیق کامل داشته باشد.',
        'وضعیت returned فقط وضعیت داخلی چرخه CMS است و مقدار مجاز فایل status.schema.json نیست. در فایل وضعیت GitHub فقط processing، needs_revision یا failed ثبت کن؛ هرگز returned را در status.json ننویس و completed را نیز اعلام نکن.',
        '',
        '## مراجع الزامی ترجمه',
        'ابتدا README محلی ماژول در akampack/order-chatgpt/multilingual/README.md را کامل بخوان. سپس راهنمای مرکزی سفارش‌های ترجمه در docs-cms/website-development/php-managed-website/order-chatgpt/multilingual/README.md و راهنمای معماری در docs-cms/website-development/php-managed-website/modules/multilingual/README.md را بخوان.',
        'مسیر دقیق brand_reference.entrypoint را از سفارش جاری استخراج و همان فایل را باز کن؛ برای قواعد زبان و ترجمه، فقط اسناد مرتبطی را بخوان که مرجع برند معرفی می‌کند. مسیر یا نام سند دیگری را حدس نزن.',
        'schemaهای واقعی order.schema.json، delivery.schema.json و status.schema.json در akampack/modules/multilingual/ مرجع ساختار داده هستند. ساختار کد ماژول و وابستگی‌های واقعی را نیز از مخزن بررسی کن؛ در این کار فایل اجرایی یا schema را بدون ضرورت تغییر نده.',
        '',
        '## قواعد پردازش bundle',
        'تمام JSON هر سفارش را کامل بخوان؛ فقط به خلاصه، چند segment اول یا اطلاعات همین پیام اکتفا نکن. task.instructions، brand_reference، تمام content_packages، shared_packages، segments، metadata_segments، مسیرها، شناسه‌ها، hashها و locale مقصد را بررسی کن.',
        'فقط bundle و نسخه فعلی سفارش در GitHub مرجع کار است. پیش از ترجمه هر سفارش، فایل را دوباره از مسیر دقیق آن بخوان. bundle_sha256 و محتوای جاری را ثبت کن. اگر سفارش حین کار تغییر کرد یا hash متفاوت شد، پردازش را متوقف کن، نسخه جدید را بخوان و فقط همان نسخه را کامل ترجمه کن.',
        'هر content_package باید seo_title، seo_description و seo_keyword مبدأ معتبر و غیرخالی داشته باشد. مقادیر مبدأ را عیناً حفظ کن و فقط فیلدهای مقصدی را ترجمه کن که در metadata_segments مشخص شده‌اند. اگر یکی از مقادیر الزامی مبدأ غایب یا فقط whitespace است، حدس نزن و سفارش را needs_revision گزارش کن.',
        'تمام segmentهای موجود را دقیقاً یک‌بار پوشش بده. هیچ segment، package، رشته مشترک یا metadata مجاز را حذف نکن و محتوای تازه خارج از بسته اضافه نکن. فیلدهای ساختاری، شناسه‌ها، مسیرها، متن مبدأ، source_hash و metadata hashها را تغییر نده.',
        'ترجمه باید طبیعی، دقیق، کامل و متناسب با زبان مقصد و لحن برند باشد. اصطلاحات صنعتی، تفاوت فیلم استرچ، شیرینگ، پلی‌اتیلن و فیلم استرچ سیلاژ را حفظ کن. کدهای فنی مانند PE، LDPE، LLDPE و HDPE را دقیقاً با حروف لاتین نگه دار؛ در عربی حروف ربط و اضافه را با فاصله از کد لاتین جدا کن.',
        'نام برند بین‌المللی AkamPack است. نام رسمی انگلیسی یا عربی برای شخصیت حقوقی شرکت اختراع نکن. نام فارسی صحیح شرکت «وطن گسترده ایرانیان» و «گروه شرکت وطن گسترده ایرانیان پارسیان» است؛ «وطن گستر» را به‌عنوان نام صحیح به کار نبر. اگر متن مبدأ خطای املایی در نام شرکت دارد، source و hash آن را تغییر نده، اما ترجمه مقصد باید نام صحیح را منعکس کند.',
        '',
        '## حفظ HTML و نشانه‌های محافظت‌شده',
        'فقط متن قابل ترجمه را تغییر بده. ترتیب و متن تگ‌های HTML، کلاس‌ها، شناسه‌ها، ویژگی‌ها، HTML entityها، placeholderها، URLها، مسیر رسانه‌ها، کدهای فنی، واحدها و اندازه‌گیری‌ها باید دقیقاً حفظ شوند. هیچ تگ، کلاس، لینک، ساختار، ترتیب عنصر یا متن غیرقابل‌ترجمه را بازنویسی یا حذف نکن.',
        'اگر فقط ساختار غیرقابل‌ترجمه تغییر کرده و سفارش delta برای متن ندارد، از ترجمه حدسی یا سفارش‌سازی محتوای جدید خودداری کن و قرارداد حافظه تفاضلی را رعایت کن.',
        '',
        '## ساخت تحویل و وضعیت',
        'برای هر سفارش یک فایل تحویل مستقل بساز. ساختار آن باید دقیقاً با delivery.schema.json سازگار باشد و bundle را با همان format و schema ورودی بازگرداند. site_id، order_id، internal_order_id، request_id، remote_order_filename، package_type، delivery_type و سایر فیلدهای الزامی را از سفارش جاری عیناً منتقل کن.',
        'source_bundle_sha256 در تحویل باید دقیقاً برابر bundle_sha256 سفارش باشد. هیچ شناسه، مسیر، source hash یا metadata hash را بازتولید یا تغییر نده. مسیر خروجی فقط expected_delivery_path خود سفارش است؛ مسیر عمومی یا حدسی نساز.',
        'فایل وضعیت باید مطابق status.schema.json باشد. وضعیت‌های مجاز آن processing، needs_revision و failed هستند؛ ready فقط وضعیت فایل تحویل است و completed را CMS پس از اعتبارسنجی و ورود موفق ثبت می‌کند. مسیر status_path و شناسه‌های آن را از سفارش و قرارداد واقعی بگیر.',
        'updated_at را timestamp کامل ISO-8601 با timezone ثبت کن. note باید توضیح واقعی و کوتاه درباره وضعیت باشد؛ وضعیت موفق را قبل از ثبت و اعتبارسنجی تحویل اعلام نکن.',
        '',
        '## اعتبارسنجی پیش از اعلام آمادگی',
        'JSON خروجی باید UTF-8 معتبر و منطبق با schema باشد. تعداد و شناسه segmentها و packageها باید با ورودی تطبیق کند؛ همه بسته‌های محتوایی و مشترک باید پوشش داده شوند. متن مبدأ، source hashها، metadata hashها، مسیرها و شناسه‌ها باید بدون تغییر باقی مانده باشند.',
        'source_bundle_sha256 را با bundle_sha256 سفارش مقایسه کن. همه metadataهای مجاز، HTML و نشانه‌های محافظت‌شده را بازبینی کن. اگر یک segment، منبع، دسته یا داده لازم در دسترس نیست یا تطبیق قابل اثبات نیست، حدس نزن؛ سفارش را ready اعلام نکن و needs_revision را با توضیح دقیق ثبت کن.',
        'پس از ثبت فایل، تحویل و وضعیت را دوباره از GitHub بخوان و JSON و مسیرها و شناسه‌ها را با سفارش مرجع تطبیق بده. نتیجه هر سفارش مستقل را جداگانه گزارش کن.'
    ]);
}

$promptLines = array_merge($promptLines, [
    '',
    '## ادامه گفت‌وگوی جاری',
    'این پیام ادامه همان گفت‌وگوی فعلی کاربر با ChatGPT است؛ گفت‌وگوی جدید نساز و از تمام سابقه، تصمیم‌ها، اصلاحات و محدودیت‌هایی که در پیام‌های قبلی همین زنجیره ثبت شده‌اند استفاده کن. این دستورکار را در امتداد همان کار قبلی اجرا کن.',
    '',
    '## دستور اجرای کار',
    'اگر سفارش فعالی در فهرست بالا وجود دارد، فایل JSON هر سفارش را از مسیر دقیق درج‌شده کامل بخوان. اگر فهرست خالی است، هیچ سفارش، شناسه یا فایلی را حدس نزن یا ایجاد نکن. سپس کد ماژول و وابستگی‌های واقعی آن را در مخزن بررسی کن؛ مسیرهای لازم را خودت از ساختار مخزن پیدا کن و هیچ مسیری را حدس نزن.',
    'برای هر سفارش، خواسته‌ها و محدودیت‌های همان فایل را دقیق اجرا کن. سفارش‌ها را با هم اشتباه نگیر و نتیجه هرکدام را جداگانه بررسی کن.',
    '',
    ...($moduleSlug === 'google_reports' ? [
        '',
        '## استاندارد اختصاصی سفارش‌های Google Reports',
        'تصویر nemune.webp فقط مرجع تقریبی چیدمان و استایل است، نه الگوی محتوا. گزارش باید دو کارت مستقل داشته باشد. عنوان کارت اول را در فیلد اختیاری analysis.overview_title به‌صورت فارسی، کوتاه و متناسب با یافته‌های همان گزارش انتخاب کن؛ «نگاه کلی» فقط عنوان پیش‌فرض رابط است و اجباری نیست. کارت اول دقیقاً سه تکه داشته باشد: یک جمع‌بندی آغازین بدون تیتر داخلی، سپس دو زیربخش تحلیلی جدا با تیترهای پویا و پاراگراف‌های توضیحی. همه تحلیل را زیر یک تیتر یا در یک متن یکپارچه نریز. تیترهای دو زیربخش را آزادانه از مهم‌ترین شواهد همان گزارش انتخاب کن؛ «بازدید از صفحات کلیدی» و «کلیدواژه‌های دیده‌شده» فقط مثال‌اند و نباید ثابت یا اجباری باشند. کارت دوم «پیشنهادهای اجرایی» مستقل و با ردیف‌های شماره‌دار باشد. متن، تیتر، عدد و ترتیب محتوایی تصویر را کپی نکن.',
        '### ظاهر و ساختار کارت نگاه کلی',
        'پس از جمع‌بندی آغازین، دقیقاً دو زیربخش تحلیلی مستقل بساز. هرکدام باید تیتر اختصاصی، پاراگراف توضیحی و فاصله بصری مشخص داشته باشد. تیترها و موضوعات را از داده‌های همین گزارش استخراج کن و در HTML به شکل تیتر واقعی بنفش با جداکننده ظریف نمایش بده؛ همه تحلیل را زیر یک تیتر واحد جمع نکن.',
        'در کارت نگاه کلی ساختار سه‌تکه را حفظ کن: جمع‌بندی آغازین + دو زیربخش تحلیلی مستقل. فقط عنوان و موضوع آن دو زیربخش باید آزادانه و بر اساس شواهد همان گزارش تغییر کند. تیترهای نمونه را ثابت یا اجباری نکن و گزارش قبلی را با تغییر اعداد بازنویسی نکن.',
        '### ظاهر و ساختار پیشنهادهای اجرایی',
        'پیشنهادهای اجرایی در کارت جداگانه و با ردیف‌های شماره‌دار، نشانگر دایره‌ای کم‌رنگ، متن راست‌چین و جداکننده ظریف نمایش داده شوند. هر title باید به‌تنهایی یک اقدام روشن و کامل باشد؛ در رابط فقط title نمایش داده شود و reason صرفاً برای استدلال داخلی بماند. تعداد پیشنهادها را به نیاز واقعی گزارش محدود کن؛ نه تعداد ثابت و نه اقدام‌های کلیشه‌ای. فقط اقدام‌هایی را بیاور که از داده‌ها و تحلیل همین گزارش نتیجه می‌شوند و اولویت و دلیل هرکدام روشن است.',
        '### آزادی تحلیل و دقت داده',
        'در انتخاب زاویه تحلیل، عمق بررسی، ترتیب موضوعات و نوع پیشنهادها آزاد باش و بر مهم‌ترین یافته‌های همان گزارش تمرکز کن. گزارش‌ها نباید از نظر محتوا شبیه هم یا دارای متن‌های تکراری شوند. داده‌های GA4 و Search Console را دقیق و جداگانه تفسیر کن؛ بازه زمانی، منطقه زمانی، محدودیت نمونه‌گیری و تفاوت شاخص‌ها را در صورت اثرگذاری توضیح بده. هرجا داده کافی نیست، محدودیت را شفاف بیان کن و هیچ عدد، علت، آمار رقبا یا ویژگی محصولی را حدس نزن. تحلیل باید هم برای مدیر سایت قابل فهم و هم برای تصمیم‌گیری تخصصی سئو عمیق و کاربردی باشد.',
        '### قرارداد تحویل و محدودیت تصویر',
        'ساختار JSON و فیلدهای الزامی فایل delivery.schema.json را دقیق رعایت کن. analysis.overview محتوای کارت نگاه کلی و actions پیشنهادهای کارت اجرایی را نگه می‌دارد؛ فیلدهای مکمل را مطابق قرارداد واقعی ماژول تکمیل کن. هیچ نمودار تصویری یا فایل PNG، JPG، WebP و artifact تصویری تولید یا ضمیمه نکن؛ در صورت نیاز روندها را با داده و توضیح متنی روشن کن.',
        'فایل سفارش، شناسه سایت و مسیرهای دقیق status و deliveries را فقط از اطلاعات واقعی همان سفارش و قرارداد ماژول بخوان. خروجی را فقط در مسیر تحویل اختصاصی همان سایت و ماژول ثبت کن؛ مسیر عمومی یا حدسی نساز. در پایان، مسیر دقیق فایل delivery و فایل status به‌روزشده را گزارش بده.'    ] : []),
    ...($moduleSlug === 'content_studio' ? [
        '',
        '## استاندارد اختصاصی سفارش‌های Content Studio',
        'برای هر سفارش، فایل JSON کامل را از مسیر دقیق ثبت‌شده در سفارش باز کن؛ به متن خلاصه این دستورکار یا نسخه ذخیره‌شده قبلی اکتفا نکن. ابتدا task، contract، quantity، content_type، editorial_policy، social_policy، registry_policy، brand_reference و تمام مسیرها و فایل‌های معرفی‌شده را بخوان. هر سفارش را جداگانه پردازش کن و تعداد خروجی را با quantity و قرارداد همان سفارش تطبیق بده.',
        'مسیرهای writing_rules_file، production_workflow_file، content_inventory_file، content_registry_file، duplicate_index_file، feedback_index_file، social_duplicate_index_file و هر reference_documents را از JSON سفارش جاری بخوان. فایل‌های واقعی را کامل باز کن؛ اگر مسیر معرفی‌شده وجود ندارد یا محتوا ناقص/بریده است، آن را فهرست خالی فرض نکن و محدودیت را گزارش کن.',
        'دو سند پایه زیر و تمام اسناد تخصصی معرفی‌شده در آن‌ها را کامل بخوان: akampack/order-chatgpt/content_studio/WRITING_RULES.md و akampack/order-chatgpt/content_studio/PRODUCTION_WORKFLOW.md. اسناد تخصصی در akampack/order-chatgpt/content_studio/writing-standards/ شامل EDITORIAL_RULES.md، TOPICS_AND_TITLES.md، RESEARCH_SEO_AND_TAXONOMY.md، SOCIAL_AND_IMAGES.md، SOCIAL_PUBLISHING_QUICK_REFERENCE.md، SOURCE_REGISTER.md و LEGACY_SOURCE_NOTES.md هستند؛ فقط اسنادی را که در سفارش یا دو سند پایه لازم شده‌اند، مطابق مسیر واقعی باز کن.',
        'مرجع برند را فقط از مسیر دقیق brand_reference.entrypoint در سفارش جاری باز کن و اسناد مرتبطی را که همان مرجع معرفی می‌کند بخوان. اطلاعات موجود در سفارش و منابع را دوباره از کارفرما نپرس. اطلاعات داخلی، محرمانه، امنیتی، مالی یا شخصی را وارد خروجی عمومی نکن.',
        '',
        '### دسته‌بندی واقعی CMS',
        'فیلد available_categories در خود سفارش مرجع مستقیم دسته‌بندی‌های دیتابیس همان سایت است. complete باید true باشد و count باید دقیقاً برابر تعداد items باشد. تمام دسته‌ها را از ابتدا تا انتها بخوان؛ تمام items را بررسی کن و برای تک‌تک دسته‌ها id، name، slug و description را با موضوع و نیت مقاله مقایسه کن. هیچ گزینه‌ای را به‌دلیل طول فهرست یا شباهت نام نادیده نگیر.',
        'content_inventory_file.categories نسخه همگام‌شده همان فهرست است. اختلاف، ناقص‌بودن یا ناهماهنگی count را صریح گزارش کن. category_ids فقط باید شامل ID عددی واقعی و پایدار از available_categories.items باشد؛ نام، slug یا شناسه حدسی وارد نکن. اگر داده کامل یا قابل تطبیق نیست، دسته‌سازی نکن و محدودیت را در seo_audit ثبت کن.',
        '',
        '### گزارش گوگل و تحلیل کلیدواژه',
        'google_reports_context و seo_keyword_analysis را کامل بخوان. تمام keywords موجود را پردازش کن، نه فقط چند ردیف اول. گزارش reports[0] و snapshot_id آن جدیدترین گزارش و مبنای اصلی تصمیم‌گیری است؛ چهار گزارش بعدی فقط برای مقایسه روندها هستند. تاریخ، بازه زمانی، منطقه زمانی و snapshot_id را حفظ کن.',
        'کلیک، نمایش، نرخ کلیک و میانگین جایگاه را کنار هم تحلیل کن. فرصت‌های دارای نمایش بدون کلیک، CTR پایین نسبت به جایگاه، بهبود یا افت جایگاه و عبارت‌های دارای عملکرد خوب را از هم تفکیک کن. اولویت‌های high و medium تخمین حجم جست‌وجو، قصد جست‌وجو، رتبه قطعی یا پیش‌بینی نتیجه نیستند. هیچ عدد، علت، تقاضا یا ویژگی محصولی را حدس نزن.',
        'اگر query_rows_truncated یا page_query_rows_truncated فعال است، محدودیت سقف دریافت را صریح ثبت کن و داده را فهرست کامل همه جست‌وجوهای گوگل معرفی نکن. اگر گزارش جدیدتری در خود سفارش وجود دارد، تحلیل قبلی را کنار بگذار و تمام کلیدواژه‌ها و فرصت‌ها را از seo_keyword_analysis همان گزارش جدید دوباره بررسی کن. همین تحلیل جدید مبنای انتخاب موضوع و کلیدواژه مقاله و نمایش فرصت‌های کلیدواژه در پایین صفحه سئو است.',
        '',
        '### لینک‌سازی داخلی و inventory',
        'فیلد internal_link_opportunities و تمام مقصدها و supporting_queries آن را کامل بخوان. فقط مقصدی مجاز است که URL دقیق آن با محتوای منتشرشده CMS همان سایت تطبیق داده شده باشد. موضوع و نیت مقاله را با عنوان و supporting_queries هر مقصد بسنج؛ فقط لینک‌های واقعاً مرتبط را با anchor طبیعی استفاده کن و URL را عیناً حفظ کن.',
        'اگر internal_link_opportunities.available=false یا complete=false است، محدودیت را ثبت کن و از مقصد نامرتبط یا حدسی استفاده نکن. content_inventory_file را کامل و فقط برای یافتن محتوای منتشرشده، سابقه موضوعی و URLهای واقعی بررسی کن؛ فایل ناقص یا غایب را معادل inventory خالی یا کامل فرض نکن. هیچ URL، slug، صفحه منتشرشده یا مقصد داخلی نساز.',
        '',
        '### تحقیق، نگارش و سئوی مقاله',
        'تحقیق وب هر زمان ابزار در دسترس است الزامی است: عبارت اصلی و ترکیب‌های مرتبط را جست‌وجو کن، صفحات منابع معتبر را باز کن و محتوای واقعی آن‌ها را بخوان. منابع رسمی، اولیه و تخصصی را اولویت بده. متن، تیتر، ترتیب، مثال یا عبارت اختصاصی منابع را کپی یا بازنویسی سطحی نکن. اگر وب یا منبع معتبر در دسترس نیست، محدودیت را در seo_audit ثبت کن و وانمود نکن تحقیق انجام شده است.',
        'پیش از نگارش، نیت جست‌وجو، مخاطب، focus_keyword، related_keywords، زاویه متمایز و ارزش افزوده مقاله را تعیین کن. موضوع را با content registry، duplicate index، feedback index و تمام سوابق معرفی‌شده مقایسه کن. تغییر عنوان یا جایگزینی چند واژه محتوای تازه محسوب نمی‌شود. اگر سابقه یا نمایه ناقص است، محدودیت را گزارش کن.',
        'مقاله باید کامل، عمیق، اصیل، تحقیق‌شده، روان و متناسب با مخاطب باشد؛ پاسخ اصلی را روشن و زود ارائه کن و سپس جزئیات لازم را پوشش بده. متن کوتاه و سطحی، مقدمه کش‌دار، تکرار مصنوعی، بخش پرکننده، ادعای بی‌منبع و محتوای کلیشه‌ای تولید نکن. ساختار معنایی روشن با H1 اصلی، H2های موضوعی و H3های لازم داشته باش؛ هر تیتر باید محتوای واقعی و کافی داشته باشد.',
        'در همان مرحله تولید، focus_keyword، related_keywords، seo_title، meta_description، slug، excerpt، ساختار headingها، لینک‌های داخلی و خارجی معتبر و category_ids را تا حد داده و قرارداد کامل کن. کلیدواژه را طبیعی به‌کار ببر؛ keyword stuffing ممنوع است. slug را از عنوان نهایی مشتق کن، واژه‌های فارسی را حفظ کن و URL را encode یا خودت تولید نکن؛ CMS مسیر canonical را می‌سازد.',
        'عنوان نمایشی، عنوان سئو و توضیح متا را مستقل اما هماهنگ با محتوای واقعی بنویس. ادعای فنی، عدد، آمار، استاندارد، ظرفیت، قیمت، گواهی، ضمانت، تجربه مشتری یا ویژگی محصول را فقط از منبع معتبر سفارش/برند/وب تأیید کن. اگر منبع کافی نیست، ادعا را حذف یا عدم قطعیت را روشن بیان کن.',
        'seo_audit باید وضعیت واقعی تحقیق وب، تمایز از محتوای قبلی و رقبا، نیت جست‌وجو، کلیدواژه، عنوان و متا، ساختار، لینک‌ها، دسته‌بندی و موارد ناقص یا نیازمند بررسی انسانی را ثبت کند. مقاله را عمداً بدون سئوی پایه تحویل نده و مورد ناممکن را انجام‌شده جلوه نده.',
        '',
        '### خروجی شبکه‌های اجتماعی',
        'برای هر مقاله فقط یک تیتر ژورنالیستی مستقل در social_title با حداکثر ۱۲۰ نویسه و دقیقاً چهار هشتگ یکتا و مرتبط در social.hashtags تولید کن. caption، CTA، خلاصه جداگانه یا متن اختصاصی برای هر شبکه تولید نکن. تیتر باید از مسئله واقعی مخاطب و شواهد مقاله بیرون بیاید، با عنوان مقاله یکی نباشد و در سفارش‌های متوالی از نظر زاویه و ساختار تنوع واقعی داشته باشد. ایموجی اجباری نیست و در صورت تناسب حداکثر یک مورد استفاده کن.',
        'CMS متن انتشار را با ترتیب تیتر، عبارت «مشاهده در سایت:» و URL canonical همان مقاله می‌سازد. فقط اینستاگرام چهار هشتگ را پس از لینک دریافت می‌کند؛ تلگرام، بله، ایتا و روبیکا فقط تیتر و لینک را می‌گیرند. URL را در خروجی نساز، ننویس یا encode نکن؛ slug نهایی را CMS به URL canonical تبدیل می‌کند و مسیر فارسی فقط یک‌بار encode می‌شود.',
        'تصویر و image prompt را مطابق brief، مرجع بصری و سند تخصصی تصاویر تولید کن. محصول، لوگو، نوشته، ویژگی فنی یا صحنه‌ای را که در منابع تأیید نشده جعل نکن. تصاویر قبلی و مرجع شرکت را با تصویر محصول اشتباه نگیر و تصویر تکراری یا stock عمومی نساز.',
        '',
        '### قرارداد تحویل و کنترل نهایی',
        'schema واقعی سفارش و تحویل را در akampack/modules/content_studio/ بررسی کن. مسیر order_path، status_path و expected_delivery_path را از JSON سفارش بخوان؛ مسیر، شناسه، نام فایل یا وضعیت را حدس نزن. فایل تحویل را فقط در مسیر اختصاصی همان سفارش و سایت بساز و فیلدهای الزامی schema را کامل کن.',
        'برای هر مقاله همه فیلدهای محتوایی، متادیتا، دسته‌بندی، لینک‌ها، seo_audit، social_title و social.hashtags را اعتبارسنجی کن. دقیقاً چهار هشتگ یکتا، social_title مستقل و بدون caption/CTA لازم است. category_ids باید از available_categories واقعی باشند. URL داخلی باید عیناً از مقصد تأییدشده باشد. هیچ شناسه یا path را تغییر نده.',
        'پیش از اعلام ready، JSON و schema، تعداد خروجی‌ها، کیفیت نگارش، صحت ادعاها، تازگی و تمایز موضوع، SEO، دسته‌بندی، لینک‌ها، شبکه‌های اجتماعی و تطابق شناسه و مسیر را بازبینی کن. فایل تحویل را پس از ثبت دوباره از GitHub بخوان و صحت آن را تأیید کن. سفارش را فقط پس از تحویل کامل و معتبر ready اعلام کن؛ در غیر این صورت وضعیت واقعی و مانع را گزارش بده.',
        'هیچ فایل PHP، کد اجرایی CMS، محتوای فارسی اصلی یا تنظیمات سایت را تغییر نده، مگر آنکه خود سفارش صریحاً چنین کاری بخواهد. وظیفه سفارش Content Studio تولید و تحویل محتوای مقرر است، نه تغییر کد ماژول.'
    ] : []),

    '',
    '## الزامات',
    '1. قبل از تغییر، ساختار فعلی کد و ارتباط فایل‌ها را بررسی کن.',
    '2. فقط فایل‌های لازم برای اجرای سفارش‌ها را تغییر بده.',
    '3. با معماری و استانداردهای فعلی Kaveh CMS سازگار بمان.',
    '4. HTML، کلاس‌ها، ترتیب عناصر و متن موجود را بدون درخواست صریح تغییر نده.',
    '5. مسیر فایل سفارش و مسیر کد ماژول را در بررسی خود دوباره کنترل کن؛ در صورت نیاز فایل‌های مرتبط دیگر را از داخل مخزن پیدا کن.',
    '6. تمام تغییرات را فقط روی شاخه main انجام بده.',
    '7. تست‌های مرتبط را اجرا کن و خطاهای ناشی از تغییرات را برطرف کن.',
    '8. در پایان، مسیر تمام فایل‌های تغییرکرده، خلاصه تغییرات، نتیجه تست‌ها و موارد باقی‌مانده را گزارش بده.',
    '',
    'تأکید نهایی: فایل‌های سفارش در مسیرهای دقیق درج‌شده مرجع اصلی وظایف هستند. پیش از هر تغییری آن‌ها را کامل بخوان و هیچ بخش یا محدودیتی را نادیده نگیر.'
]);
$chatgptPrompt = implode("\n", $promptLines);
?>
<span class="github-module-summary-card"><strong><span><?= cms_escape($moduleCount['label']) ?></span><span class="github-chatgpt-prompt-wrap"><button type="button" class="github-chatgpt-prompt" data-chatgpt-prompt="<?= cms_escape($chatgptPrompt) ?>" aria-label="کپی متن سفارش‌ها و دستورکار این ماژول" title="کپی دستورکار و سفارش‌های موجود این ماژول"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="8" y="8" width="13" height="13" rx="2"/><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h3"/></svg></button><span class="github-chatgpt-prompt-feedback" data-copy-feedback aria-live="polite" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>کپی شد</span></span></strong><?php $orphanReturnedCount = count(array_filter($returnedPromptRecords, static fn(array $record): bool => !empty($record['orphan']))); $returnedDisplayCount = (int) $moduleCount['returned'] + $orphanReturnedCount; ?><?php if ($returnedDisplayCount > 0): ?><span class="github-returned-count">مرجوعی: <?= $returnedDisplayCount ?></span><?php else: ?><span>ارسال‌نشده: <?= (int) $moduleCount['unsent'] ?></span><?php endif; ?><span>ارسال‌شده: <?= (int) $moduleCount['sent'] ?></span></span>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php
$moduleState = cms_module_state_read();
$visibleOrders = array_values(array_filter($orders, static function (array $order) use ($moduleState): bool {
    if (in_array(($order['status'] ?? ''), ['completed', 'superseded', 'cancelled', 'rejected'], true)
        || (in_array(($order['module'] ?? ''), ['content_studio', 'google_reports'], true) && ($order['status'] ?? '') === 'delivery_received')
        || ($order['queue_status'] ?? '') === 'completed') return false;
    $module = (string) ($order['module'] ?? '');
    // Orders from optional modules are visible only while their module is active.
    if (($order['status'] ?? '') !== 'returned'
        && in_array($module, ['content_studio', 'google_reports'], true)
        && ($moduleState[$module]['status'] ?? '') !== 'active') {
        return false;
    }
    return true;
}));

// Orphaned returned files have no local order row, but they still belong in the
// visible order list so every quarantined problem is discoverable from this page.
foreach (array_keys($moduleDefinitions) as $returnedModule) {
    foreach (cms_order_chatgpt_list_returned_deliveries($returnedModule) as $returnedRecord) {
        if (empty($returnedRecord['orphan'])) continue;
        $visibleOrders[] = [
            'module' => $returnedModule,
            'order_id' => (string) ($returnedRecord['order_id'] ?? ''),
            'status' => 'returned',
            'task_title' => 'فایل مرجوعی بدون سفارش',
            'status_note' => (string) ($returnedRecord['reason'] ?? 'فایل به سفارش محلی متصل نشد.'),
            'created_at' => (string) ($returnedRecord['returned_at'] ?? ''),
            'is_returned_orphan' => true,
            'returned_source_file' => (string) ($returnedRecord['source_file'] ?? ''),
        ];
    }
}
?>
<?php if (!$visibleOrders): ?><div class="github-empty">سفارش باز یا ناموفقی برای نمایش وجود ندارد.</div><?php else: ?>
<?php foreach ($visibleOrders as $order): $state = (string) ($order['status'] ?? 'pending'); $stateLabel = ($state === 'pending' && !cms_order_chatgpt_commit_is_valid($order['github_commit'] ?? null)) ? 'ارسال تأییدنشده' : ($labels[$state] ?? $state); $module = (string) ($order['module'] ?? ''); $orderId=(string)($order['order_id']??''); $orderPath=is_string($order['order_path']??null)?(string)$order['order_path']:'';if(empty($order['is_returned_orphan'])&&!str_starts_with($orderPath,'akampack/order-chatgpt/')&&!str_starts_with($orderPath,'.kaveh/'))$orderPath=cms_order_chatgpt_remote_directory($module,'orders').'/'.$orderId.'.json'; $repoParts=explode('/',(string)$repositorySettings['repository']); $orderUrl=$repositorySettings['repository']!==''&&$orderPath!==''?'https://github.com/'.rawurlencode($repoParts[0]??'').'/'.rawurlencode($repoParts[1]??'').'/blob/'.rawurlencode((string)$repositorySettings['branch']).'/'.implode('/',array_map('rawurlencode',explode('/',$orderPath))):''; $contentQueued=$state!=='returned'&&(!empty($order['local_outbox'])||in_array($state,['queued','send_failed'],true)); $canViewOrder=empty($order['is_returned_orphan'])&&$orderUrl!==''&&!$contentQueued&&!in_array($state,['failed'],true); ?>
<?php $slotFilename=$order['remote_order_filename']??null;$slotRequestId=is_string($order['request_id']??null)?$order['request_id']:null;$slotPrefix=cms_order_chatgpt_readable_order_prefix($module,$slotRequestId);$slotNumberPattern=in_array($module,['content_studio','google_reports'],true)?'[1-5]':'[1-9][0-9]{0,8}';if(is_string($slotFilename)&&preg_match('/\\A'.preg_quote($slotPrefix,'/').'-'.$slotNumberPattern.'\\.json\\z/D',$slotFilename)===1){$orderPath=cms_order_chatgpt_remote_directory($module,'orders').'/'.$slotFilename;$orderUrl=$repositorySettings['repository']!==''?'https://github.com/'.rawurlencode($repoParts[0]??'').'/'.rawurlencode($repoParts[1]??'').'/blob/'.rawurlencode((string)$repositorySettings['branch']).'/'.implode('/',array_map('rawurlencode',explode('/',$orderPath))):'';$displayOrderId=substr($slotFilename,0,-5);}else{$displayOrderId=!empty($order['is_returned_orphan'])&&is_string($order['returned_source_file']??null)&&$order['returned_source_file']!==''?(string)$order['returned_source_file']:$orderId;}$readableDate=cms_github_order_readable_datetime($order['created_at']??null);$displaySummary=!empty($order['is_returned_orphan'])?(($moduleLabels[$module]??$module).' · فایل مرجوعی بدون سفارش'):($module==='content_studio'?'سفارش تولید مقاله':($module==='google_reports'?'سفارش تحلیل گوگل':(($moduleLabels[$module]??$module).' · '.(string)($order['task_title']??'سفارش ChatGPT')))); ?><article class="github-order"><span class="github-order-icon" aria-hidden="true">↗</span><div class="github-order-copy"><strong dir="ltr"><?= cms_escape($displayOrderId) ?></strong><small><?= cms_escape($displaySummary) ?><?php if($readableDate!==''):?> <?=cms_escape($readableDate)?><?php endif;?></small>
<?php
$statusDetails = [];
foreach ([
    'status_note' => 'شرح وضعیت',
    'return_reason' => 'علت مرجوعی',
    'return_error_type' => 'نوع خطا',
    'revision_replacement_order_id' => 'شناسه سفارش اصلاحی',
    'request_id' => 'شناسه نمایشی',
    'remote_order_filename' => 'نام فایل سفارش',
    'returned_at' => 'زمان مرجوعی',
    'returned_delivery_path' => 'مسیر آرشیو تحویل',
    'returned_reason_path' => 'مسیر گزارش مرجوعی',
    'error' => 'خطا',
    'send_error' => 'خطای ارسال',
] as $detailKey => $detailLabel) {
    $detailValue = $order[$detailKey] ?? null;
    if (is_scalar($detailValue) && trim((string) $detailValue) !== '') {
        $statusDetails[] = [$detailLabel, (string) $detailValue];
    }
}
?>
<?php if ($statusDetails !== []): ?><details><summary>جزئیات کامل وضعیت (<?= count($statusDetails) ?> مورد)</summary><?php foreach ($statusDetails as [$detailLabel, $detailValue]): ?><p><strong><?= cms_escape($detailLabel) ?>:</strong> <span dir="auto"><?= cms_escape($detailValue) ?></span></p><?php endforeach; ?></details><?php endif; ?>
</div><div class="github-order-side"><?php $displayState=$state==='returned'?'returned':($contentQueued?'unsent':($state==='failed'?'failed':$state));$displayStateLabel=$state==='returned'?'مرجوعی':($contentQueued?'ارسال نشده':($labels[$state]??$state)); ?><span class="github-order-state <?= cms_escape($displayState) ?>"><?= cms_escape($displayStateLabel) ?></span><?php if($canViewOrder):?><a class="github-order-view" href="<?= cms_escape($orderUrl) ?>" target="_blank" rel="noopener noreferrer">مشاهده GitHub</a><?php endif;?></div></article>
<?php endforeach; endif; ?>
</section>
</section>
<?php else: ?>
<section class="github-tab-panel github-settings-grid">
<section class="github-card github-card-wide">
<h2>روش انجام سفارش‌ها</h2>
<p class="hint">این انتخاب فقط روش انجام سفارش را تعیین می‌کند؛ ثبت سفارش ابتدا در فضای خصوصی سایت ذخیره می‌شود؛ ارسال به GitHub فقط از همین صفحه انجام می‌شود و دریافت خروجی با دکمه «دریافت سفارش‌ها» انجام می‌شود.</p>
<?php $executionMode = (string)($githubConfig['order_execution_mode'] ?? 'manual'); ?>
<form method="post" class="github-fields">
<input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>">
<input type="hidden" name="action" value="save_execution_mode">
<label class="field-wide">روش اجرا
<select name="execution_mode">
<option value="manual" <?= $executionMode === 'manual' ? 'selected' : '' ?>>دستی؛ ارسال بسته به ChatGPT و دریافت خروجی از GitHub</option>
<option value="openai" <?= $executionMode === 'openai' ? 'selected' : '' ?>>خودکار؛ انجام سفارش با OpenAI API و ثبت نتیجه در GitHub</option>
</select></label>
<div class="github-actions field-wide"><button type="submit">ذخیره روش اجرا</button></div>
</form>
<p class="hint">وضعیت OpenAI: <?= !empty(($aiConfig = cms_openai_config_read())['enabled']) && !empty($aiConfig['tested_at']) ? 'فعال و آزمایش‌شده' : 'برای حالت خودکار آماده نیست؛ تنظیمات OpenAI را در تنظیمات اصلی تکمیل کن.' ?></p>
</section>


<section class="github-card">
<h2>اتصال حساب GitHub</h2>
<p class="hint">مدیریت توکن، آزمایش دسترسی و قطع اتصال GitHub از محل واحد تنظیمات انجام می‌شود.</p>
<div class="github-actions"><a class="github-button" href="<?= cms_escape(CMS_BASE_PATH . '/admin/settings.php?tab=connections') ?>">رفتن به تنظیمات اتصال‌ها</a></div>

</section>
<?php endif; ?>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/github.js?v=3-20261225')) ?>" defer></script>
</body>
</html>
