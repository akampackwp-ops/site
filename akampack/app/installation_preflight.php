<?php
declare(strict_types=1);

/**
 * Validate the canonical lowercase UUIDv4 site identity used by installation config.
 * This validates shape only; it does not generate an identity or prove ownership.
 */
function cms_installation_site_id_is_valid(mixed $siteId): bool
{
    return is_string($siteId)
        && preg_match('/\\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\\z/D', $siteId) === 1;
}

/** Validate a display-only site label; it is never an ownership or routing key. */
/** Validate the minimum complete and internally consistent installed runtime configuration. */
function cms_installation_runtime_config_is_valid(mixed $config): bool
{
    if (!is_array($config)
        || !array_key_exists('private_path', $config)
        || !is_string($config['private_path'])
        || trim($config['private_path']) === ''
        || !cms_installation_path_input_is_valid($config['private_path'])
        || !isset($config['db'])
        || !is_array($config['db'])
        || !array_key_exists('site_name', $config)
        || !cms_installation_site_name_is_valid($config['site_name'])
        || !array_key_exists('site_id', $config)
        || !cms_installation_site_id_is_valid($config['site_id'])
        || !array_key_exists('installation_id', $config)
        || !cms_installation_site_id_is_valid($config['installation_id'])
        || hash_equals($config['site_id'], $config['installation_id'])
        || !array_key_exists('brand_reference_folder', $config)
        || !cms_installation_brand_reference_folder_is_valid($config['brand_reference_folder'])) {
        return false;
    }

    foreach (['host', 'name', 'user', 'password'] as $dbKey) {
        if (!array_key_exists($dbKey, $config['db']) || !is_string($config['db'][$dbKey])) {
            return false;
        }
    }

    foreach (['host', 'name', 'user'] as $dbKey) {
        if (trim($config['db'][$dbKey]) === '') {
            return false;
        }
    }

    return true;
}

function cms_installation_site_name_is_valid(mixed $siteName): bool
{
    return is_string($siteName)
        && trim($siteName) !== ''
        && strlen($siteName) <= 360
        && preg_match('//u', $siteName) === 1
        && preg_match('/[\\p{Cc}]/u', $siteName) !== 1;
}

/** Validate a repository-relative brand knowledge root without resolving filesystem trust yet. */
function cms_installation_brand_reference_folder_is_valid(mixed $folder): bool
{
    if (!is_string($folder) || $folder === '' || strlen($folder) > 512
        || str_contains($folder, '\\') || str_contains($folder, ':')) {
        return false;
    }

    return preg_match('/\\A[a-zA-Z0-9_-][a-zA-Z0-9._-]*(?:\\/[a-zA-Z0-9_-][a-zA-Z0-9._-]*)*\\z/D', $folder) === 1
        && !in_array('..', explode('/', $folder), true);
}

/** Resolve a site brand root only when its canonical directory and README stay inside the trusted repository root. */
function cms_installation_brand_reference_folder_resolves_safely(string $repositoryRoot, mixed $folder): bool
{
    if (!cms_installation_brand_reference_folder_is_valid($folder)
        || !cms_installation_path_input_is_valid($repositoryRoot)
        || cms_installation_path_has_symlink_component($repositoryRoot)
        || !is_dir($repositoryRoot)) {
        return false;
    }

    $repositoryReal = realpath($repositoryRoot);
    if ($repositoryReal === false || cms_installation_path_is_root($repositoryReal)) {
        return false;
    }

    $candidate = rtrim($repositoryReal, DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $folder);
    if (cms_installation_path_has_symlink_component($candidate) || !is_dir($candidate)) {
        return false;
    }

    $candidateReal = realpath($candidate);
    if ($candidateReal === false || !cms_installation_path_is_within($candidateReal, $repositoryReal)) {
        return false;
    }

    $entrypoint = $candidateReal . DIRECTORY_SEPARATOR . 'README.md';
    if (is_link($entrypoint) || !is_file($entrypoint) || !is_readable($entrypoint)) {
        return false;
    }

    $entrypointReal = realpath($entrypoint);
    return $entrypointReal !== false
        && cms_installation_path_is_within($entrypointReal, $candidateReal)
        && !cms_installation_path_has_symlink_component($entrypointReal);
}

/** Confirm that the private installation marker permanently binds this install to its site identity. */
function cms_installation_identity_matches_lock(mixed $siteId, mixed $installationId, mixed $lockContents): bool
{
    if (!cms_installation_site_id_is_valid($siteId)
        || !cms_installation_site_id_is_valid($installationId)
        || !is_string($lockContents)
        || strlen($lockContents) > 512) {
        return false;
    }

    $values = [];
    foreach (preg_split('/\\r?\\n/', trim($lockContents)) ?: [] as $line) {
        if (preg_match('/\\A(site_id|installation_id|installed_at)=([^\\r\\n]+)\\z/D', $line, $matches) !== 1
            || array_key_exists($matches[1], $values)) {
            return false;
        }
        $values[$matches[1]] = $matches[2];
    }

    return isset($values['site_id'], $values['installation_id'], $values['installed_at'])
        && cms_installation_site_id_is_valid($values['site_id'])
        && cms_installation_site_id_is_valid($values['installation_id'])
        && hash_equals($values['site_id'], $siteId)
        && hash_equals($values['installation_id'], $installationId)
        && $values['installed_at'] !== '';
}

/** Generate a fresh canonical UUIDv4 for an installation instance. */
function cms_installation_generate_installation_id(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    $installationId = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-'
        . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    if (!cms_installation_site_id_is_valid($installationId)) {
        throw new RuntimeException('Generated installation identity failed canonical validation.');
    }
    return $installationId;
}

/** Generate a fresh canonical UUIDv4 using cryptographically secure randomness. */
function cms_installation_generate_site_id(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    $siteId = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-'
        . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    if (!cms_installation_site_id_is_valid($siteId)) {
        throw new RuntimeException('Generated site identity failed canonical validation.');
    }
    return $siteId;
}

/** Reject Windows namespace paths, invalid components, ADS, and reserved DOS device names. */
function cms_installation_windows_path_is_safe(string $normalized): bool
{
    if (str_starts_with($normalized, '//?/')
        || str_starts_with($normalized, '//./')
        || str_starts_with($normalized, '//??/')) {
        return false;
    }

    $rootSegmentCount = 0;
    if (preg_match('/\A[a-z]:\//i', $normalized) === 1) {
        $remaining = substr($normalized, 3);
    } elseif (preg_match('#\A//([^/]+)/([^/]+)(?:/(.*))?\z#', $normalized, $matches) === 1) {
        $rootSegmentCount = 2;
        $segments = [$matches[1], $matches[2]];
        $remaining = $matches[3] ?? '';
    } else {
        return false;
    }

    if (!isset($segments)) {
        $segments = [];
    }
    if ($remaining !== '') {
        $segments = array_merge($segments, explode('/', $remaining));
        if (end($segments) === '') {
            array_pop($segments);
        }
    }

    foreach ($segments as $index => $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..'
            || preg_match('/[<>:"|?*]/', $segment) === 1) {
            return false;
        }

        if ($index >= $rootSegmentCount) {
            if (preg_match('/[. ]\z/', $segment) === 1) {
                return false;
            }

            $deviceBase = strtoupper(explode('.', $segment, 2)[0]);
            $deviceBase = rtrim($deviceBase, ' ');
            if (preg_match('/\A(?:CON|PRN|AUX|NUL|CONIN\$|CONOUT\$|CLOCK\$|COM[1-9¹²³]|LPT[1-9¹²³])\z/', $deviceBase) === 1) {
                return false;
            }
        }
    }

    return true;
}

/** Reject empty, relative, or control-character-containing filesystem input before PHP path APIs run. */
function cms_installation_path_input_is_valid(mixed $path, bool $windows = PHP_OS_FAMILY === 'Windows'): bool
{
    if (!is_string($path) || $path === '' || strlen($path) > 4096
        || trim($path) === '' || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
        return false;
    }

    $normalized = str_replace('\\', '/', $path);
    if ($windows) {
        return preg_match('//u', $normalized) === 1
            && cms_installation_windows_path_is_safe($normalized);
    }

    return str_starts_with($normalized, '/');
}

/** Build a comparison key without changing POSIX path case semantics. */
function cms_installation_path_comparison_key(string $path, bool $windows = PHP_OS_FAMILY === 'Windows'): ?string
{
    $normalized = rtrim(str_replace('\\', '/', $path), '/');
    if (!$windows) {
        return $normalized;
    }

    // Windows paths are Unicode case-insensitive. If UTF-8 folding is not
    // available, callers must fail closed rather than use ASCII-only folding.
    if (!function_exists('mb_strtolower') || preg_match('//u', $normalized) !== 1) {
        return null;
    }

    return mb_strtolower($normalized, 'UTF-8');
}

/** Compare canonical paths using the selected platform's path semantics. */
function cms_installation_path_is_within(string $candidate, string $parent, bool $windows = PHP_OS_FAMILY === 'Windows'): bool
{
    $candidateKey = cms_installation_path_comparison_key($candidate, $windows);
    $parentKey = cms_installation_path_comparison_key($parent, $windows);
    if ($candidateKey === null || $parentKey === null) {
        return false;
    }
    if ($candidateKey === $parentKey) {
        return true;
    }
    return str_starts_with($candidateKey, $parentKey === '' ? '/' : $parentKey . '/');
}

/**
 * Reject a path if any existing component is a symlink.
 * Relative paths are rejected because installation paths must be explicit.
 */
function cms_installation_path_has_symlink_component(string $path): bool
{
    $normalized = str_replace('\\', '/', $path);
    if (preg_match('/\A[a-z]:\//i', $normalized) === 1) {
        $cursor = substr($normalized, 0, 3);
        $remaining = substr($normalized, 3);
    } elseif (PHP_OS_FAMILY === 'Windows' && str_starts_with($normalized, '//')) {
        $parts = explode('/', ltrim($normalized, '/'));
        if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
            return true;
        }
        $cursor = '//' . $parts[0] . '/' . $parts[1];
        if (is_link($cursor)) {
            return true;
        }
        $remaining = implode('/', array_slice($parts, 2));
    } elseif (str_starts_with($normalized, '/')) {
        $cursor = '/';
        $remaining = ltrim($normalized, '/');
    } else {
        return true;
    }

    foreach (explode('/', $remaining) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            $cursor = dirname($cursor);
            continue;
        }
        $cursor = rtrim($cursor, '/') . '/' . $segment;
        if (is_link($cursor)) {
            return true;
        }
    }

    return false;
}

/**
 * Check POSIX permission bits for a private directory.
 * Windows ACLs are not represented reliably by PHP mode bits and need a
 * separate deployment-level ACL review.
 */
function cms_installation_directory_permissions_safe(string $path, bool $windows = PHP_OS_FAMILY === 'Windows'): bool
{
    if (is_link($path) || !is_dir($path)) {
        return false;
    }
    if ($windows) {
        return true;
    }

    clearstatcache(true, $path);
    $info = @lstat($path);
    return is_array($info)
        && (($info['mode'] & 0170000) === 0040000)
        && (($info['mode'] & 0077) === 0);
}

/** Return whether a canonical path identifies a filesystem or drive root. */
function cms_installation_path_is_root(string $path, bool $windows = PHP_OS_FAMILY === 'Windows'): bool
{
    $normalized = str_replace('\\', '/', $path);
    if ($windows) {
        return preg_match('/\A[a-z]:\/?\z/i', $normalized) === 1
            || preg_match('#\A//[^/]+/[^/]+/?\z#', $normalized) === 1;
    }
    return $normalized === '/' || $normalized === '';
}

/**
 * Build a read-only report before the browser installer is opened.
 *
 * @param array{
 *   project_root:string, document_root:string, private_path:string,
 *   php_version_id?:int, sapi?:string, extensions?:list<string>, pdo_drivers?:list<string>
 * } $options
 * @return array{ok:bool,checks:list<array{label:string,ok:bool,detail:string}>}
 */
function cms_installation_preflight(array $options): array
{
    $checks = [];
    $add = static function (string $label, bool $ok, string $detail) use (&$checks): void {
        $checks[] = ['label' => $label, 'ok' => $ok, 'detail' => $detail];
    };

    $phpVersionId = $options['php_version_id'] ?? PHP_VERSION_ID;
    $sapi = $options['sapi'] ?? PHP_SAPI;
    $extensions = array_map('strtolower', $options['extensions'] ?? get_loaded_extensions());
    $pdoDrivers = array_map('strtolower', $options['pdo_drivers'] ?? (
        class_exists(PDO::class) ? PDO::getAvailableDrivers() : []
    ));

    $add('PHP version', $phpVersionId >= 80500, $phpVersionId >= 80500
        ? 'PHP 8.5 or newer is available.' : 'PHP 8.5 or newer is required.');
    $add('CLI only', $sapi === 'cli', $sapi === 'cli'
        ? 'Running from command line.' : 'Run this preflight from CLI, not through Apache.');

    foreach (['pdo', 'pdo_mysql', 'session', 'json', 'mbstring'] as $extension) {
        $present = in_array($extension, $extensions, true);
        $add('Extension ' . $extension, $present, $present
            ? 'Extension is loaded.' : 'Required PHP extension is not loaded.');
    }

    $mysqlDriver = in_array('mysql', $pdoDrivers, true);
    $add('PDO MySQL driver', $mysqlDriver, $mysqlDriver
        ? 'PDO reports the MySQL driver.' : 'PDO MySQL driver is unavailable.');

    $projectInput = $options['project_root'] ?? '';
    $documentInput = $options['document_root'] ?? '';
    $privateInput = $options['private_path'] ?? '';
    $projectInputValid = cms_installation_path_input_is_valid($projectInput);
    $documentInputValid = cms_installation_path_input_is_valid($documentInput);
    $privateInputValid = cms_installation_path_input_is_valid($privateInput);
    $projectRoot = $projectInputValid ? realpath($projectInput) : false;
    $documentRoot = $documentInputValid ? realpath($documentInput) : false;
    $privatePath = $privateInputValid ? realpath($privateInput) : false;

    $projectValid = $projectRoot !== false && is_dir($projectRoot)
        && $projectInputValid && !cms_installation_path_has_symlink_component($projectInput)
        && !cms_installation_path_is_root($projectRoot);
    $documentValid = $documentRoot !== false && is_dir($documentRoot)
        && $documentInputValid && !cms_installation_path_has_symlink_component($documentInput);
    $privateValid = $privatePath !== false && is_dir($privatePath)
        && $privateInputValid && !cms_installation_path_has_symlink_component($privateInput);

    $add('Project directory', $projectValid, $projectValid
        ? 'Project directory exists.' : 'Project directory is missing or invalid.');
    $add('Apache document root', $documentValid, $documentValid
        ? 'DocumentRoot exists.' : 'DocumentRoot is missing or invalid.');
    $add('Private storage directory', $privateValid, $privateValid
        ? 'Private storage exists and is not a symlink.'
        : 'Create the private storage directory and use its real path; symlinks are not accepted.');

    if ($projectValid && $documentValid) {
        $projectInside = cms_installation_path_is_within($projectRoot, $documentRoot);
        $add('Project location', $projectInside, $projectInside
            ? 'Project is inside Apache DocumentRoot.'
            : 'Project must be deployed inside the configured DocumentRoot.');
    } else {
        $add('Project location', false, 'Cannot compare project and DocumentRoot until both paths are valid.');
    }

    if ($privateValid && $documentValid) {
        $privateOutside = !cms_installation_path_is_within($privatePath, $documentRoot);
        $privateNotRoot = !cms_installation_path_is_root($privatePath);
        $isolated = $privateOutside && $privateNotRoot;
        $add('Private storage isolation', $isolated, $isolated
            ? 'Private storage is outside DocumentRoot and is not a filesystem root.'
            : 'Private storage must be outside DocumentRoot and must not be a drive/filesystem root.');
    } else {
        $add('Private storage isolation', false, 'Cannot verify private storage isolation until both paths are valid.');
    }

    if ($privateValid) {
        $privateAccess = is_readable($privatePath) && is_writable($privatePath);
        $add('Private storage access', $privateAccess, $privateAccess
            ? 'Current CLI identity can read and write private storage.'
            : 'Current CLI identity cannot read and write private storage.');

        $privateModeSafe = cms_installation_directory_permissions_safe($privatePath);
        $add('Private storage permissions', $privateModeSafe, $privateModeSafe
            ? (PHP_OS_FAMILY === 'Windows'
                ? 'Directory is usable; Windows ACLs require deployment-level review.'
                : 'POSIX directory grants no group or world permissions.')
            : 'POSIX private directory must be mode 0700 or stricter and must not be a symlink.');

        foreach (['json', 'security'] as $directoryName) {
            $directory = $privatePath . DIRECTORY_SEPARATOR . $directoryName;
            if (!file_exists($directory) && !is_link($directory)) {
                $add('Private subdirectory ' . $directoryName, true,
                    'Directory does not exist yet; installer will create it.');
                continue;
            }
            $directoryValid = !is_link($directory) && is_dir($directory)
                && is_readable($directory) && is_writable($directory)
                && cms_installation_directory_permissions_safe($directory);
            $add('Private subdirectory ' . $directoryName, $directoryValid, $directoryValid
                ? 'Existing directory is usable.'
                : 'Existing path must be a readable, writable directory, not a symlink, and have owner-only POSIX permissions.');
        }
    } else {
        $add('Private storage permissions', false, 'Cannot inspect private storage permissions.');
        foreach (['json', 'security'] as $directoryName) {
            $add('Private subdirectory ' . $directoryName, false,
                'Cannot inspect private subdirectory without valid private storage.');
        }
    }

    if ($projectValid) {
        $projectWritable = is_writable($projectRoot);
        $add('Project directory write access', $projectWritable, $projectWritable
            ? 'Current CLI identity can write the project directory.'
            : 'Project directory is not writable by the current CLI identity; config.php publication may fail.');

        $configPath = $projectRoot . DIRECTORY_SEPARATOR . 'config.php';
        $configAvailable = !file_exists($configPath) && !is_link($configPath);
        $add('Fresh config destination', $configAvailable, $configAvailable
            ? 'config.php does not exist; installer can publish it.'
            : 'config.php already exists or is a symlink; installer will refuse to overwrite it.');

        $installerPath = $projectRoot . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'index.php';
        $installerAvailable = is_file($installerPath) && !is_link($installerPath);
        $add('Browser installer', $installerAvailable, $installerAvailable
            ? 'install/index.php is present.' : 'Browser installer file is missing or unsafe.');
    } else {
        $add('Project directory write access', false, 'Cannot inspect project write access.');
        $add('Fresh config destination', false, 'Cannot inspect config.php destination.');
        $add('Browser installer', false, 'Cannot inspect installer file.');
    }

    if ($privateValid) {
        $markerPath = $privatePath . DIRECTORY_SEPARATOR . 'installed.lock';
        $freshMarker = !file_exists($markerPath) && !is_link($markerPath);
        $add('Fresh installation marker', $freshMarker, $freshMarker
            ? 'installed.lock is absent.'
            : 'installed.lock already exists or is a symlink; do not run a fresh installation.');
    } else {
        $add('Fresh installation marker', false, 'Cannot inspect installed.lock without valid private storage.');
    }

    $allPassed = true;
    foreach ($checks as $check) {
        if (!$check['ok']) {
            $allPassed = false;
            break;
        }
    }
    return ['ok' => $allPassed, 'checks' => $checks];
}
