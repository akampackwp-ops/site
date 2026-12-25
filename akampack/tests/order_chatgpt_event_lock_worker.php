<?php
declare(strict_types=1);

$privateRoot = $argv[6] ?? '';
if (!is_string($privateRoot) || $privateRoot === '' || !is_dir($privateRoot)) {
    fwrite(STDERR, "Missing event-lock test root.\n");
    exit(2);
}
$contentId = $argv[1] ?? '';
$fingerprint = $argv[2] ?? '';
$workerName = $argv[3] ?? '';
$sequencePath = $argv[4] ?? '';
$releasePath = $argv[5] ?? '';
if (!in_array($workerName, ['first', 'second', 'crash'], true) || $sequencePath === '' || $releasePath === '') {
    fwrite(STDERR, "Invalid event-lock worker arguments.\n");
    exit(2);
}
define('CMS_PRIVATE_PATH', $privateRoot);
require_once dirname(__DIR__) . '/app/order_chatgpt.php';
require_once dirname(__DIR__) . '/app/order_chatgpt_automation.php';
cms_order_chatgpt_storage_bootstrap();
file_put_contents($sequencePath, $workerName . "-attempt\n", FILE_APPEND | LOCK_EX);

cms_order_chatgpt_with_content_event_lock($contentId, $fingerprint, static function () use ($workerName, $sequencePath, $releasePath): void {
    file_put_contents($sequencePath, $workerName . "-enter\n", FILE_APPEND | LOCK_EX);
    if (in_array($workerName, ['first', 'crash'], true)) {
        $deadline = microtime(true) + 8.0;
        while (!is_file($releasePath) && microtime(true) < $deadline) {
            usleep(10000);
        }
        if (!is_file($releasePath)) {
            throw new RuntimeException('Timed out waiting for the parent test to release the first worker.');
        }
    }
    file_put_contents($sequencePath, $workerName . "-exit\n", FILE_APPEND | LOCK_EX);
});
