<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/modules/seo/package_service.php';

cms_admin_security_headers();
$user = cms_require_permission('settings.manage');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}
$file = $_FILES['package'] ?? null;
if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
    || (int) ($file['size'] ?? 0) < 2 || (int) $file['size'] > 52_428_800) {
    http_response_code(400);
    exit('فایل بسته سئو انتخاب نشده یا اندازه آن مجاز نیست (حداکثر ۵۰ مگابایت).');
}
try {
    $raw = file_get_contents($file['tmp_name']);
    if (!is_string($raw) || strlen($raw) !== (int) $file['size']) {
        throw new RuntimeException('خواندن فایل بسته سئو کامل نشد.');
    }
    $package = json_decode($raw, true, 96, JSON_THROW_ON_ERROR);
    if (!is_array($package)) throw new InvalidArgumentException('ساختار بسته سئو معتبر نیست.');
    $pdo = cms_auth_db();
    $pdo->beginTransaction();
    try {
        if (!cms_authorization_lock_permission($pdo, (int) $user['id'], 'settings.manage')) {
            $pdo->rollBack();
            http_response_code(403);
            exit('اجازه ورود اطلاعات سئو در این حساب لغو شده است.');
        }
        $count = cms_seo_import_package($pdo, $package);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    header('Location: ' . CMS_BASE_PATH . '/admin/seo.php?imported=' . $count, true, 303);
    exit;
} catch (Throwable $exception) {
    error_log('SEO package import failed: ' . $exception->getMessage());
    http_response_code($exception instanceof InvalidArgumentException ? 400 : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo $exception instanceof InvalidArgumentException
        ? $exception->getMessage()
        : 'ورود بسته سئو کامل نشد. گزارش خطا در گزارش PHP ثبت شده است.';
}
