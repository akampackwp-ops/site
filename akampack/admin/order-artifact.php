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
    $size = filesize($real);
    if (!is_int($size) || $size < 1 || $size > 4194304 || $size !== (int) ($allowed['size'] ?? -1)) {
        http_response_code(404);
        exit;
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($real);
    if (!is_string($mime) || $mime !== ($allowed['mime_type'] ?? '')
        || !in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $size);
    header('Content-Disposition: inline; filename="' . str_replace('"', '', basename($name)) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        readfile($real);
    }
    exit;
} catch (Throwable $exception) {
    error_log('ChatGPT artifact serving failed: ' . get_class($exception));
    http_response_code(404);
    exit;
}
