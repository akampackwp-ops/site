<?php
declare(strict_types=1);

if (PHP_VERSION_ID < 80500) {
    http_response_code(503);
    exit('این سامانه به PHP 8.5 یا بالاتر نیاز دارد.');
}


$rootConfig = dirname(__DIR__) . '/config.php';
if (!is_file($rootConfig)) {
    define('CMS_INSTALLED', false);
    return;
}

$config = require $rootConfig;
if (!is_array($config) || empty($config['private_path']) || empty($config['db'])) {
    http_response_code(503);
    exit('تنظیمات سامانه معتبر نیست.');
}

$privatePath = realpath((string) $config['private_path']);
$documentRoot = isset($_SERVER['DOCUMENT_ROOT'])
    ? realpath((string) $_SERVER['DOCUMENT_ROOT'])
    : false;

// A web request must prove that private storage is outside the actual
// document root. CLI maintenance commands do not have a document root.
if (PHP_SAPI !== 'cli' && $documentRoot === false) {
    http_response_code(503);
    exit('تشخیص مسیر عمومی وب‌سرور ممکن نیست. تنظیمات استقرار را بررسی کنید.');
}

if ($privatePath === false) {
    http_response_code(503);
    exit('مسیر فضای ذخیره‌سازی خصوصی معتبر نیست.');
}

if ($documentRoot !== false) {
    $privateNormalized = rtrim(str_replace('\\', '/', $privatePath), '/');
    $documentNormalized = rtrim(str_replace('\\', '/', $documentRoot), '/');

    // Windows paths are case-insensitive; Unix paths are case-sensitive.
    if (PHP_OS_FAMILY === 'Windows') {
        $privateNormalized = strtolower($privateNormalized);
        $documentNormalized = strtolower($documentNormalized);
    }

    $isInsideDocumentRoot = $privateNormalized === $documentNormalized
        || str_starts_with($privateNormalized, $documentNormalized . '/');

    if ($isInsideDocumentRoot) {
        http_response_code(503);
        exit('مسیر فضای ذخیره‌سازی خصوصی باید خارج از DocumentRoot باشد.');
    }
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
