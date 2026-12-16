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

echo 'Migration plan tests passed (' . (count($validCases) + count($invalidCases) + count($columnStateCases)) . " cases).\n";
