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
    $service = $GLOBALS['cms_module_services']['multilingual.translation.queue_rebuild'] ?? null;
    if (!is_callable($service)) throw new RuntimeException('سرویس بازسازی در دسترس نیست.');
    $count = $service(cms_auth_db(), ($_POST['force'] ?? null) === '1');
    header('Location: ' . CMS_BASE_PATH . '/admin/translations.php?queued=' . $count, true, 303);
    exit;
} catch (Throwable $exception) {
    error_log('Multilingual rebuild queue failed: ' . $exception->getMessage());
    http_response_code(400);
    echo cms_escape($exception->getMessage());
}
