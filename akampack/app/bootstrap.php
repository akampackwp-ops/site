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

try {
    $config = require $rootConfig;
} catch (Throwable $error) {
    http_response_code(503);
    exit('بارگذاری تنظیمات نصب ممکن نیست؛ فایل تنظیمات باید اصلاح یا از نسخه پشتیبان معتبر بازیابی شود.');
}

if (is_array($config) && (!array_key_exists('site_id', $config) || !array_key_exists('installation_id', $config))) {
    http_response_code(503);
    $migrationMessage = 'مهاجرت مالکیت‌محور لازم است؛ نصب قدیمی باید پیش از اجرا به هویت مستقل سایت و نصب مجهز شود.';
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $migrationMessage . PHP_EOL);
        exit(1);
    }
    exit($migrationMessage);
}

if (!cms_installation_runtime_config_is_valid($config)) {
    http_response_code(503);
    $invalidConfigMessage = 'تنظیمات نصب ناقص یا ناسازگار است؛ سامانه بدون fallback متوقف شد.';
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $invalidConfigMessage . PHP_EOL);
        exit(1);
    }
    exit($invalidConfigMessage);
}

if (defined('CMS_SITE_NAME') || !define('CMS_SITE_NAME', trim($config['site_name']))) {
    http_response_code(503);
    exit('ثبت نام نمایشی سایت در زمان اجرا ممکن نیست.');
}


if (defined('CMS_SITE_ID') || !define('CMS_SITE_ID', $config['site_id'])) {
    http_response_code(503);
    exit('ثبت هویت سایت در زمان اجرا ممکن نیست.');
}

if (defined('CMS_INSTALLATION_ID') || !define('CMS_INSTALLATION_ID', $config['installation_id'])) {
    http_response_code(503);
    exit('ثبت هویت نصب در زمان اجرا ممکن نیست.');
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
    // CLI workers do not receive DOCUMENT_ROOT. Allow an explicit, validated
    // deployment prefix so static HTML is generated for the same URL root as
    // the web installation (for example /akampack on a local subdirectory).
    $basePath = '';
    if (PHP_SAPI === 'cli') {
        $cliBasePath = getenv('CMS_BASE_PATH');
        if (is_string($cliBasePath) && $cliBasePath !== '') {
            $cliBasePath = '/' . trim(str_replace('\\\\', '/', trim($cliBasePath)), '/');
            if ($cliBasePath !== '/'
                && preg_match('#\\A/(?:[A-Za-z0-9._~-]+/)*[A-Za-z0-9._~-]+\\z#D', $cliBasePath) === 1
                && preg_match('~(?:^|/)\\.{1,2}(?:/|$)~', $cliBasePath) !== 1) {
                $basePath = $cliBasePath;
            }
        }
    }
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
    $identityMessage = 'شناسه سایت یا نصب با هویت ثبت‌شده و تغییرناپذیر نصب مطابقت ندارد؛ تغییر هویت فقط از مسیر مهاجرت مجاز است.';
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $identityMessage . PHP_EOL);
        exit(1);
    }
    exit($identityMessage);
}

if ($documentRoot !== false
    && cms_installation_path_is_within($privatePath, $documentRoot)) {
    http_response_code(503);
    exit('مسیر فضای ذخیره‌سازی خصوصی باید خارج از DocumentRoot باشد.');
}

define('CMS_INSTALLED', true);
define('CMS_PRIVATE_PATH', $privatePath);
define('CMS_JSON_PATH', $privatePath . DIRECTORY_SEPARATOR . 'json');

require_once __DIR__ . '/site_sync.php';
require_once __DIR__ . '/site_sync_media.php';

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

    // Google Reports uses normal site traffic as its internal scheduler trigger.
    // No browser tab, Windows Task Scheduler, cron or separate worker service is required.
    if (PHP_SAPI !== 'cli'
        && !isset($GLOBALS['cms_module_boot_errors']['google_reports'])
        && array_key_exists('google_reports', $GLOBALS['cms_module_tables'] ?? [])) {
        $googleReportsDirectory = cms_module_root() . DIRECTORY_SEPARATOR . 'google_reports';
        $googleReportsWorker = $googleReportsDirectory . DIRECTORY_SEPARATOR . 'worker.php';
        if (!is_link($googleReportsDirectory)
            && !is_link($googleReportsWorker)
            && is_file($googleReportsWorker)
            && realpath(dirname($googleReportsWorker)) === realpath($googleReportsDirectory)) {
            register_shutdown_function(static function () use ($googleReportsWorker): void {
                ignore_user_abort(true);
                if (session_status() === PHP_SESSION_ACTIVE) {
                    @session_write_close();
                }

                // Send the page response before running Google API requests whenever
                // the web server supports finishing the FastCGI response explicitly.
                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                } else {
                    while (ob_get_level() > 0) {
                        if (!@ob_end_flush()) break;
                    }
                    @flush();
                }

                @set_time_limit(0);
                if (!defined('GOOGLE_REPORTS_INTERNAL_RUN')) {
                    define('GOOGLE_REPORTS_INTERNAL_RUN', true);
                }
                try {
                    require_once $googleReportsWorker;
                    if (function_exists('google_reports_worker_process')) {
                        google_reports_worker_process(false);
                    }
                } catch (Throwable $error) {
                    error_log('Google Reports internal request processor failed: ' . get_class($error) . ' / ' . $error->getMessage());
                }
            });
        }
    }
}


// Multilingual order automation is a bounded, CMS-native after-response task.
// It advances durable local events without requiring the CLI worker, Task Scheduler,
// or a manual visit to the GitHub orders page.
if (PHP_SAPI !== 'cli' && !defined('CMS_ORDER_CHATGPT_REQUEST_AUTOMATION_REGISTERED')) {
    define('CMS_ORDER_CHATGPT_REQUEST_AUTOMATION_REGISTERED', true);
    register_shutdown_function(static function () use ($config): void {
        if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true
            || !function_exists('cms_module_state_read')
            || !function_exists('cms_module_manifest')) {
            return;
        }
        try {
            // Run only after public page views. Admin pages (including GET-based
            // screens such as the media gallery) must never trigger GitHub work.
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
                return;
            }
            $requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            if (!is_string($requestPath) || preg_match('~(?:^|/)admin(?:/|$)~i', $requestPath) === 1) {
                return;
            }
            $moduleState = cms_module_state_read();
            $manifest = cms_module_manifest('multilingual');
            if (($moduleState['multilingual']['status'] ?? '') !== 'active'
                || !is_string($moduleState['multilingual']['version'] ?? null)
                || !is_string($manifest['version'] ?? null)
                || !hash_equals((string) $manifest['version'], (string) $moduleState['multilingual']['version'])) {
                return;
            }

            ignore_user_abort(true);
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            } else {
                while (ob_get_level() > 0) {
                    if (!@ob_end_flush()) break;
                }
                @flush();
            }

            // Keep each request's background work small and independent of page rendering.
            if (function_exists('set_time_limit')) @set_time_limit(8);
            require_once __DIR__ . '/content_repository.php';
            require_once __DIR__ . '/order_chatgpt_automation.php';
            cms_order_chatgpt_process_auto_events(cms_db($config), 5);
        } catch (Throwable $error) {
            error_log('Kaveh multilingual request automation failed: ' . get_class($error) . ' / ' . substr($error->getMessage(), 0, 500));
        }
    });
}
