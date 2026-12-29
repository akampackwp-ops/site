<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);
require_once dirname(__DIR__) . '/app/bootstrap.php';
// CLI workers need the shared database accessor; auth.php defines cms_auth_db().
require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/module_manager.php';
require_once dirname(__DIR__) . '/app/order_chatgpt.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/order_chatgpt_automation.php';
require_once dirname(__DIR__) . '/app/openai.php';

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    fwrite(STDERR, "Kaveh CMS is not installed.\n");
    exit(1);
}

function cms_order_chatgpt_worker_run(): string
{
    cms_order_chatgpt_storage_bootstrap();
    $settings = cms_github_repository_settings();
    $connection = cms_github_connection_status();
    if (empty($connection['connected']) || $settings['repository'] === '') {
        return 'GitHub connection or repository is not configured';
    }
    if ((int) ($connection['api_retry_after'] ?? 0) > time()) {
        return 'GitHub retry cooldown is active; waiting until ' . gmdate(DATE_ATOM, (int) $connection['api_retry_after']);
    }

    $lockPath = cms_order_chatgpt_private_root() . '/worker.lock';
    if (is_link($lockPath)) throw new RuntimeException('ChatGPT worker lock path is not valid.');
    $lock = @fopen($lockPath, 'c+b');
    if (!is_resource($lock)) throw new RuntimeException('ChatGPT worker lock could not be opened.');
    if (PHP_OS_FAMILY !== 'Windows') @chmod($lockPath, 0600);
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return 'already-running';
    }

    try {
        $workerPdo = cms_auth_db();
        // Content automation now publishes plain-text translation notices;
        // the legacy multilingual JSON order pipeline is not executed here.
        try {
            $autoQueue = cms_order_chatgpt_process_auto_events($workerPdo, 50);
        } catch (Throwable $autoQueueError) {
            error_log('Content automation queue failed; continuing order sync: ' . get_class($autoQueueError));
            $autoQueue = ['processed' => 0, 'failed' => 1];
        }
        // SEO reconciliation runs only after translation notices have been published.
        // Its failures are isolated and cannot hold the content-notice queue.
        require_once dirname(__DIR__) . '/seo/order-chatgpt.php';
        try {
            $seoOrderReconciliation = cms_seo_reconcile_unsent_page_orders($workerPdo);
        } catch (Throwable $seoOrderReconciliationError) {
            error_log('SEO order reconciliation failed independently: ' . get_class($seoOrderReconciliationError));
            $seoOrderReconciliation = ['checked' => 0, 'superseded' => [], 'error' => 'failed'];
        }
        require_once dirname(__DIR__) . '/seo/review_service.php';
        try {
            $seoPeriodicReview = cms_seo_review_schedule_periodic(14);
        } catch (Throwable $periodicReviewError) {
            error_log('Periodic SEO review scheduling failed: ' . get_class($periodicReviewError));
            $seoPeriodicReview = ['status' => 'failed', 'due' => false];
        }
        try {
            $seoReviewQueue = cms_seo_process_review_queue($workerPdo, 3);
        } catch (Throwable $seoReviewQueueError) {
            error_log('SEO review queue failed; continuing order sync: ' . get_class($seoReviewQueueError));
            $seoReviewQueue = ['processed' => 0, 'failed' => 1];
        }
        // Local outbox publication is manual and only runs from /admin/github.php.
        $localQueue = ['published' => [], 'failed' => []];
        $executionMode = 'manual';
        $openaiSummary = ['processed' => 0, 'failed' => 0];
        try {
            $executionConfig = cms_github_config_read();
            $executionMode = (string)($executionConfig['order_execution_mode'] ?? 'manual');
            if ($executionMode === 'openai') {
                $aiConfig = cms_openai_config_read();
                if (!empty($aiConfig['enabled']) && !empty($aiConfig['tested_at'])) {
                    foreach (cms_order_chatgpt_local_orders() as $candidate) {
                        if ($openaiSummary['processed'] + $openaiSummary['failed'] >= 10) break;
                        if (!in_array(($candidate['status'] ?? ''), ['pending', 'queued'], true) || !empty($candidate['local_outbox'])) continue;
                        $moduleName = (string)($candidate['module'] ?? '');
                        $candidateId = (string)($candidate['order_id'] ?? '');
                        if (!cms_order_chatgpt_module_valid($moduleName) || !cms_order_chatgpt_id_valid($candidateId)) continue;
                        if (!in_array($moduleName, ['seo', 'content_studio', 'google_reports'], true)) continue;
                        if ($moduleName !== 'seo') {
                            $states = cms_module_state_read();
                            if (($states[$moduleName]['status'] ?? '') !== 'active') continue;
                        }
                        $retryAt = strtotime((string)($candidate['openai_retry_at'] ?? ''));
                        if ($retryAt !== false && $retryAt > time()) continue;
                        try {
                            cms_order_chatgpt_openai_execute($moduleName, $candidateId);
                            $openaiSummary['processed']++;
                        } catch (Throwable $openaiError) {
                            $attempts = max(1, (int)($candidate['openai_attempts'] ?? 0) + 1);
                            $terminal = $attempts >= 5;
                            cms_order_chatgpt_update_local_order($moduleName, $candidateId, [
                                'status' => $terminal ? 'failed' : 'pending',
                                'status_note' => 'OpenAI: ' . substr($openaiError->getMessage(), 0, 1200),
                                'openai_attempts' => $attempts,
                                'openai_retry_at' => $terminal ? null : gmdate(DATE_ATOM, time() + min(3600, 120 * (2 ** min(4, $attempts - 1)))),
                            ]);
                            $openaiSummary['failed']++;
                            error_log('OpenAI order execution failed for ' . $moduleName . '/' . $candidateId . ': ' . get_class($openaiError));
                        }
                    }
                }
            }
        } catch (Throwable $openaiQueueError) {
            error_log('OpenAI queue preparation failed; continuing order sync: ' . get_class($openaiQueueError));
            $openaiSummary['failed']++;
        }
        try {
            $orders = cms_order_chatgpt_local_orders();
        } catch (Throwable $localOrderIndexError) {
            error_log('Local order index read failed; discovering installed adapters and continuing sync: ' . get_class($localOrderIndexError));
            $orders = [];
        }
        $modules = [];
        foreach ($orders as $order) {
            $module = (string) ($order['module'] ?? '');
            if ($module !== 'multilingual' && cms_order_chatgpt_module_valid($module)) $modules[$module] = true;
        }
        // SEO is a core Kaveh service, not an optional module.
        $coreSeoDirectory = dirname(__DIR__) . '/seo';
        $coreSeoAdapter = $coreSeoDirectory . '/order-chatgpt.php';
        if (!is_link($coreSeoDirectory) && !is_link($coreSeoAdapter) && is_file($coreSeoAdapter)) {
            $modules['seo'] = true;
        }
        $moduleRoot = dirname(__DIR__) . '/modules';
        foreach (glob($moduleRoot . '/*/order-chatgpt.php') ?: [] as $adapterPath) {
            $moduleDirectory = dirname($adapterPath);
            $module = basename($moduleDirectory);
            if ($module !== 'multilingual' && !is_link($moduleDirectory) && !is_link($adapterPath) && cms_order_chatgpt_module_valid($module)) {
                $modules[$module] = true;
            }
        }
        $summary = [];
        foreach (array_keys($modules) as $module) {
            try {
                $moduleDirectory = $module === 'seo'
                    ? dirname(__DIR__) . '/seo'
                    : dirname(__DIR__) . '/modules/' . $module;
                $adapter = $moduleDirectory . '/order-chatgpt.php';
                if (is_link($moduleDirectory) || is_link($adapter) || (file_exists($adapter) && !is_file($adapter))) {
                    $summary[$module] = 'invalid adapter path';
                    continue;
                }
                if (is_file($adapter)) {
                    require_once $adapter;
                    $handler = 'cms_order_chatgpt_import_' . $module;
                    if (function_exists($handler)) {
                        $result = $handler();
                        $importedCount = count($result['imported'] ?? []);
                        $ignoredCount = count($result['ignored'] ?? []);
                        $deferredCount = count($result['deferred'] ?? []);
                        $failureCount = count($result['failures'] ?? []);
                        $syncErrorCount = count($result['sync_errors'] ?? []);
                        $revisionCreatedCount = count($result['revision_orders_created'] ?? []);
                        $revisionReturnedCount = count($result['revision_orders_returned'] ?? []);
                        foreach (($result['failures'] ?? []) as $failure) {
                            if (!is_array($failure)) continue;
                            $failureOrder = (string) ($failure['order_id'] ?? '');
                            $failureType = (string) ($failure['type'] ?? 'ImportFailure');
                            $failureMessage = substr((string) ($failure['message'] ?? 'unknown failure'), 0, 1000);
                            error_log('Kaveh ChatGPT import failure for ' . $module
                                . ($failureOrder !== '' ? '/' . $failureOrder : '')
                                . ' [' . $failureType . ']: ' . $failureMessage);
                        }
                        foreach (($result['sync_errors'] ?? []) as $syncError) {
                            if (!is_array($syncError)) continue;
                            error_log('Kaveh ChatGPT sync error for ' . $module . ': '
                                . substr((string) ($syncError['message'] ?? json_encode($syncError)), 0, 1000));
                        }
                        $summary[$module] = 'imported ' . $importedCount
                            . ', ignored ' . $ignoredCount
                            . ', deferred ' . $deferredCount
                            . ', failures ' . $failureCount
                            . ', sync errors ' . $syncErrorCount
                            . ', replacements created ' . $revisionCreatedCount
                            . ', old orders returned ' . $revisionReturnedCount;
                        continue;
                    }
                }
                $result = cms_order_chatgpt_sync_module($module);
                $summary[$module] = 'received ' . count($result['deliveries']) . ' delivery(s), updated ' . count($result['statuses']) . ' status(es)';
            } catch (Throwable $moduleError) {
                $moduleErrorMessage = substr($moduleError->getMessage(), 0, 1000);
                error_log('Kaveh ChatGPT module sync failed for ' . $module . ': '
                    . get_class($moduleError) . ' / ' . $moduleErrorMessage);
                $summary[$module] = 'failed: ' . get_class($moduleError) . ' / ' . $moduleErrorMessage;
            }
        }
        try {
            $seoContentChanges = cms_seo_process_auto_content_changes($workerPdo, 20);
        } catch (Throwable $seoAutoContentError) {
            error_log('SEO automatic content changes failed after order sync: ' . get_class($seoAutoContentError));
            $seoContentChanges = ['applied' => 0, 'needs_review' => 0, 'failed' => 1];
        }
        return 'mode ' . $executionMode . '; SEO auto-fixes ' . (int) ($seoContentChanges['applied'] ?? 0) . ' applied / ' . (int) ($seoContentChanges['needs_review'] ?? 0) . ' moved to review / ' . (int) ($seoContentChanges['failed'] ?? 0) . ' failed; SEO reviews ' . (int) ($seoReviewQueue['processed'] ?? 0) . ' queued / ' . (int) ($seoReviewQueue['failed'] ?? 0) . ' failed; OpenAI ' . (int)$openaiSummary['processed'] . ' delivered / ' . (int)$openaiSummary['failed'] . ' failed; auto events ' . (int) ($autoQueue['processed'] ?? 0) . ' processed, ' . (int) ($autoQueue['failed'] ?? 0) . ' failed; queued orders ' . count($localQueue['published'] ?? []) . ' published, ' . count($localQueue['failed'] ?? []) . ' failed; ' . ($summary === [] ? 'no local orders' : implode('; ', array_map(
            static fn(string $module, string $message): string => $module . ': ' . $message,
            array_keys($summary),
            array_values($summary)
        )));
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_order_chatgpt_worker_log(string $level, string $message): void
{
    $handle = null;
    $locked = false;
    try {
        $root = cms_order_chatgpt_private_root();
        $logDirectory = $root . '/logs';
        if (is_link($root) || is_link($logDirectory) || !is_dir($logDirectory)) {
            throw new RuntimeException('Private worker log directory is missing or unsafe.');
        }
        $path = $logDirectory . '/order-chatgpt-worker.log';
        if (is_link($path)) {
            throw new RuntimeException('Private worker log file is a symbolic link.');
        }
        $handle = @fopen($path, 'c+b');
        if (!is_resource($handle)) {
            $lastError = error_get_last();
            throw new RuntimeException('Private worker log could not be opened: ' . (string)($lastError['message'] ?? 'unknown filesystem error'));
        }
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Private worker log lock could not be acquired.');
        }
        $locked = true;
        $stat = fstat($handle);
        if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0100000)) {
            throw new RuntimeException('Private worker log is not a regular file.');
        }
        if ((int)($stat['size'] ?? 0) > 1048576 && !ftruncate($handle, 0)) {
            throw new RuntimeException('Private worker log rotation failed.');
        }
        if (fseek($handle, 0, SEEK_END) !== 0) {
            throw new RuntimeException('Private worker log seek failed.');
        }
        $line = gmdate(DATE_ATOM) . ' [' . strtoupper($level) . '] ' . str_replace(["\r", "\n"], ' ', $message) . PHP_EOL;
        $length = strlen($line);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($handle, substr($line, $offset));
            if (!is_int($written) || $written < 1) {
                $lastError = error_get_last();
                throw new RuntimeException('Private worker log write failed: ' . (string)($lastError['message'] ?? 'short write'));
            }
            $offset += $written;
        }
        if (!fflush($handle)) throw new RuntimeException('Private worker log flush failed.');
    } catch (Throwable $loggingError) {
        error_log('Kaveh ChatGPT worker log write failed: ' . get_class($loggingError) . ' / ' . $loggingError->getMessage());
    } finally {
        if (is_resource($handle)) {
            if ($locked) flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}

$workerStartedAt = microtime(true);
try {
    // Bootstrap the private log directory before writing the first-run heartbeat.
    cms_order_chatgpt_storage_bootstrap();
    cms_order_chatgpt_worker_log('start', 'Kaveh ChatGPT order worker started.');
    $workerResult = cms_order_chatgpt_worker_run();
    $workerDuration = round(microtime(true) - $workerStartedAt, 3);
    $workerMessage = 'Kaveh ChatGPT order worker finished in ' . $workerDuration . 's: ' . $workerResult;
    cms_order_chatgpt_worker_log('info', $workerMessage);
    fwrite(STDOUT, $workerMessage . PHP_EOL);
} catch (Throwable $exception) {
    $workerError = get_class($exception) . ' / ' . $exception->getMessage();
    cms_order_chatgpt_worker_log('error', 'Kaveh ChatGPT order worker failed: ' . $workerError);
    error_log('Kaveh ChatGPT order worker failed: ' . $workerError);
    fwrite(STDERR, "Kaveh ChatGPT order worker failed. Check the server error log.\n");
    exit(1);
}
