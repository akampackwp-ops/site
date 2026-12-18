<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/security.php';
require_once __DIR__ . '/app/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('روش درخواست معتبر نیست.');
}
if (!csrf_is_valid(isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null)) {
    http_response_code(403);
    exit('نشست فرم منقضی شده است؛ صفحه را تازه‌سازی کنید.');
}

auth_logout();
header('Location: login.php');
exit;
