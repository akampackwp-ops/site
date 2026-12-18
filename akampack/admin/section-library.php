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
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Length: ' . strlen('پارامترهای درخواست معتبر نیستند.'));
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
        echo 'پارامترهای درخواست معتبر نیستند.';
    }
    exit;
}

$themeRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'theme';
$sectionsDirectory = $themeRoot . DIRECTORY_SEPARATOR . 'sections';
$library = $sectionsDirectory . DIRECTORY_SEPARATOR . 'library.html';

// The section library is a public repository asset, but never follow a
// deployment-time symlink to a different file or directory.
if (is_link($themeRoot) || is_link($sectionsDirectory) || is_link($library)
    || !is_dir($themeRoot) || !is_dir($sectionsDirectory)
    || !is_file($library) || !is_readable($library)) {
    http_response_code(503);
    exit('کتابخانه سکشن‌ها در دسترس نیست.');
}

$realThemeRoot = realpath($themeRoot);
$realSectionsDirectory = realpath($sectionsDirectory);
$realLibrary = realpath($library);
if ($realThemeRoot === false || $realSectionsDirectory === false || $realLibrary === false
    || $realSectionsDirectory !== $realThemeRoot . DIRECTORY_SEPARATOR . 'sections'
    || $realLibrary !== $realSectionsDirectory . DIRECTORY_SEPARATOR . 'library.html') {
    http_response_code(503);
    exit('مسیر کتابخانه سکشن‌ها معتبر نیست.');
}

$librarySize = filesize($realLibrary);
if ($librarySize === false || $librarySize > 2 * 1024 * 1024) {
    http_response_code(503);
    exit('حجم کتابخانه سکشن‌ها از محدوده مجاز بیشتر است.');
}

$content = file_get_contents($realLibrary);
if (!is_string($content) || strlen($content) !== $librarySize) {
    http_response_code(503);
    exit('خواندن کتابخانه سکشن‌ها کامل نشد.');
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . strlen($content));
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
    echo $content;
}
