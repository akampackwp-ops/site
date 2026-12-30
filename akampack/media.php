<?php
declare(strict_types=1);

if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);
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

if (array_diff(array_keys($_GET), ['id']) !== []) {
    http_response_code(400);
    exit;
}
$id = $_GET['id'] ?? null;
if (!is_string($id) || !cms_media_public_id_is_valid($id)) {
    http_response_code(404);
    exit;
}

try {
    $item = cms_media_repository_find(cms_db($config), $id);
    $allowed = ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'];
    if ($item === null || !in_array($item['mime_type'], $allowed, true)) {
        http_response_code(404);
        exit;
    }
    $storedName = (string) $item['stored_name'];
    if (preg_match('/\\A[A-Za-z0-9_\\p{L}\\p{N}][A-Za-z0-9._ \\p{L}\\p{N}-]{0,254}\\.(?:jpg|jpeg|png|webp|mp4|webm)\\z/uD', $storedName) === 1
        && !str_contains($storedName, '..')) {
        header('Location: ' . rtrim((string) CMS_BASE_PATH, '/') . '/media/' . rawurlencode($storedName), true, 301);
        exit;
    }
    $path = cms_media_resolve_stored_file($storedName);
    $info = @lstat($path);
    if (!is_array($info) || (($info['mode'] & 0170000) !== 0100000)
        || (int) $info['size'] !== (int) $item['file_size']) {
        throw new RuntimeException('Media integrity check failed.');
    }
} catch (Throwable) {
    http_response_code(404);
    exit;
}

@ini_set('zlib.output_compression', '0');
$size = (int) $item['file_size'];
$contentHash = (string) ($item['content_sha256'] ?? '');
if (preg_match('/\\A[a-f0-9]{64}\\z/D', $contentHash) !== 1) {
    // Older media rows may predate the persisted content digest; calculate it once
    // for the response rather than issuing a validator unrelated to file contents.
    $legacyContentHash = @hash_file('sha256', $path);
    if (!is_string($legacyContentHash) || preg_match('/\\A[a-f0-9]{64}\\z/D', $legacyContentHash) !== 1) {
        http_response_code(404);
        exit;
    }
    $item['content_sha256'] = $legacyContentHash;
}
try {
    $etag = cms_media_http_etag($item, $info);
} catch (Throwable) {
    http_response_code(404);
    exit;
}
$lastModified = (int) ($info['mtime'] ?? 0);
$extension = match ($item['mime_type']) {
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
    'video/mp4' => 'mp4',
    'video/webm' => 'webm',
    default => 'bin',
};
header('Content-Type: ' . $item['mime_type']);
header('Accept-Ranges: bytes');
header('Content-Disposition: inline; filename="media-' . $id . '.' . $extension . '"');
header('Cache-Control: public, max-age=0, must-revalidate');
header('ETag: ' . $etag);
if ($lastModified > 0) header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModified) . ' GMT');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-site');

$ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
$notModified = false;
$hasIfNoneMatch = is_string($ifNoneMatch) && trim($ifNoneMatch) !== '';
if ($hasIfNoneMatch && strlen($ifNoneMatch) <= 8192) {
    $ifNoneMatch = trim($ifNoneMatch);
    if ($ifNoneMatch === '*') {
        $notModified = true;
    } elseif (preg_match(
        '/\\A(?:W\\/)?("[^"]*")(?:\\s*,\\s*(?:W\\/)?("[^"]*"))*\\z/D',
        $ifNoneMatch
    ) === 1) {
        preg_match_all('/(?:W\\/)?("[^"]*")/', $ifNoneMatch, $etagMatches);
        foreach ($etagMatches[1] as $candidate) {
            // If-None-Match uses weak comparison for GET and HEAD requests.
            if ($candidate === substr($etag, 0, -1) . '"') {
                $notModified = true;
                break;
            }
        }
    }
} elseif (!$hasIfNoneMatch && $lastModified > 0 && is_string($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? null)) {
    $modifiedSince = strtotime((string) $_SERVER['HTTP_IF_MODIFIED_SINCE']);
    $notModified = $modifiedSince !== false && $lastModified <= $modifiedSince;
}
if ($notModified) {
    http_response_code(304);
    header_remove('Content-Type');
    header_remove('Content-Disposition');
    header_remove('Content-Length');
    exit;
}

$start = 0;
$end = $size - 1;
$range = $_SERVER['HTTP_RANGE'] ?? '';
$ifRangeHeader = $_SERVER['HTTP_IF_RANGE'] ?? '';
$ifRange = is_string($ifRangeHeader) ? trim($ifRangeHeader) : '';
if (is_string($range) && $range !== ''
    && ($ifRange === '' || hash_equals($etag, $ifRange))) {
    $range = trim($range);
    if (str_contains($range, ',') || preg_match('/\Abytes=(\d*)-(\d*)\z/D', $range, $matches) !== 1) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        exit;
    }
    if ($matches[1] === '' && $matches[2] === '') {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        exit;
    }
    if ($matches[1] === '') {
        $suffix = (int) $matches[2];
        if ($suffix < 1 || $size < 1) {
            header('Content-Range: bytes */' . $size);
            http_response_code(416);
            exit;
        }
        $start = max(0, $size - $suffix);
    } else {
        $start = (int) $matches[1];
        $end = $matches[2] === '' ? $end : min($end, (int) $matches[2]);
    }
    if ($start >= $size || $end < $start) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        exit;
    }
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}
$length = $size > 0 ? $end - $start + 1 : 0;
header('Content-Length: ' . $length);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') {
    exit;
}
$handle = @fopen($path, 'rb');
if ($handle === false || fseek($handle, $start) !== 0) {
    if (is_resource($handle)) {
        fclose($handle);
    }
    http_response_code(404);
    exit;
}
@set_time_limit(0);
while (ob_get_level() > 0) {
    ob_end_clean();
}
$remaining = $length;
while ($remaining > 0 && !feof($handle)) {
    $chunk = fread($handle, min(1024 * 1024, $remaining));
    if ($chunk === false || $chunk === '') {
        break;
    }
    echo $chunk;
    flush();
    $remaining -= strlen($chunk);
    if (connection_aborted()) {
        break;
    }
}
fclose($handle);
