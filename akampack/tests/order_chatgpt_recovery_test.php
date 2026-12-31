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
    $translationServiceSource = (string) file_get_contents(dirname(__DIR__) . '/modules/multilingual/translation_service.php');
    $noticeStart = strpos($translationServiceSource, 'function cms_multilingual_publish_translation_notices(');
    $noticeEnd = $noticeStart === false ? false : strpos($translationServiceSource, "\nfunction ", $noticeStart + 10);
    $noticeSource = $noticeStart === false ? '' : substr($translationServiceSource, $noticeStart, $noticeEnd === false ? null : $noticeEnd - $noticeStart);
    $assert($noticeSource !== ''
        && str_contains($noticeSource, 'translation-notices/')
        && str_contains($noticeSource, 'akampack-source-fingerprint')
        && str_contains($noticeSource, 'مبدأ انتشار:')
        && str_contains($noticeSource, 'فایل HTML مرجع فارسی برای مقایسه:')
        && str_contains($noticeSource, 'مسیر انتشار مقصد پس از تأیید:')
        && str_contains($noticeSource, 'فایل HTML مقصد برای ترجمه:')
        && str_contains($noticeSource, 'data-translation-excerpt')
        && !str_contains($noticeSource, 'seo_keyword')
        && !str_contains($noticeSource, 'seo_title')
        && !str_contains($noticeSource, 'seo_description'),
        'the multilingual workflow publishes plain-text source-to-destination HTML notices without coupling translation to SEO metadata or readiness');
    $assert(!is_file(dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php')
        && !is_dir(dirname(__DIR__) . '/order-chatgpt/multilingual'),
        'the retired multilingual order adapter and local JSON order directory do not exist');
    $githubAdminSource = (string) file_get_contents(dirname(__DIR__) . '/admin/github.php');
    $assert(!str_contains($githubAdminSource, 'publish_multilingual_orders')
        && !str_contains($githubAdminSource, 'refresh_multilingual_orders'),
        'the central GitHub order dashboard exposes no multilingual JSON order actions');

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

    $assert(str_contains($translationServiceSource, 'cms_multilingual_assert_html_translation_structure')
        && str_contains($translationServiceSource, 'cms_multilingual_has_leading_source_fingerprint_marker($remoteHtml, (string) $artifact[\'source_fingerprint\'])')
        && str_contains($translationServiceSource, 'equivalence_verified = IF(:current_source = 1, 1, equivalence_verified)')
        && str_contains($translationServiceSource, 'cms_github_workspace_request(') && str_contains($translationServiceSource, "'DELETE',"),
        'the worker accepts only destination HTML carrying the exact current Persian source fingerprint, validates it, and closes that notice');
    $assert(!str_contains($translationServiceSource, 'kaveh-translation-bundle')
        && !str_contains($translationServiceSource, 'mod_multilingual_translation_jobs')
        && !str_contains($translationServiceSource, 'mod_multilingual_segment_memory')
        && !str_contains($translationServiceSource, 'cms_multilingual_import_bundle'),
        'legacy JSON translation requests, deliveries, provider jobs and segment memory are absent from runtime');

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
