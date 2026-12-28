<?php
declare(strict_types=1);

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'order-chatgpt-recovery-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Cannot create order recovery test root.');
}
define('CMS_PRIVATE_PATH', $root);
define('CMS_BRAND_REFERENCE_FOLDER', 'akampack/docs-brand');
define('CMS_SITE_ID', '7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10');
define('CMS_GITHUB_TEST_TRANSPORT', true);

$remoteFiles = [];
$putCount = 0;
$dropNextPutResponse = true;
$dropCompletionResponse = true;
$GLOBALS['cms_github_test_transport'] = static function (string $method, string $path, array $payload) use (&$remoteFiles, &$putCount, &$dropNextPutResponse, &$dropCompletionResponse): array {
    if ($method === 'GET') {
        if (!isset($remoteFiles[$path])) {
            return [];
        }
        $raw = $remoteFiles[$path];
        return [
            'path' => $path,
            'type' => 'file',
            'sha' => sha1('blob ' . strlen($raw) . "\0" . $raw),
            'encoding' => 'base64',
            'content' => base64_encode($raw),
        ];
    }
    if ($method !== 'PUT') {
        throw new RuntimeException('Unexpected method in fake GitHub transport.');
    }
    $putCount++;
    if (isset($remoteFiles[$path]) && !isset($payload['sha'])) {
        throw new RuntimeException('GitHub create-only conflict: remote file already exists.');
    }
    $encoded = $payload['content'] ?? null;
    $raw = is_string($encoded) ? base64_decode($encoded, true) : false;
    if (!is_string($raw) || $raw === '') {
        throw new RuntimeException('Fake GitHub received invalid file content.');
    }
    $remoteFiles[$path] = $raw;
    $sha = sha1('blob ' . strlen($raw) . "\0" . $raw);
    if ($dropNextPutResponse) {
        $dropNextPutResponse = false;
        throw new RuntimeException('Simulated connection loss after GitHub accepted the order.');
    }
    $decodedPayload = json_decode($raw, true);
    if (is_array($decodedPayload) && ($decodedPayload['queue_status'] ?? null) === 'completed' && $dropCompletionResponse) {
        $dropCompletionResponse = false;
        throw new RuntimeException('Simulated connection loss after GitHub accepted the completion marker.');
    }
    return [
        'content' => ['path' => $path, 'sha' => $sha],
        'commit' => ['sha' => str_repeat('a', 40)],
    ];
};

require_once dirname(__DIR__) . '/app/github.php';
require_once dirname(__DIR__) . '/app/order_chatgpt.php';
require_once dirname(__DIR__) . '/app/order_chatgpt_automation.php';
require_once dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Order recovery integration test failed: ' . $message);
    }
};

$fingerprintFixture = [
    'public_id' => '01JGFJJ0000000000000000001',
    'content_type' => 'article',
    'status' => 'published',
    'title' => 'Revision one',
    'slug' => 'revision-one',
    'excerpt' => 'Summary',
    'source_hash' => hash('sha256', 'revision-one'),
    'seo_title' => 'SEO title',
    'seo_description' => 'SEO description',
    'seo_keyword' => 'stretch film',
];
$fingerprintOne = cms_order_chatgpt_content_event_fingerprint($fingerprintFixture, ['ar', 'en']);
$fingerprintSame = cms_order_chatgpt_content_event_fingerprint($fingerprintFixture, ['ar', 'en']);
$assert(hash_equals($fingerprintOne['fingerprint'], $fingerprintSame['fingerprint']),
    'identical content snapshots produce a stable automation fingerprint');
$changedFixture = $fingerprintFixture;
$changedFixture['title'] = 'Revision two';
$changedFixture['source_hash'] = hash('sha256', 'revision-two');
$fingerprintChanged = cms_order_chatgpt_content_event_fingerprint($changedFixture, ['ar', 'en']);
$assert(!hash_equals($fingerprintOne['fingerprint'], $fingerprintChanged['fingerprint']),
    'a newer content revision receives a different automation fingerprint');
$assert(!hash_equals(
    $fingerprintOne['fingerprint'],
    cms_order_chatgpt_content_event_fingerprint($fingerprintFixture, ['ar', 'en'], 'publication:revision-one')['fingerprint']
), 'publication transitions remain distinct from ordinary content-save events');
$remove = static function (string $path) use (&$remove): void {
    if (!file_exists($path) && !is_link($path)) {
        return;
    }
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $remove($path . DIRECTORY_SEPARATOR . $name);
            }
        }
        @rmdir($path);
        return;
    }
    @unlink($path);
};

try {
    $returnOrderId = 'return-test-0001';
    $returnOrder = [
        'schema_version' => 1, 'module' => 'multilingual', 'order_id' => $returnOrderId,
        'internal_order_id' => $returnOrderId, 'request_id' => 'multilingual-en-91',
        'status' => 'delivery_received', 'remote_order_filename' => 'multilingual-en-91.json',
        'expected_delivery_path' => cms_order_chatgpt_remote_directory('multilingual', 'deliveries') . '/multilingual-en-91.json',
    ];
    cms_order_chatgpt_json_write(cms_order_chatgpt_local_path('orders', 'multilingual', $returnOrderId), $returnOrder);
    $returnDelivery = [
        'schema_version' => 1, 'module' => 'multilingual', 'order_id' => $returnOrderId,
        'internal_order_id' => $returnOrderId, 'request_id' => 'multilingual-en-91',
        'status' => 'ready', 'segments' => [['id' => 's-return', 'text' => 'incomplete']],
    ];
    cms_order_chatgpt_json_write(cms_order_chatgpt_local_path('deliveries', 'multilingual', $returnOrderId), $returnDelivery);
    $returnedRecord = cms_order_chatgpt_mark_delivery_returned(
        'multilingual', $returnOrderId, 'قطعه ترجمه‌شده ناقص است.', 'DomainException', null, 'multilingual-en-91.json', false
    );
    $returnedOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', $returnOrderId));
    $returnedDeliveryCopy = cms_order_chatgpt_json_read(cms_order_chatgpt_private_root() . '/' . $returnedRecord['local_delivery_path']);
    $returnedRecords = cms_order_chatgpt_list_returned_deliveries('multilingual');
    $assert(($returnedOrder['status'] ?? '') === 'returned'
        && ($returnedOrder['return_reason'] ?? '') === 'قطعه ترجمه‌شده ناقص است.'
        && ($returnedRecords[0]['site_id'] ?? '') === CMS_SITE_ID
        && $returnedDeliveryCopy === $returnDelivery
        && count(array_filter($returnedRecords, static fn(array $item): bool => ($item['order_id'] ?? '') === $returnOrderId)) === 1,
        'permanent delivery failures are archived with an immutable payload and a durable reason while the order is marked returned');
    $seoAdapterSource = (string) file_get_contents(dirname(__DIR__) . '/seo/order-chatgpt.php');
    $assert(str_contains($seoAdapterSource, "'site_id' => cms_order_chatgpt_site_id()")
        && str_contains($seoAdapterSource, "'status' => 'needs_revision'"),
        'SEO revision status records satisfy the site-scoped GitHub write contract');
    $assert(str_contains($syncCoreSource = (string) file_get_contents(dirname(__DIR__) . '/app/order_chatgpt.php'), 'cms_order_chatgpt_resolve_returned_orphans_for_source')
        && str_contains($syncCoreSource, "'site_id' => cms_order_chatgpt_site_id()"),
        'returned reason files carry the installation identity and changed orphan sources close their prior return record');
    $assert(cms_order_chatgpt_returned_delivery_is_unchanged($returnedOrder, $returnDelivery),
        'an unchanged returned delivery is recognized and will not be re-imported on every refresh');
    $returnedOrderWithBlob = $returnedOrder;
    $returnedOrderWithBlob['returned_remote_blob_sha'] = str_repeat('c', 40);
    $assert(cms_order_chatgpt_returned_blob_is_unchanged($returnedOrderWithBlob, str_repeat('c', 40))
        && !cms_order_chatgpt_returned_blob_is_unchanged($returnedOrderWithBlob, str_repeat('d', 40)),
        'unchanged malformed JSON is deduplicated by GitHub blob SHA and a new blob is retried');
    $correctedReturnDelivery = $returnDelivery;
    $correctedReturnDelivery['segments'][0]['text'] = 'complete translated segment';
    $assert(!cms_order_chatgpt_returned_delivery_is_unchanged($returnedOrder, $correctedReturnDelivery),
        'a corrected delivery with a new payload hash is allowed back into validation');
    $syncCoreSource = (string) file_get_contents(dirname(__DIR__) . '/app/order_chatgpt.php');
    $returnedStatusGuard = strpos($syncCoreSource, "if (\$kind === 'status' && (\$currentOrder['status'] ?? '') === 'returned')");
    $returnedDeliveryGuard = strpos($syncCoreSource, 'cms_order_chatgpt_returned_delivery_is_unchanged($currentOrder, $remote)');
    $assert(is_int($returnedStatusGuard) && is_int($returnedDeliveryGuard),
        'stale remote status records cannot revive a returned order and corrected-delivery hashes remain guarded');
    $mismatchedReportedId = cms_order_chatgpt_capture_returned_import_issues('multilingual', [
        'failures' => [[
            'order_id' => 'stale-reported-order-0001', 'file' => 'multilingual-en-91.json',
            'type' => 'DomainException', 'message' => 'قطعه ترجمه‌شده ناقص است.',
        ]],
    ], false);
    $assert(isset($mismatchedReportedId['keys']['stale-reported-order-0001'])
        && isset($mismatchedReportedId['keys'][$returnOrderId]),
        'diagnostic suppression retains both the originally reported ID and the locally resolved order ID');
    $capturedIssue = cms_order_chatgpt_capture_returned_import_issues('multilingual', [
        'failures' => [['order_id' => $returnOrderId, 'type' => 'DomainException', 'message' => 'قطعه ناقص است.']],
        'deferred' => [],
    ], false);
    $assert(($capturedIssue['count'] ?? 0) === 1
        && count(array_filter(cms_order_chatgpt_list_returned_deliveries('multilingual'), static fn(array $item): bool => ($item['order_id'] ?? '') === $returnOrderId)) === 1,
        'capturing the same already-returned payload is idempotent and does not create duplicate return records');
    $resolvedReturnCount = cms_order_chatgpt_resolve_returned_deliveries('multilingual', $returnOrderId);
    $activeReturnedRecords = array_filter(
        cms_order_chatgpt_list_returned_deliveries('multilingual'),
        static fn(array $item): bool => ($item['order_id'] ?? '') === $returnOrderId
    );
    $assert($resolvedReturnCount === 1 && $activeReturnedRecords === [],
        'a corrected delivery closes the previous return record while preserving its archived file and reason history');
    $unparseableOrderId = 'return-test-0002';
    cms_order_chatgpt_json_write(cms_order_chatgpt_local_path('orders', 'multilingual', $unparseableOrderId), [
        'schema_version' => 1, 'module' => 'multilingual', 'order_id' => $unparseableOrderId,
        'internal_order_id' => $unparseableOrderId, 'request_id' => 'multilingual-en-92',
        'status' => 'delivery_received', 'remote_order_filename' => 'multilingual-en-92.json',
        'expected_delivery_path' => cms_order_chatgpt_remote_directory('multilingual', 'deliveries') . '/multilingual-en-92.json',
    ]);
    $unparseableReturn = cms_order_chatgpt_mark_delivery_returned(
        'multilingual', $unparseableOrderId, 'فایل تحویل JSON معتبر نیست.', 'JsonException', null,
        'multilingual-en-92.json', false, str_repeat('b', 40)
    );
    $unparseableOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', $unparseableOrderId));
    $assert(($unparseableOrder['returned_remote_blob_sha'] ?? '') === str_repeat('b', 40)
        && empty($unparseableReturn['delivery_available']),
        'malformed JSON deliveries retain the GitHub blob identity so an unchanged bad file is not retried on every refresh');
    $orphanReturn = cms_order_chatgpt_mark_orphan_delivery_returned(
        'multilingual', 'unmapped-delivery.json', '', 'فایل تحویل به سفارش محلی قابل اتصال نیست.',
        'LocalOrderMappingMissing', str_repeat('e', 40), false
    );
    $orphanReturnAgain = cms_order_chatgpt_mark_orphan_delivery_returned(
        'multilingual', 'unmapped-delivery.json', '', 'فایل تحویل به سفارش محلی قابل اتصال نیست.',
        'LocalOrderMappingMissing', str_repeat('e', 40), false
    );
    $orphanRecords = array_filter(
        cms_order_chatgpt_list_returned_deliveries('multilingual'),
        static fn(array $item): bool => !empty($item['orphan']) && ($item['fingerprint'] ?? '') === ($orphanReturn['fingerprint'] ?? '')
    );
    $assert(($orphanReturn['order_id'] ?? '') === ($orphanReturnAgain['order_id'] ?? '')
        && ($orphanReturn['site_id'] ?? '') === CMS_SITE_ID
        && count($orphanRecords) === 1 && ($orphanReturn['source_delivery_path'] ?? '') === cms_order_chatgpt_remote_directory('multilingual', 'deliveries') . '/unmapped-delivery.json',
        'unmapped malformed/duplicate files enter the returned queue once with their original path and reason');
    $deferredLocalRequest = cms_order_chatgpt_capture_returned_import_issues('google_reports', [
        'deferred' => ['google-reports-1.json'],
        'failures' => [[
            'file' => 'google-reports-1.json', 'type' => 'LocalRequestMissing',
            'message' => 'درخواست محلی گزارش پیدا نشد.',
        ]],
    ], false);
    $assert($deferredLocalRequest['records'] === [],
        'missing local Google Reports request state remains deferred and is not misclassified as a bad ChatGPT delivery');
    $deferredPermanent = cms_order_chatgpt_capture_returned_import_issues('multilingual', [
        'deferred' => ['multilingual-en-93.json'],
        'failures' => [[
            'order_id' => $returnOrderId, 'file' => 'multilingual-en-93.json',
            'type' => 'DomainException', 'message' => 'قطعه ترجمه‌شده ناقص است.',
        ]],
    ], false);
    $assert(isset($deferredPermanent['keys'][$returnOrderId]),
        'permanent validation failures are quarantined even if an adapter also reported the file as deferred');
    $capturedOrphan = cms_order_chatgpt_capture_returned_import_issues('multilingual', [
        'errors' => [[
            'order_id' => 'unknown-order-0001', 'file' => 'unknown-delivery.json',
            'type' => 'LocalOrderMappingMissing', 'message' => 'سفارش متناظر پیدا نشد.',
            'remote_path' => cms_order_chatgpt_remote_directory('multilingual', 'deliveries') . '/unknown-delivery.json',
        ]],
    ], false);
    $assert(isset($capturedOrphan['keys']['unknown-order-0001'])
        && isset($capturedOrphan['keys']['unknown-delivery.json'])
        && count(array_filter($capturedOrphan['records'], static fn(array $item): bool => !empty($item['orphan']))) === 1,
        'unmapped permanent errors are archived and suppressed from the top-level error banner by their original identifiers');

    $contentStudioSource = (string) file_get_contents(dirname(__DIR__) . '/modules/content_studio/lib.php');
    $googleReportsSource = (string) file_get_contents(dirname(__DIR__) . '/modules/google_reports/lib.php');
    $assert(str_contains($contentStudioSource, "if((\$localOrder['status']??'')==='returned')continue;")
        && str_contains($googleReportsSource, 'if (isset($returnedOrderFiles[$name])) continue;'),
        'Content Studio and Google Reports do not retry an unchanged returned delivery until a new delivery version arrives');

    $githubAdminSource = (string) file_get_contents(dirname(__DIR__) . '/admin/github.php');
    $assert(str_contains($githubAdminSource, 'cms_order_chatgpt_capture_returned_import_issues')
        && str_contains($githubAdminSource, 'github-returned-count')
        && str_contains($githubAdminSource, 'مرجوعی')
        && str_contains($githubAdminSource, 'returned_reason_path'),
        'GitHub dashboard exposes returned counts and gives ChatGPT the returned folder and exact reason paths');
    $assert(str_contains($githubAdminSource, "\$displayStateLabel=\$state==='returned'?'مرجوعی'")
        && str_contains($githubAdminSource, "\$contentQueued=\$state!=='returned'"),
        'returned status always takes precedence over stale outbox metadata in the order list');

    $automationSource = file_get_contents(dirname(__DIR__) . '/app/order_chatgpt_automation.php');
    $assert(is_string($automationSource)
        && str_contains($automationSource, 'function cms_order_chatgpt_reconcile_published_content_events')
        && str_contains($automationSource, 'content_type IN (\'page\', \'article\')')
        && str_contains($automationSource, 'cms_order_chatgpt_reconcile_published_content_events($pdo, $forceReconcile)')
        && strpos($automationSource, 'cms_order_chatgpt_reconcile_published_content_events($pdo, $forceReconcile)') < strpos($automationSource, '$pendingFiles = []')
        && str_contains($automationSource, "'translation_reconcile'")
        && str_contains($automationSource, 'cms_order_chatgpt_content_event_is_processable'),
        'worker backfills every published page/article before processing the durable event queue');

    $assert(is_string($automationSource)
        && str_contains($automationSource, 'superseded-by-newer-content-revision')
        && strpos($automationSource, 'superseded-by-newer-content-revision') < strpos($automationSource, 'cms_seo_create_auto_chatgpt_order'),
        'worker skips obsolete queued revisions before creating SEO or translation orders');

    $assert(is_string($automationSource)
        && str_contains($automationSource, 'function cms_order_chatgpt_with_content_event_lock')
        && str_contains($automationSource, "'content-event-' . hash('sha256', \$contentId . ':' . \$fingerprint)")
        && str_contains($automationSource, 'cms_order_chatgpt_open_submit_lock($lockPath)')
        && substr_count($automationSource, 'cms_order_chatgpt_with_content_event_lock(') >= 3,
        'enqueue and worker processing share a persistent per-revision lock, preventing read-modify-write races');
    $eventDirectoryAssignment = strpos($automationSource, '$directory = cms_order_chatgpt_private_root() . \'/events/content\';');
    $eventDirectoryReady = strpos($automationSource, 'if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))');
    $enqueuePathAssignment = strpos($automationSource, '$path = $directory . DIRECTORY_SEPARATOR . $contentId . \'-\' . $fingerprint . \'.json\';');
    $enqueueLockCall = strpos($automationSource, 'return cms_order_chatgpt_with_content_event_lock($contentId, $fingerprint');
    $enqueueWrite = strpos($automationSource, 'cms_order_chatgpt_json_write($path, [', $enqueueLockCall === false ? 0 : $enqueueLockCall);
    $processorLockCall = strpos($automationSource, 'cms_order_chatgpt_with_content_event_lock($eventLockContentId');
    $processorRead = strpos($automationSource, '$event = cms_order_chatgpt_json_read($path)', $processorLockCall === false ? 0 : $processorLockCall);
    $assert($eventDirectoryAssignment !== false && $eventDirectoryReady !== false
        && $eventDirectoryAssignment < $eventDirectoryReady && $eventDirectoryReady < $enqueuePathAssignment
        && $enqueuePathAssignment !== false && $enqueueLockCall !== false && $enqueuePathAssignment < $enqueueLockCall
        && $enqueueWrite !== false && $enqueueWrite > $enqueueLockCall
        && $processorLockCall !== false && $processorRead !== false && $processorRead > $processorLockCall,
        'event path is defined before the enqueue lock and event creation/processing perform read-write sequences under the same revision lock');

    $eventPdo = new PDO('sqlite::memory:');
    $eventPdo->exec('CREATE TABLE content_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT NOT NULL UNIQUE,
        content_type TEXT NOT NULL, title TEXT NOT NULL, slug TEXT NOT NULL,
        excerpt TEXT NOT NULL, status TEXT NOT NULL, source_hash TEXT NOT NULL, seo_title TEXT NOT NULL,
        seo_description TEXT NOT NULL, seo_keyword TEXT NOT NULL, author_id INTEGER NOT NULL
    )');
    $eventInsert = $eventPdo->prepare('INSERT INTO content_items
        (public_id, content_type, title, slug, excerpt, status, source_hash, seo_title, seo_description, seo_keyword, author_id)
        VALUES (:id, :type, :title, :slug, :excerpt, :status, :hash, :seo_title, :seo_description, :seo_keyword, :author)');
    $eventInsert->execute([
        'id' => $fingerprintFixture['public_id'], 'type' => 'article', 'title' => 'Event enqueue fixture',
        'slug' => 'event-enqueue-fixture', 'excerpt' => 'Fixture excerpt', 'status' => 'published',
        'hash' => hash('sha256', 'event-enqueue-fixture'), 'seo_title' => 'Event SEO title',
        'seo_description' => 'Event SEO description', 'seo_keyword' => 'event keyword', 'author' => 1,
    ]);
    $firstEnqueue = cms_order_chatgpt_enqueue_content_event($eventPdo, $fingerprintFixture['public_id']);
    $eventFiles = glob(cms_order_chatgpt_private_root() . '/events/content/*.json') ?: [];
    $assert(!empty($firstEnqueue['queued']) && count($eventFiles) === 1,
        'real enqueue writes one durable pending event using the deterministic path');
    $storedEvent = cms_order_chatgpt_json_read($eventFiles[0]);
    $assert(($storedEvent['status'] ?? '') === 'pending'
        && ($storedEvent['content_id'] ?? '') === $fingerprintFixture['public_id'],
        'newly enqueued event persists its source identity and pending state');
    $duplicateEnqueue = cms_order_chatgpt_enqueue_content_event($eventPdo, $fingerprintFixture['public_id']);
    $assert(!empty($duplicateEnqueue['duplicate']) && count(glob(cms_order_chatgpt_private_root() . '/events/content/*.json') ?: []) === 1,
        're-enqueueing an unchanged content revision deduplicates to the same event file');

    $storedEvent['status'] = 'waiting';
    $storedEvent['result'] = 'multilingual-module-update-required-or-inactive';
    cms_order_chatgpt_json_write($eventFiles[0], $storedEvent);
    $moduleReactivationRetry = cms_order_chatgpt_enqueue_content_event($eventPdo, $fingerprintFixture['public_id']);
    $assert(!empty($moduleReactivationRetry['queued']) && !empty($moduleReactivationRetry['retried'])
        && count(glob(cms_order_chatgpt_private_root() . '/events/content/*.json') ?: []) === 1,
        'a waiting translation event is retried when the multilingual module becomes active again');

    $eventInsert->execute([
        'id' => '01JGFJJ0000000000000000002', 'type' => 'page', 'title' => 'Previously unqueued published page',
        'slug' => 'previously-unqueued-page', 'excerpt' => 'Page excerpt', 'status' => 'published',
        'hash' => hash('sha256', 'previously-unqueued-page'), 'seo_title' => 'Page SEO title',
        'seo_description' => 'Page SEO description', 'seo_keyword' => 'page keyword', 'author' => 1,
    ]);
    $backfill = cms_order_chatgpt_reconcile_published_content_events($eventPdo);
    $backfilledFiles = glob(cms_order_chatgpt_private_root() . '/events/content/*.json') ?: [];
    $translationEvents = [];
    foreach ($backfilledFiles as $backfilledFile) {
        $backfilledEvent = cms_order_chatgpt_json_read($backfilledFile);
        if (($backfilledEvent['event_type'] ?? '') === 'translation_reconcile') {
            $translationEvents[] = $backfilledEvent;
        }
    }
    $assert(($backfill['scanned'] ?? 0) === 2 && ($backfill['queued'] ?? 0) === 2
        && ($backfill['duplicates'] ?? 0) === 0 && count($backfilledFiles) === 3
        && count($translationEvents) === 2
        && ($translationEvents[0]['content']['event_revision'] ?? '') === 'translation-reconcile-per-locale-v3',
        'published-content reconciliation creates a new translation-only event for every published page/article without rewriting older events');
    $backfillAgain = cms_order_chatgpt_reconcile_published_content_events($eventPdo);
    $assert(($backfillAgain['status'] ?? '') === 'throttled'
        && ($backfillAgain['scanned'] ?? 0) === 0
        && count(glob(cms_order_chatgpt_private_root() . '/events/content/*.json') ?: []) === 3,
        'versioned published-content reconciliation is throttled between scans and never creates duplicate event files');
    $forcedBackfill = cms_order_chatgpt_reconcile_published_content_events($eventPdo, true);
    $assert(($forcedBackfill['status'] ?? '') === 'reconciled'
        && ($forcedBackfill['scanned'] ?? 0) === 2
        && ($forcedBackfill['queued'] ?? 0) === 0
        && ($forcedBackfill['duplicates'] ?? 0) === 2,
        'an explicit admin reconciliation bypasses the worker throttle while preserving deterministic event deduplication');
    $assert(cms_order_chatgpt_content_event_is_processable([
        'schema_version' => 1,
        'event_type' => 'translation_reconcile',
        'status' => 'pending',
        'content_id' => $fingerprintFixture['public_id'],
        'fingerprint' => str_repeat('a', 64),
    ]), 'backfill-created translation_reconcile events are eligible for processing');
    $assert(!cms_order_chatgpt_content_event_is_processable([
        'schema_version' => 1,
        'event_type' => 'unknown_event',
        'status' => 'pending',
        'content_id' => $fingerprintFixture['public_id'],
        'fingerprint' => str_repeat('a', 64),
    ]), 'unknown event types remain excluded from processing');
    foreach (['language_enabled', 'seo_score_updated'] as $authorizedEventType) {
        $assert(cms_order_chatgpt_content_event_is_processable([
            'schema_version' => 1,
            'event_type' => $authorizedEventType,
            'status' => 'pending',
            'content_id' => $fingerprintFixture['public_id'],
            'fingerprint' => str_repeat('b', 64),
        ]), $authorizedEventType . ' events are eligible for the authorized translation retry path');
    }
    cms_order_chatgpt_publication_marker_store($fingerprintFixture['public_id'], $fingerprintOne['fingerprint']);
    $assert(cms_order_chatgpt_publication_marker_exists($fingerprintFixture['public_id']),
        'an explicit publish event stores durable authorization for later source edits');
    cms_order_chatgpt_publication_marker_clear($fingerprintFixture['public_id']);
    $assert(!cms_order_chatgpt_publication_marker_exists($fingerprintFixture['public_id']),
        'returning content to draft clears the previous publication authorization');

    $assert(function_exists('proc_open'), 'PHP process control is available for independent lock contention testing');
    $workerScript = __DIR__ . '/order_chatgpt_event_lock_worker.php';
    $sequencePath = $root . DIRECTORY_SEPARATOR . 'event-lock-sequence.log';
    $releasePath = $root . DIRECTORY_SEPARATOR . 'event-lock-release';
    $workerArgs = [PHP_BINARY, $workerScript, $fingerprintFixture['public_id'], $fingerprintOne['fingerprint']];
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $firstProcess = proc_open(array_merge($workerArgs, ['first', $sequencePath, $releasePath, $root]), $descriptors, $firstPipes);
    $assert(is_resource($firstProcess), 'first independent event-lock worker starts');
    fclose($firstPipes[0]);
    $firstEntered = false;
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $sequence = is_file($sequencePath) ? (string) file_get_contents($sequencePath) : '';
        if (str_contains($sequence, "first-enter\n")) {
            $firstEntered = true;
            break;
        }
        usleep(10000);
    }
    if (!$firstEntered) {
        file_put_contents($releasePath, 'release');
        $firstOut = stream_get_contents($firstPipes[1]);
        $firstErr = stream_get_contents($firstPipes[2]);
        fclose($firstPipes[1]);
        fclose($firstPipes[2]);
        $firstExit = proc_close($firstProcess);
        throw new RuntimeException('First event-lock worker did not enter; exit=' . $firstExit . '; stdout=' . (string) $firstOut . '; stderr=' . (string) $firstErr);
    }
    $secondProcess = proc_open(array_merge($workerArgs, ['second', $sequencePath, $releasePath, $root]), $descriptors, $secondPipes);
    $assert(is_resource($secondProcess), 'second independent event-lock worker starts');
    fclose($secondPipes[0]);
    $secondAttempted = false;
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $sequenceWhileFirstHeld = is_file($sequencePath) ? (string) file_get_contents($sequencePath) : '';
        if (str_contains($sequenceWhileFirstHeld, "second-attempt\n")) {
            $secondAttempted = true;
            break;
        }
        usleep(10000);
    }
    $assert($secondAttempted, 'second process reaches the lock acquisition attempt while the first process holds the lock');
    $assert(!str_contains($sequenceWhileFirstHeld, "second-enter\n"),
        'second process cannot enter the same revision critical section while the first process holds its lock');
    file_put_contents($releasePath, 'release');
    $firstStdout = stream_get_contents($firstPipes[1]);
    $firstStderr = stream_get_contents($firstPipes[2]);
    fclose($firstPipes[1]);
    fclose($firstPipes[2]);
    $secondStdout = stream_get_contents($secondPipes[1]);
    $secondStderr = stream_get_contents($secondPipes[2]);
    fclose($secondPipes[1]);
    fclose($secondPipes[2]);
    $firstExit = proc_close($firstProcess);
    $secondExit = proc_close($secondProcess);
    $sequence = is_file($sequencePath) ? (string) file_get_contents($sequencePath) : '';
    $assert($firstExit === 0 && $secondExit === 0,
        'both independent event-lock workers exit cleanly: ' . trim((string) $firstStderr . ' ' . (string) $secondStderr));
    $assert($sequence === "first-attempt\nfirst-enter\nsecond-attempt\nfirst-exit\nsecond-enter\nsecond-exit\n",
        'independent processes execute the same revision critical section sequentially without overlap');

    // A hard process stop must release the OS lock without deleting/replacing its lock file.
    $crashSequencePath = $root . DIRECTORY_SEPARATOR . 'event-lock-crash-sequence.log';
    $crashReleasePath = $root . DIRECTORY_SEPARATOR . 'event-lock-crash-release';
    $crashArgs = [PHP_BINARY, $workerScript, $fingerprintFixture['public_id'], $fingerprintOne['fingerprint'], 'crash', $crashSequencePath, $crashReleasePath, $root];
    $crashProcess = proc_open($crashArgs, $descriptors, $crashPipes);
    $assert(is_resource($crashProcess), 'crash-simulation event-lock worker starts');
    fclose($crashPipes[0]);
    $crashEntered = false;
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $crashSequence = is_file($crashSequencePath) ? (string) file_get_contents($crashSequencePath) : '';
        if (str_contains($crashSequence, "crash-enter\n")) {
            $crashEntered = true;
            break;
        }
        usleep(10000);
    }
    if (!$crashEntered) {
        @proc_terminate($crashProcess, 9);
        fclose($crashPipes[1]);
        fclose($crashPipes[2]);
        proc_close($crashProcess);
        throw new RuntimeException('Crash-simulation worker did not acquire the event lock.');
    }
    $assert(proc_terminate($crashProcess, 9), 'test forcibly terminates a process while it owns the event lock');
    fclose($crashPipes[1]);
    fclose($crashPipes[2]);
    $crashExit = proc_close($crashProcess);
    $assert($crashExit !== 0, 'forcibly terminated lock owner does not exit normally');

    $recoveryArgs = [PHP_BINARY, $workerScript, $fingerprintFixture['public_id'], $fingerprintOne['fingerprint'], 'second', $crashSequencePath, $crashReleasePath, $root];
    $recoveryProcess = proc_open($recoveryArgs, $descriptors, $recoveryPipes);
    $assert(is_resource($recoveryProcess), 'recovery worker starts after the previous lock owner was killed');
    fclose($recoveryPipes[0]);
    $recoveryStdout = stream_get_contents($recoveryPipes[1]);
    $recoveryStderr = stream_get_contents($recoveryPipes[2]);
    fclose($recoveryPipes[1]);
    fclose($recoveryPipes[2]);
    $recoveryExit = proc_close($recoveryProcess);
    $crashSequence = is_file($crashSequencePath) ? (string) file_get_contents($crashSequencePath) : '';
    $assert($recoveryExit === 0,
        'a new process acquires the persistent event lock after owner termination: ' . trim((string) $recoveryStderr));
    $assert($crashSequence === "crash-attempt\ncrash-enter\nsecond-attempt\nsecond-enter\nsecond-exit\n",
        'hard termination releases the OS lock and the next worker can enter the same revision critical section');

    $orderId = 'recovery-order-20261222';
    $package = [
        'module' => 'google_reports',
        'internal_order_id' => $orderId,
        'request_id' => 'google-reports-1',
        'package_type' => 'analysis',
        'created_at' => gmdate(DATE_ATOM),
        'queue_status' => 'pending',
    ];

    $queued = cms_order_chatgpt_submit('google_reports', $orderId, $package, ['title' => 'Recovery integration test']);
    $localPath = cms_order_chatgpt_local_path('orders', 'google_reports', $orderId);
    $queuedLocal = cms_order_chatgpt_json_read($localPath);
    $assert(($queued['status'] ?? '') === 'queued' && ($queuedLocal['status'] ?? '') === 'queued', 'submitting an order first persists it locally without contacting GitHub');
    $assert($putCount === 0 && count($remoteFiles) === 0, 'local order creation does not perform a remote write');
    $assert(is_dir(dirname($localPath)), 'fresh installation creates the per-module local order directory');

    $firstPublish = cms_order_chatgpt_publish_queued();
    $localAfterLostResponse = cms_order_chatgpt_json_read($localPath);
    $assert(in_array($orderId, $firstPublish['failed'] ?? [], true), 'publisher reports the simulated lost response as a failed send');
    $assert($putCount === 1 && count($remoteFiles) === 1, 'GitHub accepted exactly one remote order before the response was lost');
    $assert(($localAfterLostResponse['status'] ?? '') === 'send_failed', 'local order records an ambiguous send failure for recovery');

    $recoveryPublish = cms_order_chatgpt_publish_queued();
    $recovered = cms_order_chatgpt_json_read($localPath);
    $assert(in_array($orderId, $recoveryPublish['published'] ?? [], true) && ($recovered['status'] ?? '') === 'pending', 'retry reconciles local state from the already accepted remote order');
    $assert($putCount === 1, 'retry reads and reconciles the accepted order without a second remote write');
    $assert(count($remoteFiles) === 1, 'retry leaves exactly one remote order file');

    $completed = cms_order_chatgpt_mark_completed('google_reports', $orderId, ['integration_test' => true]);
    $remoteOrderPath = array_key_first($remoteFiles);
    $remoteAfterLostCompletion = json_decode($remoteFiles[$remoteOrderPath], true);
    $assert(($completed['status'] ?? '') === 'completed', 'local completion remains durable when the remote response is lost');
    $assert(($completed['remote_completion_pending'] ?? false) === true, 'lost completion response leaves a retry marker locally');
    $assert(($remoteAfterLostCompletion['queue_status'] ?? '') === 'completed', 'GitHub accepted the completion marker before its response was lost');

    $completionSync = cms_order_chatgpt_sync_module('google_reports');
    $completedAfterRecovery = cms_order_chatgpt_json_read($localPath);
    $assert(in_array($orderId, $completionSync['completion_markers'] ?? [], true), 'the next central order synchronization cycle reconciles the already accepted completion marker');
    $assert(($completedAfterRecovery['remote_completion_pending'] ?? true) === false, 'successful reconciliation clears the local retry marker');
    $assert($putCount === 2, 'recovery reads the accepted completion marker without issuing a duplicate remote write');

    // A sent initial order is immutable; subsequent source revisions belong in a locale join.
    $translationOrderId = 'ml-20261227-120000-a1b2c3d4';
    $translationPackage = [
        'module' => 'multilingual',
        'order_id' => $translationOrderId,
        'package_type' => 'translation_bundle_request',
        'status' => 'open',
        'queue_status' => 'pending',
        'created_at' => gmdate(DATE_ATOM),
        'automation_key' => 'multilingual:source-one:revision-one:1',
        'request_id' => 'multilingual-en',
        'chunk_index' => 1,
        'chunk_count' => 1,
        'target_locales' => ['en'],
        'pending_count' => 1,
        'bundle_sha256' => hash('sha256', 'translation-revision-one'),
        'bundle' => [
            'format' => 'kaveh-translation-bundle',
            'schema' => 2,
            'source_locale' => 'fa-IR',
            'content_packages' => [[
                'format' => 'kaveh-translation-package',
                'schema' => 3,
                'segmenter_version' => 2,
                'delta_segments_only' => true,
                'source' => [
                    'content_id' => '01JGFJJ0000000000000000001',
                    'sha256' => hash('sha256', 'translation-revision-one'),
                    'metadata_sha256' => hash('sha256', 'translation-metadata'),
                    'title' => 'Translation revision one',
                ],
                'target' => ['locale' => 'en'],
                'segments' => [['id' => 's1', 'path' => '/body', 'source' => 'متن اول']],
                'metadata_segments' => [],
            ]],
            'shared_packages' => [],
        ],
    ];
    $translationPackage['bundle_sha256'] = hash('sha256', json_encode(
        $translationPackage['bundle'],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ));
    $translationQueued = cms_order_chatgpt_submit_readable(
        'multilingual',
        $translationOrderId,
        $translationPackage,
        ['title' => 'Translation revision one', 'instructions' => 'Translate revision one.']
    );
    $translationInitialPublish = cms_order_chatgpt_publish_queued(50, ['multilingual/' . $translationOrderId]);
    $translationLocalPath = cms_order_chatgpt_local_path('orders', 'multilingual', $translationOrderId);
    $translationLocal = cms_order_chatgpt_json_read($translationLocalPath);
    $translationRemotePath = (string) ($translationLocal['order_path'] ?? '');
    $translationRemoteBefore = json_decode((string) ($remoteFiles[$translationRemotePath] ?? ''), true);
    $assert(($translationQueued['status'] ?? '') === 'queued'
        && in_array($translationOrderId, $translationInitialPublish['published'] ?? [], true)
        && is_array($translationRemoteBefore),
        'first multilingual revision is queued locally and published as one remote order');
    $assert(cms_multilingual_order_remote_presence($translationLocal) === true,
        'a valid GitHub commit confirms the initial locale order is immutable');

    $authoritativeDelivery = [
        'site_id' => CMS_SITE_ID,
        'module' => 'multilingual',
        'order_id' => $translationOrderId,
        'internal_order_id' => $translationOrderId,
        'request_id' => $translationLocal['request_id'],
        'remote_order_filename' => $translationLocal['remote_order_filename'],
        'package_type' => 'delivery',
        'delivery_type' => 'multilingual_translation_bundle',
        'status' => 'ready',
        'source_bundle_sha256' => $translationRemoteBefore['bundle_sha256'],
        'bundle' => $translationPackage['bundle'],
    ];
    $remoteOrderForDeliveryCheck = cms_order_chatgpt_github_read($translationRemotePath);
    $expectedDeliveryPathForCheck = cms_order_chatgpt_remote_directory('multilingual', 'deliveries')
        . '/' . (string) $translationLocal['remote_order_filename'];
    $expectedStatusPathForCheck = cms_order_chatgpt_remote_directory('multilingual', 'status')
        . '/' . (string) $translationLocal['remote_order_filename'];
    $remoteBundleForCheck = $remoteOrderForDeliveryCheck['bundle'] ?? [];
    $remoteBundleHashForCheck = $remoteOrderForDeliveryCheck['bundle_sha256'] ?? '';
    $remoteBundleJsonForCheck = json_encode($remoteBundleForCheck, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $bundleHashMatchesForCheck = is_string($remoteBundleJsonForCheck)
        && is_string($remoteBundleHashForCheck)
        && hash_equals($remoteBundleHashForCheck, hash('sha256', $remoteBundleJsonForCheck));
    $authoritativeDelivery['bundle'] = $remoteBundleForCheck;
    if (isset($authoritativeDelivery['bundle']['content_packages'][0]['segments'][0])) {
        $authoritativeDelivery['bundle']['content_packages'][0]['segments'][0]['translation'] = 'ترجمه آزمایشی';
    }
    $bundleIdentityMatchesForCheck = cms_multilingual_delivery_matches_order_bundle(
        $remoteBundleForCheck,
        $authoritativeDelivery['bundle']
    );
    $authoritativeDeliveryCheck = cms_order_chatgpt_multilingual_delivery_is_authoritative(
        $translationOrderId,
        (string) $translationLocal['remote_order_filename'],
        $translationLocal,
        $authoritativeDelivery
    );
    $authoritativeDeliveryDiagnostics = [
        'remote_belongs_to_site' => cms_order_chatgpt_remote_record_belongs_to_site($remoteOrderForDeliveryCheck),
        'remote_module' => $remoteOrderForDeliveryCheck['module'] ?? null,
        'remote_order_id' => $remoteOrderForDeliveryCheck['order_id'] ?? null,
        'remote_internal_order_id' => $remoteOrderForDeliveryCheck['internal_order_id'] ?? null,
        'remote_filename' => $remoteOrderForDeliveryCheck['remote_order_filename'] ?? null,
        'remote_order_path_matches' => ($remoteOrderForDeliveryCheck['order_path'] ?? null) === $translationRemotePath,
        'remote_delivery_path_matches' => ($remoteOrderForDeliveryCheck['expected_delivery_path'] ?? $remoteOrderForDeliveryCheck['delivery_path'] ?? null) === $expectedDeliveryPathForCheck,
        'remote_status_path_matches' => ($remoteOrderForDeliveryCheck['status_path'] ?? null) === $expectedStatusPathForCheck,
        'remote_request_id' => $remoteOrderForDeliveryCheck['request_id'] ?? null,
        'local_request_id' => $translationLocal['request_id'] ?? null,
        'bundle_hash_matches' => $bundleHashMatchesForCheck,
        'delivery_belongs_to_site' => cms_order_chatgpt_remote_record_belongs_to_site($authoritativeDelivery),
        'delivery_source_hash_matches' => ($authoritativeDelivery['source_bundle_sha256'] ?? null) === $remoteBundleHashForCheck,
        'bundle_identity_matches' => $bundleIdentityMatchesForCheck,
        'authoritative' => $authoritativeDeliveryCheck,
    ];
    $assert($authoritativeDeliveryCheck,
        'an updated remote translation delivery is authoritative only when it matches the original site-scoped order bundle: '
        . json_encode($authoritativeDeliveryDiagnostics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $tamperedDelivery = $authoritativeDelivery;
    $tamperedDelivery['bundle']['content_packages'][0]['segments'][0]['source'] = 'tampered source';
    $assert(!cms_order_chatgpt_multilingual_delivery_is_authoritative(
        $translationOrderId,
        (string) $translationLocal['remote_order_filename'],
        $translationLocal,
        $tamperedDelivery
    ), 'a delivery that changes an immutable source segment cannot replace a local delivery');

    $localDeliveryPath = cms_order_chatgpt_local_path('deliveries', 'multilingual', $translationOrderId);
    $oldLocalDelivery = [
        'site_id' => CMS_SITE_ID,
        'module' => 'multilingual',
        'order_id' => $translationOrderId,
        'status' => 'ready',
        'bundle' => ['legacy' => true],
    ];
    cms_order_chatgpt_json_write($localDeliveryPath, $oldLocalDelivery);
    $conflictBackupPath = cms_order_chatgpt_quarantine_delivery_conflict(
        'multilingual',
        $translationOrderId,
        $localDeliveryPath
    );
    cms_order_chatgpt_json_write($localDeliveryPath, $authoritativeDelivery);
    $reconciledLocalDelivery = cms_order_chatgpt_json_read($localDeliveryPath);
    $assert(is_file($conflictBackupPath)
        && is_array($reconciledLocalDelivery)
        && ($reconciledLocalDelivery['source_bundle_sha256'] ?? null) === $translationRemoteBefore['bundle_sha256']
        && cms_order_chatgpt_json_read($conflictBackupPath) === $oldLocalDelivery,
        'authoritative delivery replacement quarantines the previous local file and keeps it recoverable');
    $orderChatgptSyncSource = (string) file_get_contents(dirname(__DIR__) . '/app/order_chatgpt.php');
    $assert(str_contains($orderChatgptSyncSource, 'cms_order_chatgpt_multilingual_delivery_is_authoritative($id, $name, $currentOrder, $remote)')
        && str_contains($orderChatgptSyncSource, 'cms_order_chatgpt_quarantine_delivery_conflict($module, $id, $deliveryPath)')
        && str_contains($orderChatgptSyncSource, 'cms_order_chatgpt_json_write($deliveryPath, $remote)'),
        'GitHub sync validates remote source authority before quarantining and replacing an existing multilingual delivery');
    $multilingualOrderSource = (string) file_get_contents(dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php');
    $unchangedDeliveryCheckPosition = strpos($multilingualOrderSource, 'failed_delivery_sha256');
    $deliveryImportPosition = strpos($multilingualOrderSource, 'cms_multilingual_import_bundle(');
    $assert(str_contains($multilingualOrderSource, 'failed_delivery_sha256')
        && is_int($unchangedDeliveryCheckPosition)
        && is_int($deliveryImportPosition)
        && $unchangedDeliveryCheckPosition < $deliveryImportPosition
        && str_contains($multilingualOrderSource, "'status' => 'superseded'")
        && str_contains($multilingualOrderSource, 'منبع فارسی پس از تهیه فایل ترجمه تغییر کرده است')
        && str_contains($multilingualOrderSource, 'رقم یا ترتیب عددی، واحد اندازه‌گیری، کد فنی، ساختار HTML یا پیوند در قطعه تغییر کرده است'),
        'unchanged rejected deliveries are not retried, while stale source snapshots are superseded instead of remaining active failures');
    $queueContentOrderPosition = strpos($multilingualOrderSource, 'function cms_multilingual_queue_content_locale_order');
    $terminalOrderFilterPosition = is_int($queueContentOrderPosition)
        ? strpos($multilingualOrderSource, "['superseded', 'cancelled', 'rejected', 'needs_revision']", $queueContentOrderPosition)
        : false;
    $activeDeliveryReusePosition = is_int($queueContentOrderPosition)
        ? strpos($multilingualOrderSource, 'cms_multilingual_order_delivery_exists($id)', $queueContentOrderPosition)
        : false;
    $assert(is_int($queueContentOrderPosition)
        && is_int($terminalOrderFilterPosition)
        && is_int($activeDeliveryReusePosition)
        && $terminalOrderFilterPosition < $activeDeliveryReusePosition,
        'superseded, cancelled, rejected and needs-revision deliveries are excluded before existing-delivery reuse can block a fresh translation order');
    $disabledLocaleClassificationPosition = strpos($multilingualOrderSource, '$localeTemporarilyDisabled =');
    $disabledLocaleDeferPosition = is_int($disabledLocaleClassificationPosition)
        ? strpos($multilingualOrderSource, '$deferred[] = $orderId;', $disabledLocaleClassificationPosition)
        : false;
    $disabledLocaleFailurePosition = is_int($disabledLocaleClassificationPosition)
        ? strpos($multilingualOrderSource, '$failures[] =', $disabledLocaleClassificationPosition)
        : false;
    $assert(is_int($disabledLocaleClassificationPosition)
        && is_int($disabledLocaleDeferPosition)
        && is_int($disabledLocaleFailurePosition)
        && $disabledLocaleDeferPosition < $disabledLocaleFailurePosition
        && str_contains($multilingualOrderSource, 'زبان مقصد هنگام ورود ترجمه غیرفعال شده است')
        && str_contains($multilingualOrderSource, 'زبان مشترک بسته فعال نیست')
        && str_contains($multilingualOrderSource, 'تنظیمات زبان مقصد هنگام انتشار تغییر کرده است'),
        'deliveries for temporarily disabled locales are deferred without being marked as failed, so they remain importable after re-enabling');

    $malformedRemoteOrder = $translationLocal;
    $malformedRemoteOrder['order_path'] = 'sites/another-site/order-chatgpt/multilingual/orders/' . (string)($translationLocal['remote_order_filename'] ?? '');
    $assert(cms_multilingual_order_remote_presence($malformedRemoteOrder) === null,
        'a remote path outside the current site cannot be used to infer send state');

    $translationSecondPackage = $translationPackage['bundle']['content_packages'][0];
    $translationSecondPackage['source']['sha256'] = hash('sha256', 'translation-revision-two');
    $translationSecondPackage['source']['title'] = 'Translation revision two';
    $translationSecondPackage['segments'][0]['source'] = 'متن اصلاح‌شده';
    $beforeTranslationUpdatePuts = $putCount;
    $sentInitialUpdateRejected = false;
    try {
        cms_order_chatgpt_queue_existing_order_update(
            'multilingual',
            $translationOrderId,
            $translationPackage,
            ['title' => 'Must not rewrite sent order', 'instructions' => '']
        );
    } catch (RuntimeException $exception) {
        $sentInitialUpdateRejected = str_contains($exception->getMessage(), 'تغییرناپذیر')
            || str_contains($exception->getMessage(), 'قابل بازنویسی نیست')
            || str_contains($exception->getMessage(), 'commit معتبر');
    }
    $translationRemoteUnchanged = json_decode((string) ($remoteFiles[$translationRemotePath] ?? ''), true);
    $immutableExpectedOrderPath = cms_order_chatgpt_remote_directory('multilingual', 'orders')
        . '/' . (string) ($translationLocal['remote_order_filename'] ?? '');
    $immutableExpectedDeliveryPath = cms_order_chatgpt_remote_directory('multilingual', 'deliveries')
        . '/' . (string) ($translationLocal['remote_order_filename'] ?? '');
    $immutableExpectedStatusPath = cms_order_chatgpt_remote_directory('multilingual', 'status')
        . '/' . (string) ($translationLocal['remote_order_filename'] ?? '');
    $immutableDiagnostics = [
        'rejected' => $sentInitialUpdateRejected,
        'put_count_unchanged' => $putCount === $beforeTranslationUpdatePuts,
        'bundle_hash_unchanged' => ($translationRemoteUnchanged['bundle_sha256'] ?? '') === ($translationPackage['bundle_sha256'] ?? ''),
        'local_status' => $translationLocal['status'] ?? null,
        'local_github_commit' => $translationLocal['github_commit'] ?? null,
        'github_commit_valid' => cms_order_chatgpt_commit_is_valid($translationLocal['github_commit'] ?? null),
        'remote_order_exists' => cms_order_chatgpt_github_read_if_exists($immutableExpectedOrderPath) !== null,
        'remote_delivery_exists' => cms_order_chatgpt_github_read_if_exists($immutableExpectedDeliveryPath) !== null,
        'remote_status_exists' => cms_order_chatgpt_github_read_if_exists($immutableExpectedStatusPath) !== null,
        'local_order_path' => $translationLocal['order_path'] ?? null,
        'expected_order_path' => $immutableExpectedOrderPath,
        'request_id' => $translationLocal['request_id'] ?? null,
    ];
    $assert($sentInitialUpdateRejected
        && $putCount === $beforeTranslationUpdatePuts
        && ($translationRemoteUnchanged['bundle_sha256'] ?? '') === ($translationPackage['bundle_sha256'] ?? ''),
        'a sent initial multilingual order is immutable and cannot be staged for an in-place remote update: '
        . json_encode($immutableDiagnostics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $joinOne = cms_multilingual_queue_locale_join_bundle('en', [$translationSecondPackage], [], 1);
    $joinOneId = (string)($joinOne['order_id'] ?? '');
    $joinOnePath = $joinOneId !== '' ? cms_order_chatgpt_local_path('orders', 'multilingual', $joinOneId) : '';
    $joinOneLocal = $joinOnePath !== '' && is_file($joinOnePath) ? cms_order_chatgpt_json_read($joinOnePath) : [];
    $assert(($joinOne['status'] ?? '') === 'order-created'
        && ($joinOneLocal['request_id'] ?? '') === 'multilingual-join-en-1'
        && !empty($joinOneLocal['local_outbox']),
        'the first post-send content revision creates the locale-specific join order');

    $translationThirdPackage = $translationSecondPackage;
    $translationThirdPackage['source']['sha256'] = hash('sha256', 'translation-revision-three');
    $translationThirdPackage['source']['title'] = 'Translation revision three';
    $translationThirdPackage['segments'][0]['source'] = 'متن نهایی اصلاح‌شده';
    $joinOneUpdated = cms_multilingual_queue_locale_join_bundle('en', [$translationThirdPackage], [], 1);
    $joinOneAfterUpdate = cms_order_chatgpt_json_read($joinOnePath);
    $assert(($joinOneUpdated['status'] ?? '') === 'order-updated'
        && ($joinOneUpdated['order_id'] ?? '') === $joinOneId
        && ($joinOneAfterUpdate['request_id'] ?? '') === 'multilingual-join-en-1'
        && count($joinOneAfterUpdate['bundle']['content_packages'] ?? []) === 1
        && ($joinOneAfterUpdate['bundle']['content_packages'][0]['source']['sha256'] ?? '') === hash('sha256', 'translation-revision-three'),
        'repeated pre-send edits replace the same page package inside the same unsent join order');

    $joinOnePublish = cms_order_chatgpt_publish_queued(50, ['multilingual/' . $joinOneId]);
    $joinOneRemotePath = (string)($joinOneAfterUpdate['order_path'] ?? '');
    $joinOneRemote = json_decode((string)($remoteFiles[$joinOneRemotePath] ?? ''), true);
    $assert(in_array($joinOneId, $joinOnePublish['published'] ?? [], true)
        && ($joinOneRemote['bundle']['content_packages'][0]['source']['sha256'] ?? '') === hash('sha256', 'translation-revision-three'),
        'publishing a locale join sends the merged latest page revision');

    $translationFourthPackage = $translationThirdPackage;
    $translationFourthPackage['source']['sha256'] = hash('sha256', 'translation-revision-four');
    $translationFourthPackage['source']['title'] = 'Translation revision four';
    $translationFourthPackage['segments'][0]['source'] = 'نسخه چهارم';
    $joinTwo = cms_multilingual_queue_locale_join_bundle('en', [$translationFourthPackage], [], 1);
    $joinTwoId = (string)($joinTwo['order_id'] ?? '');
    $joinTwoLocalPath = $joinTwoId !== '' ? cms_order_chatgpt_local_path('orders', 'multilingual', $joinTwoId) : '';
    $joinTwoLocal = $joinTwoLocalPath !== '' && is_file($joinTwoLocalPath) ? cms_order_chatgpt_json_read($joinTwoLocalPath) : [];
    $assert(($joinTwo['status'] ?? '') === 'order-created'
        && $joinTwoId !== $joinOneId
        && ($joinTwoLocal['request_id'] ?? '') === 'multilingual-join-en-2',
        'a sent join is immutable and the next page revision creates the next numbered join');
    $joinTwoPublish = cms_order_chatgpt_publish_queued(50, ['multilingual/' . $joinTwoId]);
    $assert(in_array($joinTwoId, $joinTwoPublish['published'] ?? [], true)
        && count(array_filter(array_keys($remoteFiles), static fn(string $key): bool => str_contains($key, '/multilingual/orders/'))) === 3,
        'successive locale joins publish as distinct immutable GitHub order files');

    // A queued order that has not yet been sent must also be updated in place.
    $preSendOrderId = 'ml-20261227-140000-b1c2d3e4';
    $preSendPackage = $translationPackage;
    $preSendPackage['automation_key'] = 'multilingual:source-two:pre-send-one:1';
    $preSendPackage['bundle']['content_packages'][0]['source']['sha256'] = hash('sha256', 'pre-send-revision-one');
    $preSendPackage['bundle']['content_packages'][0]['source']['title'] = 'Pre-send revision one';
    $preSendPackage['bundle_sha256'] = hash(
        'sha256',
        json_encode($preSendPackage['bundle'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
    );
    cms_order_chatgpt_submit_readable(
        'multilingual',
        $preSendOrderId,
        $preSendPackage,
        ['title' => 'Pre-send revision one', 'instructions' => 'Translate the latest revision.']
    );
    $preSendLocalPath = cms_order_chatgpt_local_path('orders', 'multilingual', $preSendOrderId);
    $preSendLocalBefore = cms_order_chatgpt_json_read($preSendLocalPath);
    $preSendRemotePath = (string) ($preSendLocalBefore['order_path'] ?? '');
    $assert(cms_multilingual_order_remote_presence($preSendLocalBefore) === false,
        'a verified absent GitHub file leaves the local outbox mutable before send');
    $preSendLatestPackage = $preSendPackage;
    $preSendLatestPackage['automation_key'] = 'multilingual:source-two:pre-send-two:1';
    $preSendLatestPackage['bundle']['content_packages'][0]['source']['sha256'] = hash('sha256', 'pre-send-revision-two');
    $preSendLatestPackage['bundle']['content_packages'][0]['source']['title'] = 'Pre-send revision two';
    $preSendLatestPackage['bundle']['content_packages'][0]['segments'][0]['source'] = 'متن تازه پیش از ارسال';
    $preSendLatestPackage['bundle_sha256'] = hash(
        'sha256',
        json_encode($preSendLatestPackage['bundle'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
    );
    $preSendUpdated = cms_order_chatgpt_queue_existing_order_update(
        'multilingual',
        $preSendOrderId,
        $preSendLatestPackage,
        ['title' => 'Pre-send revision two', 'instructions' => 'Translate the latest revision only.']
    );
    $assert(($preSendUpdated['status'] ?? '') === 'queued'
        && !empty($preSendUpdated['local_outbox'])
        && empty($preSendUpdated['remote_update_pending'])
        && !isset($remoteFiles[$preSendRemotePath]),
        'an unpublished translation request is revised only in the private outbox');
    $preSendPublish = cms_order_chatgpt_publish_queued(50, ['multilingual/' . $preSendOrderId]);
    $preSendLocalAfter = cms_order_chatgpt_json_read($preSendLocalPath);
    $preSendRemoteAfter = json_decode((string) ($remoteFiles[$preSendRemotePath] ?? ''), true);
    $assert(in_array($preSendOrderId, $preSendPublish['published'] ?? [], true)
        && ($preSendLocalAfter['status'] ?? '') === 'pending'
        && ($preSendLocalAfter['order_path'] ?? '') === $preSendRemotePath
        && ($preSendRemoteAfter['bundle']['content_packages'][0]['source']['title'] ?? '') === 'Pre-send revision two'
        && ($preSendRemoteAfter['bundle_sha256'] ?? '') === $preSendLatestPackage['bundle_sha256'],
        'the first GitHub publish sends only the newest queued revision under the original order ID and path');

    // Artifact persistence must be safe to repeat after a crash before metadata/history commit.
    $pngChunk = static function (string $type, string $data): string {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    };
    $pngBytes = "\x89PNG\r\n\x1a\n"
        . $pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0))
        . $pngChunk('IDAT', gzcompress("\x00\x20\x40\x60\xff"))
        . $pngChunk('IEND', '');
    $artifactDelivery = [
        'artifacts' => [[
            'name' => 'recovery-chart.png',
            'mime_type' => 'image/png',
            'content_base64' => base64_encode($pngBytes),
        ]],
    ];
    $firstArtifactMetadata = cms_order_chatgpt_save_artifacts('google_reports', $orderId, $artifactDelivery);
    $artifactPath = cms_order_chatgpt_artifact_path('google_reports', $orderId, 'recovery-chart.png');
    $assert(count($firstArtifactMetadata) === 1 && ($firstArtifactMetadata[0]['size'] ?? 0) === strlen($pngBytes), 'artifact save returns verified metadata');
    $assert(is_file($artifactPath) && file_get_contents($artifactPath) === $pngBytes, 'artifact bytes are durably stored before order metadata is committed');
    // Simulate retry after the process stopped between artifact storage and metadata update.
    $retryArtifactMetadata = cms_order_chatgpt_save_artifacts('google_reports', $orderId, $artifactDelivery);
    $assert($retryArtifactMetadata === $firstArtifactMetadata, 'replaying the same delivery reuses identical artifact metadata');
    $assert(file_get_contents($artifactPath) === $pngBytes, 'artifact retry preserves the original bytes without rewriting or truncating them');

    $differentPngBytes = "\x89PNG\r\n\x1a\n"
        . $pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0))
        . $pngChunk('IDAT', gzcompress("\x00\xaa\xbb\xcc\xff"))
        . $pngChunk('IEND', '');
    $conflictingArtifact = $artifactDelivery;
    $conflictingArtifact['artifacts'][0]['content_base64'] = base64_encode($differentPngBytes);
    $artifactConflictRejected = false;
    try {
        cms_order_chatgpt_save_artifacts('google_reports', $orderId, $conflictingArtifact);
    } catch (RuntimeException $exception) {
        $artifactConflictRejected = str_contains($exception->getMessage(), 'متفاوت');
    }
    $assert($artifactConflictRejected, 'a repeated artifact name with different bytes is rejected');
    $assert(file_get_contents($artifactPath) === $pngBytes, 'a conflicting retry cannot overwrite the previously stored artifact');



    $collisionId = 'collision-order-20261222';
    $collisionPackage = [
        'module' => 'google_reports',
        'internal_order_id' => $collisionId,
        'request_id' => 'google-reports-2',
        'package_type' => 'analysis',
        'created_at' => gmdate(DATE_ATOM),
        'order_system' => 'kaveh-order-chatgpt',
        'queue_status' => 'processing',
    ];
    $collisionPath = cms_order_chatgpt_remote_order_path('google_reports', 'orders', $collisionId, $collisionPackage);
    $remoteFiles[$collisionPath] = json_encode($collisionPackage, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $beforeCollisionPuts = $putCount;
    cms_order_chatgpt_submit('google_reports', $collisionId, $collisionPackage, ['title' => 'Create-only collision test']);
    $collisionPublish = cms_order_chatgpt_publish_queued();
    $collisionFailed = in_array($collisionId, $collisionPublish['failed'] ?? [], true);
    $collisionLocal = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'google_reports', $collisionId));
    $assert($collisionFailed, 'first-time publisher refuses a pre-existing remote file with foreign or missing site ownership');
    $assert($putCount === $beforeCollisionPuts, 'create-only collision does not issue a remote PUT');
    $assert(($collisionLocal['status'] ?? '') === 'send_failed', 'collision is retained as a recoverable local failure without changing the remote file');

    fwrite(STDOUT, 'Order ChatGPT recovery integration tests passed (' . $checks . " assertions).\n");
} finally {
    unset($GLOBALS['cms_github_test_transport']);
    $remove($root);
}

        && str_contains($syncCoreSource, "'site_id' => cms_order_chatgpt_site_id()"),
        'returned reason files carry the installation identity and changed orphan sources close their prior return record');
    $assert(cms_order_chatgpt_returned_delivery_is_unchanged($returnedOrder, $returnDelivery),
        'an unchanged returned delivery is recognized and will not be re-imported on every refresh');
    $returnedOrderWithBlob = $returnedOrder;
    $returnedOrderWithBlob['returned_remote_blob_sha'] = str_repeat('c', 40);
    $assert(cms_order_chatgpt_returned_blob_is_unchanged($returnedOrderWithBlob, str_repeat('c', 40))
        && !cms_order_chatgpt_returned_blob_is_unchanged($returnedOrderWithBlob, str_repeat('d', 40)),
        'unchanged malformed JSON is deduplicated by GitHub blob SHA and a new blob is retried');
    $correctedReturnDelivery = $returnDelivery;
    $correctedReturnDelivery['segments'][0]['text'] = 'complete translated segment';
    $assert(!cms_order_chatgpt_returned_delivery_is_unchanged($returnedOrder, $correctedReturnDelivery),
        'a corrected delivery with a new payload hash is allowed back into validation');
    $syncCoreSource = (string) file_get_contents(dirname(__DIR__) . '/app/order_chatgpt.php');
    $returnedStatusGuard = strpos($syncCoreSource, "if (\$kind === 'status' && (\$currentOrder['status'] ?? '') === 'returned')");
    $returnedDeliveryGuard = strpos($syncCoreSource, 'cms_order_chatgpt_returned_delivery_is_unchanged($currentOrder, $remote)');
    $assert(is_int($returnedStatusGuard) && is_int($returnedDeliveryGuard),
        'stale remote status records cannot revive a returned order and corrected-delivery hashes remain guarded');
    $mismatchedReportedId = cms_order_chatgpt_capture_returned_import_issues('multilingual', [
        'failures' => [[
            'order_id' => 'stale-reported-order-0001', 'file' => 'multilingual-en-91.json',
            'type' => 'DomainException', 'message' => 'قطعه ترجمه‌شده ناقص است.',
        ]],
    ], false);
    $assert(isset($mismatchedReportedId['keys']['stale-reported-order-0001'])
        && isset($mismatchedReportedId['keys'][$returnOrderId]),
        'diagnostic suppression retains both the originally reported ID and the locally resolved order ID');
    $capturedIssue = cms_order_chatgpt_capture_returned_import_issues('multilingual', [
        'failures' => [['order_id' => $returnOrderId, 'type' => 'DomainException', 'message' => 'قطعه ناقص است.']],
        'deferred' => [],
    ], false);
    $assert(($capturedIssue['count'] ?? 0) === 1
        && count(array_filter(cms_order_chatgpt_list_returned_deliveries('multilingual'), static fn(array $item): bool => ($item['order_id'] ?? '') === $returnOrderId)) === 1,
        'capturing the same already-returned payload is idempotent and does not create duplicate return records');
    $resolvedReturnCount = cms_order_chatgpt_resolve_returned_deliveries('multilingual', $returnOrderId);
    $activeReturnedRecords = array_filter(
        cms_order_chatgpt_list_returned_deliveries('multilingual'),
        static fn(array $item): bool => ($item['order_id'] ?? '') === $returnOrderId
    );
    $assert($resolvedReturnCount === 1 && $activeReturnedRecords === [],
        'a corrected delivery closes the previous return record while preserving its archived file and reason history');
    $unparseableOrderId = 'return-test-0002';
    cms_order_chatgpt_json_write(cms_order_chatgpt_local_path('orders', 'multilingual', $unparseableOrderId), [
        'schema_version' => 1, 'module' => 'multilingual', 'order_id' => $unparseableOrderId,
        'internal_order_id' => $unparseableOrderId, 'request_id' => 'multilingual-en-92',
        'status' => 'delivery_received', 'remote_order_filename' => 'multilingual-en-92.json',
        'expected_delivery_path' => cms_order_chatgpt_remote_directory('multilingual', 'deliveries') . '/multilingual-en-92.json',
    ]);
    $unparseableReturn = cms_order_chatgpt_mark_delivery_returned(
        'multilingual', $unparseableOrderId, 'فایل تحویل JSON معتبر نیست.', 'JsonException', null,
        'multilingual-en-92.json', false, str_repeat('b', 40)
    );
    $unparseableOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', $unparseableOrderId));
    $assert(($unparseableOrder['returned_remote_blob_sha'] ?? '') === str_repeat('b', 40)
        && empty($unparseableReturn['delivery_available']),
        'malformed JSON deliveries retain the GitHub blob identity so an unchanged bad file is not retried on every refresh');
    $orphanReturn = cms_order_chatgpt_mark_orphan_delivery_returned(
        'multilingual', 'unmapped-delivery.json', '', 'فایل تحویل به سفارش محلی قابل اتصال نیست.',
        'LocalOrderMappingMissing', str_repeat('e', 40), false
    );
    $orphanReturnAgain = cms_order_chatgpt_mark_orphan_delivery_returned(
        'multilingual', 'unmapped-delivery.json', '', 'فایل تحویل به سفارش محلی قابل اتصال نیست.',
        'LocalOrderMappingMissing', str_repeat('e', 40), false
    );
    $orphanRecords = array_filter(
        cms_order_chatgpt_list_returned_deliveries('multilingual'),
        static fn(array $item): bool => !empty($item['orphan']) && ($item['fingerprint'] ?? '') === ($orphanReturn['fingerprint'] ?? '')
    );
    $assert(($orphanReturn['order_id'] ?? '') === ($orphanReturnAgain['order_id'] ?? '')
        && ($orphanReturn['site_id'] ?? '') === CMS_SITE_ID
        && count($orphanRecords) === 1 && ($orphanReturn['source_delivery_path'] ?? '') === cms_order_chatgpt_remote_directory('multilingual', 'deliveries') . '/unmapped-delivery.json',
        'unmapped malformed/duplicate files enter the returned queue once with their original path and reason');
    $deferredPermanent = cms_order_chatgpt_capture_returned_import_issues('multilingual', [
        'deferred' => ['multilingual-en-93.json'],
        'failures' => [[
            'order_id' => $returnOrderId, 'file' => 'multilingual-en-93.json',
            'type' => 'DomainException', 'message' => 'قطعه ترجمه‌شده ناقص است.',
        ]],
    ], false);
    $assert(isset($deferredPermanent['keys'][$returnOrderId]),
        'permanent validation failures are quarantined even if an adapter also reported the file as deferred');
    $capturedOrphan = cms_order_chatgpt_capture_returned_import_issues('multilingual', [
        'errors' => [[
            'order_id' => 'unknown-order-0001', 'file' => 'unknown-delivery.json',
            'type' => 'LocalOrderMappingMissing', 'message' => 'سفارش متناظر پیدا نشد.',
            'remote_path' => cms_order_chatgpt_remote_directory('multilingual', 'deliveries') . '/unknown-delivery.json',
        ]],
    ], false);
    $assert(isset($capturedOrphan['keys']['unknown-order-0001'])
        && isset($capturedOrphan['keys']['unknown-delivery.json'])
        && count(array_filter($capturedOrphan['records'], static fn(array $item): bool => !empty($item['orphan']))) === 1,
        'unmapped permanent errors are archived and suppressed from the top-level error banner by their original identifiers');

    $contentStudioSource = (string) file_get_contents(dirname(__DIR__) . '/modules/content_studio/lib.php');
    $googleReportsSource = (string) file_get_contents(dirname(__DIR__) . '/modules/google_reports/lib.php');
    $assert(str_contains($contentStudioSource, "if((\$localOrder['status']??'')==='returned')continue;")
        && str_contains($googleReportsSource, 'if (isset($returnedOrderFiles[$name])) continue;'),
        'Content Studio and Google Reports do not retry an unchanged returned delivery until a new delivery version arrives');

    $githubAdminSource = (string) file_get_contents(dirname(__DIR__) . '/admin/github.php');
    $assert(str_contains($githubAdminSource, 'cms_order_chatgpt_capture_returned_import_issues')
        && str_contains($githubAdminSource, 'github-returned-count')
        && str_contains($githubAdminSource, 'مرجوعی')
        && str_contains($githubAdminSource, 'returned_reason_path'),
        'GitHub dashboard exposes returned counts and gives ChatGPT the returned folder and exact reason paths');
    $assert(str_contains($githubAdminSource, "\$displayStateLabel=\$state==='returned'?'مرجوعی'")
        && str_contains($githubAdminSource, "\$contentQueued=\$state!=='returned'"),
        'returned status always takes precedence over stale outbox metadata in the order list');

    $automationSource = file_get_contents(dirname(__DIR__) . '/app/order_chatgpt_automation.php');
    $assert(is_string($automationSource)
        && str_contains($automationSource, 'function cms_order_chatgpt_reconcile_published_content_events')
        && str_contains($automationSource, 'content_type IN (\'page\', \'article\')')
        && str_contains($automationSource, 'cms_order_chatgpt_reconcile_published_content_events($pdo, $forceReconcile)')
        && strpos($automationSource, 'cms_order_chatgpt_reconcile_published_content_events($pdo, $forceReconcile)') < strpos($automationSource, '$pendingFiles = []')
        && str_contains($automationSource, "'translation_reconcile'")
        && str_contains($automationSource, 'cms_order_chatgpt_content_event_is_processable'),
        'worker backfills every published page/article before processing the durable event queue');

    $assert(is_string($automationSource)
        && str_contains($automationSource, 'superseded-by-newer-content-revision')
        && strpos($automationSource, 'superseded-by-newer-content-revision') < strpos($automationSource, 'cms_seo_create_auto_chatgpt_order'),
        'worker skips obsolete queued revisions before creating SEO or translation orders');

    $assert(is_string($automationSource)
        && str_contains($automationSource, 'function cms_order_chatgpt_with_content_event_lock')
        && str_contains($automationSource, "'content-event-' . hash('sha256', \$contentId . ':' . \$fingerprint)")
        && str_contains($automationSource, 'cms_order_chatgpt_open_submit_lock($lockPath)')
        && substr_count($automationSource, 'cms_order_chatgpt_with_content_event_lock(') >= 3,
        'enqueue and worker processing share a persistent per-revision lock, preventing read-modify-write races');
    $eventDirectoryAssignment = strpos($automationSource, '$directory = cms_order_chatgpt_private_root() . \'/events/content\';');
    $eventDirectoryReady = strpos($automationSource, 'if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))');
    $enqueuePathAssignment = strpos($automationSource, '$path = $directory . DIRECTORY_SEPARATOR . $contentId . \'-\' . $fingerprint . \'.json\';');
    $enqueueLockCall = strpos($automationSource, 'return cms_order_chatgpt_with_content_event_lock($contentId, $fingerprint');
    $enqueueWrite = strpos($automationSource, 'cms_order_chatgpt_json_write($path, [', $enqueueLockCall === false ? 0 : $enqueueLockCall);
    $processorLockCall = strpos($automationSource, 'cms_order_chatgpt_with_content_event_lock($eventLockContentId');
    $processorRead = strpos($automationSource, '$event = cms_order_chatgpt_json_read($path)', $processorLockCall === false ? 0 : $processorLockCall);
    $assert($eventDirectoryAssignment !== false && $eventDirectoryReady !== false
        && $eventDirectoryAssignment < $eventDirectoryReady && $eventDirectoryReady < $enqueuePathAssignment
        && $enqueuePathAssignment !== false && $enqueueLockCall !== false && $enqueuePathAssignment < $enqueueLockCall
        && $enqueueWrite !== false && $enqueueWrite > $enqueueLockCall
        && $processorLockCall !== false && $processorRead !== false && $processorRead > $processorLockCall,
        'event path is defined before the enqueue lock and event creation/processing perform read-write sequences under the same revision lock');

    $eventPdo = new PDO('sqlite::memory:');
    $eventPdo->exec('CREATE TABLE content_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT NOT NULL UNIQUE,
        content_type TEXT NOT NULL, title TEXT NOT NULL, slug TEXT NOT NULL,
        excerpt TEXT NOT NULL, status TEXT NOT NULL, source_hash TEXT NOT NULL, seo_title TEXT NOT NULL,
        seo_description TEXT NOT NULL, seo_keyword TEXT NOT NULL, author_id INTEGER NOT NULL
    )');
    $eventInsert = $eventPdo->prepare('INSERT INTO content_items
        (public_id, content_type, title, slug, excerpt, status, source_hash, seo_title, seo_description, seo_keyword, author_id)
        VALUES (:id, :type, :title, :slug, :excerpt, :status, :hash, :seo_title, :seo_description, :seo_keyword, :author)');
    $eventInsert->execute([
        'id' => $fingerprintFixture['public_id'], 'type' => 'article', 'title' => 'Event enqueue fixture',
        'slug' => 'event-enqueue-fixture', 'excerpt' => 'Fixture excerpt', 'status' => 'published',
        'hash' => hash('sha256', 'event-enqueue-fixture'), 'seo_title' => 'Event SEO title',
        'seo_description' => 'Event SEO description', 'seo_keyword' => 'event keyword', 'author' => 1,
    ]);
    $firstEnqueue = cms_order_chatgpt_enqueue_content_event($eventPdo, $fingerprintFixture['public_id']);
    $eventFiles = glob(cms_order_chatgpt_private_root() . '/events/content/*.json') ?: [];
    $assert(!empty($firstEnqueue['queued']) && count($eventFiles) === 1,
        'real enqueue writes one durable pending event using the deterministic path');
    $storedEvent = cms_order_chatgpt_json_read($eventFiles[0]);
    $assert(($storedEvent['status'] ?? '') === 'pending'
        && ($storedEvent['content_id'] ?? '') === $fingerprintFixture['public_id'],
        'newly enqueued event persists its source identity and pending state');
    $duplicateEnqueue = cms_order_chatgpt_enqueue_content_event($eventPdo, $fingerprintFixture['public_id']);
    $assert(!empty($duplicateEnqueue['duplicate']) && count(glob(cms_order_chatgpt_private_root() . '/events/content/*.json') ?: []) === 1,
        're-enqueueing an unchanged content revision deduplicates to the same event file');

    $storedEvent['status'] = 'waiting';
    $storedEvent['result'] = 'multilingual-module-update-required-or-inactive';
    cms_order_chatgpt_json_write($eventFiles[0], $storedEvent);
    $moduleReactivationRetry = cms_order_chatgpt_enqueue_content_event($eventPdo, $fingerprintFixture['public_id']);
    $assert(!empty($moduleReactivationRetry['queued']) && !empty($moduleReactivationRetry['retried'])
        && count(glob(cms_order_chatgpt_private_root() . '/events/content/*.json') ?: []) === 1,
        'a waiting translation event is retried when the multilingual module becomes active again');

    $eventInsert->execute([
        'id' => '01JGFJJ0000000000000000002', 'type' => 'page', 'title' => 'Previously unqueued published page',
        'slug' => 'previously-unqueued-page', 'excerpt' => 'Page excerpt', 'status' => 'published',
        'hash' => hash('sha256', 'previously-unqueued-page'), 'seo_title' => 'Page SEO title',
        'seo_description' => 'Page SEO description', 'seo_keyword' => 'page keyword', 'author' => 1,
    ]);
    $backfill = cms_order_chatgpt_reconcile_published_content_events($eventPdo);
    $backfilledFiles = glob(cms_order_chatgpt_private_root() . '/events/content/*.json') ?: [];
    $translationEvents = [];
    foreach ($backfilledFiles as $backfilledFile) {
        $backfilledEvent = cms_order_chatgpt_json_read($backfilledFile);
        if (($backfilledEvent['event_type'] ?? '') === 'translation_reconcile') {
            $translationEvents[] = $backfilledEvent;
        }
    }
    $assert(($backfill['scanned'] ?? 0) === 2 && ($backfill['queued'] ?? 0) === 2
        && ($backfill['duplicates'] ?? 0) === 0 && count($backfilledFiles) === 3
        && count($translationEvents) === 2
        && ($translationEvents[0]['content']['event_revision'] ?? '') === 'translation-reconcile-per-locale-v3',
        'published-content reconciliation creates a new translation-only event for every published page/article without rewriting older events');
    $backfillAgain = cms_order_chatgpt_reconcile_published_content_events($eventPdo);
    $assert(($backfillAgain['status'] ?? '') === 'throttled'
        && ($backfillAgain['scanned'] ?? 0) === 0
        && count(glob(cms_order_chatgpt_private_root() . '/events/content/*.json') ?: []) === 3,
        'versioned published-content reconciliation is throttled between scans and never creates duplicate event files');
    $forcedBackfill = cms_order_chatgpt_reconcile_published_content_events($eventPdo, true);
    $assert(($forcedBackfill['status'] ?? '') === 'reconciled'
        && ($forcedBackfill['scanned'] ?? 0) === 2
        && ($forcedBackfill['queued'] ?? 0) === 0
        && ($forcedBackfill['duplicates'] ?? 0) === 2,
        'an explicit admin reconciliation bypasses the worker throttle while preserving deterministic event deduplication');
    $assert(cms_order_chatgpt_content_event_is_processable([
        'schema_version' => 1,
        'event_type' => 'translation_reconcile',
        'status' => 'pending',
        'content_id' => $fingerprintFixture['public_id'],
        'fingerprint' => str_repeat('a', 64),
    ]), 'backfill-created translation_reconcile events are eligible for processing');
    $assert(!cms_order_chatgpt_content_event_is_processable([
        'schema_version' => 1,
        'event_type' => 'unknown_event',
        'status' => 'pending',
        'content_id' => $fingerprintFixture['public_id'],
        'fingerprint' => str_repeat('a', 64),
    ]), 'unknown event types remain excluded from processing');
    foreach (['language_enabled', 'seo_score_updated'] as $authorizedEventType) {
        $assert(cms_order_chatgpt_content_event_is_processable([
            'schema_version' => 1,
            'event_type' => $authorizedEventType,
            'status' => 'pending',
            'content_id' => $fingerprintFixture['public_id'],
            'fingerprint' => str_repeat('b', 64),
        ]), $authorizedEventType . ' events are eligible for the authorized translation retry path');
    }
    cms_order_chatgpt_publication_marker_store($fingerprintFixture['public_id'], $fingerprintOne['fingerprint']);
    $assert(cms_order_chatgpt_publication_marker_exists($fingerprintFixture['public_id']),
        'an explicit publish event stores durable authorization for later source edits');
    cms_order_chatgpt_publication_marker_clear($fingerprintFixture['public_id']);
    $assert(!cms_order_chatgpt_publication_marker_exists($fingerprintFixture['public_id']),
        'returning content to draft clears the previous publication authorization');

    $assert(function_exists('proc_open'), 'PHP process control is available for independent lock contention testing');
    $workerScript = __DIR__ . '/order_chatgpt_event_lock_worker.php';
    $sequencePath = $root . DIRECTORY_SEPARATOR . 'event-lock-sequence.log';
    $releasePath = $root . DIRECTORY_SEPARATOR . 'event-lock-release';
    $workerArgs = [PHP_BINARY, $workerScript, $fingerprintFixture['public_id'], $fingerprintOne['fingerprint']];
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $firstProcess = proc_open(array_merge($workerArgs, ['first', $sequencePath, $releasePath, $root]), $descriptors, $firstPipes);
    $assert(is_resource($firstProcess), 'first independent event-lock worker starts');
    fclose($firstPipes[0]);
    $firstEntered = false;
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $sequence = is_file($sequencePath) ? (string) file_get_contents($sequencePath) : '';
        if (str_contains($sequence, "first-enter\n")) {
            $firstEntered = true;
            break;
        }
        usleep(10000);
    }
    if (!$firstEntered) {
        file_put_contents($releasePath, 'release');
        $firstOut = stream_get_contents($firstPipes[1]);
        $firstErr = stream_get_contents($firstPipes[2]);
        fclose($firstPipes[1]);
        fclose($firstPipes[2]);
        $firstExit = proc_close($firstProcess);
        throw new RuntimeException('First event-lock worker did not enter; exit=' . $firstExit . '; stdout=' . (string) $firstOut . '; stderr=' . (string) $firstErr);
    }
    $secondProcess = proc_open(array_merge($workerArgs, ['second', $sequencePath, $releasePath, $root]), $descriptors, $secondPipes);
    $assert(is_resource($secondProcess), 'second independent event-lock worker starts');
    fclose($secondPipes[0]);
    $secondAttempted = false;
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $sequenceWhileFirstHeld = is_file($sequencePath) ? (string) file_get_contents($sequencePath) : '';
        if (str_contains($sequenceWhileFirstHeld, "second-attempt\n")) {
            $secondAttempted = true;
            break;
        }
        usleep(10000);
    }
    $assert($secondAttempted, 'second process reaches the lock acquisition attempt while the first process holds the lock');
    $assert(!str_contains($sequenceWhileFirstHeld, "second-enter\n"),
        'second process cannot enter the same revision critical section while the first process holds its lock');
    file_put_contents($releasePath, 'release');
    $firstStdout = stream_get_contents($firstPipes[1]);
    $firstStderr = stream_get_contents($firstPipes[2]);
    fclose($firstPipes[1]);
    fclose($firstPipes[2]);
    $secondStdout = stream_get_contents($secondPipes[1]);
    $secondStderr = stream_get_contents($secondPipes[2]);
    fclose($secondPipes[1]);
    fclose($secondPipes[2]);
    $firstExit = proc_close($firstProcess);
    $secondExit = proc_close($secondProcess);
    $sequence = is_file($sequencePath) ? (string) file_get_contents($sequencePath) : '';
    $assert($firstExit === 0 && $secondExit === 0,
        'both independent event-lock workers exit cleanly: ' . trim((string) $firstStderr . ' ' . (string) $secondStderr));
    $assert($sequence === "first-attempt\nfirst-enter\nsecond-attempt\nfirst-exit\nsecond-enter\nsecond-exit\n",
        'independent processes execute the same revision critical section sequentially without overlap');

    // A hard process stop must release the OS lock without deleting/replacing its lock file.
    $crashSequencePath = $root . DIRECTORY_SEPARATOR . 'event-lock-crash-sequence.log';
    $crashReleasePath = $root . DIRECTORY_SEPARATOR . 'event-lock-crash-release';
    $crashArgs = [PHP_BINARY, $workerScript, $fingerprintFixture['public_id'], $fingerprintOne['fingerprint'], 'crash', $crashSequencePath, $crashReleasePath, $root];
    $crashProcess = proc_open($crashArgs, $descriptors, $crashPipes);
    $assert(is_resource($crashProcess), 'crash-simulation event-lock worker starts');
    fclose($crashPipes[0]);
    $crashEntered = false;
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $crashSequence = is_file($crashSequencePath) ? (string) file_get_contents($crashSequencePath) : '';
        if (str_contains($crashSequence, "crash-enter\n")) {
            $crashEntered = true;
            break;
        }
        usleep(10000);
    }
    if (!$crashEntered) {
        @proc_terminate($crashProcess, 9);
        fclose($crashPipes[1]);
        fclose($crashPipes[2]);
        proc_close($crashProcess);
        throw new RuntimeException('Crash-simulation worker did not acquire the event lock.');
    }
    $assert(proc_terminate($crashProcess, 9), 'test forcibly terminates a process while it owns the event lock');
    fclose($crashPipes[1]);
    fclose($crashPipes[2]);
    $crashExit = proc_close($crashProcess);
    $assert($crashExit !== 0, 'forcibly terminated lock owner does not exit normally');

    $recoveryArgs = [PHP_BINARY, $workerScript, $fingerprintFixture['public_id'], $fingerprintOne['fingerprint'], 'second', $crashSequencePath, $crashReleasePath, $root];
    $recoveryProcess = proc_open($recoveryArgs, $descriptors, $recoveryPipes);
    $assert(is_resource($recoveryProcess), 'recovery worker starts after the previous lock owner was killed');
    fclose($recoveryPipes[0]);
    $recoveryStdout = stream_get_contents($recoveryPipes[1]);
    $recoveryStderr = stream_get_contents($recoveryPipes[2]);
    fclose($recoveryPipes[1]);
    fclose($recoveryPipes[2]);
    $recoveryExit = proc_close($recoveryProcess);
    $crashSequence = is_file($crashSequencePath) ? (string) file_get_contents($crashSequencePath) : '';
    $assert($recoveryExit === 0,
        'a new process acquires the persistent event lock after owner termination: ' . trim((string) $recoveryStderr));
    $assert($crashSequence === "crash-attempt\ncrash-enter\nsecond-attempt\nsecond-enter\nsecond-exit\n",
        'hard termination releases the OS lock and the next worker can enter the same revision critical section');

    $orderId = 'recovery-order-20261222';
    $package = [
        'module' => 'google_reports',
        'internal_order_id' => $orderId,
        'request_id' => 'google-reports-1',
        'package_type' => 'analysis',
        'created_at' => gmdate(DATE_ATOM),
        'queue_status' => 'pending',
    ];

    $queued = cms_order_chatgpt_submit('google_reports', $orderId, $package, ['title' => 'Recovery integration test']);
    $localPath = cms_order_chatgpt_local_path('orders', 'google_reports', $orderId);
    $queuedLocal = cms_order_chatgpt_json_read($localPath);
    $assert(($queued['status'] ?? '') === 'queued' && ($queuedLocal['status'] ?? '') === 'queued', 'submitting an order first persists it locally without contacting GitHub');
    $assert($putCount === 0 && count($remoteFiles) === 0, 'local order creation does not perform a remote write');
    $assert(is_dir(dirname($localPath)), 'fresh installation creates the per-module local order directory');

    $firstPublish = cms_order_chatgpt_publish_queued();
    $localAfterLostResponse = cms_order_chatgpt_json_read($localPath);
    $assert(in_array($orderId, $firstPublish['failed'] ?? [], true), 'publisher reports the simulated lost response as a failed send');
    $assert($putCount === 1 && count($remoteFiles) === 1, 'GitHub accepted exactly one remote order before the response was lost');
    $assert(($localAfterLostResponse['status'] ?? '') === 'send_failed', 'local order records an ambiguous send failure for recovery');

    $recoveryPublish = cms_order_chatgpt_publish_queued();
    $recovered = cms_order_chatgpt_json_read($localPath);
    $assert(in_array($orderId, $recoveryPublish['published'] ?? [], true) && ($recovered['status'] ?? '') === 'pending', 'retry reconciles local state from the already accepted remote order');
    $assert($putCount === 1, 'retry reads and reconciles the accepted order without a second remote write');
    $assert(count($remoteFiles) === 1, 'retry leaves exactly one remote order file');

    $completed = cms_order_chatgpt_mark_completed('google_reports', $orderId, ['integration_test' => true]);
    $remoteOrderPath = array_key_first($remoteFiles);
    $remoteAfterLostCompletion = json_decode($remoteFiles[$remoteOrderPath], true);
    $assert(($completed['status'] ?? '') === 'completed', 'local completion remains durable when the remote response is lost');
    $assert(($completed['remote_completion_pending'] ?? false) === true, 'lost completion response leaves a retry marker locally');
    $assert(($remoteAfterLostCompletion['queue_status'] ?? '') === 'completed', 'GitHub accepted the completion marker before its response was lost');

    $completionSync = cms_order_chatgpt_sync_module('google_reports');
    $completedAfterRecovery = cms_order_chatgpt_json_read($localPath);
    $assert(in_array($orderId, $completionSync['completion_markers'] ?? [], true), 'the next central order synchronization cycle reconciles the already accepted completion marker');
    $assert(($completedAfterRecovery['remote_completion_pending'] ?? true) === false, 'successful reconciliation clears the local retry marker');
    $assert($putCount === 2, 'recovery reads the accepted completion marker without issuing a duplicate remote write');

    // A sent initial order is immutable; subsequent source revisions belong in a locale join.
    $translationOrderId = 'ml-20261227-120000-a1b2c3d4';
    $translationPackage = [
        'module' => 'multilingual',
        'order_id' => $translationOrderId,
        'package_type' => 'translation_bundle_request',
        'status' => 'open',
        'queue_status' => 'pending',
        'created_at' => gmdate(DATE_ATOM),
        'automation_key' => 'multilingual:source-one:revision-one:1',
        'request_id' => 'multilingual-en',
        'chunk_index' => 1,
        'chunk_count' => 1,
        'target_locales' => ['en'],
        'pending_count' => 1,
        'bundle_sha256' => hash('sha256', 'translation-revision-one'),
        'bundle' => [
            'format' => 'kaveh-translation-bundle',
            'schema' => 2,
            'source_locale' => 'fa-IR',
            'content_packages' => [[
                'format' => 'kaveh-translation-package',
                'schema' => 3,
                'segmenter_version' => 2,
                'delta_segments_only' => true,
                'source' => [
                    'content_id' => '01JGFJJ0000000000000000001',
                    'sha256' => hash('sha256', 'translation-revision-one'),
                    'metadata_sha256' => hash('sha256', 'translation-metadata'),
                    'title' => 'Translation revision one',
                ],
                'target' => ['locale' => 'en'],
                'segments' => [['id' => 's1', 'path' => '/body', 'source' => 'متن اول']],
                'metadata_segments' => [],
            ]],
            'shared_packages' => [],
        ],
    ];
    $translationPackage['bundle_sha256'] = hash('sha256', json_encode(
        $translationPackage['bundle'],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ));
    $translationQueued = cms_order_chatgpt_submit_readable(
        'multilingual',
        $translationOrderId,
        $translationPackage,
        ['title' => 'Translation revision one', 'instructions' => 'Translate revision one.']
    );
    $translationInitialPublish = cms_order_chatgpt_publish_queued(50, ['multilingual/' . $translationOrderId]);
    $translationLocalPath = cms_order_chatgpt_local_path('orders', 'multilingual', $translationOrderId);
    $translationLocal = cms_order_chatgpt_json_read($translationLocalPath);
    $translationRemotePath = (string) ($translationLocal['order_path'] ?? '');
    $translationRemoteBefore = json_decode((string) ($remoteFiles[$translationRemotePath] ?? ''), true);
    $assert(($translationQueued['status'] ?? '') === 'queued'
        && in_array($translationOrderId, $translationInitialPublish['published'] ?? [], true)
        && is_array($translationRemoteBefore),
        'first multilingual revision is queued locally and published as one remote order');
    $assert(cms_multilingual_order_remote_presence($translationLocal) === true,
        'a valid GitHub commit confirms the initial locale order is immutable');

    $authoritativeDelivery = [
        'site_id' => CMS_SITE_ID,
        'module' => 'multilingual',
        'order_id' => $translationOrderId,
        'internal_order_id' => $translationOrderId,
        'request_id' => $translationLocal['request_id'],
        'remote_order_filename' => $translationLocal['remote_order_filename'],
        'package_type' => 'delivery',
        'delivery_type' => 'multilingual_translation_bundle',
        'status' => 'ready',
        'source_bundle_sha256' => $translationRemoteBefore['bundle_sha256'],
        'bundle' => $translationPackage['bundle'],
    ];
    $remoteOrderForDeliveryCheck = cms_order_chatgpt_github_read($translationRemotePath);
    $expectedDeliveryPathForCheck = cms_order_chatgpt_remote_directory('multilingual', 'deliveries')
        . '/' . (string) $translationLocal['remote_order_filename'];
    $expectedStatusPathForCheck = cms_order_chatgpt_remote_directory('multilingual', 'status')
        . '/' . (string) $translationLocal['remote_order_filename'];
    $remoteBundleForCheck = $remoteOrderForDeliveryCheck['bundle'] ?? [];
    $remoteBundleHashForCheck = $remoteOrderForDeliveryCheck['bundle_sha256'] ?? '';
    $remoteBundleJsonForCheck = json_encode($remoteBundleForCheck, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $bundleHashMatchesForCheck = is_string($remoteBundleJsonForCheck)
        && is_string($remoteBundleHashForCheck)
        && hash_equals($remoteBundleHashForCheck, hash('sha256', $remoteBundleJsonForCheck));
    $authoritativeDelivery['bundle'] = $remoteBundleForCheck;
    if (isset($authoritativeDelivery['bundle']['content_packages'][0]['segments'][0])) {
        $authoritativeDelivery['bundle']['content_packages'][0]['segments'][0]['translation'] = 'ترجمه آزمایشی';
    }
    $bundleIdentityMatchesForCheck = cms_multilingual_delivery_matches_order_bundle(
        $remoteBundleForCheck,
        $authoritativeDelivery['bundle']
    );
    $authoritativeDeliveryCheck = cms_order_chatgpt_multilingual_delivery_is_authoritative(
        $translationOrderId,
        (string) $translationLocal['remote_order_filename'],
        $translationLocal,
        $authoritativeDelivery
    );
    $authoritativeDeliveryDiagnostics = [
        'remote_belongs_to_site' => cms_order_chatgpt_remote_record_belongs_to_site($remoteOrderForDeliveryCheck),
        'remote_module' => $remoteOrderForDeliveryCheck['module'] ?? null,
        'remote_order_id' => $remoteOrderForDeliveryCheck['order_id'] ?? null,
        'remote_internal_order_id' => $remoteOrderForDeliveryCheck['internal_order_id'] ?? null,
        'remote_filename' => $remoteOrderForDeliveryCheck['remote_order_filename'] ?? null,
        'remote_order_path_matches' => ($remoteOrderForDeliveryCheck['order_path'] ?? null) === $translationRemotePath,
        'remote_delivery_path_matches' => ($remoteOrderForDeliveryCheck['expected_delivery_path'] ?? $remoteOrderForDeliveryCheck['delivery_path'] ?? null) === $expectedDeliveryPathForCheck,
        'remote_status_path_matches' => ($remoteOrderForDeliveryCheck['status_path'] ?? null) === $expectedStatusPathForCheck,
        'remote_request_id' => $remoteOrderForDeliveryCheck['request_id'] ?? null,
        'local_request_id' => $translationLocal['request_id'] ?? null,
        'bundle_hash_matches' => $bundleHashMatchesForCheck,
        'delivery_belongs_to_site' => cms_order_chatgpt_remote_record_belongs_to_site($authoritativeDelivery),
        'delivery_source_hash_matches' => ($authoritativeDelivery['source_bundle_sha256'] ?? null) === $remoteBundleHashForCheck,
        'bundle_identity_matches' => $bundleIdentityMatchesForCheck,
        'authoritative' => $authoritativeDeliveryCheck,
    ];
    $assert($authoritativeDeliveryCheck,
        'an updated remote translation delivery is authoritative only when it matches the original site-scoped order bundle: '
        . json_encode($authoritativeDeliveryDiagnostics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $tamperedDelivery = $authoritativeDelivery;
    $tamperedDelivery['bundle']['content_packages'][0]['segments'][0]['source'] = 'tampered source';
    $assert(!cms_order_chatgpt_multilingual_delivery_is_authoritative(
        $translationOrderId,
        (string) $translationLocal['remote_order_filename'],
        $translationLocal,
        $tamperedDelivery
    ), 'a delivery that changes an immutable source segment cannot replace a local delivery');

    $localDeliveryPath = cms_order_chatgpt_local_path('deliveries', 'multilingual', $translationOrderId);
    $oldLocalDelivery = [
        'site_id' => CMS_SITE_ID,
        'module' => 'multilingual',
        'order_id' => $translationOrderId,
        'status' => 'ready',
        'bundle' => ['legacy' => true],
    ];
    cms_order_chatgpt_json_write($localDeliveryPath, $oldLocalDelivery);
    $conflictBackupPath = cms_order_chatgpt_quarantine_delivery_conflict(
        'multilingual',
        $translationOrderId,
        $localDeliveryPath
    );
    cms_order_chatgpt_json_write($localDeliveryPath, $authoritativeDelivery);
    $reconciledLocalDelivery = cms_order_chatgpt_json_read($localDeliveryPath);
    $assert(is_file($conflictBackupPath)
        && is_array($reconciledLocalDelivery)
        && ($reconciledLocalDelivery['source_bundle_sha256'] ?? null) === $translationRemoteBefore['bundle_sha256']
        && cms_order_chatgpt_json_read($conflictBackupPath) === $oldLocalDelivery,
        'authoritative delivery replacement quarantines the previous local file and keeps it recoverable');
    $orderChatgptSyncSource = (string) file_get_contents(dirname(__DIR__) . '/app/order_chatgpt.php');
    $assert(str_contains($orderChatgptSyncSource, 'cms_order_chatgpt_multilingual_delivery_is_authoritative($id, $name, $currentOrder, $remote)')
        && str_contains($orderChatgptSyncSource, 'cms_order_chatgpt_quarantine_delivery_conflict($module, $id, $deliveryPath)')
        && str_contains($orderChatgptSyncSource, 'cms_order_chatgpt_json_write($deliveryPath, $remote)'),
        'GitHub sync validates remote source authority before quarantining and replacing an existing multilingual delivery');
    $multilingualOrderSource = (string) file_get_contents(dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php');
    $unchangedDeliveryCheckPosition = strpos($multilingualOrderSource, 'failed_delivery_sha256');
    $deliveryImportPosition = strpos($multilingualOrderSource, 'cms_multilingual_import_bundle(');
    $assert(str_contains($multilingualOrderSource, 'failed_delivery_sha256')
        && is_int($unchangedDeliveryCheckPosition)
        && is_int($deliveryImportPosition)
        && $unchangedDeliveryCheckPosition < $deliveryImportPosition
        && str_contains($multilingualOrderSource, "'status' => 'superseded'")
        && str_contains($multilingualOrderSource, 'منبع فارسی پس از تهیه فایل ترجمه تغییر کرده است')
        && str_contains($multilingualOrderSource, 'رقم یا ترتیب عددی، واحد اندازه‌گیری، کد فنی، ساختار HTML یا پیوند در قطعه تغییر کرده است'),
        'unchanged rejected deliveries are not retried, while stale source snapshots are superseded instead of remaining active failures');
    $queueContentOrderPosition = strpos($multilingualOrderSource, 'function cms_multilingual_queue_content_locale_order');
    $terminalOrderFilterPosition = is_int($queueContentOrderPosition)
        ? strpos($multilingualOrderSource, "['superseded', 'cancelled', 'rejected', 'needs_revision']", $queueContentOrderPosition)
        : false;
    $activeDeliveryReusePosition = is_int($queueContentOrderPosition)
        ? strpos($multilingualOrderSource, 'cms_multilingual_order_delivery_exists($id)', $queueContentOrderPosition)
        : false;
    $assert(is_int($queueContentOrderPosition)
        && is_int($terminalOrderFilterPosition)
        && is_int($activeDeliveryReusePosition)
        && $terminalOrderFilterPosition < $activeDeliveryReusePosition,
        'superseded, cancelled, rejected and needs-revision deliveries are excluded before existing-delivery reuse can block a fresh translation order');
    $disabledLocaleClassificationPosition = strpos($multilingualOrderSource, '$localeTemporarilyDisabled =');
    $disabledLocaleDeferPosition = is_int($disabledLocaleClassificationPosition)
        ? strpos($multilingualOrderSource, '$deferred[] = $orderId;', $disabledLocaleClassificationPosition)
        : false;
    $disabledLocaleFailurePosition = is_int($disabledLocaleClassificationPosition)
        ? strpos($multilingualOrderSource, '$failures[] =', $disabledLocaleClassificationPosition)
        : false;
    $assert(is_int($disabledLocaleClassificationPosition)
        && is_int($disabledLocaleDeferPosition)
        && is_int($disabledLocaleFailurePosition)
        && $disabledLocaleDeferPosition < $disabledLocaleFailurePosition
        && str_contains($multilingualOrderSource, 'زبان مقصد هنگام ورود ترجمه غیرفعال شده است')
        && str_contains($multilingualOrderSource, 'زبان مشترک بسته فعال نیست')
        && str_contains($multilingualOrderSource, 'تنظیمات زبان مقصد هنگام انتشار تغییر کرده است'),
        'deliveries for temporarily disabled locales are deferred without being marked as failed, so they remain importable after re-enabling');

    $malformedRemoteOrder = $translationLocal;
    $malformedRemoteOrder['order_path'] = 'sites/another-site/order-chatgpt/multilingual/orders/' . (string)($translationLocal['remote_order_filename'] ?? '');
    $assert(cms_multilingual_order_remote_presence($malformedRemoteOrder) === null,
        'a remote path outside the current site cannot be used to infer send state');

    $translationSecondPackage = $translationPackage['bundle']['content_packages'][0];
    $translationSecondPackage['source']['sha256'] = hash('sha256', 'translation-revision-two');
    $translationSecondPackage['source']['title'] = 'Translation revision two';
    $translationSecondPackage['segments'][0]['source'] = 'متن اصلاح‌شده';
    $beforeTranslationUpdatePuts = $putCount;
    $sentInitialUpdateRejected = false;
    try {
        cms_order_chatgpt_queue_existing_order_update(
            'multilingual',
            $translationOrderId,
            $translationPackage,
            ['title' => 'Must not rewrite sent order', 'instructions' => '']
        );
    } catch (RuntimeException $exception) {
        $sentInitialUpdateRejected = str_contains($exception->getMessage(), 'تغییرناپذیر')
            || str_contains($exception->getMessage(), 'قابل بازنویسی نیست')
            || str_contains($exception->getMessage(), 'commit معتبر');
    }
    $translationRemoteUnchanged = json_decode((string) ($remoteFiles[$translationRemotePath] ?? ''), true);
    $immutableExpectedOrderPath = cms_order_chatgpt_remote_directory('multilingual', 'orders')
        . '/' . (string) ($translationLocal['remote_order_filename'] ?? '');
    $immutableExpectedDeliveryPath = cms_order_chatgpt_remote_directory('multilingual', 'deliveries')
        . '/' . (string) ($translationLocal['remote_order_filename'] ?? '');
    $immutableExpectedStatusPath = cms_order_chatgpt_remote_directory('multilingual', 'status')
        . '/' . (string) ($translationLocal['remote_order_filename'] ?? '');
    $immutableDiagnostics = [
        'rejected' => $sentInitialUpdateRejected,
        'put_count_unchanged' => $putCount === $beforeTranslationUpdatePuts,
        'bundle_hash_unchanged' => ($translationRemoteUnchanged['bundle_sha256'] ?? '') === ($translationPackage['bundle_sha256'] ?? ''),
        'local_status' => $translationLocal['status'] ?? null,
        'local_github_commit' => $translationLocal['github_commit'] ?? null,
        'github_commit_valid' => cms_order_chatgpt_commit_is_valid($translationLocal['github_commit'] ?? null),
        'remote_order_exists' => cms_order_chatgpt_github_read_if_exists($immutableExpectedOrderPath) !== null,
        'remote_delivery_exists' => cms_order_chatgpt_github_read_if_exists($immutableExpectedDeliveryPath) !== null,
        'remote_status_exists' => cms_order_chatgpt_github_read_if_exists($immutableExpectedStatusPath) !== null,
        'local_order_path' => $translationLocal['order_path'] ?? null,
        'expected_order_path' => $immutableExpectedOrderPath,
        'request_id' => $translationLocal['request_id'] ?? null,
    ];
    $assert($sentInitialUpdateRejected
        && $putCount === $beforeTranslationUpdatePuts
        && ($translationRemoteUnchanged['bundle_sha256'] ?? '') === ($translationPackage['bundle_sha256'] ?? ''),
        'a sent initial multilingual order is immutable and cannot be staged for an in-place remote update: '
        . json_encode($immutableDiagnostics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $joinOne = cms_multilingual_queue_locale_join_bundle('en', [$translationSecondPackage], [], 1);
    $joinOneId = (string)($joinOne['order_id'] ?? '');
    $joinOnePath = $joinOneId !== '' ? cms_order_chatgpt_local_path('orders', 'multilingual', $joinOneId) : '';
    $joinOneLocal = $joinOnePath !== '' && is_file($joinOnePath) ? cms_order_chatgpt_json_read($joinOnePath) : [];
    $assert(($joinOne['status'] ?? '') === 'order-created'
        && ($joinOneLocal['request_id'] ?? '') === 'multilingual-join-en-1'
        && !empty($joinOneLocal['local_outbox']),
        'the first post-send content revision creates the locale-specific join order');

    $translationThirdPackage = $translationSecondPackage;
    $translationThirdPackage['source']['sha256'] = hash('sha256', 'translation-revision-three');
    $translationThirdPackage['source']['title'] = 'Translation revision three';
    $translationThirdPackage['segments'][0]['source'] = 'متن نهایی اصلاح‌شده';
    $joinOneUpdated = cms_multilingual_queue_locale_join_bundle('en', [$translationThirdPackage], [], 1);
    $joinOneAfterUpdate = cms_order_chatgpt_json_read($joinOnePath);
    $assert(($joinOneUpdated['status'] ?? '') === 'order-updated'
        && ($joinOneUpdated['order_id'] ?? '') === $joinOneId
        && ($joinOneAfterUpdate['request_id'] ?? '') === 'multilingual-join-en-1'
        && count($joinOneAfterUpdate['bundle']['content_packages'] ?? []) === 1
        && ($joinOneAfterUpdate['bundle']['content_packages'][0]['source']['sha256'] ?? '') === hash('sha256', 'translation-revision-three'),
        'repeated pre-send edits replace the same page package inside the same unsent join order');

    $joinOnePublish = cms_order_chatgpt_publish_queued(50, ['multilingual/' . $joinOneId]);
    $joinOneRemotePath = (string)($joinOneAfterUpdate['order_path'] ?? '');
    $joinOneRemote = json_decode((string)($remoteFiles[$joinOneRemotePath] ?? ''), true);
    $assert(in_array($joinOneId, $joinOnePublish['published'] ?? [], true)
        && ($joinOneRemote['bundle']['content_packages'][0]['source']['sha256'] ?? '') === hash('sha256', 'translation-revision-three'),
        'publishing a locale join sends the merged latest page revision');

    $translationFourthPackage = $translationThirdPackage;
    $translationFourthPackage['source']['sha256'] = hash('sha256', 'translation-revision-four');
    $translationFourthPackage['source']['title'] = 'Translation revision four';
    $translationFourthPackage['segments'][0]['source'] = 'نسخه چهارم';
    $joinTwo = cms_multilingual_queue_locale_join_bundle('en', [$translationFourthPackage], [], 1);
    $joinTwoId = (string)($joinTwo['order_id'] ?? '');
    $joinTwoLocalPath = $joinTwoId !== '' ? cms_order_chatgpt_local_path('orders', 'multilingual', $joinTwoId) : '';
    $joinTwoLocal = $joinTwoLocalPath !== '' && is_file($joinTwoLocalPath) ? cms_order_chatgpt_json_read($joinTwoLocalPath) : [];
    $assert(($joinTwo['status'] ?? '') === 'order-created'
        && $joinTwoId !== $joinOneId
        && ($joinTwoLocal['request_id'] ?? '') === 'multilingual-join-en-2',
        'a sent join is immutable and the next page revision creates the next numbered join');
    $joinTwoPublish = cms_order_chatgpt_publish_queued(50, ['multilingual/' . $joinTwoId]);
    $assert(in_array($joinTwoId, $joinTwoPublish['published'] ?? [], true)
        && count(array_filter(array_keys($remoteFiles), static fn(string $key): bool => str_contains($key, '/multilingual/orders/'))) === 3,
        'successive locale joins publish as distinct immutable GitHub order files');

    // A queued order that has not yet been sent must also be updated in place.
    $preSendOrderId = 'ml-20261227-140000-b1c2d3e4';
    $preSendPackage = $translationPackage;
    $preSendPackage['automation_key'] = 'multilingual:source-two:pre-send-one:1';
    $preSendPackage['bundle']['content_packages'][0]['source']['sha256'] = hash('sha256', 'pre-send-revision-one');
    $preSendPackage['bundle']['content_packages'][0]['source']['title'] = 'Pre-send revision one';
    $preSendPackage['bundle_sha256'] = hash(
        'sha256',
        json_encode($preSendPackage['bundle'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
    );
    cms_order_chatgpt_submit_readable(
        'multilingual',
        $preSendOrderId,
        $preSendPackage,
        ['title' => 'Pre-send revision one', 'instructions' => 'Translate the latest revision.']
    );
    $preSendLocalPath = cms_order_chatgpt_local_path('orders', 'multilingual', $preSendOrderId);
    $preSendLocalBefore = cms_order_chatgpt_json_read($preSendLocalPath);
    $preSendRemotePath = (string) ($preSendLocalBefore['order_path'] ?? '');
    $assert(cms_multilingual_order_remote_presence($preSendLocalBefore) === false,
        'a verified absent GitHub file leaves the local outbox mutable before send');
    $preSendLatestPackage = $preSendPackage;
    $preSendLatestPackage['automation_key'] = 'multilingual:source-two:pre-send-two:1';
    $preSendLatestPackage['bundle']['content_packages'][0]['source']['sha256'] = hash('sha256', 'pre-send-revision-two');
    $preSendLatestPackage['bundle']['content_packages'][0]['source']['title'] = 'Pre-send revision two';
    $preSendLatestPackage['bundle']['content_packages'][0]['segments'][0]['source'] = 'متن تازه پیش از ارسال';
    $preSendLatestPackage['bundle_sha256'] = hash(
        'sha256',
        json_encode($preSendLatestPackage['bundle'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
    );
    $preSendUpdated = cms_order_chatgpt_queue_existing_order_update(
        'multilingual',
        $preSendOrderId,
        $preSendLatestPackage,
        ['title' => 'Pre-send revision two', 'instructions' => 'Translate the latest revision only.']
    );
    $assert(($preSendUpdated['status'] ?? '') === 'queued'
        && !empty($preSendUpdated['local_outbox'])
        && empty($preSendUpdated['remote_update_pending'])
        && !isset($remoteFiles[$preSendRemotePath]),
        'an unpublished translation request is revised only in the private outbox');
    $preSendPublish = cms_order_chatgpt_publish_queued(50, ['multilingual/' . $preSendOrderId]);
    $preSendLocalAfter = cms_order_chatgpt_json_read($preSendLocalPath);
    $preSendRemoteAfter = json_decode((string) ($remoteFiles[$preSendRemotePath] ?? ''), true);
    $assert(in_array($preSendOrderId, $preSendPublish['published'] ?? [], true)
        && ($preSendLocalAfter['status'] ?? '') === 'pending'
        && ($preSendLocalAfter['order_path'] ?? '') === $preSendRemotePath
        && ($preSendRemoteAfter['bundle']['content_packages'][0]['source']['title'] ?? '') === 'Pre-send revision two'
        && ($preSendRemoteAfter['bundle_sha256'] ?? '') === $preSendLatestPackage['bundle_sha256'],
        'the first GitHub publish sends only the newest queued revision under the original order ID and path');

    // Artifact persistence must be safe to repeat after a crash before metadata/history commit.
    $pngChunk = static function (string $type, string $data): string {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    };
    $pngBytes = "\x89PNG\r\n\x1a\n"
        . $pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0))
        . $pngChunk('IDAT', gzcompress("\x00\x20\x40\x60\xff"))
        . $pngChunk('IEND', '');
    $artifactDelivery = [
        'artifacts' => [[
            'name' => 'recovery-chart.png',
            'mime_type' => 'image/png',
            'content_base64' => base64_encode($pngBytes),
        ]],
    ];
    $firstArtifactMetadata = cms_order_chatgpt_save_artifacts('google_reports', $orderId, $artifactDelivery);
    $artifactPath = cms_order_chatgpt_artifact_path('google_reports', $orderId, 'recovery-chart.png');
    $assert(count($firstArtifactMetadata) === 1 && ($firstArtifactMetadata[0]['size'] ?? 0) === strlen($pngBytes), 'artifact save returns verified metadata');
    $assert(is_file($artifactPath) && file_get_contents($artifactPath) === $pngBytes, 'artifact bytes are durably stored before order metadata is committed');
    // Simulate retry after the process stopped between artifact storage and metadata update.
    $retryArtifactMetadata = cms_order_chatgpt_save_artifacts('google_reports', $orderId, $artifactDelivery);
    $assert($retryArtifactMetadata === $firstArtifactMetadata, 'replaying the same delivery reuses identical artifact metadata');
    $assert(file_get_contents($artifactPath) === $pngBytes, 'artifact retry preserves the original bytes without rewriting or truncating them');

    $differentPngBytes = "\x89PNG\r\n\x1a\n"
        . $pngChunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0))
        . $pngChunk('IDAT', gzcompress("\x00\xaa\xbb\xcc\xff"))
        . $pngChunk('IEND', '');
    $conflictingArtifact = $artifactDelivery;
    $conflictingArtifact['artifacts'][0]['content_base64'] = base64_encode($differentPngBytes);
    $artifactConflictRejected = false;
    try {
        cms_order_chatgpt_save_artifacts('google_reports', $orderId, $conflictingArtifact);
    } catch (RuntimeException $exception) {
        $artifactConflictRejected = str_contains($exception->getMessage(), 'متفاوت');
    }
    $assert($artifactConflictRejected, 'a repeated artifact name with different bytes is rejected');
    $assert(file_get_contents($artifactPath) === $pngBytes, 'a conflicting retry cannot overwrite the previously stored artifact');



    $collisionId = 'collision-order-20261222';
    $collisionPackage = [
        'module' => 'google_reports',
        'internal_order_id' => $collisionId,
        'request_id' => 'google-reports-2',
        'package_type' => 'analysis',
        'created_at' => gmdate(DATE_ATOM),
        'order_system' => 'kaveh-order-chatgpt',
        'queue_status' => 'processing',
    ];
    $collisionPath = cms_order_chatgpt_remote_order_path('google_reports', 'orders', $collisionId, $collisionPackage);
    $remoteFiles[$collisionPath] = json_encode($collisionPackage, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $beforeCollisionPuts = $putCount;
    cms_order_chatgpt_submit('google_reports', $collisionId, $collisionPackage, ['title' => 'Create-only collision test']);
    $collisionPublish = cms_order_chatgpt_publish_queued();
    $collisionFailed = in_array($collisionId, $collisionPublish['failed'] ?? [], true);
    $collisionLocal = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'google_reports', $collisionId));
    $assert($collisionFailed, 'first-time publisher refuses a pre-existing remote file with foreign or missing site ownership');
    $assert($putCount === $beforeCollisionPuts, 'create-only collision does not issue a remote PUT');
    $assert(($collisionLocal['status'] ?? '') === 'send_failed', 'collision is retained as a recoverable local failure without changing the remote file');

    fwrite(STDOUT, 'Order ChatGPT recovery integration tests passed (' . $checks . " assertions).\n");
} finally {
    unset($GLOBALS['cms_github_test_transport']);
    $remove($root);
}
