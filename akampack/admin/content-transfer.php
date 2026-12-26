<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/content_transfer_export.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    exit('برای دریافت فایل خروجی، درخواست POST لازم است.');
}
$requestContentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
if ($requestContentType !== 'application/x-www-form-urlencoded' || $_FILES !== []) {
    http_response_code(415);
    header('Content-Type: text/plain; charset=utf-8');
    exit('نوع بدنه درخواست خروجی معتبر نیست؛ ارسال فایل مجاز نیست.');
}

if ($_GET !== []) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    exit('پارامترهای نشانی درخواست خروجی مجاز نیستند.');
}

$actor = cms_require_permission('content.manage');
$allowedFields = ['csrf', 'content_type', 'public_id'];
if (array_diff(array_keys($_POST), $allowedFields) !== []
    || array_diff($allowedFields, array_keys($_POST)) !== []) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    exit('فیلدهای درخواست خروجی معتبر نیستند.');
}
if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log(
        'content_management_csrf_rejected',
        (string) $actor['username'],
        filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
    );
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.');
}

$type = $_POST['content_type'];
$publicId = $_POST['public_id'];
if (!is_string($type) || !in_array($type, ['page', 'article'], true)
    || !is_string($publicId) || !cms_content_json_id_is_valid($publicId)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    exit('نوع یا شناسه محتوای درخواستی معتبر نیست.');
}

try {
    $pdo = cms_auth_db();
    $item = cms_content_repository_find($pdo, $publicId);
    if ($item === null || ($item['content_type'] ?? null) !== $type) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit('محتوا در این بخش پیدا نشد.');
    }

    $json = cms_content_transfer_build_envelope($pdo, $item);
    $filename = 'kaveh-' . $type . '-' . $publicId . '.json';

    if (headers_sent()) {
        throw new RuntimeException('Download response headers were already sent.');
    }
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($json));
    header('Content-Transfer-Encoding: binary');
    header('Cache-Control: no-store, private, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    echo $json;
    exit;
} catch (CmsContentTransferExportException $exception) {
    http_response_code(422);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    echo cms_content_transfer_export_error_report($exception->errors);
    exit;
} catch (Throwable $exception) {
    error_log('CMS content transfer export failed: ' . get_class($exception) . ': ' . $exception->getMessage());
    $errors = [[
        'code' => 'export.source_unavailable',
        'path' => '$',
        'message' => 'محتوای مبدأ یا اطلاعات ذخیره‌سازی آن قابل خواندن نیست.',
        'action' => 'وضعیت محتوا و فضای ذخیره‌سازی را بررسی کنید؛ سپس گزارش خطای سرور را برای پشتیبانی ارسال کنید.',
    ]];
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    echo cms_content_transfer_export_error_report($errors);
    exit;
}
