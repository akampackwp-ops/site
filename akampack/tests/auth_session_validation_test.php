<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/app/auth.php');
if (!is_string($source)) {
    throw new RuntimeException('Unable to read authentication source.');
}

$start = strpos($source, 'function cms_auth_validate_active_session(): void');
$end = strpos($source, "\n}\n\nfunction cms_auth_start(): void", $start === false ? 0 : $start);
if ($start === false || $end === false) {
    throw new RuntimeException('Active-session validator boundaries are missing.');
}
$validator = substr($source, $start, $end - $start);

$checks = [
    'idle timeout is enforced' => str_contains($validator, 'CMS_SESSION_IDLE_TIMEOUT'),
    'absolute timeout is enforced' => str_contains($validator, 'CMS_SESSION_ABSOLUTE_TIMEOUT'),
    'future timestamps are rejected' => str_contains($validator, '$lastActivity > $now')
        && str_contains($validator, '$authenticatedAt > $now'),
    'periodic session rotation is enforced' => str_contains($validator, 'CMS_SESSION_REGENERATE_INTERVAL'),
    'future rotation timestamp cannot suppress rotation' => str_contains($validator, '$lastRotation > $now'),
    'rotation failure clears session' => str_contains($validator, 'if (!session_regenerate_id(true))')
        && str_contains($validator, 'cms_auth_clear_session();'),
    'activity timestamp is refreshed' => str_contains($validator, "\$_SESSION['cms_last_activity'] = $now;"),
    'already-active session path validates' => preg_match(
        '/if \(session_status\(\) === PHP_SESSION_ACTIVE\).*?cms_auth_validate_active_session\(\);\s*return;/s',
        $source
    ) === 1,
    'newly-started session path validates' => preg_match(
        '/if \(!session_start\(\).*?cms_auth_validate_active_session\(\);/s',
        $source
    ) === 1,
];

foreach ($checks as $label => $passed) {
    if (!$passed) {
        throw new RuntimeException('Active-session validation check failed: ' . $label);
    }
}

echo 'Active-session validation source checks passed (' . count($checks) . " checks).\n";
