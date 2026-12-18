<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/content_renderer.php';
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

$allowedFields = ['csrf', 'content_type', 'delete_one', 'bulk_action', 'selected_ids', 'source_hash'];
if (array_diff(array_keys($_POST), $allowedFields) !== []) {
    http_response_code(400);
    exit('فیلدهای درخواست معتبر نیستند.');
}

$type = $_POST['content_type'] ?? null;
$singleId = $_POST['delete_one'] ?? null;
$bulkAction = $_POST['bulk_action'] ?? null;
$selectedIds = $_POST['selected_ids'] ?? [];
$hashes = $_POST['source_hash'] ?? [];
if (!is_string($type) || !cms_content_json_type_is_valid($type)
    || !is_array($hashes)) {
    http_response_code(400);
    exit('اطلاعات عملیات محتوا معتبر نیست.');
}

if (is_string($singleId) && $singleId !== '') {
    $action = 'delete';
    $ids = [$singleId];
} else {
    $action = is_string($bulkAction) ? $bulkAction : '';
    $ids = $selectedIds;
    if (!in_array($action, ['delete', 'archive', 'restore', 'publish'], true)
        || !is_array($ids) || $ids === [] || count($ids) > 100) {
        http_response_code(400);
        exit('عملیات گروهی یا موارد انتخاب‌شده معتبر نیستند.');
    }
}

$uniqueIds = [];
foreach ($ids as $id) {
    if (!is_string($id) || !cms_content_json_id_is_valid($id) || isset($uniqueIds[$id])) {
        http_response_code(400);
        exit('شناسه یکی از موارد انتخاب‌شده معتبر نیست.');
    }
    $uniqueIds[$id] = true;
    if (!isset($hashes[$id]) || !is_string($hashes[$id])
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $hashes[$id]) !== 1) {
        http_response_code(400);
        exit('نسخه یکی از موارد انتخاب‌شده معتبر نیست.');
    }
}

$pdo = cms_auth_db();
$completed = 0;
$skipped = 0;
$remoteIp = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null;

foreach (array_keys($uniqueIds) as $id) {
    try {
        $item = cms_content_repository_find($pdo, $id);
        if (!is_array($item) || $item['content_type'] !== $type
            || !hash_equals((string) $item['source_hash'], $hashes[$id])) {
            throw new RuntimeException('Content version changed.');
        }

        if ($action === 'delete') {
            cms_content_repository_delete($pdo, (int) $actor['id'], $id, $type, $hashes[$id]);
            cms_security_audit_log('content_deleted', (string) $actor['username'], $remoteIp);
        } elseif ($action === 'publish') {
            if ($item['status'] !== 'draft') {
                throw new RuntimeException('Only drafts can be published from the list.');
            }
            cms_content_render_document($item['source_document']['content']);
            cms_content_repository_set_publish_state(
                $pdo,
                (int) $actor['id'],
                $id,
                $type,
                $hashes[$id],
                'draft',
                'published'
            );
            cms_security_audit_log('content_bulk_action', (string) $actor['username'], $remoteIp);
        } elseif ($action === 'archive' || $action === 'restore') {
            $expectedStatus = $action === 'archive' ? 'draft' : 'archived';
            $targetStatus = $action === 'archive' ? 'archived' : 'draft';
            if ($item['status'] !== $expectedStatus) {
                throw new RuntimeException('Content status does not match the requested action.');
            }
            cms_content_repository_set_archive_state(
                $pdo,
                (int) $actor['id'],
                $id,
                $type,
                $hashes[$id],
                $expectedStatus,
                $targetStatus
            );
            cms_security_audit_log('content_bulk_action', (string) $actor['username'], $remoteIp);
        }
        $completed++;
    } catch (Throwable $exception) {
        $skipped++;
        error_log('CMS content list action failed: ' . $exception->getMessage());
    }
}

if ($completed === 0) {
    http_response_code(409);
    exit('هیچ موردی تغییر نکرد؛ ممکن است وضعیت یا نسخه محتوا عوض شده باشد. فهرست را تازه‌سازی کنید.');
}

$notice = $action === 'delete' && $singleId !== null
    ? 'deleted'
    : ($skipped > 0 ? 'bulk_partial' : ($action === 'delete' ? 'deleted' : 'bulk_completed'));
cms_content_admin_flash_set($_SESSION, $notice);
$listPath = $type === 'page' ? 'pages.php' : 'articles.php';
header('Location: ' . CMS_BASE_PATH . '/admin/' . $listPath, true, 303);
exit;
