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
        fwrite(STDERR, "Usage: php bin/multilingual-worker.php [--limit=1..100] [--retry-failed]\\n");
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
    $translationService = $GLOBALS['cms_module_services']['multilingual.translation.process_translation_jobs'] ?? null;
    if (!is_callable($buildService) || !is_callable($translationService)) {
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
        $pdo->exec(
            "DELETE failed FROM mod_multilingual_translation_jobs failed
             INNER JOIN mod_multilingual_translation_jobs active
               ON active.source_content_id = failed.source_content_id
              AND active.locale = failed.locale
              AND active.source_hash = failed.source_hash
              AND active.status IN ('pending','processing')
             WHERE failed.status = 'failed'"
        );
        $pdo->exec(
            "UPDATE mod_multilingual_translation_jobs
             SET status = 'pending', attempts = 0, last_error = NULL, updated_at = CURRENT_TIMESTAMP
             WHERE status = 'failed'"
        );
    }
    $buildResult = $buildService($pdo, $limit);
    $translationResult = $translationService($pdo, min($limit, 25));
    fwrite(
        STDOUT,
        sprintf(
            "Build queue: processed=%d failed=%d pending=%d\nTranslation queue: processed=%d failed=%d pending=%d provider=%s\n",
            (int) ($buildResult['processed'] ?? 0),
            (int) ($buildResult['failed'] ?? 0),
            (int) ($buildResult['remaining'] ?? 0),
            (int) ($translationResult['processed'] ?? 0),
            (int) ($translationResult['failed'] ?? 0),
            (int) ($translationResult['remaining'] ?? 0),
            !empty($translationResult['provider_configured']) ? 'configured' : 'not-configured'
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
