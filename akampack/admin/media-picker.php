<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/media_repository.php';

cms_admin_security_headers();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('Vary: Cookie');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}
cms_require_permission('content.manage');

try {
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
    $page = is_int($page) && $page > 0 ? min($page, 100000) : 1;
    $filters = cms_media_repository_filters($_GET['q'] ?? '', $_GET['type'] ?? '');
    $pdo = cms_auth_db();
    $total = cms_media_repository_count($pdo, $filters);
    $perPage = 36;
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $totalPages);
    $items = cms_media_repository_list($pdo, $page, $perPage, $filters);
    $items = array_values(array_filter($items, static fn (array $item): bool => in_array((string) $item['mime_type'], ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'], true)));
    $result = [
        'items' => array_map(static fn (array $item): array => [
            'id' => (string) $item['public_id'],
            'name' => (string) $item['original_name'],
            'mime_type' => (string) $item['mime_type'],
            'alt_text' => (string) $item['alt_text'],
            'width' => $item['width'] === null ? null : (int) $item['width'],
            'height' => $item['height'] === null ? null : (int) $item['height'],
            'url' => CMS_BASE_PATH . '/media.php?id=' . rawurlencode((string) $item['public_id']),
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
