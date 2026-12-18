<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';

header('Cache-Control: private, no-store, max-age=0');
if (!$pdo instanceof PDO) {
    http_response_code(503);
    exit;
}
auth_ensure_schema($pdo);
$currentUser = auth_current_user($pdo);
if (!$currentUser || ($currentUser['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit;
}

function image_style_library_read_json(string $path): ?array
{
    if (is_link($path)) return null;
    if (!file_exists($path)) return [];
    if (!is_file($path)) return null;
    $maxBytes = 5 * 1024 * 1024;
    $size = @filesize($path);
    if (!is_int($size) || $size < 0 || $size > $maxBytes) return null;
    $handle = @fopen($path, 'rb');
    if (!$handle) return null;
    try {
        $pathStat = @lstat($path);
        $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']
            || !flock($handle, LOCK_SH)) {
            return null;
        }
        $raw = stream_get_contents($handle, $maxBytes + 1);
        if (!is_string($raw) || strlen($raw) > $maxBytes) return null;
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    } finally {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}

$id = (string)($_GET['id'] ?? '');
if (!preg_match('/^[a-f0-9]{8,32}$/', $id)) {
    http_response_code(404);
    exit;
}

$privateDir = APP_ROOT . '/storage/private/image-style-library';
$legacyMetadataFile = $privateDir . '/styles.json';
$metadataFile = app_global_json_path('image-style-library/styles.json');
if (is_file($legacyMetadataFile)) $metadataFile = app_json_path_from_legacy($legacyMetadataFile);
$styles = image_style_library_read_json($metadataFile);
if (!is_array($styles) || is_link(APP_ROOT . '/storage') || is_link(APP_ROOT . '/storage/private') || is_link($privateDir)) {
    http_response_code(404);
    exit;
}

foreach ($styles as $style) {
    if (!is_array($style) || !hash_equals((string)($style['id'] ?? ''), $id)) continue;

    $filename = (string)($style['filename'] ?? '');
    if ($filename === '' || basename($filename) !== $filename) break;

    $root = realpath($privateDir);
    $realFile = realpath($privateDir . DIRECTORY_SEPARATOR . $filename);
    if (!$root || !$realFile || strpos($realFile, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($realFile)) break;

    $imageHandle = @fopen($realFile, 'rb');
    if (!$imageHandle) break;
    try {
        $pathStat = @lstat($realFile);
        $handleStat = @fstat($imageHandle);
        if (is_link($realFile) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']
            || (int)$handleStat['size'] < 1 || (int)$handleStat['size'] > 25 * 1024 * 1024) break;
        $imageBytes = stream_get_contents($imageHandle, 25 * 1024 * 1024 + 1);
        $afterStat = @fstat($imageHandle);
        $pathAfterStat = @lstat($realFile);
        if (!is_string($imageBytes) || strlen($imageBytes) !== (int)$handleStat['size']
            || strlen($imageBytes) > 25 * 1024 * 1024 || !is_array($afterStat)
            || (int)$afterStat['size'] !== (int)$handleStat['size']
            || is_link($realFile) || !is_array($pathAfterStat)
            || (int)$pathAfterStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathAfterStat['ino'] !== (int)$handleStat['ino']) break;
        $imageInfo = @getimagesizefromstring($imageBytes);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($imageBytes);
        if (!is_array($imageInfo) || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
            || ($imageInfo['mime'] ?? '') !== $mime
            || (int)($imageInfo[0] ?? 0) < 1 || (int)($imageInfo[1] ?? 0) < 1
            || (int)$imageInfo[0] > 6000 || (int)$imageInfo[1] > 6000
            || ((int)$imageInfo[0] * (int)$imageInfo[1]) > 25000000) break;
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string)strlen($imageBytes));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="style-reference"');
        echo $imageBytes;
        exit;
    } finally {
        fclose($imageHandle);
    }
}

http_response_code(404);
exit;
