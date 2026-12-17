<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/media_repository.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
$mediaViewer = cms_require_login();
if (!cms_user_has_permission((int) $mediaViewer['id'], 'media.manage')
    && !cms_user_has_permission((int) $mediaViewer['id'], 'content.manage')) {
    http_response_code(403);
    exit('اجازه مشاهده این تصویر را ندارید.');
}
$id = $_GET['id'] ?? null;
if (!is_string($id) || !cms_media_public_id_is_valid($id)) {
    http_response_code(404);
    exit;
}
$item = cms_media_repository_find(cms_auth_db(), $id);
if ($item === null || !in_array($item['mime_type'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(404);
    exit;
}
try {
    $path = cms_media_resolve_stored_file((string) $item['stored_name']);
    $info = @lstat($path);
    if (!is_array($info) || (($info['mode'] & 0170000) !== 0100000)
        || (int) $info['size'] !== (int) $item['file_size']) {
        throw new RuntimeException('Media file integrity check failed.');
    }
} catch (Throwable) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $item['mime_type']);
header('Content-Length: ' . (int) $item['file_size']);
header('Content-Disposition: inline; filename="media-' . $id . '"');
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        http_response_code(404);
        exit;
    }
    fpassthru($handle);
    fclose($handle);
}
