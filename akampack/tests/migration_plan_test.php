<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/migration_plan.php';


$registeredMigrations = cms_migration_load_manifest(dirname(__DIR__));
if (count($registeredMigrations) !== 27
    || ($registeredMigrations[8]['version'] ?? null) !== '009_add_media_visibility'
    || !str_contains($registeredMigrations[8]['sql'], "DEFAULT 'private'")
    || ($registeredMigrations[9]['version'] ?? null) !== '010_create_site_menus'
    || !str_contains($registeredMigrations[9]['sql'], 'site_menu_items_parent_fk')
    || ($registeredMigrations[10]['version'] ?? null) !== '011_create_site_settings'
    || !str_contains($registeredMigrations[10]['sql'], 'site_settings_updated_by_fk')
    || ($registeredMigrations[11]['version'] ?? null) !== '012_add_primary_menu_setting'
    || !str_contains($registeredMigrations[11]['sql'], 'site_settings_primary_menu_fk')
    || ($registeredMigrations[12]['version'] ?? null) !== '013_add_content_seo_keyword'
    || !str_contains($registeredMigrations[12]['sql'], 'ADD COLUMN seo_keyword')
    || ($registeredMigrations[13]['version'] ?? null) !== '014_remove_media_visibility'
    || !str_contains($registeredMigrations[13]['sql'], 'DROP COLUMN visibility')
    || ($registeredMigrations[14]['version'] ?? null) !== '015_add_user_profile_names'
    || !str_contains($registeredMigrations[14]['sql'], 'ADD COLUMN first_name')
    || ($registeredMigrations[15]['version'] ?? null) !== '016_menu_footer_builder'
    || !str_contains($registeredMigrations[15]['sql'], 'ADD COLUMN link_type')
    || !str_contains($registeredMigrations[15]['sql'], 'ADD COLUMN custom_html')
    || !str_contains($registeredMigrations[15]['sql'], 'ADD COLUMN footer_html')
    || ($registeredMigrations[16]['version'] ?? null) !== '017_site_homepage_pages'
    || !str_contains($registeredMigrations[16]['sql'], 'ADD COLUMN homepage_page_id')
    || !str_contains($registeredMigrations[16]['sql'], 'ADD COLUMN blog_homepage_page_id')
    || ($registeredMigrations[17]['version'] ?? null) !== '018_create_content_categories'
    || !str_contains($registeredMigrations[17]['sql'], 'CREATE TABLE IF NOT EXISTS content_categories')
    || !str_contains($registeredMigrations[17]['sql'], 'content_item_categories_category_fk')
    || ($registeredMigrations[18]['version'] ?? null) !== '019_navigation_appearance'
    || !str_contains($registeredMigrations[18]['sql'], 'ADD COLUMN overlay_enabled')
    || !str_contains($registeredMigrations[18]['sql'], 'ADD COLUMN footer_menu_slug')
    || ($registeredMigrations[19]['version'] ?? null) !== '020_media_original_filenames'
    || !str_contains($registeredMigrations[19]['sql'], 'MODIFY stored_name VARCHAR(255) NOT NULL')
    || ($registeredMigrations[20]['version'] ?? null) !== '021_add_content_robots'
    || !str_contains($registeredMigrations[20]['sql'], 'ADD COLUMN robots VARCHAR(30) NULL DEFAULT NULL')
    || ($registeredMigrations[21]['version'] ?? null) !== '022_add_media_content_sha256'
    || !str_contains($registeredMigrations[21]['sql'], 'ADD COLUMN content_sha256 CHAR(64) NULL DEFAULT NULL')
    || !str_contains($registeredMigrations[21]['sql'], 'ADD KEY media_items_content_sha256_index')
    || ($registeredMigrations[22]['version'] ?? null) !== '023_add_site_favicon'
    || !str_contains($registeredMigrations[22]['sql'], 'ADD COLUMN favicon_media_public_id CHAR(26) NULL')
    || ($registeredMigrations[23]['version'] ?? null) !== '024_default_article_category'
    || !str_contains($registeredMigrations[23]['sql'], 'ADD COLUMN default_article_category_id BIGINT UNSIGNED NULL')
    || !str_contains($registeredMigrations[23]['sql'], 'site_settings_default_article_category_fk')
    || ($registeredMigrations[24]['version'] ?? null) !== '025_site_sync_bridge'
    || !str_contains($registeredMigrations[24]['sql'], 'site_sync_api_keys')
    || !str_contains($registeredMigrations[24]['sql'], 'site_sync_changes')
    || !str_contains($registeredMigrations[24]['sql'], 'site_sync_idempotency')
    || ($registeredMigrations[25]['version'] ?? null) !== '026_contact_form_email'
    || !str_contains($registeredMigrations[25]['sql'], 'ADD COLUMN contact_form_email VARCHAR(254) NULL')
    || ($registeredMigrations[26]['version'] ?? null) !== '027_normalize_menu_slug_collations'
    || !str_contains($registeredMigrations[26]['sql'], 'COLLATE utf8mb4_unicode_ci')
    || !str_contains($registeredMigrations[26]['sql'], 'site_settings_primary_menu_fk')
    || !str_contains($registeredMigrations[26]['sql'], 'site_settings_footer_menu_fk')) {
    throw new RuntimeException('Migration registry must include the reviewed content and media schema upgrades.');
}


$runnerSource = file_get_contents(dirname(__DIR__) . '/bin/migrate.php');
$planSource = file_get_contents(dirname(__DIR__) . '/app/migration_plan.php');
if (is_string($runnerSource)) $runnerSource = str_replace("\r\n", "\n", $runnerSource);
if (is_string($planSource)) $planSource = str_replace("\r\n", "\n", $planSource);
if (!is_string($runnerSource) || !is_string($planSource)
    || str_contains($runnerSource, 'cms_migration_media_visibility_schema_state')
    || !str_contains($runnerSource, '$contentSeoKeywordMigration')
    || !str_contains($runnerSource, '$mediaVisibilityRemovalMigration')
    || !str_contains($runnerSource, 'cms_migration_menus_schema_state')
    || !str_contains($runnerSource, 'cms_migration_settings_schema_state')
    || !str_contains($planSource, "'contact_form_email' => 'varchar(254)'")
    || !str_contains($planSource, 'count($expected) + 9')
    || !str_contains($runnerSource, 'cms_migration_primary_menu_setting_schema_state')
    || !str_contains($runnerSource, '$userProfileNamesMigration')
    || !str_contains($runnerSource, 'cms_migration_user_profile_names_database_state($pdo)')
    || !str_contains($runnerSource, 'cms_migration_menu_footer_builder_database_state($pdo)')
    || !str_contains($planSource, 'function cms_migration_menu_footer_builder_index_state(')
    || !str_contains($planSource, 'function cms_migration_menu_footer_builder_foreign_key_state(')
    || !str_contains($runnerSource, '$menuFooterBuilderMigration')
    || !str_contains($runnerSource, '$contentCategoriesMigration')
    || !str_contains($runnerSource, '$navigationAppearanceMigration')
    || !str_contains($runnerSource, "\$migration['version'] === \$navigationAppearanceMigration")
    || !str_contains($runnerSource, 'Migration 019 does not contain its two reviewed ALTER statements')
    || !str_contains($runnerSource, 'Migration 019 ran but its exact menu/footer appearance schema postcondition could not be verified')
    || !str_contains($runnerSource, 'Migration 019 repair failed its exact schema postcondition')
    || !str_contains($runnerSource, '$contactFormEmailMigration')
    || !str_contains($runnerSource, 'cms_migration_contact_form_email_schema_state')
    || !str_contains($runnerSource, 'Migration 026 ran but its exact contact form email column postcondition could not be verified')
    || !str_contains($runnerSource, 'Migration 019 is recorded but its schema is missing')
    || !str_contains($runnerSource, 'cms_migration_navigation_appearance_schema_state($pdo)')
    || !str_contains($runnerSource, 'information_schema.REFERENTIAL_CONSTRAINTS')
    || !str_contains($runnerSource, 'information_schema.STATISTICS')
    || !str_contains($planSource, 'function cms_migration_navigation_appearance_index_state(')
    || !str_contains($planSource, 'function cms_migration_navigation_appearance_foreign_key_state(')
    || !str_contains($runnerSource, 'through 027;')
    || !str_contains($runnerSource, '$menuSlugCollationMigration')
    || !str_contains($runnerSource, 'cms_migration_repair_menu_slug_collations($pdo)')
    || !str_contains($planSource, 'function cms_migration_menu_slug_collation_schema_state(')
    || !str_contains($planSource, 'function cms_migration_repair_menu_slug_collations(')
    || !str_contains($runnerSource, '$mediaOriginalFilenameMigration')
    || !str_contains($runnerSource, 'cms_migration_media_original_filename_database_state($pdo)')
    || !str_contains($runnerSource, 'Migration 020 ran but its exact stored_name schema postcondition could not be verified')
    || !str_contains($runnerSource, 'cms_migration_category_table_state($pdo, $table, $schema)')
    || !str_contains($planSource, 'function cms_migration_category_column_state(')
    || !str_contains($planSource, 'function cms_migration_category_index_state(')
    || !str_contains($planSource, 'function cms_migration_category_foreign_key_state(')
    || !str_contains($runnerSource, 'cms_migration_homepage_page_column_state($columnRows[0])')
    || !str_contains($runnerSource, 'cms_migration_homepage_page_index_state($indexCheck->fetchAll(PDO::FETCH_ASSOC), $indexName, $column)')
    || !str_contains($runnerSource, 'cms_migration_homepage_page_foreign_key_state($foreignCheck->fetchAll(PDO::FETCH_ASSOC), $schema, $foreignName, $column)')
    || !str_contains($runnerSource, 'cms_migration_homepage_pages_schema_state($pdo)')
    || !str_contains($runnerSource, 'cms_migration_category_schema_state($pdo)')
    || strpos($runnerSource, '$homepagePagesState = cms_migration_homepage_pages_schema_state($pdo)') === false
    || strpos($runnerSource, '$homepagePagesState = cms_migration_homepage_pages_schema_state($pdo)') > strrpos($runnerSource, "foreach (\$plan['pending'] as \$migration) {")
    || strpos($runnerSource, '$categorySchemaState = cms_migration_category_schema_state($pdo)') === false
    || strpos($runnerSource, '$categorySchemaState = cms_migration_category_schema_state($pdo)') > strrpos($runnerSource, "foreach (\$plan['pending'] as \$migration) {")) {
    throw new RuntimeException('Migration runner must safely apply the reviewed content and media schema upgrades.');
}

$mediaDigestMigrationSql = $registeredMigrations[21]['sql'] ?? '';
$profileMigrationSql = $registeredMigrations[14]['sql'] ?? '';
$builderMigrationSql = $registeredMigrations[15]['sql'] ?? '';
$homepageMigrationSql = $registeredMigrations[16]['sql'] ?? '';
$filenameMigrationSql = $registeredMigrations[19]['sql'] ?? '';
$countStatements = static function (string $sql): int {
    $parts = preg_split('/;\\s*(?:\\r?\\n|$)/', trim($sql));
    return is_array($parts) ? count(array_filter($parts, static fn (string $part): bool => trim($part) !== '')) : 0;
};
if ($countStatements($mediaDigestMigrationSql) !== 1
    || !str_contains($runnerSource, '$mediaContentSha256Migration')
    || !str_contains($runnerSource, 'cms_migration_media_content_sha256_database_state($pdo)')
    || !str_contains($runnerSource, 'through 027;')
    || $countStatements($profileMigrationSql) !== 1
    || !str_contains($profileMigrationSql, 'ADD COLUMN first_name')
    || !str_contains($profileMigrationSql, 'ADD COLUMN last_name')
    || !str_contains($runnerSource, "\$migration['version'] === \$userProfileNamesMigration && \$userProfileNamesState === 'missing'")
    || $countStatements($builderMigrationSql) !== 3
    || !str_contains($runnerSource, "['items', 'menu', 'settings']")
    || !str_contains($runnerSource, "\$menuFooterBuilderState = cms_migration_menu_footer_builder_database_state(\$pdo)")
    || $countStatements($homepageMigrationSql) !== 2
    || !str_contains($runnerSource, "\$columns = ['homepage_page_id', 'blog_homepage_page_id']")
    || !str_contains($runnerSource, 'if (count($columnRows) === 0)')
    || $countStatements($filenameMigrationSql) !== 1
    || !str_contains($runnerSource, "if (\$mediaOriginalFilenameState !== 'present')")) {
    throw new RuntimeException('Migrations 015-017 and 020 must retain reviewed atomic statement boundaries and safe retry checks.');
}

$digestColumnPresent = ['COLUMN_TYPE' => 'char(64)', 'IS_NULLABLE' => 'YES', 'COLUMN_DEFAULT' => null, 'EXTRA' => ''];
$digestIndexPresent = [['INDEX_NAME' => 'media_items_content_sha256_index', 'NON_UNIQUE' => 1, 'SEQ_IN_INDEX' => 1, 'COLUMN_NAME' => 'content_sha256', 'INDEX_TYPE' => 'BTREE']];
if (cms_migration_media_content_sha256_column_state(null) !== 'missing'
    || cms_migration_media_content_sha256_column_state($digestColumnPresent) !== 'present'
    || cms_migration_media_content_sha256_column_state(array_merge($digestColumnPresent, ['COLUMN_TYPE' => 'varchar(64)'])) !== 'inconsistent'
    || cms_migration_media_content_sha256_index_state([]) !== 'missing'
    || cms_migration_media_content_sha256_index_state($digestIndexPresent) !== 'present'
    || cms_migration_media_content_sha256_index_state([array_merge($digestIndexPresent[0], ['NON_UNIQUE' => 0])]) !== 'inconsistent') {
    throw new RuntimeException('Media SHA-256 migration schema-state checks failed.');
}

$faviconColumnPresent = ['COLUMN_TYPE' => 'char(26)', 'IS_NULLABLE' => 'YES', 'COLUMN_DEFAULT' => null, 'EXTRA' => ''];
$faviconColumnCases = [
    ['missing favicon column', null, 'missing'],
    ['exact nullable ULID column', $faviconColumnPresent, 'present'],
    ['wrong column type', array_merge($faviconColumnPresent, ['COLUMN_TYPE' => 'varchar(26)']), 'inconsistent'],
    ['non-nullable column', array_merge($faviconColumnPresent, ['IS_NULLABLE' => 'NO']), 'inconsistent'],
    ['unexpected default', array_merge($faviconColumnPresent, ['COLUMN_DEFAULT' => '']), 'inconsistent'],
    ['unexpected generated column', array_merge($faviconColumnPresent, ['EXTRA' => 'VIRTUAL GENERATED']), 'inconsistent'],
];
foreach ($faviconColumnCases as [$label, $column, $expected]) {
    if (cms_migration_site_favicon_column_state($column) !== $expected) {
        throw new RuntimeException('Migration 023 favicon schema-state test failed: ' . $label);
    }
}

$makeMigration = static function (string $version, string $sql): array {
    return ['version' => $version, 'checksum' => hash('sha256', $sql), 'sql' => $sql];
};
$one = $makeMigration('001_create_users', 'CREATE TABLE users (id INT);');
$two = $makeMigration('002_create_roles', 'CREATE TABLE roles (id INT);');
$three = $makeMigration('003_create_permissions', 'CREATE TABLE permissions (id INT);');
$manifest = [$one, $two, $three];
$applied = static fn (array ...$items): array => array_map(
    static fn (array $item): array => ['version' => $item['version'], 'checksum' => $item['checksum']],
    $items
);

$validCases = [
    ['empty database', [], [], 0],
    ['all migrations applied', $manifest, $applied($one, $two, $three), 0],
    ['first migration pending', $manifest, [], 3],
    ['middle and final pending', $manifest, $applied($one), 2],
    ['last migration pending', $manifest, $applied($one, $two), 1],
];
foreach ($validCases as [$label, $items, $history, $pendingCount]) {
    $plan = cms_migration_build_plan($items, $history);
    if (count($plan['pending']) !== $pendingCount) {
        throw new RuntimeException('Migration plan test failed: ' . $label);
    }
}

$invalidCases = [
    ['unknown version', $manifest, [['version' => '999_unknown', 'checksum' => str_repeat('a', 64)]]],
    ['duplicate history row', $manifest, $applied($one, $one)],
    ['checksum mismatch', $manifest, [['version' => $one['version'], 'checksum' => str_repeat('b', 64)]]],
    ['history gap', $manifest, $applied($one, $three)],
    ['invalid checksum', $manifest, [['version' => $one['version'], 'checksum' => 'bad']]],
    ['missing checksum', $manifest, [['version' => $one['version']]]],
    ['non-string version', $manifest, [['version' => 1, 'checksum' => $one['checksum']]]],
    ['duplicate manifest version', [$one, $one], []],
    ['invalid manifest version', [$makeMigration('../outside', 'SELECT 1;')], []],
    ['empty migration SQL', [['version' => '001_create_users', 'checksum' => hash('sha256', ''), 'sql' => ' ']], []],
    ['manifest checksum does not match SQL', [['version' => '001_create_users', 'checksum' => str_repeat('a', 64), 'sql' => 'SELECT 1;']], []],
    ['associative manifest array', ['first' => $one], []],
    ['associative history array', $manifest, ['first' => ['version' => $one['version'], 'checksum' => $one['checksum']]]],
];
foreach ($invalidCases as [$label, $items, $history]) {
    try {
        cms_migration_build_plan($items, $history);
    } catch (RuntimeException) {
        continue;
    }
    throw new RuntimeException('Invalid migration history was accepted: ' . $label);
}


$columnStateCases = [
    ['column absent', null, 'missing'],
    ['exact auth version column', [
        'COLUMN_TYPE' => 'bigint unsigned',
        'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => '1',
        'EXTRA' => '',
    ], 'present'],
    ['MariaDB bigint display width', [
        'COLUMN_TYPE' => 'bigint(20) unsigned',
        'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => '1',
        'EXTRA' => '',
    ], 'present'],
    ['signed integer', [
        'COLUMN_TYPE' => 'bigint',
        'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => '1',
        'EXTRA' => '',
    ], 'inconsistent'],
    ['nullable integer', [
        'COLUMN_TYPE' => 'bigint unsigned',
        'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => '1',
        'EXTRA' => '',
    ], 'inconsistent'],
    ['wrong default', [
        'COLUMN_TYPE' => 'bigint unsigned',
        'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => '0',
        'EXTRA' => '',
    ], 'inconsistent'],
    ['unexpected generated column', [
        'COLUMN_TYPE' => 'bigint unsigned',
        'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => '1',
        'EXTRA' => 'VIRTUAL GENERATED',
    ], 'inconsistent'],
    ['missing metadata field', [
        'COLUMN_TYPE' => 'bigint unsigned',
        'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => '1',
    ], 'inconsistent'],
];
foreach ($columnStateCases as [$label, $column, $expected]) {
    $actual = cms_migration_auth_version_column_state($column);
    if ($actual !== $expected) {
        throw new RuntimeException('Auth version recovery test failed: ' . $label);
    }
}


$profileNameCases = [
    ['both columns absent', null, null, 'missing'],
    ['both exact nullable columns', [
        'COLUMN_TYPE' => 'varchar(100)', 'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], [
        'COLUMN_TYPE' => 'varchar(100)', 'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => 'NULL', 'EXTRA' => '',
    ], 'present'],
    ['first name missing', null, [
        'COLUMN_TYPE' => 'varchar(100)', 'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], 'inconsistent'],
    ['wrong column length', [
        'COLUMN_TYPE' => 'varchar(80)', 'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], [
        'COLUMN_TYPE' => 'varchar(100)', 'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], 'inconsistent'],
    ['not nullable', [
        'COLUMN_TYPE' => 'varchar(100)', 'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => '', 'EXTRA' => '',
    ], [
        'COLUMN_TYPE' => 'varchar(100)', 'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], 'inconsistent'],
];
foreach ($profileNameCases as [$label, $firstName, $lastName, $expected]) {
    if (cms_migration_user_profile_names_state($firstName, $lastName) !== $expected) {
        throw new RuntimeException('Profile-name migration state test failed: ' . $label);
    }
}

$mediaFilenameColumnCases = [
    ['missing column', null, 'missing'],
    ['legacy char 64 column', [
        'COLUMN_TYPE' => 'char(64)', 'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], 'legacy'],
    ['exact varchar 255 required column', [
        'COLUMN_TYPE' => 'varchar(255)', 'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], 'present'],
    ['short varchar', [
        'COLUMN_TYPE' => 'varchar(190)', 'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], 'inconsistent'],
    ['nullable varchar', [
        'COLUMN_TYPE' => 'varchar(255)', 'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], 'inconsistent'],
    ['missing schema metadata', [
        'COLUMN_TYPE' => 'varchar(255)', 'IS_NULLABLE' => 'NO',
        'EXTRA' => '',
    ], 'inconsistent'],
    ['unexpected default', [
        'COLUMN_TYPE' => 'varchar(255)', 'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => '', 'EXTRA' => '',
    ], 'inconsistent'],
];
foreach ($mediaFilenameColumnCases as [$label, $column, $expected]) {
    if (cms_migration_media_original_filename_column_state($column) !== $expected) {
        throw new RuntimeException('Media filename migration state test failed: ' . $label);
    }
}

$optionalColumnCases = [
    ['missing optional column', null, 'mediumtext', 'missing'],
    ['exact nullable mediumtext', [
        'COLUMN_TYPE' => 'mediumtext', 'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], 'mediumtext', 'present'],
    ['exact nullable contact form email column', [
        'COLUMN_TYPE' => 'varchar(254)', 'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], 'varchar(254)', 'present'],
    ['wrong optional type', [
        'COLUMN_TYPE' => 'text', 'IS_NULLABLE' => 'YES',
        'COLUMN_DEFAULT' => null, 'EXTRA' => '',
    ], 'mediumtext', 'inconsistent'],
    ['non-null optional column', [
        'COLUMN_TYPE' => 'mediumtext', 'IS_NULLABLE' => 'NO',
        'COLUMN_DEFAULT' => '', 'EXTRA' => '',
    ], 'mediumtext', 'inconsistent'],
];
foreach ($optionalColumnCases as [$label, $column, $type, $expected]) {
    if (cms_migration_optional_column_state($column, $type) !== $expected) {
        throw new RuntimeException('Optional migration column test failed: ' . $label);
    }
}

$expectedContentColumns = [
    ['id', 'bigint unsigned', 'NO', null, 'auto_increment'],
    ['public_id', 'char(26)', 'NO', null, ''],
    ['content_type', "enum('page','article')", 'NO', null, ''],
    ['slug', 'varchar(190)', 'NO', null, ''],
    ['title', 'varchar(360)', 'NO', null, ''],
    ['excerpt', 'text', 'YES', null, ''],
    ['status', "enum('draft','published','archived')", 'NO', 'draft', ''],
    ['source_json_path', 'varchar(255)', 'NO', null, ''],
    ['source_hash', 'char(64)', 'NO', null, ''],
    ['seo_title', 'varchar(360)', 'YES', null, ''],
    ['seo_description', 'varchar(500)', 'YES', null, ''],
    ['author_id', 'bigint unsigned', 'NO', null, ''],
    ['created_at', 'timestamp', 'NO', 'current_timestamp()', ''],
    ['updated_at', 'timestamp', 'NO', 'current_timestamp()', 'on update current_timestamp()'],
    ['published_at', 'timestamp', 'YES', null, ''],
];
$validContentColumns = array_map(
    static fn (array $column): array => [
        'COLUMN_NAME' => $column[0],
        'COLUMN_TYPE' => $column[1],
        'IS_NULLABLE' => $column[2],
        'COLUMN_DEFAULT' => $column[3],
        'EXTRA' => $column[4],
    ],
    $expectedContentColumns
);
$contentTableInfo = ['ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'];
$contentSchemaCases = [
    ['valid schema before SEO keyword', $contentTableInfo, $validContentColumns, 1, 1, 'present'],
    ['valid schema after SEO keyword', $contentTableInfo, array_merge($validContentColumns, [['COLUMN_NAME' => 'seo_keyword', 'COLUMN_TYPE' => 'varchar(255)', 'IS_NULLABLE' => 'YES', 'COLUMN_DEFAULT' => null, 'EXTRA' => '']]), 1, 1, 'present'],
    ['MariaDB bigint width', $contentTableInfo, array_replace($validContentColumns, [0 => array_merge($validContentColumns[0], ['COLUMN_TYPE' => 'bigint(20) unsigned'])]), 1, 1, 'present'],
    ['wrong storage engine', ['ENGINE' => 'MyISAM', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'], $validContentColumns, 1, 1, 'inconsistent'],
    ['wrong collation', ['ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'latin1_swedish_ci'], $validContentColumns, 1, 1, 'inconsistent'],
    ['missing column', $contentTableInfo, array_slice($validContentColumns, 1), 1, 1, 'inconsistent'],
    ['extra column', $contentTableInfo, array_merge($validContentColumns, [['COLUMN_NAME' => 'unexpected']]), 1, 1, 'inconsistent'],
    ['signed primary id', $contentTableInfo, array_replace($validContentColumns, [0 => array_merge($validContentColumns[0], ['COLUMN_TYPE' => 'bigint'])]), 1, 1, 'inconsistent'],
    ['nullable title', $contentTableInfo, array_replace($validContentColumns, [4 => array_merge($validContentColumns[4], ['IS_NULLABLE' => 'YES'])]), 1, 1, 'inconsistent'],
    ['wrong status default', $contentTableInfo, array_replace($validContentColumns, [6 => array_merge($validContentColumns[6], ['COLUMN_DEFAULT' => 'published'])]), 1, 1, 'inconsistent'],
    ['missing primary key', $contentTableInfo, $validContentColumns, 0, 1, 'inconsistent'],
    ['missing public id unique index', $contentTableInfo, $validContentColumns, 1, 0, 'inconsistent'],
];
foreach ($contentSchemaCases as [$label, $tableInfo, $columns, $primaryCount, $uniqueCount, $expected]) {
    $actual = cms_migration_content_column_state($tableInfo, $columns, $primaryCount, $uniqueCount);
    if ($actual !== $expected) {
        throw new RuntimeException('Content schema validation test failed: ' . $label);
    }
}


$projectRoot = dirname(__DIR__);
$migrationRunner = file_get_contents($projectRoot . '/bin/migrate.php');
$installerSource = file_get_contents($projectRoot . '/install/index.php');
if (is_string($migrationRunner)) $migrationRunner = str_replace("\r\n", "\n", $migrationRunner);
if (is_string($installerSource)) $installerSource = str_replace("\r\n", "\n", $installerSource);
if (!is_string($migrationRunner) || !is_string($installerSource)
    || !str_contains($migrationRunner, "'008_create_media_items'")
    || !str_contains($migrationRunner, 'cms_migration_media_schema_state($pdo)')
    || !str_contains($installerSource, "['008_create_media_items', 'media_items', 'createdMediaItemsTable']")
    || !str_contains($installerSource, "['015_add_user_profile_names', 'users', 'createdUsersTable']")
    || !str_contains($installerSource, "['016_menu_footer_builder', 'site_menus', 'createdSiteMenusTable']")
    || !str_contains($installerSource, "['017_site_homepage_pages', 'site_settings', 'createdSiteSettingsTable']")
    || !str_contains($installerSource, "['018_create_content_categories', 'content_categories', 'createdContentCategoriesTable']")
    || !str_contains($installerSource, "['024_default_article_category', 'site_settings', 'createdSiteSettingsTable']")
    || !str_contains($installerSource, "['025_site_sync_bridge', 'site_sync_api_keys', 'createdSiteSyncApiKeysTable']")
    || !str_contains($installerSource, "['026_contact_form_email', 'site_settings', 'createdSiteSettingsTable']")
    || !str_contains($installerSource, "'site_sync_idempotency' => \$createdSiteSyncIdempotencyTable")
    || !str_contains($installerSource, "'site_sync_changes' => \$createdSiteSyncChangesTable")
    || !str_contains($installerSource, "'site_sync_api_keys' => \$createdSiteSyncApiKeysTable")
    || !str_contains($installerSource, "'media_items' => \$createdMediaItemsTable")
    || !str_contains($installerSource, '${$createdFlag} = true;')
    || !str_contains($installerSource, '$createdSiteSettingsTable')
    || !str_contains($installerSource, 'DROP TABLE IF EXISTS site_settings')) {
    throw new RuntimeException('Media migration runner or installer integration is incomplete.');
}


$mediaManifest = cms_migration_load_manifest(dirname(__DIR__));
if (($mediaManifest[7]['version'] ?? null) !== '008_create_media_items'
    || ($mediaManifest[array_key_last($mediaManifest)]['version'] ?? null) !== '027_normalize_menu_slug_collations'
    || !str_contains($mediaManifest[array_key_last($mediaManifest)]['sql'], 'COLLATE utf8mb4_unicode_ci')
    || ($mediaManifest[count($mediaManifest) - 2]['version'] ?? null) !== '026_contact_form_email'
    || !str_contains($mediaManifest[count($mediaManifest) - 2]['sql'], 'ADD COLUMN contact_form_email VARCHAR(254) NULL')
    || ($mediaManifest[count($mediaManifest) - 3]['version'] ?? null) !== '025_site_sync_bridge'
    || ($mediaManifest[count($mediaManifest) - 4]['version'] ?? null) !== '024_default_article_category'
    || ($mediaManifest[count($mediaManifest) - 5]['version'] ?? null) !== '023_add_site_favicon'
    || ($mediaManifest[count($mediaManifest) - 6]['version'] ?? null) !== '022_add_media_content_sha256'
    || ($mediaManifest[count($mediaManifest) - 7]['version'] ?? null) !== '021_add_content_robots'
    || ($mediaManifest[count($mediaManifest) - 8]['version'] ?? null) !== '020_media_original_filenames') {
    throw new RuntimeException('Media migration 008 or primary menu migration 012 is missing from the explicit registry.');
}

$mediaColumns = [
    ['id', 'bigint unsigned', 'NO', null, 'auto_increment'],
    ['public_id', 'char(26)', 'NO', null, ''],
    ['stored_name', 'char(64)', 'NO', null, ''],
    ['original_name', 'varchar(255)', 'NO', null, ''],
    ['mime_type', 'varchar(100)', 'NO', null, ''],
    ['file_size', 'bigint unsigned', 'NO', null, ''],
    ['width', 'int unsigned', 'YES', null, ''],
    ['height', 'int unsigned', 'YES', null, ''],
    ['alt_text', 'varchar(500)', 'NO', '', ''],
    ['created_by', 'bigint unsigned', 'NO', null, ''],
    ['created_at', 'timestamp', 'NO', 'current_timestamp()', ''],
];
$validMediaColumns = array_map(
    static fn (array $column): array => [
        'COLUMN_NAME' => $column[0],
        'COLUMN_TYPE' => $column[1],
        'IS_NULLABLE' => $column[2],
        'COLUMN_DEFAULT' => $column[3],
        'EXTRA' => $column[4],
    ],
    $mediaColumns
);
$mediaTableInfo = ['ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'];
$visibilityColumn = [
    'COLUMN_NAME' => 'visibility',
    'COLUMN_TYPE' => "enum('private','public')",
    'IS_NULLABLE' => 'NO',
    'COLUMN_DEFAULT' => 'private',
    'EXTRA' => '',
];
$contentSha256Column = [
    'COLUMN_NAME' => 'content_sha256',
    'COLUMN_TYPE' => 'char(64)',
    'IS_NULLABLE' => 'YES',
    'COLUMN_DEFAULT' => null,
    'EXTRA' => '',
];
$mediaSchemaCases = [
    ['media schema before visibility upgrade', $mediaTableInfo, $validMediaColumns, 1, 1, 1, 'present'],
    ['media schema after visibility upgrade', $mediaTableInfo, array_merge($validMediaColumns, [$visibilityColumn]), 1, 1, 1, 'present'],
    ['wrong visibility default', $mediaTableInfo, array_merge($validMediaColumns, [array_merge($visibilityColumn, ['COLUMN_DEFAULT' => 'public'])]), 1, 1, 1, 'inconsistent'],
    ['media schema after content SHA-256 migration 022', $mediaTableInfo, array_merge($validMediaColumns, [$contentSha256Column]), 1, 1, 1, 'present'],
    ['wrong content SHA-256 type', $mediaTableInfo, array_merge($validMediaColumns, [array_merge($contentSha256Column, ['COLUMN_TYPE' => 'varchar(64)'])]), 1, 1, 1, 'inconsistent'],
    ['unknown extra media column', $mediaTableInfo, array_merge($validMediaColumns, [['COLUMN_NAME' => 'unexpected_column', 'COLUMN_TYPE' => 'int', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => null, 'EXTRA' => '']]), 1, 1, 1, 'inconsistent'],

    ['valid media schema', $mediaTableInfo, $validMediaColumns, 1, 1, 1, 'present'],
    ['media schema after original-name widening', $mediaTableInfo, array_replace($validMediaColumns, [array_search('original_name', array_column($validMediaColumns, 'COLUMN_NAME'), true) => array_merge($validMediaColumns[array_search('original_name', array_column($validMediaColumns, 'COLUMN_NAME'), true)], ['COLUMN_TYPE' => 'varchar(255)'])]), 1, 1, 1, 'present'],
    ['media schema after stored-name migration 020', $mediaTableInfo, array_replace($validMediaColumns, [array_search('stored_name', array_column($validMediaColumns, 'COLUMN_NAME'), true) => array_merge($validMediaColumns[array_search('stored_name', array_column($validMediaColumns, 'COLUMN_NAME'), true)], ['COLUMN_TYPE' => 'varchar(255)'])]), 1, 1, 1, 'present'],
    ['MariaDB integer display widths', $mediaTableInfo, array_replace(
        $validMediaColumns,
        [0 => array_merge($validMediaColumns[0], ['COLUMN_TYPE' => 'bigint(20) unsigned']),
         6 => array_merge($validMediaColumns[6], ['COLUMN_TYPE' => 'int(10) unsigned'])]
    ), 1, 1, 1, 'present'],
    ['missing media column', $mediaTableInfo, array_slice($validMediaColumns, 1), 1, 1, 1, 'inconsistent'],
    ['wrong media engine', ['ENGINE' => 'MyISAM', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'], $validMediaColumns, 1, 1, 1, 'inconsistent'],
    ['missing stored-name uniqueness', $mediaTableInfo, $validMediaColumns, 1, 1, 0, 'inconsistent'],
    ['missing primary key', $mediaTableInfo, $validMediaColumns, 0, 1, 1, 'inconsistent'],
];
foreach ($mediaSchemaCases as [$label, $tableInfo, $columns, $primary, $publicUnique, $storedUnique, $expected]) {
    $actual = cms_migration_media_column_state($tableInfo, $columns, $primary, $publicUnique, $storedUnique);
    if ($actual !== $expected) {
        throw new RuntimeException('Media schema validation test failed: ' . $label);
    }
}



$menuFooterBuilderIndex = [
    'INDEX_NAME' => 'site_menu_items_content_index',
    'NON_UNIQUE' => '1',
    'SEQ_IN_INDEX' => '1',
    'COLUMN_NAME' => 'content_id',
    'INDEX_TYPE' => 'BTREE',
];
$menuFooterBuilderIndexCases = [
    ['exact index', [$menuFooterBuilderIndex], 'present'],
    ['missing index', [], 'inconsistent'],
    ['duplicate metadata', [$menuFooterBuilderIndex, $menuFooterBuilderIndex], 'inconsistent'],
    ['wrong index column', [array_merge($menuFooterBuilderIndex, ['COLUMN_NAME' => 'menu_id'])], 'inconsistent'],
    ['unique index', [array_merge($menuFooterBuilderIndex, ['NON_UNIQUE' => '0'])], 'inconsistent'],
    ['wrong sequence', [array_merge($menuFooterBuilderIndex, ['SEQ_IN_INDEX' => '2'])], 'inconsistent'],
    ['wrong index type', [array_merge($menuFooterBuilderIndex, ['INDEX_TYPE' => 'HASH'])], 'inconsistent'],
];
foreach ($menuFooterBuilderIndexCases as [$label, $rows, $expected]) {
    if (cms_migration_menu_footer_builder_index_state($rows) !== $expected) {
        throw new RuntimeException('Migration 016 index test failed: ' . $label);
    }
}

$menuFooterBuilderForeignKey = [
    'CONSTRAINT_SCHEMA' => 'cms_test',
    'TABLE_NAME' => 'site_menu_items',
    'CONSTRAINT_NAME' => 'site_menu_items_content_fk',
    'COLUMN_NAME' => 'content_id',
    'REFERENCED_TABLE_SCHEMA' => 'cms_test',
    'REFERENCED_TABLE_NAME' => 'content_items',
    'REFERENCED_COLUMN_NAME' => 'id',
    'UPDATE_RULE' => 'RESTRICT',
    'DELETE_RULE' => 'SET NULL',
];
$menuFooterBuilderForeignKeyCases = [
    ['exact foreign key', [$menuFooterBuilderForeignKey], 'cms_test', 'present'],
    ['missing foreign key', [], 'cms_test', 'inconsistent'],
    ['duplicate foreign key metadata', [$menuFooterBuilderForeignKey, $menuFooterBuilderForeignKey], 'cms_test', 'inconsistent'],
    ['cross-schema target', [array_merge($menuFooterBuilderForeignKey, ['REFERENCED_TABLE_SCHEMA' => 'other_db'])], 'cms_test', 'inconsistent'],
    ['wrong source column', [array_merge($menuFooterBuilderForeignKey, ['COLUMN_NAME' => 'menu_id'])], 'cms_test', 'inconsistent'],
    ['wrong target column', [array_merge($menuFooterBuilderForeignKey, ['REFERENCED_COLUMN_NAME' => 'public_id'])], 'cms_test', 'inconsistent'],
    ['wrong update action', [array_merge($menuFooterBuilderForeignKey, ['UPDATE_RULE' => 'CASCADE'])], 'cms_test', 'inconsistent'],
    ['wrong delete action', [array_merge($menuFooterBuilderForeignKey, ['DELETE_RULE' => 'RESTRICT'])], 'cms_test', 'inconsistent'],
    ['empty database schema', [$menuFooterBuilderForeignKey], '', 'inconsistent'],
];
foreach ($menuFooterBuilderForeignKeyCases as [$label, $rows, $schema, $expected]) {
    if (cms_migration_menu_footer_builder_foreign_key_state($rows, $schema) !== $expected) {
        throw new RuntimeException('Migration 016 foreign-key test failed: ' . $label);
    }
}

$homepagePageColumn = [
    'COLUMN_TYPE' => 'bigint unsigned',
    'IS_NULLABLE' => 'YES',
    'COLUMN_DEFAULT' => null,
    'EXTRA' => '',
];
$homepagePageColumnCases = [
    ['exact nullable unsigned bigint', $homepagePageColumn, 'present'],
    ['MariaDB unsigned bigint display width', array_merge($homepagePageColumn, ['COLUMN_TYPE' => 'bigint(20) unsigned']), 'present'],
    ['missing column', null, 'missing'],
    ['signed bigint', array_merge($homepagePageColumn, ['COLUMN_TYPE' => 'bigint']), 'inconsistent'],
    ['not nullable', array_merge($homepagePageColumn, ['IS_NULLABLE' => 'NO']), 'inconsistent'],
    ['non-null default', array_merge($homepagePageColumn, ['COLUMN_DEFAULT' => '0']), 'inconsistent'],
    ['unexpected auto increment', array_merge($homepagePageColumn, ['EXTRA' => 'auto_increment']), 'inconsistent'],
];
foreach ($homepagePageColumnCases as [$label, $row, $expected]) {
    if (cms_migration_homepage_page_column_state($row) !== $expected) {
        throw new RuntimeException('Migration 017 column test failed: ' . $label);
    }
}
$homepagePageIndex = [
    'INDEX_NAME' => 'site_settings_homepage_page_index',
    'NON_UNIQUE' => '1',
    'SEQ_IN_INDEX' => '1',
    'COLUMN_NAME' => 'homepage_page_id',
    'INDEX_TYPE' => 'BTREE',
];
$homepagePageIndexCases = [
    ['exact index', [$homepagePageIndex], 'present'],
    ['missing index', [], 'inconsistent'],
    ['duplicate metadata', [$homepagePageIndex, $homepagePageIndex], 'inconsistent'],
    ['unique index', [array_merge($homepagePageIndex, ['NON_UNIQUE' => '0'])], 'inconsistent'],
    ['wrong indexed column', [array_merge($homepagePageIndex, ['COLUMN_NAME' => 'blog_homepage_page_id'])], 'inconsistent'],
    ['wrong index type', [array_merge($homepagePageIndex, ['INDEX_TYPE' => 'HASH'])], 'inconsistent'],
];
foreach ($homepagePageIndexCases as [$label, $rows, $expected]) {
    if (cms_migration_homepage_page_index_state($rows, 'site_settings_homepage_page_index', 'homepage_page_id') !== $expected) {
        throw new RuntimeException('Migration 017 index test failed: ' . $label);
    }
}
$homepagePageForeignKey = [
    'CONSTRAINT_SCHEMA' => 'cms_test',
    'TABLE_NAME' => 'site_settings',
    'CONSTRAINT_NAME' => 'site_settings_homepage_page_fk',
    'COLUMN_NAME' => 'homepage_page_id',
    'REFERENCED_TABLE_SCHEMA' => 'cms_test',
    'REFERENCED_TABLE_NAME' => 'content_items',
    'REFERENCED_COLUMN_NAME' => 'id',
    'UPDATE_RULE' => 'RESTRICT',
    'DELETE_RULE' => 'SET NULL',
];
$homepagePageForeignKeyCases = [
    ['exact foreign key', [$homepagePageForeignKey], 'cms_test', 'present'],
    ['missing foreign key', [], 'cms_test', 'inconsistent'],
    ['duplicate metadata', [$homepagePageForeignKey, $homepagePageForeignKey], 'cms_test', 'inconsistent'],
    ['cross-schema reference', [array_merge($homepagePageForeignKey, ['REFERENCED_TABLE_SCHEMA' => 'other_db'])], 'cms_test', 'inconsistent'],
    ['wrong delete action', [array_merge($homepagePageForeignKey, ['DELETE_RULE' => 'CASCADE'])], 'cms_test', 'inconsistent'],
    ['wrong update action', [array_merge($homepagePageForeignKey, ['UPDATE_RULE' => 'CASCADE'])], 'cms_test', 'inconsistent'],
];
foreach ($homepagePageForeignKeyCases as [$label, $rows, $schema, $expected]) {
    if (cms_migration_homepage_page_foreign_key_state($rows, $schema, 'site_settings_homepage_page_fk', 'homepage_page_id') !== $expected) {
        throw new RuntimeException('Migration 017 foreign-key test failed: ' . $label);
    }
}

if (!str_contains($runnerSource, 'cms_migration_category_table_state($pdo, $table, $schema)')
    || !str_contains($runnerSource, "\$tableState === 'missing'")
    || !str_contains($runnerSource, 'Migration 018 does not contain its two reviewed CREATE TABLE statements.')
    || !str_contains($runnerSource, 'Migration 018 table ')) {
    throw new RuntimeException('Migration 018 runner must validate existing category tables and create only a missing table.');
}

$homepageOverallCases = [
    ['both homepage ALTERs missing', 'missing', 'missing', 'missing'],
    ['both homepage ALTERs complete', 'present', 'present', 'present'],
    ['first homepage ALTER only', 'present', 'missing', 'partial'],
    ['second homepage ALTER only', 'missing', 'present', 'partial'],
    ['malformed homepage component', 'inconsistent', 'missing', 'inconsistent'],
    ['unknown homepage component', 'unknown', 'present', 'inconsistent'],
];
foreach ($homepageOverallCases as [$label, $homepage, $blog, $expected]) {
    if (cms_migration_homepage_pages_overall_state($homepage, $blog) !== $expected) {
        throw new RuntimeException('Migration 017 recorded-schema state test failed: ' . $label);
    }
}
$categoryOverallCases = [
    ['both category tables missing', 'missing', 'missing', 'missing'],
    ['both category tables complete', 'present', 'present', 'present'],
    ['mapping table not yet created', 'present', 'missing', 'partial'],
    ['category table not yet created', 'missing', 'present', 'partial'],
    ['inconsistent category table', 'inconsistent', 'missing', 'inconsistent'],
    ['unknown category table state', 'unknown', 'present', 'inconsistent'],
];
foreach ($categoryOverallCases as [$label, $categories, $mapping, $expected]) {
    if (cms_migration_category_schema_overall_state($categories, $mapping) !== $expected) {
        throw new RuntimeException('Migration 018 recorded-schema state test failed: ' . $label);
    }
}

$categoryColumnCases = [
    ['category id', ['COLUMN_TYPE' => 'bigint unsigned', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => null, 'EXTRA' => 'auto_increment', 'ORDINAL_POSITION' => 1], 'content_categories', 'id', 'present'],
    ['MariaDB bigint display width', ['COLUMN_TYPE' => 'bigint(20) unsigned', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => null, 'EXTRA' => 'auto_increment', 'ORDINAL_POSITION' => 1], 'content_categories', 'id', 'present'],
    ['category name', ['COLUMN_TYPE' => 'varchar(190)', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => null, 'EXTRA' => '', 'ORDINAL_POSITION' => 2], 'content_categories', 'name', 'present'],
    ['category description nullable', ['COLUMN_TYPE' => 'text', 'IS_NULLABLE' => 'YES', 'COLUMN_DEFAULT' => null, 'EXTRA' => '', 'ORDINAL_POSITION' => 4], 'content_categories', 'description', 'present'],
    ['category creation timestamp', ['COLUMN_TYPE' => 'timestamp', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => 'CURRENT_TIMESTAMP()', 'EXTRA' => '', 'ORDINAL_POSITION' => 5], 'content_categories', 'created_at', 'present'],
    ['category update timestamp', ['COLUMN_TYPE' => 'timestamp', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => 'current_timestamp', 'EXTRA' => 'on update current_timestamp()', 'ORDINAL_POSITION' => 6], 'content_categories', 'updated_at', 'present'],
    ['mapping content id', ['COLUMN_TYPE' => 'bigint unsigned', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => null, 'EXTRA' => '', 'ORDINAL_POSITION' => 1], 'content_item_categories', 'content_item_id', 'present'],
    ['missing category column', null, 'content_categories', 'name', 'missing'],
    ['wrong category type', ['COLUMN_TYPE' => 'varchar(255)', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => null, 'EXTRA' => '', 'ORDINAL_POSITION' => 2], 'content_categories', 'name', 'inconsistent'],
    ['wrong nullability', ['COLUMN_TYPE' => 'text', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => null, 'EXTRA' => '', 'ORDINAL_POSITION' => 4], 'content_categories', 'description', 'inconsistent'],
    ['wrong ordinal', ['COLUMN_TYPE' => 'varchar(190)', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => null, 'EXTRA' => '', 'ORDINAL_POSITION' => 3], 'content_categories', 'name', 'inconsistent'],
    ['unexpected default', ['COLUMN_TYPE' => 'varchar(190)', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => 'x', 'EXTRA' => '', 'ORDINAL_POSITION' => 2], 'content_categories', 'name', 'inconsistent'],
];
foreach ($categoryColumnCases as [$label, $row, $table, $column, $expected]) {
    if (cms_migration_category_column_state($row, $table, $column) !== $expected) {
        throw new RuntimeException('Migration 018 column test failed: ' . $label);
    }
}
$categoryIndex = [
    'INDEX_NAME' => 'content_item_categories_category_index',
    'NON_UNIQUE' => '1',
    'SEQ_IN_INDEX' => '1',
    'COLUMN_NAME' => 'category_id',
    'INDEX_TYPE' => 'BTREE',
];
$categoryIndexSecond = array_merge($categoryIndex, ['SEQ_IN_INDEX' => '2', 'COLUMN_NAME' => 'content_item_id']);
$categoryIndexCases = [
    ['ordered composite index', [$categoryIndex, $categoryIndexSecond], ['category_id', 'content_item_id'], false, 'present'],
    ['missing index', [], ['category_id', 'content_item_id'], false, 'inconsistent'],
    ['wrong order', [array_merge($categoryIndex, ['COLUMN_NAME' => 'content_item_id']), array_merge($categoryIndexSecond, ['COLUMN_NAME' => 'category_id'])], ['category_id', 'content_item_id'], false, 'inconsistent'],
    ['wrong uniqueness', [array_merge($categoryIndex, ['NON_UNIQUE' => '0']), $categoryIndexSecond], ['category_id', 'content_item_id'], false, 'inconsistent'],
    ['wrong type', [array_merge($categoryIndex, ['INDEX_TYPE' => 'HASH']), $categoryIndexSecond], ['category_id', 'content_item_id'], false, 'inconsistent'],
    ['unexpected extra column', [$categoryIndex, $categoryIndexSecond, array_merge($categoryIndex, ['SEQ_IN_INDEX' => '3', 'COLUMN_NAME' => 'extra'])], ['category_id', 'content_item_id'], false, 'inconsistent'],
];
foreach ($categoryIndexCases as [$label, $rows, $columns, $unique, $expected]) {
    if (cms_migration_category_index_state($rows, 'content_item_categories_category_index', $columns, $unique) !== $expected) {
        throw new RuntimeException('Migration 018 index test failed: ' . $label);
    }
}
$categoryForeignKey = [
    'CONSTRAINT_SCHEMA' => 'cms_test',
    'TABLE_NAME' => 'content_item_categories',
    'CONSTRAINT_NAME' => 'content_item_categories_category_fk',
    'COLUMN_NAME' => 'category_id',
    'REFERENCED_TABLE_SCHEMA' => 'cms_test',
    'REFERENCED_TABLE_NAME' => 'content_categories',
    'REFERENCED_COLUMN_NAME' => 'id',
    'UPDATE_RULE' => 'RESTRICT',
    'DELETE_RULE' => 'CASCADE',
];
$categoryForeignKeyCases = [
    ['exact relationship', [$categoryForeignKey], 'cms_test', 'present'],
    ['missing relationship', [], 'cms_test', 'inconsistent'],
    ['duplicate metadata', [$categoryForeignKey, $categoryForeignKey], 'cms_test', 'inconsistent'],
    ['cross-schema target', [array_merge($categoryForeignKey, ['REFERENCED_TABLE_SCHEMA' => 'other_db'])], 'cms_test', 'inconsistent'],
    ['wrong target table', [array_merge($categoryForeignKey, ['REFERENCED_TABLE_NAME' => 'content_items'])], 'cms_test', 'inconsistent'],
    ['wrong source column', [array_merge($categoryForeignKey, ['COLUMN_NAME' => 'content_item_id'])], 'cms_test', 'inconsistent'],
    ['wrong delete action', [array_merge($categoryForeignKey, ['DELETE_RULE' => 'SET NULL'])], 'cms_test', 'inconsistent'],
    ['wrong update action', [array_merge($categoryForeignKey, ['UPDATE_RULE' => 'CASCADE'])], 'cms_test', 'inconsistent'],
    ['empty schema', [$categoryForeignKey], '', 'inconsistent'],
];
foreach ($categoryForeignKeyCases as [$label, $rows, $schema, $expected]) {
    if (cms_migration_category_foreign_key_state($rows, $schema, 'content_item_categories_category_fk', 'category_id', 'content_categories') !== $expected) {
        throw new RuntimeException('Migration 018 foreign-key test failed: ' . $label);
    }
}

$navigationAppearanceStateCases = [
    ['both tables missing', 'missing', 'missing', 'missing'],
    ['both tables complete', 'present', 'present', 'present'],
    ['menu ALTER committed first', 'present', 'missing', 'partial'],
    ['settings ALTER committed first', 'missing', 'present', 'partial'],
    ['partially altered table', 'inconsistent', 'missing', 'inconsistent'],
    ['invalid component state', 'unknown', 'present', 'inconsistent'],
];
foreach ($navigationAppearanceStateCases as [$label, $menusState, $settingsState, $expected]) {
    if (cms_migration_navigation_appearance_overall_state($menusState, $settingsState) !== $expected) {
        throw new RuntimeException('Migration 019 partial recovery test failed: ' . $label);
    }
}
if (!str_contains($runnerSource, '$applyNavigationAppearanceMigration')
    || !str_contains($runnerSource, "['missing', 'partial']")
    || !str_contains($runnerSource, 'cms_migration_navigation_appearance_table_state($pdo, $table)')) {
    throw new RuntimeException('Migration 019 runner must resume only the missing table ALTER.');
}

$navigationIndex = [
    'INDEX_NAME' => 'site_settings_footer_menu_slug_index',
    'NON_UNIQUE' => '1',
    'SEQ_IN_INDEX' => '1',
    'COLUMN_NAME' => 'footer_menu_slug',
    'INDEX_TYPE' => 'BTREE',
];
$navigationIndexCases = [
    ['exact footer menu index', [$navigationIndex], 'present'],
    ['missing footer menu index', [], 'inconsistent'],
    ['duplicate index metadata', [$navigationIndex, $navigationIndex], 'inconsistent'],
    ['wrong index column', [array_merge($navigationIndex, ['COLUMN_NAME' => 'footer_template_key'])], 'inconsistent'],
    ['unique index instead of non-unique', [array_merge($navigationIndex, ['NON_UNIQUE' => '0'])], 'inconsistent'],
    ['wrong index sequence', [array_merge($navigationIndex, ['SEQ_IN_INDEX' => '2'])], 'inconsistent'],
    ['wrong index type', [array_merge($navigationIndex, ['INDEX_TYPE' => 'HASH'])], 'inconsistent'],
];
foreach ($navigationIndexCases as [$label, $rows, $expected]) {
    $actual = cms_migration_navigation_appearance_index_state($rows);
    if ($actual !== $expected) {
        throw new RuntimeException('Navigation appearance index test failed: ' . $label);
    }
}

$navigationForeignKey = [
    'CONSTRAINT_SCHEMA' => 'cms_test',
    'TABLE_NAME' => 'site_settings',
    'CONSTRAINT_NAME' => 'site_settings_footer_menu_fk',
    'COLUMN_NAME' => 'footer_menu_slug',
    'REFERENCED_TABLE_SCHEMA' => 'cms_test',
    'REFERENCED_TABLE_NAME' => 'site_menus',
    'REFERENCED_COLUMN_NAME' => 'slug',
    'UPDATE_RULE' => 'CASCADE',
    'DELETE_RULE' => 'SET NULL',
];
$navigationForeignKeyCases = [
    ['exact footer menu foreign key', [$navigationForeignKey], 'present'],
    ['missing foreign key', [], 'inconsistent'],
    ['duplicate foreign key metadata', [$navigationForeignKey, $navigationForeignKey], 'inconsistent'],
    ['wrong update action', [array_merge($navigationForeignKey, ['UPDATE_RULE' => 'RESTRICT'])], 'inconsistent'],
    ['wrong delete action', [array_merge($navigationForeignKey, ['DELETE_RULE' => 'CASCADE'])], 'inconsistent'],
    ['wrong referenced column', [array_merge($navigationForeignKey, ['REFERENCED_COLUMN_NAME' => 'id'])], 'inconsistent'],
    ['cross-schema reference', [array_merge($navigationForeignKey, ['REFERENCED_TABLE_SCHEMA' => 'other_schema'])], 'inconsistent'],
];
foreach ($navigationForeignKeyCases as [$label, $rows, $expected]) {
    $actual = cms_migration_navigation_appearance_foreign_key_state($rows);
    if ($actual !== $expected) {
        throw new RuntimeException('Navigation appearance foreign key test failed: ' . $label);
    }
}


$mediaConstraintCases = [
    ['complete media constraints', 1, 1, 'present'],
    ['missing creation-time index', 0, 1, 'inconsistent'],
    ['missing author foreign key', 1, 0, 'inconsistent'],
    ['duplicate matching constraints', 2, 1, 'inconsistent'],
];
foreach ($mediaConstraintCases as [$label, $createdAtIndex, $authorForeignKey, $expected]) {
    $actual = cms_migration_media_constraints_state($createdAtIndex, $authorForeignKey);
    if ($actual !== $expected) {
        throw new RuntimeException('Media constraint validation test failed: ' . $label);
    }
}


if (!cms_migration_default_matches('NULL', null)
    || !cms_migration_default_matches(null, null)
    || cms_migration_default_matches('0', null)) {
    throw new RuntimeException('MariaDB SQL NULL default compatibility test failed.');
}

echo 'Migration plan tests passed (' . (count($validCases) + count($invalidCases) + count($columnStateCases) + count($profileNameCases) + count($mediaFilenameColumnCases) + count($optionalColumnCases) + count($contentSchemaCases) + count($mediaSchemaCases) + count($mediaConstraintCases) + count($navigationForeignKeyCases) + count($navigationIndexCases) + count($menuFooterBuilderIndexCases) + count($menuFooterBuilderForeignKeyCases) + count($homepagePageColumnCases) + count($homepagePageIndexCases) + count($homepagePageForeignKeyCases) + count($categoryColumnCases) + count($categoryIndexCases) + count($categoryForeignKeyCases)) . " cases).\n";
