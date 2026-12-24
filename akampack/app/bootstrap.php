<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Tehran');

if (PHP_VERSION_ID < 80500) {
    http_response_code(503);
    exit('این سامانه به PHP 8.5 یا بالاتر نیاز دارد.');
}

require_once __DIR__ . '/installation_preflight.php';
$applicationRoot = dirname(__DIR__);
$rootConfig = $applicationRoot . '/config.php';
$documentRootInput = isset($_SERVER['DOCUMENT_ROOT']) ? (string) $_SERVER['DOCUMENT_ROOT'] : '';
if (!cms_installation_path_input_is_valid($applicationRoot)
    || !cms_installation_path_input_is_valid($rootConfig)
    || ($documentRootInput !== '' && !cms_installation_path_input_is_valid($documentRootInput))
    || cms_installation_path_has_symlink_component($applicationRoot)
    || cms_installation_path_is_root((string) realpath($applicationRoot))
    || ($documentRootInput !== '' && cms_installation_path_has_symlink_component($documentRootInput))
    || cms_installation_path_has_symlink_component($rootConfig)) {
    http_response_code(503);
    exit('فایل تنظیمات اصلی نمی‌تواند symlink باشد.');
}

if (!is_file($rootConfig)) {
    define('CMS_INSTALLED', false);
    return;
}

$config = require $rootConfig;
$configIsValid = is_array($config)
    && isset($config['private_path'])
    && is_string($config['private_path'])
    && trim($config['private_path']) !== ''
    && isset($config['db'])
    && is_array($config['db']);

if ($configIsValid) {
    foreach (['host', 'name', 'user', 'password'] as $dbKey) {
        if (!array_key_exists($dbKey, $config['db']) || !is_string($config['db'][$dbKey])) {
            $configIsValid = false;
            break;
        }
    }

    foreach (['host', 'name', 'user'] as $dbKey) {
        if ($configIsValid && trim($config['db'][$dbKey]) === '') {
            $configIsValid = false;
            break;
        }
    }
}

if (!$configIsValid) {
    http_response_code(503);
    exit('تنظیمات سامانه معتبر نیست.');
}

if (!array_key_exists('site_name', $config)
    || !cms_installation_site_name_is_valid($config['site_name'])) {
    http_response_code(503);
    exit('نام نمایشی سایت در تنظیمات نصب معتبر نیست.');
}
if (defined('CMS_SITE_NAME') || !define('CMS_SITE_NAME', trim($config['site_name']))) {
    http_response_code(503);
    exit('ثبت نام نمایشی سایت در زمان اجرا ممکن نیست.');
}

// An installed runtime must have an explicit, canonical site identity.
// Legacy installations without site_id remain blocked until an approved migration assigns ownership.
if (!array_key_exists('site_id', $config)
    || !cms_installation_site_id_is_valid($config['site_id'])) {
    http_response_code(503);
    exit('شناسه معتبر سایت در تنظیمات نصب وجود ندارد؛ مهاجرت مالکیت‌محور لازم است.');
}

if (!array_key_exists('installation_id', $config)
    || !cms_installation_site_id_is_valid($config['installation_id'])) {
    http_response_code(503);
    exit('شناسه معتبر نصب در تنظیمات وجود ندارد؛ نصب یا مهاجرت کنترل‌شده لازم است.');
}
if (defined('CMS_SITE_ID') || !define('CMS_SITE_ID', $config['site_id'])) {
    http_response_code(503);
    exit('ثبت هویت سایت در زمان اجرا ممکن نیست.');
}

if (defined('CMS_INSTALLATION_ID') || !define('CMS_INSTALLATION_ID', $config['installation_id'])) {
    http_response_code(503);
    exit('ثبت هویت نصب در زمان اجرا ممکن نیست.');
}

if (!array_key_exists('brand_reference_folder', $config)
    || !cms_installation_brand_reference_folder_is_valid($config['brand_reference_folder'])) {
    http_response_code(503);
    exit('مسیر ریشه بانک دانش برند در تنظیمات نصب معتبر نیست؛ تنظیم مالکیت‌دار لازم است.');
}
$brandReferenceFolder = $config['brand_reference_folder'];
$repositoryRoot = dirname($applicationRoot);
if (!cms_installation_brand_reference_folder_resolves_safely($repositoryRoot, $brandReferenceFolder)) {
    http_response_code(503);
    exit('مسیر بانک دانش برند وجود ندارد، از ریشه مجاز خارج می‌شود یا شامل symlink است.');
}
$brandReferenceRealPath = realpath($repositoryRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $brandReferenceFolder));
if ($brandReferenceRealPath === false
    || defined('CMS_BRAND_REFERENCE_FOLDER')
    || defined('CMS_BRAND_REFERENCE_PATH')
    || !define('CMS_BRAND_REFERENCE_FOLDER', $brandReferenceFolder)
    || !define('CMS_BRAND_REFERENCE_PATH', $brandReferenceRealPath)) {
    http_response_code(503);
    exit('ثبت مسیر canonical بانک دانش برند در زمان اجرا ممکن نیست.');
}

$privatePath = !cms_installation_path_input_is_valid($config['private_path'])
    || cms_installation_path_has_symlink_component($config['private_path'])
    ? false
    : realpath($config['private_path']);
$documentRoot = PHP_SAPI === 'cli'
    ? false
    : (isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string) $_SERVER['DOCUMENT_ROOT']) : false);

// A web request must prove that private storage is outside the actual
// document root. CLI maintenance commands do not have a document root.
if (PHP_SAPI !== 'cli' && $documentRoot === false) {
    http_response_code(503);
    exit('تشخیص مسیر عمومی وب‌سرور ممکن نیست. تنظیمات استقرار را بررسی کنید.');
}

$applicationRootReal = realpath($applicationRoot);
if ($documentRoot !== false && $applicationRootReal !== false) {
    $documentRootPath = rtrim(str_replace('\\', '/', $documentRoot), '/');
    $applicationRootPath = rtrim(str_replace('\\', '/', $applicationRootReal), '/');
    $comparisonDocumentRoot = PHP_OS_FAMILY === 'Windows' ? strtolower($documentRootPath) : $documentRootPath;
    $comparisonApplicationRoot = PHP_OS_FAMILY === 'Windows' ? strtolower($applicationRootPath) : $applicationRootPath;

    if ($comparisonApplicationRoot === $comparisonDocumentRoot) {
        $basePath = '';
    } elseif (str_starts_with($comparisonApplicationRoot, $comparisonDocumentRoot . '/')) {
        $basePath = substr($applicationRootPath, strlen($documentRootPath));
        $basePath = '/' . trim(str_replace('\\', '/', $basePath), '/');
    } else {
        http_response_code(503);
        exit('مسیر نصب سامانه باید داخل ریشه عمومی وب‌سرور باشد.');
    }
} else {
    $basePath = '';
}

if (!defined('CMS_BASE_PATH')) {
    define('CMS_BASE_PATH', $basePath);
}

if ($privatePath === false || !is_dir($privatePath)) {
    http_response_code(503);
    exit('مسیر فضای ذخیره‌سازی خصوصی معتبر نیست.');
}

if (cms_installation_path_is_root($privatePath)) {
    http_response_code(503);
    exit('مسیر فضای ذخیره‌سازی خصوصی نمی‌تواند ریشه درایو یا فایل‌سیستم باشد.');
}

if (!cms_installation_directory_permissions_safe($privatePath)) {
    http_response_code(503);
    exit('مجوزهای پوشه اصلی فضای ذخیره‌سازی خصوصی باید محدود به مالک باشد.');
}

if (!is_readable($privatePath) || !is_writable($privatePath)) {
    http_response_code(503);
    exit('دسترسی فضای ذخیره‌سازی خصوصی معتبر نیست.');
}

foreach (['json', 'security'] as $privateDirectoryName) {
    $privateDirectory = $privatePath . DIRECTORY_SEPARATOR . $privateDirectoryName;
    if (is_link($privateDirectory) || !is_dir($privateDirectory)
        || !is_readable($privateDirectory) || !is_writable($privateDirectory)
        || !cms_installation_directory_permissions_safe($privateDirectory)) {
        http_response_code(503);
        exit('یکی از پوشه‌های داخلی فضای ذخیره‌سازی خصوصی معتبر یا امن نیست.');
    }
}

$installLockPath = $privatePath . DIRECTORY_SEPARATOR . 'installed.lock';
if (is_link($installLockPath) || !is_file($installLockPath) || !is_readable($installLockPath)) {
    http_response_code(503);
    exit('نصب سامانه کامل نشده یا نشانگر نصب معتبر نیست.');
}

$installLockContents = @file_get_contents($installLockPath);
if (!cms_installation_identity_matches_lock($config['site_id'], $config['installation_id'], $installLockContents)) {
    http_response_code(503);
    exit('شناسه سایت یا نصب با هویت ثبت‌شده و تغییرناپذیر نصب مطابقت ندارد؛ تغییر هویت فقط از مسیر مهاجرت مجاز است.');
}

if ($documentRoot !== false
    && cms_installation_path_is_within($privatePath, $documentRoot)) {
    http_response_code(503);
    exit('مسیر فضای ذخیره‌سازی خصوصی باید خارج از DocumentRoot باشد.');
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
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}


// Public requests use the same validated installation context but never load module PHP.
if (!defined('CMS_SKIP_MODULE_BOOT') || CMS_SKIP_MODULE_BOOT !== true) {
    require_once __DIR__ . '/module_manager.php';
    cms_modules_boot();
}
