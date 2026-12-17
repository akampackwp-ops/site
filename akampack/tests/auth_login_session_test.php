<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/admin/login.php');
if (!is_string($source)) {
    throw new RuntimeException('Unable to read login route.');
}

$rotation = strpos($source, "session_regenerate_id(true)");
$reset = strpos($source, "\$_SESSION = [];", $rotation === false ? 0 : $rotation);
$identity = strpos($source, "\$_SESSION['cms_user_id'] =", $reset === false ? 0 : $reset);
if ($rotation === false || $reset === false || $identity === false
    || !($rotation < $reset && $reset < $identity)) {
    throw new RuntimeException('Successful login must rotate the session ID before resetting and populating authenticated state.');
}

$checks = [
    'session ID is regenerated before authentication state is populated' => true,
    'account rate-limit reset occurs after rotation and before authentication state' =>
        strpos($source, 'cms_login_rate_limit_clear($username, $ip)') > $rotation
        && strpos($source, 'cms_login_rate_limit_clear($username, $ip)') < $identity,
    'authenticated user ID is stored' => str_contains($source, "\$_SESSION['cms_user_id'] ="),
    'account authentication version is stored' => str_contains($source, "\$_SESSION['cms_auth_version'] ="),
    'absolute session start timestamp is stored' => str_contains($source, "\$_SESSION['cms_authenticated_at'] = time();"),
    'idle activity timestamp is initialized' => str_contains($source, "\$_SESSION['cms_last_activity'] = time();"),
    'session rotation timestamp is initialized' => str_contains($source, "\$_SESSION['cms_session_rotated_at'] = time();"),
    'anonymous CSRF token is not carried into authenticated session' => str_contains($source, "unset(\$_SESSION['cms_csrf']);"),
    'session regeneration failure clears session' => str_contains($source, 'elseif (!session_regenerate_id(true))')
        && str_contains($source, 'cms_auth_clear_session();'),
];

foreach ($checks as $label => $passed) {
    if (!$passed) {
        throw new RuntimeException('Login session initialization check failed: ' . $label);
    }
}

echo 'Login session initialization source checks passed (' . count($checks) . " checks).\n";
