<?php
declare(strict_types=1);

/*
 * First-run installer.
 * This endpoint deliberately does not load the application bootstrap because
 * config.php and the database schema do not exist yet.
 */

require_once dirname(__DIR__) . '/app/installation_preflight.php';
require_once dirname(__DIR__) . '/app/migration_plan.php';

$configFile = dirname(__DIR__) . '/config.php';

function installer_fail(string $message, int $status = 400): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>نصب سامانه</title><body><main><h1>نصب سامانه</h1><p>'
        . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</p></main></body></html>';
    exit;
}

if (PHP_VERSION_ID < 80500) {
    installer_fail('این سامانه به PHP نسخه 8.5 یا بالاتر نیاز دارد.', 503);
}

if (is_link($configFile) || file_exists($configFile)) {
    installer_fail('مسیر فایل تنظیمات از قبل وجود دارد؛ نصب‌کننده برای جلوگیری از جایگزینی فایل یا دنبال‌کردن symlink غیرفعال شده است.', 404);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'
    && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: GET, POST');
    installer_fail('روش درخواست مجاز نیست.', 405);
}

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if (session_status() !== PHP_SESSION_NONE) {
    installer_fail('نشست از قبل توسط بخش دیگری آغاز شده است؛ نصب متوقف شد.', 503);
}
if (ini_set('session.use_strict_mode', '1') === false
        || ini_get('session.use_strict_mode') !== '1'
        || ini_set('session.use_cookies', '1') === false
        || ini_get('session.use_cookies') !== '1'
        || ini_set('session.use_only_cookies', '1') === false
        || ini_get('session.use_only_cookies') !== '1'
        || ini_set('session.use_trans_sid', '0') === false
        || ini_get('session.use_trans_sid') !== '0'
        || ini_set('session.cookie_httponly', '1') === false
        || ini_get('session.cookie_httponly') !== '1') {
        installer_fail('تنظیمات امن نشست قابل اعمال نیست.', 503);
    }
session_name('cms_install_session');
if (session_name() !== 'cms_install_session') {
    installer_fail('نام امن نشست نصب قابل اعمال نیست.', 503);
}
if (!session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Strict',
]) || !session_start()) {
    installer_fail('شروع نشست نصب ممکن نیست.', 503);
}

if (!isset($_SESSION['installer_csrf']) || !is_string($_SESSION['installer_csrf'])) {
    $_SESSION['installer_csrf'] = bin2hex(random_bytes(32));
}

function installer_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function installer_form(string $error = ''): never
{
    $csrf = installer_escape((string) $_SESSION['installer_csrf']);
    $errorHtml = $error !== '' ? '<p class="error">' . installer_escape($error) . '</p>' : '';
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>نصب سامانه مدیریت محتوا</title><style>*{box-sizing:border-box}body{margin:0;padding:32px 16px;background:#f2f5f7;color:#20303a;font:15px Tahoma,Arial,sans-serif}main{max-width:680px;margin:auto;padding:28px;background:#fff;border:1px solid #dce4e9;border-radius:12px}h1{font-size:23px}p{line-height:1.9;color:#52636d}label{display:block;margin:16px 0 6px}input{width:100%;padding:11px;border:1px solid #cbd6dc;border-radius:7px;font:inherit}button{margin-top:22px;padding:12px 22px;border:0;border-radius:7px;background:#203d50;color:white;font:inherit;cursor:pointer}.error{padding:12px;background:#fff0f0;color:#8b2020;border-radius:7px}</style></head><body><main><h1>نصب سامانه مدیریت محتوا</h1><p>اطلاعات اتصال دیتابیس و حساب مدیر اولیه را وارد کنید. دیتابیس باید از قبل در MariaDB ساخته شده باشد.</p>' . $errorHtml . '<form method="post" autocomplete="off"><input type="hidden" name="csrf" value="' . $csrf . '"><label for="site_name">نام سایت</label><input id="site_name" name="site_name" maxlength="360" required value="My Website"><label for="brand_reference_folder">مسیر نسبی بانک دانش برند (نسبت به ریشه مخزن)</label><input id="brand_reference_folder" name="brand_reference_folder" maxlength="512" required value="your-site/docs-brand"><label for="private_path">مسیر کامل فضای ذخیره‌سازی خصوصی</label><input id="private_path" name="private_path" maxlength="4096" required ><label for="db_host">میزبان دیتابیس</label><input id="db_host" name="db_host" autocapitalize="none" spellcheck="false" maxlength="255" required value="127.0.0.1"><label for="db_name">نام دیتابیس</label><input id="db_name" name="db_name" autocapitalize="none" spellcheck="false" maxlength="64" required><label for="db_user">نام کاربری دیتابیس</label><input id="db_user" name="db_user" autocapitalize="none" spellcheck="false" maxlength="128" required><label for="db_password">گذرواژه دیتابیس</label><input id="db_password" name="db_password" type="password" maxlength="1024"><label for="admin_username">نام کاربری مدیر</label><input id="admin_username" name="admin_username" autocapitalize="none" spellcheck="false" autocomplete="username" minlength="3" maxlength="64" required><label for="admin_password">گذرواژه مدیر (حداقل 14 نویسه)</label><input id="admin_password" name="admin_password" type="password" autocomplete="new-password" minlength="14" maxlength="4096" required><label for="admin_password_confirm">تکرار گذرواژه مدیر</label><input id="admin_password_confirm" name="admin_password_confirm" type="password" autocomplete="new-password" minlength="14" maxlength="4096" required><button type="submit">بررسی و نصب</button></form></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    installer_form();
}

$postedToken = $_POST['csrf'] ?? null;
if (!is_string($postedToken) || !hash_equals((string) $_SESSION['installer_csrf'], $postedToken)) {
    installer_form('درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.');
}

// Rotate the installer session identifier after validating the form token.
if (!session_regenerate_id(true)) {
    installer_form('تغییر شناسه امن نشست نصب ممکن نیست؛ دوباره صفحه را باز کنید.');
}
$_SESSION['installer_csrf'] = bin2hex(random_bytes(32));

$requiredStringFields = [
    'site_name',
    'brand_reference_folder',
    'private_path',
    'db_host',
    'db_name',
    'db_user',
    'db_password',
    'admin_username',
    'admin_password',
    'admin_password_confirm',
];
foreach ($requiredStringFields as $fieldName) {
    if (!isset($_POST[$fieldName]) || !is_string($_POST[$fieldName])) {
        installer_form('ساختار یکی از ورودی‌ها معتبر نیست؛ فرم را دوباره ارسال کنید.');
    }
}

$siteName = trim($_POST['site_name']);
$brandReferenceFolder = trim($_POST['brand_reference_folder']);
$privateInput = $_POST['private_path'];
$dbHost = trim($_POST['db_host']);
$dbName = trim($_POST['db_name']);
$dbUser = trim($_POST['db_user']);
$dbPassword = $_POST['db_password'];
$adminUsername = trim($_POST['admin_username']);
$adminPassword = $_POST['admin_password'];
$adminPasswordConfirm = $_POST['admin_password_confirm'];

if (!cms_installation_site_name_is_valid($siteName)
    || !cms_installation_brand_reference_folder_is_valid($brandReferenceFolder)
    || !cms_installation_path_input_is_valid($privateInput) || strlen($privateInput) > 4096
    || $dbHost === '' || !preg_match('/\A[a-zA-Z0-9._:-]{1,255}\z/D', $dbHost)
    || !preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D', $dbName)
    || $dbUser === '' || strlen($dbUser) > 128 || strlen($dbPassword) > 1024
    || !preg_match('/\A[a-zA-Z0-9_.@-]{3,64}\z/D', $adminUsername)
    || strlen($adminPassword) < 14 || strlen($adminPassword) > 4096
    || !hash_equals($adminPassword, $adminPasswordConfirm)) {
    installer_form('یکی از ورودی‌ها معتبر نیست یا گذرواژه مدیر با تکرار آن یکسان نیست.');
}

$projectRootInput = dirname(__DIR__);
$documentRootInput = isset($_SERVER['DOCUMENT_ROOT']) ? (string) $_SERVER['DOCUMENT_ROOT'] : '';
$projectRootInputValid = cms_installation_path_input_is_valid($projectRootInput);
$documentRootInputValid = cms_installation_path_input_is_valid($documentRootInput);
$privateInputValid = cms_installation_path_input_is_valid($privateInput);
$privatePath = $privateInputValid ? realpath($privateInput) : false;
$documentRoot = $documentRootInputValid ? realpath($documentRootInput) : false;
if (!$projectRootInputValid || !$documentRootInputValid || !$privateInputValid
    || cms_installation_path_has_symlink_component($projectRootInput)
    || cms_installation_path_has_symlink_component($documentRootInput)
    || cms_installation_path_has_symlink_component($privateInput)
    || cms_installation_path_is_root((string) realpath($projectRootInput))
    || $privatePath === false || !is_dir($privatePath) || !is_readable($privatePath) || !is_writable($privatePath)) {
    installer_form('پوشه خصوصی باید از قبل وجود داشته و برای PHP قابل خواندن و نوشتن باشد.');
}
if ($documentRoot === false) {
    installer_form('تشخیص DocumentRoot وب‌سرور ممکن نیست؛ نصب متوقف شد.');
}

$isPrivateFilesystemRoot = cms_installation_path_is_root($privatePath);
if ($isPrivateFilesystemRoot) {
    installer_form('فضای ذخیره‌سازی خصوصی نمی‌تواند ریشه یک درایو یا فایل‌سیستم باشد.');
}

if (cms_installation_path_is_within($privatePath, $documentRoot)) {
    installer_form('فضای ذخیره‌سازی خصوصی باید خارج از DocumentRoot باشد.');
}

clearstatcache(true, $privatePath);
$privateRootBefore = @lstat($privatePath);
if (!is_array($privateRootBefore)
    || (($privateRootBefore['mode'] & 0170000) !== 0040000)
    || is_link($privatePath)) {
    installer_form('هویت پوشه اصلی فضای خصوصی معتبر نیست.');
}
if (PHP_OS_FAMILY !== 'Windows') {
    if (!@chmod($privatePath, 0700)) {
        installer_form('تنظیم مجوز 0700 برای پوشه اصلی فضای خصوصی ممکن نیست.');
    }
    clearstatcache(true, $privatePath);
    $privateRootAfter = @lstat($privatePath);
    if (!is_array($privateRootAfter)
        || (($privateRootAfter['mode'] & 0170000) !== 0040000)
        || $privateRootBefore['dev'] !== $privateRootAfter['dev']
        || $privateRootBefore['ino'] !== $privateRootAfter['ino']
        || !cms_installation_directory_permissions_safe($privatePath)) {
        installer_form('مجوز یا هویت پوشه اصلی فضای خصوصی پس از تنظیم تغییر کرده است.');
    }
}

foreach (['json', 'security'] as $directoryName) {
    $directory = $privatePath . DIRECTORY_SEPARATOR . $directoryName;
    if (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
        installer_form('امکان آماده‌سازی پوشه‌های خصوصی وجود ندارد.');
    }
    if (is_link($directory) || !is_dir($directory) || !is_writable($directory)) {
        installer_form('یکی از پوشه‌های خصوصی معتبر یا قابل نوشتن نیست.');
    }
    clearstatcache(true, $directory);
    $directoryBeforeChmod = @lstat($directory);
    if (!is_array($directoryBeforeChmod)
        || (($directoryBeforeChmod['mode'] & 0170000) !== 0040000)
        || is_link($directory)) {
        installer_form('هویت پوشه خصوصی پیش از تنظیم مجوز قابل تأیید نیست.');
    }
    if (!@chmod($directory, 0700)) {
        installer_form('مجوزهای امن پوشه خصوصی قابل تنظیم نیست؛ نصب متوقف شد.');
    }
    clearstatcache(true, $directory);
    $directoryAfterChmod = @lstat($directory);
    if (!is_array($directoryAfterChmod)
        || (($directoryAfterChmod['mode'] & 0170000) !== 0040000)
        || $directoryBeforeChmod['dev'] !== $directoryAfterChmod['dev']
        || $directoryBeforeChmod['ino'] !== $directoryAfterChmod['ino']
        || is_link($directory) || !is_dir($directory) || !is_writable($directory)
        || !cms_installation_directory_permissions_safe($directory)) {
        installer_form('هویت یا اعتبار پوشه خصوصی پس از تنظیم مجوز تغییر کرده است.');
    }
}

$guardPath = $privatePath . DIRECTORY_SEPARATOR . 'installer.guard';
if (is_link($guardPath)) {
    installer_form('فایل قفل نصب معتبر نیست.');
}
$guardHandle = @fopen($guardPath, 'c+b');
if ($guardHandle === false || !flock($guardHandle, LOCK_EX | LOCK_NB)) {
    if (is_resource($guardHandle)) {
        fclose($guardHandle);
    }
    installer_form('فرایند نصب دیگری در حال اجرا است؛ کمی بعد دوباره تلاش کنید.');
}
$guardHandleInfo = fstat($guardHandle);
$guardPathInfo = @lstat($guardPath);
if (!is_array($guardHandleInfo) || !is_array($guardPathInfo)
    || (($guardHandleInfo['mode'] & 0170000) !== 0100000)
    || (($guardPathInfo['mode'] & 0170000) !== 0100000)
    || $guardHandleInfo['dev'] !== $guardPathInfo['dev']
    || $guardHandleInfo['ino'] !== $guardPathInfo['ino']) {
    fclose($guardHandle);
    installer_form('هویت فایل قفل نصب معتبر نیست.');
}
if (!@chmod($guardPath, 0600)) {
    flock($guardHandle, LOCK_UN);
    fclose($guardHandle);
    installer_form('مجوزهای امن فایل قفل نصب قابل تنظیم نیست؛ نصب متوقف شد.');
}
$guardFinalInfo = @lstat($guardPath);
$guardFinalHandleInfo = fstat($guardHandle);
if (!is_array($guardFinalInfo) || !is_array($guardFinalHandleInfo)
    || (($guardFinalInfo['mode'] & 0170000) !== 0100000)
    || $guardFinalInfo['dev'] !== $guardFinalHandleInfo['dev']
    || $guardFinalInfo['ino'] !== $guardFinalHandleInfo['ino']) {
    flock($guardHandle, LOCK_UN);
    fclose($guardHandle);
    installer_form('هویت فایل قفل نصب پس از تنظیم مجوز تغییر کرده است.');
}

$createdUsersTable = false;
$createdRolesTable = false;
$createdPermissionsTable = false;
$createdRolePermissionsTable = false;
$createdUserRolesTable = false;
$createdContentItemsTable = false;
$createdContentCategoriesTable = false;
$createdMediaItemsTable = false;
$createdSiteMenusTable = false;
$createdSiteSettingsTable = false;
$createdSiteSyncApiKeysTable = false;
$createdSiteSyncChangesTable = false;
$createdSiteSyncIdempotencyTable = false;
$createdMigrationsTable = false;
$configActivated = false;
$temporaryConfig = null;
$temporaryConfigIdentity = null;
$installLockPath = $privatePath . DIRECTORY_SEPARATOR . 'installed.lock';
$installLockCreated = false;
$installLockIdentity = null;
$databaseLockAcquired = false;

// Detect an existing or dangling installation marker before touching the DB.
// The later exclusive create remains authoritative against concurrent changes.
if (file_exists($installLockPath) || is_link($installLockPath)) {
    flock($guardHandle, LOCK_UN);
    fclose($guardHandle);
    installer_form('نشانگر نصب از قبل وجود دارد؛ برای جلوگیری از تغییر دیتابیس، نصب متوقف شد.');
}

// Recheck the public config destination after obtaining the installer lock and
// immediately before any database connection or schema mutation.
clearstatcache(true, $configFile);
if (is_link($configFile) || file_exists($configFile)) {
    flock($guardHandle, LOCK_UN);
    fclose($guardHandle);
    installer_form('مسیر فایل تنظیمات پس از شروع درخواست نصب ایجاد شده است؛ هیچ تغییری در دیتابیس انجام نشد.');
}

try {
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbName);
    $pdo = new PDO($dsn, $dbUser, $dbPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $databaseLock = $pdo->query("SELECT GET_LOCK('cms_schema_migrations', 10)")->fetchColumn();
    if ((string) $databaseLock !== '1') {
        throw new RuntimeException('Database installation lock could not be acquired.');
    }
    $databaseLockAcquired = true;

    $existingTableCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
    )->fetchColumn();
    if ($existingTableCount !== 0) {
        // Throw into the shared failure path so the installer always releases
        // its exclusive guard and performs the same cleanup/error handling.
        throw new RuntimeException('Installation requires an empty database.');
    }

    $pdo->exec("CREATE TABLE schema_migrations (
        version VARCHAR(100) NOT NULL,
        checksum CHAR(64) NOT NULL,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (version)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $createdMigrationsTable = true;

    $migrationPath = dirname(__DIR__) . '/database/migrations/001_create_users.sql';
    $resolvedMigrationPath = realpath($migrationPath);
    if (is_link($migrationPath) || $resolvedMigrationPath === false || !is_file($resolvedMigrationPath)) {
        throw new RuntimeException('Initial database migration is missing or unsafe.');
    }
    $migrationSql = file_get_contents($resolvedMigrationPath);
    if (!is_string($migrationSql) || trim($migrationSql) === '') {
        throw new RuntimeException('Initial database migration is empty or unreadable.');
    }
    $pdo->exec($migrationSql);
    $createdUsersTable = true;

    $migrationRecord = $pdo->prepare(
        'INSERT INTO schema_migrations (version, checksum) VALUES (:version, :checksum)'
    );
    $migrationRecord->execute([
        'version' => '001_create_users',
        'checksum' => hash('sha256', $migrationSql),
    ]);

    $additionalMigrations = [
        ['002_create_roles', 'roles', 'createdRolesTable'],
        ['003_create_permissions', 'permissions', 'createdPermissionsTable'],
        ['004_create_role_permissions', 'role_permissions', 'createdRolePermissionsTable'],
        ['005_create_user_roles', 'user_roles', 'createdUserRolesTable'],
        ['006_add_user_auth_version', 'users', 'createdUsersTable'],
        ['007_create_content_items', 'content_items', 'createdContentItemsTable'],
        ['008_create_media_items', 'media_items', 'createdMediaItemsTable'],
        ['009_add_media_visibility', 'media_items', 'createdMediaItemsTable'],
        ['010_create_site_menus', 'site_menus', 'createdSiteMenusTable'],
        ['011_create_site_settings', 'site_settings', 'createdSiteSettingsTable'],
        ['012_add_primary_menu_setting', 'site_settings', 'createdSiteSettingsTable'],
        ['013_add_content_seo_keyword', 'content_items', 'createdContentItemsTable'],
        ['014_remove_media_visibility', 'media_items', 'createdMediaItemsTable'],
        ['015_add_user_profile_names', 'users', 'createdUsersTable'],
        ['016_menu_footer_builder', 'site_menus', 'createdSiteMenusTable'],
        ['017_site_homepage_pages', 'site_settings', 'createdSiteSettingsTable'],
        ['018_create_content_categories', 'content_categories', 'createdContentCategoriesTable'],
        ['019_navigation_appearance', 'site_menus', 'createdSiteMenusTable'],
        ['020_media_original_filenames', 'media_items', 'createdMediaItemsTable'],
        ['021_add_content_robots', 'content_items', 'createdContentItemsTable'],
        ['022_add_media_content_sha256', 'media_items', 'createdMediaItemsTable'],
        ['023_add_site_favicon', 'site_settings', 'createdSiteSettingsTable'],
        ['024_default_article_category', 'site_settings', 'createdSiteSettingsTable'],
        ['025_site_sync_bridge', 'site_sync_api_keys', 'createdSiteSyncApiKeysTable'],
        ['026_contact_form_email', 'site_settings', 'createdSiteSettingsTable'],
        ['027_normalize_menu_slug_collations', 'site_settings', 'createdSiteSettingsTable'],
    ];
    foreach ($additionalMigrations as [$version, $tableName, $createdFlag]) {
        $migrationPath = dirname(__DIR__) . '/database/migrations/' . $version . '.sql';
        $resolvedMigrationPath = realpath($migrationPath);
        if (is_link($migrationPath) || $resolvedMigrationPath === false || !is_file($resolvedMigrationPath)) {
            throw new RuntimeException('A database migration is missing or unsafe.');
        }
        $migrationSql = file_get_contents($resolvedMigrationPath);
        if (!is_string($migrationSql) || trim($migrationSql) === '') {
            throw new RuntimeException('A database migration is empty or unreadable.');
        }
        if (in_array($version, ['010_create_site_menus', '016_menu_footer_builder'], true)) {
            // Mark before DDL so partial two-table creation is cleaned up safely.
            $createdSiteMenusTable = true;
        }
        if (in_array($version, ['011_create_site_settings', '012_add_primary_menu_setting', '016_menu_footer_builder'], true)) {
            $createdSiteSettingsTable = true;
        }
        if ($version === '013_add_content_seo_keyword') {
            $createdContentItemsTable = true;
        }
        if ($version === '018_create_content_categories') {
            $createdContentCategoriesTable = true;
        }
        if ($version === '019_navigation_appearance') {
            // Migration 019 changes both tables; cleanup must remove both if either ALTER fails.
            $createdSiteMenusTable = true;
            $createdSiteSettingsTable = true;
        }
        if ($version === '020_media_original_filenames') {
            // Mark before ALTER so a partially applied statement is cleaned up safely.
            $createdMediaItemsTable = true;
        }
        if ($version === '022_add_media_content_sha256') {
            // Mark before ALTER so a partially applied digest migration is cleaned up safely.
            $createdMediaItemsTable = true;
        }
        if (in_array($version, ['023_add_site_favicon', '024_default_article_category', '026_contact_form_email'], true)) {
            // Mark before ALTER so a failed settings-column migration is cleaned up safely.
            $createdSiteSettingsTable = true;
        }
        if ($version === '025_site_sync_bridge') {
            // The bridge migration creates three related tables; mark all before DDL for safe cleanup.
            $createdSiteSyncApiKeysTable = true;
            $createdSiteSyncChangesTable = true;
            $createdSiteSyncIdempotencyTable = true;
            $statements = preg_split('/;\\s*(?:\\r?\\n|$)/', trim($migrationSql));
            $statements = is_array($statements)
                ? array_values(array_filter($statements, static fn (string $sql): bool => trim($sql) !== ''))
                : [];
            if (count($statements) !== 4
                || preg_match('/\\ACREATE TABLE IF NOT EXISTS site_sync_api_keys\\s*\\(/i', trim($statements[0])) !== 1
                || preg_match('/\\ACREATE TABLE IF NOT EXISTS site_sync_changes\\s*\\(/i', trim($statements[1])) !== 1
                || preg_match('/\\ACREATE TABLE IF NOT EXISTS site_sync_idempotency\\s*\\(/i', trim($statements[2])) !== 1
                || preg_match('/\\AINSERT INTO site_sync_changes\\s*\\(/i', trim($statements[3])) !== 1) {
                throw new RuntimeException('Site synchronization migration statements failed review.');
            }
            foreach ($statements as $statement) $pdo->exec(trim($statement));
            if (cms_migration_site_sync_bridge_database_state($pdo) !== 'present') {
                throw new RuntimeException('Site synchronization schema verification failed.');
            }
        } else {
            $pdo->exec($migrationSql);
        }
        ${$createdFlag} = true;
        $migrationRecord->execute([
            'version' => $version,
            'checksum' => hash('sha256', $migrationSql),
        ]);
    }

    $roleInsert = $pdo->prepare(
        "INSERT INTO roles (name, slug, is_system) VALUES (:name, 'super_admin', 1)"
    );
    $roleInsert->execute(['name' => 'مدیر کل']);
    $superAdminRoleId = (int) $pdo->lastInsertId();

    $permissionDefinitions = [
        ['مشاهده داشبورد', 'dashboard.view'],
        ['مدیریت محتوا', 'content.manage'],
        ['مدیریت رسانه', 'media.manage'],
        ['مدیریت فهرست‌ها', 'menus.manage'],
        ['مدیریت تنظیمات', 'settings.manage'],
        ['مدیریت کاربران', 'users.manage'],
        ['مدیریت نقش‌ها', 'roles.manage'],
        ['مدیریت ماژول‌ها', 'modules.manage'],
        ['مدیریت صفحه‌ساز', 'builder.manage'],
        ['مدیریت سئو', 'seo.manage'],
        ['مدیریت ترجمه‌ها', 'translations.manage'],
    ];
    $permissionInsert = $pdo->prepare(
        'INSERT INTO permissions (name, slug) VALUES (:name, :slug)'
    );
    $rolePermissionInsert = $pdo->prepare(
        'INSERT INTO role_permissions (role_id, permission_id) VALUES (:role_id, :permission_id)'
    );
    foreach ($permissionDefinitions as [$permissionName, $permissionSlug]) {
        $permissionInsert->execute(['name' => $permissionName, 'slug' => $permissionSlug]);
        $rolePermissionInsert->execute([
            'role_id' => $superAdminRoleId,
            'permission_id' => (int) $pdo->lastInsertId(),
        ]);
    }

    $passwordHash = password_hash($adminPassword, PASSWORD_DEFAULT);
    if (!is_string($passwordHash)) {
        throw new RuntimeException('Password hashing failed.');
    }
    $insert = $pdo->prepare("INSERT INTO users (username, password_hash, status) VALUES (:username, :password_hash, 'active')");
    $insert->execute(['username' => $adminUsername, 'password_hash' => $passwordHash]);
    $assignRole = $pdo->prepare(
        'INSERT INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)'
    );
    $assignRole->execute([
        'user_id' => (int) $pdo->lastInsertId(),
        'role_id' => $superAdminRoleId,
    ]);

    $projectRootReal = realpath($projectRootInput);
    $basePath = '';
    if ($projectRootReal !== false && cms_installation_path_is_within($projectRootReal, $documentRoot)
        && rtrim(str_replace('\\', '/', $projectRootReal), '/') !== rtrim(str_replace('\\', '/', $documentRoot), '/')) {
        $projectNormalized = rtrim(str_replace('\\', '/', $projectRootReal), '/');
        $documentNormalized = rtrim(str_replace('\\', '/', $documentRoot), '/');
        $basePath = '/' . trim(substr($projectNormalized, strlen($documentNormalized)), '/');
    }

    $scheme = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
    $host = is_string($_SERVER['HTTP_HOST'] ?? null) ? trim($_SERVER['HTTP_HOST']) : '';
    $siteOrigin = $host !== '' && filter_var($scheme . '://' . $host, FILTER_VALIDATE_URL) !== false
        ? $scheme . '://' . $host : '';

    // A new installation always receives a fresh identity; it is never derived from its domain or name.
    $siteId = cms_installation_generate_site_id();
    $installationId = cms_installation_generate_installation_id();
    $config = [
        'site_id' => $siteId,
        'installation_id' => $installationId,
        'site_name' => $siteName,
        'brand_reference_folder' => $brandReferenceFolder,
        'site_origin' => $siteOrigin,
        'base_path' => $basePath,
        'private_path' => $privatePath,
        'db' => [
            'host' => $dbHost,
            'name' => $dbName,
            'user' => $dbUser,
            'password' => $dbPassword,
        ],
    ];
    $configSource = "<?php\ndeclare(strict_types=1);\n\nreturn " . var_export($config, true) . ";\n";
    $temporaryConfig = $configFile . '.' . bin2hex(random_bytes(16)) . '.tmp';
    $temporaryConfigCreated = false;
    if (is_link($configFile) || file_exists($configFile)) {
        throw new RuntimeException('Config destination already exists.');
    }
    // Exclusive creation avoids following or truncating a pre-existing path.
    $configHandle = @fopen($temporaryConfig, 'x+b');
    if ($configHandle === false) {
        // Exclusive creation failed: this process does not own the path and
        // must never attempt to remove a pre-existing colliding file.
        throw new RuntimeException('Temporary config could not be created exclusively.');
    }
    $temporaryConfigCreated = true;
    try {
        $configHandleInfo = fstat($configHandle);
        $configPathInfo = @lstat($temporaryConfig);
        if (!is_array($configHandleInfo) || !is_array($configPathInfo)
            || (($configHandleInfo['mode'] & 0170000) !== 0100000)
            || (($configPathInfo['mode'] & 0170000) !== 0100000)
            || $configHandleInfo['dev'] !== $configPathInfo['dev']
            || $configHandleInfo['ino'] !== $configPathInfo['ino']) {
            throw new RuntimeException('Temporary config identity check failed.');
        }
        $temporaryConfigIdentity = [
            'dev' => $configHandleInfo['dev'],
            'ino' => $configHandleInfo['ino'],
        ];
        if (!@chmod($temporaryConfig, 0600)) {
            throw new RuntimeException('Temporary config permissions could not be secured.');
        }
        $offset = 0;
        $configLength = strlen($configSource);
        while ($offset < $configLength) {
            $written = fwrite($configHandle, substr($configSource, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('Temporary config write failed.');
            }
            $offset += $written;
        }
        if (!fflush($configHandle)
            || (function_exists('fsync') && !fsync($configHandle))) {
            throw new RuntimeException('Temporary config flush failed.');
        }
        $configFinalInfo = fstat($configHandle);
        if (!is_array($configFinalInfo) || $configFinalInfo['size'] !== $configLength) {
            throw new RuntimeException('Temporary config verification failed.');
        }
    } finally {
        fclose($configHandle);
    }

    // Create the marker exclusively so an existing file or symlink cannot be
    // followed or overwritten between a prior existence check and the write.
    $installLockHandle = @fopen($installLockPath, 'x+b');
    if ($installLockHandle === false) {
        throw new RuntimeException('Install marker could not be created exclusively.');
    }
    $installLockCreated = true;
    try {
        $markerHandleInfo = fstat($installLockHandle);
        $markerPathInfo = @lstat($installLockPath);
        if (!is_array($markerHandleInfo) || !is_array($markerPathInfo)
            || (($markerHandleInfo['mode'] & 0170000) !== 0100000)
            || (($markerPathInfo['mode'] & 0170000) !== 0100000)
            || $markerHandleInfo['dev'] !== $markerPathInfo['dev']
            || $markerHandleInfo['ino'] !== $markerPathInfo['ino']) {
            throw new RuntimeException('Install marker identity check failed.');
        }
        $installLockIdentity = [
            'dev' => $markerHandleInfo['dev'],
            'ino' => $markerHandleInfo['ino'],
        ];
        if (!@chmod($installLockPath, 0600)) {
            throw new RuntimeException('Install marker permissions could not be secured.');
        }
        $lockContents = "site_id=" . $siteId . "\ninstallation_id=" . $installationId . "\ninstalled_at=" . gmdate('c') . "\n";
        $offset = 0;
        $length = strlen($lockContents);
        while ($offset < $length) {
            $written = fwrite($installLockHandle, substr($lockContents, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('Install marker write failed.');
            }
            $offset += $written;
        }
        if (!fflush($installLockHandle)
            || (function_exists('fsync') && !fsync($installLockHandle))) {
            throw new RuntimeException('Install marker flush failed.');
        }
        $markerFinalInfo = fstat($installLockHandle);
        if (!is_array($markerFinalInfo) || $markerFinalInfo['size'] !== $length) {
            throw new RuntimeException('Install marker verification failed.');
        }
    } finally {
        fclose($installLockHandle);
    }

    if ($databaseLockAcquired) {
        $released = $pdo->query("SELECT RELEASE_LOCK('cms_schema_migrations')")->fetchColumn();
        if ($released !== 1 && $released !== '1') {
            throw new RuntimeException('Database installation lock release could not be confirmed.');
        }
        $databaseLockAcquired = false;
    }

    // Publish by creating a hard link: unlike rename(), link() fails if the
    // destination already exists, so a concurrent file cannot be overwritten.
    // The temporary file and destination are siblings on the same filesystem.
    if (!@link($temporaryConfig, $configFile)) {
        throw new RuntimeException('Config file could not be published without replacement.');
    }
    $configActivated = true;

    // The final config is already complete and active. Failure to remove the
    // temporary name must not roll back or misreport the successful publish.
    $temporaryPathInfo = @lstat($temporaryConfig);
    $temporaryMatches = is_array($temporaryPathInfo)
        && (($temporaryPathInfo['mode'] & 0170000) === 0100000)
        && is_array($temporaryConfigIdentity)
        && $temporaryPathInfo['dev'] === $temporaryConfigIdentity['dev']
        && $temporaryPathInfo['ino'] === $temporaryConfigIdentity['ino'];
    if ($temporaryMatches && @unlink($temporaryConfig)) {
        $temporaryConfig = null;
    } else {
        error_log('CMS installer could not remove the temporary config name after publishing config.php.');
    }

    flock($guardHandle, LOCK_UN);
    fclose($guardHandle);
    $_SESSION = [];
    session_destroy();
    header('Location: ../admin/login.php', true, 303);
    exit;
} catch (Throwable $exception) {
    $cleanupComplete = true;
    if (!$configActivated) {
        if ($temporaryConfigCreated && is_string($temporaryConfig)) {
            $temporaryPathInfo = @lstat($temporaryConfig);
            $temporaryMatches = is_array($temporaryPathInfo)
                && (($temporaryPathInfo['mode'] & 0170000) === 0100000)
                && is_array($temporaryConfigIdentity)
                && $temporaryPathInfo['dev'] === $temporaryConfigIdentity['dev']
                && $temporaryPathInfo['ino'] === $temporaryConfigIdentity['ino'];
            if (!$temporaryMatches || !@unlink($temporaryConfig)) {
                $cleanupComplete = false;
                error_log('CMS installer cleanup could not safely remove its temporary config file.');
            } else {
                $temporaryConfigCreated = false;
            }
        }
        if (isset($pdo) && $pdo instanceof PDO) {
            if ($createdSiteSettingsTable) {
                try {
                    $pdo->exec('DROP TABLE IF EXISTS site_settings');
                } catch (Throwable) {
                    $cleanupComplete = false;
                    error_log('CMS installer cleanup could not remove the site settings table.');
                }
            }
            if ($createdSiteMenusTable) {
                foreach (['site_menu_items', 'site_menus'] as $menuTable) {
                    try {
                        $pdo->exec('DROP TABLE IF EXISTS ' . $menuTable);
                    } catch (Throwable) {
                        $cleanupComplete = false;
                        error_log('CMS installer cleanup could not remove a newly-created menu table.');
                    }
                }
            }
            if ($createdContentCategoriesTable) {
                foreach (['content_item_categories', 'content_categories'] as $categoryTable) {
                    try {
                        $pdo->exec('DROP TABLE IF EXISTS ' . $categoryTable);
                    } catch (Throwable) {
                        $cleanupComplete = false;
                        error_log('CMS installer cleanup could not remove a newly-created category table.');
                    }
                }
            }
            foreach ([
                'site_sync_idempotency' => $createdSiteSyncIdempotencyTable,
                'site_sync_changes' => $createdSiteSyncChangesTable,
                'site_sync_api_keys' => $createdSiteSyncApiKeysTable,
                'media_items' => $createdMediaItemsTable,
                'content_items' => $createdContentItemsTable,
                'user_roles' => $createdUserRolesTable,
                'role_permissions' => $createdRolePermissionsTable,
                'permissions' => $createdPermissionsTable,
                'roles' => $createdRolesTable,
            ] as $tableName => $wasCreated) {
                if ($wasCreated) {
                    try {
                        $pdo->exec('DROP TABLE IF EXISTS ' . $tableName);
                    } catch (Throwable) {
                        $cleanupComplete = false;
                        error_log('CMS installer cleanup could not remove a newly-created installation table.');
                    }
                }
            }
            if ($createdUsersTable) {
                try {
                    $pdo->exec('DROP TABLE users');
                } catch (Throwable) {
                    $cleanupComplete = false;
                    error_log('CMS installer cleanup could not remove its newly-created users table.');
                }
            }
            if ($createdMigrationsTable) {
                try {
                    $pdo->exec('DROP TABLE schema_migrations');
                } catch (Throwable) {
                    $cleanupComplete = false;
                    error_log('CMS installer cleanup could not remove its newly-created migration table.');
                }
            }
        }
        if ($databaseLockAcquired && isset($pdo) && $pdo instanceof PDO) {
            try {
                $released = $pdo->query("SELECT RELEASE_LOCK('cms_schema_migrations')")->fetchColumn();
                if ($released !== 1 && $released !== '1') {
                    throw new RuntimeException('Database installation lock release was not confirmed.');
                }
                $databaseLockAcquired = false;
            } catch (Throwable) {
                $cleanupComplete = false;
                error_log('CMS installer could not confirm release of the database installation lock.');
            }
        }
        // Keep the installation marker until all database rollback attempts
        // have succeeded. Otherwise a failed DROP could leave an unmarked,
        // partially installed database that looks like a fresh installation.
        if ($cleanupComplete && $installLockCreated) {
            $markerPathInfo = @lstat($installLockPath);
            $markerMatches = is_array($markerPathInfo)
                && (($markerPathInfo['mode'] & 0170000) === 0100000)
                && is_array($installLockIdentity)
                && $markerPathInfo['dev'] === $installLockIdentity['dev']
                && $markerPathInfo['ino'] === $installLockIdentity['ino'];
            if (!$markerMatches || !@unlink($installLockPath)) {
                $cleanupComplete = false;
                error_log('CMS installer cleanup could not safely remove its install marker.');
            }
        }
    }
    error_log('CMS installer failed: ' . get_class($exception));
    flock($guardHandle, LOCK_UN);
    fclose($guardHandle);
    $failureMessage = $cleanupComplete
        ? 'نصب کامل نشد و منابع ایجادشده در این تلاش پاک‌سازی شدند. اتصال دیتابیس و مجوز نوشتن را بررسی کنید.'
        : 'نصب کامل نشد و پاک‌سازی کامل تأیید نشد. پیش از تلاش دوباره، فایل‌های تنظیمات و نشانگر نصب و جدول‌های دیتابیس را بررسی کنید.';
    installer_form($failureMessage);
}
