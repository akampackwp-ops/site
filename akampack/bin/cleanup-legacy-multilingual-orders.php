<?php
declare(strict_types=1);

/**
 * Remove only the two obsolete shared multilingual order-history records.
 *
 * Default: dry run. Apply explicitly with --apply.
 * Every target is backed up and SHA-256 verified before its local order JSON is removed.
 * No GitHub files, deliveries, translations, outbox entries, or other orders are touched.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/order_chatgpt.php';

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    fwrite(STDERR, "CMS installation is not valid. Nothing changed.\n");
    exit(1);
}

$apply = in_array('--apply', array_slice($argv, 1), true);
$unexpected = array_values(array_diff(array_slice($argv, 1), ['--apply']));
if ($unexpected !== []) {
    fwrite(STDERR, "Usage: php bin/cleanup-legacy-multilingual-orders.php [--apply]\n");
    exit(2);
}

$wanted = [
    'multilingual-1' => true,
    'multilingual-2' => true,
];
$matches = [];
foreach (cms_order_chatgpt_local_orders('multilingual') as $order) {
    $filename = $order['remote_order_filename'] ?? null;
    $requestId = is_string($filename) ? basename($filename, '.json') : null;
    if (!is_string($requestId) || !isset($wanted[$requestId])) {
        continue;
    }
    $expectedRemotePath = cms_order_chatgpt_remote_directory('multilingual', 'orders') . '/' . $filename;
    if ($filename !== $requestId . '.json'
        || ($order['module'] ?? null) !== 'multilingual'
        || !is_string($order['order_id'] ?? null)
        || !cms_order_chatgpt_id_valid($order['order_id'])
        || ($order['order_path'] ?? null) !== $expectedRemotePath
        || !cms_order_chatgpt_remote_record_belongs_to_site($order)
        || !cms_order_chatgpt_commit_is_valid($order['github_commit'] ?? null)) {
        fwrite(STDERR, "A matching record failed identity/commit checks. Nothing changed.\n");
        exit(1);
    }
    $matches[$requestId] = [
        'order_id' => $order['order_id'],
        'path' => cms_order_chatgpt_local_path('orders', 'multilingual', $order['order_id']),
    ];
}

if (count($matches) !== 2) {
    fwrite(STDERR, "Expected exactly two matching sent records; found " . count($matches) . ". Nothing changed.\n");
    foreach (array_keys($matches) as $id) fwrite(STDERR, "Found: {$id}\n");
    exit(1);
}

foreach ($matches as $requestId => $target) {
    $path = $target['path'];
    clearstatcache(true, $path);
    $stat = @lstat($path);
    if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0100000) || is_link($path)) {
        fwrite(STDERR, "Unsafe or missing order file for {$requestId}. Nothing changed.\n");
        exit(1);
    }
    $record = cms_order_chatgpt_json_read($path);
    if (($record['remote_order_filename'] ?? null) !== $requestId . '.json'
        || ($record['order_path'] ?? null) !== cms_order_chatgpt_remote_directory('multilingual', 'orders') . '/' . $requestId . '.json'
        || !cms_order_chatgpt_commit_is_valid($record['github_commit'] ?? null)
        || !cms_order_chatgpt_remote_record_belongs_to_site($record)) {
        fwrite(STDERR, "Order file changed or does not match {$requestId}. Nothing changed.\n");
        exit(1);
    }
    $matches[$requestId]['sha256'] = hash_file('sha256', $path);
    $matches[$requestId]['bytes'] = (int) $stat['size'];
}

echo "Verified obsolete local records:\n";
foreach ($matches as $requestId => $target) {
    echo "- {$requestId} (internal id: {$target['order_id']}, {$target['bytes']} bytes)\n";
}
if (!$apply) {
    echo "Dry run only. No files changed. Re-run with --apply to back up and remove exactly these two records.\n";
    exit(0);
}

$private = (string) CMS_PRIVATE_PATH;
if ($private === '' || is_link($private) || !is_dir($private) || realpath($private) === false) {
    fwrite(STDERR, "Private storage is unavailable or unsafe. Nothing changed.\n");
    exit(1);
}
$backupRoot = rtrim($private, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
    . 'legacy-installation-backups' . DIRECTORY_SEPARATOR
    . 'multilingual-legacy-orders-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
if (!mkdir($backupRoot, 0700, true)) {
    fwrite(STDERR, "Could not create private backup directory. Nothing changed.\n");
    exit(1);
}

$manifest = [];
foreach ($matches as $requestId => $target) {
    $source = $target['path'];
    $destination = $backupRoot . DIRECTORY_SEPARATOR . $requestId . '.json';
    if (!copy($source, $destination)
        || !hash_equals($target['sha256'], (string) hash_file('sha256', $destination))) {
        fwrite(STDERR, "Backup verification failed. No source files were removed. Backup: {$backupRoot}\n");
        exit(1);
    }
    $manifest[] = [
        'request_id' => $requestId,
        'internal_order_id' => $target['order_id'],
        'sha256' => $target['sha256'],
        'backup_file' => basename($destination),
    ];
}
$manifestData = [
    'schema_version' => 1,
    'purpose' => 'remove obsolete shared multilingual sent-order history entries',
    'created_at' => gmdate(DATE_ATOM),
    'records' => $manifest,
];
$manifestPath = $backupRoot . DIRECTORY_SEPARATOR . 'manifest.json';
if (file_put_contents($manifestPath, json_encode($manifestData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL, LOCK_EX) === false) {
    fwrite(STDERR, "Could not write backup manifest. No source files were removed. Backup: {$backupRoot}\n");
    exit(1);
}

foreach ($matches as $requestId => $target) {
    $path = $target['path'];
    clearstatcache(true, $path);
    if (!is_file($path) || is_link($path)
        || !hash_equals($target['sha256'], (string) hash_file('sha256', $path))
        || !@unlink($path)) {
        fwrite(STDERR, "Removal stopped at {$requestId}. Verified backups are retained at: {$backupRoot}\n");
        exit(1);
    }
}

echo "Removed local history entries: multilingual-1, multilingual-2\n";
echo "Verified backups: {$backupRoot}\n";
echo "No other orders, deliveries, translations, outbox entries, or GitHub files were changed.\n";
