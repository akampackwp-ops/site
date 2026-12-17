<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/admin/password.php');
if (!is_string($source)) {
    throw new RuntimeException('Unable to read password-change route.');
}

$checks = [
    'current password must be verified' => strpos($source, 'password_verify($currentPassword, $storedHash)') !== false,
    'new password must be hashed' => strpos($source, 'password_hash($newPassword, PASSWORD_DEFAULT)') !== false,
    'update must match the previously verified hash' => strpos($source, 'password_hash = :old_hash') !== false,
    'update must match the authenticated account version' => strpos($source, 'auth_version = :auth_version') !== false,
    'successful update must increment the session version' => strpos($source, "\$_SESSION['cms_auth_version'] = (int) (\$_SESSION['cms_auth_version'] ?? 0) + 1;") !== false,
    'successful update must rotate the session identifier' => strpos($source, 'session_regenerate_id(true)') !== false,
    'successful update must invalidate the old CSRF token' => strpos($source, "unset(\$_SESSION['cms_csrf']);") !== false,
    'successful update must record an audit event' => strpos($source, "'password_change_success'") !== false,
];

foreach ($checks as $label => $passed) {
    if (!$passed) {
        throw new RuntimeException('Password-change security check failed: ' . $label);
    }
}

echo 'Password-change security source checks passed (' . count($checks) . " assertions).\\n";
