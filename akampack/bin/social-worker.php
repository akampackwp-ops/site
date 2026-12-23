<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\\n");
}

require_once dirname(__DIR__) . '/app/bootstrap.php';
if (!defined('CMS_INSTALLED') || !CMS_INSTALLED) exit("CMS is not installed.\\n");

$configPath = dirname(__DIR__) . '/config.php';
$config = require $configPath;
$pdo = cms_db($config);
$GLOBALS['pdo'] = $pdo;

require_once dirname(__DIR__) . '/app/media_repository.php';
require_once dirname(__DIR__) . '/app/social_worker.php';

try {
    $result = cms_social_worker_process($pdo, 20);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $exception) {
    error_log('[Kaveh Social Worker] ' . get_class($exception) . ': ' . $exception->getMessage());
    fwrite(STDERR, "Social worker failed. Check the server error log.\\n");
    exit(1);
}
