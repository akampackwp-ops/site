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

$library = dirname(__DIR__, 2) . '/theme/sections/library.html';
if (!is_file($library) || !is_readable($library)) {
    http_response_code(503);
    exit('کتابخانه سکشن‌ها در دسترس نیست.');
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
readfile($library);
