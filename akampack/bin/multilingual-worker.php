<?php
declare(strict_types=1);

/*
 * CLI-only worker for the optional multilingual module.
 * Schedule with cron/Task Scheduler; never expose this file through HTTP.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    fwrite(STDERR, "Kaveh is not installed.\n");
    exit(1);
}
if (PHP_VERSION_ID < 80500) {
    fwrite(STDERR, "PHP 8.5 or newer is required.\n");
    exit(1);
}

$limit = 20;
$retryFailed = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--retry-failed') {
        $retryFailed = true;
        continue;
    }
    if (preg_match('/\\A--limit=([0-9]{1,3})\\z/D', $argument, $match) !== 1) {
        fwrite(STDERR, "Usage: php bin/multilingual-worker.php [--limit=1..100] [--retry-failed]\n");
        exit(2);
    }
    $limit = (int) $match[1];
}
if ($limit < 1 || $limit > 100) {
    fwrite(STDERR, "Worker limit must be between 1 and 100.\n");
    exit(2);
}

$state = cms_module_state_read();
if (($state['multilingual']['status'] ?? null) !== 'active') {
    fwrite(STDOUT, "Multilingual module is not active; nothing to do.\n");
    exit(0);
}

$lockPath = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'security'
    . DIRECTORY_SEPARATOR . 'multilingual-worker.lock';
if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
    fwrite(STDERR, "Worker lock path is not a regular file.\n");
    exit(1);
}
$lock = @fopen($lockPath, 'c+b');
if (!is_resource($lock)) {
    fwrite(STDERR, "Could not open worker lock.\n");
    exit(1);
}
try {
    $opened = fstat($lock);
    clearstatcache(true, $lockPath);
    $named = @lstat($lockPath);
    if (!is_array($opened) || !is_array($named)
        || (($opened['mode'] & 0170000) !== 0100000)
        || (($named['mode'] & 0170000) !== 0100000)
        || $opened['dev'] !== $named['dev'] || $opened['ino'] !== $named['ino']
        || !@chmod($lockPath, 0600)) {
        throw new RuntimeException('Worker lock file identity or permissions are invalid.');
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fwrite(STDOUT, "Another multilingual worker is already running.\n");
        exit(0);
    }
    $buildService = $GLOBALS['cms_module_services']['multilingual.translation.process_queue'] ?? null;
    if (!is_callable($buildService)) {
        throw new RuntimeException('Multilingual worker services are not registered.');
    }
    $config = require dirname(__DIR__) . '/config.php';
    $pdo = cms_db($config);
    if ($retryFailed) {
        $pdo->exec(
            "DELETE failed FROM mod_multilingual_build_queue failed
             INNER JOIN mod_multilingual_build_queue active
               ON active.target_type = failed.target_type
              AND active.target_key = failed.target_key
              AND active.locale = failed.locale
              AND active.status IN ('pending','processing')
             WHERE failed.status = 'failed'"
        );
        $pdo->exec(
            "UPDATE mod_multilingual_build_queue
             SET status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP
             WHERE status = 'failed'"
        );
    }
    // Reconcile missing/stale published HTML before processing. This backfills
    // Persian pages on upgraded installations and repairs outputs after interrupted
    // deployments without requiring a manual database operation.
    if (!function_exists('cms_multilingual_queue_missing_source_html')) {
        require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
    }
    $reconciledJobs = cms_multilingual_queue_missing_source_html($pdo);
    $buildResult = $buildService($pdo, $limit);
    if (!function_exists('cms_multilingual_sync_published_html_to_github')) {
        require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
    }
    $githubSyncResult = cms_multilingual_sync_published_html_to_github($pdo, min(500, max(100, $limit * 5)));

    // Create review notices only after one batch sync has confirmed the Persian
    // source files in GitHub. This keeps GitHub API work bounded for large queues.
    $confirmedSourcePaths = array_merge(
        is_array($githubSyncResult['synced'] ?? null) ? $githubSyncResult['synced'] : [],
        is_array($githubSyncResult['unchanged'] ?? null) ? $githubSyncResult['unchanged'] : []
    );
    $noticeFailures = 0;
    $noticeSourceIds = is_array($buildResult['notice_source_ids'] ?? null)
        ? array_values(array_unique(array_filter($buildResult['notice_source_ids'], 'is_string'))) : [];
    foreach ($noticeSourceIds as $noticeSourceId) {
        try {
            $noticeResult = cms_multilingual_publish_translation_notices(
                $pdo,
                $noticeSourceId,
                null,
                $confirmedSourcePaths
            );
            if (!in_array($noticeResult['status'] ?? '', ['published', 'not-published'], true)) {
                throw new RuntimeException('وضعیت انتشار اعلان ترجمه قابل تأیید نیست.');
            }
        } catch (Throwable $noticeException) {
            error_log('Multilingual translation notice publish failed: ' . $noticeException->getMessage());
            try {
                cms_multilingual_queue_source_change($pdo, $noticeSourceId, 'translation-notice-retry');
            } catch (Throwable $queueException) {
                error_log('Multilingual translation notice retry enqueue failed: ' . $queueException->getMessage());
            }
            $noticeFailures++;
        }
    }
    $buildResult['failed'] = (int) ($buildResult['failed'] ?? 0) + $noticeFailures;
    $buildResult['remaining'] = (int) $pdo->query(
        "SELECT COUNT(*) FROM mod_multilingual_build_queue WHERE status = 'pending'"
    )->fetchColumn();

    // A newly received assistant-edited page becomes a published locale entry;
    // refresh the sitemap after the pull so it is discoverable immediately.
    if (function_exists('cms_multilingual_build_sitemap')) {
        cms_multilingual_build_sitemap($pdo);
    }
    // The service's failed count is limited to this batch; expose persisted failures too,
    // otherwise a queue with only failed rows can misleadingly look empty.
    $failedTotal = (int) $pdo->query(
        "SELECT COUNT(*) FROM mod_multilingual_build_queue WHERE status = 'failed'"
    )->fetchColumn();
    fwrite(
        STDOUT,
        sprintf(
            "Multilingual build queue: reconciled=%d processed=%d failed_this_run=%d failed_total=%d pending=%d; GitHub HTML synced=%d pulled=%d unchanged=%d deleted=%d. Translation notices are plain text.\n",
            $reconciledJobs,
            (int) ($buildResult['processed'] ?? 0),
            (int) ($buildResult['failed'] ?? 0),
            $failedTotal,
            (int) ($buildResult['remaining'] ?? 0),
            count($githubSyncResult['synced'] ?? []),
            count($githubSyncResult['pulled'] ?? []),
            count($githubSyncResult['unchanged'] ?? []),
            count($githubSyncResult['deleted'] ?? [])
        )
    );
} catch (Throwable $exception) {
    error_log('Multilingual CLI worker failed: ' . $exception->getMessage());
    fwrite(STDERR, "Multilingual worker failed; see the PHP error log.\n");
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
