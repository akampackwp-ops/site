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
        '007_create_content_items',
        '008_create_media_items',
        '009_add_media_visibility',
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


/**
 * Classify the auth_version column after an interrupted migration.
 *
 * Only the exact schema introduced by migration 006 is considered safely
 * recoverable. A differently shaped pre-existing column is never overwritten.
 *
 * @param array<string,mixed>|null $column
 */
function cms_migration_auth_version_column_state(?array $column): string
{
    if ($column === null) {
        return 'missing';
    }

    if (!isset($column['COLUMN_TYPE'])
        || !is_string($column['COLUMN_TYPE'])
        || preg_match('/\\Abigint(?:\\(20\\))? unsigned\\z/i', trim($column['COLUMN_TYPE'])) !== 1) {
        return 'inconsistent';
    }

    $expected = [
        'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => '1',
        'EXTRA' => '',
    ];

    foreach ($expected as $key => $value) {
        if (!array_key_exists($key, $column)
            || !is_string($column[$key])
            || strtolower($column[$key]) !== strtolower($value)) {
            return 'inconsistent';
        }
    }

    return 'present';
}

/**
 * Read the exact postcondition for migration 006 without changing the schema.
 */
function cms_migration_auth_version_database_state(PDO $pdo): string
{
    $statement = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'users'
           AND COLUMN_NAME = 'auth_version'"
    );
    $column = $statement->fetch(PDO::FETCH_ASSOC);
    if ($column === false) {
        return 'missing';
    }
    if (!is_array($column)) {
        return 'inconsistent';
    }

    return cms_migration_auth_version_column_state($column);
}


/**
 * Validate the metadata table created by migration 007.
 *
 * The runner may safely retry CREATE TABLE IF NOT EXISTS after a partial DDL
 * failure, but it records the migration only when every required column and
 * its essential definition match this reviewed schema.
 */
function cms_migration_content_column_state(
    array $tableInfo,
    array $columns,
    int $primaryCount,
    int $uniqueIdCount
): string {
    if (($tableInfo['ENGINE'] ?? null) !== 'InnoDB'
        || !is_string($tableInfo['TABLE_COLLATION'] ?? null)
        || !str_starts_with(strtolower($tableInfo['TABLE_COLLATION']), 'utf8mb4_')) {
        return 'inconsistent';
    }

    $expected = [
        'id' => ['bigint unsigned', 'NO', null, 'auto_increment'],
        'public_id' => ['char(26)', 'NO', null, ''],
        'content_type' => ["enum('page','article')", 'NO', null, ''],
        'slug' => ['varchar(190)', 'NO', null, ''],
        'title' => ['varchar(360)', 'NO', null, ''],
        'excerpt' => ['text', 'YES', null, ''],
        'status' => ["enum('draft','published','archived')", 'NO', 'draft', ''],
        'source_json_path' => ['varchar(255)', 'NO', null, ''],
        'source_hash' => ['char(64)', 'NO', null, ''],
        'seo_title' => ['varchar(360)', 'YES', null, ''],
        'seo_description' => ['varchar(500)', 'YES', null, ''],
        'author_id' => ['bigint unsigned', 'NO', null, ''],
        'created_at' => ['timestamp', 'NO', 'current_timestamp()', ''],
        'updated_at' => ['timestamp', 'NO', 'current_timestamp()', 'on update current_timestamp()'],
        'published_at' => ['timestamp', 'YES', null, ''],
    ];

    if (count($columns) !== count($expected)) {
        return 'inconsistent';
    }

    foreach ($columns as $column) {
        if (!is_array($column) || !isset($expected[$column['COLUMN_NAME'] ?? ''])) {
            return 'inconsistent';
        }
        [$type, $nullable, $default, $extra] = $expected[$column['COLUMN_NAME']];
        $actualType = strtolower((string) ($column['COLUMN_TYPE'] ?? ''));
        $typeMatches = $actualType === $type
            || ($type === 'bigint unsigned' && $actualType === 'bigint(20) unsigned');
        $actualDefault = $column['COLUMN_DEFAULT'] ?? null;
        $defaultMatches = $default === null
            ? $actualDefault === null
            : is_string($actualDefault) && strtolower($actualDefault) === strtolower($default);
        if (!$typeMatches
            || ($column['IS_NULLABLE'] ?? null) !== $nullable
            || !$defaultMatches
            || strtolower((string) ($column['EXTRA'] ?? '')) !== strtolower($extra)) {
            return 'inconsistent';
        }
    }

    return $primaryCount === 1 && $uniqueIdCount === 1 ? 'present' : 'inconsistent';
}

/**
 * Validate the metadata table created by migration 007.
 *
 * The runner may safely retry CREATE TABLE IF NOT EXISTS after a partial DDL
 * failure, but records the migration only when every required column and its
 * essential definition match this reviewed schema.
 */
function cms_migration_content_schema_state(PDO $pdo): string
{
    $table = $pdo->prepare(
        "SELECT ENGINE, TABLE_COLLATION
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_items'"
    );
    $table->execute();
    $tableInfo = $table->fetch(PDO::FETCH_ASSOC);
    if ($tableInfo === false) {
        return 'missing';
    }
    if (!is_array($tableInfo)) {
        return 'inconsistent';
    }

    $columns = $pdo->query(
        "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_items'"
    )->fetchAll(PDO::FETCH_ASSOC);
    $primary = (int) $pdo->query(
        "SELECT COUNT(*) FROM (
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_items'
              AND CONSTRAINT_NAME = 'PRIMARY'
            GROUP BY CONSTRAINT_NAME
            HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'id'
         ) AS valid_primary"
    )->fetchColumn();
    $uniqueId = (int) $pdo->query(
        "SELECT COUNT(*) FROM (
            SELECT INDEX_NAME
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_items'
              AND INDEX_NAME = 'content_items_public_id_unique' AND NON_UNIQUE = 0
            GROUP BY INDEX_NAME
            HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'public_id'
         ) AS valid_public_id_index"
    )->fetchColumn();

    return is_array($columns)
        ? cms_migration_content_column_state($tableInfo, $columns, $primary, $uniqueId)
        : 'inconsistent';
}

/** Validate the media metadata schema before recording migration 008. */
function cms_migration_media_column_state(
    array $tableInfo,
    array $columns,
    int $primaryCount,
    int $publicIdUniqueCount,
    int $storedNameUniqueCount
): string {
    if (($tableInfo['ENGINE'] ?? null) !== 'InnoDB'
        || !is_string($tableInfo['TABLE_COLLATION'] ?? null)
        || !str_starts_with(strtolower($tableInfo['TABLE_COLLATION']), 'utf8mb4_')) {
        return 'inconsistent';
    }

    $expected = [
        'id' => ['bigint unsigned', 'NO', null, 'auto_increment'],
        'public_id' => ['char(26)', 'NO', null, ''],
        'stored_name' => ['char(64)', 'NO', null, ''],
        'original_name' => ['varchar(255)', 'NO', null, ''],
        'mime_type' => ['varchar(100)', 'NO', null, ''],
        'file_size' => ['bigint unsigned', 'NO', null, ''],
        'width' => ['int unsigned', 'YES', null, ''],
        'height' => ['int unsigned', 'YES', null, ''],
        'alt_text' => ['varchar(500)', 'NO', '', ''],
        'visibility' => ["enum('private','public')", 'NO', 'private', ''],
        'created_by' => ['bigint unsigned', 'NO', null, ''],
        'created_at' => ['timestamp', 'NO', 'current_timestamp()', ''],
    ];

    $hasVisibility = false;
    foreach ($columns as $column) {
        if (($column['COLUMN_NAME'] ?? null) === 'visibility') {
            $hasVisibility = true;
            break;
        }
    }
    $expectedCount = $hasVisibility ? count($expected) : count($expected) - 1;
    if (count($columns) !== $expectedCount) {
        return 'inconsistent';
    }
    if (!$hasVisibility) {
        unset($expected['visibility']);
    }
    foreach ($columns as $column) {
        $name = $column['COLUMN_NAME'] ?? null;
        if (!is_string($name) || !isset($expected[$name])) {
            return 'inconsistent';
        }
        [$type, $nullable, $default, $extra] = $expected[$name];
        $actualType = strtolower((string) ($column['COLUMN_TYPE'] ?? ''));
        $typeMatches = $actualType === $type
            || ($type === 'bigint unsigned' && $actualType === 'bigint(20) unsigned')
            || ($type === 'int unsigned' && $actualType === 'int(10) unsigned');
        $actualDefault = $column['COLUMN_DEFAULT'] ?? null;
        $defaultMatches = $default === null
            ? $actualDefault === null
            : is_string($actualDefault) && strtolower($actualDefault) === strtolower($default);
        if (!$typeMatches
            || ($column['IS_NULLABLE'] ?? null) !== $nullable
            || !$defaultMatches
            || strtolower((string) ($column['EXTRA'] ?? '')) !== strtolower($extra)) {
            return 'inconsistent';
        }
    }

    return $primaryCount === 1 && $publicIdUniqueCount === 1 && $storedNameUniqueCount === 1
        ? 'present'
        : 'inconsistent';
}

/** Require the media creation-time index and the exact author foreign key. */
function cms_migration_media_constraints_state(int $createdAtIndexCount, int $authorForeignKeyCount): string
{
    return $createdAtIndexCount === 1 && $authorForeignKeyCount === 1
        ? 'present'
        : 'inconsistent';
}

/** Classify the exact media visibility column introduced by migration 009. */
function cms_migration_media_visibility_column_state(?array $column): string
{
    if ($column === null) {
        return 'missing';
    }
    return strtolower((string) ($column['COLUMN_TYPE'] ?? '')) === "enum('private','public')"
        && ($column['IS_NULLABLE'] ?? null) === 'NO'
        && strtolower((string) ($column['COLUMN_DEFAULT'] ?? '')) === 'private'
        && (string) ($column['EXTRA'] ?? '') === ''
        ? 'present'
        : 'inconsistent';
}

/** Inspect migration 008's exact media table postcondition. */
function cms_migration_media_schema_state(PDO $pdo): string
{
    $table = $pdo->query(
        "SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items'"
    )->fetch(PDO::FETCH_ASSOC);
    if ($table === false) {
        return 'missing';
    }
    if (!is_array($table)) {
        return 'inconsistent';
    }

    $columns = $pdo->query(
        "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items'"
    )->fetchAll(PDO::FETCH_ASSOC);
    $indexes = [];
    foreach ([
        'PRIMARY' => 'id',
        'media_items_public_id_unique' => 'public_id',
        'media_items_stored_name_unique' => 'stored_name',
    ] as $indexName => $columnName) {
        $statement = $pdo->query(
            "SELECT COUNT(*) FROM (
                SELECT INDEX_NAME FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items'
                  AND INDEX_NAME = '" . $indexName . "'
                  AND " . ($indexName === 'PRIMARY' ? '1 = 1' : 'NON_UNIQUE = 0') . "
                GROUP BY INDEX_NAME
                HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = '" . $columnName . "'
            ) AS valid_index"
        );
        $indexes[$indexName] = (int) $statement->fetchColumn();
    }

    if (!is_array($columns) || cms_migration_media_column_state(
        $table,
        $columns,
        $indexes['PRIMARY'],
        $indexes['media_items_public_id_unique'],
        $indexes['media_items_stored_name_unique']
    ) !== 'present') {
        return 'inconsistent';
    }

    $createdAtIndex = (int) $pdo->query(
        "SELECT COUNT(*) FROM (
            SELECT INDEX_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items'
              AND INDEX_NAME = 'media_items_created_at_index'
              AND NON_UNIQUE = 1
            GROUP BY INDEX_NAME
            HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'created_at'
        ) AS valid_index"
    )->fetchColumn();
    $authorForeignKey = (int) $pdo->query(
        "SELECT COUNT(*)
         FROM information_schema.KEY_COLUMN_USAGE kcu
         INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
           ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
          AND rc.TABLE_NAME = kcu.TABLE_NAME
          AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
         WHERE kcu.CONSTRAINT_SCHEMA = DATABASE()
           AND kcu.TABLE_NAME = 'media_items'
           AND kcu.CONSTRAINT_NAME = 'media_items_author_fk'
           AND kcu.COLUMN_NAME = 'created_by'
           AND kcu.REFERENCED_TABLE_SCHEMA = DATABASE()
           AND kcu.REFERENCED_TABLE_NAME = 'users'
           AND kcu.REFERENCED_COLUMN_NAME = 'id'
           AND rc.DELETE_RULE = 'RESTRICT'
           AND rc.UPDATE_RULE = 'RESTRICT'"
    )->fetchColumn();

    return cms_migration_media_constraints_state($createdAtIndex, $authorForeignKey);
}
/** Inspect the visibility column added by migration 009 without mutating schema. */
function cms_migration_media_visibility_schema_state(PDO $pdo): string
{
    $statement = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items'
           AND COLUMN_NAME = 'visibility'"
    );
    $column = $statement->fetch(PDO::FETCH_ASSOC);
    return cms_migration_media_visibility_column_state(is_array($column) ? $column : null);
}

