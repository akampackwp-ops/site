<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/order_chatgpt.php';
require_once dirname(__DIR__) . '/modules/google_reports/lib.php';

$private = (string) CMS_PRIVATE_PATH;
if ($private === '' || is_link($private) || !is_dir($private) || realpath($private) === false) {
    fwrite(STDERR, "Private storage is not available. Nothing was changed.\n");
    exit(1);
}

$stamp = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
$backupRoot = rtrim($private, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'legacy-installation-backups' . DIRECTORY_SEPARATOR . 'google-reports-test-reset-' . $stamp;
if (!mkdir($backupRoot, 0700, true) && !is_dir($backupRoot)) {
    fwrite(STDERR, "Could not create backup directory. Nothing was changed.\n");
    exit(1);
}

$targets = [];
foreach (cms_order_chatgpt_local_orders('google_reports') as $order) {
    $id = (string) ($order['order_id'] ?? '');
    if (!cms_order_chatgpt_id_valid($id)) continue;
    $targets[] = cms_order_chatgpt_local_path('orders', 'google_reports', $id);
    $targets[] = cms_order_chatgpt_local_path('deliveries', 'google_reports', $id);
}
$root = google_reports_root();
foreach (['requests', 'history', 'snapshots'] as $directory) {
    $dir = $root . DIRECTORY_SEPARATOR . $directory;
    if (is_link($dir)) {
        fwrite(STDERR, "Unsafe Google Reports directory. Nothing was deleted.\n");
        exit(1);
    }
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) $targets[] = $file;
}

$targets = array_values(array_unique(array_filter($targets, 'is_file')));
$manifest = [];
foreach ($targets as $index => $source) {
    $stat = @lstat($source);
    if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0100000) || is_link($source)) {
        fwrite(STDERR, "Unsafe file detected. Nothing was deleted.\n");
        exit(1);
    }
    $relative = 'files' . DIRECTORY_SEPARATOR . sprintf('%04d', $index) . '-' . basename($source);
    $destination = $backupRoot . DIRECTORY_SEPARATOR . $relative;
    if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0700, true)) {
        fwrite(STDERR, "Backup preparation failed. Nothing was deleted.\n");
        exit(1);
    }
    if (!copy($source, $destination)
        || !hash_equals((string) hash_file('sha256', $source), (string) hash_file('sha256', $destination))) {
        fwrite(STDERR, "Backup verification failed. Nothing was deleted.\n");
        exit(1);
    }
    $manifest[] = ['source' => $source, 'backup' => $relative, 'sha256' => hash_file('sha256', $source)];
}

$manifestPath = $backupRoot . DIRECTORY_SEPARATOR . 'manifest.json';
file_put_contents($manifestPath, json_encode([
    'schema_version' => 1,
    'module' => 'google_reports',
    'created_at' => gmdate(DATE_ATOM),
    'files' => $manifest,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL, LOCK_EX);

foreach ($targets as $source) {
    if (is_file($source) && !@unlink($source)) {
        fwrite(STDERR, "Deletion stopped; verified backup is at: {$backupRoot}\n");
        exit(1);
    }
}

echo "Google Reports test orders reset.\n";
echo "Backed up and removed files: " . count($targets) . "\n";
echo "Backup: {$backupRoot}\n";
echo "OAuth, settings, and Google source data were preserved.\n";
