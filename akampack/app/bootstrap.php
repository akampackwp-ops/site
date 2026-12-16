<?php
declare(strict_types=1);

if (PHP_VERSION_ID < 80500) {
    http_response_code(503);
    exit('سامانه مدیریت محتوا requires PHP 8.5 or newer.');
}


$rootConfig = dirname(__DIR__) . '/config.php';
if (!is_file($rootConfig)) {
    define('CMS_INSTALLED', false);
    return;
}

$config = require $rootConfig;
if (!is_array($config) || empty($config['private_path']) || empty($config['db'])) {
    http_response_code(503);
    exit('سامانه مدیریت محتوا configuration is invalid.');
}

$privatePath = realpath((string)$config['private_path']);
$documentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string)$_SERVER['DOCUMENT_ROOT']) : false;
if ($privatePath === false || ($documentRoot !== false && str_starts_with($privatePath . DIRECTORY_SEPARATOR, rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
    http_response_code(503);
    exit('سامانه مدیریت محتوا private storage path is not safely isolated.');
}

define('CMS_INSTALLED', true);
define('CMS_PRIVATE_PATH', $privatePath);
define('CMS_JSON_PATH', $privatePath . DIRECTORY_SEPARATOR . 'json');

function cms_db(array $config): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $db = $config['db'];
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $db['host'], $db['name']);
    $pdo = new PDO($dsn, $db['user'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}
