<?php
declare(strict_types=1);

require_once __DIR__ . '/order_chatgpt.php';
require_once __DIR__ . '/content_json.php';

/** Return the enabled non-source locales used by the content automation fingerprint. */
function cms_order_chatgpt_content_event_target_locales(PDO $pdo): array
{
    try {
        $locales = $pdo->query(
            'SELECT locale FROM mod_multilingual_languages
             WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale'
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable) {
        return [];
    }
    return array_values(array_map('strval', is_array($locales) ? $locales : []));
}

/** Build the canonical content revision fingerprint shared by enqueue and worker reconciliation. */
function cms_order_chatgpt_content_event_fingerprint(
    array $content,
    array $targetLocales,
    ?string $revisionKey = null
): array {
    $fingerprintInput = [
        'automation_version' => 4,
        'content_id' => (string) ($content['public_id'] ?? ''),
        'content_type' => (string) ($content['content_type'] ?? ''),
        'status' => (string) ($content['status'] ?? ''),
        'title' => (string) ($content['title'] ?? ''),
        'slug' => (string) ($content['slug'] ?? ''),
        'excerpt' => (string) ($content['excerpt'] ?? ''),
        'source_hash' => (string) ($content['source_hash'] ?? ''),
        'seo_title' => trim((string) ($content['seo_title'] ?? '')),
        'seo_description' => trim((string) ($content['seo_description'] ?? '')),
        'seo_keyword' => trim((string) ($content['seo_keyword'] ?? '')),
        'target_locales' => array_values(array_map('strval', $targetLocales)),
    ];
    if (is_string($revisionKey) && $revisionKey !== '') {
        $fingerprintInput['event_revision'] = substr($revisionKey, 0, 100);
    }
    $fingerprint = hash(
        'sha256',
        json_encode($fingerprintInput, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
    );
    return ['content' => $fingerprintInput, 'fingerprint' => $fingerprint];
}

/**
 * Durable local outbox for content automation.
 *
 * Content saves never call GitHub. The central CLI worker publishes these
 * events later, so editor requests remain fast and failures are retryable.
 */
/**
 * Serialize enqueue and processing for one immutable content revision.
 * Lock files are persistent: unlinking a lock file can split waiters across inodes.
 */
function cms_order_chatgpt_with_content_event_lock(string $contentId, string $fingerprint, callable $callback)
{
    if (!cms_content_json_id_is_valid($contentId)
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $fingerprint) !== 1) {
        throw new InvalidArgumentException('شناسه یا اثرانگشت قفل رویداد معتبر نیست.');
    }
    $lockDirectory = cms_order_chatgpt_private_root() . '/locks';
    if (is_link($lockDirectory) || !is_dir($lockDirectory)) {
        throw new RuntimeException('پوشه قفل رویدادها معتبر نیست.');
    }
    $lockPath = $lockDirectory . DIRECTORY_SEPARATOR . 'content-event-' . hash('sha256', $contentId . ':' . $fingerprint) . '.lock';
    $handle = cms_order_chatgpt_open_submit_lock($lockPath);
    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('دریافت قفل رویداد محتوا ممکن نشد.');
        }
        return $callback();
    } finally {
        @flock($handle, LOCK_UN);
        fclose($handle);
    }
}


/** Persist explicit publication authorization separately from routine reconciliation events. */
function cms_order_chatgpt_publication_marker_path(string $contentId): string
{
    if (!cms_content_json_id_is_valid($contentId)) throw new InvalidArgumentException('شناسه محتوای مجوز انتشار معتبر نیست.');
    cms_order_chatgpt_storage_bootstrap();
    $markerDirectory = cms_order_chatgpt_private_root() . '/events/publication-authorized';
    if (is_link(dirname($markerDirectory)) || is_link($markerDirectory)) throw new RuntimeException('مسیر مجوز انتشار امن نیست.');
    if (!is_dir($markerDirectory) && !@mkdir($markerDirectory, 0700, true) && !is_dir($markerDirectory)) throw new RuntimeException('ساخت فضای مجوز انتشار ممکن نشد.');
    if (is_link($markerDirectory)) throw new RuntimeException('پوشه مجوز انتشار نمی‌تواند symlink باشد.');
    return $markerDirectory . DIRECTORY_SEPARATOR . $contentId . '.json';
}

function cms_order_chatgpt_publication_marker_exists(string $contentId): bool
{
    try {
        $path = cms_order_chatgpt_publication_marker_path($contentId);
        if (is_link($path) || !is_file($path)) return false;
        $marker = cms_order_chatgpt_json_read($path);
        return ($marker['schema_version'] ?? null) === 1
            && ($marker['content_id'] ?? null) === $contentId
            && ($marker['authorized'] ?? null) === true;
    } catch (Throwable) {
        return false;
    }
}

function cms_order_chatgpt_publication_marker_store(string $contentId, string $fingerprint): void
{
    $path = cms_order_chatgpt_publication_marker_path($contentId);
    if (is_link($path)) throw new RuntimeException('فایل مجوز انتشار معتبر نیست.');
    cms_order_chatgpt_json_write($path, [
        'schema_version' => 1,
        'content_id' => $contentId,
        'authorized' => true,
        'publication_fingerprint' => $fingerprint,
        'updated_at' => gmdate(DATE_ATOM),
    ]);
}

function cms_order_chatgpt_publication_marker_clear(string $contentId): void
{
    $path = cms_order_chatgpt_publication_marker_path($contentId);
    clearstatcache(true, $path);
    $stat = @lstat($path);
    if ($stat === false) return;
    if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0100000) || is_link($path) || !@unlink($path)) {
        throw new RuntimeException('مجوز انتشار محتوای پیش‌نویس پاک نشد.');
    }
}

/** Decide whether an existing event may be reactivated by this enqueue source. */
function cms_order_chatgpt_content_event_should_reactivate(array $existingEvent, bool $allowFailedRetry, bool $allowSupersededPublicationRetry = false): bool
{
    $status = (string) ($existingEvent['status'] ?? '');
    if ($status === 'failed') return $allowFailedRetry;
    if ($status === 'processed') {
        $result = (string) ($existingEvent['result'] ?? '');
        if ($allowSupersededPublicationRetry && $result === 'superseded-by-newer-content-revision') return true;
        return in_array($result, [
            'waiting-for-seo',
            'waiting-for-seo-metadata',
            'waiting-for-seo-score-100',
            'no-enabled-target-languages',
        ], true);
    }
    if ($status === 'waiting') {
        return in_array((string) ($existingEvent['result'] ?? ''), ['multilingual-module-update-required-or-inactive'], true);
    }
    return false;
}
function cms_order_chatgpt_enqueue_content_event(PDO $pdo, string $contentId, ?string $revisionKey = null, bool $allowFailedRetry = true): array
{
    if (!cms_content_json_id_is_valid($contentId)) {
        throw new InvalidArgumentException('شناسه محتوای صف خودکار معتبر نیست.');
    }
    $statement = $pdo->prepare(
        'SELECT public_id, content_type, title, slug, excerpt, status, source_hash,
                seo_title, seo_description, seo_keyword, author_id
         FROM content_items WHERE public_id = :id LIMIT 1'
    );
    $statement->execute(['id' => $contentId]);
    $content = $statement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($content) || !in_array(($content['status'] ?? ''), ['draft', 'published'], true)) {
        return ['queued' => false, 'reason' => 'content-not-eligible'];
    }
    $targetLocales = cms_order_chatgpt_content_event_target_locales($pdo);
    $eventType = is_string($revisionKey) && str_starts_with($revisionKey, 'publication:')
        ? 'published_content'
        : (is_string($revisionKey) && str_starts_with($revisionKey, 'seo-delivery-')
            ? 'seo_delivery_applied'
            : (is_string($revisionKey) && str_starts_with($revisionKey, 'translation-reconcile-')
                ? 'translation_reconcile'
                : (is_string($revisionKey) && str_starts_with($revisionKey, 'language-enabled:')
                    ? 'language_enabled'
                    : (is_string($revisionKey) && str_starts_with($revisionKey, 'seo-score-updated:')
                        ? 'seo_score_updated' : 'saved_content_changed'))));
    $targetLocale = $eventType === 'language_enabled' && is_string($revisionKey)
        ? substr($revisionKey, strlen('language-enabled:')) : '';
    $fingerprintData = cms_order_chatgpt_content_event_fingerprint($content, $targetLocales, $revisionKey);
    $fingerprintInput = $fingerprintData['content'];
    $fingerprint = $fingerprintData['fingerprint'];
    cms_order_chatgpt_storage_bootstrap();
    $directory = cms_order_chatgpt_private_root() . '/events/content';
    if (is_link(dirname($directory)) || is_link($directory)) {
        throw new RuntimeException('مسیر صف رویدادهای محتوا امن نیست.');
    }
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت صف رویدادهای محتوا ممکن نشد.');
    }
    $path = $directory . DIRECTORY_SEPARATOR . $contentId . '-' . $fingerprint . '.json';
    return cms_order_chatgpt_with_content_event_lock($contentId, $fingerprint, static function () use (
        $path, $contentId, $fingerprint, $fingerprintInput, $revisionKey, $content, $eventType, $targetLocale, $allowFailedRetry
    ): array {
        if ($eventType === 'published_content') {
            cms_order_chatgpt_publication_marker_store($contentId, $fingerprint);
        } elseif (($content['status'] ?? '') !== 'published') {
            cms_order_chatgpt_publication_marker_clear($contentId);
        }
        if (is_file($path) && !is_link($path)) {
            $existingEvent = cms_order_chatgpt_json_read($path);
            if (cms_order_chatgpt_content_event_should_reactivate($existingEvent, $allowFailedRetry, $eventType === 'published_content')) {
                $existingEvent['status'] = 'pending';
                $existingEvent['attempts'] = 0;
                unset($existingEvent['last_error']);
                $existingEvent['updated_at'] = gmdate(DATE_ATOM);
                cms_order_chatgpt_json_write($path, $existingEvent);
                return ['queued' => true, 'duplicate' => false, 'retried' => true, 'fingerprint' => $fingerprint];
            }
            return ['queued' => true, 'duplicate' => true, 'fingerprint' => $fingerprint];
        }
        cms_order_chatgpt_json_write($path, [
            'schema_version' => 1,
            'event_type' => $eventType,
            'target_locale' => $targetLocale,
            'content_id' => $contentId,
            'fingerprint' => $fingerprint,
            'content' => $fingerprintInput,
            'actor_id' => max(1, (int) ($content['author_id'] ?? 1)),
            'status' => 'pending',
            'created_at' => gmdate(DATE_ATOM),
            'updated_at' => gmdate(DATE_ATOM),
        ]);
        return ['queued' => true, 'duplicate' => false, 'fingerprint' => $fingerprint];
    });
}

/**
 * Reconcile every currently published page/article into the durable event outbox.
 *
 * This repairs installations where publication hooks were absent, interrupted,
 * or deployed before the automation worker existed. The normal content fingerprint
 * makes repeated scans idempotent and lets a changed source revision create a new event.
 */
function cms_order_chatgpt_reconcile_published_content_events(PDO $pdo, bool $force = false, int $limit = 50): array
{
    if ($pdo->inTransaction() || $limit < 1 || $limit > 500) {
        throw new InvalidArgumentException('بازبینی صف ترجمه نباید داخل تراکنش اجرا شود و اندازه دسته باید معتبر باشد.');
    }
    $privateRoot = cms_order_chatgpt_private_root();
    $lockPath = $privateRoot . '/locks/published-content-reconcile-v3.lock';
    $statePath = $privateRoot . '/locks/published-content-reconcile-v3.json';
    $handle = cms_order_chatgpt_open_submit_lock($lockPath);
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return ['status' => 'already-running', 'scanned' => 0, 'queued' => 0, 'duplicates' => 0,
            'failed' => [], 'cycle_complete' => false, 'after_id' => 0, 'limit' => $limit];
    }
    try {
        $now = time();
        $state = ['schema_version' => 1, 'last_run_at' => 0, 'after_id' => 0];
        if (is_link($statePath)) {
            throw new RuntimeException('فایل وضعیت بازبینی محتوای منتشرشده نمی‌تواند symlink باشد.');
        }
        if (is_file($statePath)) {
            try {
                $saved = cms_order_chatgpt_json_read($statePath);
                if (($saved['schema_version'] ?? null) === 1) {
                    $state['last_run_at'] = max(0, (int) ($saved['last_run_at'] ?? 0));
                    $state['after_id'] = max(0, (int) ($saved['after_id'] ?? 0));
                }
            } catch (Throwable $stateError) {
                error_log('Published content reconciliation cursor was reset: ' . get_class($stateError));
            }
        }
        if (!$force && $state['last_run_at'] > 0 && $now < $state['last_run_at'] + 60) {
            return ['status' => 'throttled', 'scanned' => 0, 'queued' => 0, 'duplicates' => 0,
                'failed' => [], 'cycle_complete' => false, 'after_id' => $state['after_id'], 'limit' => $limit];
        }

        // Scan only a bounded slice. Publication/save hooks enqueue immediately;
        // this cursor is the low-priority repair path for missed historical events.
        $statement = $pdo->prepare(
            "SELECT id, public_id
             FROM content_items
             WHERE id > :after_id AND status = 'published'
               AND content_type IN ('page', 'article')
             ORDER BY id ASC
             LIMIT :row_limit"
        );
        $statement->bindValue(':after_id', $state['after_id'], PDO::PARAM_INT);
        $statement->bindValue(':row_limit', $limit, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $scanned = 0;
        $queued = 0;
        $duplicates = 0;
        $failed = [];
        $lastId = $state['after_id'];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $lastId = max($lastId, (int) ($row['id'] ?? 0));
            $contentId = (string) ($row['public_id'] ?? '');
            $scanned++;
            try {
                $result = cms_order_chatgpt_enqueue_content_event(
                    $pdo,
                    $contentId,
                    'translation-reconcile-per-locale-v3',
                    false
                );
                if (!empty($result['queued']) && empty($result['duplicate'])) {
                    $queued++;
                } elseif (!empty($result['duplicate'])) {
                    $duplicates++;
                }
            } catch (Throwable $exception) {
                $failed[] = [
                    'content_id' => $contentId,
                    'message' => substr($exception->getMessage(), 0, 500),
                ];
                error_log('Published content automation reconciliation failed for ' . $contentId . ': ' . get_class($exception));
            }
        }
        $cycleComplete = count($rows) < $limit;
        $state['last_run_at'] = $now;
        $state['after_id'] = $cycleComplete ? 0 : $lastId;
        cms_order_chatgpt_json_write($statePath, $state);
        return [
            'status' => 'reconciled',
            'scanned' => $scanned,
            'queued' => $queued,
            'duplicates' => $duplicates,
            'failed' => $failed,
            'cycle_complete' => $cycleComplete,
            'after_id' => $state['after_id'],
            'limit' => $limit,
        ];
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** Validate the durable event envelope before either queue selection or locked processing. */
function cms_order_chatgpt_content_event_is_processable(array $event): bool
{
    return ($event['schema_version'] ?? null) === 1
        && in_array(($event['event_type'] ?? ''), [
            'saved_content_changed',
            'published_content',
            'seo_delivery_applied',
            'translation_reconcile',
            'language_enabled',
            'seo_score_updated',
        ], true)
        && !in_array(($event['status'] ?? ''), ['processed', 'failed'], true)
        && is_string($event['content_id'] ?? null)
        && cms_content_json_id_is_valid($event['content_id'])
        && is_string($event['fingerprint'] ?? null)
        && preg_match('/\A[a-f0-9]{64}\z/D', $event['fingerprint']) === 1;
}

/** Process a bounded batch of durable events from the CLI worker or explicit admin action. */
function cms_order_chatgpt_process_auto_events(PDO $pdo, int $limit = 50, bool $forceReconcile = false): array
{
    if ($limit < 1 || $limit > 200 || $pdo->inTransaction()) {
        throw new InvalidArgumentException('محدوده پردازش صف خودکار معتبر نیست.');
    }
    // Bootstrap storage before checking the event directory: an installation
    // with no prior content events must still be able to backfill its published pages.
    cms_order_chatgpt_storage_bootstrap();
    require_once dirname(__DIR__) . '/seo/order-chatgpt.php';
    $seoOrderReconciliation = ['superseded' => [], 'checked' => 0];
    try {
        $seoOrderReconciliation = cms_seo_reconcile_unsent_page_orders($pdo);
    } catch (Throwable $seoOrderError) {
        $seoOrderReconciliation['error'] = substr($seoOrderError->getMessage(), 0, 500);
        error_log('Unsent complete-page SEO orders could not be reconciled: ' . get_class($seoOrderError));
    }
    $reconciliation = ['scanned' => 0, 'queued' => 0, 'duplicates' => 0, 'failed' => []];
    try {
        $reconciliation = cms_order_chatgpt_reconcile_published_content_events($pdo, $forceReconcile);
    } catch (Throwable $reconciliationError) {
        error_log('Published content automation reconciliation could not complete: ' . get_class($reconciliationError));
        $reconciliation['failed'][] = ['content_id' => '', 'message' => substr($reconciliationError->getMessage(), 0, 500)];
    }
    $directory = cms_order_chatgpt_private_root() . '/events/content';
    if (is_link($directory) || !is_dir($directory)) {
        return ['processed' => 0, 'waiting' => 0, 'failed' => count($reconciliation['failed']), 'reconciliation' => $reconciliation, 'seo_order_reconciliation' => $seoOrderReconciliation];
    }
    require_once dirname(__DIR__) . '/seo/order-chatgpt.php';
    $multilingualAdapter = dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php';
    if (is_file($multilingualAdapter) && !is_link($multilingualAdapter)) {
        require_once $multilingualAdapter;
    }
    $moduleState = function_exists('cms_module_state_read') ? cms_module_state_read() : [];
    $multilingualManifest = function_exists('cms_module_manifest') ? cms_module_manifest('multilingual') : [];
    $multilingualReady = ($moduleState['multilingual']['status'] ?? '') === 'active'
        && is_string($moduleState['multilingual']['version'] ?? null)
        && is_string($multilingualManifest['version'] ?? null)
        && hash_equals((string) $multilingualManifest['version'], (string) $moduleState['multilingual']['version']);
    if ($multilingualReady && function_exists('cms_multilingual_create_auto_shared_chatgpt_orders')) {
        try {
            $actorQuery = $pdo->query("SELECT author_id FROM content_items WHERE status = 'published' ORDER BY id LIMIT 1");
            $sharedActorId = max(0, (int) $actorQuery->fetchColumn());
            if ($sharedActorId > 0) {
                $sharedOrders = cms_multilingual_create_auto_shared_chatgpt_orders($pdo, $sharedActorId);
                if (!empty($sharedOrders['failed'])) {
                    error_log('Some automatic multilingual shared-string orders could not be sent: ' . substr((string) json_encode($sharedOrders['failed'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 4000));
                }
            }
        } catch (Throwable $sharedOrderError) {
            error_log('Automatic multilingual shared-string order check failed: ' . get_class($sharedOrderError));
        }
    }
    $processed = 0;
    $waiting = 0;
    $failed = 0;
    $files = glob($directory . DIRECTORY_SEPARATOR . '*.json') ?: [];
    sort($files, SORT_STRING);
    $pendingFiles = [];
    foreach ($files as $candidatePath) {
        if (is_link($candidatePath) || !is_file($candidatePath)) continue;
        try {
            $candidateEvent = cms_order_chatgpt_json_read($candidatePath);
            if (cms_order_chatgpt_content_event_is_processable($candidateEvent)) {
                $pendingFiles[] = $candidatePath;
            }
        } catch (Throwable) {}
    }
    foreach (array_slice($pendingFiles, 0, $limit) as $path) {
        if (is_link($path) || !is_file($path)) continue;
        $eventLockContentId = '';
        $eventLockFingerprint = '';
        try {
            $lockPreview = cms_order_chatgpt_json_read($path);
            $eventLockContentId = is_string($lockPreview['content_id'] ?? null) ? $lockPreview['content_id'] : '';
            $eventLockFingerprint = is_string($lockPreview['fingerprint'] ?? null) ? $lockPreview['fingerprint'] : '';
            if (!cms_content_json_id_is_valid($eventLockContentId)
                || preg_match('/\\A[a-f0-9]{64}\\z/D', $eventLockFingerprint) !== 1) continue;
            cms_order_chatgpt_with_content_event_lock($eventLockContentId, $eventLockFingerprint, static function () use ($pdo, $path, &$processed, &$waiting, &$failed): void {
                try {
                    $event = cms_order_chatgpt_json_read($path);
            if (!cms_order_chatgpt_content_event_is_processable($event)) {
                return;
            }
            $stableWait = ($event['status'] ?? '') === 'waiting'
                && in_array(($event['result'] ?? ''), ['waiting-for-publication', 'waiting-for-seo-metadata', 'waiting-for-seo-score-100', 'multilingual-module-update-required-or-inactive'], true);
            if ($stableWait) {
                $lastWait = strtotime((string) ($event['updated_at'] ?? ''));
                if ($lastWait !== false && time() < $lastWait + 600) {
                    $waiting++;
                    return;
                }
            }
            $attempts = max(0, (int) ($event['attempts'] ?? 0));
            if ($attempts > 0) {
                $lastAttempt = strtotime((string) ($event['updated_at'] ?? ''));
                $delay = min(1800, 60 * (2 ** min(5, $attempts - 1)));
                if ($lastAttempt !== false && time() < $lastAttempt + $delay) {
                    $waiting++;
                    return;
                }
            }
            $lookup = $pdo->prepare(
                'SELECT public_id, content_type, title, slug, excerpt, status, published_at, source_hash,
                        seo_title, seo_description, seo_keyword, author_id
                 FROM content_items WHERE public_id = :id LIMIT 1'
            );
            $lookup->execute(['id' => $event['content_id']]);
            $current = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!is_array($current) || !in_array(($current['status'] ?? ''), ['draft', 'published'], true)) {
                $event['status'] = 'processed';
                $event['result'] = 'content-not-found-or-not-eligible';
            } else {
                $eventRevision = is_array($event['content'] ?? null)
                    && is_string($event['content']['event_revision'] ?? null)
                    ? $event['content']['event_revision']
                    : null;
                $currentFingerprint = cms_order_chatgpt_content_event_fingerprint(
                    $current,
                    cms_order_chatgpt_content_event_target_locales($pdo),
                    $eventRevision
                );
                if (!hash_equals((string) $event['fingerprint'], $currentFingerprint['fingerprint'])) {
                    $event['status'] = 'processed';
                    $event['result'] = 'superseded-by-newer-content-revision';
                    $event['updated_at'] = gmdate(DATE_ATOM);
                    cms_order_chatgpt_json_write($path, $event);
                    $processed++;
                    return;
                }
                if (($current['status'] ?? '') !== 'published') {
                    $event['status'] = 'waiting';
                    $event['result'] = 'waiting-for-publication';
                    $event['updated_at'] = gmdate(DATE_ATOM);
                    cms_order_chatgpt_json_write($path, $event);
                    $waiting++;
                    return;
                }

                // Articles always receive a full SEO review. Pages receive a metadata-only
                // order only when at least one of their three required SEO fields is missing.
                // A fully populated page skips SEO ordering and may proceed to translation.
                $eventType = (string) ($event['event_type'] ?? '');
                $shouldCreateSeoOrder = !in_array($eventType, ['seo_delivery_applied', 'language_enabled', 'seo_score_updated'], true)
                    && ($eventType !== 'translation_reconcile' || ($current['content_type'] ?? '') === 'page');
                if ($shouldCreateSeoOrder) {
                    $seoResult = cms_seo_create_auto_chatgpt_order(
                        $pdo,
                        $event['content_id'],
                        max(1, (int) ($current['author_id'] ?? 1))
                    );
                    $event['seo_result'] = (string) ($seoResult['status'] ?? 'seo-order-created');
                    $event['seo_order_id'] = (string) ($seoResult['order_id'] ?? '');
                    if (($seoResult['status'] ?? '') === 'order-state-unverified') {
                        throw new RuntimeException('وضعیت سفارش قبلی سئو در GitHub قابل تأیید نیست؛ رویداد برای تلاش مجدد نگه داشته شد.');
                    }
                }
                if (($event['event_type'] ?? '') === 'published_content') {
                    require_once dirname(__DIR__) . '/seo/review_service.php';
                    cms_seo_register_published_content(
                        $pdo,
                        $event['content_id'],
                        (string) ($current['published_at'] ?? ''),
                        max(1, (int) ($current['author_id'] ?? 1))
                    );
                }

                // Translation notifications are independent of SEO readiness and scores.
                // SEO-specific events never create translation work.
                if (!in_array($eventType, ['seo_delivery_applied', 'seo_score_updated'], true)) {
                    $moduleState = function_exists('cms_module_state_read') ? cms_module_state_read() : [];
                    $multilingualManifest = function_exists('cms_module_manifest') ? cms_module_manifest('multilingual') : [];
                    $multilingualReady = ($moduleState['multilingual']['status'] ?? '') === 'active'
                        && is_string($moduleState['multilingual']['version'] ?? null)
                        && is_string($multilingualManifest['version'] ?? null)
                        && hash_equals((string) $multilingualManifest['version'], (string) $moduleState['multilingual']['version']);
                    if ($multilingualReady) {
                        require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
                        $targetLocales = null;
                        if ($eventType === 'language_enabled') {
                            $targetLocale = is_string($event['target_locale'] ?? null) ? $event['target_locale'] : '';
                            if ($targetLocale === '') throw new RuntimeException('زبان هدف اعلان ترجمه معتبر نیست.');
                            $targetLocales = [$targetLocale];
                        }
                        $noticeResult = cms_multilingual_publish_translation_notices(
                            $pdo,
                            (string) $event['content_id'],
                            $targetLocales
                        );
                        $event['translation_notice_locales'] = $noticeResult['published'] ?? [];
                        $event['translation_notice_unchanged'] = $noticeResult['unchanged'] ?? [];
                        $event['result'] = 'translation-notices-published';
                    } else {
                        $event['result'] = 'multilingual-module-inactive; SEO processing completed';
                    }
                } else {
                    $event['result'] = 'seo-event-only; translation-notice-skipped';
                }
                $event['status'] = 'processed';
            }
            $event['updated_at'] = gmdate(DATE_ATOM);
                    cms_order_chatgpt_json_write($path, $event);
                    $waiting++;
                    return;
                }
                if (!function_exists('cms_multilingual_create_auto_chatgpt_orders_for_content')) {
                    throw new RuntimeException('سرویس خودکار سفارش ترجمه در دسترس نیست.');
                }
                $targetLocales = null;
                if ($eventType === 'language_enabled') {
                    $targetLocale = is_string($event['target_locale'] ?? null) ? $event['target_locale'] : '';
                    if ($targetLocale === '') throw new RuntimeException('زبان هدف رویداد فعال‌سازی معتبر نیست.');
                    $targetLocales = [$targetLocale];
                }
                $allowInitialCreation = $eventType === 'language_enabled'
                    || cms_order_chatgpt_publication_marker_exists((string)$event['content_id']);
                $result = cms_multilingual_create_auto_chatgpt_orders_for_content(
                    $pdo,
                    $event['content_id'],
                    max(1, (int) ($current['author_id'] ?? 1)),
                    $targetLocales,
                    $allowInitialCreation
                );
                if (in_array(($result['status'] ?? ''), ['waiting-for-seo-metadata', 'waiting-for-seo-score-100'], true)) {
                    $event['status'] = 'waiting';
                    $event['result'] = (string)$result['status'];
                    $event['updated_at'] = gmdate(DATE_ATOM);
                    cms_order_chatgpt_json_write($path, $event);
                    $waiting++;
                    return;
                }
                if (!empty($result['failed'])) {
                    throw new RuntimeException('ارسال سفارش ترجمه ناموفق بود؛ جزئیات: ' . substr((string) json_encode($result['failed'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 3000));
                }
                $event['result'] = (string) ($result['status'] ?? 'translation-checked');
                $event['order_ids'] = $result['created'] ?? [];
                $event['status'] = 'processed';
            }
            $event['updated_at'] = gmdate(DATE_ATOM);
            cms_order_chatgpt_json_write($path, $event);
            $processed++;
        } catch (Throwable $exception) {
            $failed++;
            try {
                $event = cms_order_chatgpt_json_read($path);
                $event['attempts'] = min(255, (int) ($event['attempts'] ?? 0) + 1);
                $event['last_error'] = substr($exception->getMessage(), 0, 1000);
                $event['updated_at'] = gmdate(DATE_ATOM);
                if ($event['attempts'] >= 10) $event['status'] = 'failed';
                cms_order_chatgpt_json_write($path, $event);
            } catch (Throwable $writeError) {
                error_log('Could not persist ChatGPT automation event failure: ' . get_class($writeError));
            }
                    error_log('ChatGPT content automation event failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
                }
            });
        } catch (Throwable $lockException) {
            $failed++;
            error_log('ChatGPT content automation event lock failed: ' . get_class($lockException));
        }
    }
    return ['processed' => $processed, 'waiting' => $waiting, 'failed' => $failed + count($reconciliation['failed']), 'reconciliation' => $reconciliation, 'seo_order_reconciliation' => $seoOrderReconciliation];
}
