<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';

cms_admin_security_headers();
cms_require_permission('settings.manage');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}
$state = cms_module_state_read();
if (($state['multilingual']['status'] ?? null) !== 'active') {
    http_response_code(404);
    exit('ماژول چندزبانه فعال نیست.');
}
try {
    $pdo = cms_auth_db();
    $mode = $_POST['mode'] ?? 'queue';
    if ($mode === 'queue') {
        $queue = $GLOBALS['cms_module_services']['multilingual.translation.queue_rebuild'] ?? null;
        if (!is_callable($queue)) throw new RuntimeException('سرویس صف بازسازی در دسترس نیست.');
        $queued = $queue($pdo, ($_POST['force'] ?? null) === '1');
    } elseif ($mode === 'process') {
        $queued = 0;
    } else {
        throw new InvalidArgumentException('حالت بازسازی معتبر نیست.');
    }

    $processor = $GLOBALS['cms_module_services']['multilingual.translation.process_queue'] ?? null;
    if (!is_callable($processor)) throw new RuntimeException('پردازشگر صف بازسازی در دسترس نیست.');
    $result = $processor($pdo, 20);
    $payload = [
        'queued' => $queued,
        'processed' => (int) ($result['processed'] ?? 0),
        'failed' => (int) ($result['failed'] ?? 0),
        'remaining' => (int) ($result['remaining'] ?? 0),
    ];
    if (str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }
    header('Location: ' . CMS_BASE_PATH . '/admin/translations.php?queued=' . $payload['queued']
        . '&remaining=' . $payload['remaining'] . '&failed=' . $payload['failed'], true, 303);
    exit;
} catch (Throwable $exception) {
    error_log('Multilingual rebuild request failed: ' . $exception->getMessage());
    if (str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'بازسازی انجام نشد. گزارش خطا در گزارش PHP ثبت شده است.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code(400);
    echo 'بازسازی انجام نشد. گزارش خطا در گزارش PHP ثبت شده است.';
}
