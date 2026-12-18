<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';

cms_admin_security_headers();
$user = cms_require_permission('settings.manage');
if ($_GET !== [] || array_diff(array_keys($_POST), ['csrf', 'content_id', 'locale']) !== []) {
    http_response_code(400);
    exit('فیلدهای درخواست انتشار ترجمه معتبر نیستند.');
}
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
$id = $_POST['content_id'] ?? null;
$locale = $_POST['locale'] ?? null;
if (!is_string($id) || !is_string($locale)) {
    http_response_code(400);
    exit('شناسه ترجمه معتبر نیست.');
}
try {
    $service = $GLOBALS['cms_module_services']['multilingual.translation.publish_entry'] ?? null;
    if (!is_callable($service)) throw new RuntimeException('سرویس انتشار ترجمه در دسترس نیست.');
    $result = $service(cms_auth_db(), $id, $locale, (int) $user['id']);
    header('Location: ' . CMS_BASE_PATH . '/admin/translations.php?published=' . rawurlencode($locale), true, 303);
    exit;
} catch (Throwable $exception) {
    error_log('Multilingual publish failed: ' . $exception->getMessage());
    http_response_code(400);
    echo cms_escape($exception->getMessage());
}
