<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/media_repository.php';

cms_admin_security_headers();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('Vary: Cookie');

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
cms_require_permission('content.manage');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        http_response_code(403);
        echo json_encode(['error' => 'درخواست معتبر نیست.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $id = $_POST['id'] ?? null;
    if (($_POST['action'] ?? null) !== 'publish' || !is_string($id)
        || !cms_media_public_id_is_valid($id)) {
        http_response_code(400);
        echo json_encode(['error' => 'تصویر انتخاب‌شده معتبر نیست.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        if (!cms_media_repository_update_visibility(cms_auth_db(), $id, 'public')) {
            http_response_code(404);
            echo json_encode(['error' => 'تصویر در کتابخانه پیدا نشد.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode([
            'url' => CMS_BASE_PATH . '/media.php?id=' . rawurlencode($id),
            'visibility' => 'public',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $exception) {
        error_log('CMS media picker publish failed: ' . $exception->getCode());
        http_response_code(500);
        echo json_encode(['error' => 'آماده‌سازی تصویر انجام نشد.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

try {
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
    $page = is_int($page) && $page > 0 ? min($page, 100000) : 1;
    $filters = cms_media_repository_filters($_GET['q'] ?? '', $_GET['type'] ?? '', '');
    $pdo = cms_auth_db();
    $total = cms_media_repository_count($pdo, $filters);
    $perPage = 36;
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $totalPages);
    $items = cms_media_repository_list($pdo, $page, $perPage, $filters);
    $result = [
        'items' => array_map(static fn (array $item): array => [
            'id' => (string) $item['public_id'],
            'name' => (string) $item['original_name'],
            'mime_type' => (string) $item['mime_type'],
            'alt_text' => (string) $item['alt_text'],
            'width' => (int) $item['width'],
            'height' => (int) $item['height'],
            'visibility' => (string) ($item['visibility'] ?? 'private'),
            'url' => CMS_BASE_PATH . (($item['visibility'] ?? 'private') === 'public' ? '/media.php?id=' : '/admin/media-file.php?id=') . rawurlencode((string) $item['public_id']),
        ], $items),
        'page' => $page,
        'total_pages' => $totalPages,
        'total' => $total,
    ];
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException) {
    http_response_code(400);
    echo json_encode(['error' => 'فیلترهای کتابخانه رسانه معتبر نیستند.'], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    error_log('CMS media picker failed: ' . $exception->getCode());
    http_response_code(500);
    echo json_encode(['error' => 'دریافت کتابخانه رسانه انجام نشد.'], JSON_UNESCAPED_UNICODE);
}
