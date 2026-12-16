<?php
declare(strict_types=1);

/*
 * Explicit CLI-only schema migration runner.
 *
 * Default mode is a read-only plan. Pass --apply to execute pending migrations.
 * Never expose this file through a web route or include it from a request.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/migration_plan.php';
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    fwrite(STDERR, "CMS is not installed or its private install marker is invalid.\n");
    exit(1);
}
if (PHP_VERSION_ID < 80500) {
    fwrite(STDERR, "PHP 8.5 or newer is required.\n");
    exit(1);
}

$arguments = array_slice($argv, 1);
if (count($arguments) > 1 || ($arguments !== [] && $arguments[0] !== '--apply')) {
    fwrite(STDERR, "Usage: php bin/migrate.php [--apply]\n");
    exit(2);
}
$apply = $arguments === ['--apply'];

$lockHandle = null;
$databaseLockAcquired = false;
$exitCode = 1;

try {
    $lockPath = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'migration.lock';
    if (is_link($lockPath)) {
        throw new RuntimeException('Migration lock path is a symbolic link.');
    }
    $lockHandle = @fopen($lockPath, 'c+b');
    if (!is_resource($lockHandle)) {
        throw new RuntimeException('Migration lock file cannot be opened.');
    }
    $handleInfo = fstat($lockHandle);
    clearstatcache(true, $lockPath);
    $pathInfo = @lstat($lockPath);
    if (!is_array($handleInfo) || !is_array($pathInfo)
        || (($handleInfo['mode'] & 0170000) !== 0100000)
        || (($pathInfo['mode'] & 0170000) !== 0100000)
        || $handleInfo['dev'] !== $pathInfo['dev']
        || $handleInfo['ino'] !== $pathInfo['ino']) {
        throw new RuntimeException('Migration lock file identity is invalid.');
    }
    if (!@chmod($lockPath, 0600)) {
        throw new RuntimeException('Migration lock permissions cannot be secured.');
    }
    clearstatcache(true, $lockPath);
    $securedInfo = @lstat($lockPath);
    $securedHandleInfo = fstat($lockHandle);
    if (!is_array($securedInfo) || !is_array($securedHandleInfo)
        || (($securedInfo['mode'] & 0170000) !== 0100000)
        || $securedInfo['dev'] !== $securedHandleInfo['dev']
        || $securedInfo['ino'] !== $securedHandleInfo['ino']) {
        throw new RuntimeException('Migration lock identity changed.');
    }
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Another migration process is already running.');
    }

    $config = require dirname(__DIR__) . '/config.php';
    $pdo = cms_db($config);
    $databaseLock = $pdo->query("SELECT GET_LOCK('cms_schema_migrations', 10)")->fetchColumn();
    if ((string) $databaseLock !== '1') {
        throw new RuntimeException('Database migration lock could not be acquired.');
    }
    $databaseLockAcquired = true;

    try {
        $appliedRows = $pdo->query(
            'SELECT version, checksum FROM schema_migrations ORDER BY version'
        )->fetchAll();
    } catch (Throwable $exception) {
        throw new RuntimeException('Migration history table is missing or unreadable.', 0, $exception);
    }

    $manifest = cms_migration_load_manifest(dirname(__DIR__));
    $plan = cms_migration_build_plan($manifest, $appliedRows);

    $authVersionMigration = '006_add_user_auth_version';
    foreach ($plan['pending'] as $migration) {
        if ($migration['version'] !== $authVersionMigration) {
            throw new RuntimeException(
                'This runner currently supports only migration 006 for existing installations; earlier or future pending migrations require an explicit reviewed upgrade path.'
            );
        }
    }

    $authVersionColumnState = cms_migration_auth_version_database_state($pdo);
    if ($authVersionColumnState === 'inconsistent') {
        throw new RuntimeException('The users.auth_version column exists but does not match migration 006 exactly.');
    }
    $authVersionIsRecorded = in_array($authVersionMigration, $plan['applied'], true);
    if ($authVersionIsRecorded && $authVersionColumnState !== 'present') {
        throw new RuntimeException('Migration 006 is recorded but its auth_version column is missing.');
    }

    fwrite(STDOUT, "Applied migrations: " . count($plan['applied']) . "\n");
    foreach ($plan['applied'] as $version) {
        fwrite(STDOUT, "  [applied] " . $version . "\n");
    }
    fwrite(STDOUT, "Pending migrations: " . count($plan['pending']) . "\n");
    foreach ($plan['pending'] as $migration) {
        fwrite(STDOUT, "  [pending] " . $migration['version'] . "\n");
    }

    fwrite(STDOUT, "Migration 006 schema state: " . $authVersionColumnState . "\n");

    if (!$apply) {
        fwrite(STDOUT, "Dry run only. No schema changes were made. Use --apply to execute.\n");
        $exitCode = 0;
    } else {
        foreach ($plan['pending'] as $migration) {
            fwrite(STDOUT, "Applying " . $migration['version'] . "... ");
            if ($migration['version'] === $authVersionMigration && $authVersionColumnState === 'missing') {
                $pdo->exec($migration['sql']);
                $authVersionColumnState = cms_migration_auth_version_database_state($pdo);
                if ($authVersionColumnState !== 'present') {
                    throw new RuntimeException('Migration 006 ran but its exact schema postcondition could not be verified; history was not recorded.');
                }
            }

            // If the exact column already exists, this is a safe recovery from
            // a crash after ALTER TABLE committed but before history was saved.
            $record = $pdo->prepare(
                'INSERT INTO schema_migrations (version, checksum) VALUES (:version, :checksum)'
            );
            $record->execute([
                'version' => $migration['version'],
                'checksum' => $migration['checksum'],
            ]);
            fwrite(STDOUT, "done\n");
        }
        fwrite(STDOUT, "Migration run completed.\n");
        $exitCode = 0;
    }
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration stopped safely: " . $exception->getMessage() . "\n");
    fwrite(STDERR, "No automatic rollback is attempted; inspect the schema and migration history before retrying.\n");
    $exitCode = 1;
} finally {
    if ($databaseLockAcquired && isset($pdo) && $pdo instanceof PDO) {
        try {
            $released = $pdo->query("SELECT RELEASE_LOCK('cms_schema_migrations')")->fetchColumn();
            if ($released !== 1 && $released !== '1') {
                throw new RuntimeException('Database migration lock was not confirmed as released.');
            }
        } catch (Throwable) {
            fwrite(STDERR, "Warning: database migration lock release could not be confirmed.\n");
            $exitCode = 1;
        }
    }
    if (is_resource($lockHandle)) {
        if (!flock($lockHandle, LOCK_UN)) {
            fwrite(STDERR, "Warning: filesystem migration lock release failed.\n");
            $exitCode = 1;
        }
        if (!fclose($lockHandle)) {
            fwrite(STDERR, "Warning: filesystem migration lock close failed.\n");
            $exitCode = 1;
        }
    }
}

exit($exitCode);
