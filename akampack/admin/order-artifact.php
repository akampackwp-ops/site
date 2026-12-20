<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/order_chatgpt.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
cms_require_permission('settings.manage');

$module = $_GET['module'] ?? '';
$orderId = $_GET['order_id'] ?? '';
$name = $_GET['name'] ?? '';
if (!is_string($module) || !is_string($orderId) || !is_string($name)
    || $module !== 'google_reports' || !cms_order_chatgpt_id_valid($orderId)) {
    http_response_code(404);
    exit;
}

try {
    cms_order_chatgpt_storage_bootstrap();
    $order = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', $module, $orderId));
    $metadata = is_array($order['artifacts'] ?? null) ? $order['artifacts'] : [];
    $allowed = null;
    foreach ($metadata as $item) {
        if (is_array($item) && ($item['name'] ?? '') === $name) {
            $allowed = $item;
            break;
        }
    }
    if (!is_array($allowed)) {
        http_response_code(404);
        exit;
    }
    $path = cms_order_chatgpt_artifact_path($module, $orderId, $name);
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        http_response_code(404);
        exit;
    }
    $root = realpath(cms_order_chatgpt_private_root() . '/artifacts/' . $module . '/' . $orderId);
    $real = realpath($path);
    if ($root === false || $real === false || !str_starts_with($real, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
        http_response_code(404);
        exit;
    }
    clearstatcache(true, $path);
    $before = @lstat($path);
    if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000) || is_link($path)
        || !is_int($before['size'] ?? null) || $before['size'] < 1 || $before['size'] > 131072
        || $before['size'] !== (int) ($allowed['size'] ?? -1)) {
        http_response_code(404);
        exit;
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) {
        http_response_code(404);
        exit;
    }
    try {
        $opened = @fstat($handle);
        if (!is_array($opened) || (($opened['mode'] & 0170000) !== 0100000)
            || (int) $opened['dev'] !== (int) $before['dev'] || (int) $opened['ino'] !== (int) $before['ino']
            || (int) $opened['size'] !== (int) $before['size']) {
            http_response_code(404);
            exit;
        }
        $bytes = stream_get_contents($handle, 131073);
        $afterHandle = @fstat($handle);
        clearstatcache(true, $path);
        $afterPath = @lstat($path);
        if (!is_string($bytes) || strlen($bytes) !== (int) $before['size']
            || !is_array($afterHandle) || !is_array($afterPath) || is_link($path)
            || (int) $afterHandle['dev'] !== (int) $opened['dev'] || (int) $afterHandle['ino'] !== (int) $opened['ino']
            || (int) $afterPath['dev'] !== (int) $opened['dev'] || (int) $afterPath['ino'] !== (int) $opened['ino']
            || (int) $afterHandle['size'] !== strlen($bytes) || (int) $afterPath['size'] !== strlen($bytes)
            || (int) $afterHandle['mtime'] !== (int) $opened['mtime'] || (int) $afterPath['mtime'] !== (int) $opened['mtime']
            || (int) $afterHandle['ctime'] !== (int) $opened['ctime'] || (int) $afterPath['ctime'] !== (int) $opened['ctime']) {
            http_response_code(404);
            exit;
        }
    } finally {
        fclose($handle);
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->buffer($bytes);
    $image = @getimagesizefromstring($bytes);
    if (!is_string($mime) || $mime !== ($allowed['mime_type'] ?? '')
        || !in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)
        || !is_array($image) || ($image['mime'] ?? '') !== $mime
        || !is_int($image[0] ?? null) || !is_int($image[1] ?? null)
        || $image[0] < 1 || $image[1] < 1 || $image[0] > 10000 || $image[1] > 10000
        || ($image[0] * $image[1]) > 20000000) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($bytes));
    header('Content-Disposition: inline; filename="' . str_replace('"', '', basename($name)) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        echo $bytes;
    }
    exit;
} catch (Throwable $exception) {
    error_log('ChatGPT artifact serving failed: ' . get_class($exception));
    http_response_code(404);
    exit;
}
