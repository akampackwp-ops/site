<?php
declare(strict_types=1);

/**
 * One-time, local-only upgrade of a pre-site-identity installation.
 * Usage: php bin/migrate-legacy-installation.php akampack/docs-brand
 * This never connects to or modifies the database.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$root = dirname(__DIR__);
$configFile = $root . DIRECTORY_SEPARATOR . 'config.php';
$helper = $root . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'installation_preflight.php';
if (!is_file($helper) || is_link($helper)) {
    fwrite(STDERR, "Preflight helper is missing or unsafe.\n");
    exit(1);
}
require_once $helper;

$brandFolder = $argv[1] ?? '';
if (!cms_installation_brand_reference_folder_is_valid($brandFolder)
    || !cms_installation_brand_reference_folder_resolves_safely(dirname($root), $brandFolder)) {
    fwrite(STDERR, "Pass a valid existing brand folder, for example: akampack/docs-brand\n");
    exit(1);
}
if (is_link($configFile) || !is_file($configFile) || !is_readable($configFile)) {
    fwrite(STDERR, "config.php is missing, unreadable, or a symlink. No changes made.\n");
    exit(1);
}

try {
    $config = require $configFile;
} catch (Throwable $error) {
    fwrite(STDERR, "config.php could not be loaded. No changes made.\n");
    exit(1);
}
if (!is_array($config)
    || !isset($config['site_name'], $config['private_path'], $config['db'])
    || !cms_installation_site_name_is_valid($config['site_name'])
    || !is_array($config['db'])) {
    fwrite(STDERR, "Legacy config is incomplete. No changes made.\n");
    exit(1);
}
foreach (['host', 'name', 'user', 'password'] as $key) {
    if (!isset($config['db'][$key]) || !is_string($config['db'][$key])) {
        fwrite(STDERR, "Database configuration is incomplete. No changes made.\n");
        exit(1);
    }
}
if (array_key_exists('site_id', $config) || array_key_exists('installation_id', $config)
    || array_key_exists('brand_reference_folder', $config)) {
    fwrite(STDERR, "Config is partially migrated or already migrated; automatic repair is refused.\n");
    exit(1);
}

$privateInput = $config['private_path'];
if (!cms_installation_path_input_is_valid($privateInput)
    || cms_installation_path_has_symlink_component($privateInput)) {
    fwrite(STDERR, "Private path is invalid or contains a symlink. No changes made.\n");
    exit(1);
}
$private = realpath($privateInput);
$rootReal = realpath($root);
if ($private === false || $rootReal === false || !is_dir($private)
    || cms_installation_path_is_root($private)
    || cms_installation_path_is_within($private, $rootReal)
    || !cms_installation_directory_permissions_safe($private)
    || !is_readable($private) || !is_writable($private)) {
    fwrite(STDERR, "Private storage is not a valid independent directory outside this installation. No changes made.\n");
    exit(1);
}
foreach (['json', 'security'] as $dir) {
    $path = $private . DIRECTORY_SEPARATOR . $dir;
    if (is_link($path) || !is_dir($path) || !is_readable($path) || !is_writable($path)) {
        fwrite(STDERR, "Private subdirectory {$dir} is missing or unsafe. No changes made.\n");
        exit(1);
    }
}
$lockFile = $private . DIRECTORY_SEPARATOR . 'installed.lock';
if (is_link($lockFile) || !is_file($lockFile) || !is_readable($lockFile)) {
    fwrite(STDERR, "Legacy installed.lock is missing or unsafe. No changes made.\n");
    exit(1);
}
$oldLock = file_get_contents($lockFile);
if (!is_string($oldLock)
    || preg_match('/\Ainstalled_at=[^\r\n]+\r?\n?\z/D', $oldLock) !== 1) {
    fwrite(STDERR, "Lock is not the recognized date-only legacy format. No changes made.\n");
    exit(1);
}

$siteId = cms_installation_generate_site_id();
$installationId = cms_installation_generate_installation_id();
while (hash_equals($siteId, $installationId)) {
    $installationId = cms_installation_generate_installation_id();
}
$config['site_id'] = $siteId;
$config['installation_id'] = $installationId;
$config['brand_reference_folder'] = $brandFolder;

if (!cms_installation_runtime_config_is_valid($config)
    || !cms_installation_brand_reference_folder_resolves_safely(dirname($root), $brandFolder)) {
    fwrite(STDERR, "Generated configuration did not pass validation. No changes made.\n");
    exit(1);
}

$backupRoot = $private . DIRECTORY_SEPARATOR . 'legacy-installation-backups';
if (is_link($backupRoot) || (file_exists($backupRoot) && !is_dir($backupRoot))) {
    fwrite(STDERR, "Backup destination is unsafe. No changes made.\n");
    exit(1);
}
if (!is_dir($backupRoot) && !mkdir($backupRoot, 0700)) {
    fwrite(STDERR, "Could not create private backup directory. No changes made.\n");
}
@chmod($backupRoot, 0700);
$backupDir = $backupRoot . DIRECTORY_SEPARATOR . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
if (!mkdir($backupDir, 0700)) {
    fwrite(STDERR, "Could not create unique backup directory. No changes made.\n");
    exit(1);
}

$configBytes = file_get_contents($configFile);
if (!is_string($configBytes)
    || !copy($configFile, $backupDir . DIRECTORY_SEPARATOR . 'config.php.original')
    || !copy($lockFile, $backupDir . DIRECTORY_SEPARATOR . 'installed.lock.original')) {
    fwrite(STDERR, "Could not create complete backups. No installation files changed. Backup folder: {$backupDir}\n");
    exit(1);
}
$newConfig = "<?php\ndeclare(strict_types=1);\n\nreturn " . var_export($config, true) . ";\n";
$newLock = "site_id={$siteId}\ninstallation_id={$installationId}\ninstalled_at=";
if (preg_match('/\Ainstalled_at=([^\r\n]+)/', $oldLock, $m) === 1) {
    $newLock .= $m[1] . "\n";
} else {
    fwrite(STDERR, "Could not preserve original installation timestamp. Backups retained; no changes made.\n");
    exit(1);
}
file_put_contents($backupDir . DIRECTORY_SEPARATOR . 'manifest.txt',
    "config_sha256=" . hash('sha256', $configBytes) . "\n"
    . "lock_sha256=" . hash('sha256', $oldLock) . "\n"
    . "site_id={$siteId}\ninstallation_id={$installationId}\nbrand_reference_folder={$brandFolder}\n");

$configTemp = $configFile . '.migration-' . bin2hex(random_bytes(4));
$lockTemp = $lockFile . '.migration-' . bin2hex(random_bytes(4));
$configHold = $configFile . '.legacy-hold';
$lockHold = $lockFile . '.legacy-hold';
if (file_exists($configHold) || is_link($configHold) || file_exists($lockHold) || is_link($lockHold)) {
    fwrite(STDERR, "A migration hold file already exists. Backups retained; no changes made.\n");
    exit(1);
}
if (file_put_contents($configTemp, $newConfig, LOCK_EX) === false
    || file_put_contents($lockTemp, $newLock, LOCK_EX) === false) {
    @unlink($configTemp); @unlink($lockTemp);
    fwrite(STDERR, "Could not stage new files. Backups retained; no changes made.\n");
    exit(1);
}
@chmod($configTemp, 0600);
@chmod($lockTemp, 0600);

$configHeld = @rename($configFile, $configHold);
$lockHeld = $configHeld && @rename($lockFile, $lockHold);
$configPublished = $lockPublished = false;
if ($configHeld && $lockHeld) {
    $configPublished = @rename($configTemp, $configFile);
    $lockPublished = $configPublished && @rename($lockTemp, $lockFile);
}
if (!$configPublished || !$lockPublished) {
    if ($configPublished) @unlink($configFile);
    if ($lockPublished) @unlink($lockFile);
    if ($configHeld && is_file($configHold)) @rename($configHold, $configFile);
    if ($lockHeld && is_file($lockHold)) @rename($lockHold, $lockFile);
    @unlink($configTemp); @unlink($lockTemp);
    fwrite(STDERR, "Migration publication failed; original files were restored where possible. Original backups: {$backupDir}\n");
    exit(1);
}
@unlink($configHold);
@unlink($lockHold);

$verifiedConfig = require $configFile;
$verifiedLock = file_get_contents($lockFile);
if (!cms_installation_runtime_config_is_valid($verifiedConfig)
    || !cms_installation_identity_matches_lock($siteId, $installationId, $verifiedLock)) {
    fwrite(STDERR, "Post-write verification failed. Restore the exact backups from: {$backupDir}\n");
    exit(2);
}

echo "Legacy installation identity migration completed.\n";
echo "site_id={$siteId}\ninstallation_id={$installationId}\n";
echo "brand_reference_folder={$brandFolder}\nbackup={$backupDir}\n";
echo "Database and content were not modified. Restart Apache and reload the site.\n";
