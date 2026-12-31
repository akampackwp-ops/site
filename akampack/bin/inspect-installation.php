<?php
declare(strict_types=1);

/*
 * Read-only installation diagnostics. This script never repairs, migrates,
 * deletes, creates, locks, or writes any installation resource.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/installation_preflight.php';
require_once dirname(__DIR__) . '/app/installation_diagnostic.php';
require_once dirname(__DIR__) . '/app/migration_plan.php';

$projectRoot = dirname(__DIR__);
$configPath = $projectRoot . DIRECTORY_SEPARATOR . 'config.php';
$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (!is_string($argument) || !str_starts_with($argument, '--') || !str_contains($argument, '=')) {
        fwrite(STDERR, "Invalid argument. Use --private-path=PATH when config.php is absent.\n");
        exit(2);
    }
    [$name, $value] = explode('=', substr($argument, 2), 2);
    if ($name !== 'private-path' || $value === '' || isset($options[$name])) {
        fwrite(STDERR, "Invalid or duplicate argument.\n");
        exit(2);
    }
    $options[$name] = $value;
}

$checks = [];
$failed = false;
$add = static function (string $label, string $status, string $detail) use (&$checks, &$failed): void {
    $checks[] = [$label, $status, $detail];
    if ($status === 'FAIL' || $status === 'WARN') {
        $failed = true;
    }
};
$report = static function () use (&$checks): void {
    foreach ($checks as [$label, $status, $detail]) {
        fwrite(STDOUT, sprintf("%-5s %s: %s\n", '[' . $status . ']', $label, $detail));
    }
};

$fileInfo = static function (string $path): array {
    clearstatcache(true, $path);
    $info = @lstat($path);
    if (!is_array($info)) {
        return ['state' => 'missing'];
    }
    $type = $info['mode'] & 0170000;
    return [
        'state' => match ($type) {
            0100000 => 'file',
            0040000 => 'directory',
            0120000 => 'symlink',
            default => 'other',
        },
        'mode' => $info['mode'] & 0777,
        'size' => $info['size'],
        'dev' => $info['dev'],
        'ino' => $info['ino'],
    ];
};
$modeSafe = static function (array $info): bool {
    if (($info['state'] ?? null) !== 'file') {
        return false;
    }
    // PHP mode bits do not expose Windows ACLs reliably.
    return PHP_OS_FAMILY === 'Windows'
        || (((int) ($info['mode'] ?? 0777) & 0077) === 0);
};

if (PHP_VERSION_ID < 80500) {
    $add('PHP runtime', 'FAIL', 'PHP 8.5 or newer is required.');
} else {
    $add('PHP runtime', 'OK', 'PHP 8.5 or newer.');
}

$configInfo = $fileInfo($configPath);
$config = null;
if ($configInfo['state'] === 'missing') {
    $add('config.php', 'WARN', 'Final runtime config is absent; this may be an interrupted fresh install.');
} elseif ($configInfo['state'] !== 'file' || !$modeSafe($configInfo)) {
    $add('config.php', 'FAIL', 'Config is not a regular owner-only file; it was not opened or executed.');
} else {
    $source = @file_get_contents($configPath);
    if (!is_string($source) || strlen($source) > 1048576) {
        $add('config.php', 'FAIL', 'Config cannot be read safely or exceeds the 1 MiB diagnostic limit.');
    } else {
        try {
            $config = cms_installation_diagnostic_parse_config($source);
            $db = $config['db'] ?? null;
            $configValid = is_array($db)
                && isset($config['private_path'])
                && is_string($config['private_path'])
                && trim($config['private_path']) !== ''
                && is_string($db['host'] ?? null)
                && is_string($db['name'] ?? null)
                && is_string($db['user'] ?? null)
                && is_string($db['password'] ?? null)
                && preg_match('/\\A[a-zA-Z0-9._:-]{1,255}\\z/D', $db['host']) === 1
                && preg_match('/\\A[a-zA-Z0-9_]{1,64}\\z/D', $db['name']) === 1
                && trim($db['user']) !== ''
                && strlen($db['user']) <= 128
                && strlen($db['password']) <= 1024;
            if (!$configValid) {
                $config = null;
                $add('config.php', 'FAIL', 'Config literal structure is incomplete or invalid.');
            } else {
                $add('config.php', 'OK', 'Regular config; parsed as literal data without executing PHP. POSIX owner-only mode is checked; Windows ACLs require separate review.');
            }
        } catch (Throwable) {
            $config = null;
            $add('config.php', 'FAIL', 'Config is not the expected literal return-array format; it was not executed.');
        }
    }
}

$privateInput = $config['private_path'] ?? ($options['private-path'] ?? null);
$privatePath = false;
if (!is_string($privateInput) || !cms_installation_path_input_is_valid($privateInput)
    || cms_installation_path_has_symlink_component($privateInput)) {
    $add('private storage', 'WARN', 'Private path is unavailable; pass --private-path=PATH if config.php is absent or unreadable.');
} else {
    $privatePath = realpath($privateInput);
    if ($privatePath === false || !is_dir($privatePath)
        || !cms_installation_directory_permissions_safe($privatePath)) {
        $privatePath = false;
        $add('private storage', 'FAIL', 'Private storage is missing, symlinked, or has unsafe POSIX permissions.');
    } else {
        $add('private storage', 'OK', 'Private directory exists and passes path and permission checks.');
    }
}

$markerInfo = null;
$markerValid = false;
if ($privatePath !== false) {
    $markerPath = $privatePath . DIRECTORY_SEPARATOR . 'installed.lock';
    $markerInfo = $fileInfo($markerPath);
    if ($markerInfo['state'] === 'missing') {
        $add('installed.lock', 'WARN', 'Install marker is absent.');
    } elseif (!$modeSafe($markerInfo)) {
        $add('installed.lock', 'FAIL', 'Marker is not a regular owner-only file.');
    } else {
        $marker = @file_get_contents($markerPath);
        $markerValid = is_string($marker) && strlen($marker) <= 1024
            && preg_match('/\Ainstalled_at=[^\r\n]{1,80}\n?\z/D', $marker) === 1;
        $add('installed.lock', $markerValid ? 'OK' : 'WARN',
            $markerValid ? 'Regular marker with the expected format; POSIX owner-only mode is checked, while Windows ACLs require separate review.' : 'Marker exists but its contents do not match the expected format.');
    }

    foreach (['json', 'security'] as $directoryName) {
        $directory = $privatePath . DIRECTORY_SEPARATOR . $directoryName;
        $info = $fileInfo($directory);
        $valid = $info['state'] === 'directory'
            && cms_installation_directory_permissions_safe($directory)
            && is_readable($directory) && is_writable($directory);
        $add('private/' . $directoryName, $valid ? 'OK' : 'WARN',
            $valid ? 'Directory exists with acceptable access and permissions.' : 'Directory is missing or does not pass access/permission checks.');
    }

    foreach (['installer.guard', 'migration.lock'] as $lockName) {
        $info = $fileInfo($privatePath . DIRECTORY_SEPARATOR . $lockName);
        $safe = $info['state'] === 'missing' || ($info['state'] === 'file' && $modeSafe($info));
        $add($lockName, $safe ? 'OK' : 'WARN',
            $info['state'] === 'missing'
                ? 'Lock file is absent.'
                : ($safe ? 'Regular lock file exists; POSIX owner-only mode is checked, Windows ACLs require separate review, and this report does not infer whether it is held.' : 'Lock path is not a regular owner-only file.'));
    }
} else {
    $add('installed.lock', 'WARN', 'Not inspected because private storage could not be resolved.');
}

$tempCandidates = glob($configPath . '.*.tmp');
if (!is_array($tempCandidates)) {
    $tempCandidates = [];
}
if ($tempCandidates === []) {
    $add('temporary config files', 'OK', 'No config.php.*.tmp files were found.');
} else {
    $sameIdentity = false;
    $unsafeTemp = false;
    foreach ($tempCandidates as $candidate) {
        $info = $fileInfo($candidate);
        if ($info['state'] !== 'file' || !$modeSafe($info)) {
            $unsafeTemp = true;
            continue;
        }
        if ($configInfo['state'] === 'file'
            && $info['dev'] === $configInfo['dev'] && $info['ino'] === $configInfo['ino']) {
            $sameIdentity = true;
        }
    }
    $status = $unsafeTemp ? 'FAIL' : 'WARN';
    $detail = $unsafeTemp
        ? 'One or more temporary config paths are not regular owner-only files; none were opened or removed.'
        : ($sameIdentity
            ? 'A temporary name shares the final config inode; likely a post-publish cleanup remnant.'
            : 'Temporary config file(s) exist without confirmed identity with config.php. No file was changed.');
    $add('temporary config files', $status, $detail);
}

$manifest = [];
try {
    $manifest = cms_migration_load_manifest($projectRoot);
    $add('migration files', 'OK', count($manifest) . ' registered migration files are present and readable.');
} catch (Throwable) {
    $add('migration files', 'FAIL', 'Registered migration files are missing, empty, or unsafe.');
}

$dbAvailable = $config !== null && $privatePath !== false
    && $markerInfo !== null && $markerInfo['state'] === 'file' && $markerValid
    && extension_loaded('pdo_mysql') && in_array('mysql', PDO::getAvailableDrivers(), true);

if (!$dbAvailable) {
    $add('database inspection', 'WARN', 'Skipped: valid config, private storage, install marker, or PDO MySQL is unavailable.');
} else {
    $pdo = null;
    try {
        $db = $config['db'];
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $db['host'], $db['name']);
        $pdo = new PDO($dsn, $db['user'], $db['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $pdo->exec('SET TRANSACTION READ ONLY');
        $pdo->beginTransaction();

        $tableCheck = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'"
        );
        $tableCheck->execute();
        if ((int) $tableCheck->fetchColumn() !== 1) {
            $add('schema_migrations', 'FAIL', 'Migration history table is missing.');
        } else {
            $rows = $pdo->query('SELECT version, checksum FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_ASSOC);
            $plan = cms_migration_build_plan($manifest, $rows);
            $add('migration history', 'OK',
                count($plan['applied']) . ' applied; ' . count($plan['pending']) . ' pending; checksums and contiguous order are valid.');

            $schemaChecks = [
                '017 homepage page references' => [
                    'version' => '017_site_homepage_pages',
                    'state' => cms_migration_homepage_pages_schema_state($pdo),
                    'expected' => 'present',
                ],
                '018 content categories' => [
                    'version' => '018_create_content_categories',
                    'state' => cms_migration_category_schema_state($pdo),
                    'expected' => 'present',
                ],
                '019 navigation appearance' => [
                    'version' => '019_navigation_appearance',
                    'state' => cms_migration_navigation_appearance_schema_state($pdo),
                    'expected' => 'present',
                ],
                '021 content robots' => [
                    'version' => '021_add_content_robots',
                    'state' => cms_migration_content_robots_state($pdo),
                    'expected' => 'present',
                ],
                '022 media SHA-256' => [
                    'version' => '022_add_media_content_sha256',
                    'state' => cms_migration_media_content_sha256_database_state($pdo),
                    'expected' => 'present',
                ],
                '023 site favicon' => [
                    'version' => '023_add_site_favicon',
                    'state' => cms_migration_site_favicon_database_state($pdo),
                    'expected' => 'present',
                ],
                '020 media original filenames' => [
                    'version' => '020_media_original_filenames',
                    'state' => cms_migration_media_original_filename_database_state($pdo),
                    'expected' => 'present',
                ],
            ];
            $applied = array_fill_keys($plan['applied'], true);
            foreach ($schemaChecks as $label => $check) {
                $state = $check['state'];
                $isApplied = isset($applied[$check['version']]);
                $ok = ($isApplied && $state === $check['expected'])
                    || (!$isApplied && in_array($state, ['missing', 'legacy', 'partial'], true));
                $status = $ok ? 'OK' : 'WARN';
                $detail = $isApplied
                    ? ($state === 'present' ? 'Recorded and exact schema postcondition is present.' : 'Recorded migration has schema state: ' . $state . '.')
                    : ('Not recorded; current schema state: ' . $state . '.');
                $add($label, $status, $detail);
            }
        }
        $pdo->rollBack();
        $pdo = null;
    } catch (Throwable $exception) {
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (Throwable) {}
        }
        $add('database inspection', 'FAIL', 'Read-only database inspection failed (' . get_class($exception) . '). Credentials and SQL values are not printed.');
    }
}

$report();
fwrite(STDOUT, "\nRead-only inspection only. No repair, migration, lock acquisition, file creation, deletion, or schema change was performed.\n");
exit($failed ? 1 : 0);
