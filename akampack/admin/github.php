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
        if ($action === 'receive_translation_deliveries') {
            if (function_exists('set_time_limit')) @set_time_limit(90);
            require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
            try {
                $translationDb = cms_auth_db();
                $languageSync = ['synced' => [], 'pulled' => [], 'failed' => []];
                $sharedDeliverySync = ['checked' => 0, 'imported' => 0, 'unchanged' => 0, 'deleted' => 0, 'failed' => []];
                $receiveErrors = [];
                try {
                    $languageSync = cms_multilingual_sync_published_html_to_github($translationDb, 500, 'receive');
                } catch (Throwable $languageHtmlReceiveError) {
                    $receiveErrors[] = 'HTML: ' . get_class($languageHtmlReceiveError);
                    error_log('Translation-only HTML receive failed: ' . get_class($languageHtmlReceiveError));
                }
                try {
                    $sharedDeliverySync = cms_multilingual_receive_shared_translation_deliveries($translationDb, 100);
                } catch (Throwable $sharedDeliveryError) {
                    $receiveErrors[] = 'shared JSON: ' . get_class($sharedDeliveryError);
                    error_log('Translation-only shared delivery receive failed: ' . get_class($sharedDeliveryError));
                }
                $receiveBuild = ['processed' => 0, 'failed' => 0];
                if (count($languageSync['pulled'] ?? []) > 0
                    || (int) ($sharedDeliverySync['imported'] ?? 0) > 0
                    || (int) ($sharedDeliverySync['unchanged'] ?? 0) > 0) {
                    try {
                        $receiveBuild = cms_multilingual_process_queue($translationDb, 100);
                        cms_multilingual_build_locale_map($translationDb);
                    } catch (Throwable $receiveBuildError) {
                        $receiveErrors[] = 'rebuild: ' . get_class($receiveBuildError);
                        error_log('Translation-only post-receive rebuild failed: ' . get_class($receiveBuildError));
                    }
                }
                $notice = 'دریافت مستقل ترجمه انجام شد؛ HTML: '
                    . count($languageSync['pulled'] ?? []) . ' دریافت، '
                    . count($languageSync['failed'] ?? []) . ' ناموفق؛ اجزای مشترک: '
                    . (int) ($sharedDeliverySync['imported'] ?? 0) . ' ثبت، '
                    . (int) ($sharedDeliverySync['unchanged'] ?? 0) . ' بدون تغییر، '
                    . (int) ($sharedDeliverySync['deleted'] ?? 0) . ' فایل مصرف‌شده، '
                    . count($sharedDeliverySync['failed'] ?? []) . ' تحویل مشترک ناموفق؛ بازسازی: '
                    . (int) ($receiveBuild['processed'] ?? 0) . ' انجام‌شده، '
                    . (int) ($receiveBuild['failed'] ?? 0) . ' ناموفق؛ '
                    . count($receiveErrors) . ' خطای مرحله‌ای.';
                $ajaxExtra = [
                    'published_count' => count($languageSync['pulled'] ?? []) + (int) ($sharedDeliverySync['imported'] ?? 0),
                    'failed_count' => count($languageSync['failed'] ?? []) + count($sharedDeliverySync['failed'] ?? []) + count($receiveErrors),
                    'has_more' => false,
                ];
                cms_security_audit_log(
                    'github_translation_deliveries_received',
                    (string) $actor['username'],
                    filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null,
                    [
                        'html_pulled' => count($languageSync['pulled'] ?? []),
                        'shared_imported' => (int) ($sharedDeliverySync['imported'] ?? 0),
                        'failed' => (int) ($ajaxExtra['failed_count'] ?? 0),
                    ]
                );
            } catch (Throwable $translationReceiveError) {
                error_log('Translation-only GitHub receive failed: ' . get_class($translationReceiveError));
                throw new RuntimeException('دریافت مستقل ترجمه ناموفق بود؛ سفارش‌های سئو و ماژول‌های دیگر در این عملیات اجرا نشدند.', 0, $translationReceiveError);
            }
        } elseif ($action === 'publish_translation_notices') {
            if (function_exists('set_time_limit')) @set_time_limit(90);
            require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
            try {
                $translationDb = cms_auth_db();
                cms_multilingual_ensure_translation_notices_table($translationDb);
                $openReviews = $translationDb->query(
                    "SELECT DISTINCT entry.source_content_id, entry.locale
                     FROM mod_multilingual_entries entry
                     INNER JOIN content_items source ON source.public_id = entry.source_content_id
                     INNER JOIN mod_multilingual_languages language
                       ON language.locale = entry.locale AND language.is_enabled = 1 AND language.is_source = 0
                     WHERE source.status = 'published'
                       AND (entry.status IN ('draft','review')
                            OR entry.source_hash <> source.source_hash
                            OR entry.source_meta_hash IS NULL
                            OR entry.source_meta_hash <> SHA2(CONCAT(COALESCE(source.title, ''), CHAR(31),
                                 COALESCE(source.slug, ''), CHAR(31), COALESCE(source.excerpt, '')), 256)
                            OR (entry.pending_body_html_path IS NOT NULL AND entry.pending_body_html_path <> '')
                            OR EXISTS (
                                SELECT 1
                                FROM mod_multilingual_translation_notices notice
                                WHERE notice.source_content_id = entry.source_content_id
                                  AND notice.locale = entry.locale
                                  AND notice.status = 'pending'
                            ))
                     ORDER BY entry.source_content_id, entry.locale"
                )->fetchAll(PDO::FETCH_ASSOC);

                // Database hashes alone cannot identify legacy published HTML that
                // predates the leading source-fingerprint marker. Inspect only rows
                // whose database fingerprints already match, then use the same
                // authoritative freshness check as the queue worker.
                $legacyReviewCandidates = $translationDb->query(
                    "SELECT entry.locale, entry.status, entry.source_hash, entry.source_meta_hash, entry.excerpt,
                            entry.equivalence_verified, entry.html_path, entry.pending_body_html_path,
                            source.public_id, source.content_type, source.title, source.slug, source.excerpt AS source_excerpt
                     FROM mod_multilingual_entries entry
                     INNER JOIN content_items source ON source.public_id = entry.source_content_id
                     INNER JOIN mod_multilingual_languages language
                       ON language.locale = entry.locale AND language.is_enabled = 1 AND language.is_source = 0
                     WHERE source.status = 'published'
                       AND entry.status = 'published'
                       AND entry.source_hash = source.source_hash
                       AND entry.source_meta_hash = SHA2(CONCAT(COALESCE(source.title, ''), CHAR(31),
                            COALESCE(source.slug, ''), CHAR(31), COALESCE(source.excerpt, '')), 256)
                       AND (entry.pending_body_html_path IS NULL OR entry.pending_body_html_path = '')
                     ORDER BY entry.source_content_id, entry.locale"
                )->fetchAll(PDO::FETCH_ASSOC);
                foreach ($legacyReviewCandidates as $candidate) {
                    $candidateLocale = (string) ($candidate['locale'] ?? '');
                    $candidateSource = [
                        'public_id' => (string) ($candidate['public_id'] ?? ''),
                        'content_type' => (string) ($candidate['content_type'] ?? ''),
                        'title' => (string) ($candidate['title'] ?? ''),
                        'slug' => (string) ($candidate['slug'] ?? ''),
                        'excerpt' => (string) ($candidate['source_excerpt'] ?? ''),
                        'source_hash' => (string) ($candidate['source_hash'] ?? ''),
                    ];
                    if ($candidateLocale !== ''
                        && cms_multilingual_translation_entry_needs_draft($candidate, $candidateSource, $candidateLocale)) {
                        $openReviews[] = [
                            'source_content_id' => (string) $candidateSource['public_id'],
                            'locale' => $candidateLocale,
                        ];
                    }
                }
                // Also backfill source/locale pairs that have no entry row yet.
                // This covers pages published before the locale was first reconciled.
                $missingEntryCandidates = $translationDb->query(
                    "SELECT source.public_id AS source_content_id, language.locale
                     FROM content_items source
                     INNER JOIN mod_multilingual_languages language
                       ON language.is_enabled = 1 AND language.is_source = 0
                     LEFT JOIN mod_multilingual_entries entry
                       ON entry.source_content_id = source.public_id AND entry.locale = language.locale
                     WHERE source.status = 'published'
                       AND source.content_type IN ('page','article')
                       AND entry.id IS NULL
                     ORDER BY source.public_id, language.locale"
                )->fetchAll(PDO::FETCH_ASSOC);
                foreach ($missingEntryCandidates as $candidate) {
                    $openReviews[] = [
                        'source_content_id' => (string) ($candidate['source_content_id'] ?? ''),
                        'locale' => (string) ($candidate['locale'] ?? ''),
                    ];
                }
                $reviewLocalesBySource = [];
                foreach ($openReviews as $openReview) {
                    $sourceId = (string) ($openReview['source_content_id'] ?? '');
                    $locale = (string) ($openReview['locale'] ?? '');
                    if ($sourceId === '' || $locale === '') continue;
                    $reviewLocalesBySource[$sourceId][] = $locale;
                }
                foreach ($reviewLocalesBySource as $sourceId => $locales) {
                    cms_multilingual_publish_translation_notices($translationDb, $sourceId, $locales);
                }
                if ($openReviews !== []) {
                    // Notice creation queues newly missing/stale private drafts; only page/article work needs HTML synchronization.
                    $translationBuild = cms_multilingual_process_queue($translationDb, 100);
                    // Shared-chrome jobs may correctly wait for the shared JSON delivery; only unfinished page/article entry jobs block HTML orders.
                    $draftBuildCheck = $translationDb->query(
                        "SELECT COUNT(*)
                         FROM mod_multilingual_build_queue queue
                         INNER JOIN mod_multilingual_languages language
                           ON language.locale = queue.locale AND language.is_enabled = 1 AND language.is_source = 0
                         INNER JOIN content_items source
                           ON source.public_id = queue.target_key AND source.status = 'published'
                         WHERE queue.target_type = 'entry'
                           AND queue.status IN ('pending','processing','failed')"
                    );
                    $draftBuildFailed = (int) $draftBuildCheck->fetchColumn() > 0;
                    $languageSync = cms_multilingual_sync_published_html_to_github($translationDb, 500, 'send');
                    $draftSyncFailed = ($languageSync['failed'] ?? []) !== [];
                } else {
                    // Shared-only locale orders do not depend on any page HTML draft or source-file sync.
                    $translationBuild = ['processed' => 0, 'failed' => 0, 'remaining' => 0];
                    $languageSync = ['synced' => [], 'failed' => []];
                    $draftBuildFailed = false;
                    $draftSyncFailed = false;
                }
                if ($draftBuildFailed || $draftSyncFailed) {
                    $languageNotices = ['published' => [], 'unchanged' => [], 'failed' => ['drafts-not-ready']];
                } else {
                    $languageNotices = cms_multilingual_publish_queued_translation_notices($translationDb, 500);
                }
                $publishedNotices = count($languageNotices['published'] ?? []);
                $failedNotices = count($languageNotices['failed'] ?? []);
                $notice = 'ارسال مستقل ترجمه انجام شد؛ ' . $publishedNotices . ' اعلان ثبت شد، '
                    . count($languageNotices['unchanged'] ?? []) . ' مورد بدون تغییر و '
                    . $failedNotices . ' مورد ناموفق بود. پردازش صف چندزبانه: '
                    . (int) ($translationBuild['processed'] ?? 0) . ' انجام‌شده، '
                    . (int) ($translationBuild['failed'] ?? 0) . ' ناموفق، '
                    . (int) ($translationBuild['remaining'] ?? 0) . ' باقی‌مانده؛ همگام‌سازی HTML: '
                    . count($languageSync['synced'] ?? []) . ' ارسال، '
                    . count($languageSync['failed'] ?? []) . ' ناموفق.'
                    . (($draftBuildFailed || $draftSyncFailed)
                        ? ' سفارش تجمیعی منتشر نشد؛ تا آماده‌شدن همه پیش‌نویس‌های خصوصی و فایل‌های موقت GitHub هیچ سفارشی ارسال نمی‌شود.'
                        : '');
                $ajaxExtra = [
                    'published_count' => $publishedNotices,
                    'failed_count' => $failedNotices,
                    'has_more' => $failedNotices === 0 && $publishedNotices > 0,
                ];
                cms_security_audit_log(
                    'github_translation_notices_published',
                    (string) $actor['username'],
                    filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null,
                    ['published' => $publishedNotices, 'failed' => $failedNotices]
                );
            } catch (Throwable $translationPublishError) {
                error_log('Manual translation-only GitHub send failed: ' . get_class($translationPublishError));
                throw new RuntimeException('ارسال مستقل سفارش‌های ترجمه ناموفق بود؛ هیچ سفارش سئو یا ماژول دیگری در این عملیات ارسال نشد.', 0, $translationPublishError);
            }
        } elseif ($action === 'publish_queued_orders') {
            // This action is reserved for non-translation orders. Translation notices
            // have a dedicated action so SEO and other modules cannot be coupled to them.
            if (function_exists('set_time_limit')) @set_time_limit(90);
            $languageSyncSummary = '';
            // In manual mode, the send button also advances the durable content
            // automation outbox. This keeps SEO and other content-order creation usable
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
            $notice .= $languageSyncSummary;
            if ($publishedCount === 0 && $failedCount === 0 && $remaining !== []) $notice = 'سفارش‌های باقی‌مانده در حال پردازش یا نیازمند بررسی هستند؛ کمی بعد دوباره تلاش کنید.';
            elseif ($publishedCount === 0 && $failedCount === 0 && !$hasMore && $languageSyncSummary === '') $notice = 'سفارش آماده‌ای برای ارسال به GitHub وجود ندارد.';
        } elseif ($action === 'refresh_all_orders') {
            if (function_exists('set_time_limit')) @set_time_limit(300);
            $languageSyncSummary = '';
            try {
                require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
                $translationDb = cms_auth_db();
                $languageSync = ['pulled' => [], 'synced' => []];
                try {
                    $languageSync = cms_multilingual_sync_published_html_to_github($translationDb, 500, 'receive');
                    $languageSyncSummary = ' همگام‌سازی HTML زبان‌ها: ' . count($languageSync['synced'] ?? [])
                        . ' ارسال، ' . count($languageSync['pulled'] ?? []) . ' دریافت.';
                } catch (Throwable $languageHtmlReceiveError) {
                    $languageSyncSummary = ' دریافت HTML صفحه‌ها ناموفق بود؛ ترجمه‌های مشترک مستقل از این خطا بررسی می‌شوند.';
                    error_log('Manual multilingual HTML receive failed: ' . get_class($languageHtmlReceiveError));
                }
                try {
                    $sharedDeliverySync = cms_multilingual_receive_shared_translation_deliveries($translationDb, 100);
                    if ((int) ($sharedDeliverySync['checked'] ?? 0) > 0 || ($sharedDeliverySync['failed'] ?? []) !== []) {
                        $languageSyncSummary .= ' تحویل اجزای مشترک: '
                            . (int) ($sharedDeliverySync['imported'] ?? 0) . ' ترجمه ثبت، '
                            . (int) ($sharedDeliverySync['unchanged'] ?? 0) . ' بدون تغییر، '
                            . (int) ($sharedDeliverySync['deleted'] ?? 0) . ' فایل تحویل مصرف‌شده، '
                            . count($sharedDeliverySync['failed'] ?? []) . ' خطا.'
                            . ' سفارش تجمیعی: ' . (int) ($sharedDeliverySync['orders_updated'] ?? 0) . ' به‌روزرسانی، '
                            . (int) ($sharedDeliverySync['orders_deleted'] ?? 0) . ' حذف پس از تکمیل، '
                            . (int) ($sharedDeliverySync['orders_unchanged'] ?? 0) . ' بدون تغییر.';
                    }
                } catch (Throwable $sharedDeliveryError) {
                    $sharedDeliverySync = ['imported' => 0, 'unchanged' => 0];
                    $languageSyncSummary .= ' دریافت ترجمه اجزای مشترک ناموفق بود؛ جزئیات در گزارش سرور ثبت شد.';
                    error_log('Manual shared translation delivery receive failed: ' . get_class($sharedDeliveryError));
                }
                if (count($languageSync['pulled'] ?? []) > 0
                    || (int) ($sharedDeliverySync['imported'] ?? 0) > 0
                    || (int) ($sharedDeliverySync['unchanged'] ?? 0) > 0) {
                    try {
                        $receiveBuild = cms_multilingual_process_queue($translationDb, 100);
                        cms_multilingual_build_locale_map($translationDb);
                        $languageSyncSummary .= ' پردازش پس از دریافت: '
                            . (int) ($receiveBuild['processed'] ?? 0) . ' انجام‌شده، '
                            . (int) ($receiveBuild['failed'] ?? 0) . ' ناموفق؛ نقشه زبان‌ها بازبینی شد.';
                    } catch (Throwable $receiveBuildError) {
                        $languageSyncSummary .= ' بازسازی خروجی پس از دریافت در صف باقی ماند؛ جزئیات در گزارش سرور ثبت شد.';
                        error_log('Post-receive multilingual build failed: ' . get_class($receiveBuildError));
                    }
                }
            } catch (Throwable $languageDbError) {
                $languageSyncSummary = ' اتصال به پایگاه داده چندزبانه ناموفق بود؛ جزئیات در گزارش سرور ثبت شد.';
                error_log('Manual multilingual receive could not open database: ' . get_class($languageDbError));
            }
            cms_order_chatgpt_storage_bootstrap();
            $moduleState = cms_module_state_read();
            $modulesToSync = [];
            // SEO is a core service and is always included.
            $seoAdapter = dirname(__DIR__) . '/seo/order-chatgpt.php';
            if (!is_link($seoAdapter) && is_file($seoAdapter)) $modulesToSync['seo'] = $seoAdapter;
            // Optional order pipelines are included only when their modules are active.
            foreach (glob(dirname(__DIR__) . '/modules/*/order-chatgpt.php') ?: [] as $adapterPath) {
                $moduleName = basename(dirname($adapterPath));
                // Multilingual review is direct HTML and has no central order adapter.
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
            $notice = 'دریافت سفارش‌ها انجام شد. ' . $totalDownloaded . ' فایل دانلود و ' . $totalImported . ' مورد وارد شد؛ ' . $totalIgnored . ' مورد نادیده‌گرفته‌شده، ' . $totalDeferred . ' مورد معوق و ' . $totalReturned . ' مرجوعی ثبت شد. ' . $languageSyncSummary . ' ' . implode('؛ ', $results);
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
            $notice = 'توکن حساب ' . $result['account'] . ' به‌صورت رمزنگاری‌شده ذخیره شد؛ برای تأیید دسترسی مخزن خصوصی و شاخه تنظیم‌شده، «تست اتصال» را اجرا کنید.';
            cms_security_audit_log('github_connection_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'save_github_repository') {
            $repository = $_POST['github_repository'] ?? null;
            $branch = $_POST['github_branch'] ?? null;
            if (!is_string($repository) || !is_string($branch)) {
                throw new InvalidArgumentException('مخزن و شاخه GitHub معتبر نیستند.');
            }
            $savedRepository = cms_github_repository_settings_save($repository, $branch, true);
            $notice = 'مخزن خصوصی ' . $savedRepository['repository'] . ' و شاخه ' . $savedRepository['branch'] . ' ذخیره و دسترسی نوشتن آن‌ها تأیید شد.';
            cms_security_audit_log('github_repository_settings_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'test_github') {
            $result = cms_github_connection_test();
            $settings = cms_github_repository_settings();
            $notice = 'اتصال حساب، دسترسی نوشتن مخزن خصوصی ' . $settings['repository'] . ' و شاخه ' . $settings['branch'] . ' با موفقیت تأیید شد؛ حساب متصل: ' . $result['login'];
            cms_security_audit_log('github_connection_tested', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'disconnect_github') {
            if (($_POST['confirm_disconnect'] ?? '') !== 'yes') throw new InvalidArgumentException('برای قطع اتصال، تأیید صریح لازم است.');
            cms_github_connection_disconnect();
            $notice = 'توکن GitHub حذف شد. تنظیم مخزن و شاخه برای اتصال بعدی باقی می‌ماند.';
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
    && in_array(($action ?? ''), ['toggle_github_connection', 'save_github', 'save_github_repository', 'test_github', 'disconnect_github'], true)) {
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
    if (in_array(($action ?? ''), ['refresh_all_orders'], true) && $error !== '' && !empty($partialProblems) && $notice !== '') {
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
$languageReviews = [];
$languageSharedReviewsByLocale = [];
$reviewDb = null;
try {
    // Dashboard reads only local state. Do not reconcile SEO or contact GitHub on GET.
    $orders = cms_order_chatgpt_local_orders();
    // Superseded/completed orders remain in private storage for audit, not in the active list.
    $orders = array_values(array_filter($orders, static fn(array $order): bool =>
        (($order['module'] ?? '') !== 'multilingual')
        && !(in_array(($order['status'] ?? ''), ['superseded', 'completed', 'cancelled', 'rejected'], true)
            || (in_array(($order['module'] ?? ''), ['content_studio', 'google_reports'], true) && ($order['status'] ?? '') === 'delivery_received')
            || ($order['queue_status'] ?? '') === 'completed')
    ));
    // Translation review is intentionally not an order-chatgpt JSON pipeline.
    // Read pending review state from the local database; no remote request occurs on page load.
    $multilingualService = dirname(__DIR__) . '/modules/multilingual/translation_service.php';
    if (!is_link($multilingualService) && is_file($multilingualService)) {
        require_once $multilingualService;
        try {
            $reviewDb = cms_auth_db();
            cms_multilingual_ensure_translation_notices_table($reviewDb);
            $reviewQuery = $reviewDb->query(
                "SELECT entry.source_content_id, entry.locale, entry.content_type, entry.slug, entry.status, entry.html_path,
                        source.title, source.slug AS source_slug, source.excerpt AS source_excerpt,
                        entry.source_hash, entry.source_meta_hash, source.source_hash AS current_source_hash,
                        CASE WHEN notice.source_fingerprint = SHA2(CONCAT(source.source_hash, CHAR(31),
                                  COALESCE(source.title, ''), CHAR(31), COALESCE(source.slug, ''), CHAR(31),
                                  COALESCE(source.excerpt, '')), 256)
                             THEN COALESCE(notice.status, 'pending') ELSE 'pending' END AS notice_status
                 FROM mod_multilingual_entries entry
                 INNER JOIN content_items source ON source.public_id = entry.source_content_id
                 INNER JOIN mod_multilingual_languages language
                   ON language.locale = entry.locale AND language.is_enabled = 1 AND language.is_source = 0
                 LEFT JOIN mod_multilingual_translation_notices notice
                   ON notice.source_content_id = entry.source_content_id AND notice.locale = entry.locale
                  AND notice.source_fingerprint = SHA2(CONCAT(source.source_hash, CHAR(31),
                      COALESCE(source.title, ''), CHAR(31), COALESCE(source.slug, ''), CHAR(31),
                      COALESCE(source.excerpt, '')), 256)
                 WHERE source.status = 'published'
                   AND (entry.status IN ('draft','review')
                        OR entry.source_hash <> source.source_hash
                        OR entry.source_meta_hash IS NULL
                        OR entry.source_meta_hash <> SHA2(CONCAT(COALESCE(source.title, ''), CHAR(31),
                             COALESCE(source.slug, ''), CHAR(31), COALESCE(source.excerpt, '')), 256)
                        OR (entry.pending_body_html_path IS NOT NULL AND entry.pending_body_html_path <> ''))
                 ORDER BY entry.locale, source.title"
            );
            $languageReviews = $reviewQuery->fetchAll(PDO::FETCH_ASSOC);

            // Include legacy published HTML whose database hashes look current but
            // whose file lacks the source-fingerprint marker. Without this local
            // check the Send button could remain disabled for exactly those pages.
            $legacyReviewQuery = $reviewDb->query(
                "SELECT entry.source_content_id, entry.locale, entry.content_type, entry.slug, entry.status, entry.html_path,
                        source.title, source.slug AS source_slug, source.excerpt AS source_excerpt,
                        entry.source_hash, entry.source_meta_hash, source.source_hash AS current_source_hash,
                        entry.excerpt, entry.equivalence_verified, entry.pending_body_html_path,
                        'pending' AS notice_status
                 FROM mod_multilingual_entries entry
                 INNER JOIN content_items source ON source.public_id = entry.source_content_id
                 INNER JOIN mod_multilingual_languages language
                   ON language.locale = entry.locale AND language.is_enabled = 1 AND language.is_source = 0
                 WHERE source.status = 'published'
                   AND entry.status = 'published'
                   AND entry.source_hash = source.source_hash
                   AND entry.source_meta_hash = SHA2(CONCAT(COALESCE(source.title, ''), CHAR(31),
                        COALESCE(source.slug, ''), CHAR(31), COALESCE(source.excerpt, '')), 256)
                   AND (entry.pending_body_html_path IS NULL OR entry.pending_body_html_path = '')
                 ORDER BY entry.locale, source.title"
            );
            foreach ($legacyReviewQuery->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
                $candidateSource = [
                    'public_id' => (string) ($candidate['source_content_id'] ?? ''),
                    'content_type' => (string) ($candidate['content_type'] ?? ''),
                    'title' => (string) ($candidate['title'] ?? ''),
                    'slug' => (string) ($candidate['source_slug'] ?? ''),
                    'excerpt' => (string) ($candidate['source_excerpt'] ?? ''),
                    'source_hash' => (string) ($candidate['current_source_hash'] ?? ''),
                ];
                if (cms_multilingual_translation_entry_needs_draft(
                    $candidate,
                    $candidateSource,
                    (string) ($candidate['locale'] ?? '')
                )) {
                    $languageReviews[] = $candidate;
                }
            }
            $missingEntryReviewQuery = $reviewDb->query(
                "SELECT source.public_id AS source_content_id, source.content_type, source.title,
                        source.slug AS source_slug, source.excerpt AS source_excerpt,
                        source.source_hash AS current_source_hash, language.locale,
                        'pending' AS notice_status
                 FROM content_items source
                 INNER JOIN mod_multilingual_languages language
                   ON language.is_enabled = 1 AND language.is_source = 0
                 LEFT JOIN mod_multilingual_entries entry
                   ON entry.source_content_id = source.public_id AND entry.locale = language.locale
                 WHERE source.status = 'published'
                   AND source.content_type IN ('page','article')
                   AND entry.id IS NULL
                 ORDER BY language.locale, source.title"
            );
            foreach ($missingEntryReviewQuery->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
                $languageReviews[] = [
                    'source_content_id' => (string) ($candidate['source_content_id'] ?? ''),
                    'locale' => (string) ($candidate['locale'] ?? ''),
                    'content_type' => (string) ($candidate['content_type'] ?? ''),
                    'slug' => (string) ($candidate['source_slug'] ?? ''),
                    'status' => 'missing',
                    'html_path' => '',
                    'title' => (string) ($candidate['title'] ?? ''),
                    'source_slug' => (string) ($candidate['source_slug'] ?? ''),
                    'source_excerpt' => (string) ($candidate['source_excerpt'] ?? ''),
                    'source_hash' => '',
                    'source_meta_hash' => '',
                    'current_source_hash' => (string) ($candidate['current_source_hash'] ?? ''),
                    'notice_status' => 'pending',
                ];
            }
        } catch (Throwable $reviewError) {
            error_log('Local multilingual review list unavailable: ' . get_class($reviewError));
        }
    }
} catch (Throwable $exception) {
    error_log('CMS ChatGPT order list unavailable: ' . get_class($exception) . ' / ' . $exception->getMessage());
    $error = $error !== '' ? $error : 'فهرست سفارش‌ها قابل خواندن نیست.';
}

$languageReviewsByLocale = [];
foreach ($languageReviews as $review) {
    $locale = (string) ($review['locale'] ?? '');
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1 || $locale === 'fa') continue;
    $languageReviewsByLocale[$locale][] = $review;
}
ksort($languageReviewsByLocale);
if ($reviewDb instanceof PDO && function_exists('cms_multilingual_shared_translation_review')) {
    foreach (cms_multilingual_languages($reviewDb) as $language) {
        $locale = (string) ($language['locale'] ?? '');
        if ($locale === '' || !empty($language['is_source']) || (int) ($language['is_enabled'] ?? 0) !== 1) continue;
        try {
            $sharedReviews = cms_multilingual_shared_translation_review($reviewDb, $locale);
            if ($sharedReviews !== []) $languageSharedReviewsByLocale[$locale] = $sharedReviews;
        } catch (Throwable $sharedReviewError) {
            error_log('Shared multilingual review list unavailable for ' . $locale . ': ' . get_class($sharedReviewError));
        }
    }
}
ksort($languageSharedReviewsByLocale);
$languageSharedWaitingCount = array_sum(array_map('count', $languageSharedReviewsByLocale));
$languageWaitingCount = count(array_filter($languageReviews, static fn(array $review): bool => ($review['notice_status'] ?? 'pending') !== 'sent'));
$languageReviewPromptLines = [
    '# دستورکار عمومی ترجمه HTML سایت',
    'مخزن و شاخه GitHub را از تنظیمات اتصال همین سایت تشخیص بده؛ نام مخزن یا شاخه سایت دیگری را حدس نزن. این دستورکار مستقل از نام و حوزه فعالیت هر سایت است.',
    'برای هر زبان فعال فقط یک سفارش تجمیعی با شناسه ثابت multilingual-[locale] در نظر بگیر؛ کد زبان را دقیقاً از همان زبان بردار، بنابراین شناسه‌هایی مانند multilingual-en، multilingual-ar، multilingual-ru، multilingual-fr-FR، multilingual-tr-TR و multilingual-zh-CN همگی معتبرند. همه موارد همان زبان را در فرایند کامل انجام بده و هیچ موردی را جا نینداز؛ انجام کار می‌تواند در چندین پاسخ و مرحله ادامه پیدا کند.',
    'فقط موارد فهرست‌شده در بخش موارد معوق را ترجمه یا به‌روزرسانی کن. برای هر زبان، فایل سفارش تجمیعی همان زبان را از مسیر GitHub درج‌شده کامل بخوان؛ این فایل می‌تواند شامل صفحات، مقاله‌ها و اجزای مشترک باشد. برای هر صفحه، دستور اختصاصی، اثرانگشت و هر دو مسیر مقصد را از همان سفارش استخراج کن. برای هر صفحه، HTML فارسی فعلی را کامل بخوان و فایل HTML موقت مقصد را دقیقاً از مسیر «فایل HTML مقصد برای ترجمه» باز کن؛ فقط همان فایل موقت را ویرایش کن. «مسیر انتشار مقصد» صرفاً مسیر نهایی مورد انتظار CMS است و محل ویرایش نیست. برای اجزای مشترک فقط فایل JSON تحویل با مسیر دقیق درج‌شده در سفارش را بساز؛ فایل‌های _shared HTML را مستقیم ویرایش نکن. اگر مبدأ یا فایل موقت مقصد در دسترس نیست، توقف کن و گزارش بده؛ فایل جدید در مسیر انتشار نساز و هیچ مسیر جایگزینی حدس نزن.',
    'مسیرهای published/... در سفارش نسبت به ریشه فایل‌های سایت هستند؛ در GitHub فایل را زیر پوشه واقعی ریشه همین سایت باز کن. اگر سایت داخل زیرپوشه مخزن قرار دارد، نام همان پوشه را از ساختار مخزن تشخیص بده و به ابتدای مسیر اضافه کن؛ مسیر را حدس نزن.',
    'در سفارش ممکن است دو مسیر متفاوت ببینی: «مسیر انتشار مقصد» با index.html مسیر نهایی صفحه است، اما «فایل HTML مقصد برای ترجمه» مسیر موقت کاری است. برای ویرایش، فایل موقت را دقیقاً از همان مسیر باز کن و آن را جابه‌جا یا تغییرنام نده. نامک نهایی صفحه را در نشانگر <!-- cms-translated-slug: ... --> به زبان مقصد تنظیم کن؛ اگر نامک موجود از قبل مناسب زبان مقصد است، همان را حفظ کن. CMS پس از دریافت و اعتبارسنجی، HTML را در پوشه‌ای با همان نامک منتشر می‌کند و مسیر قبلی را هدایت می‌کند. مسیر انتشار را خودت حدس نزن یا دستی جایگزین نکن.',
    'اگر هر بخشی از یک سکشن مانند hero تغییر کرده است، کل سکشن متناظر در HTML مقصد را با نسخه کامل همان سکشن از HTML فارسی فعلی جایگزین کن؛ patch چند متن یا چند تگ کافی نیست. تمام تگ‌ها، ترتیب عناصر، id، class، data-*، ویژگی‌ها، لینک‌ها، منابع رسانه‌ای و ساختار جدید سکشن باید از منبع فارسی تازه منتقل شوند. سپس همه متن‌های آن سکشن را ترجمه کن: متن قابل‌مشاهده، alt تصاویر، title، placeholder، aria-label، متن‌های دسترس‌پذیری، عنوان‌های SVG و هر ویژگی یا عنصر متنی دیگر. مقدار ویژگی data-translation-excerpt نیز باید به زبان مقصد ترجمه شود، اما نام ویژگی و ساختار آن ثابت بماند؛ CMS از آن برای ثبت چکیده ترجمه‌شده استفاده می‌کند. متن‌های غیرقابل‌مشاهده و کدها/شناسه‌های فنی را فقط در صورتی ترجمه کن که ماهیت متنیِ قابل‌نمایش، دسترس‌پذیر یا دادهٔ ترجمه‌ایِ مشخص‌شده داشته باشند. سکشن‌های بدون تغییر را دست‌نخورده نگه دار.',
    'هیچ ساختار، کلاس، شناسه، لینک، URL یا منبع رسانه‌ای را از خودت اختراع نکن. در سکشن تغییرکرده، ساختار و ویژگی‌ها را فقط عیناً از HTML فارسی فعلی منتقل کن؛ سکشن بدون تغییر را دست‌نخورده نگه دار. فقط lang و dir ریشه سند مقصد را متناسب با زبان مقصد تنظیم کن. URLها، لینک‌ها و منابع رسانه‌ای باید دقیقاً مطابق منبع فارسی فعلی باقی بمانند. هیچ متن فارسی نباید در متن قابل‌مشاهده، alt تصاویر یا ویژگی‌های متنی و دسترس‌پذیری مقصد باقی بماند. در برگه‌ها اولویت مطلق حفظ طول بصری متن فارسی و ابعاد طراحی است: ترجمه هر عنوان، توضیح، کارت، برچسب و مخصوصاً دکمه باید تا حد ممکن هم‌اندازه و هم‌طول متن فارسی باشد؛ تعداد خطوط، عرض و ارتفاع دکمه‌ها، شکست خطوط، ارتفاع سکشن‌ها و چیدمان نباید تغییر کند. اگر لازم شد برای حفظ اندازه، ترجمه را کوتاه‌تر و موجزتر بازنویسی کن، بدون حذف معنا یا اطلاعات ضروری. این محدودیت در برگه‌ها بسیار سخت‌گیرانه است. پس از ترجمه هر برگه، اگر امکان رندر یا مرورگر داری، فارسی و مقصد را در viewport یکسان مقایسه کن؛ دکمه‌ها و تیترها نباید خط اضافه بگیرند یا ابعادشان تغییر کند. اگر رندر ممکن نیست، طول متن و شکست خطوط را با دقت مقایسه کن و این محدودیت را گزارش کن. در مقالات آزادی بیشتری برای طول متن و جمله‌بندی داری، اما ساختار HTML و خوانایی را حفظ کن.',
    'این دستورکار برای هر سایت عمومی است و هیچ نام شرکت، نام برند، محصول، نشانی، شعار یا مشخصه تجاری ثابتی را از کد یا دستورکار فرض نکن. پیش از ترجمه، پوشه docs-brand را در پوشه ریشه همین سایت پیدا کن؛ اگر سایت در زیرپوشه مخزن قرار دارد، docs-brand نیز زیر همان پوشه است. فایل‌های مرتبط با هویت برند، نام رسمی شرکت، محصولات، اصطلاحات تخصصی، لحن و اطلاعات تماس را کامل بخوان. از docs-brand برای تشخیص نام صحیح برند/شرکت، واژه‌نامه و اصطلاحات استفاده کن؛ HTML فارسی فعلی همان صفحه مرجع محتوایی ترجمه است. اگر برای همان صفحه آرشیو دقیق در docs-brand وجود ندارد، آرشیو صفحه دیگری (مثلاً home) را جایگزین نکن. اسناد برند را برای افزودن، حذف یا اصلاح ادعاها، اعداد، مشخصات و متن منبع به کار نبر. اگر سندی درباره ادعایی تردید دارد، متن موجود در HTML را بدون تغییر معنایی ترجمه کن و آن تردید را جداگانه در گزارش خارج از ترجمه یادآوری کن؛ مگر کاربر صریحاً اصلاح محتوای صفحه را خواسته باشد. استثنای نام‌گذاری تأییدشده: عبارت اشتباه «وطن گستر» یا «وطن گستر ایرانیان پارسیان» را به‌عنوان نام شرکت در ترجمه مقصد تکرار نکن؛ مطابق docs-brand از «وطن گسترده ایرانیان» یا «گروه شرکت وطن گسترده ایرانیان پارسیان» استفاده کن و اگر منظور صرفاً برند تجاری است، «AkamPack» را به کار ببر. اگر docs-brand یا اطلاعات لازم برای نام‌گذاری در دسترس نیست، حدس نزن و موضوع را گزارش کن. کدهای فنی، واحدها و مقادیر را دقیقاً مطابق منبع حفظ کن. در متن همه زبان‌های مقصد از رقم لاتین 0 تا 9 استفاده کن؛ به‌ویژه در انگلیسی و روسی تبدیل رقم به شکل محلی ممنوع است. در متن عربی، کدهای لاتین فنی مانند PE، LDPE، LLDPE و HDPE را با فاصله از واژه‌های عربی جدا نگه دار و ترتیب و حروف آن‌ها را تغییر نده. هیچ استاندارد، گواهی یا ادعای جدیدی اضافه نکن.',
    'نشانگر اثرانگشت منبع هر صفحه را با نام فنی و مقدار دقیق درج‌شده در سفارش همان صفحه، در ابتدای فایل HTML موقت مقصد حفظ یا به‌روز کن؛ نام یا مقدار آن را تغییر نده، حدس نزن، حذف نکن و بین صفحات یا زبان‌ها جابه‌جا نکن.',
    'با حوصله، مرحله‌ای و با دقت کار کن؛ سرعت را فدای کیفیت نکن و تلاش نکن همه صفحات را در یک پاسخ یا یک مرحله تمام کنی. می‌توانی کار را به تعداد زیادی مرحله تقسیم کنی، مثلاً «مرحله 1 از 20 تمام شد»، سپس در مراحل بعدی ادامه بدهی. در هر مرحله فقط تعداد صفحاتی را انجام بده که امکان بررسی دقیق ساختار، ترجمه همه متن‌ها و کنترل کیفیتشان وجود دارد. پس از هر مرحله پیشرفت، فایل‌های انجام‌شده، باقی‌مانده و هر مانع را شفاف گزارش کن. قبل از اعلام اتمام، همه صفحات و همه متن‌ها از جمله alt و ویژگی‌های دسترس‌پذیری را بازبینی کن.',
    'اجزای مشترک سربرگ، منو، پابرگ و متن‌های عمومی از ترجمه‌های تأییدشده SQL ساخته می‌شوند؛ فایل‌های published/{locale}/_shared/header.html و footer.html را مستقیماً ویرایش نکن. برای موارد مشترکِ فهرست‌شده، یک فایل تحویل JSON جداگانه فقط در مسیر دقیق اعلام‌شده برای همان زبان بساز یا به‌روزرسانی کن؛ این فایل سفارش جدید یا HTML منتشرشده نیست. کلید component_key و source_hash را دقیق حفظ کن و همه موارد معوق همان زبان را در یک بسته کامل قرار بده. CMS پس از اعتبارسنجی و ثبت موفق، فایل تحویل را از GitHub حذف می‌کند. هیچ فایل، سفارش یا وضعیت انتشاری دیگری نساز یا تغییر نده.',
    '',
    'زبان فارسی و عربی RTL هستند؛ انگلیسی، روسی و سایر زبان‌های غیر RTL باید LTR باشند. ویژگی lang و dir سند مقصد را متناسب با زبان تنظیم کن. SEO خارج از این فرایند است.',
    '',
    '## موارد نیازمند ترجمه یا به‌روزرسانی'
];
$languageLocaleNames = ['en' => 'انگلیسی', 'ar' => 'عربی', 'ru' => 'روسی', 'zh-CN' => 'چینی', 'fr-FR' => 'فرانسوی', 'tr-TR' => 'ترکی'];
$promptLocales = array_values(array_unique(array_merge(
    array_keys($languageReviewsByLocale),
    array_keys($languageSharedReviewsByLocale)
)));
sort($promptLocales);
foreach ($promptLocales as $locale) {
    $reviews = $languageReviewsByLocale[$locale] ?? [];
    $sharedReviews = $languageSharedReviewsByLocale[$locale] ?? [];
    $languageReviewPromptLines[] = '';
    $languageReviewPromptLines[] = '### ' . ($languageLocaleNames[$locale] ?? $locale) . ' · سفارش multilingual-' . $locale;
    $languageReviewPromptLines[] = 'فایل سفارش تجمیعی در GitHub: sites/' . (defined('CMS_SITE_ID') ? CMS_SITE_ID : '[site-id]')
        . '/translation-notices/multilingual-' . $locale . '.txt';
    if ($reviews === []) {
        $languageReviewPromptLines[] = 'این سفارش فقط اجزای مشترک دارد و فایل سفارش همچنان مرجع اصلی کلیدها، هش‌ها و مسیر تحویل است.';
    }
    foreach ($reviews as $review) {
        $type = (string) ($review['content_type'] ?? '') === 'article' ? 'article' : 'page';
        $sourceSlug = (string) ($review['source_slug'] ?? '');
        $sourcePath = function_exists('cms_multilingual_content_html_path')
            ? cms_multilingual_content_html_path('fa', $type, $sourceSlug)
            : 'published/fa/' . ($type === 'article' ? 'article/' : '') . $sourceSlug . '/index.html';
        $targetPath = (string) ($review['html_path'] ?? '');
        $draftPath = function_exists('cms_multilingual_content_translation_file_path')
            ? cms_multilingual_content_translation_file_path($locale, $type, (string) ($review['slug'] ?? '')) : '';
        $sourceFingerprint = hash('sha256', implode("\x1f", [
            (string) ($review['current_source_hash'] ?? ''),
            (string) ($review['title'] ?? ''),
            $sourceSlug,
            (string) ($review['source_excerpt'] ?? ''),
        ]));
        $languageReviewPromptLines[] = '- عنوان: ' . (string) ($review['title'] ?? 'محتوای بدون عنوان')
            . ' | نوع: ' . ($type === 'article' ? 'مقاله' : 'برگه')
            . ' | شناسه محتوا: ' . (string) ($review['source_content_id'] ?? '')
            . ' | HTML فارسی: ' . $sourcePath
            . ' | مسیر انتشار مقصد: ' . $targetPath
            . ' | فایل HTML مقصد برای ترجمه: ' . $draftPath
            . ' | اثر انگشت منبع: ' . $sourceFingerprint
            . ' | وضعیت: ' . (($review['status'] ?? '') === 'draft' ? 'ترجمه اولیه' : 'منبع تغییر کرده؛ بازبینی و همگام‌سازی کامل سکشن‌های تغییرکرده');
    }
    if ($sharedReviews !== []) {
        $languageReviewPromptLines[] = cms_multilingual_shared_translation_notice_block($locale, $sharedReviews);
    }
}
$languageReviewPrompt = implode("\n", $languageReviewPromptLines);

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
$canPublishOtherOrders = $canPublishOrders;
$csrf = cms_csrf_token();
$postedAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$activeTab = in_array($postedAction, ['save_github', 'save_github_repository', 'test_github', 'disconnect_github', 'save_execution_mode'], true)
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
.github-module-summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:18px 0 22px}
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
@media(max-width:900px){.github-module-summary{grid-template-columns:repeat(2,minmax(0,1fr))}}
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
<div class="github-order-heading"><div class="github-order-title"><h2>سفارش‌ها</h2><span class="github-status github-execution-mode"><?= ($githubConfig['order_execution_mode'] ?? 'manual') === 'openai' ? 'روش خودکار' : 'روش دستی' ?></span></div><div class="github-actions"><form method="post" class="github-retry-form github-action-refresh"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="refresh_all_orders"><button type="submit" class="github-retry-button">دریافت سفارش‌ها</button></form><form method="post" class="github-retry-form github-action-translation"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="publish_translation_notices"><button type="submit" class="github-retry-button"<?= ($languageWaitingCount + $languageSharedWaitingCount) > 0 ? '' : ' disabled' ?>>ارسال فقط ترجمه‌ها</button></form><form method="post" class="github-retry-form github-action-translation-receive"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="receive_translation_deliveries"><button type="submit" class="github-retry-button">دریافت فقط ترجمه‌ها</button></form><form method="post" class="github-retry-form github-action-publish"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="publish_queued_orders"><input type="hidden" name="prepare_shared_indexes" value="1"><button type="submit" class="github-retry-button"<?= $canPublishOtherOrders ? ' data-has-publishable="1"' : ' disabled' ?>>ارسال سفارش‌های دیگر</button></form></div></div>

<?php if (count($moduleCounts) > 0 || $languageReviewsByLocale !== [] || $languageSharedReviewsByLocale !== []): ?>
<div class="github-module-summary" aria-label="خلاصه سفارش‌ها بر اساس ماژول">
<?php $moduleSummaryIndex = 0; $renderLanguageSummaryCard = static function () use ($languageReviewPrompt, $languageReviewsByLocale, $languageSharedWaitingCount): void {
    $languageUnsentCount = 0;
    $languageSentCount = 0;
    foreach ($languageReviewsByLocale as $languageReviews) {
        foreach ($languageReviews as $languageReview) {
            if (($languageReview['notice_status'] ?? 'pending') === 'sent') {
                $languageSentCount++;
            } else {
                $languageUnsentCount++;
            }
        }
    }
    $languageUnsentCount += $languageSharedWaitingCount;
?>
<span class="github-module-summary-card"><strong><span>ترجمه محتوا</span><span class="github-chatgpt-prompt-wrap"><button type="button" class="github-chatgpt-prompt" data-chatgpt-prompt="<?= cms_escape($languageReviewPrompt) ?>" aria-label="کپی دستورکار و موارد ترجمه" title="کپی دستورکار و موارد ترجمه"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="8" y="8" width="13" height="13" rx="2"/><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h3"/></svg></button><span class="github-chatgpt-prompt-feedback" data-copy-feedback aria-live="polite" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>کپی شد</span></span></strong><span>نیازمند ترجمه: <?= $languageUnsentCount ?></span><span>سفارش ارسال‌شده: <?= $languageSentCount ?></span><span>تعداد اجزای مشترک معوق: <?= $languageSharedWaitingCount ?></span></span>
<?php }; ?>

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
$siteRepositoryFolder = basename(dirname(__DIR__));
$moduleSourcePath = $siteRepositoryFolder . '/' . ($promptActualModule === 'seo' ? 'seo/' : 'modules/' . $promptActualModule . '/');
$promptLines = [
    '# دستورکار انجام سفارش‌های CMS',
    '',
    'مخزن: ' . $repositorySettings['repository'],
    'شاخه: ' . $repositorySettings['branch'],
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
$siteRepositoryPrefix = $siteRepositoryFolder . '/';
$promptLines = array_map(
    static fn(string $line): string => str_replace('akampack/', $siteRepositoryPrefix, $line),
    $promptLines
);
$chatgptPrompt = implode("\n", $promptLines);
?>
<span class="github-module-summary-card"><strong><span><?= cms_escape($moduleCount['label']) ?></span><span class="github-chatgpt-prompt-wrap"><button type="button" class="github-chatgpt-prompt" data-chatgpt-prompt="<?= cms_escape($chatgptPrompt) ?>" aria-label="کپی متن سفارش‌ها و دستورکار این ماژول" title="کپی دستورکار و سفارش‌های موجود این ماژول"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="8" y="8" width="13" height="13" rx="2"/><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h3"/></svg></button><span class="github-chatgpt-prompt-feedback" data-copy-feedback aria-live="polite" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>کپی شد</span></span></strong><?php $orphanReturnedCount = count(array_filter($returnedPromptRecords, static fn(array $record): bool => !empty($record['orphan']))); $returnedDisplayCount = (int) $moduleCount['returned'] + $orphanReturnedCount; ?><?php if ($returnedDisplayCount > 0): ?><span class="github-returned-count">مرجوعی: <?= $returnedDisplayCount ?></span><?php else: ?><span>ارسال‌نشده: <?= (int) $moduleCount['unsent'] ?></span><?php endif; ?><span>ارسال‌شده: <?= (int) $moduleCount['sent'] ?></span></span>
<?php $moduleSummaryIndex++; if ($moduleSummaryIndex === 2) $renderLanguageSummaryCard(); ?>
<?php endforeach; ?>
<?php if ($moduleSummaryIndex < 2) $renderLanguageSummaryCard(); ?>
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
<?php if (!$visibleOrders && $languageReviews === []): ?><div class="github-empty">سفارش باز یا ناموفقی برای نمایش وجود ندارد.</div><?php else: ?>
<?php foreach ($languageReviewsByLocale as $locale => $localeReviews): ?>
<?php
$localeWaiting = count(array_filter($localeReviews, static fn(array $review): bool => ($review['notice_status'] ?? 'pending') !== 'sent'));
$localeStateClass = $localeWaiting > 0 ? 'unsent' : 'pending';
$localeStateLabel = $localeWaiting > 0 ? 'ارسال نشده' : 'ارسال شده';
$localeOrderId = 'multilingual-' . $locale;
$localeOrderDetailsCount = count($localeReviews);
$localeGithubUrl = '';
if (!empty($repositorySettings['repository'])) {
    $repoPartsForLocale = explode('/', (string) $repositorySettings['repository']);
    $localeGithubUrl = 'https://github.com/' . rawurlencode($repoPartsForLocale[0] ?? '') . '/'
        . rawurlencode($repoPartsForLocale[1] ?? '') . '/tree/'
        . rawurlencode((string) ($repositorySettings['branch'] ?? 'main')) . '/'
        . implode('/', array_map('rawurlencode', ['sites', (string) (defined('CMS_SITE_ID') ? CMS_SITE_ID : ''), 'translation-notices', 'multilingual-' . $locale . '.txt']));
}
?>
<article class="github-order">
<span class="github-order-icon" aria-hidden="true">↗</span>
<div class="github-order-copy">
<strong dir="ltr"><?= cms_escape($localeOrderId) ?></strong>
<small>سفارش ترجمه <?= cms_escape($languageLocaleNames[$locale] ?? strtoupper($locale)) ?> · <?= $localeOrderDetailsCount ?> مورد</small>
<details>
<summary>جزئیات کامل وضعیت (<?= $localeOrderDetailsCount ?> مورد)</summary>
<p><strong>شناسه سفارش:</strong> <span dir="ltr"><?= cms_escape($localeOrderId) ?></span></p>
<p><strong>نام فایل سفارش:</strong> <span dir="ltr"><?= cms_escape($localeOrderId . '.txt') ?></span></p>
<?php foreach ($localeReviews as $localeReview): ?>
<?php
$localeType = (string) ($localeReview['content_type'] ?? '') === 'article' ? 'article' : 'page';
$localeSourceSlug = (string) ($localeReview['source_slug'] ?? '');
$localeSourcePath = function_exists('cms_multilingual_content_html_path')
    ? cms_multilingual_content_html_path('fa', $localeType, $localeSourceSlug)
    : 'published/fa/' . $localeType . '/' . $localeSourceSlug . '/index.html';
?>
<div class="github-order-detail">
<strong><?= cms_escape((string) ($localeReview['title'] ?? 'محتوای بدون عنوان')) ?></strong>
<small><?= $localeType === 'article' ? 'مقاله' : 'برگه' ?> · <?= ($localeReview['notice_status'] ?? 'pending') === 'sent' ? 'اعلان قبلی ارسال شده؛ منبع نیازمند بازبینی مجدد' : 'در انتظار ترجمه یا به‌روزرسانی' ?></small>
<p><strong>HTML فارسی:</strong> <span dir="ltr"><?= cms_escape($localeSourcePath) ?></span></p>
<p><strong>HTML مقصد:</strong> <span dir="ltr"><?= cms_escape((string) ($localeReview['html_path'] ?? 'مسیر مقصد تعیین نشده')) ?></span></p>
</div>
<?php endforeach; ?>
</details>
</div>
<div class="github-order-side">
<span class="github-order-state <?= $localeStateClass ?>"><?= $localeStateLabel ?></span>
<?php if ($localeWaiting === 0 && $localeGithubUrl !== ''): ?><a class="github-order-view" href="<?= cms_escape($localeGithubUrl) ?>" target="_blank" rel="noopener noreferrer">مشاهده GitHub</a><?php endif; ?>
</div>
</article>
<?php endforeach; ?>
<?php foreach ($visibleOrders as $order): $state = (string) ($order['status'] ?? 'pending'); $stateLabel = ($state === 'pending' && !cms_order_chatgpt_commit_is_valid($order['github_commit'] ?? null)) ? 'ارسال تأییدنشده' : ($labels[$state] ?? $state); $module = (string) ($order['module'] ?? ''); $orderId=(string)($order['order_id']??''); $orderPath=is_string($order['order_path']??null)?(string)$order['order_path']:'';if(empty($order['is_returned_orphan'])&&!str_starts_with($orderPath, $siteRepositoryFolder . '/order-chatgpt/')&&!str_starts_with($orderPath,'.kaveh/'))$orderPath=cms_order_chatgpt_remote_directory($module,'orders').'/'.$orderId.'.json'; $repoParts=explode('/',(string)$repositorySettings['repository']); $orderUrl=$repositorySettings['repository']!==''&&$orderPath!==''?'https://github.com/'.rawurlencode($repoParts[0]??'').'/'.rawurlencode($repoParts[1]??'').'/blob/'.rawurlencode((string)$repositorySettings['branch']).'/'.implode('/',array_map('rawurlencode',explode('/',$orderPath))):''; $contentQueued=$state!=='returned'&&(!empty($order['local_outbox'])||in_array($state,['queued','send_failed'],true)); $canViewOrder=empty($order['is_returned_orphan'])&&$orderUrl!==''&&!$contentQueued&&!in_array($state,['failed'],true); ?>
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
