<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('درخواست معتبر نیست.');
}

cms_auth_start();

if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log('logout_csrf_rejected', null, filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}

$user = cms_current_user();
cms_auth_clear_session();

// Record success only after the server-side session was actually destroyed.
cms_security_audit_log(
    'logout_success',
    is_array($user) ? (string) $user['username'] : null,
    filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
);

header('Location: ' . CMS_BASE_PATH . '/admin/login.php', true, 303);
exit;
