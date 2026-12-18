<?php
declare(strict_types=1);

// KEEP: The application uses Iran's official timezone for all PHP date/time operations.
date_default_timezone_set('Asia/Tehran');

if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    // Harden the browser session before starting it. Lax preserves top-level
    // OAuth redirects while preventing most cross-site subrequest cookies.
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');

    $isHttps = isset($_SERVER['HTTPS'])
        && $_SERVER['HTTPS'] !== ''
        && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    if (!$isHttps && isset($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
        // Only honor this header when the deployment explicitly trusts its proxy.
        $trustedProxy = defined('TRUST_PROXY_HTTPS') && TRUST_PROXY_HTTPS === true;
        $isHttps = $trustedProxy
            && strtolower(trim(explode(',', (string)$_SERVER['HTTP_X_FORWARDED_PROTO'])[0])) === 'https';
    }

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

define('APP_ROOT', dirname(__DIR__));
define('APP_ENV', 'development');

require_once APP_ROOT . '/app/JsonStorage.php';
require_once APP_ROOT . '/app/database.php';
require_once APP_ROOT . '/app/security.php';
require_once APP_ROOT . '/app/KnowledgeProcessingStore.php';
require_once APP_ROOT . '/modules/jobs/services/JobQueue.php';

try {
    $dbConfig = require APP_ROOT . '/config/database.php';
    $pdo = Database::connect($dbConfig);

    // MariaDB installations may not have timezone tables loaded; the current Iran offset is UTC+03:30.
    // Use an explicit offset so SQL NOW() and PHP date/time agree without requiring MySQL timezone tables.
    try {
        $pdo->exec("SET time_zone = '+03:30'");
    } catch (Throwable $timezoneError) {
        error_log('[Kaveh AI] Could not set database session timezone: ' . $timezoneError->getMessage());
    }
} catch (Throwable $e) {
    // Keep the UI usable while the database is not configured.
    $pdo = null;
    error_log('[Kaveh AI] Database connection unavailable: ' . $e->getMessage());
}
