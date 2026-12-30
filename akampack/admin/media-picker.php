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
$pickerActor = cms_require_login();
if (!cms_user_has_permission((int) $pickerActor['id'], 'content.manage')
    && !cms_user_has_permission((int) $pickerActor['id'], 'media.manage')) {
    http_response_code(403);
    exit('اجازه دسترسی به کتابخانه رسانه را ندارید.');
}

$queryKeys = array_keys($_GET);
if (array_diff($queryKeys, ['page', 'mime_type', 'search']) !== []) {
    http_response_code(400);
    echo json_encode(['error' => 'پارامترهای درخواست معتبر نیستند.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$mimeTypeInput = $_GET['mime_type'] ?? '';
if (!is_string($mimeTypeInput)
    || !in_array($mimeTypeInput, ['', 'image', 'video'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'فیلتر نوع رسانه معتبر نیست.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$searchInput = $_GET['search'] ?? '';
if (!is_string($searchInput)
    || preg_match('//u', $searchInput) !== 1
    || preg_match('/[\\x00-\\x1F\\x7F]/', $searchInput) === 1
    || strlen($searchInput) > 200) {
    http_response_code(400);
    echo json_encode(['error' => 'عبارت جست‌وجو معتبر یا بیش از حد طولانی است.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$searchInput = trim($searchInput);

$pageInput = $_GET['page'] ?? '1';
if ((!is_string($pageInput) && !is_int($pageInput))
    || preg_match('/\\A[1-9][0-9]{0,5}\\z/D', (string) $pageInput) !== 1) {
    http_response_code(400);
    echo json_encode(['error' => 'شماره صفحه معتبر نیست.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $page = min((int) $pageInput, 100000);
    $pdo = cms_auth_db();
    $filters = ['search' => $searchInput, 'mime_type' => $mimeTypeInput !== '' ? $mimeTypeInput : 'supported'];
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
            'alt_text' => trim((string) $item['alt_text']) !== ''
                ? (string) $item['alt_text']
                : (str_starts_with((string) $item['mime_type'], 'image/')
                    ? pathinfo((string) $item['original_name'], PATHINFO_FILENAME)
                    : ''),
            'width' => $item['width'] === null ? null : (int) $item['width'],
            'height' => $item['height'] === null ? null : (int) $item['height'],
            'url' => cms_media_public_url($item),
            'media_url' => rtrim((string) CMS_BASE_PATH, '/') . '/media.php?id=' . rawurlencode((string) $item['public_id']),
        ], $items),
        'page' => $page,
        'total_pages' => $totalPages,
        'total' => $total,
    ];
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    $diagnostic = [
        'type' => get_class($exception),
        'message' => $exception->getMessage(),
        'file' => $exception->getFile(),
        'line' => $exception->getLine(),
        'trace' => $exception->getTraceAsString(),
    ];
    $diagnosticJson = json_encode($diagnostic, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    error_log('CMS media picker failed: ' . ($diagnosticJson !== false ? $diagnosticJson : '{"type":"diagnostic_encoding_failed"}'));
    http_response_code(500);
    echo json_encode(['error' => 'دریافت کتابخانه رسانه انجام نشد.'], JSON_UNESCAPED_UNICODE);
}
