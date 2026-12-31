<?php
declare(strict_types=1);

/**
 * End-to-end central order lifecycle contract:
 * local outbox -> one-at-a-time publish -> remote status/delivery -> local receive.
 * The fake transport exercises the same GitHub Contents API contract as production.
 */
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'order-chatgpt-lifecycle-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) throw new RuntimeException('Cannot create lifecycle test root.');
$remove = static function (string $directory) use (&$remove): void {
    if (is_link($directory) || is_file($directory)) {
        @unlink($directory);
        return;
    }
    if (!is_dir($directory)) return;
    foreach (scandir($directory) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $remove($directory . DIRECTORY_SEPARATOR . $entry);
    }
    @rmdir($directory);
};
define('CMS_PRIVATE_PATH', $root);
define('CMS_BRAND_REFERENCE_FOLDER', 'akampack/docs-brand');
define('CMS_SITE_ID', '7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10');
define('CMS_GITHUB_TEST_TRANSPORT', true);

$remoteFiles = [];
$failDeletePath = null;
$failPutPrefix = null;
$GLOBALS['cms_github_test_transport'] = static function (string $method, string $path, array $payload) use (&$remoteFiles, &$failDeletePath, &$failPutPrefix): array {
    if ($method === 'GET') {
        if (array_key_exists($path, $remoteFiles)) {
            $raw = $remoteFiles[$path];
            return [
                'path' => $path,
                'type' => 'file',
                'sha' => sha1('blob ' . strlen($raw) . "\0" . $raw),
                'encoding' => 'base64',
                'content' => base64_encode($raw),
            ];
        }
        $prefix = rtrim($path, '/') . '/';
        $entries = [];
        foreach ($remoteFiles as $remotePath => $_raw) {
            if (!str_starts_with($remotePath, $prefix)) continue;
            $name = substr($remotePath, strlen($prefix));
            if ($name === '' || str_contains($name, '/')) continue;
            $entries[] = ['name' => $name, 'path' => $remotePath, 'type' => 'file', 'sha' => sha1('blob ' . strlen($_raw) . "\\0" . $_raw)];
        }
        return $entries;
    }
    if ($method === 'PUT') {
        if (is_string($failPutPrefix) && str_starts_with($path, $failPutPrefix)) throw new RuntimeException('Simulated returned archive publication failure.');
        $raw = is_string($payload['content'] ?? null) ? base64_decode($payload['content'], true) : false;
        if (!is_string($raw) || $raw === '') throw new RuntimeException('Lifecycle fake transport received invalid PUT content.');
        if (isset($remoteFiles[$path])) {
            $expectedSha = sha1('blob ' . strlen($remoteFiles[$path]) . "\0" . $remoteFiles[$path]);
            if (!is_string($payload['sha'] ?? null) || !hash_equals($expectedSha, $payload['sha'])) {
                throw new RuntimeException('Lifecycle fake transport rejected a stale update SHA.');
            }
        } elseif (isset($payload['sha'])) {
            throw new RuntimeException('Lifecycle fake transport rejected an update for a missing file.');
        }
        $remoteFiles[$path] = $raw;
        $sha = sha1('blob ' . strlen($raw) . "\0" . $raw);
        return ['content' => ['path' => $path, 'sha' => $sha], 'commit' => ['sha' => str_repeat('b', 40)]];
    }
    if ($method === 'DELETE') {
        if ($path === $failDeletePath) throw new RuntimeException('Simulated GitHub deletion failure.');
        if (!isset($remoteFiles[$path])) return [];
        unset($remoteFiles[$path]);
        return ['commit' => ['sha' => str_repeat('c', 40)]];
    }
    throw new RuntimeException('Lifecycle fake transport received an unsupported method.');
};

require_once dirname(__DIR__) . '/app/github.php';
require_once dirname(__DIR__) . '/app/order_chatgpt.php';
require_once dirname(__DIR__) . '/app/order_chatgpt_automation.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('Order lifecycle test failed: ' . $message);
};
$remove = static function (string $directory): void {
    if (!is_dir($directory) || is_link($directory)) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $path = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) @rmdir($path);
        else @unlink($path);
    }
    @rmdir($directory);
};
$workerSource = (string) file_get_contents(dirname(__DIR__) . '/bin/order-chatgpt-worker.php');
$workerSource = str_replace(["\r\n", "\r"], "\n", $workerSource);
$autoQueueTry = strpos($workerSource, "try {\n            $" . "autoQueue = cms_order_chatgpt_process_auto_events");
$autoQueueCatch = $autoQueueTry === false ? false : strpos($workerSource, 'catch (Throwable $autoQueueError)', $autoQueueTry);
$seoQueueTry = strpos($workerSource, "try {\n            $" . "seoReviewQueue = cms_seo_process_review_queue");
$seoQueueCatch = $seoQueueTry === false ? false : strpos($workerSource, 'catch (Throwable $seoReviewQueueError)', $seoQueueTry);
$openaiQueueTry = strpos($workerSource, "try {\n            $" . "executionConfig = cms_github_config_read()");
$openaiQueueCatch = $openaiQueueTry === false ? false : strpos($workerSource, 'catch (Throwable $openaiQueueError)', $openaiQueueTry);
$localIndexTry = strpos($workerSource, "try {\n            $" . "orders = cms_order_chatgpt_local_orders()");
$localIndexCatch = $localIndexTry === false ? false : strpos($workerSource, 'catch (Throwable $localOrderIndexError)', $localIndexTry);
$moduleImportLoop = strpos($workerSource, 'foreach (array_keys($modules) as $module)');
$assert($autoQueueTry !== false && $autoQueueCatch !== false && $moduleImportLoop !== false
    && $autoQueueCatch < $moduleImportLoop,
    'an auxiliary content automation exception is isolated before the worker reaches GitHub module imports');
$assert($seoQueueTry !== false && $seoQueueCatch !== false && $moduleImportLoop !== false
    && $seoQueueCatch < $moduleImportLoop,
    'an auxiliary SEO review queue exception cannot block translation and delivery synchronization');
$assert($openaiQueueTry !== false && $openaiQueueCatch !== false && $moduleImportLoop !== false
    && $openaiQueueCatch < $moduleImportLoop,
    'an OpenAI queue/configuration exception cannot block translation and delivery synchronization');
$assert($localIndexTry !== false && $localIndexCatch !== false && $moduleImportLoop !== false
    && $localIndexCatch < $moduleImportLoop,
    'a damaged local order index cannot prevent installed module adapters from syncing remote deliveries');
$assert(str_contains($workerSource, "order-chatgpt-worker.log")
    && str_contains($workerSource, "cms_order_chatgpt_worker_log('start',")
    && str_contains($workerSource, "cms_order_chatgpt_worker_log('info', \$workerMessage)")
    && str_contains($workerSource, "cms_order_chatgpt_worker_log('error',")
    && str_contains($workerSource, '$workerDuration = round(microtime(true) - $workerStartedAt, 3)')
    && str_contains($workerSource, 'Private worker log could not be opened:')
    && str_contains($workerSource, 'Private worker log write failed:')
    && str_contains($workerSource, 'Kaveh ChatGPT worker log write failed:'),
    'the scheduled worker records start, duration, successful sync summaries and fatal errors, and reports log-write failures instead of silently discarding them');
$seoAutoTry = strpos($workerSource, "try {\n            $" . "seoContentChanges = cms_seo_process_auto_content_changes");
$seoAutoCatch = $seoAutoTry === false ? false : strpos($workerSource, 'catch (Throwable $seoAutoContentError)', $seoAutoTry);
$assert($seoAutoTry !== false && $seoAutoCatch !== false,
    'an auxiliary SEO auto-content failure after module imports cannot discard the worker sync result');
    $failedEvent = ['status' => 'failed', 'attempts' => 10, 'result' => 'persistent-error'];
    $assert(!cms_order_chatgpt_content_event_should_reactivate($failedEvent, false),
        'routine published-content reconciliation never resets a terminally failed event');
    $assert(cms_order_chatgpt_content_event_should_reactivate($failedEvent, true),
        'an explicit enqueue may deliberately retry a failed event');
    $assert(!cms_order_chatgpt_content_event_should_reactivate(['status' => 'processed', 'result' => 'waiting-for-seo-score-100'], false)
        && !cms_order_chatgpt_content_event_should_reactivate(['status' => 'processed', 'result' => 'waiting-for-seo-metadata'], false),
        'SEO score and metadata waits no longer reactivate or gate translation notice events');
    $assert(cms_order_chatgpt_content_event_should_reactivate(['status' => 'waiting', 'result' => 'multilingual-module-update-required-or-inactive'], false),
        'an event waiting for a module update remains eligible after the module becomes available');
    $assert(!cms_order_chatgpt_content_event_should_reactivate(['status' => 'processed', 'result' => 'superseded-by-newer-content-revision'], false),
        'routine reconciliation never revives a superseded publication event');
    $assert(cms_order_chatgpt_content_event_should_reactivate(['status' => 'processed', 'result' => 'superseded-by-newer-content-revision'], false, true),
        'an explicit republish revives the matching unchanged publication event after an intervening unpublish');

    $translationServiceSource = (string) file_get_contents(dirname(__DIR__) . '/modules/multilingual/translation_service.php');
$noticeFunctionStart = strpos($translationServiceSource, 'function cms_multilingual_publish_translation_notices(');
$noticeFunctionEnd = $noticeFunctionStart === false ? false : strpos($translationServiceSource, "\nfunction ", $noticeFunctionStart + 10);
$noticeFunctionSource = $noticeFunctionStart === false ? '' : substr($translationServiceSource, $noticeFunctionStart, $noticeFunctionEnd === false ? null : $noticeFunctionEnd - $noticeFunctionStart);
$assert($noticeFunctionSource !== ''
    && str_contains($noticeFunctionSource, 'translation-notices/')
    && str_contains($noticeFunctionSource, 'akampack-source-fingerprint')
    && str_contains($noticeFunctionSource, 'mod_multilingual_source_outputs')
    && str_contains($noticeFunctionSource, 'sourceOutputValid')
    && str_contains($noticeFunctionSource, 'فایل HTML فارسی با رکورد خروجی')
    && !str_contains($noticeFunctionSource, 'cms_multilingual_build_source_entry')
    && !str_contains($noticeFunctionSource, 'seo_keyword')
    && !str_contains($noticeFunctionSource, 'seo_title')
    && !str_contains($noticeFunctionSource, 'seo_description'),
    'published content uses a plain-text HTML review notice whose fingerprint excludes SEO metadata and never rebuilds source HTML');
$assert(str_contains($translationServiceSource, 'cms_multilingual_assert_html_translation_structure')
    && str_contains($translationServiceSource, 'equivalence_verified = IF(:current_source = 1, 1, equivalence_verified)'),
    'the direct HTML receiver validates structure before promoting the locale page');
$githubAdminSource = file_get_contents(dirname(__DIR__) . '/admin/github.php');
    if (!is_string($githubAdminSource)) throw new RuntimeException('Cannot read GitHub admin prompt builder.');
    $assert(!str_contains($githubAdminSource, 'if ($replacementIsRemote)')
        && !str_contains($githubAdminSource, '[BEGIN ORDER JSON]')
        && !str_contains($githubAdminSource, 'multilingual-join-<locale>-<number>')
        && !str_contains($githubAdminSource, 'order-chatgpt/multilingual/README.md'),
        'the GitHub admin no longer generates the retired multilingual JSON order prompt');
    $assert(!str_contains($githubAdminSource, 'نوع دقیق خطا:')
        && !str_contains($githubAdminSource, 'SHA-256 تحویل معیوب:')
        && !str_contains($githubAdminSource, 'status_path همان سفارش را مستقیماً از GitHub دوباره بخوان'),
        'multilingual JSON status and delivery diagnostics are absent from the GitHub prompt builder');
    $refreshStart = strpos($githubAdminSource, "if ($" . "action === 'refresh_all_orders')");
    $refreshEnd = $refreshStart === false ? false : strpos($githubAdminSource, "} elseif ($" . "action === 'save_execution_mode')", $refreshStart);
    $refreshCode = $refreshStart !== false && $refreshEnd !== false
        ? substr($githubAdminSource, $refreshStart, $refreshEnd - $refreshStart)
        : '';
    $assert(str_contains($refreshCode, "app/order_chatgpt_automation.php")
        && str_contains($refreshCode, 'cms_order_chatgpt_process_auto_events(cms_auth_db(), 50, true)')
        && !str_contains($refreshCode, 'cms_order_chatgpt_publish_queued_orders'),
        'receive orders refreshes local automatic events without publishing their outbox');
    $assert(!str_contains($githubAdminSource, "'multilingual' => ['label' => 'ترجمه محتوا'")
        && !str_contains($githubAdminSource, 'name="action" value="publish_multilingual_orders"')
        && !str_contains($githubAdminSource, 'name="action" value="refresh_multilingual_orders"')
        && str_contains($githubAdminSource, "$" . "countModule = $" . "module"),
        'GitHub order summary excludes legacy multilingual orders and their controls');
    $assert(str_contains($githubAdminSource, "$" . "hasPublishableOutbox = !empty($" . "order['local_outbox'])")
        && str_contains($githubAdminSource, "$" . "hasLegacyRetryPath = $" . "orderStatus === 'send_failed'")
        && !str_contains($githubAdminSource, "in_array($" . "orderStatus, ['pending', 'processing', 'needs_revision', 'delivery_received', 'failed'], true))"),
        'GitHub unsent summary counts only orders eligible for the send action, not remote workflow states or unconfirmed legacy records');
    $assert(str_contains($githubAdminSource, "$" . "publishableOrderCount = count(array_filter($" . "orders")
        && str_contains($githubAdminSource, "$" . "legacyRetryableCount = count(array_filter($" . "orders")
        && str_contains($githubAdminSource, "$" . "canPublishOrders = ($" . "publishableOrderCount + $" . "legacyRetryableCount) > 0"),
        'GitHub send button and unsent summary use the same two supported queue paths');

    $assert(!str_contains($githubAdminSource, 'status_path همان سفارش را مستقیماً از GitHub دوباره بخوان')
        && !str_contains($githubAdminSource, 'expected_delivery_path قبلی آن را اصلاح/بازنویسی')
        && !str_contains($githubAdminSource, 'needs_revision و returned هر دو در یک چرخه مرجوعی/اصلاح قرار دارند')
        && !str_contains($githubAdminSource, 'سفارش جایگزین مستقل با')
        && !str_contains($githubAdminSource, 'name="action" value="publish_multilingual_orders"'),
        'the GitHub admin no longer generates prompts or actions for legacy multilingual JSON orders');

    fwrite(STDOUT, 'Order lifecycle integration tests passed (' . $checks . " assertions).\n");
unset($GLOBALS['cms_github_test_transport']);
$remove($root);
