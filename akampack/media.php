<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/media_repository.php';

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    http_response_code(503);
    exit;
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

$id = $_GET['id'] ?? null;
if (!is_string($id) || !cms_media_public_id_is_valid($id)) {
    http_response_code(404);
    exit;
}

try {
    $item = cms_media_repository_find(cms_db($config), $id);
    if ($item === null || ($item['visibility'] ?? 'private') !== 'public' || !in_array($item['mime_type'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(404);
        exit;
    }
    $path = cms_media_resolve_stored_file((string) $item['stored_name']);
    $info = @lstat($path);
    if (!is_array($info) || (($info['mode'] & 0170000) !== 0100000)
        || (int) $info['size'] !== (int) $item['file_size']) {
        throw new RuntimeException('Media integrity check failed.');
    }
} catch (Throwable) {
    http_response_code(404);
    exit;
}

$etag = '"' . hash('sha256', $id . ':' . (string) $item['stored_name'] . ':' . (string) $item['file_size']) . '"';
header('Content-Type: ' . $item['mime_type']);
header('Content-Length: ' . (int) $item['file_size']);
header('Content-Disposition: inline; filename="media-' . $id . '"');
header('Cache-Control: public, max-age=0, must-revalidate');
header('ETag: ' . $etag);
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-site');
header("Content-Security-Policy: default-src 'none'; sandbox");
if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    header_remove('Content-Length');
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        http_response_code(404);
        exit;
    }
    fpassthru($handle);
    fclose($handle);
}
