<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_json.php';
require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
cms_require_permission('settings.manage');
header('Cache-Control: private, no-store, max-age=0, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

$sourceId = is_string($_GET['source_id'] ?? null) ? $_GET['source_id'] : '';
$locale = is_string($_GET['locale'] ?? null) ? $_GET['locale'] : '';
if (!cms_content_json_id_is_valid($sourceId)
    || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
    || $locale === 'fa') {
    http_response_code(404);
    exit('پیش‌نویس ترجمه پیدا نشد.');
}

try {
    if (!defined('CMS_PRIVATE_PATH') || !is_string(CMS_PRIVATE_PATH)
        || is_link(CMS_PRIVATE_PATH) || !is_dir(CMS_PRIVATE_PATH)) {
        throw new RuntimeException('فضای خصوصی در دسترس نیست.');
    }
    $pdo = cms_auth_db();
    $statement = $pdo->prepare(
        "SELECT entry.content_type, entry.slug, entry.pending_body_html_path
         FROM mod_multilingual_entries entry
         INNER JOIN mod_multilingual_languages language
           ON language.locale = entry.locale AND language.is_enabled = 1 AND language.is_source = 0
         WHERE entry.source_content_id = :source_id AND entry.locale = :locale LIMIT 1"
    );
    $statement->execute(['source_id' => $sourceId, 'locale' => $locale]);
    $entry = $statement->fetch(PDO::FETCH_ASSOC);
    $contentType = is_array($entry) ? (string) ($entry['content_type'] ?? '') : '';
    $expectedRelativePath = 'modules/multilingual/translations/' . $locale . '/' . $contentType . '/' . $sourceId . '.html';
    if (!is_array($entry) || !in_array($contentType, ['page', 'article'], true)
        || !is_string($entry['pending_body_html_path'] ?? null)
        || !hash_equals($expectedRelativePath, $entry['pending_body_html_path'])) {
        http_response_code(404);
        exit('پیش‌نویس ترجمه موجود نیست یا هنوز ساخته نشده است.');
    }

    $privateRoot = realpath(CMS_PRIVATE_PATH);
    if ($privateRoot === false) throw new RuntimeException('ریشه فضای خصوصی قابل‌خواندن نیست.');
    $parts = explode('/', $expectedRelativePath);
    $current = $privateRoot;
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..') throw new RuntimeException('مسیر پیش‌نویس نامعتبر است.');
        $current .= DIRECTORY_SEPARATOR . $part;
        if (is_link($current)) throw new RuntimeException('مسیر پیش‌نویس شامل symlink است.');
    }
    $realFile = realpath($current);
    if ($realFile === false || !is_file($realFile)
        || !cms_multilingual_path_within($realFile, $privateRoot)) {
        http_response_code(404);
        exit('فایل پیش‌نویس موجود نیست.');
    }
    $fileInfo = @lstat($realFile);
    if (!is_array($fileInfo) || (($fileInfo['mode'] & 0170000) !== 0100000)
        || (int) ($fileInfo['size'] ?? 0) < 1 || (int) $fileInfo['size'] > 33554432) {
        throw new RuntimeException('فایل پیش‌نویس نوع یا اندازه مجاز ندارد.');
    }
    $html = file_get_contents($realFile);
    if (!is_string($html) || $html === '' || preg_match('//u', $html) !== 1) {
        throw new RuntimeException('محتوای پیش‌نویس قابل‌خواندن نیست.');
    }

    $filename = 'translation-draft-' . $contentType . '-' . $sourceId . '-' . $locale . '.html';
    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($html));
    header("Content-Security-Policy: sandbox; default-src 'none'; base-uri 'none'; form-action 'none'");
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') echo $html;
    exit;
} catch (Throwable $exception) {
    error_log('Multilingual private draft download failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit('دریافت پیش‌نویس ترجمه انجام نشد؛ گزارش خطای سرور را بررسی کنید.');
}
