<?php
declare(strict_types=1);

/*
 * Serve prebuilt HTML without bootstrapping the CMS or loading module code.
 * If multilingual output is not active or a Persian source page has not been
 * built yet, fall back to the existing dynamic public renderer.
 */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$root = realpath(__DIR__);
$published = __DIR__ . DIRECTORY_SEPARATOR . 'published';
$marker = $published . DIRECTORY_SEPARATOR . '.multilingual-active';
$moduleActive = $root !== false && !is_link($published) && !is_link($marker)
    && is_file($marker) && is_readable($marker)
    && trim((string) @file_get_contents($marker)) === 'active';

$locale = $_GET['locale'] ?? 'fa-IR';
$type = $_GET['type'] ?? 'home';
$slug = $_GET['slug'] ?? '';
if (!is_string($locale)
    || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
    || !is_string($type) || !in_array($type, ['home', 'archive', 'page', 'article'], true)
    || !is_string($slug)) {
    http_response_code(400);
    exit('مسیر خروجی معتبر نیست.');
}

if (!$moduleActive && $locale !== 'fa-IR') {
    http_response_code(404);
    exit('خروجی زبان مقصد فعال نیست.');
}

$segments = ['published', $locale];
if ($type === 'archive') {
    $segments[] = 'articles';
    $segments[] = 'index.html';
} elseif ($type === 'page' || $type === 'article') {
    if (preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $slug) !== 1 || strlen($slug) > 190) {
        http_response_code(404);
        exit('صفحه پیدا نشد.');
    }
    $segments[] = $type;
    $segments[] = $slug;
    $segments[] = 'index.html';
} else {
    $segments[] = 'index.html';
}

$path = $root !== false ? $root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments) : '';
$realFile = $path !== '' && !is_link($path) && is_file($path) ? realpath($path) : false;
$canServe = $moduleActive && $root !== false && $realFile !== false
    && str_starts_with(
        rtrim(str_replace('\\\\', '/', $realFile), '/') . '/',
        rtrim(str_replace('\\\\', '/', $root), '/') . '/published/'
    )
    && is_readable($realFile) && filesize($realFile) <= 33_554_432;

if ($canServe) {
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Frame-Options: SAMEORIGIN');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: public, max-age=0, must-revalidate');
    header('Content-Length: ' . (string) filesize($realFile));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        readfile($realFile);
    }
    exit;
}

if ($locale !== 'fa-IR') {
    http_response_code(404);
    exit('صفحه پیدا نشد.');
}
if ($type === 'page' || $type === 'article') {
    $_GET[$type] = $slug;
}
require __DIR__ . '/index.php';
