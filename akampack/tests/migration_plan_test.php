<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/migration_plan.php';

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
    ['valid schema', $contentTableInfo, $validContentColumns, 1, 1, 'present'],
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

echo 'Migration plan tests passed (' . (count($validCases) + count($invalidCases) + count($columnStateCases) + count($contentSchemaCases)) . " cases).\n";
