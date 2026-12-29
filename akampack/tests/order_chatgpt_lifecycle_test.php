<?php
declare(strict_types=1);

/**
 * End-to-end central order lifecycle contract:
 * local outbox -> one-at-a-time publish -> remote status/delivery -> local receive.
 * The fake transport exercises the same GitHub Contents API contract as production.
 */
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'order-chatgpt-lifecycle-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) throw new RuntimeException('Cannot create lifecycle test root.');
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
require_once dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php';
require_once dirname(__DIR__) . '/app/order_chatgpt_automation.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('Order lifecycle test failed: ' . $message);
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
    $assert(cms_order_chatgpt_content_event_should_reactivate(['status' => 'processed', 'result' => 'waiting-for-seo-score-100'], false),
        'a processed event waiting for a fresh SEO score remains eligible for automatic reactivation');
    $assert(cms_order_chatgpt_content_event_should_reactivate(['status' => 'waiting', 'result' => 'multilingual-module-update-required-or-inactive'], false),
        'an event waiting for a module update remains eligible after the module becomes available');
    $assert(!cms_order_chatgpt_content_event_should_reactivate(['status' => 'processed', 'result' => 'superseded-by-newer-content-revision'], false),
        'routine reconciliation never revives a superseded publication event');
    $assert(cms_order_chatgpt_content_event_should_reactivate(['status' => 'processed', 'result' => 'superseded-by-newer-content-revision'], false, true),
        'an explicit republish revives the matching unchanged publication event after an intervening unpublish');

    $githubAdminSource = file_get_contents(dirname(__DIR__) . '/admin/github.php');
    if (!is_string($githubAdminSource)) throw new RuntimeException('Cannot read GitHub admin prompt builder.');
    $assert(!str_contains($githubAdminSource, 'if ($replacementIsRemote)')
        && !str_contains($githubAdminSource, '[BEGIN ORDER JSON]')
        && !str_contains($githubAdminSource, 'multilingual-join-<locale>-<number>')
        && !str_contains($githubAdminSource, 'order-chatgpt/multilingual/README.md'),
        'the GitHub admin no longer generates the retired multilingual JSON order prompt');
    $assert(str_contains($githubAdminSource, 'نوع دقیق خطا:')
        && str_contains($githubAdminSource, 'SHA-256 تحویل معیوب:')
        && str_contains($githubAdminSource, 'جزئیات وضعیت/خطا:')
        && str_contains($githubAdminSource, 'اطلاعات خطای ثبت‌شده در سفارش محلی:')
        && !str_contains($githubAdminSource, "cms_order_chatgpt_local_path('status'")
        && str_contains($githubAdminSource, 'status_path همان سفارش را مستقیماً از GitHub دوباره بخوان')
        && str_contains($githubAdminSource, 'گزارش کامل مرجوعی و payload تحویل عمداً در پرامت کپی نمی‌شود')
        && str_contains($githubAdminSource, 'از کاربر نخواه دوباره شناسه، متن خطا یا فایل سفارش را دستی پیدا و ارسال کند'),
        'the one-click ChatGPT prompt carries detailed rejection diagnostics and is self-contained for the user');
    $assert(str_contains($githubAdminSource, "'status_note' => is_string($" . "promptOrder['status_note']")
        && str_contains($githubAdminSource, "'return_error_type' => is_string($" . "promptOrder['return_error_type']"),
        'active order prompt entries retain local error and return metadata instead of dropping it');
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

    $multilingualOrderSource = (string) file_get_contents(dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php');
    $assert(str_contains($multilingualOrderSource, "['completed', 'received', 'superseded', 'cancelled', 'rejected', 'returned', 'needs_revision']"),
        'multilingual importer never re-imports rejected or returned source deliveries');
    $assert(str_contains($githubAdminSource, 'status_path همان سفارش را مستقیماً از GitHub دوباره بخوان')
        && str_contains($githubAdminSource, 'expected_delivery_path قبلی آن را اصلاح/بازنویسی'),
        'generated translation prompt rechecks authoritative remote status and forbids rewriting rejected orders');
    $assert(str_contains($githubAdminSource, 'needs_revision و returned هر دو در یک چرخه مرجوعی/اصلاح قرار دارند')
        && str_contains($githubAdminSource, 'وضعیت داخلی سفارش قدیمی را returned می‌کند'),
        'generated translation prompt treats needs_revision as the remote rejection marker for the same returned/correction workflow');
    $assert(str_contains($githubAdminSource, '$hasRejectedOrders')
        && str_contains($githubAdminSource, "in_array($" . "orderStatus, ['returned', 'needs_revision'], true)"),
        'needs_revision remains visible and is counted with returned orders in the GitHub summary');
    $assert(str_contains($githubAdminSource, 'سفارش جایگزین مستقل با')
        && str_contains($githubAdminSource, 'سفارش جایگزین: '),
        'generated translation prompt explains the immutable replacement-order lifecycle');

    fwrite(STDOUT, 'Order lifecycle integration tests passed (' . $checks . " assertions).\n");
} finally {
    unset($GLOBALS['cms_github_test_transport']);
    $remove($root);
}
