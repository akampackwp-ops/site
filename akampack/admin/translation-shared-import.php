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
$file = $_FILES['package'] ?? null;
if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
    || (int) ($file['size'] ?? 0) < 2 || (int) $file['size'] > 2_097_152) {
    http_response_code(400);
    exit('فایل ترجمه مشترک انتخاب نشده یا اندازه آن مجاز نیست.');
}
try {
    $raw = file_get_contents($file['tmp_name']);
    if (!is_string($raw) || strlen($raw) !== (int) $file['size']) throw new RuntimeException('خواندن فایل کامل نشد.');
    $package = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($package)) throw new InvalidArgumentException('ساختار فایل ترجمه معتبر نیست.');
    $service = $GLOBALS['cms_module_services']['multilingual.translation.import_shared'] ?? null;
    if (!is_callable($service)) throw new RuntimeException('سرویس ورود ترجمه مشترک در دسترس نیست.');
    $count = $service(cms_auth_db(), $package);
    header('Location: ' . CMS_BASE_PATH . '/admin/translations.php?shared_imported=' . $count, true, 303);
    exit;
} catch (Throwable $exception) {
    error_log('Shared translation import failed: ' . $exception->getMessage());
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException
        ? $exception->getMessage() : 'ورود ترجمه اجزای مشترک انجام نشد.';
}
