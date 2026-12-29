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
    $assert(str_contains($githubAdminSource, 'if ($replacementIsRemote)')
        && str_contains($githubAdminSource, "['sent', 'processing', 'completed', 'delivery_received']"),
        'published multilingual replacement orders are referenced by their GitHub paths instead of embedding their full bundles');
    $assert(!str_contains($githubAdminSource, '$promptLines[] = $promptJson($returnedRecord);'),
        'returned-order prompt summaries never embed full returned delivery payloads');
    $assert(str_contains($githubAdminSource, '$replacementJson = $promptJson($replacementLocalOrder);')
        && str_contains($githubAdminSource, 'if (!$replacementIsRemote)') === false
        && str_contains($githubAdminSource, 'if ($replacementIsRemote)'),
        'only unpublished local replacement orders retain a full JSON fallback');
$remove = static function (string $path) use (&$remove): void {
    if (!file_exists($path) && !is_link($path)) return;
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') $remove($path . DIRECTORY_SEPARATOR . $name);
        }
        @rmdir($path);
        return;
    }
    @unlink($path);
};

try {
    $fixtures = [
        ['module' => 'seo', 'id' => 'seo-lifecycle-20261225', 'filename' => 'seo-1.json', 'package_type' => 'seo_package_request'],
        ['module' => 'content_studio', 'id' => 'cs-lifecycle-20261225', 'filename' => 'content-studio-1.json', 'package_type' => 'content_studio_request'],
        ['module' => 'google_reports', 'id' => 'gr-lifecycle-20261225', 'filename' => 'google-reports-1.json', 'request_id' => 'google-reports-1', 'package_type' => 'analysis_request'],
        ['module' => 'multilingual', 'id' => 'ml-lifecycle-20261225', 'filename' => 'multilingual-ar-1.json', 'package_type' => 'translation_bundle_request'],
    ];

    foreach ($fixtures as $fixture) {
        $module = $fixture['module'];
        $id = $fixture['id'];
        $package = [
            'schema_version' => 1,
            'module' => $module,
            'internal_order_id' => $id,
            'package_type' => $fixture['package_type'],
            'created_at' => gmdate(DATE_ATOM),
            'remote_order_filename' => $fixture['filename'],
        ];
        if (isset($fixture['request_id'])) $package['request_id'] = $fixture['request_id'];
        if ($module === 'multilingual') {
            $locale = 'ar';
            $package['request_id'] = 'multilingual-ar';
            $package['_kaveh_local_actor_id'] = 73;
            $package['bundle'] = [
                'format' => 'kaveh-translation-bundle',
                'schema' => 1,
                'source_locale' => 'fa-IR',
                'content_packages' => [[
                    'format' => 'kaveh-translation-package',
                    'schema' => 1,
                    'source' => ['content_id' => 'page-lifecycle-1'],
                    'target' => ['locale' => $locale, 'title' => 'Original'],
                    'segments' => [],
                    'metadata_segments' => [],
                ]],
                'shared_packages' => [],
            ];
            $package['bundle_sha256'] = hash('sha256', json_encode($package['bundle'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $package['local_outbox'] = true;
            $package['send_error'] = 'stale transport timeout';
            $package['remote_update_pending'] = true;
            $package['outbox_cleanup_pending'] = true;
        }
        if (in_array($module, ['seo', 'multilingual'], true)) {
            $package['automation_key'] = $module . ':lifecycle-idempotency:' . $id;
            cms_order_chatgpt_submit_readable($module, $id, $package, ['title' => 'Lifecycle test']);
        } else {
            cms_order_chatgpt_submit($module, $id, $package, ['title' => 'Lifecycle test']);
        }
    }

    $assert(count(cms_order_chatgpt_local_orders()) === 4, 'all four module orders are first persisted in the private local outbox');
    $assert(count($remoteFiles) === 0, 'order creation never writes to GitHub before the explicit publish action');
    foreach ($fixtures as $fixture) {
        $local = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', $fixture['module'], $fixture['id']));
        $assert(($local['status'] ?? '') === 'queued' && !empty($local['local_outbox']), $fixture['module'] . ' keeps its local outbox state before publication');
        $assert(($local['remote_order_filename'] ?? '') === $fixture['filename'], $fixture['module'] . ' retains its stable readable filename beside the immutable internal ID');
        if (in_array($fixture['module'], ['seo', 'multilingual'], true)) {
            $assert(($local['automation_key'] ?? '') === $fixture['module'] . ':lifecycle-idempotency:' . $fixture['id'],
                $fixture['module'] . ' persists its automation idempotency key in the initial local outbox write');
        }
        if ($fixture['module'] === 'multilingual') {
            $assert(($local['actor_id'] ?? 0) === 73,
                'multilingual actor ownership is persisted atomically with the initial local order');
            $outboxPath = cms_order_chatgpt_private_root() . '/outbox/multilingual/' . $fixture['id'] . '.json';
            $outbox = cms_order_chatgpt_json_read($outboxPath);
            $assert(!array_key_exists('_kaveh_local_actor_id', $outbox),
                'private actor reference is stripped before the order enters the GitHub-bound outbox');
            $outbox['local_outbox'] = true;
            $outbox['send_error'] = 'stale transport timeout';
            $outbox['remote_update_pending'] = true;
            $outbox['outbox_cleanup_pending'] = true;
            cms_order_chatgpt_json_write($outboxPath, $outbox);
        }
    }

    $published = [];
    for ($i = 0; $i < count($fixtures); $i++) {
        $batch = cms_order_chatgpt_publish_queued(1);
        $assert(count($batch['published'] ?? []) === 1 && count($batch['failed'] ?? []) === 0, 'publish action sends exactly one order per bounded request');
        $published = array_merge($published, $batch['published'] ?? []);
    }
    $assert(count($published) === 4, 'the four module orders are all published exactly once');
    $assert(count($remoteFiles) === 5, 'GitHub contains four remote order files plus the initial multilingual processing acknowledgement after publication');

    $remoteOrders = [];
    foreach ($fixtures as $fixture) {
        $module = $fixture['module'];
        $id = $fixture['id'];
        $local = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', $module, $id));
        $remotePath = cms_order_chatgpt_remote_order_path($module, 'orders', $id, $local);
        $remote = cms_order_chatgpt_github_read($remotePath);
        if (!isset($remoteOrders[$module])) $remoteOrders[$module] = $remote;
        $assert(($local['status'] ?? '') === 'pending' && empty($local['local_outbox']), $module . ' moves from queued to pending only after GitHub accepts the order');
        $assert(($remote['site_id'] ?? '') === CMS_SITE_ID && ($remote['module'] ?? '') === $module, $module . ' remote order is scoped to the correct installation and module');
        $assert(($remote['internal_order_id'] ?? '') === $id && basename($remotePath) === $fixture['filename'], $module . ' remote order preserves both internal and readable identities');
        $assert(($remote['expected_delivery_path'] ?? '') === cms_order_chatgpt_remote_order_path($module, 'deliveries', $id, $local), $module . ' stores the exact matching delivery path');
        $assert(($remote['status_path'] ?? '') === cms_order_chatgpt_remote_order_path($module, 'status', $id, $local), $module . ' stores the exact matching status path');
        if ($module === 'multilingual') {
            $assert(!array_key_exists('local_outbox', $remote)
                && !array_key_exists('send_error', $remote)
                && !array_key_exists('remote_update_pending', $remote)
                && !array_key_exists('outbox_cleanup_pending', $remote),
                'remote translation tasks never contain private local outbox or stale transport error fields');
            $statusPath = cms_order_chatgpt_remote_order_path('multilingual', 'status', $id, $local);
            $initialStatus = cms_order_chatgpt_github_read($statusPath);
            $assert(($initialStatus['status'] ?? '') === 'processing'
                && ($initialStatus['order_id'] ?? '') === $id
                && ($initialStatus['internal_order_id'] ?? '') === $id
                && ($initialStatus['request_id'] ?? '') === ($remote['request_id'] ?? '')
                && ($initialStatus['remote_order_filename'] ?? '') === ($remote['remote_order_filename'] ?? ''),
                'publishing a multilingual order automatically creates a complete, identity-bound processing status');
            unset($remoteFiles[$statusPath]);
            $failPutPrefix = $statusPath;
            $statusRetryFailed = false;
            try {
                cms_order_chatgpt_ensure_multilingual_processing_status($remote);
            } catch (Throwable) {
                $statusRetryFailed = true;
            }
            $assert($statusRetryFailed && !isset($remoteFiles[$statusPath]),
                'a failed initial status write remains retryable and never fabricates a successful acknowledgement');
            $failPutPrefix = null;
            $retriedStatus = cms_order_chatgpt_ensure_multilingual_processing_status($remote);
            $assert(($retriedStatus['status'] ?? '') === 'processing'
                && isset($remoteFiles[$statusPath]),
                'retry after a transient status write failure creates the missing processing acknowledgement');
            $needsRevision = $retriedStatus;
            $needsRevision['status'] = 'needs_revision';
            $needsRevision['note'] = 'Fixture: translation needs revision.';
            cms_order_chatgpt_github_write($statusPath, $needsRevision, 'Lifecycle needs-revision status fixture');
            $preservedStatus = cms_order_chatgpt_ensure_multilingual_processing_status($remote);
            $assert(($preservedStatus['status'] ?? '') === 'needs_revision',
                're-publishing an existing multilingual order never resets a needs_revision status to processing');
            $needsRevision['status'] = 'processing';
            $needsRevision['note'] = 'Fixture reset to processing for subsequent lifecycle assertions.';
            cms_order_chatgpt_github_write($statusPath, $needsRevision, 'Lifecycle reset processing status fixture');
        }
    }

    // Compatibility: immutable legacy multilingual records without site_id are
    // recognized only by exact module + internal ID, never by filename alone.
    $legacyMultilingual = $remoteOrders['multilingual'];
    unset($legacyMultilingual['site_id']);
    $legacyMultilingualPath = cms_order_chatgpt_remote_order_path(
        'multilingual',
        'orders',
        'ml-lifecycle-20261225',
        cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', 'ml-lifecycle-20261225'))
    );
    $remoteFiles[$legacyMultilingualPath] = json_encode($legacyMultilingual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $legacyLocal = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', 'ml-lifecycle-20261225'));
    $assert(cms_multilingual_order_remote_presence($legacyLocal) === true,
        'legacy immutable multilingual orders without site_id remain recognized by their exact internal order ID');
    $remoteFiles[$legacyMultilingualPath] = json_encode($remoteOrders['multilingual'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    foreach ($fixtures as $fixture) {
        $module = $fixture['module'];
        $id = $fixture['id'];
        $readableId = pathinfo($fixture['filename'], PATHINFO_FILENAME);
        $remoteOrder = $remoteOrders[$module];
        $status = [
            'schema_version' => 1,
            'site_id' => CMS_SITE_ID,
            'module' => $module,
            'status' => 'processing',
            'updated_at' => gmdate(DATE_ATOM),
            'order_id' => $id,
        ];
        if ($module === 'google_reports') {
            $status['internal_order_id'] = $id;
            $status['request_id'] = $readableId;
        }
        $delivery = [
            'schema_version' => 1,
            'site_id' => CMS_SITE_ID,
            'module' => $module,
            'package_type' => $module === 'google_reports' ? 'analysis_delivery' : 'delivery',
            'created_at' => gmdate(DATE_ATOM),
        ];
        if ($module === 'google_reports') {
            $delivery['request_id'] = $readableId;
        } elseif ($module === 'multilingual') {
            $delivery['order_id'] = $id;
            $delivery['internal_order_id'] = $id;
            $delivery['request_id'] = 'multilingual-ar-1';
            $delivery['remote_order_filename'] = $fixture['filename'];
            $delivery['delivery_type'] = 'multilingual_translation_bundle';
            $delivery['status'] = 'ready';
            $delivery['bundle'] = $remoteOrder['bundle'];
            $delivery['bundle']['content_packages'][0]['target']['title'] = 'الترجمة';
            $delivery['source_bundle_sha256'] = $remoteOrder['bundle_sha256'];
        } else {
            $delivery['order_id'] = $id;
            $delivery['delivery_type'] = 'lifecycle_test';
            $delivery['status'] = 'ready';
        }
        $statusPath = cms_order_chatgpt_remote_order_path($module, 'status', $id, $remoteOrder);
        $deliveryPath = cms_order_chatgpt_remote_order_path($module, 'deliveries', $id, $remoteOrder);
        cms_order_chatgpt_github_write($statusPath, $status, 'Lifecycle status fixture');
        cms_order_chatgpt_github_write($deliveryPath, $delivery, 'Lifecycle delivery fixture');
    }
    cms_order_chatgpt_local_path('deliveries', 'google_reports', 'google-reports-bootstrap');
    $assert(count($remoteFiles) === 12, 'GitHub has four orders, four statuses and four deliveries, with multilingual status acknowledged during publication');

    foreach ($fixtures as $fixture) {
        $module = $fixture['module'];
        $id = $fixture['id'];
        if ($module === 'google_reports') {
            // Simulate an older local order whose readable filename metadata was
            // not persisted. Recovery must validate the remote order's canonical
            // expected_delivery_path and restore the local mapping automatically.
            $legacyLocalOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', $module, $id));
            unset($legacyLocalOrder['remote_order_filename']);
            cms_order_chatgpt_json_write(cms_order_chatgpt_local_path('orders', $module, $id), $legacyLocalOrder);
        }
        if ($module === 'multilingual') {
            // Simulate a stale local copy from an earlier delivery revision.
            $staleDelivery = $delivery;
            $staleDelivery['bundle']['content_packages'][0]['target']['title'] = 'نسخه قبلی';
            cms_order_chatgpt_json_write(cms_order_chatgpt_local_path('deliveries', $module, $id), $staleDelivery);
        }
        $sync = cms_order_chatgpt_sync_module($module);
        $assert(in_array($id, $sync['statuses'] ?? [], true), $module . ' status file resolves to the correct immutable local order ID');
        $assert(in_array($id, $sync['deliveries'] ?? [], true), $module . ' delivery file resolves to the correct immutable local order ID');
        $assert(($sync['errors'] ?? []) === [], $module . ' valid remote status and delivery records produce no synchronization errors');
        $local = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', $module, $id));
        $assert(($local['status'] ?? '') === 'delivery_received', $module . ' local lifecycle advances to delivery_received only after the delivery is verified');
        if ($module === 'google_reports') {
            $assert(($local['remote_order_filename'] ?? '') === 'google-reports-1.json', 'Google Reports restores a missing legacy local filename mapping from the validated remote order package');
        }
        if ($module === 'google_reports') {
            $deliveryPath = cms_order_chatgpt_private_root() . '/deliveries/google_reports/' . $fixture['filename'];
            $assert(is_file($deliveryPath), 'Google Reports downloads into its readable request-slot delivery path');
            $received = cms_order_chatgpt_json_read($deliveryPath);
        } else {
            $received = cms_order_chatgpt_local_delivery($module, $id);
        }
        $assert(($received['module'] ?? '') === $module && ($received['site_id'] ?? '') === CMS_SITE_ID, $module . ' stores the received delivery locally with verified site ownership');
        if ($module === 'multilingual') {
            $assert(($received['bundle']['content_packages'][0]['target']['title'] ?? '') === 'الترجمة',
                'a verified newer multilingual delivery replaces a stale local copy');
            $conflictDirectory = cms_order_chatgpt_private_root() . '/deliveries/multilingual/.conflicts';
            $conflictFiles = is_dir($conflictDirectory) ? glob($conflictDirectory . '/' . $id . '-*.json') : [];
            $assert(is_array($conflictFiles) && count($conflictFiles) === 1,
                'the previous multilingual delivery is retained in a private conflict archive');
        }
    }

    // A rejected multilingual delivery is synchronized again on every refresh.
    // Its exact failed payload must not overwrite needs_revision before the
    // multilingual adapter has a chance to create the replacement order.
    $translationFixture = $fixtures[3];
    $translationId = $translationFixture['id'];
    $translationOrderPath = cms_order_chatgpt_local_path('orders', 'multilingual', $translationId);
    $translationDeliveryPath = cms_order_chatgpt_local_path('deliveries', 'multilingual', $translationId);
    $translationLocal = cms_order_chatgpt_json_read($translationOrderPath);
    // Simulate the state left by an earlier buggy sync: the delivery was
    // promoted locally after the remote rejection, with a newer status timestamp.
    $translationLocal['status'] = 'delivery_received';
    $translationLocal['delivery_received_at'] = gmdate(DATE_ATOM, time() - 120);
    $translationLocal['status_updated_at'] = gmdate(DATE_ATOM, time() + 60);
    // Older rejected orders may not have a persisted failed-delivery hash,
    // and a local delivery file may be absent after a partial/failed sync.
    // The remote needs_revision marker must survive either condition.
    unset($translationLocal['failed_delivery_sha256']);
    cms_order_chatgpt_json_write($translationOrderPath, $translationLocal);
    if (is_file($translationDeliveryPath) && !@unlink($translationDeliveryPath)) {
        throw new RuntimeException('Could not remove the stale local rejected delivery fixture.');
    }
    $translationRemoteStatusPath = cms_order_chatgpt_remote_order_path('multilingual', 'status', $translationId, $remoteOrders['multilingual']);
    cms_order_chatgpt_github_write($translationRemoteStatusPath, [
        'schema_version' => 1,
        'site_id' => CMS_SITE_ID,
        'module' => 'multilingual',
        'order_id' => $translationId,
        'status' => 'needs_revision',
        'updated_at' => gmdate(DATE_ATOM),
        'note' => 'Rejected translation fixture',
    ], 'Lifecycle rejected translation status fixture');
    $rejectedSync = cms_order_chatgpt_sync_module('multilingual');
    $translationAfterSync = cms_order_chatgpt_json_read($translationOrderPath);
    $assert(in_array($translationId, $rejectedSync['statuses'] ?? [], true),
        'the rejected multilingual status is synchronized from GitHub');
    $assert(in_array($translationId, $rejectedSync['deliveries'] ?? [], true),
        'the rejected multilingual delivery remains visible to the replacement reconciler');
    $assert(is_file($translationDeliveryPath) && !is_link($translationDeliveryPath),
        'a missing local rejected delivery is restored from its exact GitHub payload');
    $assert(($translationAfterSync['status'] ?? '') === 'needs_revision',
        'a missing local delivery and absent failed hash cannot overwrite authoritative needs_revision');

    foreach ($fixtures as $fixture) {
        $sync = cms_order_chatgpt_sync_module($fixture['module']);
        $assert(($sync['errors'] ?? []) === [], $fixture['module'] . ' repeat synchronization is idempotent for an identical delivery');
        $assert(count($sync['ignored_statuses'] ?? []) === 1, $fixture['module'] . ' stale status marker is tracked separately from rejected delivery files');
        $assert(($sync['ignored'] ?? []) === [], $fixture['module'] . ' stale status markers are not counted as rejected or duplicate deliveries');
    }

    // A completed multilingual order is an immutable import receipt. A later
    // valid-looking delivery with the same source bundle must not replace the
    // exact response whose translations were already imported.
    $completedId = 'ml-completed-lifecycle-20261225';
    $completedBundle = $remoteOrders['multilingual']['bundle'];
    $completedBundle['content_packages'][0]['target']['locale'] = 'en';
    $completedPackage = [
        'schema_version' => 1,
        'module' => 'multilingual',
        'internal_order_id' => $completedId,
        'request_id' => 'multilingual-en',
        'remote_order_filename' => 'multilingual-en-1.json',
        'package_type' => 'translation_bundle_request',
        'created_at' => gmdate(DATE_ATOM),
        'automation_key' => 'multilingual:completed-lifecycle-test',
        'bundle' => $completedBundle,
        'bundle_sha256' => hash('sha256', json_encode($completedBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
        '_kaveh_local_actor_id' => 73,
    ];
    cms_order_chatgpt_submit_readable('multilingual', $completedId, $completedPackage, ['title' => 'Completed delivery immutability test']);
    $completedPublish = cms_order_chatgpt_publish_queued(1);
    $assert(count($completedPublish['published'] ?? []) === 1 && count($completedPublish['failed'] ?? []) === 0,
        'the isolated completed multilingual fixture is published before its delivery test');
    $completedLocalOrderPath = cms_order_chatgpt_local_path('orders', 'multilingual', $completedId);
    $completedLocalDeliveryPath = cms_order_chatgpt_local_path('deliveries', 'multilingual', $completedId);
    $completedLocalOrder = cms_order_chatgpt_json_read($completedLocalOrderPath);
    $completedRemoteOrderPath = cms_order_chatgpt_remote_order_path('multilingual', 'orders', $completedId, $completedLocalOrder);
    $completedRemoteOrder = cms_order_chatgpt_github_read($completedRemoteOrderPath);
    $completedDeliveryPath = cms_order_chatgpt_remote_order_path('multilingual', 'deliveries', $completedId, $completedLocalOrder);
    $completedStatusPath = cms_order_chatgpt_remote_order_path('multilingual', 'status', $completedId, $completedLocalOrder);
    $sourceDeliveryPath = cms_order_chatgpt_remote_order_path(
        'multilingual',
        'deliveries',
        $translationId,
        $remoteOrders['multilingual']
    );
    $completedDelivery = json_decode($remoteFiles[$sourceDeliveryPath], true, 64, JSON_THROW_ON_ERROR);
    $completedDelivery['order_id'] = $completedId;
    $completedDelivery['internal_order_id'] = $completedId;
    $completedDelivery['request_id'] = 'multilingual-en';
    $completedDelivery['remote_order_filename'] = 'multilingual-en-1.json';
    $completedDelivery['source_bundle_sha256'] = $completedRemoteOrder['bundle_sha256'];
    $completedDelivery['bundle']['content_packages'][0]['target']['locale'] = 'en';
    cms_order_chatgpt_github_write($completedDeliveryPath, $completedDelivery, 'Completed multilingual delivery fixture');
    cms_order_chatgpt_github_write($completedStatusPath, [
        'schema_version' => 1,
        'site_id' => CMS_SITE_ID,
        'module' => 'multilingual',
        'order_id' => $completedId,
        'status' => 'processing',
        'updated_at' => gmdate(DATE_ATOM),
    ], 'Completed multilingual status fixture');
    $completedInitialSync = cms_order_chatgpt_sync_module('multilingual');
    $assert(in_array($completedId, $completedInitialSync['deliveries'] ?? [], true),
        'the isolated multilingual delivery is received before the order is completed');
    $completedDeliveryLocalRaw = file_get_contents($completedLocalDeliveryPath);
    cms_order_chatgpt_update_local_order('multilingual', $completedId, [
        'status' => 'completed',
        'status_updated_at' => gmdate(DATE_ATOM, time() + 3600),
    ]);
    $completedDeliveryRaw = $remoteFiles[$completedDeliveryPath];
    $changedCompletedDelivery = json_decode($completedDeliveryRaw, true, 64, JSON_THROW_ON_ERROR);
    $changedCompletedDelivery['bundle']['content_packages'][0]['target']['title'] = 'نسخه متفاوت پس از تکمیل';
    cms_order_chatgpt_github_write($completedDeliveryPath, $changedCompletedDelivery, 'Attempt changed completed multilingual delivery');
    $completedSync = cms_order_chatgpt_sync_module('multilingual');
    $preservedCompletedDelivery = file_get_contents($completedLocalDeliveryPath);
    $assert(is_string($completedDeliveryLocalRaw) && is_string($preservedCompletedDelivery)
        && hash_equals($completedDeliveryLocalRaw, $preservedCompletedDelivery),
        'a changed remote delivery cannot overwrite the exact local multilingual delivery already marked completed');
    $assert(!in_array($completedId, $completedSync['deliveries'] ?? [], true),
        'a completed multilingual order is terminal and its later delivery files are never returned for re-import');

    // A remote needs_revision marker must not reopen an order already received
    // and completed locally, even when the stale marker has a newer timestamp.
    $completedStatusRaw = $remoteFiles[$completedStatusPath];
    $receivedFixtureOrder = cms_order_chatgpt_json_read($completedLocalOrderPath);
    $receivedFixtureOrder['status'] = 'received';
    $receivedFixtureOrder['status_updated_at'] = gmdate(DATE_ATOM, time() - 7200);
    cms_order_chatgpt_json_write($completedLocalOrderPath, $receivedFixtureOrder);
    cms_order_chatgpt_github_write($completedStatusPath, [
        'schema_version' => 1,
        'site_id' => CMS_SITE_ID,
        'module' => 'multilingual',
        'order_id' => $completedId,
        'internal_order_id' => $completedId,
        'request_id' => 'multilingual-en',
        'remote_order_filename' => 'multilingual-en-1.json',
        'status' => 'needs_revision',
        'updated_at' => gmdate(DATE_ATOM, time() + 7200),
        'note' => 'Stale rejection marker after completed receipt.',
    ], 'Stale needs_revision marker for received multilingual order');
    $receivedSync = cms_order_chatgpt_sync_module('multilingual');
    $receivedOrder = cms_order_chatgpt_json_read($completedLocalOrderPath);
    $receivedStatusIgnore = array_values(array_filter($receivedSync['ignored_details'] ?? [], static fn(array $detail): bool =>
        ($detail['kind'] ?? '') === 'status' && ($detail['order_id'] ?? '') === $completedId
    ));
    $receivedDeliveryIgnore = array_values(array_filter($receivedSync['ignored_details'] ?? [], static fn(array $detail): bool =>
        ($detail['kind'] ?? '') === 'deliveries' && ($detail['order_id'] ?? '') === $completedId
    ));
    $assert(($receivedOrder['status'] ?? '') === 'received'
        && !in_array($completedId, $receivedSync['deliveries'] ?? [], true)
        && count($receivedStatusIgnore) === 1
        && count($receivedDeliveryIgnore) === 1
        && ($receivedStatusIgnore[0]['reason_code'] ?? '') === 'terminal_order_status'
        && ($receivedDeliveryIgnore[0]['reason_code'] ?? '') === 'terminal_order_status',
        'a stale needs_revision marker cannot reopen a received multilingual order or re-import its delivery');
    $remoteFiles[$completedStatusPath] = $completedStatusRaw;

    $returnedRemoteOrderPath = cms_order_chatgpt_remote_order_path('multilingual', 'orders', $translationId, $translationLocal);
    $returnedStatusPath = cms_order_chatgpt_remote_order_path('multilingual', 'status', $translationId, $translationLocal);
    $returnedStatusRawBefore = $remoteFiles[$returnedStatusPath] ?? null;
    $remoteReceivedBeforeCmsValidation = cms_order_chatgpt_github_read($returnedRemoteOrderPath);
    $remoteReceivedBeforeCmsValidation['status'] = 'received';
    $remoteReceivedBeforeCmsValidation['queue_status'] = 'pending';
    $remoteReceivedBeforeCmsValidation['local_outbox'] = true;
    $remoteReceivedBeforeCmsValidation['send_error'] = 'stale transport timeout';
    $remoteReceivedBeforeCmsValidation['remote_update_pending'] = true;
    cms_order_chatgpt_github_write($returnedRemoteOrderPath, $remoteReceivedBeforeCmsValidation, 'Simulate uploaded delivery before CMS validation');
    $returnedRecord = cms_order_chatgpt_mark_delivery_returned(
        'multilingual',
        $translationId,
        'Rejected translation fixture archived after replacement queueing.',
        'TranslationValidationFailure',
        null,
        (string) ($translationLocal['remote_order_filename'] ?? $translationFixture['filename']),
        false
    );
    $assert(($returnedRecord['order_id'] ?? '') === $translationId
        && !empty($returnedRecord['delivery_available']),
        'the rejected multilingual payload is durably archived in the returned area');
    $returnedSync = cms_order_chatgpt_sync_module('multilingual');
    $translationAfterReturnSync = cms_order_chatgpt_json_read($translationOrderPath);
    $assert(($translationAfterReturnSync['status'] ?? '') === 'returned',
        'late needs_revision status and delivery files cannot revive a returned multilingual order');
    $returnedRemoteOrder = cms_order_chatgpt_github_read($returnedRemoteOrderPath);
    $assert(($returnedRemoteOrder['status'] ?? '') === 'returned'
        && ($returnedRemoteOrder['queue_status'] ?? '') === 'failed'
        && !empty($translationAfterReturnSync['remote_return_marker_synced'])
        && empty($translationAfterReturnSync['remote_return_pending'])
        && empty($translationAfterReturnSync['local_outbox'])
        && ($translationAfterReturnSync['send_error'] ?? null) === ''
        && empty($translationAfterReturnSync['remote_update_pending'])
        && !array_key_exists('local_outbox', $returnedRemoteOrder)
        && !array_key_exists('send_error', $returnedRemoteOrder)
        && !array_key_exists('remote_update_pending', $returnedRemoteOrder)
        && ($remoteFiles[$returnedStatusPath] ?? null) === $returnedStatusRawBefore,
        'returned multilingual orders are removed from the remote pending queue while the immutable needs_revision status file remains unchanged');
    $returnedRemoteOrder['local_outbox'] = true;
    $returnedRemoteOrder['send_error'] = 'stale transport timeout';
    $returnedRemoteOrder['remote_update_pending'] = true;
    cms_order_chatgpt_github_write($returnedRemoteOrderPath, $returnedRemoteOrder, 'Reintroduce stale local-only fields for idempotent return reconciliation');
    cms_order_chatgpt_update_local_order('multilingual', $translationId, [
        'remote_return_pending' => true,
        'remote_return_marker_synced' => false,
    ]);
    cms_order_chatgpt_sync_module('multilingual');
    $returnedRemoteOrderAfterRetry = cms_order_chatgpt_github_read($returnedRemoteOrderPath);
    $translationAfterRetry = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', $translationId));
    $assert(($returnedRemoteOrderAfterRetry['queue_status'] ?? '') === 'failed'
        && ($returnedRemoteOrderAfterRetry['status'] ?? '') === 'returned'
        && !array_key_exists('local_outbox', $returnedRemoteOrderAfterRetry)
        && !array_key_exists('send_error', $returnedRemoteOrderAfterRetry)
        && !array_key_exists('remote_update_pending', $returnedRemoteOrderAfterRetry)
        && !empty($translationAfterRetry['remote_return_marker_synced'])
        && empty($translationAfterRetry['remote_return_pending']),
        'an already-returned remote order is idempotently reconciled and stripped of stale transport fields');
    $assert(!in_array($translationId, $returnedSync['deliveries'] ?? [], true),
        'returned multilingual deliveries are terminal and excluded from subsequent imports');
    $returnedIgnore = array_values(array_filter($returnedSync['ignored_details'] ?? [], static fn(array $detail): bool =>
        ($detail['kind'] ?? '') === 'deliveries' && ($detail['order_id'] ?? '') === $translationId
    ));
    $assert(count($returnedIgnore) === 1
        && ($returnedIgnore[0]['reason_code'] ?? '') === 'terminal_order_status'
        && ($returnedIgnore[0]['classification'] ?? '') === 'terminal'
        && in_array((string) ($translationLocal['remote_order_filename'] ?? $translationFixture['filename']), $returnedSync['ignored_by_kind']['deliveries'] ?? [], true),
        'returned multilingual delivery reports its exact order ID, terminal reason code, non-retryable classification and per-kind count');

    // Even a changed blob at the old delivery path cannot revive a returned
    // multilingual order; only its separately identified replacement is valid.
    $returnedDeliveryRaw = $remoteFiles[$sourceDeliveryPath];
    $changedReturnedDelivery = json_decode($returnedDeliveryRaw, true, 64, JSON_THROW_ON_ERROR);
    $changedReturnedDelivery['late_revision_probe'] = true;
    cms_order_chatgpt_github_write($sourceDeliveryPath, $changedReturnedDelivery, 'Attempt changed returned multilingual delivery');
    $changedReturnedSync = cms_order_chatgpt_sync_module('multilingual');
    $translationAfterChangedReturn = cms_order_chatgpt_json_read($translationOrderPath);
    $changedReturnedIgnore = array_values(array_filter($changedReturnedSync['ignored_details'] ?? [], static fn(array $detail): bool =>
        ($detail['kind'] ?? '') === 'deliveries' && ($detail['order_id'] ?? '') === $translationId
    ));
    $assert(($translationAfterChangedReturn['status'] ?? '') === 'returned'
        && !in_array($translationId, $changedReturnedSync['deliveries'] ?? [], true)
        && count($changedReturnedIgnore) === 1
        && ($changedReturnedIgnore[0]['reason_code'] ?? '') === 'terminal_order_status',
        'a changed remote blob cannot overwrite or reopen the immutable returned multilingual order');
    $remoteFiles[$sourceDeliveryPath] = $returnedDeliveryRaw;

    $googleFixture = $fixtures[2];
    $googleOrder = $remoteOrders['google_reports'];
    $googleDeliveryPath = cms_order_chatgpt_remote_order_path('google_reports', 'deliveries', $googleFixture['id'], $googleOrder);
    $originalGoogleDelivery = $remoteFiles[$googleDeliveryPath];
    $foreign = json_decode($originalGoogleDelivery, true, 64, JSON_THROW_ON_ERROR);
    $foreign['site_id'] = '8f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e11';
    $remoteFiles[$googleDeliveryPath] = json_encode($foreign, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $foreignSync = cms_order_chatgpt_sync_module('google_reports');
    $assert(count($foreignSync['ignored'] ?? []) === 1, 'a delivery owned by another site is rejected rather than imported');
    $assert(($foreignSync['errors'][0]['type'] ?? '') === 'IdentityMismatch', 'foreign-site rejection exposes an exact identity diagnostic');
    $foreignIgnore = array_values(array_filter($foreignSync['ignored_details'] ?? [], static fn(array $detail): bool =>
        ($detail['kind'] ?? '') === 'deliveries'
        && ($detail['order_id'] ?? '') === (string) $googleFixture['id']
    ));
    $assert(($foreignIgnore[0]['reason_code'] ?? '') === 'remote_identity_mismatch'
        && ($foreignIgnore[0]['classification'] ?? '') === 'terminal',
        'foreign-site delivery diagnostics distinguish identity mismatch from an ordinary duplicate: ' . json_encode($foreignIgnore, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $remoteFiles[$googleDeliveryPath] = $originalGoogleDelivery;

    for ($slot = 1; $slot <= 5; $slot++) {
        $contentFilename = 'content-studio-' . $slot . '.json';
        $googleFilename = 'google-reports-' . $slot . '.json';
        $assert(cms_order_chatgpt_remote_order_filename('content_studio', 'cs-slot-' . $slot, ['remote_order_filename' => $contentFilename]) === $contentFilename, 'Content Studio accepts each of its five stable public slot IDs');
        $assert(cms_order_chatgpt_remote_order_filename('google_reports', 'gr-slot-' . $slot, ['remote_order_filename' => $googleFilename]) === $googleFilename, 'Google Reports accepts each of its five stable public request IDs');
    }
    $secondSeoId = 'seo-lifecycle-second-20261225';
    cms_order_chatgpt_submit_readable('seo', $secondSeoId, [
        'schema_version' => 1, 'module' => 'seo', 'internal_order_id' => $secondSeoId,
        'package_type' => 'seo_package_request', 'created_at' => gmdate(DATE_ATOM),
    ], ['title' => 'Second SEO lifecycle test']);
    $secondSeoLocal = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', $secondSeoId));
    $assert(($secondSeoLocal['remote_order_filename'] ?? '') === 'seo-2.json', 'SEO readable IDs increase monotonically instead of reusing the first order filename');
    $secondTranslationId = 'ml-lifecycle-second-20261225';
    cms_order_chatgpt_submit_readable('multilingual', $secondTranslationId, [
        'schema_version' => 1, 'module' => 'multilingual', 'internal_order_id' => $secondTranslationId,
        'package_type' => 'translation_bundle_request', 'created_at' => gmdate(DATE_ATOM),
        'request_id' => 'multilingual-ar',
    ], ['title' => 'Second multilingual lifecycle test']);
    $secondTranslationLocal = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', $secondTranslationId));
    $assert(($secondTranslationLocal['remote_order_filename'] ?? '') === 'multilingual-ar-2.json', 'multilingual readable IDs increase monotonically within each locale instead of reusing the first order filename');

    // A remote archive write may fail after the local return record is durable.
    // Repeating the same return operation must retry that exact archive path,
    // not short-circuit forever or create another local archive.
    $archiveRetryId = 'seo-return-archive-retry-20261228';
    $archiveRetryPackage = [
        'schema_version' => 1,
        'module' => 'seo',
        'internal_order_id' => $archiveRetryId,
        'package_type' => 'seo_package_request',
        'created_at' => gmdate(DATE_ATOM),
        'remote_order_filename' => 'seo-return-archive-retry-1.json',
    ];
    cms_order_chatgpt_submit_readable('seo', $archiveRetryId, $archiveRetryPackage, ['title' => 'Returned archive retry test']);
    $archiveRetryPublish = cms_order_chatgpt_publish_queued(1);
    $assert(count($archiveRetryPublish['published'] ?? []) === 1,
        'the archive retry fixture is published before simulating a returned archive failure');
    $archiveRetryDelivery = [
        'schema_version' => 1,
        'site_id' => CMS_SITE_ID,
        'module' => 'seo',
        'order_id' => $archiveRetryId,
        'internal_order_id' => $archiveRetryId,
        'status' => 'ready',
        'payload' => ['proof' => 'immutable-delivery'],
    ];
    $archiveRetryPrefix = cms_order_chatgpt_remote_directory('seo', 'deliveries') . '/returned/' . $archiveRetryId . '-';
    $failPutPrefix = $archiveRetryPrefix;
    $firstArchiveAttempt = cms_order_chatgpt_mark_delivery_returned(
        'seo', $archiveRetryId, 'Simulated archive retry.', 'TranslationValidationFailure',
        $archiveRetryDelivery, 'seo-return-archive-retry-1.json', true, str_repeat('d', 40)
    );
    $failPutPrefix = null;
    $assert(!empty($firstArchiveAttempt['archive_error']) && !empty($firstArchiveAttempt['already_returned']) === false,
        'the first return records a visible remote archive failure while retaining its local quarantine record');
    $archiveRetryOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', $archiveRetryId));
    $archiveRetryLocalBefore = (string) ($archiveRetryOrder['returned_delivery_local_path'] ?? '');
    $archiveRetryLocalPath = (string) ($archiveRetryOrder['returned_delivery_local_path'] ?? '');
    $archiveRetryPath = cms_order_chatgpt_remote_directory('seo', 'deliveries') . '/returned/' . basename($archiveRetryLocalPath);
    $secondArchiveAttempt = cms_order_chatgpt_mark_delivery_returned(
        'seo', $archiveRetryId, 'Retry the same return.', 'TranslationValidationFailure',
        $archiveRetryDelivery, 'seo-return-archive-retry-1.json', true, str_repeat('d', 40)
    );
    $archiveRetryOrderAfter = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', $archiveRetryId));
    $assert($archiveRetryPath !== '' && isset($remoteFiles[$archiveRetryPath])
        && ($secondArchiveAttempt['delivery_path'] ?? '') === $archiveRetryPath,
        'repeating an already-returned operation retries the same remote payload archive path: ' . json_encode([
            'first_path' => $archiveRetryPath,
            'remote_exists' => isset($remoteFiles[$archiveRetryPath]),
            'second' => $secondArchiveAttempt,
            'records' => cms_order_chatgpt_list_returned_deliveries('seo'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $assert(($archiveRetryOrderAfter['returned_delivery_local_path'] ?? '') === $archiveRetryLocalBefore
        && count(array_filter(cms_order_chatgpt_list_returned_deliveries('seo'), static fn(array $r): bool => ($r['order_id'] ?? '') === $archiveRetryId)) === 1,
        'archive retry reuses one local immutable return record without duplicating quarantine files');

    $deletedRemoteArchivePath = (string) ($archiveRetryOrderAfter['returned_delivery_path'] ?? '');
    $deletedRemoteReasonPath = (string) ($archiveRetryOrderAfter['returned_reason_path'] ?? '');
    unset($remoteFiles[$deletedRemoteArchivePath], $remoteFiles[$deletedRemoteReasonPath]);
    $repairedDeletedArchives = cms_order_chatgpt_mark_delivery_returned(
        'seo', $archiveRetryId, 'Retry after remote archive deletion.', 'TranslationValidationFailure',
        $archiveRetryDelivery, 'seo-return-archive-retry-1.json', true, str_repeat('d', 40)
    );
    $assert($deletedRemoteArchivePath !== '' && isset($remoteFiles[$deletedRemoteArchivePath])
        && $deletedRemoteReasonPath !== '' && isset($remoteFiles[$deletedRemoteReasonPath])
        && empty($repairedDeletedArchives['archive_error']),
        'retry verifies the actual GitHub archive and reason files, restoring either one if its recorded path was deleted remotely');

    // Existing paths are not proof of intact immutable records: a remote object
    // can be replaced or partially corrupted independently of the local return index.
    $remoteFiles[$deletedRemoteArchivePath] = json_encode([
        'schema_version' => 1,
        'site_id' => CMS_SITE_ID,
        'module' => 'seo',
        'order_id' => $archiveRetryId,
        'payload' => ['proof' => 'tampered-delivery'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $remoteFiles[$deletedRemoteReasonPath] = json_encode([
        'site_id' => CMS_SITE_ID,
        'module' => 'seo',
        'order_id' => 'foreign-returned-order',
        'delivery_sha256' => str_repeat('d', 64),
        'reason' => 'tampered reason',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $repairedCorruptArchives = cms_order_chatgpt_mark_delivery_returned(
        'seo', $archiveRetryId, 'Retry after remote archive corruption.', 'TranslationValidationFailure',
        $archiveRetryDelivery, 'seo-return-archive-retry-1.json', true, str_repeat('d', 40)
    );
    $verifiedRemoteArchive = json_decode((string) ($remoteFiles[$deletedRemoteArchivePath] ?? ''), true);
    $verifiedRemoteReason = json_decode((string) ($remoteFiles[$deletedRemoteReasonPath] ?? ''), true);
    $assert(is_array($verifiedRemoteArchive)
        && hash_equals(
            (string) ($archiveRetryOrderAfter['returned_delivery_sha256'] ?? ''),
            cms_order_chatgpt_delivery_payload_sha256($verifiedRemoteArchive)
        )
        && ($verifiedRemoteReason['site_id'] ?? null) === CMS_SITE_ID
        && ($verifiedRemoteReason['module'] ?? null) === 'seo'
        && ($verifiedRemoteReason['order_id'] ?? null) === $archiveRetryId
        && ($verifiedRemoteReason['reason'] ?? null) === 'Simulated archive retry.'
        && empty($repairedCorruptArchives['archive_error']),
        'retry repairs corrupt archive payloads and reason records instead of trusting an existing GitHub path');
    $verifiedArchiveRaw = (string) ($remoteFiles[$deletedRemoteArchivePath] ?? '');
    $verifiedReasonRaw = (string) ($remoteFiles[$deletedRemoteReasonPath] ?? '');
    $repairRetryAgain = cms_order_chatgpt_mark_delivery_returned(
        'seo', $archiveRetryId, 'A repeated retry must remain idempotent.', 'TranslationValidationFailure',
        $archiveRetryDelivery, 'seo-return-archive-retry-1.json', true, str_repeat('d', 40)
    );
    $assert(($remoteFiles[$deletedRemoteArchivePath] ?? null) === $verifiedArchiveRaw
        && ($remoteFiles[$deletedRemoteReasonPath] ?? null) === $verifiedReasonRaw
        && ($repairRetryAgain['delivery_path'] ?? '') === $deletedRemoteArchivePath
        && ($repairRetryAgain['reason_path'] ?? '') === $deletedRemoteReasonPath
        && count(array_filter(
            cms_order_chatgpt_list_returned_deliveries('seo'),
            static fn(array $record): bool => ($record['order_id'] ?? '') === $archiveRetryId
        )) === 1,
        'repeated retries after remote corruption repair preserve both exact immutable records and never create duplicates');

    // Payload-free returns (used by multilingual revision rebuilding) must also
    // recover by order identity if the local order-index update was interrupted.
    $payloadFreeReturnId = 'seo-payload-free-return-20261228';
    $payloadFreePackage = [
        'schema_version' => 1,
        'module' => 'seo',
        'internal_order_id' => $payloadFreeReturnId,
        'package_type' => 'seo_package_request',
        'created_at' => gmdate(DATE_ATOM),
        'remote_order_filename' => 'seo-payload-free-return-1.json',
    ];
    cms_order_chatgpt_submit_readable('seo', $payloadFreeReturnId, $payloadFreePackage, ['title' => 'Payload-free return recovery']);
    $payloadFreePublish = cms_order_chatgpt_publish_queued(1);
    $assert(count($payloadFreePublish['published'] ?? []) === 1,
        'payload-free return fixture is published before simulating a local index interruption');
    cms_order_chatgpt_mark_delivery_returned(
        'seo', $payloadFreeReturnId, 'Payload-free immutable return.', 'TranslationValidationFailure',
        null, 'seo-payload-free-return-1.json', false
    );
    $payloadFreeOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', $payloadFreeReturnId));
    $payloadFreeOrder['status'] = 'needs_revision';
    foreach (['returned_at', 'returned_delivery_sha256', 'returned_delivery_path', 'returned_reason_path',
        'returned_delivery_local_path', 'returned_remote_blob_sha', 'return_archive_error'] as $field) unset($payloadFreeOrder[$field]);
    cms_order_chatgpt_json_write(cms_order_chatgpt_local_path('orders', 'seo', $payloadFreeReturnId), $payloadFreeOrder);
    $payloadFreeRetry = cms_order_chatgpt_mark_delivery_returned(
        'seo', $payloadFreeReturnId, 'Retry payload-free return.', 'TranslationValidationFailure',
        null, 'seo-payload-free-return-1.json', false
    );
    $payloadFreeOrderAfter = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', $payloadFreeReturnId));
    $payloadFreeRecords = array_values(array_filter(
        cms_order_chatgpt_list_returned_deliveries('seo'),
        static fn(array $r): bool => ($r['order_id'] ?? '') === $payloadFreeReturnId
    ));
    $assert(($payloadFreeOrderAfter['status'] ?? '') === 'returned'
        && !empty($payloadFreeRetry['already_returned'])
        && count($payloadFreeRecords) === 1
        && empty($payloadFreeRecords[0]['delivery_available']),
        'payload-free return retry restores the order status from its one immutable record without requiring a delivery hash');

    // Simulate a crash after the durable quarantine record is written but before
    // the compact local order index reaches status=returned.
    $interruptedOrder = $archiveRetryOrderAfter;
    $interruptedOrder['status'] = 'sent';
    foreach (['returned_at', 'returned_delivery_sha256', 'returned_delivery_path', 'returned_reason_path',
        'returned_delivery_local_path', 'returned_remote_blob_sha', 'return_archive_error'] as $field) unset($interruptedOrder[$field]);
    cms_order_chatgpt_json_write(cms_order_chatgpt_local_path('orders', 'seo', $archiveRetryId), $interruptedOrder);
    $recoveredReturn = cms_order_chatgpt_mark_delivery_returned(
        'seo', $archiveRetryId, 'Retry after local order-index interruption.', 'TranslationValidationFailure',
        $archiveRetryDelivery, 'seo-return-archive-retry-1.json', true, str_repeat('d', 40)
    );
    $recoveredOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', $archiveRetryId));
    $assert(($recoveredOrder['status'] ?? '') === 'returned'
        && ($recoveredOrder['returned_delivery_local_path'] ?? '') === $archiveRetryLocalBefore
        && !empty($recoveredReturn['already_returned'])
        && count(array_filter(cms_order_chatgpt_list_returned_deliveries('seo'), static fn(array $r): bool => ($r['order_id'] ?? '') === $archiveRetryId)) === 1,
        'retry repairs an interrupted local order-index update from the durable return record without duplicating quarantine');

    // If the payload archive succeeds but publication of the reason record fails,
    // retry must target the exact deterministic reason path used by the first attempt.
    $reasonRetryId = 'seo-return-reason-retry-20261228';
    $reasonRetryPackage = [
        'schema_version' => 1,
        'module' => 'seo',
        'internal_order_id' => $reasonRetryId,
        'package_type' => 'seo_package_request',
        'created_at' => gmdate(DATE_ATOM),
        'remote_order_filename' => 'seo-return-reason-retry-1.json',
    ];
    cms_order_chatgpt_submit_readable('seo', $reasonRetryId, $reasonRetryPackage, ['title' => 'Returned reason retry test']);
    $reasonRetryPublish = cms_order_chatgpt_publish_queued(1);
    $assert(count($reasonRetryPublish['published'] ?? []) === 1,
        'the reason retry fixture is published before simulating a reason-record failure');
    $reasonRetryDelivery = [
        'schema_version' => 1,
        'site_id' => CMS_SITE_ID,
        'module' => 'seo',
        'order_id' => $reasonRetryId,
        'internal_order_id' => $reasonRetryId,
        'status' => 'ready',
        'payload' => ['proof' => 'reason-record-retry'],
    ];
    $returnedRoot = cms_order_chatgpt_remote_directory('seo', 'deliveries') . '/returned/';
    $failPutPrefix = $returnedRoot . 'return-';
    $firstReasonAttempt = cms_order_chatgpt_mark_delivery_returned(
        'seo', $reasonRetryId, 'Simulated reason-record retry.', 'TranslationValidationFailure',
        $reasonRetryDelivery, 'seo-return-reason-retry-1.json', true, str_repeat('e', 40)
    );
    $failPutPrefix = null;
    $reasonRetryOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', $reasonRetryId));
    $reasonRetryLocal = (string) ($reasonRetryOrder['returned_delivery_local_path'] ?? '');
    $reasonRetryFilename = basename($reasonRetryLocal);
    $expectedReasonPath = $returnedRoot . 'return-' . substr(hash('sha256', 'seo' . "\0" . $reasonRetryId . "\0" . $reasonRetryFilename), 0, 32) . '.json';
    $assert(!empty($firstReasonAttempt['archive_error']) && ($firstReasonAttempt['reason_path'] ?? '') === '',
        'a failed remote reason write remains visible and does not claim a published reason path');
    $secondReasonAttempt = cms_order_chatgpt_mark_delivery_returned(
        'seo', $reasonRetryId, 'Retry the same reason record.', 'TranslationValidationFailure',
        $reasonRetryDelivery, 'seo-return-reason-retry-1.json', true, str_repeat('e', 40)
    );
    $assert(($secondReasonAttempt['reason_path'] ?? '') === $expectedReasonPath && isset($remoteFiles[$expectedReasonPath]),
        'reason-record retry publishes to the same deterministic GitHub path without creating an alternate record');


    // Remote-only content orders must also reserve their readable filename,
    // including legacy files without site_id in the shared repository.
    $remoteContentPath = cms_order_chatgpt_remote_directory('multilingual', 'orders') . '/multilingual-ar-3.json';
    $remoteFiles[$remoteContentPath] = json_encode([
        'module' => 'multilingual',
        'order_id' => 'ml-remote-only-content-20261225-abcdef12',
        'internal_order_id' => 'ml-remote-only-content-20261225-abcdef12',
        'request_id' => 'multilingual-ar-3',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $remoteContentIdentity = cms_multilingual_next_content_order_identity('ar');
    $assert(($remoteContentIdentity['request_id'] ?? '') === 'multilingual-ar-4'
        && ($remoteContentIdentity['remote_order_filename'] ?? '') === 'multilingual-ar-4.json',
        'multilingual content allocator skips a remote-only legacy filename after local storage restoration');

    // A site may restore private order storage from backup while its immutable
    // GitHub orders remain. Allocation must skip a remote-only readable slot.
    $remoteJoinPath = cms_order_chatgpt_remote_directory('multilingual', 'orders') . '/multilingual-join-ar-1.json';
    $remoteJoinFixture = [
        'schema_version' => 1,
        'module' => 'multilingual',
        // Legacy remote orders may not carry site_id; their filename is still
        // globally occupied and must never be reused by another installation.
        'order_id' => 'ml-remote-only-20261225-abcdef12',
        'internal_order_id' => 'ml-remote-only-20261225-abcdef12',
        'request_id' => 'multilingual-join-ar-1',
    ];
    $remoteFiles[$remoteJoinPath] = json_encode($remoteJoinFixture, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $remoteJoinId = 'ml-lifecycle-remote-join-20261225';
    $remoteJoinIdentity = cms_multilingual_next_join_order_identity('ar');
    $assert(($remoteJoinIdentity['remote_order_filename'] ?? '') === 'multilingual-join-ar-2.json',
        'multilingual join allocator skips a remote-only immutable filename');
    cms_order_chatgpt_queue_local('multilingual', $remoteJoinId, [
        'schema_version' => 1, 'module' => 'multilingual', 'internal_order_id' => $remoteJoinId,
        'package_type' => 'translation_bundle_request', 'created_at' => gmdate(DATE_ATOM),
        'request_id' => $remoteJoinIdentity['request_id'],
        'remote_order_filename' => $remoteJoinIdentity['remote_order_filename'],
    ], ['title' => 'Remote-only join collision test']);
    $remoteJoinLocal = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', $remoteJoinId));
    $assert(($remoteJoinLocal['remote_order_filename'] ?? '') === 'multilingual-join-ar-2.json',
        'multilingual sequence skips an immutable remote-only join filename after local storage restoration');
    $assert(($remoteFiles[$remoteJoinPath] ?? '') !== '',
        'allocating a new multilingual join never overwrites the pre-existing remote order');

    // Two administrators can have immutable joins for the same locale and
    // identical source delta. Reconciliation must only treat the owning actor's
    // sent join as coverage; the newest foreign join must not capture the link.
    $actorIsolationPackage = [
        'format' => 'kaveh-translation-package',
        'schema' => 2,
        'source' => [
            'content_id' => 'page-actor-isolation',
            'revision' => 1,
            'sha256' => str_repeat('a', 64),
            'metadata_sha256' => str_repeat('b', 64),
        ],
        'target' => ['locale' => 'ar'],
        'segments' => [[
            'id' => 'segment-actor-isolation',
            'path' => 'blocks/0/text',
            'source' => 'متن آزمایشی مشترک',
            'source_hash' => str_repeat('c', 64),
        ]],
        'metadata_segments' => [],
    ];
    $actorIsolationBundle = [
        'format' => 'kaveh-translation-bundle',
        'schema' => 2,
        'source_locale' => 'fa-IR',
        'content_packages' => [$actorIsolationPackage],
        'shared_packages' => [],
    ];
    $actorAJoinId = 'ml-actor-a-join-20261228';
    $actorBJoinId = 'ml-actor-b-join-20261228';
    foreach ([
        ['id' => $actorAJoinId, 'actor' => 73, 'created' => gmdate(DATE_ATOM)],
        ['id' => $actorBJoinId, 'actor' => 99, 'created' => gmdate(DATE_ATOM, time() + 60)],
    ] as $actorJoinFixture) {
        cms_order_chatgpt_submit_readable('multilingual', $actorJoinFixture['id'], [
            'schema_version' => 1,
            'module' => 'multilingual',
            'internal_order_id' => $actorJoinFixture['id'],
            'package_type' => 'translation_bundle_request',
            'order_kind' => 'locale-join',
            'target_locales' => ['ar'],
            'automation_key' => 'multilingual-join:ar',
            'created_at' => $actorJoinFixture['created'],
            'request_id' => 'multilingual-join-ar',
            'bundle' => $actorIsolationBundle,
            'bundle_sha256' => hash('sha256', json_encode($actorIsolationBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            '_kaveh_local_actor_id' => $actorJoinFixture['actor'],
        ], ['title' => 'Actor-isolated multilingual join']);
    }
    $actorJoinPublish = cms_order_chatgpt_publish_queued(20);
    $assert(in_array($actorAJoinId, $actorJoinPublish['published'] ?? [], true)
        && in_array($actorBJoinId, $actorJoinPublish['published'] ?? [], true),
        'both actor-owned locale joins are published as separate immutable requests');
    $actorAJoinResult = cms_multilingual_queue_locale_join_bundle('ar', [$actorIsolationPackage], [], 73);
    $actorBJoinResult = cms_multilingual_queue_locale_join_bundle('ar', [$actorIsolationPackage], [], 99);
    $assert(($actorAJoinResult['status'] ?? '') === 'already-queued'
        && ($actorAJoinResult['order_id'] ?? '') === $actorAJoinId
        && ($actorBJoinResult['status'] ?? '') === 'already-queued'
        && ($actorBJoinResult['order_id'] ?? '') === $actorBJoinId,
        'identical sent locale joins are matched only within their owning actor and cannot cross-link correction orders: '
        . json_encode(['actor_a' => $actorAJoinResult, 'actor_b' => $actorBJoinResult], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $forcedActorJoinResult = cms_multilingual_queue_locale_join_bundle('ar', [$actorIsolationPackage], [], 73, true);
    $assert(($forcedActorJoinResult['status'] ?? '') === 'already-queued'
        && ($forcedActorJoinResult['order_id'] ?? '') === $actorAJoinId,
        'a forced fresh correction join still excludes segments covered by another active immutable join owned by the same actor');

    $actorALocalOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', $actorAJoinId));
    $assert(!array_key_exists('bundle', $actorALocalOrder)
        && cms_multilingual_order_immutable_bundle($actorALocalOrder) === $actorIsolationBundle,
        'the immutable bundle helper restores the exact source bundle from GitHub when the local order index stores metadata only');
    $actorBLocalOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', $actorBJoinId));
    $actorBRemotePath = (string) ($actorBLocalOrder['order_path'] ?? '');
    $actorBRemoteRaw = $remoteFiles[$actorBRemotePath] ?? null;
    if (!is_string($actorBRemoteRaw)) throw new RuntimeException('Actor B immutable remote order fixture is missing.');
    $actorBCorruptRemote = json_decode($actorBRemoteRaw, true, 64, JSON_THROW_ON_ERROR);
    $actorBCorruptRemote['bundle']['content_packages'][0]['source']['sha256'] = str_repeat('d', 64);
    $remoteFiles[$actorBRemotePath] = json_encode($actorBCorruptRemote, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $actorOrderCountBeforeCorruptRead = count(cms_order_chatgpt_local_orders('multilingual'));
    $actorBCorruptResult = cms_multilingual_queue_locale_join_bundle('ar', [$actorIsolationPackage], [], 99);
    $actorOrderCountAfterCorruptRead = count(cms_order_chatgpt_local_orders('multilingual'));
    $remoteFiles[$actorBRemotePath] = $actorBRemoteRaw;
    $assert(($actorBCorruptResult['status'] ?? '') === 'order-state-unverified'
        && $actorOrderCountAfterCorruptRead === $actorOrderCountBeforeCorruptRead,
        'a sent join with a mismatched immutable bundle hash is not reused and cannot trigger a duplicate replacement order');

    // Rejected-order deletion must remove only its own records, return every SEO
    // content identity from the nested package, and prevent stale remote files
    // from recreating the deleted local order on the next synchronization.
    $deleteId = 'seo-delete-lifecycle-20261228';
    $deletePackage = [
        'schema_version' => 1,
        'module' => 'seo',
        'internal_order_id' => $deleteId,
        'package_type' => 'seo_package_request',
        'created_at' => gmdate(DATE_ATOM),
        'seo_package' => [
            'format' => 'kaveh-seo-package',
            'schema' => 2,
            'items' => [
                ['content_id' => 'page-delete-lifecycle-1'],
                ['content_id' => 'article-delete-lifecycle-2'],
            ],
        ],
    ];
    cms_order_chatgpt_submit_readable('seo', $deleteId, $deletePackage, ['title' => 'Rejected SEO deletion test']);
    cms_order_chatgpt_update_local_order('seo', $deleteId, ['status' => 'needs_revision']);
    $deleteOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', $deleteId));
    $deleteOrderPath = cms_order_chatgpt_remote_order_path('seo', 'orders', $deleteId, $deleteOrder);
    $deleteStatusPath = cms_order_chatgpt_remote_order_path('seo', 'status', $deleteId, $deleteOrder);
    $deleteDeliveryPath = cms_order_chatgpt_remote_order_path('seo', 'deliveries', $deleteId, $deleteOrder);
    $deleteOutbox = cms_order_chatgpt_json_read(cms_order_chatgpt_private_root() . '/outbox/seo/' . $deleteId . '.json');
    cms_order_chatgpt_github_write($deleteOrderPath, $deleteOutbox, 'Rejected SEO order fixture');
    cms_order_chatgpt_github_write($deleteStatusPath, [
        'schema_version' => 1, 'site_id' => CMS_SITE_ID, 'module' => 'seo',
        'order_id' => $deleteId, 'status' => 'needs_revision', 'updated_at' => gmdate(DATE_ATOM),
    ], 'Rejected SEO status fixture');
    cms_order_chatgpt_github_write($deleteDeliveryPath, [
        'schema_version' => 1, 'site_id' => CMS_SITE_ID, 'module' => 'seo',
        'order_id' => $deleteId, 'delivery_type' => 'seo_package', 'status' => 'ready',
    ], 'Rejected SEO delivery fixture');
    $staleOrderRaw = $remoteFiles[$deleteOrderPath];
    $staleStatusRaw = $remoteFiles[$deleteStatusPath];
    $staleDeliveryRaw = $remoteFiles[$deleteDeliveryPath];
    $deletedOrder = cms_order_chatgpt_delete_rejected_order('seo', $deleteId);
    $assert(($deletedOrder['content_ids'] ?? []) === ['page-delete-lifecycle-1', 'article-delete-lifecycle-2'],
        'SEO deletion extracts all content IDs from seo_package.items rather than relying on a root content_id');
    $assert(!is_file(cms_order_chatgpt_local_path('orders', 'seo', $deleteId))
        && !isset($remoteFiles[$deleteOrderPath]) && !isset($remoteFiles[$deleteStatusPath]) && !isset($remoteFiles[$deleteDeliveryPath]),
        'rejected-order deletion removes its local order and verifies all owned GitHub files are absent');
    $deletedFilename = (string) ($deleteOrder['remote_order_filename'] ?? '');
    $assert($deletedFilename !== '' && cms_order_chatgpt_order_is_tombstoned('seo', $deleteId, $deletedFilename),
        'the private deletion ledger is durable and addressable by both internal ID and readable filename');
    // Simulate an old remote backup or stale writer restoring the three files.
    $remoteFiles[$deleteOrderPath] = $staleOrderRaw;
    $remoteFiles[$deleteStatusPath] = $staleStatusRaw;
    $remoteFiles[$deleteDeliveryPath] = $staleDeliveryRaw;
    $deletedSync = cms_order_chatgpt_sync_module('seo');
    $ignoredDeletedStatuses = array_filter($deletedSync['ignored_statuses'] ?? [], static fn($name): bool => $name === $deletedFilename);
    $ignoredDeletedDeliveries = array_filter($deletedSync['ignored'] ?? [], static fn($name): bool => $name === $deletedFilename);
    $assert(!is_file(cms_order_chatgpt_local_path('orders', 'seo', $deleteId))
        && count($ignoredDeletedStatuses) === 1 && count($ignoredDeletedDeliveries) === 1
        && in_array($deletedFilename, $deletedSync['ignored_by_kind']['status'] ?? [], true)
        && in_array($deletedFilename, $deletedSync['ignored_by_kind']['deliveries'] ?? [], true),
        'sync ignores reappearing status and delivery files for a tombstoned order without resurrecting it and preserves separate per-kind counts');
    $deletedIgnore = array_values(array_filter($deletedSync['ignored_details'] ?? [], static fn(array $detail): bool =>
        ($detail['kind'] ?? '') === 'deliveries' && ($detail['file'] ?? '') === $deletedFilename
    ));
    $assert(count($deletedIgnore) === 1
        && ($deletedIgnore[0]['reason_code'] ?? '') === 'tombstoned_order'
        && ($deletedIgnore[0]['classification'] ?? '') === 'terminal',
        'reappearing tombstoned deliveries expose an explicit terminal reason instead of an unexplained ignored count');

    // A mid-flight GitHub failure must leave the source order available so
    // the same deletion can be retried without losing its replacement payload.
    $retryDeleteId = 'seo-delete-retry-20261228';
    $retryPackage = [
        'schema_version' => 1, 'module' => 'seo', 'internal_order_id' => $retryDeleteId,
        'package_type' => 'seo_package_request', 'created_at' => gmdate(DATE_ATOM),
        'seo_package' => ['format' => 'kaveh-seo-package', 'schema' => 2,
            'items' => [['content_id' => 'page-delete-retry-1']]],
    ];
    cms_order_chatgpt_submit_readable('seo', $retryDeleteId, $retryPackage, ['title' => 'Retry SEO deletion test']);
    cms_order_chatgpt_update_local_order('seo', $retryDeleteId, ['status' => 'needs_revision']);
    $retryLocal = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', $retryDeleteId));
    $retryOutbox = cms_order_chatgpt_json_read(cms_order_chatgpt_private_root() . '/outbox/seo/' . $retryDeleteId . '.json');
    $retryOrderPath = cms_order_chatgpt_remote_order_path('seo', 'orders', $retryDeleteId, $retryLocal);
    $retryStatusPath = cms_order_chatgpt_remote_order_path('seo', 'status', $retryDeleteId, $retryLocal);
    $retryDeliveryPath = cms_order_chatgpt_remote_order_path('seo', 'deliveries', $retryDeleteId, $retryLocal);
    cms_order_chatgpt_github_write($retryOrderPath, $retryOutbox, 'Retry SEO order fixture');
    cms_order_chatgpt_github_write($retryStatusPath, [
        'schema_version' => 1, 'site_id' => CMS_SITE_ID, 'module' => 'seo',
        'order_id' => $retryDeleteId, 'status' => 'needs_revision', 'updated_at' => gmdate(DATE_ATOM),
    ], 'Retry SEO status fixture');
    cms_order_chatgpt_github_write($retryDeliveryPath, [
        'schema_version' => 1, 'site_id' => CMS_SITE_ID, 'module' => 'seo',
        'order_id' => $retryDeleteId, 'delivery_type' => 'seo_package', 'status' => 'ready',
    ], 'Retry SEO delivery fixture');
    $failDeletePath = $retryDeliveryPath;
    $deleteFailed = false;
    try {
        cms_order_chatgpt_delete_rejected_order('seo', $retryDeleteId);
    } catch (RuntimeException) {
        $deleteFailed = true;
    }
    $assert($deleteFailed && is_file(cms_order_chatgpt_local_path('orders', 'seo', $retryDeleteId))
        && isset($remoteFiles[$retryOrderPath]) && !isset($remoteFiles[$retryStatusPath])
        && isset($remoteFiles[$retryDeliveryPath]),
        'a GitHub failure after partial cleanup leaves the source order and local index intact for retry');
    $failDeletePath = null;
    $retriedDelete = cms_order_chatgpt_delete_rejected_order('seo', $retryDeleteId);
    $assert(($retriedDelete['content_ids'] ?? []) === ['page-delete-retry-1']
        && !is_file(cms_order_chatgpt_local_path('orders', 'seo', $retryDeleteId))
        && !isset($remoteFiles[$retryOrderPath]) && !isset($remoteFiles[$retryStatusPath])
        && !isset($remoteFiles[$retryDeliveryPath]),
        'retry recovers the original SEO payload and completes deletion after a transient GitHub failure');

    $centralSource = (string) file_get_contents(dirname(__DIR__) . '/app/order_chatgpt.php');
    $assert(str_contains($centralSource, "$" . "orderPackage['expected_delivery_path']") && str_contains($centralSource, "$" . "packageDeliveryPath === $" . "expectedDeliveryPath"), 'Google Reports legacy mapping recovery validates the canonical expected_delivery_path field');
    $seoSource = (string) file_get_contents(dirname(__DIR__) . '/seo/order-chatgpt.php');
    $translationSource = (string) file_get_contents(dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php');
    $googleSource = (string) file_get_contents(dirname(__DIR__) . '/modules/google_reports/lib.php');
    $contentSource = (string) file_get_contents(dirname(__DIR__) . '/modules/content_studio/lib.php');
    $assert(str_contains($seoSource, "cms_order_chatgpt_remote_order_path('seo', 'status'"), 'SEO revision status uses its allocated readable remote filename');
    $assert(str_contains($centralSource, "\$order['seo_package']['items']") && str_contains($centralSource, 'cms_order_chatgpt_order_is_tombstoned($module, $id, $name)'), 'central order deletion extracts nested SEO identities and sync checks durable tombstones');
    $assert(str_contains($translationSource, "cms_order_chatgpt_remote_order_path('multilingual', 'status'"), 'multilingual revision status uses its allocated readable remote filename');
    $assert(str_contains($googleSource, "'downloaded_deliveries' => \$synced['deliveries'] ?? []"), 'Google Reports returns the central delivery download list separately from imported reports');
    $assert(str_contains($googleSource, "'failures' => \$failures") && str_contains($googleSource, "'deferred' =>"), 'Google Reports distinguishes rejected files from retryable deferred imports and exposes exact diagnostics');
    $assert(str_contains($contentSource, "'sync_errors'=>\$sync['errors']??[]") && str_contains($contentSource, "'failures'=>\$failures"), 'Content Studio exposes central synchronization and per-order import diagnostics');
    $assert(str_contains($seoSource, "'deferred' => \$deferred") && str_contains($translationSource, "'deferred' => \$deferred") && str_contains($contentSource, "'deferred'=>\$deferred"), 'SEO, Content Studio and multilingual imports keep transient failures retryable instead of counting them as rejected deliveries');

    $githubAdminSource = (string) file_get_contents(dirname(__DIR__) . '/admin/github.php');
    $githubTransportSource = (string) file_get_contents(dirname(__DIR__) . '/app/github.php');
    $assert(str_contains($githubTransportSource, 'CURLOPT_CONNECTTIMEOUT => 10')
        && str_contains($githubTransportSource, 'CURLOPT_TIMEOUT => 30')
        && str_contains($githubTransportSource, 'CURLOPT_LOW_SPEED_TIME => 20'),
        'GitHub publishing allows a bounded network window suitable for slow HTTPS routes');
    $assert(str_contains($githubAdminSource, 'in_array($action, [\'publish_multilingual_orders\', \'refresh_multilingual_orders\'], true)')
        && str_contains($githubAdminSource, 'روند سفارش JSON ترجمه غیرفعال شده است')
        && !str_contains($githubAdminSource, 'name="action" value="publish_multilingual_orders"'),
        'legacy multilingual JSON order publishing and refresh actions are disabled in the GitHub admin');
    $assert(str_contains($githubAdminSource, 'if ($replacementIsRemote)')
        && str_contains($githubAdminSource, '$replacementJson = $promptJson($replacementLocalOrder);')
        && str_contains($githubAdminSource, '[BEGIN ORDER JSON]')
        && str_contains($githubAdminSource, '[END ORDER JSON]')
        && str_contains($githubAdminSource, 'JSON کامل را فقط از order_path دقیق بالا دریافت کن'),
        'the one-click prompt fetches published replacement bundles by path and embeds only unpublished local orders');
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
    $assert(str_contains($githubAdminSource, "'multilingual' => ['label' => 'ترجمه محتوا'")
        && !str_contains($githubAdminSource, 'multilingual_shared')
        && str_contains($githubAdminSource, "$" . "countModule = $" . "module")
        && !str_contains($githubAdminSource, '$isSharedTranslationOrder')
        && str_contains($githubAdminSource, "$" . "promptActualModule = $" . "moduleSlug"),
        'GitHub order summary combines content and shared-site translations in one multilingual card');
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
