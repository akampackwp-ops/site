<?php
declare(strict_types=1);

$rateLimitSource = file_get_contents(dirname(__DIR__) . '/app/rate_limit.php');
$loginSource = file_get_contents(dirname(__DIR__) . '/admin/login.php');
if (!is_string($rateLimitSource) || !is_string($loginSource)) {
    throw new RuntimeException('Unable to read login rate-limit implementation.');
}

$existingKeyRepairStart = strpos($rateLimitSource, '// Older deployments or restored backups');
$existingKeyRepairChmod = is_int($existingKeyRepairStart)
    ? strpos($rateLimitSource, '@chmod($file, 0600)', $existingKeyRepairStart)
    : false;
$exclusiveKeyLock = strpos($rateLimitSource, 'flock($lock, LOCK_EX)');

$checks = [
    'account-specific threshold remains five attempts' => strpos($rateLimitSource, 'const CMS_LOGIN_RATE_LIMIT_MAX = 5;') !== false,
    'IP-wide threshold remains twenty attempts' => strpos($rateLimitSource, 'const CMS_LOGIN_IP_RATE_LIMIT_MAX = 20;') !== false,
    'attempt window remains fifteen minutes' => strpos($rateLimitSource, 'const CMS_LOGIN_RATE_LIMIT_WINDOW = 900;') !== false,
    'account and IP keys are keyed digests' => strpos($rateLimitSource, 'hash_hmac(\'sha256\', $message, cms_rate_limit_secret())') !== false,
    'record updates use an exclusive lock' => strpos($rateLimitSource, 'flock($handle, LOCK_EX)') !== false,
    'record JSON decoding throws on malformed data' => strpos($rateLimitSource, 'json_decode($raw, false, 16, JSON_THROW_ON_ERROR)') !== false,
    'malformed record roots are rejected' => strpos($rateLimitSource, '!$decoded instanceof stdClass') !== false,
    'record symlinks are rejected' => strpos($rateLimitSource, 'if (is_link($file))') !== false,

    'existing rate-limit key permissions are tightened under the exclusive lock' => is_int($exclusiveKeyLock) && is_int($existingKeyRepairStart) && is_int($existingKeyRepairChmod) && $exclusiveKeyLock < $existingKeyRepairStart && $existingKeyRepairStart < $existingKeyRepairChmod,
    'key file identity is revalidated after permission repair' => strpos($rateLimitSource, 'محدودکردن مجوز فایل کلید محدودسازی به 0600 ناموفق بود.') !== false && strpos($rateLimitSource, 'هویت فایل کلید پس از محدودسازی مجوز معتبر نیست.') !== false,

    'IP-wide counter has a separate status check' => strpos($loginSource, 'cms_login_ip_rate_limit_status($ip)') !== false,
    'failed credentials increment the IP-wide counter' => strpos($loginSource, 'cms_login_ip_rate_limit_fail($ip)') !== false,
    'successful login only clears the account-specific counter' => strpos($loginSource, 'cms_login_rate_limit_clear($username, $ip)') !== false
        && strpos($loginSource, 'cms_login_ip_rate_limit_clear') === false,
];

foreach ($checks as $label => $passed) {
    if (!$passed) {
        throw new RuntimeException('Login rate-limit security check failed: ' . $label);
    }
}

echo 'Login rate-limit security source checks passed (' . count($checks) . " assertions).\n";
