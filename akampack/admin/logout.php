<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
cms_auth_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('درخواست معتبر نیست.');
}

if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log('logout_csrf_rejected', null, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}

$user = cms_current_user();
cms_security_audit_log(
    'logout_success',
    is_array($user) ? (string) $user['username'] : null,
    filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
);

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
