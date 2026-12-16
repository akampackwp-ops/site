<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
cms_auth_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !cms_csrf_valid($_POST['csrf'] ?? null)) {
    http_response_code(405);
    exit('درخواست معتبر نیست.');
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => 'Lax',
    ]);
}
session_destroy();

header('Location: ' . CMS_BASE_PATH . '/admin/login.php', true, 303);
exit;
