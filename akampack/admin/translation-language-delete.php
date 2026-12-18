<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';

cms_admin_security_headers();
cms_require_permission('settings.manage');
if ($_GET !== [] || array_diff(array_keys($_POST), ['csrf', 'confirm', 'locale']) !== []) {
    http_response_code(400);
    exit('فیلدهای درخواست حذف زبان معتبر نیستند.');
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
if (!is_string($_POST['locale'] ?? null)
    || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-(?:[A-Z]{2}|[0-9]{3}))?\\z/D', $_POST['locale']) !== 1) {
    http_response_code(400);
    exit('کد زبان برای حذف معتبر نیست.');
}
if (($_POST['confirm'] ?? null) !== '1') {
    http_response_code(400);
    exit('تأیید حذف زبان دریافت نشد.');
}
$state = cms_module_state_read();
if (($state['multilingual']['status'] ?? null) !== 'active') {
    http_response_code(404);
    exit('ماژول چندزبانه فعال نیست.');
}
try {
    $service = $GLOBALS['cms_module_services']['multilingual.translation.delete_language'] ?? null;
    if (!is_callable($service)) throw new RuntimeException('سرویس حذف زبان در دسترس نیست.');
    $service(cms_auth_db(), (string) ($_POST['locale'] ?? ''), true);
    header('Location: ' . CMS_BASE_PATH . '/admin/translations.php?language_deleted=1', true, 303);
    exit;
} catch (Throwable $exception) {
    error_log('Multilingual language deletion failed: ' . $exception->getMessage());
    http_response_code(400);
    echo cms_escape($exception->getMessage());
}
