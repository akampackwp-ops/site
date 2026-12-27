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
        && ($translationEvents[0]['content']['event_revision'] ?? '') === 'translation-reconcile-per-locale-v2',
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

    // A changed source revision must refresh the same unfinished multilingual order.
    $translationOrderId = 'ml-20261227-120000-a1b2c3d4';
    $translationPackage = [
        'module' => 'multilingual',
        'order_id' => $translationOrderId,
        'package_type' => 'translation_bundle_request',
        'status' => 'open',
        'queue_status' => 'pending',
        'created_at' => gmdate(DATE_ATOM),
        'automation_key' => 'multilingual:source-one:revision-one:1',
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
                'source' => [
                    'content_id' => '01JGFJJ0000000000000000001',
                    'sha256' => hash('sha256', 'translation-revision-one'),
                    'title' => 'Translation revision one',
                ],
                'target' => ['locale' => 'en'],
                'segments' => [['id' => 's1', 'path' => '/body', 'source' => 'متن اول']],
                'metadata_segments' => [],
            ]],
            'shared_packages' => [],
        ],
    ];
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
    $translationSecondPackage = $translationPackage;
    $translationSecondPackage['automation_key'] = 'multilingual:source-one:revision-two:1';
    $translationSecondPackage['bundle']['content_packages'][0]['source']['sha256'] = hash('sha256', 'translation-revision-two');
    $translationSecondPackage['bundle']['content_packages'][0]['source']['title'] = 'Translation revision two';
    $translationSecondPackage['bundle']['content_packages'][0]['segments'][0]['source'] = 'متن اصلاح‌شده';
    $translationSecondPackage['bundle_sha256'] = hash(
        'sha256',
        json_encode($translationSecondPackage['bundle'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
    );
    $beforeTranslationUpdatePuts = $putCount;
    $translationUpdateQueued = cms_order_chatgpt_queue_existing_order_update(
        'multilingual',
        $translationOrderId,
        $translationSecondPackage,
        ['title' => 'Translation revision two', 'instructions' => 'Translate the latest revision only.']
    );
    $translationRemoteUnchanged = json_decode((string) ($remoteFiles[$translationRemotePath] ?? ''), true);
    $assert(($translationUpdateQueued['status'] ?? '') === 'queued'
        && !empty($translationUpdateQueued['local_outbox'])
        && !empty($translationUpdateQueued['remote_update_pending'])
        && $putCount === $beforeTranslationUpdatePuts
        && ($translationRemoteUnchanged['bundle_sha256'] ?? '') === ($translationPackage['bundle_sha256'] ?? ''),
        'source revision update is staged locally without a GitHub request or a second order');
    $translationUpdatePublish = cms_order_chatgpt_publish_queued(50, ['multilingual/' . $translationOrderId]);
    $translationRemoteAfter = json_decode((string) ($remoteFiles[$translationRemotePath] ?? ''), true);
    $translationLocalAfter = cms_order_chatgpt_json_read($translationLocalPath);
    $assert(in_array($translationOrderId, $translationUpdatePublish['published'] ?? [], true)
        && ($translationRemoteAfter['bundle_sha256'] ?? '') === $translationSecondPackage['bundle_sha256']
        && ($translationRemoteAfter['bundle']['content_packages'][0]['source']['title'] ?? '') === 'Translation revision two'
        && !isset($translationRemoteAfter['_kaveh_update_existing'])
        && ($translationLocalAfter['status'] ?? '') === 'pending'
        && empty($translationLocalAfter['local_outbox'])
        && empty($translationLocalAfter['remote_update_pending'])
        && count(array_filter(array_keys($remoteFiles), static fn(string $key): bool => str_contains($key, '/multilingual/orders/'))) === 1,
        'GitHub refresh replaces the existing pending order in place and preserves its order ID and path');
    // If remote work has already started, never overwrite it; create and publish a new revision order.
    $translationRemoteProcessing = $translationRemoteAfter;
    $translationRemoteProcessing['queue_status'] = 'processing';
    $remoteFiles[$translationRemotePath] = json_encode($translationRemoteProcessing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $translationThirdPackage = $translationSecondPackage;
    $translationThirdPackage['automation_key'] = 'multilingual:source-one:revision-three:1';
    $translationThirdPackage['bundle']['content_packages'][0]['source']['sha256'] = hash('sha256', 'translation-revision-three');
    $translationThirdPackage['bundle']['content_packages'][0]['source']['title'] = 'Translation revision three';
    $translationThirdPackage['bundle']['content_packages'][0]['segments'][0]['source'] = 'متن نهایی اصلاح‌شده';
    $translationThirdPackage['bundle_sha256'] = hash(
        'sha256',
        json_encode($translationThirdPackage['bundle'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
    );
    cms_order_chatgpt_queue_existing_order_update(
        'multilingual',
        $translationOrderId,
        $translationThirdPackage,
        ['title' => 'Translation revision three', 'instructions' => 'Translate the latest revision only.']
    );
    $translationThirdPublish = cms_order_chatgpt_publish_queued(50);
    $translationSupersededLocal = cms_order_chatgpt_json_read($translationLocalPath);
    $replacementOrderId = (string) ($translationSupersededLocal['superseded_by'] ?? '');
    $replacementLocalPath = $replacementOrderId !== ''
        ? cms_order_chatgpt_local_path('orders', 'multilingual', $replacementOrderId)
        : '';
    $replacementLocal = $replacementLocalPath !== '' && is_file($replacementLocalPath)
        ? cms_order_chatgpt_json_read($replacementLocalPath)
        : [];
    $replacementRemotePath = (string) ($replacementLocal['order_path'] ?? '');
    $replacementRemote = json_decode((string) ($remoteFiles[$replacementRemotePath] ?? ''), true);
    $assert(in_array($replacementOrderId, $translationThirdPublish['published'] ?? [], true)
        && ($translationSupersededLocal['status'] ?? '') === 'superseded'
        && ($translationSupersededLocal['superseded_by'] ?? '') === $replacementOrderId
        && $replacementOrderId !== $translationOrderId
        && ($replacementLocal['status'] ?? '') === 'pending'
        && ($replacementLocal['source_hash'] ?? '') === hash('sha256', 'translation-revision-three')
        && ($replacementRemote['bundle']['content_packages'][0]['source']['title'] ?? '') === 'Translation revision three'
        && ($remoteFiles[$translationRemotePath] ?? '') !== '',
        'an in-progress remote translation is preserved and the latest source revision is published as a new order: ' . json_encode([
            'published' => $translationThirdPublish['published'] ?? [],
            'failed' => $translationThirdPublish['failed'] ?? [],
            'old_status' => $translationSupersededLocal['status'] ?? null,
            'superseded_by' => $replacementOrderId,
            'new_local' => $replacementLocal,
            'new_remote' => $replacementRemote,
            'old_remote' => $translationRemoteProcessing,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $translationCompleted = cms_order_chatgpt_mark_completed('multilingual', $replacementOrderId, ['integration_test' => true]);
    $completedUpdateRejected = false;
    try {
        cms_order_chatgpt_queue_existing_order_update(
            'multilingual',
            $replacementOrderId,
            $translationThirdPackage,
            ['title' => 'Must not reopen completed order', 'instructions' => '']
        );
    } catch (RuntimeException $exception) {
        $completedUpdateRejected = str_contains($exception->getMessage(), 'قابل به‌روزرسانی نیست');
    }
    $assert(($translationCompleted['status'] ?? '') === 'completed' && $completedUpdateRejected,
        'a completed translation order is immutable and a later source revision must use a new order ID');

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
