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
$rebuildAllHtml = false;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--retry-failed') {
        $retryFailed = true;
        continue;
    }
    if ($argument === '--rebuild-all-html') {
        $rebuildAllHtml = true;
        continue;
    }
    if (preg_match('/\\A--limit=([0-9]{1,3})\\z/D', $argument, $match) !== 1) {
        fwrite(STDERR, "Usage: php bin/multilingual-worker.php [--limit=1..100] [--retry-failed] [--rebuild-all-html]\n");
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
    // Explicit full rebuild is used after changing the deployment URL prefix.
    // It refreshes every published source/translation document and the site chrome.
    if ($rebuildAllHtml) {
        cms_multilingual_queue_all_switcher_rebuilds($pdo, 'base-path-rebuild');
        $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
             VALUES ('site', 'source-chrome', 'fa', 'base-path-rebuild', 'pending')
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
        )->execute();
    }
    // Reconcile missing/stale published HTML before processing. This backfills
    // Persian pages on upgraded installations and repairs outputs after interrupted
    // deployments without requiring a manual database operation.
    if (!function_exists('cms_multilingual_queue_missing_source_html')) {
        require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
    }
    $reconciledJobs = cms_multilingual_queue_missing_source_html($pdo);
    $buildResult = $buildService($pdo, $limit);
    // The background worker is local-only: build static HTML and queue plain-text
    // notices. GitHub API calls are reserved for the dashboard's Send/Receive actions.
    $noticeFailures = 0;
    $queuedNoticeCount = 0;
    $unchangedNoticeCount = 0;
    $noticeSourceIds = is_array($buildResult['notice_source_ids'] ?? null)
        ? array_values(array_unique(array_filter($buildResult['notice_source_ids'], 'is_string'))) : [];
    // Backfill the notification for every published page/article on every run.
    // The notice path is unique per source and locale, so unchanged pages are
    // detected as unchanged while missing or stale notices are recreated.
    // This closes gaps left by older installs, interrupted queues and locale
    // activation that happened before all source HTML was synchronized.
    $allPublishedNoticeIds = $pdo->query(
        "SELECT public_id FROM content_items
         WHERE status = 'published' AND content_type IN ('page', 'article')
         ORDER BY content_type, slug, public_id"
    )->fetchAll(PDO::FETCH_COLUMN);
    $noticeSourceIds = array_values(array_unique(array_filter(
        array_merge($noticeSourceIds, $allPublishedNoticeIds),
        static fn ($sourceId): bool => is_string($sourceId) && $sourceId !== ''
    )));
    foreach ($noticeSourceIds as $noticeSourceId) {
        try {
            $noticeResult = cms_multilingual_publish_translation_notices($pdo, $noticeSourceId);
            if (!in_array($noticeResult['status'] ?? '', ['queued', 'not-published'], true)) {
                throw new RuntimeException('وضعیت صف اعلان ترجمه قابل تأیید نیست.');
            }
            $queuedNoticeCount += count($noticeResult['queued'] ?? []);
            $unchangedNoticeCount += count($noticeResult['unchanged'] ?? []);
        } catch (Throwable $noticeException) {
            error_log('Multilingual translation notice queue failed: ' . $noticeException->getMessage());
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
            "Multilingual local build queue: reconciled=%d processed=%d failed_this_run=%d failed_total=%d pending=%d; translation notices queued=%d unchanged=%d. GitHub sync is deferred to dashboard Send/Receive.\n",
            $reconciledJobs,
            (int) ($buildResult['processed'] ?? 0),
            (int) ($buildResult['failed'] ?? 0),
            $failedTotal,
            (int) ($buildResult['remaining'] ?? 0),
            $queuedNoticeCount,
            $unchangedNoticeCount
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
