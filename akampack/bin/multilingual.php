<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/app/bootstrap.php';
if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    fwrite(STDERR, "CMS is not installed.\n");
    exit(2);
}
$state = cms_module_state_read();
if (($state['multilingual']['status'] ?? null) !== 'active') {
    fwrite(STDERR, "The multilingual module is not active.\n");
    exit(2);
}
$limit = 10;
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/\\A--limit=([0-9]{1,3})\\z/D', $argument, $match) === 1) {
        $limit = (int) $match[1];
    } else {
        fwrite(STDERR, "Unknown argument. Use --limit=1..100.\n");
        exit(2);
    }
}
if ($limit < 1 || $limit > 100) {
    fwrite(STDERR, "Limit must be between 1 and 100.\n");
    exit(2);
}
$service = $GLOBALS['cms_module_services']['multilingual.translation.process_queue'] ?? null;
if (!is_callable($service)) {
    fwrite(STDERR, "Multilingual queue processor is unavailable.\n");
    exit(2);
}
try {
    $result = $service(cms_db(require dirname(__DIR__) . '/config.php'), $limit);
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
    exit(($result['failed'] ?? 0) > 0 ? 1 : 0);
} catch (Throwable $exception) {
    error_log('Multilingual CLI worker failed: ' . $exception->getMessage());
    fwrite(STDERR, "Multilingual queue processing failed. Check the PHP error log.\n");
    exit(1);
}
