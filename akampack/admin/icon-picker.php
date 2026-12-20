<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
cms_require_permission('content.manage');
if ($_GET !== []) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    $error = json_encode(['error' => 'پارامترهای درخواست معتبر نیستند.'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    header('Content-Length: ' . strlen($error));
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
        echo $error;
    }
    exit;
}

$iconRelativePath = '/fonts/lucide-icons-1.75.0/icons/';
$assetRoot = dirname(__DIR__) . '/assets';
$directory = $assetRoot . $iconRelativePath;
$iconUrlBase = rtrim(CMS_BASE_PATH, '/') . '/assets' . $iconRelativePath;

if (!is_dir($directory) || !is_readable($directory)) {
    // Older checkouts may still keep the shared icon pack in the root theme folder.
    $themeRoot = dirname(__DIR__, 2) . '/theme';
    $directory = $themeRoot . $iconRelativePath;
    $themeBasePath = CMS_BASE_PATH === '' ? '' : rtrim(dirname(CMS_BASE_PATH), '/');
    $iconUrlBase = $themeBasePath . '/theme' . $iconRelativePath;
} else {
    $themeRoot = null;
}

$trustedRoot = realpath(dirname(__DIR__, 2));
$realDirectory = realpath($directory);
$trustedPrefix = $trustedRoot === false ? '' : rtrim($trustedRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
$directoryIsTrusted = $trustedPrefix !== ''
    && $realDirectory !== false
    && str_starts_with($realDirectory . DIRECTORY_SEPARATOR, $trustedPrefix);
if (!$directoryIsTrusted || !is_dir($realDirectory) || !is_readable($realDirectory)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    $error = json_encode(['error' => 'کتابخانه آیکون‌ها در دسترس نیست.'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    header('Content-Length: ' . strlen($error));
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
        echo $error;
    }
    exit;
}

$files = glob($realDirectory . DIRECTORY_SEPARATOR . '*.svg', GLOB_NOSORT);
$icons = [];
if (is_array($files)) {
    foreach ($files as $file) {
        $name = basename($file, '.svg');
        if (!preg_match('/\A[a-z0-9-]{1,80}\z/D', $name)
            || is_link($file) || !is_file($file) || !is_readable($file)) {
            continue;
        }
        $realFile = realpath($file);
        if ($realFile === false
            || dirname($realFile) !== $realDirectory
            || basename($realFile) !== $name . '.svg') {
            continue;
        }
        $icons[] = [
            'name' => $name,
            'url' => $iconUrlBase . rawurlencode($name) . '.svg',
        ];
        if (count($icons) >= 5000) {
            break;
        }
    }
}
usort($icons, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

$response = json_encode(['icons' => $icons], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . strlen($response));
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
    echo $response;
}
