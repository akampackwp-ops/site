<?php
declare(strict_types=1);

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'order-chatgpt-recovery-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Cannot create order recovery test root.');
}
define('CMS_PRIVATE_PATH', $root);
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

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Order recovery integration test failed: ' . $message);
    }
};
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
    $orderId = 'recovery-order-20261222';
    $package = [
        'module' => 'google_reports',
        'internal_order_id' => $orderId,
        'request_id' => 'google-reports-1',
        'package_type' => 'analysis',
        'created_at' => gmdate(DATE_ATOM),
        'queue_status' => 'pending',
    ];

    $firstFailed = false;
    try {
        cms_order_chatgpt_submit('google_reports', $orderId, $package, ['title' => 'Recovery integration test']);
    } catch (RuntimeException $exception) {
        $firstFailed = str_contains($exception->getMessage(), 'Simulated connection loss');
    }
    $localPath = cms_order_chatgpt_local_path('orders', 'google_reports', $orderId);
    $localAfterLostResponse = cms_order_chatgpt_json_read($localPath);
    $assert($firstFailed, 'first submit surfaces the simulated lost response');
    $assert($putCount === 1 && count($remoteFiles) === 1, 'GitHub accepted exactly one remote order before the response was lost');
    $assert(($localAfterLostResponse['status'] ?? '') === 'send_failed', 'local order records an ambiguous send failure for recovery');
    $assert(is_dir(dirname($localPath)), 'fresh installation creates the per-module local order directory');

    $recovered = cms_order_chatgpt_submit('google_reports', $orderId, $package, ['title' => 'Recovery integration test']);
    $assert(($recovered['status'] ?? '') === 'pending', 'retry reconciles local state from the already accepted remote order');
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
    $collisionFailed = false;
    try {
        cms_order_chatgpt_submit('google_reports', $collisionId, $collisionPackage, ['title' => 'Create-only collision test']);
    } catch (RuntimeException $exception) {
        $collisionFailed = str_contains($exception->getMessage(), 'از قبل در GitHub وجود دارد');
    }
    $collisionLocal = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'google_reports', $collisionId));
    $assert($collisionFailed, 'first-time submit refuses to overwrite a pre-existing remote file when local state is absent');
    $assert($putCount === $beforeCollisionPuts, 'create-only collision does not issue a remote PUT');
    $assert(($collisionLocal['status'] ?? '') === 'send_failed', 'collision is retained as a recoverable local failure without changing the remote file');

    fwrite(STDOUT, 'Order ChatGPT recovery integration tests passed (' . $checks . " assertions).\n");
} finally {
    unset($GLOBALS['cms_github_test_transport']);
    $remove($root);
}
