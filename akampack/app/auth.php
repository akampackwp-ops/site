<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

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

    if (strcasecmp($rootNormal, $documentNormal) === 0) {
        $basePath = '';
    } elseif (strncasecmp($rootNormal, $documentNormal . '/', strlen($documentNormal) + 1) === 0) {
        $basePath = substr($rootNormal, strlen($documentNormal));
    }
}

$basePath = '/' . trim(str_replace('\\', '/', $basePath), '/');
if ($basePath === '/') {
    $basePath = '';
}
define('CMS_BASE_PATH', $basePath);

function cms_auth_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('cms_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => CMS_BASE_PATH !== '' ? CMS_BASE_PATH . '/' : '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function cms_auth_db(): PDO
{
    $config = require dirname(__DIR__) . '/config.php';
    return cms_db($config['db']);
}

function cms_csrf_token(): string
{
    cms_auth_start();
    if (empty($_SESSION['cms_csrf'])) {
        $_SESSION['cms_csrf'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['cms_csrf'];
}

function cms_csrf_valid(mixed $token): bool
{
    cms_auth_start();
    return is_string($token)
        && isset($_SESSION['cms_csrf'])
        && hash_equals((string) $_SESSION['cms_csrf'], $token);
}

function cms_current_user(): ?array
{
    cms_auth_start();
    $userId = filter_var($_SESSION['cms_user_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$userId) {
        return null;
    }

    $statement = cms_auth_db()->prepare(
        "SELECT id, username, status FROM users WHERE id = :id LIMIT 1"
    );
    $statement->execute(['id' => $userId]);
    $user = $statement->fetch();

    if (!$user || $user['status'] !== 'active') {
        unset($_SESSION['cms_user_id']);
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
