<?php
declare(strict_types=1);

/**
 * Load the application's explicitly registered SQL migrations.
 *
 * The registry is deliberately code-owned: arbitrary files dropped into the
 * migrations directory are never executed automatically.
 *
 * @return list<array{version:string,checksum:string,sql:string}>
 */
function cms_migration_load_manifest(string $projectRoot): array
{
    $versions = [
        '001_create_users',
        '002_create_roles',
        '003_create_permissions',
        '004_create_role_permissions',
        '005_create_user_roles',
        '006_add_user_auth_version',
    ];
    $directoryPath = $projectRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
    if (is_link($directoryPath)) {
        throw new RuntimeException('Migration directory cannot be a symbolic link.');
    }
    $directory = realpath($directoryPath);
    if ($directory === false || !is_dir($directory)) {
        throw new RuntimeException('Migration directory is unavailable or unsafe.');
    }

    $manifest = [];
    foreach ($versions as $version) {
        $path = $directory . DIRECTORY_SEPARATOR . $version . '.sql';
        if (is_link($path)) {
            throw new RuntimeException('A registered migration cannot be a symbolic link.');
        }
        $resolvedPath = realpath($path);
        if ($resolvedPath === false || dirname($resolvedPath) !== $directory || !is_file($resolvedPath) || !is_readable($resolvedPath)) {
            throw new RuntimeException('A registered migration is missing or unsafe.');
        }
        $sql = file_get_contents($resolvedPath);
        if (!is_string($sql) || trim($sql) === '') {
            throw new RuntimeException('A registered migration is empty or unreadable.');
        }
        $manifest[] = [
            'version' => $version,
            'checksum' => hash('sha256', $sql),
            'sql' => $sql,
        ];
    }

    return $manifest;
}

/**
 * Verify applied migration history and return only the safe pending suffix.
 *
 * Migration history must be a contiguous prefix of the code-owned manifest.
 * Unknown versions, duplicate rows, invalid checksums and edited historical
 * migration files stop the process before any schema statement is executed.
 *
 * @param list<array{version:string,checksum:string,sql?:string}> $manifest
 * @param list<array{version:mixed,checksum:mixed}> $appliedRows
 * @return array{applied:list<string>,pending:list<array{version:string,checksum:string,sql:string}>}
 */
function cms_migration_build_plan(array $manifest, array $appliedRows): array
{
    if (!array_is_list($manifest) || !array_is_list($appliedRows)) {
        throw new RuntimeException('Migration manifest or history list is malformed.');
    }

    $manifestByVersion = [];
    $orderedVersions = [];
    foreach ($manifest as $migration) {
        if (!is_array($migration)
            || !isset($migration['version'], $migration['checksum'], $migration['sql'])
            || !is_string($migration['version'])
            || preg_match('/\\A[0-9]{3}_[a-z0-9_]+\\z/D', $migration['version']) !== 1
            || !is_string($migration['checksum'])
            || preg_match('/\\A[a-f0-9]{64}\\z/D', $migration['checksum']) !== 1
            || !is_string($migration['sql'])
            || trim($migration['sql']) === ''
            || !hash_equals($migration['checksum'], hash('sha256', $migration['sql']))
            || isset($manifestByVersion[$migration['version']])) {
            throw new RuntimeException('Migration manifest is invalid.');
        }
        $manifestByVersion[$migration['version']] = $migration;
        $orderedVersions[] = $migration['version'];
    }

    $appliedByVersion = [];
    foreach ($appliedRows as $row) {
        if (!is_array($row)
            || !isset($row['version'], $row['checksum'])
            || !is_string($row['version'])
            || !is_string($row['checksum'])
            || preg_match('/\\A[a-f0-9]{64}\\z/D', $row['checksum']) !== 1
            || isset($appliedByVersion[$row['version']])) {
            throw new RuntimeException('Applied migration history is invalid.');
        }
        if (!isset($manifestByVersion[$row['version']])) {
            throw new RuntimeException('Database contains an unknown migration version.');
        }
        if (!hash_equals($manifestByVersion[$row['version']]['checksum'], $row['checksum'])) {
            throw new RuntimeException('An applied migration checksum does not match the deployed file.');
        }
        $appliedByVersion[$row['version']] = true;
    }

    $applied = [];
    $pending = [];
    $foundPending = false;
    foreach ($orderedVersions as $version) {
        if (isset($appliedByVersion[$version])) {
            if ($foundPending) {
                throw new RuntimeException('Applied migration history contains a gap.');
            }
            $applied[] = $version;
            continue;
        }
        $foundPending = true;
        $pending[] = $manifestByVersion[$version];
    }

    return ['applied' => $applied, 'pending' => $pending];
}
