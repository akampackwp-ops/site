<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';

$isAjax = cms_admin_is_ajax_request();
require_once dirname(__DIR__) . '/app/admin_ajax.php';

cms_admin_security_headers();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('content.manage');
$isAjax = cms_admin_is_ajax_request();
if ($_GET !== []) {
    if ($isAjax) cms_admin_json_response(false, 'درخواست تغییر وضعیت محتوا معتبر نیست.', 400);
    http_response_code(400);
    exit('درخواست تغییر وضعیت محتوا نباید پارامتر نشانی داشته باشد.');
}
if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log(
        'content_management_csrf_rejected',
        (string) $actor['username'],
        filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
    );
    if ($isAjax) cms_admin_json_response(false, 'درخواست معتبر نیست.', 403);
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}

$allowedFields = ['csrf', 'public_id', 'content_type', 'expected_hash', 'action'];
if (array_diff(array_keys($_POST), $allowedFields) !== []) {
    if ($isAjax) cms_admin_json_response(false, 'فیلدهای درخواست معتبر نیستند.', 400);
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
    || !is_string($action) || !in_array($action, ['archive', 'restore', 'publish', 'unpublish'], true)) {
    if ($isAjax) cms_admin_json_response(false, 'اطلاعات تغییر وضعیت محتوا معتبر نیست.', 400);
    http_response_code(400);
    exit('اطلاعات تغییر وضعیت محتوا معتبر نیست.');
}

try {
    $pdo = cms_auth_db();
} catch (Throwable $exception) {
    error_log('CMS content status database connection failed: ' . get_class($exception));
    if ($isAjax) cms_admin_json_response(false, 'ارتباط با پایگاه داده برقرار نشد.', 500);
    throw $exception;
}
try {
    if (in_array($action, ['publish', 'unpublish'], true)) {
        $item = cms_content_repository_find($pdo, $id);
        $expectedStatus = $action === 'publish' ? 'draft' : 'published';
        $targetStatus = $action === 'publish' ? 'published' : 'draft';
        if (!is_array($item) || $item['content_type'] !== $type
            || $item['status'] !== $expectedStatus
            || !hash_equals((string) $item['source_hash'], $hash)) {
            throw new RuntimeException('Content status changed or the source version is stale.');
        }
        if ($action === 'publish') {
            $document = $item['source_document']['content'] ?? null;
            if (!is_array($document)) {
                throw new InvalidArgumentException('ساختار محتوای ذخیره‌شده معتبر نیست.');
            }
            cms_content_render_document($document);
        }
        cms_content_repository_set_publish_state(
            $pdo,
            (int) $actor['id'],
            $id,
            $type,
            $hash,
            $expectedStatus,
            $targetStatus
        );
    } else {
        $expectedStatus = $action === 'archive' ? 'draft' : 'archived';
        $targetStatus = $action === 'archive' ? 'archived' : 'draft';
        cms_content_repository_set_archive_state(
            $pdo,
            (int) $actor['id'],
            $id,
            $type,
            $hash,
            $expectedStatus,
            $targetStatus
        );
    }
} catch (InvalidArgumentException $exception) {
    if ($isAjax) cms_admin_json_response(false, 'درخواست تغییر وضعیت معتبر نیست.', 400);
    http_response_code(400);
    exit('درخواست تغییر وضعیت معتبر نیست.');
} catch (PDOException $exception) {
    error_log('CMS content status database operation failed: ' . $exception->getCode());
    if ($isAjax) cms_admin_json_response(false, 'تغییر وضعیت محتوا انجام نشد.', 500);
    http_response_code(500);
    exit('تغییر وضعیت محتوا انجام نشد.');
} catch (RuntimeException $exception) {
    if ($isAjax) cms_admin_json_response(false, 'وضعیت یا نسخه محتوا تغییر کرده است؛ فهرست را دوباره بارگذاری کنید.', 409);
    http_response_code(409);
    exit('وضعیت یا نسخه محتوا تغییر کرده است؛ فهرست را دوباره بارگذاری کنید.');
} catch (Throwable $exception) {
    error_log('CMS content status transition failed: ' . $exception->getCode());
    if ($isAjax) cms_admin_json_response(false, 'تغییر وضعیت محتوا انجام نشد.', 500);
    http_response_code(500);
    exit('تغییر وضعیت محتوا انجام نشد.');
}

// Publication is handled by the content repository, which now builds the
// Persian source, mirrors locale shells, and queues translation work together.
// A withdrawal still needs to remove the public source and its locale mirrors.
if ($action !== 'publish' && function_exists('cms_multilingual_build_source_entry')) {
    try {
        cms_multilingual_build_source_entry($pdo, $id);
        if (function_exists('cms_multilingual_build_source_archive')) {
            cms_multilingual_build_source_archive($pdo);
        }
        if (function_exists('cms_multilingual_build_locale_map')) {
            cms_multilingual_build_locale_map($pdo);
        }
    } catch (Throwable $exception) {
        error_log('CMS multilingual published HTML refresh after status change failed: ' . $exception->getMessage());
    }
}

$event = match ($action) {
    'archive' => 'content_archived',
    'restore' => 'content_restored',
    'publish' => 'content_published',
    'unpublish' => 'content_unpublished',
};
$notice = match ($action) {
    'archive' => 'archived',
    'restore' => 'restored',
    'publish' => 'published',
    'unpublish' => 'unpublished',
};
cms_security_audit_log(
    $event,
    (string) $actor['username'],
    filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
);
if (!$isAjax) cms_content_admin_flash_set($_SESSION, $notice);
if ($isAjax) {
    cms_admin_json_response(true, 'وضعیت محتوا تغییر کرد.', 200, [
        'id' => $id,
        'action' => $action,
        'status' => $targetStatus,
    ]);
}
$listPath = $type === 'page' ? 'pages.php' : 'articles.php';
header('Location: ' . CMS_BASE_PATH . '/admin/' . $listPath, true, 303);
exit;
