<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/content_renderer.php';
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
    if ($isAjax) cms_admin_json_response(false, 'درخواست عملیات محتوا معتبر نیست.', 400);
    http_response_code(400);
    exit('درخواست عملیات محتوا نباید پارامتر نشانی داشته باشد.');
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

$allowedFields = ['csrf', 'content_type', 'delete_one', 'duplicate_one', 'bulk_action', 'selected_ids', 'source_hash', 'return_q', 'return_status', 'return_page', 'return_category'];
if (array_diff(array_keys($_POST), $allowedFields) !== []) {
    if ($isAjax) cms_admin_json_response(false, 'فیلدهای درخواست معتبر نیستند.', 400);
    http_response_code(400);
    exit('فیلدهای درخواست معتبر نیستند.');
}

$type = $_POST['content_type'] ?? null;
$singleId = $_POST['delete_one'] ?? null;
$duplicateId = $_POST['duplicate_one'] ?? null;
$bulkAction = $_POST['bulk_action'] ?? null;
$selectedIds = $_POST['selected_ids'] ?? [];
$hashes = $_POST['source_hash'] ?? [];
if (!is_string($type) || !cms_content_json_type_is_valid($type)
    || !is_array($hashes) || count($hashes) > 100
    || !is_array($selectedIds) || !array_is_list($selectedIds)) {
    if ($isAjax) cms_admin_json_response(false, 'اطلاعات عملیات محتوا معتبر نیست.', 400);
    http_response_code(400);
    exit('اطلاعات عملیات محتوا معتبر نیست.');
}

if (is_string($singleId) && $singleId !== '' && $duplicateId === null) {
    $action = 'delete';
    $ids = [$singleId];
} elseif (is_string($duplicateId) && $duplicateId !== '' && $singleId === null) {
    $action = 'duplicate';
    $ids = [$duplicateId];
} else {
    $action = is_string($bulkAction) ? $bulkAction : '';
    $ids = $selectedIds;
    if (!in_array($action, ['delete', 'archive', 'restore', 'publish'], true)
        || !is_array($ids) || $ids === [] || count($ids) > 100) {
        if ($isAjax) cms_admin_json_response(false, 'عملیات گروهی یا موارد انتخاب‌شده معتبر نیستند.', 400);
        http_response_code(400);
        exit('عملیات گروهی یا موارد انتخاب‌شده معتبر نیستند.');
    }
}

$uniqueIds = [];
foreach ($ids as $id) {
    if (!is_string($id) || !cms_content_json_id_is_valid($id) || isset($uniqueIds[$id])) {
        if ($isAjax) cms_admin_json_response(false, 'شناسه یکی از موارد انتخاب‌شده معتبر نیست.', 400);
        http_response_code(400);
        exit('شناسه یکی از موارد انتخاب‌شده معتبر نیست.');
    }
    $uniqueIds[$id] = true;
}
foreach ($hashes as $hashId => $hashValue) {
    if (!is_string($hashId) || !cms_content_json_id_is_valid($hashId)
        || !is_string($hashValue)
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $hashValue) !== 1) {
        if ($isAjax) cms_admin_json_response(false, 'نسخه یکی از موارد فهرست معتبر نیست.', 400);
        http_response_code(400);
        exit('نسخه یکی از موارد فهرست معتبر نیست.');
    }
}
foreach (array_keys($uniqueIds) as $id) {
    if (!array_key_exists($id, $hashes)) {
        if ($isAjax) cms_admin_json_response(false, 'نسخه یکی از موارد انتخاب‌شده موجود نیست.', 400);
        http_response_code(400);
        exit('نسخه یکی از موارد انتخاب‌شده موجود نیست.');
    }
}

$returnSearch = $_POST['return_q'] ?? '';
$returnStatus = $_POST['return_status'] ?? 'all';
$returnPageValue = $_POST['return_page'] ?? '1';
if (!is_string($returnSearch) || preg_match('//u', $returnSearch) !== 1
    || (function_exists('mb_strlen') ? mb_strlen($returnSearch, 'UTF-8') : strlen($returnSearch)) > 120
    || preg_match('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/', $returnSearch) === 1
    || !is_string($returnStatus) || !in_array($returnStatus, ['all', 'draft', 'published', 'archived'], true)
    || !is_string($returnPageValue)
    || preg_match('/\\A[1-9][0-9]{0,5}\\z/D', $returnPageValue) !== 1
    || (int) $returnPageValue > 33334) {
    if ($isAjax) cms_admin_json_response(false, 'فیلتر بازگشت به فهرست معتبر نیست.', 400);
    http_response_code(400);
    exit('فیلتر بازگشت به فهرست معتبر نیست.');
}
$returnSearch = trim($returnSearch);
$returnPage = (int) $returnPageValue;
$returnCategoryValue = $_POST['return_category'] ?? '0';
if (!is_string($returnCategoryValue)
    || preg_match('/\\A(?:0|[1-9][0-9]{0,18})\\z/D', $returnCategoryValue) !== 1
    || ($type !== 'article' && $returnCategoryValue !== '0')) {
    if ($isAjax) cms_admin_json_response(false, 'دسته‌بندی بازگشت معتبر نیست.', 400);
    http_response_code(400);
    exit('دسته‌بندی بازگشت معتبر نیست.');
}
$returnCategory = (int) $returnCategoryValue;

try {
    $pdo = cms_auth_db();
} catch (Throwable $exception) {
    error_log('CMS content list database connection failed: ' . get_class($exception));
    if ($isAjax) cms_admin_json_response(false, 'ارتباط با پایگاه داده برقرار نشد.', 500);
    throw $exception;
}
$completed = 0;
$completedIds = [];
$createdCopies = [];
$skipped = 0;
$remoteIp = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null;

foreach (array_keys($uniqueIds) as $id) {
    try {
        $item = cms_content_repository_find($pdo, $id);
        if (!is_array($item) || $item['content_type'] !== $type
            || !hash_equals((string) $item['source_hash'], $hashes[$id])) {
            throw new RuntimeException('Content version changed.');
        }

        if ($action === 'duplicate') {
            if ($type === 'article') {
                cms_content_admin_require_category_schema($pdo, $actor);
            }
            $copyTitle = trim((string) $item['title']) . ' (کپی)';
            if ((function_exists('mb_strlen') ? mb_strlen($copyTitle, 'UTF-8') : strlen($copyTitle)) > 360) {
                $copyTitle = (function_exists('mb_substr') ? mb_substr(trim((string) $item['title']), 0, 350, 'UTF-8') : substr(trim((string) $item['title']), 0, 350)) . ' (کپی)';
            }
            $baseSlug = cms_content_slug_from_title($copyTitle);
            if ($baseSlug === '') $baseSlug = 'copy';
            if (strlen($baseSlug) > 175) $baseSlug = rtrim(substr($baseSlug, 0, 175), '-');
            $slug = $baseSlug;
            $suffix = 2;
            $slugExists = $pdo->prepare('SELECT 1 FROM content_items WHERE content_type = :content_type AND slug = :slug LIMIT 1');
            while (true) {
                $slugExists->execute(['content_type' => $type, 'slug' => $slug]);
                if ($slugExists->fetchColumn() === false) break;
                $tail = '-' . $suffix++;
                $slug = rtrim(substr($baseSlug, 0, 190 - strlen($tail)), '-') . $tail;
                if ($suffix > 10000) throw new RuntimeException('A unique draft address could not be generated.');
            }
            $document = $item['source_document']['content'];
            unset($document['featured_image']);
            $document['title'] = $copyTitle;
            $categoryIds = $type === 'article'
                ? cms_content_category_ids_for_item($pdo, (int) $item['id'])
                : [];
            $copy = cms_content_repository_create($pdo, (int) $actor['id'], [
                'content_type' => $type,
                'title' => $copyTitle,
                'slug' => $slug,
                'excerpt' => (string) ($item['excerpt'] ?? ''),
                'seo_keyword' => '',
                'seo_title' => '',
                'seo_description' => '',
                'robots' => null,
                'category_ids' => $categoryIds,
            ], $document, 'draft');
            cms_security_audit_log('content_draft_duplicated', (string) $actor['username'], $remoteIp);
            $completedIds[] = (string) $copy['public_id'];
            $createdRow = cms_content_repository_find($pdo, (string) $copy['public_id']);
            if (!is_array($createdRow)) throw new RuntimeException('Created draft could not be reloaded.');
            $createdCopies[] = [
                'public_id' => (string) $copy['public_id'],
                'title' => (string) $copy['title'],
                'source_hash' => (string) $copy['source_hash'],
                'status_form_id' => 'content-status-' . substr(hash('sha256', (string) $copy['public_id']), 0, 20),
                'updated_at' => (string) ($createdRow['updated_at'] ?? ''),
            ];
        } elseif ($action === 'delete') {
            cms_content_repository_delete($pdo, (int) $actor['id'], $id, $type, $hashes[$id]);
            // The deleted source row is now absent, so the source builder purges
            // its old Persian HTML; rebuilding the archive then mirrors the clean
            // published tree into every enabled locale without translating it.
            if (function_exists('cms_multilingual_build_source_entry')) {
                try {
                    cms_multilingual_build_source_entry($pdo, $id);
                    if (function_exists('cms_multilingual_build_source_archive')) {
                        cms_multilingual_build_source_archive($pdo);
                    }
                } catch (Throwable $exception) {
                    error_log('CMS multilingual HTML cleanup after content deletion failed: ' . $exception->getMessage());
                }
            }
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
            if (function_exists('cms_multilingual_build_source_entry')) {
                try {
                    cms_multilingual_build_source_entry($pdo, $id);
                    if (function_exists('cms_multilingual_build_source_archive')) {
                        cms_multilingual_build_source_archive($pdo);
                    }
                } catch (Throwable $exception) {
                    error_log('CMS multilingual HTML build after bulk publication failed: ' . $exception->getMessage());
                }
            }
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
        if ($action !== 'duplicate') $completedIds[] = $id;
    } catch (Throwable $exception) {
        $skipped++;
        error_log('CMS content list action failed: ' . $exception->getMessage());
    }
}

if ($completed === 0) {
    if ($isAjax) cms_admin_json_response(false, 'هیچ موردی تغییر نکرد؛ ممکن است وضعیت یا نسخه محتوا عوض شده باشد.', 409, ['completed' => 0, 'skipped' => $skipped]);
    http_response_code(409);
    exit('هیچ موردی تغییر نکرد؛ ممکن است وضعیت یا نسخه محتوا عوض شده باشد. فهرست را تازه‌سازی کنید.');
}

$notice = $action === 'delete' && $singleId !== null
    ? 'deleted'
    : ($action === 'duplicate' ? 'duplicated' : ($skipped > 0 ? 'bulk_partial' : ($action === 'delete' ? 'deleted' : 'bulk_completed')));
if ($isAjax) {
    if ($action === 'duplicate') {
        $copies = array_map(static function (array $copy): array {
            return [
                'public_id' => $copy['public_id'],
                'title' => $copy['title'],
                'source_hash' => $copy['source_hash'],
                'status_form_id' => $copy['status_form_id'],
                'datetime' => cms_content_admin_tehran_datetime($copy['updated_at']),
            ];
        }, $createdCopies);
        cms_admin_json_response(true, 'کپی برگه ساخته شد.', 200, ['action' => $action, 'completed' => $completed, 'skipped' => $skipped, 'ids' => $completedIds, 'copies' => $copies]);
    }
    cms_admin_json_response(true, 'عملیات محتوا انجام شد.', 200, ['action' => $action, 'completed' => $completed, 'skipped' => $skipped, 'ids' => $completedIds, 'deleted' => $action === 'delete']);
}
if (!$isAjax) cms_content_admin_flash_set($_SESSION, $notice);
if ($isAjax) {
    cms_admin_json_response(true, $action === 'delete' ? 'حذف انجام شد.' : 'عملیات محتوا انجام شد.', 200, [
        'action' => $action,
        'ids' => array_keys($uniqueIds),
        'completed' => $completed,
        'skipped' => $skipped,
    ]);
}
$listPath = $type === 'page' ? 'pages.php' : 'articles.php';
$returnUrl = CMS_BASE_PATH . '/admin/' . $listPath . '?' . http_build_query([
    'q' => $returnSearch,
    'status' => $returnStatus,
    'page' => $returnPage,
    'category' => $returnCategory > 0 ? $returnCategory : null,
]);
header('Location: ' . $returnUrl, true, 303);
exit;
