<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('content.manage');
if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log(
        'content_management_csrf_rejected',
        (string) $actor['username'],
        filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
    );
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}

$allowedFields = ['csrf', 'public_id', 'content_type', 'expected_hash', 'action'];
if (array_diff(array_keys($_POST), $allowedFields) !== []) {
    http_response_code(400);
    exit('فیلدهای درخواست معتبر نیستند.');
}

$id = $_POST['public_id'] ?? null;
$type = $_POST['content_type'] ?? null;
$hash = $_POST['expected_hash'] ?? null;
$action = $_POST['action'] ?? null;
if (!is_string($id) || !cms_content_json_id_is_valid($id)
    || !is_string($type) || !cms_content_json_type_is_valid($type)
    || !is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1
    || !is_string($action) || !in_array($action, ['archive', 'restore'], true)) {
    http_response_code(400);
    exit('اطلاعات تغییر وضعیت محتوا معتبر نیست.');
}

$expectedStatus = $action === 'archive' ? 'draft' : 'archived';
$targetStatus = $action === 'archive' ? 'archived' : 'draft';
try {
    cms_content_repository_set_archive_state(
        cms_auth_db(),
        $id,
        $type,
        $hash,
        $expectedStatus,
        $targetStatus
    );
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    exit('درخواست تغییر وضعیت معتبر نیست.');
} catch (PDOException $exception) {
    error_log('CMS content status database operation failed: ' . $exception->getCode());
    http_response_code(500);
    exit('تغییر وضعیت محتوا انجام نشد.');
} catch (RuntimeException $exception) {
    http_response_code(409);
    exit('وضعیت یا نسخه محتوا تغییر کرده است؛ فهرست را دوباره بارگذاری کنید.');
} catch (Throwable $exception) {
    error_log('CMS content status transition failed: ' . $exception->getCode());
    http_response_code(500);
    exit('تغییر وضعیت محتوا انجام نشد.');
}

$event = $action === 'archive' ? 'content_archived' : 'content_restored';
$notice = $action === 'archive' ? 'archived' : 'restored';
cms_security_audit_log(
    $event,
    (string) $actor['username'],
    filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
);
cms_content_admin_flash_set($_SESSION, $notice);
$listPath = $type === 'page' ? 'pages.php' : 'articles.php';
header('Location: ' . CMS_BASE_PATH . '/admin/' . $listPath, true, 303);
exit;
