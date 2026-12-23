<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\\n");
}
if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    fwrite(STDERR, "Kaveh CMS is not installed.\\n");
    exit(1);
}

require_once dirname(__DIR__) . '/app/media_repository.php';
require_once dirname(__DIR__) . '/app/social_worker.php';

try {
    $pdo = cms_auth_db();
    $result = cms_social_worker_process($pdo, 20);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
} catch (Throwable $exception) {
    error_log('[Kaveh Social Worker] ' . get_class($exception) . ': ' . $exception->getMessage());
    fwrite(STDERR, "Social worker failed. Check the server error log.\\n");
    exit(1);
}
