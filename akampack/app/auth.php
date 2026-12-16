<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/auth_version.php';

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    http_response_code(503);
    exit('سامانه نصب نشده است.');
}

$rootPath = realpath(dirname(__DIR__));
$documentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string) $_SERVER['DOCUMENT_ROOT']) : false;
$basePath = '';

if ($rootPath !== false && $documentRoot !== false) {
    $rootNormal = str_replace('\\', '/', $rootPath);
    $documentNormal = rtrim(str_replace('\\', '/', $documentRoot), '/');

    // Filesystem path comparison follows the host OS: Windows paths are
    // case-insensitive, while Unix paths must remain case-sensitive.
    $sameRoot = PHP_OS_FAMILY === 'Windows'
        ? strcasecmp($rootNormal, $documentNormal) === 0
        : $rootNormal === $documentNormal;
    $rootIsInsideDocumentRoot = PHP_OS_FAMILY === 'Windows'
        ? strncasecmp($rootNormal, $documentNormal . '/', strlen($documentNormal) + 1) === 0
        : strncmp($rootNormal, $documentNormal . '/', strlen($documentNormal) + 1) === 0;

    if ($sameRoot) {
        $basePath = '';
    } elseif ($rootIsInsideDocumentRoot) {
        $basePath = substr($rootNormal, strlen($documentNormal));
    }
}

$basePath = '/' . trim(str_replace('\\', '/', $basePath), '/');
if ($basePath === '/') {
    $basePath = '';
}
define('CMS_BASE_PATH', $basePath);

const CMS_SESSION_IDLE_TIMEOUT = 1800;
const CMS_SESSION_ABSOLUTE_TIMEOUT = 43200;
const CMS_SESSION_REGENERATE_INTERVAL = 900;

function cms_admin_security_headers(): void
{
    if (headers_sent()) {
        return;
    }

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('X-Permitted-Cross-Domain-Policies: none');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header("Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'");
}

function cms_auth_start(): void
{
    cms_admin_security_headers();

    $requiredSessionSettings = [
        'session.use_strict_mode' => '1',
        'session.use_cookies' => '1',
        'session.use_only_cookies' => '1',
        'session.use_trans_sid' => '0',
        'session.cookie_httponly' => '1',
        'session.cookie_samesite' => 'Lax',
    ];

    if (session_status() === PHP_SESSION_ACTIVE) {
        // A session started by another include must not bypass this module's
        // cookie and transport requirements.
        foreach ($requiredSessionSettings as $directive => $value) {
            if (ini_get($directive) !== $value) {
                http_response_code(503);
                exit('تنظیمات امن نشست در دسترس نیست.');
            }
        }

        $activeCookieParams = session_get_cookie_params();
        $expectedCookiePath = CMS_BASE_PATH !== '' ? CMS_BASE_PATH . '/' : '/';
        $expectedSecure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        if (session_name() !== 'cms_session'
            || (int) $activeCookieParams['lifetime'] !== 0
            || $activeCookieParams['path'] !== $expectedCookiePath
            || (string) $activeCookieParams['domain'] !== ''
            || (bool) $activeCookieParams['secure'] !== $expectedSecure
            || !(bool) $activeCookieParams['httponly']
            || strcasecmp((string) ($activeCookieParams['samesite'] ?? ''), 'Lax') !== 0) {
            http_response_code(503);
            exit('تنظیمات امن نشست در دسترس نیست.');
        }
        return;
    }

    foreach ($requiredSessionSettings as $directive => $value) {
        $previous = ini_set($directive, $value);
        if ($previous === false || ini_get($directive) !== $value) {
            http_response_code(503);
            exit('تنظیمات امن نشست در دسترس نیست.');
        }
    }

    session_name('cms_session');
    if (session_name() !== 'cms_session') {
        http_response_code(503);
        exit('نام امن نشست قابل اعمال نیست.');
    }

    $cookieParamsSet = session_set_cookie_params([
        'lifetime' => 0,
        'path' => CMS_BASE_PATH !== '' ? CMS_BASE_PATH . '/' : '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if (!$cookieParamsSet) {
        http_response_code(503);
        exit('تنظیمات کوکی امن نشست قابل اعمال نیست.');
    }

    if (!session_start() || session_status() !== PHP_SESSION_ACTIVE) {
        // Do not continue with a non-persistent or partially initialized session.
        http_response_code(503);
        exit('سرویس نشست در دسترس نیست.');
    }

    if (!isset($_SESSION['cms_user_id'])) {
        return;
    }

    $now = time();
    $authenticatedAt = filter_var($_SESSION['cms_authenticated_at'] ?? null, FILTER_VALIDATE_INT);
    $lastActivity = filter_var($_SESSION['cms_last_activity'] ?? null, FILTER_VALIDATE_INT);

    if (!$authenticatedAt || !$lastActivity
        || ($now - $lastActivity) > CMS_SESSION_IDLE_TIMEOUT
        || ($now - $authenticatedAt) > CMS_SESSION_ABSOLUTE_TIMEOUT
        || $lastActivity > $now
        || $authenticatedAt > $now) {
        cms_auth_clear_session();
        return;
    }

    $lastRotation = filter_var($_SESSION['cms_session_rotated_at'] ?? null, FILTER_VALIDATE_INT);
    if (!$lastRotation || ($now - $lastRotation) >= CMS_SESSION_REGENERATE_INTERVAL) {
        if (!session_regenerate_id(true)) {
            // Invalidate both server-side state and the browser cookie when
            // periodic session ID rotation fails.
            cms_auth_clear_session();
            return;
        }
        $_SESSION['cms_session_rotated_at'] = $now;
    }

    $_SESSION['cms_last_activity'] = $now;
}

function cms_auth_clear_session(): void
{
    // Remove server-side authentication state and expire the browser cookie.
    // This deliberately does not rely on session ID regeneration.
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        return;
    }

    $_SESSION = [];

    $cookieExpired = !ini_get('session.use_cookies');
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        if (!headers_sent()) {
            $cookieExpired = setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        } else {
            // The server record will still be destroyed below, but the
            // browser cookie cannot be expired after response headers leave.
            $cookieExpired = false;
        }
    }

    // Destroy the server-side record even if the browser cookie cannot be
    // replaced because response headers were already sent. Never let callers
    // continue as if either cleanup operation failed.
    $sessionDestroyed = session_destroy();
    if (!$sessionDestroyed) {
        http_response_code(503);
        exit('ابطال نشست در حال حاضر ممکن نیست.');
    }
    if (!$cookieExpired) {
        http_response_code(503);
        exit('پاک‌سازی کوکی نشست در حال حاضر ممکن نیست.');
    }
}

function cms_auth_db(): PDO
{
    $config = require dirname(__DIR__) . '/config.php';
    return cms_db($config);
}

function cms_csrf_token(): string
{
    cms_auth_start();
    $storedToken = $_SESSION['cms_csrf'] ?? null;
    if (!is_string($storedToken) || preg_match('/\\A[a-f0-9]{64}\\z/D', $storedToken) !== 1) {
        $_SESSION['cms_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['cms_csrf'];
}

function cms_csrf_valid(mixed $token): bool
{
    cms_auth_start();
    $storedToken = $_SESSION['cms_csrf'] ?? null;

    return is_string($token)
        && preg_match('/\\A[a-f0-9]{64}\\z/D', $token) === 1
        && is_string($storedToken)
        && preg_match('/\\A[a-f0-9]{64}\\z/D', $storedToken) === 1
        && hash_equals($storedToken, $token);
}

function cms_current_user(): ?array
{
    cms_auth_start();
    $userId = filter_var($_SESSION['cms_user_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$userId) {
        return null;
    }

    $statement = cms_auth_db()->prepare(
        "SELECT id, username, status, auth_version FROM users WHERE id = :id LIMIT 1"
    );
    $statement->execute(['id' => $userId]);
    $user = $statement->fetch();

    if (!$user || $user['status'] !== 'active'
        || !cms_auth_version_matches(
            $user['auth_version'] ?? null,
            $_SESSION['cms_auth_version'] ?? null
        )) {
        cms_auth_clear_session();
        return null;
    }

    return $user;
}

function cms_require_login(): array
{
    $user = cms_current_user();
    if ($user === null) {
        header('Location: ' . CMS_BASE_PATH . '/admin/login.php', true, 302);
        exit;
    }

    return $user;
}

function cms_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
