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
        '010_create_site_menus',
        '011_create_site_settings',
        '012_add_primary_menu_setting',
        '013_add_content_seo_keyword',
        '014_remove_media_visibility',
        '015_add_user_profile_names',
        '016_menu_footer_builder',
        '017_site_homepage_pages',
        '018_create_content_categories',
        '019_navigation_appearance',
        '020_media_original_filenames',
        '021_add_content_robots',
        '022_add_media_content_sha256',
        '023_add_site_favicon',
        '024_default_article_category',
        '025_site_sync_bridge',
        '026_contact_form_email',
        '027_normalize_menu_slug_collations',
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
 * Classify the two profile-name columns introduced by migration 015.
 * A half-applied or differently shaped schema is never modified automatically.
 *
 * @param array<string,mixed>|null $firstName
 * @param array<string,mixed>|null $lastName
 */
function cms_migration_user_profile_names_state(?array $firstName, ?array $lastName): string
{
    if ($firstName === null && $lastName === null) {
        return 'missing';
    }
    if ($firstName === null || $lastName === null) {
        return 'inconsistent';
    }

    foreach ([$firstName, $lastName] as $column) {
        if (strtolower((string) ($column['COLUMN_TYPE'] ?? '')) !== 'varchar(100)'
            || ($column['IS_NULLABLE'] ?? null) !== 'YES'
            || !cms_migration_default_matches($column['COLUMN_DEFAULT'] ?? null, null)
            || strtolower((string) ($column['EXTRA'] ?? '')) !== '') {
            return 'inconsistent';
        }
    }

    return 'present';
}

/** Read the migration 015 postcondition without changing the database. */
function cms_migration_user_profile_names_database_state(PDO $pdo): string
{
    $columns = $pdo->query(
        "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
           AND COLUMN_NAME IN ('first_name', 'last_name')"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($columns)) {
        return 'inconsistent';
    }

    $byName = [];
    foreach ($columns as $column) {
        $name = $column['COLUMN_NAME'] ?? null;
        if (!is_string($name) || !in_array($name, ['first_name', 'last_name'], true) || isset($byName[$name])) {
            return 'inconsistent';
        }
        $byName[$name] = $column;
    }

    return cms_migration_user_profile_names_state(
        $byName['first_name'] ?? null,
        $byName['last_name'] ?? null
    );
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


/** Verify the singleton public settings table and its user audit relation. */
function cms_migration_settings_schema_state(PDO $pdo): string
{
    $table = $pdo->query(
        "SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'"
    )->fetch(PDO::FETCH_ASSOC);
    if ($table === false) {
        return 'missing';
    }
    if (!is_array($table) || ($table['ENGINE'] ?? null) !== 'InnoDB'
        || !is_string($table['TABLE_COLLATION'] ?? null)
        || !str_starts_with(strtolower($table['TABLE_COLLATION']), 'utf8mb4_')) {
        return 'inconsistent';
    }
    $expected = [
        'id' => 'tinyint unsigned', 'site_name' => 'varchar(160)',
        'site_tagline' => 'varchar(240)', 'language' => 'varchar(10)',
        'timezone' => 'varchar(64)', 'contact_email' => 'varchar(254)',
        'contact_phone' => 'varchar(40)', 'updated_by' => 'bigint unsigned',
        'created_at' => 'timestamp', 'updated_at' => 'timestamp',
    ];
    $columns = $pdo->query(
        "SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($columns) || count($columns) < count($expected)
        || count($columns) > count($expected) + 9) {
        return 'inconsistent';
    }
    // Reviewed migrations 012, 016, 017, 019, 023, 024 and 026 extend this table.
    $laterColumns = [
        'primary_menu_slug' => 'varchar(64)',
        'footer_html' => 'mediumtext',
        'homepage_page_id' => 'bigint unsigned',
        'blog_homepage_page_id' => 'bigint unsigned',
        'footer_template_key' => 'varchar(24)', 'footer_menu_slug' => 'varchar(64)',
        'default_article_category_id' => 'bigint unsigned',
        'favicon_media_public_id' => 'char(26)',
        'contact_form_email' => 'varchar(254)',
    ];
    foreach ($columns as $column) {
        $name = $column['COLUMN_NAME'] ?? '';
        $wanted = $expected[$name] ?? $laterColumns[$name] ?? null;
        $type = strtolower((string) ($column['COLUMN_TYPE'] ?? ''));
        if ($wanted === null || ($type !== $wanted
            && !($wanted === 'tinyint unsigned' && $type === 'tinyint(3) unsigned')
            && !($wanted === 'bigint unsigned' && $type === 'bigint(20) unsigned'))) {
            return 'inconsistent';
        }
    }
    $actualNames = array_column($columns, 'COLUMN_NAME');
    foreach ($expected as $name => $_type) {
        if (!in_array($name, $actualNames, true)) {
            return 'inconsistent';
        }
    }
    $primary = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
           AND CONSTRAINT_NAME = 'PRIMARY' AND COLUMN_NAME = 'id'"
    )->fetchColumn();
    $foreign = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
           AND CONSTRAINT_NAME = 'site_settings_updated_by_fk'
           AND COLUMN_NAME = 'updated_by' AND REFERENCED_TABLE_NAME = 'users'
           AND REFERENCED_COLUMN_NAME = 'id'"
    )->fetchColumn();
    return $primary === 1 && $foreign === 1 ? 'present' : 'inconsistent';
}

/** Verify the menu and footer appearance columns introduced by migration 019. */
/** Validate migration 017's nullable unsigned BIGINT settings columns. */
function cms_migration_homepage_page_column_state(?array $column): string
{
    if ($column === null) return 'missing';
    $expected = [
        'COLUMN_TYPE' => 'bigint unsigned',
        'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => null,
        'EXTRA' => '',
    ];
    foreach ($expected as $field => $value) {
        if (!array_key_exists($field, $column)) return 'inconsistent';
        $actual = $column[$field];
        if ($field === 'COLUMN_TYPE' && is_string($actual)) {
            $actual = preg_replace('/^(bigint|int|smallint|mediumint|tinyint)\\(\\d+\\)/i', '$1', $actual);
        }
        if ($field === 'COLUMN_DEFAULT'
            ? !cms_migration_default_matches($actual, null)
            : ($value === null ? $actual !== null : strtolower((string) $actual) !== strtolower($value))) {
            return 'inconsistent';
        }
    }
    return 'present';
}

/** Validate one exact, single-column non-unique BTREE index from migration 017. */
function cms_migration_homepage_page_index_state(array $rows, string $indexName, string $columnName): string
{
    if (count($rows) !== 1) return 'inconsistent';
    $expected = [
        'INDEX_NAME' => $indexName,
        'NON_UNIQUE' => '1',
        'SEQ_IN_INDEX' => '1',
        'COLUMN_NAME' => $columnName,
        'INDEX_TYPE' => 'BTREE',
    ];
    foreach ($expected as $field => $value) {
        if (!isset($rows[0][$field]) || (string) $rows[0][$field] !== $value) return 'inconsistent';
    }
    return 'present';
}

/** Validate migration 017's same-schema content page relationship and actions. */
function cms_migration_homepage_page_foreign_key_state(array $rows, string $schema, string $constraintName, string $columnName): string
{
    if ($schema === '' || count($rows) !== 1) return 'inconsistent';
    $expected = [
        'CONSTRAINT_SCHEMA' => $schema,
        'TABLE_NAME' => 'site_settings',
        'CONSTRAINT_NAME' => $constraintName,
        'COLUMN_NAME' => $columnName,
        'REFERENCED_TABLE_SCHEMA' => $schema,
        'REFERENCED_TABLE_NAME' => 'content_items',
        'REFERENCED_COLUMN_NAME' => 'id',
        'UPDATE_RULE' => 'RESTRICT',
        'DELETE_RULE' => 'SET NULL',
    ];
    foreach ($expected as $field => $value) {
        if (!isset($rows[0][$field]) || !is_string($rows[0][$field])
            || strtoupper($rows[0][$field]) !== strtoupper($value)) return 'inconsistent';
    }
    return 'present';
}

/** Combine the independently atomic homepage-page ALTER statements. */
function cms_migration_homepage_pages_overall_state(string $homepageState, string $blogState): string
{
    $valid = ['missing', 'present', 'inconsistent'];
    if (!in_array($homepageState, $valid, true) || !in_array($blogState, $valid, true)) return 'inconsistent';
    if ($homepageState === 'inconsistent' || $blogState === 'inconsistent') return 'inconsistent';
    if ($homepageState === 'present' && $blogState === 'present') return 'present';
    if ($homepageState === 'missing' && $blogState === 'missing') return 'missing';
    return 'partial';
}

/** Inspect both migration 017 column/index/FK bundles without modifying them. */
function cms_migration_homepage_pages_schema_state(PDO $pdo): string
{
    $schema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($schema === '') return 'inconsistent';
    $componentState = static function (string $column, string $indexName, string $foreignName) use ($pdo, $schema): string {
        $columnCheck = $pdo->prepare(
            "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
               AND COLUMN_NAME = :column_name"
        );
        $columnCheck->execute(['column_name' => $column]);
        $columnRows = $columnCheck->fetchAll(PDO::FETCH_ASSOC);
        $indexCheck = $pdo->prepare(
            "SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
               AND INDEX_NAME = :index_name"
        );
        $indexCheck->execute(['index_name' => $indexName]);
        $indexRows = $indexCheck->fetchAll(PDO::FETCH_ASSOC);
        $foreignCheck = $pdo->prepare(
            "SELECT k.CONSTRAINT_SCHEMA, k.TABLE_NAME, k.CONSTRAINT_NAME,
                    k.COLUMN_NAME, k.REFERENCED_TABLE_SCHEMA, k.REFERENCED_TABLE_NAME,
                    k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
              AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME = 'site_settings'
               AND k.CONSTRAINT_NAME = :constraint_name"
        );
        $foreignCheck->execute(['constraint_name' => $foreignName]);
        $foreignRows = $foreignCheck->fetchAll(PDO::FETCH_ASSOC);
        if ($columnRows === []) {
            return $indexRows === [] && $foreignRows === [] ? 'missing' : 'inconsistent';
        }
        if (count($columnRows) !== 1 || cms_migration_homepage_page_column_state($columnRows[0]) !== 'present'
            || cms_migration_homepage_page_index_state($indexRows, $indexName, $column) !== 'present'
            || cms_migration_homepage_page_foreign_key_state($foreignRows, $schema, $foreignName, $column) !== 'present') {
            return 'inconsistent';
        }
        return 'present';
    };
    return cms_migration_homepage_pages_overall_state(
        $componentState('homepage_page_id', 'site_settings_homepage_page_index', 'site_settings_homepage_page_fk'),
        $componentState('blog_homepage_page_id', 'site_settings_blog_homepage_page_index', 'site_settings_blog_homepage_page_fk')
    );
}

/** Combine the independently created category tables for migration 018. */
function cms_migration_category_schema_overall_state(string $categoriesState, string $mappingState): string
{
    $valid = ['missing', 'present', 'inconsistent'];
    if (!in_array($categoriesState, $valid, true) || !in_array($mappingState, $valid, true)) return 'inconsistent';
    if ($categoriesState === 'inconsistent' || $mappingState === 'inconsistent') return 'inconsistent';
    if ($categoriesState === 'present' && $mappingState === 'present') return 'present';
    if ($categoriesState === 'missing' && $mappingState === 'missing') return 'missing';
    return 'partial';
}

/** Inspect both migration 018 tables for recorded-schema drift and retry planning. */
function cms_migration_category_schema_state(PDO $pdo): string
{
    $schema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($schema === '') return 'inconsistent';
    return cms_migration_category_schema_overall_state(
        cms_migration_category_table_state($pdo, 'content_categories', $schema),
        cms_migration_category_table_state($pdo, 'content_item_categories', $schema)
    );
}

/** Validate one category migration column against its complete reviewed definition. */
function cms_migration_category_column_state(?array $row, string $table, string $column): string
{
    if ($row === null) return 'missing';
    $definitions = [
        'content_categories' => [
            'id' => ['bigint unsigned', 'NO', null, 'auto_increment', 1],
            'name' => ['varchar(190)', 'NO', null, '', 2],
            'slug' => ['varchar(190)', 'NO', null, '', 3],
            'description' => ['text', 'YES', null, '', 4],
            'created_at' => ['timestamp', 'NO', 'current_timestamp', '', 5],
            'updated_at' => ['timestamp', 'NO', 'current_timestamp', 'on update current_timestamp', 6],
        ],
        'content_item_categories' => [
            'content_item_id' => ['bigint unsigned', 'NO', null, '', 1],
            'category_id' => ['bigint unsigned', 'NO', null, '', 2],
            'created_at' => ['timestamp', 'NO', 'current_timestamp', '', 3],
        ],
    ];
    $expected = $definitions[$table][$column] ?? null;
    if ($expected === null) return 'inconsistent';
    foreach (['COLUMN_TYPE', 'IS_NULLABLE', 'COLUMN_DEFAULT', 'EXTRA', 'ORDINAL_POSITION'] as $field) {
        if (!array_key_exists($field, $row)) return 'inconsistent';
    }
    $type = strtolower((string) $row['COLUMN_TYPE']);
    $type = preg_replace('/^(bigint|int|smallint|mediumint|tinyint)\\(\\d+\\)/', '$1', $type);
    $nullable = strtoupper((string) $row['IS_NULLABLE']);
    $extra = strtolower(trim((string) $row['EXTRA']));
    $extra = preg_replace('/\\(\\)/', '', $extra);
    $expectedDefault = $expected[2];
    $expectedExtra = $expected[3];
    if ($type !== $expected[0] || $nullable !== $expected[1]
        || !cms_migration_default_matches($row['COLUMN_DEFAULT'], $expectedDefault)
        || $extra !== $expectedExtra
        || (int) $row['ORDINAL_POSITION'] !== $expected[4]) return 'inconsistent';
    return 'present';
}

/** Validate exact index columns, order, uniqueness, and BTREE type. */
function cms_migration_category_index_state(array $rows, string $indexName, array $columns, bool $unique): string
{
    if (count($rows) !== count($columns)) return 'inconsistent';
    usort($rows, static fn (array $a, array $b): int => (int) ($a['SEQ_IN_INDEX'] ?? 0) <=> (int) ($b['SEQ_IN_INDEX'] ?? 0));
    foreach ($columns as $index => $column) {
        $row = $rows[$index];
        if (($row['INDEX_NAME'] ?? null) !== $indexName
            || (string) ($row['NON_UNIQUE'] ?? '') !== ($unique ? '0' : '1')
            || (int) ($row['SEQ_IN_INDEX'] ?? 0) !== $index + 1
            || ($row['COLUMN_NAME'] ?? null) !== $column
            || strtoupper((string) ($row['INDEX_TYPE'] ?? '')) !== 'BTREE') return 'inconsistent';
    }
    return 'present';
}

/** Validate a category mapping foreign key including same-schema target and delete/update rules. */
function cms_migration_category_foreign_key_state(array $rows, string $schema, string $constraintName, string $column, string $targetTable): string
{
    if ($schema === '' || count($rows) !== 1) return 'inconsistent';
    $expected = [
        'CONSTRAINT_SCHEMA' => $schema,
        'TABLE_NAME' => 'content_item_categories',
        'CONSTRAINT_NAME' => $constraintName,
        'COLUMN_NAME' => $column,
        'REFERENCED_TABLE_SCHEMA' => $schema,
        'REFERENCED_TABLE_NAME' => $targetTable,
        'REFERENCED_COLUMN_NAME' => 'id',
        'UPDATE_RULE' => 'RESTRICT',
        'DELETE_RULE' => 'CASCADE',
    ];
    foreach ($expected as $field => $value) {
        if (!isset($rows[0][$field]) || !is_string($rows[0][$field])
            || strtoupper($rows[0][$field]) !== strtoupper($value)) return 'inconsistent';
    }
    return 'present';
}

/** Verify one category table independently so an interrupted two-table migration can resume safely. */
function cms_migration_category_table_state(PDO $pdo, string $table, string $schema): string
{
    $definitions = [
        'content_categories' => [
            'columns' => ['id', 'name', 'slug', 'description', 'created_at', 'updated_at'],
            'indexes' => [
                ['PRIMARY', ['id'], true],
                ['content_categories_slug_unique', ['slug'], true],
                ['content_categories_name_index', ['name'], false],
            ],
            'foreign_keys' => [],
        ],
        'content_item_categories' => [
            'columns' => ['content_item_id', 'category_id', 'created_at'],
            'indexes' => [
                ['PRIMARY', ['content_item_id', 'category_id'], true],
                ['content_item_categories_category_index', ['category_id', 'content_item_id'], false],
            ],
            'foreign_keys' => [
                ['content_item_categories_content_fk', 'content_item_id', 'content_items'],
                ['content_item_categories_category_fk', 'category_id', 'content_categories'],
            ],
        ],
    ];
    if ($schema === '' || !isset($definitions[$table])) return 'inconsistent';

    $tableCheck = $pdo->prepare(
        'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
    );
    $tableCheck->execute(['table_name' => $table]);
    $tableRows = $tableCheck->fetchAll(PDO::FETCH_ASSOC);
    if ($tableRows === []) return 'missing';
    if (count($tableRows) !== 1 || ($tableRows[0]['ENGINE'] ?? null) !== 'InnoDB'
        || ($tableRows[0]['TABLE_COLLATION'] ?? null) !== 'utf8mb4_unicode_ci') return 'inconsistent';

    $columnCheck = $pdo->prepare(
        'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, ORDINAL_POSITION
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
    );
    $columnCheck->execute(['table_name' => $table]);
    $columnRows = $columnCheck->fetchAll(PDO::FETCH_ASSOC);
    if (count($columnRows) !== count($definitions[$table]['columns'])) return 'inconsistent';
    $actualColumns = [];
    foreach ($columnRows as $row) {
        $column = (string) ($row['COLUMN_NAME'] ?? '');
        if (!in_array($column, $definitions[$table]['columns'], true) || isset($actualColumns[$column])
            || cms_migration_category_column_state($row, $table, $column) !== 'present') return 'inconsistent';
        $actualColumns[$column] = true;
    }
    foreach ($definitions[$table]['columns'] as $column) {
        if (!isset($actualColumns[$column])) return 'inconsistent';
    }

    foreach ($definitions[$table]['indexes'] as [$indexName, $indexColumns, $unique]) {
        $indexCheck = $pdo->prepare(
            'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name
               AND INDEX_NAME = :index_name'
        );
        $indexCheck->execute(['table_name' => $table, 'index_name' => $indexName]);
        if (cms_migration_category_index_state($indexCheck->fetchAll(PDO::FETCH_ASSOC), $indexName, $indexColumns, $unique) !== 'present') return 'inconsistent';
    }

    foreach ($definitions[$table]['foreign_keys'] as [$constraintName, $column, $targetTable]) {
        $foreignCheck = $pdo->prepare(
            "SELECT k.CONSTRAINT_SCHEMA, k.TABLE_NAME, k.CONSTRAINT_NAME,
                    k.COLUMN_NAME, k.REFERENCED_TABLE_SCHEMA, k.REFERENCED_TABLE_NAME,
                    k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
              AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             WHERE k.CONSTRAINT_SCHEMA = DATABASE()
               AND k.TABLE_NAME = :table_name AND k.CONSTRAINT_NAME = :constraint_name"
        );
        $foreignCheck->execute(['table_name' => $table, 'constraint_name' => $constraintName]);
        if (cms_migration_category_foreign_key_state($foreignCheck->fetchAll(PDO::FETCH_ASSOC), $schema, $constraintName, $column, $targetTable) !== 'present') return 'inconsistent';
    }
    return 'present';
}

/** Classify one table's migration 019 columns and, for settings, its index and FK. */
function cms_migration_navigation_appearance_table_state(PDO $pdo, string $table): string
{
    $expected = [
        'site_menus' => [
            'template_key' => ['varchar(24)', 'NO', 'classic'],
            'overlay_enabled' => ['tinyint(1)', 'NO', '0'],
            'sticky_enabled' => ['tinyint(1)', 'NO', '0'],
        ],
        'site_settings' => [
            'footer_template_key' => ['varchar(24)', 'NO', 'minimal'],
            'footer_menu_slug' => ['varchar(64)', 'YES', null],
        ],
    ];
    if (!isset($expected[$table])) return 'inconsistent';
    $columnFilter = $table === 'site_menus'
        ? "'template_key', 'overlay_enabled', 'sticky_enabled'"
        : "'footer_template_key', 'footer_menu_slug'";
    $statement = $pdo->prepare(
        'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name
           AND COLUMN_NAME IN (' . $columnFilter . ')'
    );
    $statement->execute(['table_name' => $table]);
    $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($rows)) return 'inconsistent';
    $actual = [];
    foreach ($rows as $row) {
        $column = (string) ($row['COLUMN_NAME'] ?? '');
        if (!isset($expected[$table][$column]) || isset($actual[$column])) return 'inconsistent';
        [$type, $nullable, $default] = $expected[$table][$column];
        if (strtolower((string) ($row['COLUMN_TYPE'] ?? '')) !== $type
            || ($row['IS_NULLABLE'] ?? null) !== $nullable
            || !cms_migration_default_matches($row['COLUMN_DEFAULT'] ?? null, $default)) return 'inconsistent';
        $actual[$column] = true;
    }
    if (count($actual) === 0) return 'missing';
    if (count($actual) !== count($expected[$table])) return 'inconsistent';
    if ($table === 'site_settings') {
        $indexRows = $pdo->query(
            "SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
               AND INDEX_NAME = 'site_settings_footer_menu_slug_index'"
        )->fetchAll(PDO::FETCH_ASSOC);
        if (cms_migration_navigation_appearance_index_state($indexRows) !== 'present') return 'inconsistent';
        $foreignRows = $pdo->query(
            "SELECT kcu.CONSTRAINT_SCHEMA, kcu.TABLE_NAME, kcu.CONSTRAINT_NAME,
                    kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_SCHEMA, kcu.REFERENCED_TABLE_NAME,
                    kcu.REFERENCED_COLUMN_NAME, rc.UPDATE_RULE, rc.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE AS kcu
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS AS rc
               ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
              AND rc.TABLE_NAME = kcu.TABLE_NAME AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
             WHERE kcu.CONSTRAINT_SCHEMA = DATABASE()
               AND kcu.TABLE_NAME = 'site_settings'
               AND kcu.CONSTRAINT_NAME = 'site_settings_footer_menu_fk'"
        )->fetchAll(PDO::FETCH_ASSOC);
        if (cms_migration_navigation_appearance_foreign_key_state($foreignRows) !== 'present') return 'inconsistent';
    }
    return 'present';
}

/** Distinguish a recoverable interruption between migration 019's two ALTER statements. */
function cms_migration_navigation_appearance_overall_state(string $menusState, string $settingsState): string
{
    if (!in_array($menusState, ['missing', 'present'], true)
        || !in_array($settingsState, ['missing', 'present'], true)) return 'inconsistent';
    if ($menusState === 'missing' && $settingsState === 'missing') return 'missing';
    if ($menusState === 'present' && $settingsState === 'present') return 'present';
    return 'partial';
}

function cms_migration_navigation_appearance_schema_state(PDO $pdo): string
{
    return cms_migration_navigation_appearance_overall_state(
        cms_migration_navigation_appearance_table_state($pdo, 'site_menus'),
        cms_migration_navigation_appearance_table_state($pdo, 'site_settings')
    );
}


/** Validate the named non-unique BTREE index on the footer menu selector. */
function cms_migration_navigation_appearance_index_state(array $rows): string
{
    if (count($rows) !== 1) return 'inconsistent';
    $row = $rows[0];
    $expected = [
        'INDEX_NAME' => 'site_settings_footer_menu_slug_index',
        'NON_UNIQUE' => '1',
        'SEQ_IN_INDEX' => '1',
        'COLUMN_NAME' => 'footer_menu_slug',
        'INDEX_TYPE' => 'BTREE',
    ];
    foreach ($expected as $field => $value) {
        if (!array_key_exists($field, $row)
            || (string) $row[$field] !== $value) return 'inconsistent';
    }
    return 'present';
}

/** Validate the exact footer-menu relation and its referential actions. */
function cms_migration_navigation_appearance_foreign_key_state(array $rows): string
{
    if (count($rows) !== 1) return 'inconsistent';
    $row = $rows[0];
    $expected = [
        'TABLE_NAME' => 'site_settings',
        'CONSTRAINT_NAME' => 'site_settings_footer_menu_fk',
        'COLUMN_NAME' => 'footer_menu_slug',
        'REFERENCED_TABLE_NAME' => 'site_menus',
        'REFERENCED_COLUMN_NAME' => 'slug',
        'UPDATE_RULE' => 'CASCADE',
        'DELETE_RULE' => 'SET NULL',
    ];
    foreach ($expected as $field => $value) {
        if (!isset($row[$field]) || !is_string($row[$field])
            || strtoupper($row[$field]) !== strtoupper($value)) return 'inconsistent';
    }
    if (!isset($row['CONSTRAINT_SCHEMA'], $row['REFERENCED_TABLE_SCHEMA'])
        || !is_string($row['CONSTRAINT_SCHEMA'])
        || !is_string($row['REFERENCED_TABLE_SCHEMA'])
        || $row['CONSTRAINT_SCHEMA'] === ''
        || $row['CONSTRAINT_SCHEMA'] !== $row['REFERENCED_TABLE_SCHEMA']) {
        return 'inconsistent';
    }
    return 'present';
}


/** Classify the nullable media content digest column introduced by migration 022. */
function cms_migration_media_content_sha256_column_state(?array $column): string
{
    if ($column === null) return 'missing';
    if (strtolower((string)($column['COLUMN_TYPE'] ?? '')) !== 'char(64)'
        || ($column['IS_NULLABLE'] ?? null) !== 'YES'
        || !cms_migration_default_matches($column['COLUMN_DEFAULT'] ?? null, null)
        || strtolower((string)($column['EXTRA'] ?? '')) !== '') return 'inconsistent';
    return 'present';
}

/** Classify the non-unique digest lookup index introduced by migration 022. */
function cms_migration_media_content_sha256_index_state(array $rows): string
{
    if ($rows === []) return 'missing';
    if (count($rows) !== 1) return 'inconsistent';
    $row = $rows[0];
    return ($row['INDEX_NAME'] ?? null) === 'media_items_content_sha256_index'
        && (int)($row['NON_UNIQUE'] ?? 0) === 1
        && (int)($row['SEQ_IN_INDEX'] ?? 0) === 1
        && ($row['COLUMN_NAME'] ?? null) === 'content_sha256'
        && strtoupper((string)($row['INDEX_TYPE'] ?? '')) === 'BTREE'
        ? 'present' : 'inconsistent';
}

/** Read the complete migration 022 postcondition without modifying the schema. */
function cms_migration_media_content_sha256_database_state(PDO $pdo): string
{
    $column = $pdo->query("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'media_items' AND COLUMN_NAME = 'content_sha256'")->fetch(PDO::FETCH_ASSOC);
    $rows = $pdo->query("SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE
        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'media_items' AND INDEX_NAME = 'media_items_content_sha256_index'")->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($rows)) return 'inconsistent';
    if ($column === false && $rows === []) return 'missing';
    if ($column === false || !is_array($column)
        || cms_migration_media_content_sha256_column_state($column) !== 'present'
        || cms_migration_media_content_sha256_index_state($rows) !== 'present') return 'inconsistent';
    return 'present';
}

/** Classify the exact nullable favicon media identifier added by migration 023. */
function cms_migration_site_favicon_column_state(?array $column): string
{
    if ($column === null) return 'missing';
    return strtolower((string) ($column['COLUMN_TYPE'] ?? '')) === 'char(26)'
        && ($column['IS_NULLABLE'] ?? null) === 'YES'
        && cms_migration_default_matches($column['COLUMN_DEFAULT'] ?? null, null)
        && strtolower((string) ($column['EXTRA'] ?? '')) === ''
        ? 'present'
        : 'inconsistent';
}

/** Read migration 023's favicon-column postcondition without modifying the database. */
function cms_migration_site_favicon_database_state(PDO $pdo): string
{
    $statement = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
           AND COLUMN_NAME = 'favicon_media_public_id'"
    );
    $column = $statement->fetch(PDO::FETCH_ASSOC);
    if ($column === false) return 'missing';
    if (!is_array($column)) return 'inconsistent';
    return cms_migration_site_favicon_column_state($column);
}

/** Classify the stored_name column introduced by migration 020. */
function cms_migration_media_original_filename_column_state(?array $column): string
{
    if ($column === null) return 'missing';
    foreach (['COLUMN_TYPE', 'IS_NULLABLE', 'COLUMN_DEFAULT', 'EXTRA'] as $field) {
        if (!array_key_exists($field, $column)) return 'inconsistent';
    }
    $type = strtolower((string) $column['COLUMN_TYPE']);
    $nullable = $column['IS_NULLABLE'] === 'NO';
    $noDefault = cms_migration_default_matches($column['COLUMN_DEFAULT'], null);
    $noExtra = is_string($column['EXTRA']) && strtolower($column['EXTRA']) === '';
    if (!$nullable || !$noDefault || !$noExtra) return 'inconsistent';
    if ($type === 'char(64)') return 'legacy';
    return $type === 'varchar(255)' ? 'present' : 'inconsistent';
}

/** Read the exact stored_name postcondition without modifying the schema. */
function cms_migration_media_original_filename_database_state(PDO $pdo): string
{
    $statement = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items'
           AND COLUMN_NAME = 'stored_name'"
    );
    $column = $statement->fetch(PDO::FETCH_ASSOC);
    if ($column === false) return 'missing';
    if (!is_array($column)) return 'inconsistent';
    return cms_migration_media_original_filename_column_state($column);
}

/** Verify the optional primary-menu selector and its foreign-key relation. */
function cms_migration_primary_menu_setting_schema_state(PDO $pdo): string
{
    $column = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
           AND COLUMN_NAME = 'primary_menu_slug'"
    )->fetch(PDO::FETCH_ASSOC);
    if ($column === false) {
        return 'missing';
    }
    if (!is_array($column) || strtolower((string) ($column['COLUMN_TYPE'] ?? '')) !== 'varchar(64)'
        || ($column['IS_NULLABLE'] ?? null) !== 'YES') {
        return 'inconsistent';
    }
    $foreign = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
           AND CONSTRAINT_NAME = 'site_settings_primary_menu_fk'
           AND COLUMN_NAME = 'primary_menu_slug' AND REFERENCED_TABLE_NAME = 'site_menus'
           AND REFERENCED_COLUMN_NAME = 'slug'"
    )->fetchColumn();
    return $foreign === 1 ? 'present' : 'inconsistent';
}


/**
 * MariaDB may expose an SQL NULL column default as the string "NULL"
 * through information_schema. Treat only that representation as NULL.
 */
function cms_migration_default_matches(mixed $actual, ?string $expected): bool
{
    if ($expected === null) {
        return $actual === null || (is_string($actual) && strtoupper(trim($actual)) === 'NULL');
    }

    if (!is_string($actual)) {
        return false;
    }

    $actual = trim($actual);
    // MariaDB may return character defaults with SQL quotes included,
    // such as "'draft'" or "''", through information_schema.
    if (strlen($actual) >= 2 && $actual[0] === "'" && $actual[strlen($actual) - 1] === "'") {
        $actual = str_replace("''", "'", substr($actual, 1, -1));
    }

    // MariaDB may expose CURRENT_TIMESTAMP as current_timestamp() in
    // information_schema even when the reviewed migration uses current_timestamp.
    $actualDefault = strtolower($actual);
    $expectedDefault = strtolower($expected);
    if ($actualDefault === 'current_timestamp()') {
        $actualDefault = 'current_timestamp';
    }
    if ($expectedDefault === 'current_timestamp()') {
        $expectedDefault = 'current_timestamp';
    }

    return $actualDefault === $expectedDefault;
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
        'seo_keyword' => ['varchar(255)', 'YES', null, ''],
        'seo_title' => ['varchar(360)', 'YES', null, ''],
        'seo_description' => ['varchar(500)', 'YES', null, ''],
        'robots' => ['varchar(30)', 'YES', null, ''],
        'author_id' => ['bigint unsigned', 'NO', null, ''],
        'created_at' => ['timestamp', 'NO', 'current_timestamp()', ''],
        'updated_at' => ['timestamp', 'NO', 'current_timestamp()', 'on update current_timestamp()'],
        'published_at' => ['timestamp', 'YES', null, ''],
    ];

    $hasSeoKeyword = false;
    $hasRobots = false;
    foreach ($columns as $column) {
        if (($column['COLUMN_NAME'] ?? null) === 'seo_keyword') $hasSeoKeyword = true;
        if (($column['COLUMN_NAME'] ?? null) === 'robots') $hasRobots = true;
    }
    if (count($columns) !== count($expected) - ($hasSeoKeyword ? 0 : 1) - ($hasRobots ? 0 : 1)) {
        return 'inconsistent';
    }
    if (!$hasSeoKeyword) unset($expected['seo_keyword']);
    if (!$hasRobots) unset($expected['robots']);

    foreach ($columns as $column) {
        if (!is_array($column) || !isset($expected[$column['COLUMN_NAME'] ?? ''])) {
            return 'inconsistent';
        }
        [$type, $nullable, $default, $extra] = $expected[$column['COLUMN_NAME']];
        $actualType = strtolower((string) ($column['COLUMN_TYPE'] ?? ''));
        $typeMatches = $actualType === $type
            || (($column['COLUMN_NAME'] ?? null) === 'stored_name' && $actualType === 'varchar(255)')
            || ($type === 'bigint unsigned' && $actualType === 'bigint(20) unsigned');
        $actualDefault = $column['COLUMN_DEFAULT'] ?? null;
        $defaultMatches = cms_migration_default_matches($actualDefault, $default);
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

/** Inspect the per-content robots override introduced by migration 021. */
function cms_migration_content_robots_state(PDO $pdo): string
{
    $statement = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_items'
           AND COLUMN_NAME = 'robots'"
    );
    $column = $statement->fetch(PDO::FETCH_ASSOC);
    if ($column === false) return 'missing';
    return strtolower((string) ($column['COLUMN_TYPE'] ?? '')) === 'varchar(30)'
        && ($column['IS_NULLABLE'] ?? null) === 'YES'
        && cms_migration_default_matches($column['COLUMN_DEFAULT'] ?? null, null)
        && strtolower((string) ($column['EXTRA'] ?? '')) === ''
        ? 'present'
        : 'inconsistent';
}

/** Inspect the SEO keyword column introduced by migration 013. */
function cms_migration_content_seo_keyword_state(PDO $pdo): string
{
    $statement = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_items'
           AND COLUMN_NAME = 'seo_keyword'"
    );
    $column = $statement->fetch(PDO::FETCH_ASSOC);
    if ($column === false) {
        return 'missing';
    }
    return strtolower((string) ($column['COLUMN_TYPE'] ?? '')) === 'varchar(255)'
        && ($column['IS_NULLABLE'] ?? null) === 'YES'
        && cms_migration_default_matches($column['COLUMN_DEFAULT'] ?? null, null)
        && strtolower((string) ($column['EXTRA'] ?? '')) === ''
        ? 'present'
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
    $hasContentSha256 = false;
    foreach ($columns as $column) {
        $columnName = $column['COLUMN_NAME'] ?? null;
        if ($columnName === 'visibility') {
            $hasVisibility = true;
        } elseif ($columnName === 'content_sha256') {
            $hasContentSha256 = true;
        }
    }
    $expectedColumnCount = count($expected)
        - ($hasVisibility ? 0 : 1)
        + ($hasContentSha256 ? 1 : 0);
    if (count($columns) !== $expectedColumnCount) {
        return 'inconsistent';
    }
    if (!$hasVisibility) {
        unset($expected['visibility']);
    }
    if ($hasContentSha256) {
        // Migration 022 adds this optional column; its dedicated checker
        // separately verifies the lookup index and exact postcondition.
        $expected['content_sha256'] = ['char(64)', 'YES', null, ''];
    }
    foreach ($columns as $column) {
        $name = $column['COLUMN_NAME'] ?? null;
        if (!is_string($name) || !isset($expected[$name])) {
            return 'inconsistent';
        }
        [$type, $nullable, $default, $extra] = $expected[$name];
        $actualType = strtolower((string) ($column['COLUMN_TYPE'] ?? ''));
        $typeMatches = $actualType === $type
            || ($name === 'stored_name' && in_array($actualType, ['char(64)', 'varchar(255)'], true))
            || ($type === 'bigint unsigned' && $actualType === 'bigint(20) unsigned')
            || ($type === 'int unsigned' && $actualType === 'int(10) unsigned');
        $actualDefault = $column['COLUMN_DEFAULT'] ?? null;
        $defaultMatches = cms_migration_default_matches($actualDefault, $default);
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
/**
 * Classify one nullable optional column added by a migration.
 *
 * @param array<string,mixed>|null $column
 */
function cms_migration_optional_column_state(?array $column, string $type): string
{
    if ($column === null) {
        return 'missing';
    }
    return strtolower((string) ($column['COLUMN_TYPE'] ?? '')) === strtolower($type)
        && ($column['IS_NULLABLE'] ?? null) === 'YES'
        && cms_migration_default_matches($column['COLUMN_DEFAULT'] ?? null, null)
        && strtolower((string) ($column['EXTRA'] ?? '')) === ''
        ? 'present'
        : 'inconsistent';
}

/**
 * Inspect the independently committed ALTER TABLE statements in migration 016.
 *
 * @return array{status:string,items:string,menu:string,settings:string}
 */
function cms_migration_menu_footer_builder_database_state(PDO $pdo): array
{
    $readColumn = static function (string $table, string $column) use ($pdo): ?array {
        $statement = $pdo->prepare(
            "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name
               AND COLUMN_NAME = :column_name"
        );
        $statement->execute(['table_name' => $table, 'column_name' => $column]);
        $result = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($result) ? $result : null;
    };

    $linkType = $readColumn('site_menu_items', 'link_type');
    $contentId = $readColumn('site_menu_items', 'content_id');
    if ($linkType === null && $contentId === null) {
        $itemsState = 'missing';
    } elseif ($linkType === null || $contentId === null
        || strtolower((string) ($linkType['COLUMN_TYPE'] ?? '')) !== "enum('static','dynamic')"
        || ($linkType['IS_NULLABLE'] ?? null) !== 'NO'
        || !cms_migration_default_matches($linkType['COLUMN_DEFAULT'] ?? null, 'static')
        || strtolower((string) ($linkType['EXTRA'] ?? '')) !== ''
        || !in_array(strtolower((string) ($contentId['COLUMN_TYPE'] ?? '')), ['bigint unsigned', 'bigint(20) unsigned'], true)
        || ($contentId['IS_NULLABLE'] ?? null) !== 'YES'
        || !cms_migration_default_matches($contentId['COLUMN_DEFAULT'] ?? null, null)
        || strtolower((string) ($contentId['EXTRA'] ?? '')) !== '') {
        $itemsState = 'inconsistent';
    } else {
        $indexRows = $pdo->query(
            "SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_menu_items'
               AND INDEX_NAME = 'site_menu_items_content_index'"
        )->fetchAll(PDO::FETCH_ASSOC);
        $schema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $foreignRows = $pdo->query(
            "SELECT k.CONSTRAINT_SCHEMA, k.TABLE_NAME, k.CONSTRAINT_NAME,
                    k.COLUMN_NAME, k.REFERENCED_TABLE_SCHEMA, k.REFERENCED_TABLE_NAME,
                    k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
              AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
             WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME = 'site_menu_items'
               AND k.CONSTRAINT_NAME = 'site_menu_items_content_fk'"
        )->fetchAll(PDO::FETCH_ASSOC);
        $itemsState = cms_migration_menu_footer_builder_index_state($indexRows) === 'present'
            && cms_migration_menu_footer_builder_foreign_key_state($foreignRows, $schema) === 'present'
            ? 'present' : 'inconsistent';
    }

    $menuState = cms_migration_optional_column_state($readColumn('site_menus', 'custom_html'), 'mediumtext');
    $settingsState = cms_migration_optional_column_state($readColumn('site_settings', 'footer_html'), 'mediumtext');
    $states = [$itemsState, $menuState, $settingsState];
    $presentCount = count(array_filter($states, static fn (string $state): bool => $state === 'present'));
    $missingCount = count(array_filter($states, static fn (string $state): bool => $state === 'missing'));
    $status = in_array('inconsistent', $states, true) ? 'inconsistent'
        : ($presentCount === 3 ? 'present' : ($missingCount === 3 ? 'missing' : 'partial'));

    return ['status' => $status, 'items' => $itemsState, 'menu' => $menuState, 'settings' => $settingsState];
}




/** Validate the exact non-unique BTREE index introduced by migration 016. */
function cms_migration_menu_footer_builder_index_state(array $rows): string
{
    if (count($rows) !== 1) return 'inconsistent';
    $row = $rows[0];
    $expected = [
        'INDEX_NAME' => 'site_menu_items_content_index',
        'NON_UNIQUE' => '1',
        'SEQ_IN_INDEX' => '1',
        'COLUMN_NAME' => 'content_id',
        'INDEX_TYPE' => 'BTREE',
    ];
    foreach ($expected as $field => $value) {
        if (!array_key_exists($field, $row)
            || (string) $row[$field] !== $value) return 'inconsistent';
    }
    return 'present';
}

/** Validate migration 016's FK, including the referenced schema and actions. */
function cms_migration_menu_footer_builder_foreign_key_state(array $rows, string $schema): string
{
    if ($schema === '' || count($rows) !== 1) return 'inconsistent';
    $row = $rows[0];
    $expected = [
        'CONSTRAINT_SCHEMA' => $schema,
        'TABLE_NAME' => 'site_menu_items',
        'CONSTRAINT_NAME' => 'site_menu_items_content_fk',
        'COLUMN_NAME' => 'content_id',
        'REFERENCED_TABLE_SCHEMA' => $schema,
        'REFERENCED_TABLE_NAME' => 'content_items',
        'REFERENCED_COLUMN_NAME' => 'id',
        'UPDATE_RULE' => 'RESTRICT',
        'DELETE_RULE' => 'SET NULL',
    ];
    foreach ($expected as $field => $value) {
        if (!isset($row[$field]) || !is_string($row[$field])
            || strtoupper($row[$field]) !== strtoupper($value)) return 'inconsistent';
    }
    return 'present';
}

/** Verify both menu tables, their required columns, indexes and relationships. */
function cms_migration_menus_schema_state(PDO $pdo): string
{
    $tables = $pdo->query(
        "SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN ('site_menus', 'site_menu_items')"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($tables) || $tables === []) {
        return 'missing';
    }
    if (count($tables) !== 2) {
        return 'inconsistent';
    }
    foreach ($tables as $table) {
        if (($table['ENGINE'] ?? null) !== 'InnoDB'
            || !is_string($table['TABLE_COLLATION'] ?? null)
            || !str_starts_with(strtolower($table['TABLE_COLLATION']), 'utf8mb4_')) {
            return 'inconsistent';
        }
    }

    $expected = [
        'site_menus' => [
            'id' => 'bigint unsigned', 'name' => 'varchar(120)', 'slug' => 'varchar(64)',
            'status' => "enum('draft','published')", 'created_at' => 'timestamp', 'updated_at' => 'timestamp',
        ],
        'site_menu_items' => [
            'id' => 'bigint unsigned', 'menu_id' => 'bigint unsigned', 'parent_id' => 'bigint unsigned',
            'title' => 'varchar(120)', 'url' => 'varchar(2048)', 'target' => "enum('_self','_blank')",
            'status' => "enum('active','disabled')", 'sort_order' => 'int unsigned',
            'created_at' => 'timestamp', 'updated_at' => 'timestamp',
        ],
    ];
    // Migration 016 legitimately extends these tables. Migration 010 must
    // validate its original columns while allowing only those reviewed additions.
    $allowedLaterColumns = [
        'site_menus' => [
            'custom_html' => 'mediumtext', 'template_key' => 'varchar(24)',
            'overlay_enabled' => 'tinyint(1)', 'sticky_enabled' => 'tinyint(1)',
        ],
        'site_menu_items' => [
            'link_type' => "enum('static','dynamic')",
            'content_id' => 'bigint unsigned',
        ],
    ];
    $columns = $pdo->query(
        "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN ('site_menus', 'site_menu_items')"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($columns)) {
        return 'inconsistent';
    }
    $actual = [];
    foreach ($columns as $column) {
        $table = $column['TABLE_NAME'] ?? '';
        $name = $column['COLUMN_NAME'] ?? '';
        $isOriginalColumn = isset($expected[$table][$name]);
        $isReviewedLaterColumn = isset($allowedLaterColumns[$table][$name]);
        if (!$isOriginalColumn && !$isReviewedLaterColumn) {
            return 'inconsistent';
        }
        $type = strtolower((string) ($column['COLUMN_TYPE'] ?? ''));
        $wanted = $isOriginalColumn ? $expected[$table][$name] : $allowedLaterColumns[$table][$name];
        if ($type !== $wanted
            && !($wanted === 'bigint unsigned' && $type === 'bigint(20) unsigned')
            && !($wanted === 'int unsigned' && $type === 'int(10) unsigned')) {
            return 'inconsistent';
        }
        $actual[$table][$name] = true;
    }
    foreach ($expected as $table => $fields) {
        foreach ($fields as $requiredColumn => $_definition) {
            if (!isset($actual[$table][$requiredColumn])) {
                return 'inconsistent';
            }
        }
    }

    $constraints = (int) $pdo->query(
        "SELECT COUNT(*) FROM (
            SELECT k.CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE k
            INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
             AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             AND r.TABLE_NAME = k.TABLE_NAME
            WHERE k.CONSTRAINT_SCHEMA = DATABASE()
              AND k.TABLE_NAME = 'site_menu_items'
              AND (
                (k.CONSTRAINT_NAME = 'site_menu_items_menu_fk' AND k.COLUMN_NAME = 'menu_id'
                 AND k.REFERENCED_TABLE_NAME = 'site_menus' AND k.REFERENCED_COLUMN_NAME = 'id')
                OR
                (k.CONSTRAINT_NAME = 'site_menu_items_parent_fk' AND k.COLUMN_NAME = 'parent_id'
                 AND k.REFERENCED_TABLE_NAME = 'site_menu_items' AND k.REFERENCED_COLUMN_NAME = 'id')
              )
              AND r.UPDATE_RULE = 'RESTRICT' AND r.DELETE_RULE = 'CASCADE'
            GROUP BY k.CONSTRAINT_NAME
            HAVING COUNT(*) = 1
        ) AS valid_menu_foreign_keys"
    )->fetchColumn();
    $indexes = (int) $pdo->query(
        "SELECT COUNT(*) FROM (
            SELECT INDEX_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_menus'
              AND INDEX_NAME = 'site_menus_slug_unique' AND NON_UNIQUE = 0
            GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'slug'
         ) AS valid_menu_slug"
    )->fetchColumn();
    $itemIndexes = (int) $pdo->query(
        "SELECT COUNT(*) FROM (
            SELECT INDEX_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_menu_items'
              AND (
                (INDEX_NAME = 'site_menu_items_menu_order_index' AND NON_UNIQUE = 1
                 AND COLUMN_NAME IN ('menu_id', 'sort_order', 'id'))
                OR (INDEX_NAME = 'site_menu_items_parent_index' AND NON_UNIQUE = 1 AND COLUMN_NAME = 'parent_id')
              )
            GROUP BY INDEX_NAME
            HAVING (INDEX_NAME = 'site_menu_items_menu_order_index' AND COUNT(*) = 3)
                OR (INDEX_NAME = 'site_menu_items_parent_index' AND COUNT(*) = 1)
         ) AS valid_menu_item_indexes"
    )->fetchColumn();
    $primaryKeys = (int) $pdo->query(
        "SELECT COUNT(*) FROM (
            SELECT TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('site_menus', 'site_menu_items')
              AND CONSTRAINT_NAME = 'PRIMARY' AND COLUMN_NAME = 'id'
            GROUP BY TABLE_NAME HAVING COUNT(*) = 1
         ) AS valid_menu_primary_keys"
    )->fetchColumn();
    return $constraints === 2 && $indexes === 1 && $itemIndexes === 2 && $primaryKeys === 2
        ? 'present'
        : 'inconsistent';
}


/** Verify migration 023's nullable site favicon media reference. */
function cms_migration_site_favicon_schema_state(PDO $pdo): string
{
    $rows = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
           AND COLUMN_NAME = 'favicon_media_public_id'"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) === 0) return 'missing';
    if (count($rows) !== 1) return 'inconsistent';
    $column = $rows[0];
    return strtolower((string) ($column['COLUMN_TYPE'] ?? '')) === 'char(26)'
        && strtoupper((string) ($column['IS_NULLABLE'] ?? '')) === 'YES'
        && cms_migration_default_matches($column['COLUMN_DEFAULT'] ?? null, null)
        && trim((string) ($column['EXTRA'] ?? '')) === ''
        ? 'present'
        : 'inconsistent';
}

/** Verify migration 026's dedicated contact-form recipient column. */
function cms_migration_contact_form_email_schema_state(PDO $pdo): string
{
    $rows = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
           AND COLUMN_NAME = 'contact_form_email'"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) === 0) return 'missing';
    if (count($rows) !== 1) return 'inconsistent';
    return cms_migration_optional_column_state($rows[0], 'varchar(254)');
}

/** Verify migration 024's default article category column, lookup index and FK. */
function cms_migration_default_article_category_schema_state(PDO $pdo): string
{
    $column = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
           AND COLUMN_NAME = 'default_article_category_id'"
    )->fetchAll(PDO::FETCH_ASSOC);
    $index = $pdo->query(
        "SELECT NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
           AND INDEX_NAME = 'site_settings_default_article_category_index'
         ORDER BY SEQ_IN_INDEX"
    )->fetchAll(PDO::FETCH_ASSOC);
    $foreign = $pdo->query(
        "SELECT k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                r.UPDATE_RULE, r.DELETE_RULE
         FROM information_schema.KEY_COLUMN_USAGE k
         INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
           ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
          AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
         WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME = 'site_settings'
           AND k.CONSTRAINT_NAME = 'site_settings_default_article_category_fk'"
    )->fetchAll(PDO::FETCH_ASSOC);

    $columnPresent = count($column) === 1
        && in_array(strtolower((string) $column[0]['COLUMN_TYPE']), ['bigint unsigned', 'bigint(20) unsigned'], true)
        && strtoupper((string) $column[0]['IS_NULLABLE']) === 'YES'
        && cms_migration_default_matches($column[0]['COLUMN_DEFAULT'] ?? null, null)
        && (string) $column[0]['EXTRA'] === '';
    $indexPresent = count($index) === 1
        && (int) $index[0]['NON_UNIQUE'] === 1
        && (int) $index[0]['SEQ_IN_INDEX'] === 1
        && $index[0]['COLUMN_NAME'] === 'default_article_category_id'
        && strtoupper((string) $index[0]['INDEX_TYPE']) === 'BTREE';
    $foreignPresent = count($foreign) === 1
        && $foreign[0]['COLUMN_NAME'] === 'default_article_category_id'
        && $foreign[0]['REFERENCED_TABLE_NAME'] === 'content_categories'
        && $foreign[0]['REFERENCED_COLUMN_NAME'] === 'id'
        && strtoupper((string) $foreign[0]['UPDATE_RULE']) === 'RESTRICT'
        && strtoupper((string) $foreign[0]['DELETE_RULE']) === 'RESTRICT';

    if (!$columnPresent && count($column) > 0) return 'inconsistent';
    if (!$indexPresent && count($index) > 0) return 'inconsistent';
    if (!$foreignPresent && count($foreign) > 0) return 'inconsistent';
    if (!$columnPresent && !$indexPresent && !$foreignPresent) return 'missing';
    return $columnPresent && $indexPresent && $foreignPresent ? 'present' : 'partial';
}


/** Verify the site-sync bridge tables before migration 025 is accepted or repaired. */
function cms_migration_site_sync_bridge_database_state(PDO $pdo): string
{
    $expected = [
        'site_sync_api_keys' => ['id','key_id','key_hash','label','scopes_json','created_by','created_at','last_used_at','expires_at','revoked_at'],
        'site_sync_changes' => ['seq','collection','record_id','state','changed_at','actor_id'],
        'site_sync_idempotency' => ['id','api_key_id','idempotency_key','payload_hash','response_json','created_at'],
    ];
    $schema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $present = 0;
    foreach ($expected as $table => $columns) {
        $tableQuery = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=:schema AND TABLE_NAME=:table AND TABLE_TYPE='BASE TABLE'");
        $tableQuery->execute(['schema'=>$schema,'table'=>$table]);
        $count = (int) $tableQuery->fetchColumn();
        if ($count === 0) continue;
        if ($count !== 1) return 'inconsistent';
        $present++;
        $columnQuery = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=:schema AND TABLE_NAME=:table');
        $columnQuery->execute(['schema'=>$schema,'table'=>$table]);
        $actual = array_map('strval',$columnQuery->fetchAll(PDO::FETCH_COLUMN));
        if (array_diff($columns,$actual) !== []) return 'inconsistent';
    }
    if ($present === 0) return 'missing';
    return $present === count($expected) ? 'present' : 'partial';
}


/**
 * Verify the canonical utf8mb4 collation shared by the menu slug and both
 * settings references. MySQL 8 dumps can otherwise create 0900_ai_ci child
 * columns against a unicode_ci parent and fail with FK error 3780.
 */
function cms_migration_menu_slug_collation_schema_state(PDO $pdo): string
{
    $columns = $pdo->query(
        "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE,
                CHARACTER_SET_NAME, COLLATION_NAME
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND ((TABLE_NAME = 'site_menus' AND COLUMN_NAME = 'slug')
             OR (TABLE_NAME = 'site_settings' AND COLUMN_NAME IN ('primary_menu_slug', 'footer_menu_slug')))"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($columns) || $columns === []) return 'missing';
    if (count($columns) !== 3) return 'inconsistent';
    $expected = [
        'site_menus.slug' => ['varchar(64)', 'NO'],
        'site_settings.primary_menu_slug' => ['varchar(64)', 'YES'],
        'site_settings.footer_menu_slug' => ['varchar(64)', 'YES'],
    ];
    foreach ($columns as $column) {
        $key = (string) ($column['TABLE_NAME'] ?? '') . '.' . (string) ($column['COLUMN_NAME'] ?? '');
        if (!isset($expected[$key])
            || strtolower((string) ($column['COLUMN_TYPE'] ?? '')) !== $expected[$key][0]
            || strtoupper((string) ($column['IS_NULLABLE'] ?? '')) !== $expected[$key][1]) {
            return 'inconsistent';
        }
        if (strtolower((string) ($column['CHARACTER_SET_NAME'] ?? '')) !== 'utf8mb4') {
            return 'inconsistent';
        }
        if (strtolower((string) ($column['COLLATION_NAME'] ?? '')) !== 'utf8mb4_unicode_ci') {
            return 'needs_repair';
        }
    }
    $foreign = $pdo->query(
        "SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME,
                k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE
         FROM information_schema.KEY_COLUMN_USAGE k
         INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
           ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
          AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
         WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME = 'site_settings'
           AND k.CONSTRAINT_NAME IN ('site_settings_primary_menu_fk', 'site_settings_footer_menu_fk')"
    )->fetchAll(PDO::FETCH_ASSOC);
    $expectedForeign = [
        'site_settings_primary_menu_fk' => 'primary_menu_slug',
        'site_settings_footer_menu_fk' => 'footer_menu_slug',
    ];
    $seen = [];
    foreach ($foreign as $row) {
        $name = (string) ($row['CONSTRAINT_NAME'] ?? '');
        if (!isset($expectedForeign[$name])
            || ($row['COLUMN_NAME'] ?? null) !== $expectedForeign[$name]
            || ($row['REFERENCED_TABLE_NAME'] ?? null) !== 'site_menus'
            || ($row['REFERENCED_COLUMN_NAME'] ?? null) !== 'slug'
            || strtoupper((string) ($row['UPDATE_RULE'] ?? '')) !== 'CASCADE'
            || strtoupper((string) ($row['DELETE_RULE'] ?? '')) !== 'SET NULL'
            || isset($seen[$name])) {
            return 'inconsistent';
        }
        $seen[$name] = true;
    }
    if (count($seen) !== 2) return 'needs_repair';
    return 'present';
}

/**
 * Safely repair only the reviewed menu slug collation/FK pair. No row values
 * are rewritten. Orphans and values that would collide under the canonical
 * collation stop the migration before any DDL is attempted.
 */
function cms_migration_repair_menu_slug_collations(PDO $pdo): void
{
    $state = cms_migration_menu_slug_collation_schema_state($pdo);
    if ($state === 'present') return;
    if (!in_array($state, ['needs_repair'], true)) {
        throw new RuntimeException('Menu slug columns do not match the reviewed schema; refusing collation repair.');
    }

    $duplicates = (int) $pdo->query(
        "SELECT COUNT(*) FROM (
            SELECT slug COLLATE utf8mb4_unicode_ci AS normalized_slug
            FROM site_menus
            GROUP BY slug COLLATE utf8mb4_unicode_ci
            HAVING COUNT(*) > 1
        ) AS duplicate_menu_slugs"
    )->fetchColumn();
    if ($duplicates !== 0) {
        throw new RuntimeException('Menu slugs collide under utf8mb4_unicode_ci; refusing collation repair.');
    }

    $orphans = (int) $pdo->query(
        "SELECT COUNT(*) FROM site_settings s
         LEFT JOIN site_menus m
           ON CONVERT(s.primary_menu_slug USING utf8mb4) COLLATE utf8mb4_unicode_ci
            = CONVERT(m.slug USING utf8mb4) COLLATE utf8mb4_unicode_ci
         WHERE s.primary_menu_slug IS NOT NULL AND m.id IS NULL"
    )->fetchColumn() + (int) $pdo->query(
        "SELECT COUNT(*) FROM site_settings s
         LEFT JOIN site_menus m
           ON CONVERT(s.footer_menu_slug USING utf8mb4) COLLATE utf8mb4_unicode_ci
            = CONVERT(m.slug USING utf8mb4) COLLATE utf8mb4_unicode_ci
         WHERE s.footer_menu_slug IS NOT NULL AND m.id IS NULL"
    )->fetchColumn();
    if ($orphans !== 0) {
        throw new RuntimeException('Menu settings contain orphaned slugs; refusing to recreate foreign keys.');
    }

    $foreign = $pdo->query(
        "SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                r.UPDATE_RULE, r.DELETE_RULE
         FROM information_schema.KEY_COLUMN_USAGE k
         INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
           ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
          AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
         WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME = 'site_settings'
           AND k.CONSTRAINT_NAME IN ('site_settings_primary_menu_fk', 'site_settings_footer_menu_fk')"
    )->fetchAll(PDO::FETCH_ASSOC);
    $expectedForeign = [
        'site_settings_primary_menu_fk' => ['primary_menu_slug', 'CASCADE', 'SET NULL'],
        'site_settings_footer_menu_fk' => ['footer_menu_slug', 'CASCADE', 'SET NULL'],
    ];
    foreach ($foreign as $row) {
        $name = (string) ($row['CONSTRAINT_NAME'] ?? '');
        $expected = $expectedForeign[$name] ?? null;
        if ($expected === null || ($row['COLUMN_NAME'] ?? null) !== $expected[0]
            || ($row['REFERENCED_TABLE_NAME'] ?? null) !== 'site_menus'
            || ($row['REFERENCED_COLUMN_NAME'] ?? null) !== 'slug'
            || strtoupper((string) ($row['UPDATE_RULE'] ?? '')) !== $expected[1]
            || strtoupper((string) ($row['DELETE_RULE'] ?? '')) !== $expected[2]) {
            throw new RuntimeException('A menu foreign key has an unexpected definition; refusing to replace it.');
        }
    }

    foreach (array_keys($expectedForeign) as $constraint) {
        $exists = false;
        foreach ($foreign as $row) {
            if (($row['CONSTRAINT_NAME'] ?? null) === $constraint) $exists = true;
        }
        if ($exists) $pdo->exec('ALTER TABLE site_settings DROP FOREIGN KEY ' . $constraint);
    }
    $pdo->exec(
        'ALTER TABLE site_menus MODIFY slug VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL'
    );
    $pdo->exec(
        'ALTER TABLE site_settings '
        . 'MODIFY primary_menu_slug VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL, '
        . 'MODIFY footer_menu_slug VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL'
    );
    $pdo->exec(
        'ALTER TABLE site_settings '
        . 'ADD CONSTRAINT site_settings_primary_menu_fk FOREIGN KEY (primary_menu_slug) REFERENCES site_menus (slug) ON UPDATE CASCADE ON DELETE SET NULL, '
        . 'ADD CONSTRAINT site_settings_footer_menu_fk FOREIGN KEY (footer_menu_slug) REFERENCES site_menus (slug) ON UPDATE CASCADE ON DELETE SET NULL'
    );
    if (cms_migration_menu_slug_collation_schema_state($pdo) !== 'present') {
        throw new RuntimeException('Menu slug collation repair did not reach its exact schema postcondition.');
    }
}
