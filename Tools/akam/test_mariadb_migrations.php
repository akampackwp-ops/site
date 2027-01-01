<?php
declare(strict_types=1);

/** Real MariaDB integration tests for schema migrations, multilingual runtime flow and recovery guards. */
$root = dirname(__DIR__, 2);
$project = $root . DIRECTORY_SEPARATOR . 'akampack';
$configPath = $project . DIRECTORY_SEPARATOR . 'config.php';
if (file_exists($configPath) || is_link($configPath)) {
    throw new RuntimeException('Refusing to overwrite an existing AkamPack config.php.');
}

$host = getenv('MARIADB_HOST') ?: '127.0.0.1';
$name = getenv('MARIADB_DATABASE') ?: 'kaveh_migration_test';
$user = getenv('MARIADB_USER') ?: 'root';
$password = getenv('MARIADB_PASSWORD') ?: 'root';
$private = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-mariadb-migration-' . bin2hex(random_bytes(8));
if (!defined('CMS_PRIVATE_PATH')) define('CMS_PRIVATE_PATH', $private);
if (!defined('CMS_BASE_PATH')) define('CMS_BASE_PATH', '');
if (!defined('CMS_JSON_PATH')) define('CMS_JSON_PATH', $private . DIRECTORY_SEPARATOR . 'json');
if (!defined('CMS_SITE_ID')) define('CMS_SITE_ID', '123e4567-e89b-42d3-a456-426614174000');
if (!defined('CMS_GITHUB_TEST_TRANSPORT')) define('CMS_GITHUB_TEST_TRANSPORT', true);
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('MariaDB migration integration failed: ' . $message);
};
$uuid = static function (): string {
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
};
$removeTree = static function (string $path) use (&$removeTree): void {
    if (is_link($path)) {
        @unlink($path);
        return;
    }
    if (is_dir($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $removeTree($path . DIRECTORY_SEPARATOR . $entry);
        }
        @rmdir($path);
        return;
    }
    if (file_exists($path)) @unlink($path);
};
$runMigration = static function (array $arguments = []) use ($project, $private): array {
    $stdoutPath = $private . DIRECTORY_SEPARATOR . 'migration-stdout-' . bin2hex(random_bytes(4)) . '.log';
    $stderrPath = $private . DIRECTORY_SEPARATOR . 'migration-stderr-' . bin2hex(random_bytes(4)) . '.log';
    $prepend = $private . DIRECTORY_SEPARATOR . 'skip-module-boot.php';
    $command = [
        PHP_BINARY,
        '-d',
        'auto_prepend_file=' . $prepend,
        $project . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'migrate.php',
        ...$arguments,
    ];
    $pipes = [];
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['file', $stdoutPath, 'w'],
        2 => ['file', $stderrPath, 'w'],
    ], $pipes, $project);
    if (!is_resource($process)) throw new RuntimeException('Could not start the migration runner process.');
    fclose($pipes[0]);
    $exitCode = proc_close($process);
    $stdout = is_file($stdoutPath) ? (string) file_get_contents($stdoutPath) : '';
    $stderr = is_file($stderrPath) ? (string) file_get_contents($stderrPath) : '';
    @unlink($stdoutPath);
    @unlink($stderrPath);
    return [$exitCode, $stdout, $stderr];
};

if (!extension_loaded('pdo_mysql')) {
    throw new RuntimeException('pdo_mysql is required for MariaDB integration tests.');
}
if ((!is_dir($private) && !mkdir($private, 0700, true))
    || (!is_dir($private . DIRECTORY_SEPARATOR . 'json') && !mkdir($private . DIRECTORY_SEPARATOR . 'json', 0700))
    || (!is_dir($private . DIRECTORY_SEPARATOR . 'security') && !mkdir($private . DIRECTORY_SEPARATOR . 'security', 0700))) {
    throw new RuntimeException('Could not create private migration test storage.');
}

$restoreMultilingualArtifacts = null;

try {
    $siteId = $uuid();
    $installationId = $uuid();
    $config = [
        'site_name' => 'Kaveh Migration Integration',
        'site_id' => $siteId,
        'installation_id' => $installationId,
        'brand_reference_folder' => 'akampack/docs-brand',
        'site_origin' => '',
        'base_path' => '',
        'private_path' => $private,
        'db' => [
            'host' => $host,
            'name' => $name,
            'user' => $user,
            'password' => $password,
        ],
    ];
    $configSource = "<?php\ndeclare(strict_types=1);\nreturn " . var_export($config, true) . ";\n";
    if (file_put_contents($configPath, $configSource, LOCK_EX) === false) {
        throw new RuntimeException('Could not create temporary migration test configuration.');
    }
    chmod($configPath, 0600);
    $installedLock = "site_id={$siteId}\ninstallation_id={$installationId}\ninstalled_at=2026-01-01T00:00:00Z\n";
    if (file_put_contents($private . DIRECTORY_SEPARATOR . 'installed.lock', $installedLock, LOCK_EX) === false) {
        throw new RuntimeException('Could not create the temporary installation identity marker.');
    }
    chmod($private . DIRECTORY_SEPARATOR . 'installed.lock', 0600);
    $prepend = "<?php\ndeclare(strict_types=1);\ndefine('CMS_SKIP_MODULE_BOOT', true);\n";
    if (file_put_contents($private . DIRECTORY_SEPARATOR . 'skip-module-boot.php', $prepend, LOCK_EX) === false) {
        throw new RuntimeException('Could not create CLI module-boot isolation shim.');
    }

    $pdo = new PDO(
        sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $name),
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdo->exec(
        'CREATE TABLE schema_migrations (
            version VARCHAR(100) NOT NULL PRIMARY KEY,
            checksum CHAR(64) NOT NULL,
            applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );

    require_once $project . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'migration_plan.php';
    $manifest = cms_migration_load_manifest($project);
    $recordBaseMigration = $pdo->prepare(
        'INSERT INTO schema_migrations (version, checksum) VALUES (:version, :checksum)'
    );
    foreach (array_slice($manifest, 0, 5) as $baseMigration) {
        $pdo->exec($baseMigration['sql']);
        $recordBaseMigration->execute([
            'version' => $baseMigration['version'],
            'checksum' => $baseMigration['checksum'],
        ]);
    }

    [$planExit, $planOut, $planErr] = $runMigration();
    $assert($planExit === 0, 'read-only upgrade plan succeeds against the installed 001-005 base schema: ' . $planErr);
    $assert(str_contains($planOut, 'Applied migrations: 5')
        && str_contains($planOut, 'Pending migrations: 22'),
        'upgrade plan distinguishes the five installer-owned migrations from 21 supported upgrades');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 5,
        'read-only upgrade plan does not change the five existing history rows');

    [$applyExit, $applyOut, $applyErr] = $runMigration(['--apply']);
    $applyDiagnostic = '';
    if ($applyExit !== 0) {
        $diagnostic = [
            'category_state' => cms_migration_category_schema_state($pdo),
            'default_article_category_state' => cms_migration_default_article_category_schema_state($pdo),
            'column' => $pdo->query("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings' AND COLUMN_NAME = 'default_article_category_id'")->fetchAll(PDO::FETCH_ASSOC),
            'index' => $pdo->query("SELECT NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings' AND INDEX_NAME = 'site_settings_default_article_category_index' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC),
            'foreign' => $pdo->query("SELECT k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME = 'site_settings' AND k.CONSTRAINT_NAME = 'site_settings_default_article_category_fk'")->fetchAll(PDO::FETCH_ASSOC),
        ];
        $applyDiagnostic = ' Schema diagnostics: ' . json_encode($diagnostic, JSON_UNESCAPED_SLASHES);
    }
    $assert($applyExit === 0, 'all 27 migrations apply on MariaDB: ' . $applyErr . $applyDiagnostic);
    $assert(str_contains($applyOut, 'Migration run completed.'), 'runner confirms successful schema application');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 27,
        'all 27 migrations are recorded exactly once');
    $assert(cms_migration_settings_schema_state($pdo) === 'present',
        'the complete site_settings schema guard recognizes all nine later columns, including migration 026 contact_form_email');
    $assert(cms_migration_menu_slug_collation_schema_state($pdo) === 'present',
        'migration 027 aligns the menu slug parent and both settings references to utf8mb4_unicode_ci');

    // Reproduce the online MySQL 8 dump mismatch with a MariaDB-supported
    // alternate utf8mb4 collation and missing FKs. Run the real migration
    // runner with 027 pending: older 012/019 preflight must defer to 027.
    $pdo->exec('ALTER TABLE site_settings DROP FOREIGN KEY site_settings_primary_menu_fk, DROP FOREIGN KEY site_settings_footer_menu_fk');
    $pdo->exec('ALTER TABLE site_menus MODIFY slug VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL');
    $pdo->exec('ALTER TABLE site_settings MODIFY primary_menu_slug VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL, MODIFY footer_menu_slug VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL');
    $pdo->exec("DELETE FROM schema_migrations WHERE version = '027_normalize_menu_slug_collations'");
    $assert(cms_migration_menu_slug_collation_schema_state($pdo) === 'needs_repair',
        'schema guard detects same-family collation mismatch and missing menu foreign keys');
    [$menuRepairExit, $menuRepairOut, $menuRepairErr] = $runMigration(['--apply']);
    $assert($menuRepairExit === 0,
        'migration runner defers the recorded 012/019 menu-FK preflight to pending migration 027: ' . $menuRepairErr);
    $assert(cms_migration_menu_slug_collation_schema_state($pdo) === 'present',
        'migration 027 restores both menu foreign keys and canonical collations through the runner');
    $assert((int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '027_normalize_menu_slug_collations'")->fetchColumn() === 1,
        'migration runner records 027 exactly once after the guarded menu repair');


    $history = $pdo->query('SELECT version, checksum FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_ASSOC);
    $assert(count($manifest) === 27 && count($history) === 27, 'code manifest and MariaDB history have matching lengths');
    foreach ($manifest as $index => $migration) {
        $assert(($history[$index]['version'] ?? null) === $migration['version']
            && hash_equals($migration['checksum'], (string) ($history[$index]['checksum'] ?? '')),
            'database checksum matches source migration ' . $migration['version']);
    }

    $columnExists = static function (string $table, string $column) use ($pdo): bool {
        $query = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
        );
        $query->execute(['table_name' => $table, 'column_name' => $column]);
        return (int) $query->fetchColumn() === 1;
    };
    $columnMatches = static function (string $table, string $column, string $type, string $nullable) use ($pdo): bool {
        $query = $pdo->prepare(
            'SELECT COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
        );
        $query->execute(['table_name' => $table, 'column_name' => $column]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row)
            && strtolower((string) $row['COLUMN_TYPE']) === strtolower($type)
            && $row['IS_NULLABLE'] === $nullable;
    };
    $indexMatches = static function (string $table, string $index, array $columns, bool $unique) use ($pdo): bool {
        $query = $pdo->prepare(
            'SELECT NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND INDEX_NAME = :index_name
             ORDER BY SEQ_IN_INDEX'
        );
        $query->execute(['table_name' => $table, 'index_name' => $index]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== count($columns)) return false;
        foreach ($columns as $position => $column) {
            if ((int) ($rows[$position]['SEQ_IN_INDEX'] ?? 0) !== $position + 1
                || ($rows[$position]['COLUMN_NAME'] ?? null) !== $column
                || (int) ($rows[$position]['NON_UNIQUE'] ?? -1) !== ($unique ? 0 : 1)) {
                return false;
            }
        }
        return true;
    };
    $foreignKeyMatches = static function (
        string $table,
        string $constraint,
        string $column,
        string $referencedTable,
        string $referencedColumn,
        string $updateRule,
        string $deleteRule
    ) use ($pdo): bool {
        $query = $pdo->prepare(
            'SELECT k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                    r.UPDATE_RULE, r.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
              AND r.TABLE_NAME = k.TABLE_NAME
              AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             WHERE k.CONSTRAINT_SCHEMA = DATABASE()
               AND k.TABLE_NAME = :table_name AND k.CONSTRAINT_NAME = :constraint_name'
        );
        $query->execute(['table_name' => $table, 'constraint_name' => $constraint]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row)
            && $row['COLUMN_NAME'] === $column
            && $row['REFERENCED_TABLE_NAME'] === $referencedTable
            && $row['REFERENCED_COLUMN_NAME'] === $referencedColumn
            && strtoupper((string) $row['UPDATE_RULE']) === $updateRule
            && strtoupper((string) $row['DELETE_RULE']) === $deleteRule;
    };

    // Migrations 016-019: verify every new navigation, footer, homepage and category column.
    $expectedColumns = [
        ['site_menu_items', 'link_type', "enum('static','dynamic')", 'NO'],
        ['site_menu_items', 'content_id', 'bigint(20) unsigned', 'YES'],
        ['site_menus', 'custom_html', 'mediumtext', 'YES'],
        ['site_settings', 'footer_html', 'mediumtext', 'YES'],
        ['site_settings', 'homepage_page_id', 'bigint(20) unsigned', 'YES'],
        ['site_settings', 'blog_homepage_page_id', 'bigint(20) unsigned', 'YES'],
        ['site_menus', 'template_key', 'varchar(24)', 'NO'],
        ['site_menus', 'overlay_enabled', 'tinyint(1)', 'NO'],
        ['site_menus', 'sticky_enabled', 'tinyint(1)', 'NO'],
        ['site_settings', 'footer_template_key', 'varchar(24)', 'NO'],
        ['site_settings', 'footer_menu_slug', 'varchar(64)', 'YES'],
    ];
    foreach ($expectedColumns as [$table, $column, $type, $nullable]) {
        $assert($columnMatches($table, $column, $type, $nullable),
            'migrations 016-019 create ' . $table . '.' . $column . ' with the expected type and nullability');
    }

    // Migrations 016-019: exact index columns, order and uniqueness.
    $expectedIndexes = [
        ['site_menu_items', 'site_menu_items_content_index', ['content_id'], false],
        ['site_settings', 'site_settings_homepage_page_index', ['homepage_page_id'], false],
        ['site_settings', 'site_settings_blog_homepage_page_index', ['blog_homepage_page_id'], false],
        ['content_categories', 'content_categories_slug_unique', ['slug'], true],
        ['content_categories', 'content_categories_name_index', ['name'], false],
        ['content_item_categories', 'PRIMARY', ['content_item_id', 'category_id'], true],
        ['content_item_categories', 'content_item_categories_category_index', ['category_id', 'content_item_id'], false],
        ['site_settings', 'site_settings_footer_menu_slug_index', ['footer_menu_slug'], false],
    ];
    foreach ($expectedIndexes as [$table, $index, $columns, $unique]) {
        $assert($indexMatches($table, $index, $columns, $unique),
            'migrations 016-019 create exact index ' . $table . '.' . $index);
    }

    // Migrations 016-019: verify FK targets and ON UPDATE / ON DELETE behavior.
    $expectedForeignKeys = [
        ['site_menu_items', 'site_menu_items_content_fk', 'content_id', 'content_items', 'id', 'RESTRICT', 'SET NULL'],
        ['site_settings', 'site_settings_homepage_page_fk', 'homepage_page_id', 'content_items', 'id', 'RESTRICT', 'SET NULL'],
        ['site_settings', 'site_settings_blog_homepage_page_fk', 'blog_homepage_page_id', 'content_items', 'id', 'RESTRICT', 'SET NULL'],
        ['content_item_categories', 'content_item_categories_content_fk', 'content_item_id', 'content_items', 'id', 'RESTRICT', 'CASCADE'],
        ['content_item_categories', 'content_item_categories_category_fk', 'category_id', 'content_categories', 'id', 'RESTRICT', 'CASCADE'],
        ['site_settings', 'site_settings_footer_menu_fk', 'footer_menu_slug', 'site_menus', 'slug', 'CASCADE', 'SET NULL'],
    ];
    foreach ($expectedForeignKeys as [$table, $constraint, $column, $referencedTable, $referencedColumn, $updateRule, $deleteRule]) {
        $assert($foreignKeyMatches($table, $constraint, $column, $referencedTable, $referencedColumn, $updateRule, $deleteRule),
            'migrations 016-019 create exact foreign key ' . $table . '.' . $constraint);
    }

    $assert($columnExists('site_menus', 'overlay_enabled'), 'migration 019 adds the navigation overlay setting');
    $assert($columnExists('site_settings', 'footer_menu_slug'), 'migration 019 adds the footer menu setting');
    $storedName = $pdo->query(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items' AND COLUMN_NAME = 'stored_name'"
    )->fetchColumn();
    $assert(strtolower((string) $storedName) === 'varchar(255)', 'migration 020 expands media stored_name to 255 characters');
    $contentRobots = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_items' AND COLUMN_NAME = 'robots'"
    )->fetch(PDO::FETCH_ASSOC);
    $assert(is_array($contentRobots) && strtolower((string) $contentRobots['COLUMN_TYPE']) === 'varchar(30)'
        && $contentRobots['IS_NULLABLE'] === 'YES'
        && ($contentRobots['COLUMN_DEFAULT'] === null || strtoupper((string) $contentRobots['COLUMN_DEFAULT']) === 'NULL'),
        'migration 021 adds a nullable per-content robots override');

    require_once $project . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'multilingual' . DIRECTORY_SEPARATOR . 'translation_service.php';
    cms_multilingual_ensure_translation_notices_table($pdo);
    $batchColumns = $pdo->query("SHOW COLUMNS FROM mod_multilingual_translation_order_batches")->fetchAll(PDO::FETCH_COLUMN);
    $assert(in_array('notice_paths_json', $batchColumns, true)
        && in_array('body_hash', $batchColumns, true)
        && in_array('status', $batchColumns, true),
        'translation aggregate batch outbox stores immutable body snapshots and their notice membership');
    $noticeIndexes = $pdo->query("SHOW INDEX FROM mod_multilingual_translation_notices")->fetchAll(PDO::FETCH_ASSOC);
    $hasRevisionUnique = false;
    $hasLegacyUnique = false;
    foreach ($noticeIndexes as $noticeIndex) {
        if (($noticeIndex['Key_name'] ?? '') === 'mod_multilingual_translation_notices_source_revision_unique') $hasRevisionUnique = true;
        if (($noticeIndex['Key_name'] ?? '') === 'mod_multilingual_translation_notices_source_locale_unique') $hasLegacyUnique = true;
    }
    $revisionSourceId = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
    $revisionOne = str_repeat('a', 64);
    $revisionTwo = str_repeat('b', 64);
    $insertNoticeRevision = $pdo->prepare(
        "INSERT INTO mod_multilingual_translation_notices
         (notice_path, source_content_id, locale, source_fingerprint, body, status)
         VALUES (:path, :source_id, 'en', :fingerprint, 'test', 'sent')"
    );
    foreach ([$revisionOne, $revisionTwo] as $revisionFingerprint) {
        $insertNoticeRevision->execute([
            'path' => 'sites/' . CMS_SITE_ID . '/translation-notices/en/' . $revisionSourceId . '-' . $revisionFingerprint . '.txt',
            'source_id' => $revisionSourceId,
            'fingerprint' => $revisionFingerprint,
        ]);
    }
    $revisionCount = $pdo->prepare(
        "SELECT COUNT(*) FROM mod_multilingual_translation_notices WHERE source_content_id = :source_id AND locale = 'en'"
    );
    $revisionCount->execute(['source_id' => $revisionSourceId]);
    $assert($hasRevisionUnique && !$hasLegacyUnique && (int) $revisionCount->fetchColumn() === 2,
        'translation notice schema preserves separate immutable revisions for the same source and locale');
    $pdo->prepare('DELETE FROM mod_multilingual_translation_notices WHERE source_content_id = :source_id')
        ->execute(['source_id' => $revisionSourceId]);
    $externalLinkSource = '<header><a href="https://example.com/contact?from=header&amp;lang=fa">ارتباط</a><a href="/contact/">تماس</a></header>';
    $externalLinkChanged = '<header><a href="https://attacker.example/contact?from=header&amp;lang=fa">Contact</a><a href="/en/contact/">Contact</a></header>';
    $externalLinkRejected = false;
    try {
        cms_multilingual_assert_html_fragment_translation_structure(
            $externalLinkSource,
            $externalLinkChanged,
            'en',
            'header',
            true
        );
    } catch (DomainException) {
        $externalLinkRejected = true;
    }
    $externalLinkPreserved = '<header><a href="https://example.com/contact?from=header&amp;lang=fa">Contact</a><a href="/en/contact/">Contact</a></header>';
    cms_multilingual_assert_html_fragment_translation_structure(
        $externalLinkSource,
        $externalLinkPreserved,
        'en',
        'header',
        true
    );
    $assert($externalLinkRejected,
        'shared header/footer translation rejects a changed external destination while allowing localized same-site paths');
    require_once $project . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'content_renderer.php';
    require_once $project . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'content_repository.php';
    require_once $project . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'seo.php';
    $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_index_fixture');
    $pdo->exec(
        'CREATE TABLE mod_multilingual_index_fixture (
            locale VARCHAR(35) NOT NULL,
            source_category_id BIGINT UNSIGNED NULL,
            other_key VARCHAR(35) NULL,
            KEY mod_multilingual_index_fixture_expected (other_key)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    try {
        cms_multilingual_index_matches(
            $pdo,
            'mod_multilingual_index_fixture',
            'mod_multilingual_index_fixture_expected',
            ['locale', 'source_category_id'],
            true
        );
        $assert(false, 'a pre-existing index with the expected name but wrong columns or uniqueness is rejected');
    } catch (RuntimeException) {
        $assert(true, 'a pre-existing index with the expected name but wrong columns or uniqueness is rejected');
    }
    $pdo->exec('ALTER TABLE mod_multilingual_index_fixture DROP INDEX mod_multilingual_index_fixture_expected');
    $pdo->exec('ALTER TABLE mod_multilingual_index_fixture ADD UNIQUE KEY mod_multilingual_index_fixture_expected (locale, source_category_id)');
    $assert(cms_multilingual_index_matches(
        $pdo,
        'mod_multilingual_index_fixture',
        'mod_multilingual_index_fixture_expected',
        ['locale', 'source_category_id'],
        true
    ), 'an exact existing unique index is recognized and safely skipped');
    $pdo->exec('DROP TABLE mod_multilingual_index_fixture');
    cms_multilingual_ensure_source_outputs_table($pdo);
    $sourceOutputColumns = $pdo->query(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_source_outputs'"
    )->fetchAll(PDO::FETCH_COLUMN);
    $assert(array_diff(['output_key', 'source_content_id', 'source_hash', 'html_path', 'html_hash', 'updated_at'], $sourceOutputColumns) === [],
        'multilingual upgrade helper creates the complete source-output schema on an older installation');
    $sourceOutputIndexes = $pdo->query(
        "SELECT INDEX_NAME FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_source_outputs'"
    )->fetchAll(PDO::FETCH_COLUMN);
    $assert(in_array('PRIMARY', $sourceOutputIndexes, true)
        && in_array('mod_multilingual_source_outputs_content_index', $sourceOutputIndexes, true),
        'source-output schema includes its primary key and content lookup index');
    $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_categories');
    $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_languages');
    $pdo->exec(
        'CREATE TABLE mod_multilingual_languages (
            locale VARCHAR(35) NOT NULL,
            url_prefix VARCHAR(35) NOT NULL
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    $pdo->exec(
        'CREATE TABLE mod_multilingual_categories (
            locale VARCHAR(35) NOT NULL,
            source_category_id BIGINT UNSIGNED NULL
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    $expectPreflightFailure = static function (callable $operation, string $message) use ($assert): void {
        try {
            $operation();
        } catch (RuntimeException $exception) {
            $assert(true, $message . ': ' . $exception->getMessage());
            return;
        }
        $assert(false, $message . ' must reject the conflicting legacy rows');
    };
    $pdo->exec("INSERT INTO mod_multilingual_languages (locale, url_prefix) VALUES ('en', 'legacy'), ('fr', 'legacy')");
    $expectPreflightFailure(
        static fn () => cms_multilingual_assert_unique_url_prefixes($pdo),
        'duplicate locale prefixes are detected before adding the unique index'
    );
    $pdo->exec("UPDATE mod_multilingual_languages SET url_prefix = 'fr' WHERE locale = 'fr'");
    cms_multilingual_assert_unique_url_prefixes($pdo);
    $assert((int) $pdo->query('SELECT COUNT(*) FROM mod_multilingual_languages')->fetchColumn() === 2,
        'prefix preflight does not delete or rewrite existing locale rows');
    $pdo->exec("INSERT INTO mod_multilingual_categories (locale, source_category_id) VALUES ('en', 17), ('en', 17)");
    $expectPreflightFailure(
        static fn () => cms_multilingual_assert_unique_source_categories($pdo),
        'duplicate translated source-category mappings are detected before adding their unique index'
    );
    $pdo->exec("DELETE FROM mod_multilingual_categories WHERE locale = 'en' LIMIT 1");
    cms_multilingual_assert_unique_source_categories($pdo);
    $pdo->exec("INSERT INTO mod_multilingual_categories (locale, source_category_id) VALUES ('fr', 18446744073709551614)");
    $expectPreflightFailure(
        static fn () => cms_multilingual_assert_source_category_references($pdo),
        'orphaned source-category references are detected before adding the foreign key'
    );
    $assert((int) $pdo->query('SELECT COUNT(*) FROM mod_multilingual_categories')->fetchColumn() === 2,
        'failed category preflight preserves all legacy mapping rows for manual repair');

    // Preserve generated public artifacts so this integration test is safe in a developer checkout.
    $publishedPath = $project . DIRECTORY_SEPARATOR . 'published';
    if (is_link($publishedPath)) throw new RuntimeException('Refusing to run multilingual integration against a symlinked published directory.');
    $publishedDirectoryExisted = is_dir($publishedPath);
    $artifactSnapshots = [];
    foreach (['locale-map.html', 'locale-redirects.html', 'locale-unavailable.html', 'locale-pending.html', 'locale-home-map.html'] as $artifactName) {
        $artifactPath = $publishedPath . DIRECTORY_SEPARATOR . $artifactName;
        if (is_link($artifactPath)) throw new RuntimeException('Refusing to overwrite a symlinked multilingual artifact.');
        $artifactSnapshots[$artifactPath] = is_file($artifactPath)
            ? ['content' => (string) file_get_contents($artifactPath), 'mode' => fileperms($artifactPath) & 0777]
            : null;
    }
    $arabicSlugRedirectArtifact = $publishedPath . DIRECTORY_SEPARATOR . 'ar' . DIRECTORY_SEPARATOR . '_redirects.html';
    if (is_link($arabicSlugRedirectArtifact)) {
        throw new RuntimeException('Refusing to overwrite a symlinked Arabic slug redirect artifact.');
    }
    $artifactSnapshots[$arabicSlugRedirectArtifact] = is_file($arabicSlugRedirectArtifact)
        ? ['content' => (string) file_get_contents($arabicSlugRedirectArtifact), 'mode' => fileperms($arabicSlugRedirectArtifact) & 0777]
        : null;
    $englishSlugRedirectArtifact = $publishedPath . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . '_redirects.html';
    if (is_link($englishSlugRedirectArtifact)) {
        throw new RuntimeException('Refusing to overwrite a symlinked English slug redirect artifact.');
    }
    $artifactSnapshots[$englishSlugRedirectArtifact] = is_file($englishSlugRedirectArtifact)
        ? ['content' => (string) file_get_contents($englishSlugRedirectArtifact), 'mode' => fileperms($englishSlugRedirectArtifact) & 0777]
        : null;
    $readyHtmlFixturePaths = [
        $publishedPath . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . 'ready-home-en' . DIRECTORY_SEPARATOR . 'index.html',
        $publishedPath . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . 'article' . DIRECTORY_SEPARATOR . 'ready-guide-en' . DIRECTORY_SEPARATOR . 'index.html',
        $publishedPath . DIRECTORY_SEPARATOR . 'ar' . DIRECTORY_SEPARATOR . 'ready-home-ar' . DIRECTORY_SEPARATOR . 'index.html',
        $publishedPath . DIRECTORY_SEPARATOR . 'ar' . DIRECTORY_SEPARATOR . 'article' . DIRECTORY_SEPARATOR . 'ready-guide-ar' . DIRECTORY_SEPARATOR . 'index.html',
    ];
    foreach ($readyHtmlFixturePaths as $fixturePath) {
        if (is_link($fixturePath)) throw new RuntimeException('Refusing to overwrite a symlinked translated HTML fixture.');
        $artifactSnapshots[$fixturePath] = is_file($fixturePath)
            ? ['content' => (string) file_get_contents($fixturePath), 'mode' => fileperms($fixturePath) & 0777]
            : null;
    }
    $sitemapArtifactPath = $project . DIRECTORY_SEPARATOR . 'sitemap.xml';
    if (is_link($sitemapArtifactPath)) throw new RuntimeException('Refusing to overwrite a symlinked sitemap artifact.');
    $artifactSnapshots[$sitemapArtifactPath] = is_file($sitemapArtifactPath)
        ? ['content' => (string) file_get_contents($sitemapArtifactPath), 'mode' => fileperms($sitemapArtifactPath) & 0777]
        : null;
    $temporaryArtifactDirectories = [];
    foreach ([
        dirname(dirname($readyHtmlFixturePaths[1])),
        dirname(dirname($readyHtmlFixturePaths[3])),
        dirname($readyHtmlFixturePaths[1]),
        dirname($readyHtmlFixturePaths[3]),
        dirname($readyHtmlFixturePaths[0]),
        dirname($readyHtmlFixturePaths[2]),
    ] as $fixtureDirectory) {
        if (!is_dir($fixtureDirectory) && !in_array($fixtureDirectory, $temporaryArtifactDirectories, true)) {
            $temporaryArtifactDirectories[] = $fixtureDirectory;
        }
    }
    $restoreMultilingualArtifacts = static function () use (&$artifactSnapshots, &$temporaryArtifactDirectories, $publishedPath, $publishedDirectoryExisted): void {
        foreach ($artifactSnapshots as $artifactPath => $snapshot) {
            if ($snapshot === null) {
                if (is_file($artifactPath) && !is_link($artifactPath)) @unlink($artifactPath);
                continue;
            }
            if (is_link($artifactPath) || (file_exists($artifactPath) && !is_file($artifactPath))) {
                throw new RuntimeException('A multilingual artifact changed to an unsafe filesystem object during integration testing.');
            }
            $artifactParent = dirname($artifactPath);
            if (!is_dir($artifactParent)
                && !mkdir($artifactParent, 0755, true) && !is_dir($artifactParent)) {
                throw new RuntimeException('Could not recreate a multilingual artifact directory during test cleanup.');
            }
            if (file_put_contents($artifactPath, $snapshot['content'], LOCK_EX) === false) {
                throw new RuntimeException('Could not restore a pre-existing multilingual public artifact.');
            }
            @chmod($artifactPath, $snapshot['mode']);
        }
        foreach (array_reverse($temporaryArtifactDirectories) as $temporaryDirectory) {
            if (is_dir($temporaryDirectory) && !is_link($temporaryDirectory)) @rmdir($temporaryDirectory);
        }
        if (!$publishedDirectoryExisted && is_dir($publishedPath) && !is_link($publishedPath)) {
            $remaining = array_values(array_diff(scandir($publishedPath) ?: [], ['.', '..']));
            if ($remaining === []) @rmdir($publishedPath);
        }
    };

    // Exercise the real multilingual module lifecycle against a deliberately downgraded schema.
    $moduleDefinition = require $project . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'multilingual' . DIRECTORY_SEPARATOR . 'module.php';
    $installMultilingual = $moduleDefinition['lifecycle']['install'] ?? null;
    $upgradeMultilingual = $moduleDefinition['lifecycle']['update'] ?? null;
    $assert(is_callable($installMultilingual) && is_callable($upgradeMultilingual),
        'multilingual package exposes executable install and update lifecycle callbacks');
    if (is_callable($installMultilingual) && is_callable($upgradeMultilingual)) {
        $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_categories');
        $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_languages');
        $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_entries');
        $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_shared');
        $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_build_queue');
        $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_translation_jobs');
        $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_segment_memory');
        $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_prefix_redirects');
        $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_source_outputs');
        $lifecycleContext = ['database' => static fn (): PDO => $pdo];
        $installMultilingual($lifecycleContext);
        $freshLegacyJobs = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_translation_jobs'")->fetchColumn();
        $freshLegacyMemory = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_segment_memory'")->fetchColumn();
        $assert($freshLegacyJobs === false && $freshLegacyMemory === false,
            'fresh multilingual installation does not create retired JSON provider or segment-memory tables');
        $sectionMemoryColumns = $pdo->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_section_memory'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $assert(in_array('source_content_id', $sectionMemoryColumns, true)
            && in_array('locale', $sectionMemoryColumns, true)
            && in_array('section_id', $sectionMemoryColumns, true)
            && in_array('source_hash', $sectionMemoryColumns, true)
            && in_array('translation_html', $sectionMemoryColumns, true)
            && in_array('translation_hash', $sectionMemoryColumns, true)
            && in_array('status', $sectionMemoryColumns, true),
            'fresh install creates the versioned locale-specific section memory schema');
        // Recreate a surviving legacy Russian row and redirect alias. The canonical
        // locale must be restored in place before the settings form attempts to save it.
        $pdo->exec("UPDATE mod_multilingual_languages SET locale = 'ru-RU', url_prefix = 'ru' WHERE locale = 'ru'");
        $pdo->exec(
            "INSERT INTO mod_multilingual_prefix_redirects (old_prefix, locale)
             VALUES ('ru-legacy-test', 'ru-RU')"
        );
        cms_multilingual_seed_supported_languages($pdo);
        $migratedRussian = $pdo->query(
            "SELECT locale, url_prefix, is_enabled FROM mod_multilingual_languages WHERE locale = 'ru' LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        $legacyRussianRows = (int) $pdo->query(
            "SELECT COUNT(*) FROM mod_multilingual_languages WHERE locale = 'ru-RU'"
        )->fetchColumn();
        $migratedRussianAlias = $pdo->query(
            "SELECT locale FROM mod_multilingual_prefix_redirects WHERE old_prefix = 'ru-legacy-test' LIMIT 1"
        )->fetchColumn();
        $assert(is_array($migratedRussian)
            && ($migratedRussian['url_prefix'] ?? '') === 'ru'
            && (int) ($migratedRussian['is_enabled'] ?? 1) === 0
            && $legacyRussianRows === 0
            && $migratedRussianAlias === 'ru',
            'legacy ru-RU language rows and redirect aliases migrate to canonical ru before language settings are saved');

        cms_multilingual_save_language($pdo, [
            'locale' => 'ru',
            'url_prefix' => 'ru',
            'native_name' => 'روسی',
            'english_name' => 'Russian',
            'direction' => 'ltr',
            'robots' => 'index,follow',
            'enabled' => true,
        ], false);
        $savedRussianEnabled = (int) $pdo->query(
            "SELECT is_enabled FROM mod_multilingual_languages WHERE locale = 'ru' LIMIT 1"
        )->fetchColumn();
        $assert($savedRussianEnabled === 1,
            'canonical Russian locale remains enabled after the same save-language operation used by settings');

        $memoryContentId = '01JGFJJ0000000000000000000';
        $pdo->exec("UPDATE mod_multilingual_languages SET is_enabled = 1 WHERE locale = 'en'");
        $pdo->beginTransaction();
        cms_multilingual_shared_translation_approve($pdo, 'en', 'nav:menu_toggle', 'فهرست سایت', 'Site menu');
        $sharedValue = cms_multilingual_shared_value($pdo, 'en', 'nav:menu_toggle', 'فهرست سایت');
        $sharedRow = $pdo->query(
            "SELECT source_hash, status FROM mod_multilingual_shared
             WHERE component_key = 'nav:menu_toggle' AND locale = 'en' LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        $sharedQueueCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM mod_multilingual_build_queue
             WHERE target_type = 'site' AND target_key = 'shared-chrome' AND locale = 'en'
               AND reason = 'shared-source-changed' AND status = 'pending'"
        )->fetchColumn();
        $staleSharedRejected = false;
        try {
            cms_multilingual_shared_translation_approve($pdo, 'en', 'nav:menu_toggle', 'متن فارسی قدیمی', 'Old source');
        } catch (DomainException) {
            $staleSharedRejected = true;
        }
        $assert($sharedValue === 'Site menu' && is_array($sharedRow)
            && hash_equals(hash('sha256', 'فهرست سایت'), (string) $sharedRow['source_hash'])
            && $sharedRow['status'] === 'approved'
            && $sharedQueueCount === 1 && $staleSharedRejected,
            'shared translation approval validates the current source, stores the exact fingerprint and queues shared chrome refresh');
        $pdo->rollBack();
        $memorySourceHtml = '<section data-page-section-id="sec-memory"><h2>راهکارهای بسته‌بندی</h2><p>فیلم استرچ صنعتی</p></section>';
        $memoryTargetHtml = '<section data-page-section-id="sec-memory"><h2>Packaging solutions</h2><p>Industrial stretch film</p></section>';
        $memorySection = [
            'id' => 'sec-memory',
            'html' => $memorySourceHtml,
            'source_hash' => hash('sha256', $memorySourceHtml),
        ];
        $recordedMemory = cms_multilingual_section_memory_record_source_sections(
            $pdo, $memoryContentId, 'en', [$memorySection]
        );
        $assert($recordedMemory === 1,
            'new Persian section revision is recorded as pending in the new memory table');
        cms_multilingual_section_memory_approve(
            $pdo, $memoryContentId, 'en', 'sec-memory', $memorySection['source_hash'],
            $memorySourceHtml, $memoryTargetHtml
        );
        $loadedMemory = cms_multilingual_section_memory_load_approved(
            $pdo, $memoryContentId, 'en', [$memorySection]
        );
        $assert(($loadedMemory['approved_source_hashes']['sec-memory'] ?? '') === $memorySection['source_hash']
            && ($loadedMemory['target_sections'][0]['html'] ?? '') === $memoryTargetHtml,
            'approved section translation is loaded only for the exact source fingerprint');
        $reconciledMemory = cms_multilingual_section_memory_reconcile(
            $pdo, $memoryContentId, 'en', [$memorySection]
        );
        $assert(($reconciledMemory['sections'][0]['html'] ?? '') === $memoryTargetHtml
            && ($reconciledMemory['sections'][0]['status'] ?? '') === 'approved'
            && ($reconciledMemory['pending_section_ids'] ?? []) === [],
            'database-backed reconciliation preserves a reviewed section only for its exact source revision');
        $tamperMemory = $pdo->prepare(
            "UPDATE mod_multilingual_section_memory
             SET translation_html = :translation_html, translation_hash = :translation_hash
             WHERE source_content_id = :source_id AND locale = 'en' AND section_id = 'sec-memory'"
        );
        $tamperMemory->execute([
            'translation_html' => $memorySourceHtml,
            'translation_hash' => hash('sha256', $memorySourceHtml),
            'source_id' => $memoryContentId,
        ]);
        $tamperedMemory = cms_multilingual_section_memory_load_approved(
            $pdo, $memoryContentId, 'en', [$memorySection]
        );
        $assert(($tamperedMemory['approved_source_hashes'] ?? []) === [],
            'stored memory is revalidated and source-copy translations are never reused');
        $changedMemorySource = '<section data-page-section-id="sec-memory"><h2>راهکارهای نوین بسته‌بندی</h2><p>فیلم استرچ صنعتی</p></section>';
        $changedMemorySection = [
            'id' => 'sec-memory',
            'html' => $changedMemorySource,
            'source_hash' => hash('sha256', $changedMemorySource),
        ];
        $changedLoadedMemory = cms_multilingual_section_memory_load_approved(
            $pdo, $memoryContentId, 'en', [$changedMemorySection]
        );
        $assert(($changedLoadedMemory['approved_source_hashes'] ?? []) === []
            && ($changedLoadedMemory['target_sections'] ?? []) === [],
            'a changed Persian section cannot reuse the previous approved translation');
        $changedReconciliation = cms_multilingual_section_memory_reconcile(
            $pdo, $memoryContentId, 'en', [$changedMemorySection]
        );
        $assert(($changedReconciliation['sections'][0]['html'] ?? '') === $changedMemorySource
            && ($changedReconciliation['sections'][0]['status'] ?? '') === 'pending'
            && ($changedReconciliation['pending_section_ids'] ?? []) === ['sec-memory']
            && (int) $pdo->query("SELECT COUNT(*) FROM mod_multilingual_section_memory WHERE source_content_id = '01JGFJJ0000000000000000000' AND locale = 'en' AND section_id = 'sec-memory'")->fetchColumn() === 2,
            'changed source section becomes pending while the previous approved revision remains in history');
        $changedMemorySourceAgain = '<section data-page-section-id="sec-memory"><h2>راهکارهای پیشرفته بسته‌بندی</h2><p>فیلم استرچ صنعتی</p></section>';
        $changedMemorySectionAgain = [
            'id' => 'sec-memory',
            'html' => $changedMemorySourceAgain,
            'source_hash' => hash('sha256', $changedMemorySourceAgain),
        ];
        cms_multilingual_section_memory_reconcile(
            $pdo, $memoryContentId, 'en', [$changedMemorySectionAgain]
        );
        $memoryStatuses = $pdo->query(
            "SELECT status, COUNT(*) AS total FROM mod_multilingual_section_memory
             WHERE source_content_id = '01JGFJJ0000000000000000000' AND locale = 'en' AND section_id = 'sec-memory'
             GROUP BY status"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $assert((int) ($memoryStatuses['approved'] ?? 0) === 1
            && (int) ($memoryStatuses['superseded'] ?? 0) === 1
            && (int) ($memoryStatuses['pending'] ?? 0) === 1,
            'older pending source revisions are superseded while approved history remains immutable');
        $capturedSourceHtml = '<!doctype html><html lang="fa"><body><main><section data-page-section-id="sec-capture"><h2>راهکارهای بسته‌بندی</h2></section></main></body></html>';
        $capturedTargetHtml = '<!doctype html><html lang="en"><body><main><section data-page-section-id="sec-capture"><h2>Packaging solutions</h2></section></main></body></html>';
        $capturedCount = cms_multilingual_section_memory_capture_validated_page(
            $pdo,
            '01JGFJJ0000000000000000001',
            'en',
            $capturedSourceHtml,
            $capturedTargetHtml
        );
        $capturedStatus = $pdo->query(
            "SELECT status FROM mod_multilingual_section_memory
             WHERE source_content_id = '01JGFJJ0000000000000000001'
               AND locale = 'en' AND section_id = 'sec-capture'"
        )->fetchColumn();
        $assert($capturedCount === 1 && $capturedStatus === 'approved',
            'a fully validated GitHub page translation is captured atomically as approved section memory');
        $legacyCapture = cms_multilingual_section_memory_capture_validated_page(
            $pdo,
            '01JGFJJ0000000000000000002',
            'en',
            '<!doctype html><html><body><main><section>Legacy without ID</section></main></body></html>',
            '<!doctype html><html><body><main><section>Legacy translation</section></main></body></html>'
        );
        $assert($legacyCapture === 0,
            'legacy pages without stable section identities skip memory capture without breaking existing HTML sync');
        $draftContentId = '01JGFJJ0000000000000000010';
        $draftSlug = 'audit-section-memory-' . bin2hex(random_bytes(4));
        $draftDirectory = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en'
            . DIRECTORY_SEPARATOR . $draftSlug;
        if (!mkdir($draftDirectory, 0755, true)) {
            throw new RuntimeException('Could not create public target fixture directory.');
        }
        $oldPublishedHtml = '<!doctype html><html lang="en"><head><title>Old translated title</title></head><body>'
            . '<header>Old translated header</header><main><section data-page-section-id="old">Old live section</section></main>'
            . '<footer>Old translated footer</footer></body></html>';
        $sourceDraftHtml = '<!doctype html><html lang="fa"><head><title>عنوان فارسی</title></head><body>'
            . '<header>سرصفحه</header><main>'
            . '<section data-page-section-id="sec-keep"><h2>عنوان ثابت</h2></section>'
            . '<section data-page-section-id="sec-change"><h2>متن جدید فارسی</h2></section>'
            . '</main><footer>پاورقی</footer></body></html>';
        file_put_contents($draftDirectory . DIRECTORY_SEPARATOR . 'index.html', $oldPublishedHtml);
        $pdo->prepare(
            "INSERT INTO users (username, password_hash, status)
             VALUES ('translation-draft-integration', :password_hash, 'active')"
        )->execute(['password_hash' => password_hash('integration-test-only', PASSWORD_DEFAULT)]);
        $draftAuthorId = (int) $pdo->lastInsertId();
        if ($draftAuthorId < 1) throw new RuntimeException('Could not create the translation draft author fixture.');
        $pdo->prepare(
            "INSERT INTO content_items
                (public_id, content_type, slug, title, excerpt, status, source_json_path, source_hash, author_id)
             VALUES (:public_id, 'page', :slug, 'عنوان فارسی', 'خلاصهٔ فارسی مقاله', 'published', :source_json_path, :source_hash, :author_id)"
        )->execute([
            'public_id' => $draftContentId,
            'slug' => $draftSlug,
            'source_json_path' => 'content/pages/' . $draftContentId . '.json',
            'source_hash' => hash('sha256', $sourceDraftHtml),
            'author_id' => $draftAuthorId,
        ]);
        $sourceDraftSections = cms_multilingual_extract_section_records($sourceDraftHtml);
        $pdo->beginTransaction();
        cms_multilingual_section_memory_approve(
            $pdo,
            $draftContentId,
            'en',
            $sourceDraftSections[0]['id'],
            $sourceDraftSections[0]['source_hash'],
            $sourceDraftSections[0]['html'],
            '<section data-page-section-id="sec-keep"><h2>Stable heading</h2></section>'
        );
        $pdo->prepare(
            "INSERT INTO mod_multilingual_entries
                (source_content_id, content_type, locale, slug, title, status, html_path,
                 source_revision, source_hash, html_hash, published_at)
             VALUES (:source_id, 'page', 'en', :slug, 'Old translated title', 'published',
                     :html_path, 1, :source_hash, :html_hash, CURRENT_TIMESTAMP)"
        )->execute([
            'source_id' => $draftContentId,
            'slug' => $draftSlug,
            'html_path' => 'published/en/' . $draftSlug . '/index.html',
            'source_hash' => hash('sha256', $sourceDraftHtml),
            'html_hash' => hash('sha256', $oldPublishedHtml),
        ]);
        $draftBuild = cms_multilingual_build_section_translation_draft(
            $pdo,
            $draftContentId,
            'en',
            $sourceDraftHtml
        );
        $pdo->commit();
        $privateDraftFile = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $draftBuild['path']);
        $privateDraftHtml = is_file($privateDraftFile) ? file_get_contents($privateDraftFile) : false;
        $liveHtmlAfterDraft = file_get_contents($draftDirectory . DIRECTORY_SEPARATOR . 'index.html');
        $draftEntry = $pdo->prepare(
            'SELECT status, html_hash, pending_body_html_path FROM mod_multilingual_entries
             WHERE source_content_id = :source_id AND locale = "en" LIMIT 1'
        );
        $draftEntry->execute(['source_id' => $draftContentId]);
        $draftEntryRow = $draftEntry->fetch(PDO::FETCH_ASSOC);
        $assert($draftBuild['pending_section_ids'] === ['sec-change']
            && $draftBuild['preserved_section_ids'] === ['sec-keep'],
            'draft builder reconciles approved and pending section IDs in source order');
        $assert(is_string($privateDraftHtml),
            'draft builder writes the private HTML file at the stored private path: ' . $draftBuild['path']);
        $assert(is_string($privateDraftHtml) && str_contains($privateDraftHtml, 'Stable heading'),
            'private draft includes the previously approved section translation');
        $decodedPrivateDraftHtml = is_string($privateDraftHtml)
            ? html_entity_decode($privateDraftHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        $assert(is_string($privateDraftHtml) && str_contains($decodedPrivateDraftHtml, 'متن جدید فارسی'),
            'private draft includes the changed Persian source section as pending translation');
        $assert(is_string($privateDraftHtml) && str_contains($privateDraftHtml, 'lang="en"')
            && str_contains($privateDraftHtml, 'dir="ltr"'),
            'private draft shell is marked with the target locale and direction');
        $assert(is_string($privateDraftHtml)
            && cms_multilingual_extract_translation_excerpt($privateDraftHtml) === 'خلاصهٔ فارسی مقاله',
            'private draft carries the current source excerpt in a dedicated translatable attribute');
        $assert(is_string($liveHtmlAfterDraft) && hash_equals($oldPublishedHtml, $liveHtmlAfterDraft),
            'building a private draft never changes the currently published target HTML');
        $assert(is_array($draftEntryRow)
            && $draftEntryRow['status'] === 'published'
            && hash_equals(hash('sha256', $oldPublishedHtml), (string) $draftEntryRow['html_hash'])
            && $draftEntryRow['pending_body_html_path'] === $draftBuild['path'],
            'draft path is stored while published status and live HTML hash remain unchanged');
        // Remove the preceding private-draft fixture before running the GitHub
        // sync integration so it cannot be mistaken for a second pending translation.
        $pdo->prepare('DELETE FROM mod_multilingual_section_memory WHERE source_content_id = :source_id')
            ->execute(['source_id' => $draftContentId]);
        $pdo->prepare('DELETE FROM mod_multilingual_entries WHERE source_content_id = :source_id')
            ->execute(['source_id' => $draftContentId]);
        $pdo->prepare('DELETE FROM content_items WHERE public_id = :source_id')
            ->execute(['source_id' => $draftContentId]);
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $draftAuthorId]);
        if (is_file($privateDraftFile) && !is_link($privateDraftFile)) @unlink($privateDraftFile);
        $removeTree($draftDirectory);
        $retryContentId = '01JGFJJ0000000000000000099';
        $retrySuffix = substr(hash('sha256', $uuid()), 0, 10);
        $retrySourceSlug = 'retry-source-' . $retrySuffix;
        $retryTargetSlug = 'retry-target-' . $retrySuffix;
        $retrySourcePath = 'published/fa/' . $retrySourceSlug . '/index.html';
        $retryTargetPath = 'published/en/' . $retryTargetSlug . '/index.html';
        $retryDraftPath = cms_multilingual_content_translation_file_path('en', 'page', $retryTargetSlug);
        $retryPublishedRemotePath = basename($project) . '/' . $retryTargetPath;
        $retryDraftRemotePath = basename($project) . '/' . $retryDraftPath;
        $retrySourceRemotePath = basename($project) . '/' . $retrySourcePath;
        $retrySourceAliasRemotePath = basename($project) . '/published/fa/' . $retrySourceSlug . '.html';
        $retrySourceDirectory = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'fa'
            . DIRECTORY_SEPARATOR . $retrySourceSlug;
        $retryTargetDirectory = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en'
            . DIRECTORY_SEPARATOR . $retryTargetSlug;
        if (!mkdir($retrySourceDirectory, 0755, true) || !mkdir($retryTargetDirectory, 0755, true)) {
            throw new RuntimeException('Could not create canonical-publication retry fixture directories.');
        }
        $retrySourceHtml = '<!doctype html><html lang="fa" dir="rtl"><head><title>صفحه آزمایشی</title></head><body>'
            . '<header><nav>فهرست</nav></header><main><h1>عنوان آزمایشی</h1>'
            . '<section data-page-section-id="sec-retry"><h2>بخش آزمایشی</h2><p>متن آزمایشی</p></section>'
            . '</main><footer>پاورقی</footer></body></html>';
        $retryOldPublishedHtml = '<!doctype html><html lang="en" dir="ltr"><head><title>Old page</title></head><body>'
            . '<header><nav>Old menu</nav></header><main><h1>Old title</h1>'
            . '<section data-page-section-id="sec-retry"><h2>Old section</h2><p>Old text</p></section>'
            . '</main><footer>Old footer</footer></body></html>';
        $retrySourceHash = hash('sha256', $retrySourceHtml);
        $retryFingerprint = hash('sha256', $retrySourceHash . "\x1f" . 'صفحه آزمایشی' . "\x1f" . $retrySourceSlug . "\x1f");
        $retryTranslatedHtml = '<!-- akampack-source-fingerprint: ' . $retryFingerprint . " -->\n"
            . '<!-- cms-translated-slug: ' . $retryTargetSlug . " -->\n"
            . '<!doctype html><html lang="en" dir="ltr"><head><title>Test page</title></head><body>'
            . '<header><nav>Menu</nav></header><main><h1>Test title</h1>'
            . '<section data-page-section-id="sec-retry"><h2>Test section</h2><p>Test text</p></section>'
            . '</main><footer>Footer</footer></body></html>';
        if (file_put_contents($retrySourceDirectory . DIRECTORY_SEPARATOR . 'index.html', $retrySourceHtml, LOCK_EX) === false
            || file_put_contents($retryTargetDirectory . DIRECTORY_SEPARATOR . 'index.html', $retryOldPublishedHtml, LOCK_EX) === false) {
            throw new RuntimeException('Could not write canonical-publication retry fixture HTML.');
        }
        $pdo->prepare(
            "INSERT INTO users (username, password_hash, status)
             VALUES (:username, :password_hash, 'active')"
        )->execute([
            'username' => 'translation-retry-' . $retrySuffix,
            'password_hash' => password_hash('integration-test-only', PASSWORD_DEFAULT),
        ]);
        $retryAuthorId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO content_items
                (public_id, content_type, slug, title, excerpt, status, source_json_path, source_hash, author_id)
             VALUES (:public_id, 'page', :slug, 'صفحه آزمایشی', '', 'published', :source_json_path, :source_hash, :author_id)"
        )->execute([
            'public_id' => $retryContentId,
            'slug' => $retrySourceSlug,
            'source_json_path' => 'content/pages/' . $retryContentId . '.json',
            'source_hash' => $retrySourceHash,
            'author_id' => $retryAuthorId,
        ]);
        $pdo->prepare(
            "INSERT INTO mod_multilingual_source_outputs
                (output_key, source_content_id, content_type, source_hash, html_path, html_hash)
             VALUES (:output_key, :source_id, 'page', :source_hash, :html_path, :html_hash)"
        )->execute([
            'output_key' => 'entry:' . $retryContentId,
            'source_id' => $retryContentId,
            'source_hash' => $retrySourceHash,
            'html_path' => $retrySourcePath,
            'html_hash' => hash('sha256', $retrySourceHtml),
        ]);
        $retryPrivateDraftPath = 'modules/multilingual/translations/en/page/' . $retryTargetSlug . '.html';
        $pdo->prepare(
            "INSERT INTO mod_multilingual_entries
                (source_content_id, content_type, locale, slug, title, status, html_path,
                 source_revision, source_hash, html_hash, pending_body_html_path)
             VALUES (:source_id, 'page', 'en', :slug, 'Old page', 'draft', :html_path,
                     1, :source_hash, :html_hash, :pending_path)"
        )->execute([
            'source_id' => $retryContentId,
            'slug' => $retryTargetSlug,
            'html_path' => $retryTargetPath,
            'source_hash' => $retrySourceHash,
            'html_hash' => hash('sha256', $retryOldPublishedHtml),
            'pending_path' => $retryPrivateDraftPath,
        ]);
        cms_multilingual_ensure_github_artifacts_table($pdo);
        $retryArtifactInsert = $pdo->prepare(
            'INSERT INTO mod_multilingual_github_artifacts (html_path, html_hash, github_sha)
             VALUES (:path, :hash, :sha)
             ON DUPLICATE KEY UPDATE html_hash = VALUES(html_hash), github_sha = VALUES(github_sha)'
        );
        $retryArtifactInsert->execute([
            'path' => $retrySourceRemotePath,
            'hash' => hash('sha256', $retrySourceHtml),
            'sha' => str_repeat('1', 40),
        ]);
        $retryArtifactInsert->execute([
            'path' => $retryDraftRemotePath,
            'hash' => hash('sha256', $retryTranslatedHtml),
            'sha' => str_repeat('2', 40),
        ]);
        $retryRemoteFiles = [
            $retrySourceRemotePath => ['html' => $retrySourceHtml, 'sha' => str_repeat('1', 40)],
            $retryDraftRemotePath => ['html' => $retryTranslatedHtml, 'sha' => str_repeat('2', 40)],
        ];
        $retryCanonicalPutAttempts = 0;
        $retryTransportCalls = [];
        $GLOBALS['cms_github_test_transport'] = static function (
            string $method,
            string $remotePath,
            array $payload
        ) use (
            &$retryRemoteFiles,
            &$retryCanonicalPutAttempts,
            &$retryTransportCalls,
            $retryPublishedRemotePath,
            $project
        ): array {
            $retryTransportCalls[] = $method . ' ' . $remotePath;
            if ($method === 'GET') {
                if (isset($retryRemoteFiles[$remotePath])) {
                    $remoteFile = $retryRemoteFiles[$remotePath];
                    return [
                        'content' => base64_encode((string) $remoteFile['html']),
                        'sha' => (string) $remoteFile['sha'],
                    ];
                }
                if (str_starts_with($remotePath, basename($project) . '/published/')) {
                    if ($remotePath === $retryPublishedRemotePath) {
                        throw new CmsGitHubNotFoundException('Simulated missing canonical GitHub HTML path.');
                    }
                    $relative = substr($remotePath, strlen(basename($project) . '/'));
                    $local = $project . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                    if (is_file($local) && !is_link($local)) {
                        $html = (string) file_get_contents($local);
                        $sha = sha1($remotePath . $html);
                        $retryRemoteFiles[$remotePath] = ['html' => $html, 'sha' => $sha];
                        return ['content' => base64_encode($html), 'sha' => $sha];
                    }
                    return [];
                }
                return [];
            }
            if ($method === 'PUT') {
                if ($remotePath === $retryPublishedRemotePath) {
                    $retryCanonicalPutAttempts++;
                    if ($retryCanonicalPutAttempts === 1) {
                        throw new RuntimeException('Simulated GitHub outage during canonical HTML publication.');
                    }
                }
                $html = base64_decode((string) ($payload['content'] ?? ''), true);
                if (!is_string($html) || $html === '') {
                    throw new RuntimeException('Test transport received invalid HTML payload.');
                }
                $sha = sha1($remotePath . $html . (string) $retryCanonicalPutAttempts);
                $retryRemoteFiles[$remotePath] = ['html' => $html, 'sha' => $sha];
                return ['content' => ['path' => $remotePath, 'sha' => $sha]];
            }
            if ($method === 'DELETE') {
                unset($retryRemoteFiles[$remotePath]);
                return [];
            }
            throw new RuntimeException('Unexpected GitHub test transport method.');
        };
        $retryFirstFailedAsExpected = false;
        $retryFirstFailureMessage = '';
        try {
            cms_multilingual_sync_published_html_to_github($pdo, 100, 'both');
        } catch (RuntimeException $retryFailure) {
            $retryFirstFailureMessage = $retryFailure->getMessage();
            $retryFirstFailedAsExpected = str_contains(
                $retryFailure->getMessage(),
                'Simulated GitHub outage during canonical HTML publication.'
            );
        }
        $retryStateAfterFailure = $pdo->prepare(
            'SELECT status, html_hash, pending_body_html_path FROM mod_multilingual_entries
             WHERE source_content_id = :source_id AND locale = "en" LIMIT 1'
        );
        $retryStateAfterFailure->execute(['source_id' => $retryContentId]);
        $retryEntryAfterFailure = $retryStateAfterFailure->fetch(PDO::FETCH_ASSOC);
        $retryLocalAfterFailure = file_get_contents($retryTargetDirectory . DIRECTORY_SEPARATOR . 'index.html');
        $assert($retryFirstFailedAsExpected
            && $retryCanonicalPutAttempts === 1
            && is_array($retryEntryAfterFailure)
            && $retryEntryAfterFailure['status'] === 'draft'
            && hash_equals(hash('sha256', $retryOldPublishedHtml), (string) $retryEntryAfterFailure['html_hash'])
            && $retryEntryAfterFailure['pending_body_html_path'] === $retryPrivateDraftPath
            && is_string($retryLocalAfterFailure) && hash_equals($retryOldPublishedHtml, $retryLocalAfterFailure),
            'a simulated canonical GitHub PUT failure leaves the local publication and pending database entry unchanged'
                . ' (expected=' . (int) $retryFirstFailedAsExpected
                . ', attempts=' . $retryCanonicalPutAttempts
                . ', status=' . (string) ($retryEntryAfterFailure['status'] ?? 'missing')
                . ', hash=' . (int) (is_array($retryEntryAfterFailure)
                    && hash_equals(hash('sha256', $retryOldPublishedHtml), (string) $retryEntryAfterFailure['html_hash']))
                . ', pending=' . (int) (is_array($retryEntryAfterFailure)
                    && ($retryEntryAfterFailure['pending_body_html_path'] ?? null) === $retryPrivateDraftPath)
                . ', local=' . (int) (is_string($retryLocalAfterFailure)
                    && hash_equals($retryOldPublishedHtml, $retryLocalAfterFailure))
                . ', exception=' . $retryFirstFailureMessage
                . ', calls=' . implode(' | ', $retryTransportCalls) . ')');
        $retrySecondResult = cms_multilingual_sync_published_html_to_github($pdo, 100, 'both');
        $retryStateAfterSuccess = $pdo->prepare(
            'SELECT status, html_hash, pending_body_html_path FROM mod_multilingual_entries
             WHERE source_content_id = :source_id AND locale = "en" LIMIT 1'
        );
        $retryStateAfterSuccess->execute(['source_id' => $retryContentId]);
        $retryEntryAfterSuccess = $retryStateAfterSuccess->fetch(PDO::FETCH_ASSOC);
        $retryLocalAfterSuccess = file_get_contents($retryTargetDirectory . DIRECTORY_SEPARATOR . 'index.html');
        $assert($retryCanonicalPutAttempts === 2
            && is_array($retryEntryAfterSuccess)
            && $retryEntryAfterSuccess['status'] === 'published'
            && hash_equals(hash('sha256', $retryTranslatedHtml), (string) $retryEntryAfterSuccess['html_hash'])
            && ($retryEntryAfterSuccess['pending_body_html_path'] ?? null) === null
            && is_string($retryLocalAfterSuccess) && hash_equals($retryTranslatedHtml, $retryLocalAfterSuccess)
            && in_array($retryDraftRemotePath, $retrySecondResult['pulled'] ?? [], true),
            'the same validated translation retries successfully after GitHub recovers and only then promotes local HTML and database state');
        unset($GLOBALS['cms_github_test_transport']);
        $pdo->prepare('DELETE FROM mod_multilingual_github_artifacts
            WHERE html_path IN (:source_path, :source_alias_path, :draft_path, :published_path)')
            ->execute([
                'source_path' => $retrySourceRemotePath,
                'source_alias_path' => $retrySourceAliasRemotePath,
                'draft_path' => $retryDraftRemotePath,
                'published_path' => $retryPublishedRemotePath,
            ]);
        $pdo->prepare('DELETE FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = "en"')
            ->execute(['source_id' => $retryContentId]);
        $pdo->prepare('DELETE FROM mod_multilingual_source_outputs WHERE output_key = :output_key')
            ->execute(['output_key' => 'entry:' . $retryContentId]);
        $pdo->prepare('DELETE FROM content_items WHERE public_id = :source_id')
            ->execute(['source_id' => $retryContentId]);
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $retryAuthorId]);
        @unlink($project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en'
            . DIRECTORY_SEPARATOR . $retryTargetSlug . '.html');
        @unlink($project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'fa'
            . DIRECTORY_SEPARATOR . $retrySourceSlug . '.html');
        $removeTree($retrySourceDirectory);
        $removeTree($retryTargetDirectory);
        $pdo->exec(
            "CREATE TABLE mod_multilingual_translation_jobs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                source_content_id CHAR(26) NOT NULL,
                locale VARCHAR(35) NOT NULL,
                source_hash CHAR(64) NOT NULL,
                status ENUM('pending','processing','done','failed','cancelled') NOT NULL DEFAULT 'pending',
                last_error VARCHAR(500) NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $pdo->exec(
            "INSERT INTO mod_multilingual_translation_jobs
                (source_content_id, locale, source_hash, status)
             VALUES ('01JGFJJ0000000000000000000', 'en', REPEAT('a', 64), 'pending')"
        );
        $pdo->exec(
            "CREATE TABLE mod_multilingual_segment_memory (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                source_content_id CHAR(26) NOT NULL,
                locale VARCHAR(35) NOT NULL,
                segment_id VARCHAR(64) NOT NULL,
                path VARCHAR(1024) NOT NULL,
                field_name VARCHAR(80) NOT NULL,
                source_hash CHAR(64) NOT NULL,
                source_text MEDIUMTEXT NOT NULL,
                translation MEDIUMTEXT NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'approved'
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $pdo->exec("DELETE FROM mod_multilingual_languages WHERE locale NOT IN ('fa', 'en')");
        $pdo->exec("UPDATE mod_multilingual_languages SET native_name = 'English custom', url_prefix = 'en', is_enabled = 0 WHERE locale = 'en'");
        $pdo->exec("INSERT INTO content_categories (name, slug) VALUES ('Legacy category', 'legacy-category')");
        $sourceCategoryId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO mod_multilingual_categories (locale, source_category_id, name, slug)
             VALUES ('en', :source_id, 'Legacy category EN', 'legacy-category-en')"
        )->execute(['source_id' => $sourceCategoryId]);
        $sourceContentId = '01JGFJJ0000000000000000000';
        $pdo->prepare(
            "INSERT INTO mod_multilingual_entries
                (source_content_id, content_type, locale, slug, title, status, source_revision, source_hash)
             VALUES (:source_id, 'page', 'en', 'legacy-about', 'Legacy translated title', 'published', 1, :source_hash)"
        )->execute(['source_id' => $sourceContentId, 'source_hash' => str_repeat('a', 64)]);
        $pdo->exec("INSERT INTO mod_multilingual_prefix_redirects (old_prefix, locale) VALUES ('legacy-en', 'en')");
        $pdo->exec('ALTER TABLE mod_multilingual_categories DROP FOREIGN KEY mod_multilingual_categories_source_fk');
        $pdo->exec('ALTER TABLE mod_multilingual_categories DROP INDEX mod_multilingual_categories_source_locale_unique');
        $pdo->exec('ALTER TABLE mod_multilingual_languages DROP INDEX mod_multilingual_languages_prefix_unique');
        $pdo->exec('ALTER TABLE mod_multilingual_languages DROP COLUMN robots');
        foreach ([
            'body_html_hash' => 'CHAR(64) NULL',
            'pending_category_id' => 'BIGINT UNSIGNED NULL',
            'pending_slug' => 'VARCHAR(190) NULL',
            'pending_title' => 'VARCHAR(360) NULL',
            'pending_excerpt' => 'VARCHAR(1000) NULL',
            'pending_body_html_hash' => 'CHAR(64) NULL',
            'pending_source_revision' => 'INT UNSIGNED NULL',
            'pending_source_hash' => 'CHAR(64) NULL',
            'pending_source_meta_hash' => 'CHAR(64) NULL',
            'pending_seo_title' => 'VARCHAR(360) NULL',
            'pending_seo_description' => 'VARCHAR(500) NULL',
            'pending_seo_keyword' => 'VARCHAR(255) NULL',
        ] as $legacyColumn => $legacyDefinition) {
            $pdo->exec('ALTER TABLE mod_multilingual_entries ADD COLUMN ' . $legacyColumn . ' ' . $legacyDefinition);
        }
        foreach ([
            'body_html_path', 'pending_body_html_path', 'source_meta_hash', 'seo_keyword',
        ] as $legacyMissingColumn) {
            $pdo->exec('ALTER TABLE mod_multilingual_entries DROP COLUMN ' . $legacyMissingColumn);
        }
        $pdo->exec('DROP TABLE mod_multilingual_source_outputs');
        $legacyEntryBefore = $pdo->query(
            "SELECT id, title, slug, status FROM mod_multilingual_entries WHERE source_content_id = " . $pdo->quote($sourceContentId) . " AND locale = 'en'"
        )->fetch(PDO::FETCH_ASSOC);
        $legacyCategoryBefore = $pdo->query(
            "SELECT id, source_category_id, name, slug FROM mod_multilingual_categories WHERE locale = 'en' AND slug = 'legacy-category-en'"
        )->fetch(PDO::FETCH_ASSOC);
        // Force a real mid-upgrade stop after several DDL changes: the legacy language
        // table contains duplicate prefixes, so the new unique index must refuse creation.
        $pdo->exec(
            "INSERT INTO mod_multilingual_languages
                (locale, url_prefix, native_name, english_name, direction, is_source, is_enabled)
             VALUES ('en-GB', 'en', 'English (UK)', 'English (UK)', 'ltr', 0, 0)"
        );
        $pdo->exec('DROP TABLE mod_multilingual_section_memory'); // Simulate an installation predating the section-memory schema.
        $upgradeContext = $lifecycleContext + [
            'from_version' => '1.17.0',
            'manifest' => ['version' => '1.18.10'],
        ];
        $interruptedUpgrade = false;
        $interruptedUpgradeMessage = '';
        $interruptedUpgradeLocation = '';
        try {
            $upgradeMultilingual($upgradeContext);
        } catch (RuntimeException $upgradeError) {
            $interruptedUpgradeMessage = $upgradeError->getMessage();
            $interruptedUpgradeLocation = $upgradeError->getFile() . ':' . $upgradeError->getLine();
            $interruptedUpgrade = str_contains($interruptedUpgradeMessage, 'پیشوند')
                || str_contains($interruptedUpgradeMessage, 'prefix');
        }
        $partialColumns = $pdo->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_entries'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $assert($interruptedUpgrade
            && in_array('body_html_path', $partialColumns, true)
            && in_array('body_html_hash', $partialColumns, true),
            'a real legacy upgrade can stop after committed DDL while retaining a detectable partial schema; actual exception: ' . $interruptedUpgradeMessage . ' at ' . $interruptedUpgradeLocation);
        $assert((int) $pdo->query(
            "SELECT COUNT(*) FROM mod_multilingual_entries WHERE source_content_id = " . $pdo->quote($sourceContentId) . " AND locale = 'en'"
        )->fetchColumn() === 1,
            'an interrupted schema upgrade leaves existing translated content intact');
        $pdo->exec("UPDATE mod_multilingual_languages SET url_prefix = 'en-gb' WHERE locale = 'en-GB'");
        // A second interruption occurs later, after the category unique index has
        // been committed but before the source-category foreign key can be created.
        $pdo->exec(
            "INSERT INTO mod_multilingual_categories (locale, source_category_id, name, slug)
             VALUES ('en', 999999999, 'Orphan legacy category', 'orphan-legacy-category')"
        );
        $foreignKeyInterrupted = false;
        try {
            $upgradeMultilingual($upgradeContext);
        } catch (RuntimeException $upgradeError) {
            $foreignKeyInterrupted = str_contains($upgradeError->getMessage(), 'دسته‌بندی مبدأ');
        }
        $categoryUniqueReady = cms_multilingual_index_matches(
            $pdo,
            'mod_multilingual_categories',
            'mod_multilingual_categories_source_locale_unique',
            ['locale', 'source_category_id'],
            true
        );
        $assert($foreignKeyInterrupted && $categoryUniqueReady,
            'a later legacy foreign-key preflight can stop safely after the category unique index is committed');
        $assert((int) $pdo->query(
            "SELECT COUNT(*) FROM mod_multilingual_categories WHERE slug = 'orphan-legacy-category'"
        )->fetchColumn() === 1,
            'a foreign-key preflight failure preserves the orphaned legacy category row for explicit repair');
        $pdo->exec("UPDATE mod_multilingual_categories SET source_category_id = NULL WHERE slug = 'orphan-legacy-category'");
        // Give the lifecycle callback a deterministic, isolated host so its sitemap
        // refresh is exercised instead of silently skipped for a missing origin.
        $_SERVER['HTTP_HOST'] = 'migration-test.example.test';
        $_SERVER['SERVER_NAME'] = 'migration-test.example.test';
        // The same lifecycle callback must resume successfully after both legacy
        // conflicts are repaired; no reset or manual rollback is required.
        $upgradeMultilingual($upgradeContext);
        $retiredJobsAfterUpgrade = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_translation_jobs'")->fetchColumn();
        $retiredMemoryAfterUpgrade = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_segment_memory'")->fetchColumn();
        $assert($retiredJobsAfterUpgrade === false && $retiredMemoryAfterUpgrade === false,
            'module upgrade removes pre-existing provider-job and segment-memory tables without touching published entries');
        $upgradedColumns = $pdo->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_entries'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $assert(in_array('body_html_path', $upgradedColumns, true)
            && in_array('pending_body_html_path', $upgradedColumns, true)
            && in_array('source_meta_hash', $upgradedColumns, true)
            && in_array('seo_keyword', $upgradedColumns, true)
            && !in_array('body_html_hash', $upgradedColumns, true)
            && !in_array('pending_source_meta_hash', $upgradedColumns, true)
            && !in_array('pending_seo_title', $upgradedColumns, true)
            && !in_array('pending_slug', $upgradedColumns, true),
            'real module upgrade restores only the active HTML metadata and drops obsolete staging columns');
        $upgradedLanguage = $pdo->query(
            "SELECT native_name, url_prefix, robots, is_enabled FROM mod_multilingual_languages WHERE locale = 'en'"
        )->fetch(PDO::FETCH_ASSOC);
        $assert(($upgradedLanguage['native_name'] ?? null) === 'English custom'
            && ($upgradedLanguage['url_prefix'] ?? null) === 'en'
            && ($upgradedLanguage['robots'] ?? null) === 'index,follow'
            && (int) ($upgradedLanguage['is_enabled'] ?? 1) === 0,
            'real module upgrade preserves existing locale identity, prefix and enabled state while adding robots defaults');
        $sectionMemoryAfterUpgrade = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_section_memory'"
        )->fetchColumn();
        $assert($sectionMemoryAfterUpgrade === 1,
            'module upgrade creates the new section memory schema on existing installations');
        $upgradedEntry = $pdo->query(
            "SELECT id, title, slug, status, html_hash, body_html_path, pending_body_html_path, published_at
             FROM mod_multilingual_entries WHERE source_content_id = " . $pdo->quote($sourceContentId) . " AND locale = 'en'"
        )->fetch(PDO::FETCH_ASSOC);
        $assert(is_array($legacyEntryBefore) && is_array($upgradedEntry)
            && (int) $upgradedEntry['id'] === (int) $legacyEntryBefore['id']
            && $upgradedEntry['title'] === $legacyEntryBefore['title']
            && $upgradedEntry['slug'] === $legacyEntryBefore['slug']
            && $upgradedEntry['status'] === $legacyEntryBefore['status']
            && $upgradedEntry['html_hash'] === null
            && $upgradedEntry['body_html_path'] === null
            && $upgradedEntry['pending_body_html_path'] === null
            && $upgradedEntry['published_at'] === null
            && (int) $pdo->query("SELECT COUNT(*) FROM mod_multilingual_migrations WHERE migration_key = 'reset-ar-en-generated-html-v1'")->fetchColumn() === 0,
            'real module upgrade preserves translated record identity, publication state and target HTML metadata without running a destructive reset');
        $upgradedCategory = $pdo->query(
            "SELECT id, source_category_id, name, slug FROM mod_multilingual_categories WHERE locale = 'en' AND slug = 'legacy-category-en'"
        )->fetch(PDO::FETCH_ASSOC);
        $assert(is_array($legacyCategoryBefore) && is_array($upgradedCategory)
            && (int) $upgradedCategory['id'] === (int) $legacyCategoryBefore['id']
            && (int) $upgradedCategory['source_category_id'] === $sourceCategoryId
            && $upgradedCategory['name'] === $legacyCategoryBefore['name']
            && $upgradedCategory['slug'] === $legacyCategoryBefore['slug'],
            'real module upgrade preserves translated category mappings and their identifiers');
        $translationNoticeTableCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_translation_notices'"
        )->fetchColumn();
        $assert($translationNoticeTableCount === 1,
            'real module upgrade creates the local-only translation notice queue table');
        $sourceOutputCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_source_outputs'"
        )->fetchColumn();
        $categoryConstraints = $pdo->query(
            "SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_categories'
               AND CONSTRAINT_NAME = 'mod_multilingual_categories_source_fk'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $assert($sourceOutputCount === 1
            && in_array('mod_multilingual_categories_source_fk', $categoryConstraints, true),
            'real module upgrade restores generated-output storage and the source-category foreign key');
        $assert((int) $pdo->query(
            "SELECT COUNT(*) FROM mod_multilingual_prefix_redirects WHERE old_prefix = 'legacy-en' AND locale = 'en'"
        )->fetchColumn() === 1,
            'real module upgrade preserves historical language-prefix redirects');
        $beforeRetry = [
            'entries' => (int) $pdo->query('SELECT COUNT(*) FROM mod_multilingual_entries')->fetchColumn(),
            'categories' => (int) $pdo->query('SELECT COUNT(*) FROM mod_multilingual_categories')->fetchColumn(),
            'languages' => (int) $pdo->query('SELECT COUNT(*) FROM mod_multilingual_languages')->fetchColumn(),
            'redirects' => (int) $pdo->query('SELECT COUNT(*) FROM mod_multilingual_prefix_redirects')->fetchColumn(),
        ];
        $upgradeMultilingual($upgradeContext);
        $afterRetry = [
            'entries' => (int) $pdo->query('SELECT COUNT(*) FROM mod_multilingual_entries')->fetchColumn(),
            'categories' => (int) $pdo->query('SELECT COUNT(*) FROM mod_multilingual_categories')->fetchColumn(),
            'languages' => (int) $pdo->query('SELECT COUNT(*) FROM mod_multilingual_languages')->fetchColumn(),
            'redirects' => (int) $pdo->query('SELECT COUNT(*) FROM mod_multilingual_prefix_redirects')->fetchColumn(),
        ];
        $assert($beforeRetry === $afterRetry,
            're-running the real module upgrade is idempotent and does not duplicate translation, category, language or redirect records');

        $pdo->exec("DELETE FROM mod_multilingual_build_queue WHERE target_type = 'site' AND target_key = 'source-chrome' AND locale = 'fa'");
        $pdo->exec(
            "INSERT INTO mod_multilingual_build_queue
                (target_type, target_key, locale, reason, status, attempts)
             VALUES ('site', 'source-chrome', 'fa', 'old-source-archive-error', 'pending', 4)"
        );
        cms_multilingual_queue_source_archive_retry($pdo);
        cms_multilingual_queue_source_archive_retry($pdo);
        $sourceArchiveRetryRows = $pdo->query(
            "SELECT reason, status, attempts FROM mod_multilingual_build_queue
             WHERE target_type = 'site' AND target_key = 'source-chrome' AND locale = 'fa' AND status = 'pending'"
        )->fetchAll(PDO::FETCH_ASSOC);
        $assert(count($sourceArchiveRetryRows) === 1,
            'repeated source-archive retry scheduling keeps exactly one pending MariaDB queue record');
        $assert(($sourceArchiveRetryRows[0]['reason'] ?? '') === 'source-archive-retry'
            && ($sourceArchiveRetryRows[0]['status'] ?? '') === 'pending'
            && (int) ($sourceArchiveRetryRows[0]['attempts'] ?? -1) === 0,
            'source-archive retry scheduling refreshes the durable reason, pending state and retry budget');

        // The earlier section-draft fixture is no longer part of the public catalogue;
        // keep it from acting as an unrelated missing translation in readiness checks.
        $pdo->exec("UPDATE content_items SET status = 'draft' WHERE public_id = '01JGFJJ0000000000000000010'");

        // Exercise the post-upgrade locale/homepage/sitemap artifacts against actual
        // MariaDB rows, including a published and explicitly verified same-page locale.
        $authorId = (int) $pdo->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn();
        if ($authorId < 1) {
            $pdo->exec("INSERT INTO users (username, password_hash, status) VALUES ('multilingual-map-fixture', 'fixture-hash', 'active')");
            $authorId = (int) $pdo->lastInsertId();
        }
        $homepagePublicId = '01JGFJJ0000000000000000001';
        $pdo->prepare(
            "INSERT INTO content_items
                (public_id, content_type, slug, title, excerpt, status, source_json_path, source_hash, author_id, published_at)
             VALUES (:public_id, 'page', 'home-source', 'Source homepage', '', 'published', 'fixture/home.json', :source_hash, :author_id, CURRENT_TIMESTAMP)"
        )->execute([
            'public_id' => $homepagePublicId,
            'source_hash' => str_repeat('b', 64),
            'author_id' => $authorId,
        ]);
        $homepageId = (int) $pdo->lastInsertId();
        $pdo->exec(
            "INSERT INTO site_settings (id, site_name, site_tagline, homepage_page_id, blog_homepage_page_id)
             VALUES (1, 'Migration fixture', '', " . $homepageId . ', ' . $homepageId . ')'
        );
        $pdo->prepare(
            "INSERT INTO mod_multilingual_entries
                (source_content_id, content_type, locale, slug, title, status, source_revision, source_hash, equivalence_verified)
             VALUES (:source_id, 'page', 'en', 'home-english', 'English homepage', 'published', 1, :source_hash, 1)"
        )->execute(['source_id' => $homepagePublicId, 'source_hash' => str_repeat('b', 64)]);
        $pdo->prepare(
            "INSERT INTO mod_multilingual_entries
                (source_content_id, content_type, locale, slug, title, status, source_revision, source_hash, equivalence_verified)
             VALUES (:source_id, 'page', 'ar', 'home-arabic', 'الصفحة الرئيسية', 'published', 1, :source_hash, 1)"
        )->execute(['source_id' => $homepagePublicId, 'source_hash' => str_repeat('b', 64)]);
        $articlePublicId = '01JGFJJ0000000000000000002';
        $pdo->prepare(
            "INSERT INTO content_items
                (public_id, content_type, slug, title, excerpt, status, source_json_path, source_hash, author_id, published_at)
             VALUES (:public_id, 'article', 'source-guide', 'Source guide', '', 'published', 'fixture/article.json', :source_hash, :author_id, CURRENT_TIMESTAMP)"
        )->execute([
            'public_id' => $articlePublicId,
            'source_hash' => str_repeat('c', 64),
            'author_id' => $authorId,
        ]);
        $pdo->prepare(
            "INSERT INTO mod_multilingual_entries
                (source_content_id, content_type, locale, slug, title, status, source_revision, source_hash, equivalence_verified)
             VALUES (:source_id, 'article', 'en', 'guide-english', 'English guide', 'published', 1, :source_hash, 1)"
        )->execute(['source_id' => $articlePublicId, 'source_hash' => str_repeat('c', 64)]);
        $pdo->prepare(
            "INSERT INTO mod_multilingual_entries
                (source_content_id, content_type, locale, slug, title, status, source_revision, source_hash, equivalence_verified)
             VALUES (:source_id, 'article', 'ar', 'dalil-arabi', 'دليل عربي', 'published', 1, :source_hash, 1)"
        )->execute(['source_id' => $articlePublicId, 'source_hash' => str_repeat('c', 64)]);
        $pdo->exec("UPDATE mod_multilingual_languages SET is_enabled = 1 WHERE locale IN ('en', 'ar')");
        // The new workflow edits page HTML directly, but shared chrome still needs
        // translated rows so homepage/sitemap integration tests exercise ready locales.
        $sharedSourcesForMaps = cms_multilingual_shared_sources($pdo);
        $sharedUpsertForMaps = $pdo->prepare(
            "INSERT INTO mod_multilingual_shared (component_key, locale, source_hash, translation, status)
             VALUES (:component_key, :locale, :source_hash, :translation, 'approved')
             ON DUPLICATE KEY UPDATE source_hash = VALUES(source_hash), translation = VALUES(translation), status = 'approved'"
        );
        foreach (['en', 'ar'] as $sharedLocale) {
            foreach ($sharedSourcesForMaps as $sharedSource) {
                $sharedText = (string) ($sharedSource['source'] ?? '');
                $sharedTranslation = $sharedLocale === 'en'
                    ? 'English'
                    : (($sharedSource['key'] ?? '') === 'site:footer:site_name'
                        ? 'موقع الاختبار' : 'نص عربي للمكوّن المشترك');
                $protected = cms_multilingual_protected_translation_tokens($sharedText, $sharedLocale);
                $protectedParts = [];
                foreach (($protected['tokens'] ?? []) as $protectedToken) {
                    $parts = explode("\0", (string) $protectedToken, 2);
                    if (isset($parts[1]) && $parts[1] !== '') $protectedParts[] = $parts[1];
                }
                foreach (($protected['number_sequence'] ?? []) as $numberToken) {
                    $protectedParts[] = (string) $numberToken;
                }
                if ($protectedParts !== []) $sharedTranslation .= ' ' . implode(' ', array_unique($protectedParts));
                if (!cms_multilingual_translation_preserves_protected_tokens($sharedText, $sharedTranslation, $sharedLocale)
                    || cms_multilingual_translation_is_source_copy($sharedText, $sharedTranslation, $sharedLocale)) {
                    throw new RuntimeException('Could not create a valid shared HTML fixture for ' . (string) ($sharedSource['key'] ?? 'unknown'));
                }
                $sharedUpsertForMaps->execute([
                    'component_key' => (string) $sharedSource['key'],
                    'locale' => $sharedLocale,
                    'source_hash' => hash('sha256', $sharedText),
                    'translation' => $sharedTranslation,
                ]);
            }
        }
        $assert(cms_multilingual_shared_translations_complete($pdo, 'en')
            && cms_multilingual_shared_translations_complete($pdo, 'ar'),
            'shared HTML chrome has valid translated rows for each enabled locale');
        $pdo->exec(
            "UPDATE mod_multilingual_entries e
             INNER JOIN content_items c ON c.public_id = e.source_content_id
             SET e.source_meta_hash = SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, '')), 256)
             WHERE e.status = 'published' AND e.equivalence_verified = 1 AND e.source_hash = c.source_hash"
        );
        $pdo->exec("DELETE FROM mod_multilingual_build_queue WHERE locale IN ('en', 'ar')");

        $readyHtmlFixtures = [
            [
                'locale' => 'en',
                'slug' => 'ready-home-en',
                'source_id' => $homepagePublicId,
                'html_path' => 'published/en/ready-home-en/index.html',
                'file' => $readyHtmlFixturePaths[0],
                'title' => 'English homepage',
                'body' => 'متن فارسی آزمایشی',
            ],
            [
                'locale' => 'en',
                'slug' => 'ready-guide-en',
                'source_id' => $articlePublicId,
                'html_path' => 'published/en/article/ready-guide-en/index.html',
                'file' => $readyHtmlFixturePaths[1],
                'title' => 'English guide',
                'body' => 'English guide body',
            ],
            [
                'locale' => 'ar',
                'slug' => 'ready-home-ar',
                'source_id' => $homepagePublicId,
                'html_path' => 'published/ar/ready-home-ar/index.html',
                'file' => $readyHtmlFixturePaths[2],
                'title' => 'الصفحة الرئيسية',
                'body' => 'محتوى الصفحة الرئيسية',
            ],
            [
                'locale' => 'ar',
                'slug' => 'ready-guide-ar',
                'source_id' => $articlePublicId,
                'html_path' => 'published/ar/article/ready-guide-ar/index.html',
                'file' => $readyHtmlFixturePaths[3],
                'title' => 'دليل عربي',
                'body' => 'محتوى عربي',
            ],
        ];
        $saveReadyHtmlFixture = static function (array $fixture) use ($project, $pdo): void {
            $directory = dirname((string) $fixture['file']);
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new RuntimeException('Could not create a translated HTML readiness fixture directory.');
            }
            $locale = (string) $fixture['locale'];
            $sourceId = (string) $fixture['source_id'];
            $direction = cms_multilingual_locale_direction($locale);
            $html = '<!doctype html><html data-cms-source-id="' . $sourceId . '" lang="' . $locale . '" dir="' . $direction
                . '"><head><meta charset="utf-8"><title>' . htmlspecialchars((string) $fixture['title'], ENT_QUOTES, 'UTF-8')
                . '</title></head><body><main><h1>' . (string) $fixture['body']
                . '</h1></main></body></html>';
            if (file_put_contents((string) $fixture['file'], $html, LOCK_EX) !== strlen($html)) {
                throw new RuntimeException('Could not write a translated HTML readiness fixture.');
            }
            @chmod((string) $fixture['file'], 0644);
            $saveFixturePath = $pdo->prepare(
                'UPDATE mod_multilingual_entries SET slug = :slug, html_path = :html_path, html_hash = :html_hash
                 WHERE source_content_id = :source_id AND locale = :locale'
            );
            $saveFixturePath->execute([
                'slug' => $fixture['slug'],
                'html_path' => $fixture['html_path'],
                'html_hash' => hash('sha256', $html),
                'source_id' => $sourceId,
                'locale' => $locale,
            ]);
        };
        foreach ($readyHtmlFixtures as $fixture) {
            $saveReadyHtmlFixture($fixture);
        }
        $assert(cms_multilingual_locale_public_html_is_complete($pdo, 'ar')
            && !cms_multilingual_locale_public_html_is_complete($pdo, 'en'),
            'locale readiness inspects real translated HTML and rejects Persian text even when the database row is approved');
        $tamperedArabicHtml = (string) file_get_contents((string) $readyHtmlFixtures[2]['file']);
        file_put_contents((string) $readyHtmlFixtures[2]['file'], $tamperedArabicHtml . ' ', LOCK_EX);
        $assert(!cms_multilingual_locale_public_html_is_complete($pdo, 'ar'),
            'locale readiness rejects a published HTML file changed after its approved database hash was recorded');
        $saveReadyHtmlFixture($readyHtmlFixtures[2]);
        $assert(cms_multilingual_locale_public_html_is_complete($pdo, 'ar'),
            'locale readiness recovers after the exact approved translated HTML is restored');
        cms_multilingual_build_locale_map($pdo);
        cms_multilingual_finalize_locale_readiness($pdo);
        $assert((int) $pdo->query("SELECT is_public_ready FROM mod_multilingual_languages WHERE locale = 'ar'")->fetchColumn() === 1
            && (int) $pdo->query("SELECT is_public_ready FROM mod_multilingual_languages WHERE locale = 'en'")->fetchColumn() === 0,
            'only the locale with complete, correctly localized public HTML remains in public routing');
        $readyHtmlFixtures[0]['body'] = 'English homepage';
        $saveReadyHtmlFixture($readyHtmlFixtures[0]);
        $pdo->prepare(
            "UPDATE mod_multilingual_entries SET status = 'draft'
             WHERE source_content_id = :source_id AND locale = 'en'"
        )->execute(['source_id' => $articlePublicId]);
        $missingPublishedEntryRejected = !cms_multilingual_locale_public_html_is_complete($pdo, 'en');
        $pdo->prepare(
            "UPDATE mod_multilingual_entries SET status = 'published'
             WHERE source_content_id = :source_id AND locale = 'en'"
        )->execute(['source_id' => $articlePublicId]);
        $assert($missingPublishedEntryRejected,
            'locale HTML completeness rejects a missing or non-published target row even when the remaining translated files are valid');
        $englishMissingEntries = $pdo->prepare(
            "SELECT COUNT(*) FROM content_items c
             LEFT JOIN mod_multilingual_entries e
               ON e.source_content_id = c.public_id AND e.locale = 'en'
             WHERE c.status = 'published'
               AND (e.id IS NULL OR e.status <> 'published' OR COALESCE(e.equivalence_verified, 0) <> 1
                    OR e.source_hash IS NULL OR e.source_hash <> c.source_hash
                    OR e.source_meta_hash IS NULL
                    OR e.source_meta_hash <> SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, '')), 256))"
        );
        $englishMissingEntries->execute();
        $englishMissingDetails = $pdo->query(
            "SELECT c.public_id, c.content_type, c.slug,
                    e.status, e.equivalence_verified, e.source_hash, c.source_hash AS current_source_hash,
                    e.source_meta_hash,
                    SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, '')), 256) AS current_meta_hash
             FROM content_items c
             LEFT JOIN mod_multilingual_entries e
               ON e.source_content_id = c.public_id AND e.locale = 'en'
             WHERE c.status = 'published'
               AND (e.id IS NULL OR e.status <> 'published' OR COALESCE(e.equivalence_verified, 0) <> 1
                    OR e.source_hash IS NULL OR e.source_hash <> c.source_hash
                    OR e.source_meta_hash IS NULL
                    OR e.source_meta_hash <> SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, '')), 256))"
        )->fetchAll(PDO::FETCH_ASSOC);
        $englishOutstanding = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_build_queue
             WHERE locale = 'en' AND status IN ('pending','processing','failed')"
        );
        $englishOutstanding->execute();
        $englishHtmlComplete = cms_multilingual_locale_public_html_is_complete($pdo, 'en');
        $englishSharedComplete = cms_multilingual_shared_translations_complete($pdo, 'en');
        $englishMissingCount = (int) $englishMissingEntries->fetchColumn();
        $englishOutstandingCount = (int) $englishOutstanding->fetchColumn();
        $assert($englishHtmlComplete && $englishSharedComplete
            && $englishMissingCount === 0 && $englishOutstandingCount === 0,
            'English readiness prerequisites: html=' . (int) $englishHtmlComplete
                . ', shared=' . (int) $englishSharedComplete
                . ', missing=' . $englishMissingCount . ', builds=' . $englishOutstandingCount
                . ', missing_rows=' . json_encode($englishMissingDetails, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        cms_multilingual_finalize_locale_readiness($pdo);
        $assert((int) $pdo->query("SELECT is_public_ready FROM mod_multilingual_languages WHERE locale = 'en'")->fetchColumn() === 1,
            'English locale becomes public only after its persisted HTML file contains English text and matching LTR metadata');

        cms_multilingual_build_homepage_map($pdo);
        cms_multilingual_build_locale_map($pdo);

        // Exercise the canonical Persian JSON -> static HTML build and missing-output reconciliation on MariaDB.
        $legacyJobsNow = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_translation_jobs'")->fetchColumn();
        $legacyMemoryNow = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_segment_memory'")->fetchColumn();
        $assert($legacyJobsNow === false && $legacyMemoryNow === false,
            'runtime schema has no legacy JSON order or segment-memory storage');

        $runtimeSourceId = cms_content_json_new_id();
        $runtimeSourceContent = [
            'sections' => [[
                'type' => 'hero',
                'heading' => 'صفحه آزمایشی چندزبانه',
                'body' => 'متن فارسی با مقدار ۲۵۰٪ و کد LDPE',
            ]],
        ];
        $runtimeSaved = cms_content_json_save('page', $runtimeSourceId, $runtimeSourceContent);
        $runtimeSourceSlug = 'runtime-source-' . substr(hash('sha256', $runtimeSourceId), 0, 8);
        $pdo->prepare(
            "INSERT INTO content_items
                (public_id, content_type, slug, title, excerpt, seo_title, seo_description, seo_keyword,
                 status, source_json_path, source_hash, author_id, published_at)
             VALUES (:public_id, 'page', :slug, :title, :excerpt, '', '', '',
                     'published', :source_json_path, :source_hash, :author_id, CURRENT_TIMESTAMP)"
        )->execute([
            'public_id' => $runtimeSourceId,
            'slug' => $runtimeSourceSlug,
            'title' => 'صفحه آزمایشی چندزبانه',
            'excerpt' => 'خلاصه آزمایشی محتوای فارسی',
            'source_json_path' => $runtimeSaved['relative_path'],
            'source_hash' => $runtimeSaved['hash'],
            'author_id' => $authorId,
        ]);
        $runtimeOutputRelative = 'published/fa/' . $runtimeSourceSlug . '/index.html';
        $runtimeOutputFile = $project . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $runtimeOutputRelative);
        if (is_link($runtimeOutputFile) || file_exists($runtimeOutputFile)) {
            throw new RuntimeException('Refusing to overwrite an existing Persian source HTML integration output.');
        }
        $runtimeSourceQueueCount = cms_multilingual_queue_missing_source_html($pdo);
        $runtimeSourceQueue = $pdo->prepare(
            "SELECT reason, status FROM mod_multilingual_build_queue
             WHERE target_type = 'entry' AND target_key = :source_id AND locale = 'fa' LIMIT 1"
        );
        $runtimeSourceQueue->execute(['source_id' => $runtimeSourceId]);
        $runtimeQueuedRow = $runtimeSourceQueue->fetch(PDO::FETCH_ASSOC);
        $assert(is_array($runtimeQueuedRow)
            && ($runtimeQueuedRow['reason'] ?? '') === 'source-html-backfill'
            && ($runtimeQueuedRow['status'] ?? '') === 'pending',
            'missing Persian static HTML is discovered and queued without checking SEO metadata');
        $assert(cms_multilingual_build_source_entry($pdo, $runtimeSourceId)
            && is_file($runtimeOutputFile),
            'the Persian source builder creates a real static page from canonical JSON with no JSON delivery workflow');
        $runtimeHtml = (string) file_get_contents($runtimeOutputFile);
        $assert(str_contains($runtimeHtml, '<!--KAVEH_SHARED_HEADER-->')
            && str_contains($runtimeHtml, '<!--KAVEH_SHARED_FOOTER-->')
            && str_contains($runtimeHtml, '<!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_START-->')
            && str_contains($runtimeHtml, '<!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_END-->')
            && str_contains($runtimeHtml, '<main')
            && !str_contains($runtimeHtml, '<!--KAVEH_SHARED_CHROME_INLINE-->'),
            'Persian static HTML stores only page content and shared header/footer slots; delivery composes the latest fragments');
        $runtimeOutputRecord = $pdo->prepare(
            "SELECT source_hash, html_path, html_hash FROM mod_multilingual_source_outputs
             WHERE output_key = :key LIMIT 1"
        );
        $runtimeOutputRecord->execute(['key' => 'entry:' . $runtimeSourceId]);
        $runtimeOutputRow = $runtimeOutputRecord->fetch(PDO::FETCH_ASSOC);
        $runtimeHtml = is_file($runtimeOutputFile) ? (string) file_get_contents($runtimeOutputFile) : '';
        $assert(is_array($runtimeOutputRow)
            && hash_equals($runtimeSaved['hash'], (string) $runtimeOutputRow['source_hash'])
            && ($runtimeOutputRow['html_path'] ?? '') === $runtimeOutputRelative
            && hash_equals((string) $runtimeOutputRow['html_hash'], hash('sha256', $runtimeHtml))
            && str_contains($runtimeHtml, 'صفحه آزمایشی چندزبانه')
            && str_contains($runtimeHtml, 'LDPE'),
            'Persian HTML output records the exact source revision and generated-file SHA-256');
        // A deleted inactive catalog row must be restored before the settings form
        // attempts to enable it; this reproduces the missing-Russian-row checkbox case.
        $pdo->exec("DELETE FROM mod_multilingual_languages WHERE locale = 'ru' AND is_source = 0");
        $restoredLocaleCount = cms_multilingual_seed_supported_languages($pdo);
        $restoredRussian = $pdo->query("SELECT locale, url_prefix, is_enabled FROM mod_multilingual_languages WHERE locale = 'ru' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $assert($restoredLocaleCount >= 1 && is_array($restoredRussian)
            && ($restoredRussian['url_prefix'] ?? '') === 'ru'
            && (int) ($restoredRussian['is_enabled'] ?? 1) === 0,
            'supported locale catalog restores a manually deleted inactive Russian row with its canonical URL prefix');
        $pdo->exec("DELETE FROM mod_multilingual_languages WHERE locale = 'ru' AND is_source = 0");
        $pdo->exec("UPDATE mod_multilingual_languages SET url_prefix = 'ru' WHERE locale = 'tr-TR'");
        $prefixCollisionRejected = false;
        try {
            cms_multilingual_save_language($pdo, [
                'locale' => 'ru', 'url_prefix' => 'ru', 'native_name' => 'Русский',
                'english_name' => 'Russian', 'direction' => 'ltr', 'robots' => 'index,follow', 'enabled' => true,
            ], false);
        } catch (InvalidArgumentException) {
            $prefixCollisionRejected = true;
        }
        $prefixCollisionOwner = $pdo->query("SELECT locale FROM mod_multilingual_languages WHERE url_prefix = 'ru' LIMIT 1")->fetchColumn();
        $canonicalRussianRows = (int) $pdo->query("SELECT COUNT(*) FROM mod_multilingual_languages WHERE locale = 'ru'")->fetchColumn();
        $assert($prefixCollisionRejected && $prefixCollisionOwner === 'tr-TR' && $canonicalRussianRows === 0,
            'a URL-prefix collision is rejected without silently updating the other locale row');
        $pdo->exec("UPDATE mod_multilingual_languages SET url_prefix = 'tr' WHERE locale = 'tr-TR'");
        // Enabling a previously unavailable target locale must create a durable
        // translation entry, one plain-text notice and a private HTML draft build job.
        cms_multilingual_save_language($pdo, [
            'locale' => 'ru',
            'url_prefix' => 'ru',
            'native_name' => 'Русский',
            'english_name' => 'Russian',
            'direction' => 'ltr',
            'robots' => 'index,follow',
            'enabled' => true,
        ], false);
        $immutablePath = 'sites/' . CMS_SITE_ID . '/translation-notices/multilingual-join-ru-987654.txt';
        $immutableBody = "# immutable test snapshot\\nsource revision A\\n";
        $insertImmutableBatch = $pdo->prepare(
            "INSERT INTO mod_multilingual_translation_order_batches
             (locale, order_path, body, body_hash, notice_paths_json, shared_fingerprint, status, github_sha, sent_at)
             VALUES ('ru', :path, :body, :body_hash, '[]', '', 'sent', :github_sha, CURRENT_TIMESTAMP)"
        );
        $insertImmutableBatch->execute([
            'path' => $immutablePath,
            'body' => $immutableBody,
            'body_hash' => hash('sha256', $immutableBody),
            'github_sha' => str_repeat('c', 40),
        ]);
        $immutableRefresh = cms_multilingual_refresh_sent_aggregate_order($pdo, 'ru');
        $readImmutableBatch = $pdo->prepare(
            'SELECT body, body_hash, status, github_sha FROM mod_multilingual_translation_order_batches WHERE order_path = :path'
        );
        $readImmutableBatch->execute(['path' => $immutablePath]);
        $immutableAfterRefresh = $readImmutableBatch->fetch(PDO::FETCH_ASSOC);
        $assert(($immutableRefresh['status'] ?? '') === 'immutable'
            && is_array($immutableAfterRefresh)
            && hash_equals($immutableBody, (string) $immutableAfterRefresh['body'])
            && hash_equals(hash('sha256', $immutableBody), (string) $immutableAfterRefresh['body_hash'])
            && ($immutableAfterRefresh['status'] ?? '') === 'sent'
            && hash_equals(str_repeat('c', 40), (string) $immutableAfterRefresh['github_sha']),
            'receiving a delivery leaves the exact sent aggregate snapshot, hash, status and GitHub SHA unchanged');
        $pdo->prepare('DELETE FROM mod_multilingual_translation_order_batches WHERE order_path = :path')
            ->execute(['path' => $immutablePath]);
    $runtimeNoticeResult = cms_multilingual_publish_translation_notices($pdo, $runtimeSourceId, ['ru']);
        $runtimeTargetEntryQuery = $pdo->prepare(
            "SELECT status, html_path, pending_body_html_path
             FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = 'ru' LIMIT 1"
        );
        $runtimeTargetEntryQuery->execute(['source_id' => $runtimeSourceId]);
        $runtimeTargetEntry = $runtimeTargetEntryQuery->fetch(PDO::FETCH_ASSOC);
        $runtimeTranslationQueue = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_build_queue
             WHERE target_type = 'entry' AND target_key = :source_id
               AND locale = 'ru' AND reason = 'translation-requested' AND status = 'pending'"
        );
        $runtimeTranslationQueue->execute(['source_id' => $runtimeSourceId]);
        $runtimeNoticeCount = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_translation_notices
             WHERE source_content_id = :source_id AND locale = 'ru' AND status = 'pending'"
        );
        $runtimeNoticeCount->execute(['source_id' => $runtimeSourceId]);
        $assert(($runtimeNoticeResult['status'] ?? '') === 'queued'
            && count($runtimeNoticeResult['queued'] ?? []) === 1
            && (int) ($runtimeNoticeResult['draft_builds_queued'] ?? 0) === 1
            && is_array($runtimeTargetEntry)
            && ($runtimeTargetEntry['status'] ?? '') === 'draft'
            && ($runtimeTargetEntry['html_path'] ?? '') === 'published/ru/' . $runtimeSourceSlug . '/index.html'
            && ($runtimeTargetEntry['pending_body_html_path'] ?? null) === null
            && (int) $runtimeTranslationQueue->fetchColumn() === 1
            && (int) $runtimeNoticeCount->fetchColumn() === 1,
            'enabling Russian queues the target HTML entry, translation notice and private draft build for a published Persian page');

        // Run the same bounded queue processor used by the CLI worker and the
        // dashboard Send action; it must materialize the private full-document HTML.
        $pdo->exec('DELETE FROM mod_multilingual_build_queue');
        cms_multilingual_publish_translation_notices($pdo, $runtimeSourceId, ['ru']);
        $runtimeBuildResult = cms_multilingual_process_queue($pdo, 1);
        $runtimeBuiltEntryQuery = $pdo->prepare(
            "SELECT pending_body_html_path, source_meta_hash
             FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = 'ru' LIMIT 1"
        );
        $runtimeBuiltEntryQuery->execute(['source_id' => $runtimeSourceId]);
        $runtimeBuiltEntry = $runtimeBuiltEntryQuery->fetch(PDO::FETCH_ASSOC);
        $runtimePrivateDraftPath = is_array($runtimeBuiltEntry) ? (string) ($runtimeBuiltEntry['pending_body_html_path'] ?? '') : '';
        $runtimePrivateDraftFile = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $runtimePrivateDraftPath);
        $runtimePrivateDraftHtml = is_file($runtimePrivateDraftFile) ? (string) file_get_contents($runtimePrivateDraftFile) : '';
        $runtimeDraftFingerprint = hash(
            'sha256',
            $runtimeSaved['hash'] . "\x1f" . 'صفحه آزمایشی چندزبانه' . "\x1f" . $runtimeSourceSlug . "\x1f" . 'خلاصه آزمایشی محتوای فارسی'
        );
        $assert((int) ($runtimeBuildResult['processed'] ?? 0) === 1
            && (int) ($runtimeBuildResult['failed'] ?? 0) === 0
            && $runtimePrivateDraftPath === 'modules/multilingual/translations/ru/page/' . $runtimeSourceId . '.html'
            && str_contains($runtimePrivateDraftHtml, 'lang="ru" dir="ltr"')
            && str_contains($runtimePrivateDraftHtml, '<!-- akampack-source-fingerprint: ' . $runtimeDraftFingerprint . ' -->')
            && is_string($runtimeBuiltEntry['source_meta_hash'] ?? null)
            && hash_equals(hash('sha256', 'صفحه آزمایشی چندزبانه' . "\x1f" . $runtimeSourceSlug . "\x1f" . 'خلاصه آزمایشی محتوای فارسی'), (string) $runtimeBuiltEntry['source_meta_hash']),
            'the locale build job creates a private full HTML draft with the exact source fingerprint and metadata hash: '
                . json_encode([
                    'build' => $runtimeBuildResult,
                    'pending_path' => $runtimePrivateDraftPath,
                    'draft_file_exists' => is_file($runtimePrivateDraftFile),
                    'html_lang' => str_contains($runtimePrivateDraftHtml, 'lang="ru" dir="ltr"'),
                    'fingerprint' => str_contains($runtimePrivateDraftHtml, '<!-- akampack-source-fingerprint: ' . $runtimeDraftFingerprint . ' -->'),
                    'meta_hash' => $runtimeBuiltEntry['source_meta_hash'] ?? null,
                    'expected_meta_hash' => hash('sha256', 'صفحه آزمایشی چندزبانه' . "\\x1f" . $runtimeSourceSlug . "\\x1f" . 'خلاصه آزمایشی محتوای فارسی'),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (is_file($runtimePrivateDraftFile) && !is_link($runtimePrivateDraftFile)) @unlink($runtimePrivateDraftFile);
        $runtimePrivateDraftDirectory = dirname($runtimePrivateDraftFile);
        if (is_dir($runtimePrivateDraftDirectory) && !is_link($runtimePrivateDraftDirectory)) @rmdir($runtimePrivateDraftDirectory);
        $runtimePrivateLocaleDirectory = dirname($runtimePrivateDraftDirectory);
        if (is_dir($runtimePrivateLocaleDirectory) && !is_link($runtimePrivateLocaleDirectory)) @rmdir($runtimePrivateLocaleDirectory);
        $pdo->prepare('DELETE FROM mod_multilingual_translation_notices WHERE source_content_id = :source_id')
            ->execute(['source_id' => $runtimeSourceId]);
        $pdo->prepare('DELETE FROM mod_multilingual_entries WHERE source_content_id = :source_id')
            ->execute(['source_id' => $runtimeSourceId]);
        $pdo->prepare('DELETE FROM mod_multilingual_build_queue WHERE target_key = :source_id')
            ->execute(['source_id' => $runtimeSourceId]);
        $pdo->exec("DELETE FROM mod_multilingual_languages WHERE locale = 'ru'");

        $runtimeChangedContent = $runtimeSourceContent;
        $runtimeChangedContent['sections'][0]['body'] = 'متن فارسی پس از انتشار تغییر کرد';
        $runtimeUpdatedSource = cms_content_json_save('page', $runtimeSourceId, $runtimeChangedContent, $runtimeSaved['hash']);
        $pdo->prepare('UPDATE content_items SET source_hash = :source_hash WHERE public_id = :source_id')
            ->execute(['source_hash' => $runtimeUpdatedSource['hash'], 'source_id' => $runtimeSourceId]);
        cms_multilingual_queue_source_change($pdo, $runtimeSourceId, 'runtime-source-change');
        $runtimeChangedQueue = $pdo->prepare(
            "SELECT reason, status FROM mod_multilingual_build_queue
             WHERE target_type = 'entry' AND target_key = :source_id AND locale = 'fa' LIMIT 1"
        );
        $runtimeChangedQueue->execute(['source_id' => $runtimeSourceId]);
        $runtimeChangedRow = $runtimeChangedQueue->fetch(PDO::FETCH_ASSOC);
        $assert(is_array($runtimeChangedRow)
            && ($runtimeChangedRow['reason'] ?? '') === 'runtime-source-change'
            && ($runtimeChangedRow['status'] ?? '') === 'pending',
            'a Persian source revision queues a static HTML rebuild without creating a translation order');
        $assert(cms_multilingual_build_source_entry($pdo, $runtimeSourceId)
            && str_contains((string) file_get_contents($runtimeOutputFile), 'متن فارسی پس از انتشار تغییر کرد'),
            'the next build replaces only the changed Persian static output with the latest canonical JSON revision');

        $pdo->prepare('DELETE FROM mod_multilingual_build_queue WHERE target_key = :source_id')
            ->execute(['source_id' => $runtimeSourceId]);
        $pdo->prepare('DELETE FROM mod_multilingual_source_outputs WHERE output_key = :key')
            ->execute(['key' => 'entry:' . $runtimeSourceId]);
        $pdo->prepare('DELETE FROM content_items WHERE public_id = :source_id')
            ->execute(['source_id' => $runtimeSourceId]);
        if (is_file($runtimeOutputFile) && !is_link($runtimeOutputFile)) @unlink($runtimeOutputFile);
        $runtimeOutputDirectory = dirname($runtimeOutputFile);
        if (is_dir($runtimeOutputDirectory) && !is_link($runtimeOutputDirectory)) @rmdir($runtimeOutputDirectory);
        $removeTree(CMS_JSON_PATH . DIRECTORY_SEPARATOR . 'pages' . DIRECTORY_SEPARATOR . $runtimeSourceId . '.json');
        $removeTree(CMS_JSON_PATH . DIRECTORY_SEPARATOR . 'pages' . DIRECTORY_SEPARATOR . 'revisions'
            . DIRECTORY_SEPARATOR . $runtimeSourceId);
        @unlink(CMS_JSON_PATH . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . $runtimeSourceId . '.lock');

        // This block tests rendering for locales already declared ready; the dedicated
        // HTML-readiness fixtures below separately prove that readiness is earned only
        // after the matching translated files, hashes and slugs exist.
        $pdo->exec("UPDATE mod_multilingual_languages SET is_public_ready = 1, robots = 'index,follow' WHERE locale IN ('fa', 'en', 'ar')");
        $pdo->prepare("UPDATE content_items SET robots = 'index,follow' WHERE public_id = :source_id")
            ->execute(['source_id' => $articlePublicId]);
        $pdo->prepare("UPDATE mod_multilingual_entries SET robots = 'index,follow' WHERE source_content_id = :source_id")
            ->execute(['source_id' => $articlePublicId]);
        // Render actual public documents for Persian, English and Arabic against
        // MariaDB rows; verify canonical, hreflang and in-page language switcher output.
        $sourceDocument = cms_multilingual_build_document(
            $pdo, 'fa', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
            '/article/source-guide/', 'article', $articlePublicId, 'index,follow'
        );
        $englishDocument = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'English guide', '', '<p>English text</p>',
            '/en/article/ready-guide-en/', 'article', $articlePublicId, 'index,follow'
        );
        $arabicDocument = cms_multilingual_build_document(
            $pdo, 'ar', 'rtl', 'دليل عربي', '', '<p>نص عربي</p>',
            '/ar/article/ready-guide-ar/', 'article', $articlePublicId, 'index,follow'
        );
        preg_match_all('~<link rel="alternate"[^>]+>~i', $sourceDocument, $sourceAlternateMatches);
        $sourceRobotsDebug = $pdo->query("SELECT locale, robots, is_enabled, is_public_ready, is_source FROM mod_multilingual_languages WHERE locale IN ('fa', 'en', 'ar') ORDER BY locale")->fetchAll(PDO::FETCH_ASSOC);
        $entryRobotsDebugQuery = $pdo->prepare("SELECT locale, robots, equivalence_verified, status FROM mod_multilingual_entries WHERE source_content_id = :source_id ORDER BY locale");
        $entryRobotsDebugQuery->execute(['source_id' => $articlePublicId]);
        $sourceEntryRobotsDebug = $pdo->prepare("SELECT robots, status FROM content_items WHERE public_id = :source_id");
        $sourceEntryRobotsDebug->execute(['source_id' => $articlePublicId]);
        $sourceDocumentChecks = [
            'robots_meta' => str_contains($sourceDocument, '<meta name="robots" content="index,follow">'),
            'alternate_tags' => $sourceAlternateMatches[0],
            'language_robots' => $sourceRobotsDebug,
            'entry_robots' => $entryRobotsDebugQuery->fetchAll(PDO::FETCH_ASSOC),
            'source_robots' => $sourceEntryRobotsDebug->fetch(PDO::FETCH_ASSOC),
            'canonical' => str_contains($sourceDocument, '<link rel="canonical" href="http://migration-test.example.test/article/source-guide/">'),
            'english_alternate' => str_contains($sourceDocument, 'hreflang="en" href="http://migration-test.example.test/en/article/ready-guide-en/"'),
            'arabic_alternate' => str_contains($sourceDocument, 'hreflang="ar" href="http://migration-test.example.test/ar/article/ready-guide-ar/"'),
            'switcher' => str_contains($sourceDocument, 'public-language-switcher'),
            'english_option' => str_contains($sourceDocument, 'hreflang="en"'),
            'arabic_option' => str_contains($sourceDocument, 'hreflang="ar"'),
            'active_fa_hidden' => !str_contains($sourceDocument, 'hreflang="fa" aria-current="page"'),
        ];
        $assert(!in_array(false, $sourceDocumentChecks, true),
            'rendered Persian article has its own canonical plus verified English and Arabic alternates and hides the active language from its switcher: '
                . json_encode($sourceDocumentChecks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $assert(str_contains($englishDocument, '<link rel="canonical" href="http://migration-test.example.test/en/article/ready-guide-en/">')
            && str_contains($englishDocument, 'hreflang="fa" href="http://migration-test.example.test/article/source-guide/"')
            && str_contains($englishDocument, 'hreflang="ar" href="http://migration-test.example.test/ar/article/ready-guide-ar/"')
            && str_contains($englishDocument, 'public-language-switcher')
            && str_contains($englishDocument, 'hreflang="fa"')
            && str_contains($englishDocument, 'hreflang="ar"')
            && !str_contains($englishDocument, 'hreflang="en" aria-current="page"'),
            'rendered English article has reciprocal Persian and Arabic hreflang and hides the active language from its switcher');
        $assert(str_contains($arabicDocument, '<link rel="canonical" href="http://migration-test.example.test/ar/article/ready-guide-ar/">')
            && str_contains($arabicDocument, 'hreflang="fa" href="http://migration-test.example.test/article/source-guide/"')
            && str_contains($arabicDocument, 'hreflang="en" href="http://migration-test.example.test/en/article/ready-guide-en/"')
            && str_contains($arabicDocument, 'public-language-switcher')
            && str_contains($arabicDocument, 'hreflang="fa"')
            && str_contains($arabicDocument, 'hreflang="en"')
            && !str_contains($arabicDocument, 'hreflang="ar" aria-current="page"'),
            'rendered Arabic article has reciprocal Persian and English hreflang and hides the active language from its switcher');
        $homepageMapPath = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'locale-home-map.html';
        $localeMapPath = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'locale-map.html';
        $homepageMap = json_decode((string) file_get_contents($homepageMapPath), true);
        $localeMap = json_decode((string) file_get_contents($localeMapPath), true);
        $assert(is_array($homepageMap)
            && ($homepageMap['selected'] ?? false) === true
            && ($homepageMap['locales']['fa'] ?? null) === 'home-source'
            && ($homepageMap['locales']['en'] ?? null) === 'ready-home-en'
            && ($homepageMap['blog_is_homepage'] ?? false) === true
            && ($homepageMap['blog_locales']['en'] ?? null) === 'ready-home-en',
            'post-upgrade homepage and blog route maps use only the selected published verified translations');

        // Switching the selected homepage must atomically change the DB-free
        // locale root map and its sitemap alternate, without leaving the prior
        // homepage translation as the locale root.
        $nextHomepagePublicId = '01JGFJJ0000000000000000003';
        $pdo->prepare(
            "INSERT INTO content_items
                (public_id, content_type, slug, title, excerpt, status, source_json_path, source_hash, author_id, published_at)
             VALUES (:public_id, 'page', 'home-next', 'Next homepage', '', 'published', 'fixture/home-next.json', :source_hash, :author_id, CURRENT_TIMESTAMP)"
        )->execute([
            'public_id' => $nextHomepagePublicId,
            'source_hash' => str_repeat('d', 64),
            'author_id' => $authorId,
        ]);
        $nextHomepageId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO mod_multilingual_entries
                (source_content_id, content_type, locale, slug, title, status, source_revision, source_hash, equivalence_verified)
             VALUES (:source_id, 'page', 'en', 'home-next-english', 'Next English homepage', 'published', 1, :source_hash, 1)"
        )->execute(['source_id' => $nextHomepagePublicId, 'source_hash' => str_repeat('d', 64)]);
        $pdo->exec('UPDATE site_settings SET homepage_page_id = ' . $nextHomepageId . ', blog_homepage_page_id = ' . $homepageId . ' WHERE id = 1');
        cms_multilingual_build_homepage_map($pdo);
        cms_multilingual_build_sitemap($pdo);
        $switchedHomepageMap = json_decode((string) file_get_contents($homepageMapPath), true);
        $switchedHomepageSitemapXml = (string) file_get_contents($project . DIRECTORY_SEPARATOR . 'sitemap.xml');
        $nextEnglishHomepageUrl = 'http://migration-test.example.test/en/home-next-english/';
        $assert(($switchedHomepageMap['locales']['fa'] ?? null) === 'home-next'
            && ($switchedHomepageMap['locales']['en'] ?? null) === 'home-next-english',
            'changing the selected homepage rebuilds the locale root map with the new Persian and English slugs');
        $assert(($switchedHomepageMap['blog_is_homepage'] ?? true) === false
            && ($switchedHomepageMap['blog_locales']['en'] ?? null) === 'ready-home-en',
            'a separately selected blog landing page keeps its own translated route map');
        preg_match('~<url><loc>http://migration-test\\.example\\.test/</loc>(.*?)</url>~', $switchedHomepageSitemapXml, $persianRootSitemapBlock);
        preg_match('~<url><loc>http://migration-test\\.example\\.test/en/</loc>(.*?)</url>~', $switchedHomepageSitemapXml, $englishRootSitemapBlock);
        $assert(isset($persianRootSitemapBlock[1], $englishRootSitemapBlock[1])
            && str_contains($persianRootSitemapBlock[1], '<xhtml:link rel="alternate" hreflang="en" href="http://migration-test.example.test/en/"/>')
            && str_contains($englishRootSitemapBlock[1], '<xhtml:link rel="alternate" hreflang="fa" href="http://migration-test.example.test/"/>'),
            'switching the selected homepage keeps reciprocal locale-root sitemap alternates on the root URLs');
        $assert(!str_contains($persianRootSitemapBlock[1] ?? '', 'http://migration-test.example.test/en/ready-home-en/')
            && !str_contains($englishRootSitemapBlock[1] ?? '', 'http://migration-test.example.test/en/ready-home-en/'),
            'the previous homepage translation is not advertised as a locale-root alternate');

        // Restore the original homepage and select a distinct blog landing page;
        // the blog route map must follow that selection independently.
        $pdo->exec('UPDATE site_settings SET homepage_page_id = ' . $homepageId . ', blog_homepage_page_id = ' . $nextHomepageId . ' WHERE id = 1');
        cms_multilingual_build_homepage_map($pdo);
        $separateBlogMap = json_decode((string) file_get_contents($homepageMapPath), true);
        $assert(($separateBlogMap['locales']['en'] ?? null) === 'ready-home-en'
            && ($separateBlogMap['blog_locales']['en'] ?? null) === 'home-next-english'
            && ($separateBlogMap['blog_is_homepage'] ?? true) === false,
            'changing only the blog landing page updates its locale routes without changing the selected homepage');
        $pdo->exec('UPDATE site_settings SET homepage_page_id = ' . $homepageId . ', blog_homepage_page_id = ' . $homepageId . ' WHERE id = 1');
        $pdo->exec('DELETE FROM mod_multilingual_entries WHERE source_content_id = ' . $pdo->quote($nextHomepagePublicId));
        $pdo->exec('DELETE FROM content_items WHERE public_id = ' . $pdo->quote($nextHomepagePublicId));
        cms_multilingual_build_homepage_map($pdo);
        cms_multilingual_build_sitemap($pdo);
        $assert(is_array($localeMap) && ($localeMap['en'] ?? null) === 'en',
            'post-upgrade DB-free locale route map exposes the active English prefix');
        $sitemapFile = $project . DIRECTORY_SEPARATOR . cms_multilingual_build_sitemap($pdo);
        $sitemapXml = is_file($sitemapFile) ? (string) file_get_contents($sitemapFile) : '';
        $assert($sitemapXml !== ''
            && str_contains($sitemapXml, 'http://migration-test.example.test/')
            && str_contains($sitemapXml, 'http://migration-test.example.test/en/')
            && str_contains($sitemapXml, 'hreflang="fa"')
            && str_contains($sitemapXml, 'hreflang="en"')
            && str_contains($sitemapXml, 'hreflang="x-default"')
            && str_contains($sitemapXml, 'http://migration-test.example.test/article/source-guide/')
            && str_contains($sitemapXml, 'http://migration-test.example.test/en/article/ready-guide-en/'),
            'post-upgrade sitemap contains canonical homepage and article URLs with reciprocal hreflang and x-default');

        $urlBlocks = static function (string $xml): array {
            preg_match_all('/<url>(.*?)<\\/url>/s', $xml, $matches);
            $result = [];
            foreach ($matches[1] ?? [] as $block) {
                if (preg_match('/<loc>(.*?)<\\/loc>/s', $block, $locMatch) !== 1) continue;
                $loc = html_entity_decode($locMatch[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                $alternates = [];
                if (preg_match_all('/<xhtml:link rel="alternate" hreflang="([^"]+)" href="([^"]+)"\\/>/', $block, $alternateMatches, PREG_SET_ORDER)) {
                    foreach ($alternateMatches as $alternate) {
                        $alternates[html_entity_decode($alternate[1], ENT_QUOTES | ENT_XML1, 'UTF-8')] =
                            html_entity_decode($alternate[2], ENT_QUOTES | ENT_XML1, 'UTF-8');
                    }
                }
                $result[$loc] = $alternates;
            }
            return $result;
        };
        $parsedSitemap = $urlBlocks($sitemapXml);
        $sourceArticleUrl = 'http://migration-test.example.test/article/source-guide/';
        $translatedArticleUrl = 'http://migration-test.example.test/en/article/ready-guide-en/';
        $assert(($parsedSitemap[$sourceArticleUrl]['en'] ?? null) === $translatedArticleUrl
            && ($parsedSitemap[$translatedArticleUrl]['fa'] ?? null) === $sourceArticleUrl
            && ($parsedSitemap[$sourceArticleUrl]['x-default'] ?? null) === $sourceArticleUrl,
            'source and translated article sitemap entries contain reciprocal canonical hreflang and x-default links');

        $seoPageXml = cms_seo_sitemap_xml($pdo, ['site_url' => 'http://migration-test.example.test'], 'page');
        $seoPageEntries = $urlBlocks($seoPageXml);
        $seoHomeUrl = 'http://migration-test.example.test/';
        $seoEnglishHomeUrl = 'http://migration-test.example.test/en/';
        $assert(($seoPageEntries[$seoHomeUrl]['en'] ?? null) === $seoEnglishHomeUrl
            && ($seoPageEntries[$seoEnglishHomeUrl]['fa'] ?? null) === $seoHomeUrl
            && ($seoPageEntries[$seoHomeUrl]['x-default'] ?? null) === $seoHomeUrl,
            'core SEO page sitemap emits reciprocal canonical hreflang for the selected translated homepage');
        $seoPostXml = cms_seo_sitemap_xml($pdo, ['site_url' => 'http://migration-test.example.test'], 'post');
        $seoPostEntries = $urlBlocks($seoPostXml);
        $assert(($seoPostEntries[$sourceArticleUrl]['en'] ?? null) === $translatedArticleUrl
            && ($seoPostEntries[$translatedArticleUrl]['fa'] ?? null) === $sourceArticleUrl,
            'core SEO article sitemap emits reciprocal canonical hreflang for verified translated articles');

        // A category appears in the category sitemap only when it has a published
        // source article; translated category URLs must be reciprocal and use the
        // locale-specific slug rather than the Persian category slug.
        $translatedCategoryId = (int) $pdo->query(
            "SELECT id FROM mod_multilingual_categories WHERE locale = 'en' AND source_category_id = " . $sourceCategoryId . " LIMIT 1"
        )->fetchColumn();
        $pdo->prepare('INSERT INTO content_item_categories (content_item_id, category_id) VALUES (:content_id, :category_id)')
            ->execute(['content_id' => (int) $pdo->query("SELECT id FROM content_items WHERE public_id = " . $pdo->quote($articlePublicId))->fetchColumn(), 'category_id' => $sourceCategoryId]);
        $pdo->prepare('UPDATE mod_multilingual_entries SET category_id = :category_id WHERE source_content_id = :source_id AND locale = :locale')
            ->execute(['category_id' => $translatedCategoryId, 'source_id' => $articlePublicId, 'locale' => 'en']);
        $seoCategoryXml = cms_seo_sitemap_xml($pdo, ['site_url' => 'http://migration-test.example.test'], 'category');
        $seoCategoryEntries = $urlBlocks($seoCategoryXml);
        $sourceCategoryUrl = 'http://migration-test.example.test/blog/category/legacy-category/';
        $translatedCategoryUrl = 'http://migration-test.example.test/en/blog/category/legacy-category-en/';
        $assert(($seoCategoryEntries[$sourceCategoryUrl]['en'] ?? null) === $translatedCategoryUrl
            && ($seoCategoryEntries[$translatedCategoryUrl]['fa'] ?? null) === $sourceCategoryUrl,
            'core SEO category sitemap emits reciprocal hreflang for a published translated category using each locale slug');

        $translationUpdatedAtStatement = $pdo->prepare(
            "SELECT updated_at FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = 'en' AND content_type = 'article' LIMIT 1"
        );
        $translationUpdatedAtStatement->execute(['source_id' => $articlePublicId]);
        $previousTranslationUpdatedAt = $translationUpdatedAtStatement->fetchColumn();
        $pdo->prepare(
            "UPDATE mod_multilingual_entries SET updated_at = '2037-01-02 03:04:05'
             WHERE source_content_id = :source_id AND locale = 'en' AND content_type = 'article'"
        )->execute(['source_id' => $articlePublicId]);
        $seoIndexLastmodXml = cms_seo_sitemap_xml($pdo, ['site_url' => 'http://migration-test.example.test'], 'index');
        $assert(preg_match('~<loc>http://migration-test\\.example\\.test/post-sitemap\\.xml</loc>\\s*<lastmod>2037-01-02T03:04:05\\+00:00</lastmod>~', $seoIndexLastmodXml) === 1,
            'core sitemap index lastmod includes the newest published translation update');
        $assert(preg_match('~<loc>http://migration-test\\.example\\.test/category-sitemap\\.xml</loc>\\s*<lastmod>2037-01-02T03:04:05\\+00:00</lastmod>~', $seoIndexLastmodXml) === 1,
            'core category sitemap index lastmod includes the newest published translated category content update');
        $restoreTranslationUpdatedAt = $pdo->prepare(
            'UPDATE mod_multilingual_entries SET updated_at = :updated_at WHERE source_content_id = :source_id AND locale = :locale AND content_type = :content_type'
        );
        $restoreTranslationUpdatedAt->execute([
            'updated_at' => $previousTranslationUpdatedAt,
            'source_id' => $articlePublicId,
            'locale' => 'en',
            'content_type' => 'article',
        ]);

        // Exercise real translated archive pagination with more than one page.
        // Both the general archive and translated category archive must emit
        // stable page-specific canonicals and reciprocal pagination links.
        for ($archiveIndex = 1; $archiveIndex <= 13; $archiveIndex++) {
            $archivePublicId = sprintf('01JGFJJ%019d', 100 + $archiveIndex);
            $pdo->prepare(
                "INSERT INTO content_items
                    (public_id, content_type, slug, title, excerpt, status, source_json_path, source_hash, author_id, published_at)
                 VALUES (:public_id, 'article', :slug, :title, '', 'published', :source_path, :source_hash, :author_id, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL :sort_order SECOND))"
            )->execute([
                'public_id' => $archivePublicId,
                'slug' => 'archive-source-' . $archiveIndex,
                'title' => 'Archive source ' . $archiveIndex,
                'source_path' => 'fixture/archive-' . $archiveIndex . '.json',
                'source_hash' => hash('sha256', 'archive-source-' . $archiveIndex),
                'author_id' => $authorId,
                'sort_order' => $archiveIndex,
            ]);
            $pdo->prepare(
                "INSERT INTO mod_multilingual_entries
                    (source_content_id, content_type, locale, slug, title, excerpt, status, source_revision, source_hash, equivalence_verified, category_id, published_at)
                 VALUES (:source_id, 'article', 'en', :slug, :title, '', 'published', 1, :source_hash, 1, :category_id, CURRENT_TIMESTAMP)"
            )->execute([
                'source_id' => $archivePublicId,
                'slug' => 'archive-english-' . $archiveIndex,
                'title' => 'Archive English ' . $archiveIndex,
                'source_hash' => hash('sha256', 'archive-english-' . $archiveIndex),
                'category_id' => $translatedCategoryId,
            ]);
        }
        $archiveSharedSources = cms_multilingual_shared_sources($pdo);
        $archiveSharedUpsert = $pdo->prepare(
            "INSERT INTO mod_multilingual_shared (component_key, locale, source_hash, translation, status)
             VALUES (:component_key, 'en', :source_hash, :translation, 'approved')
             ON DUPLICATE KEY UPDATE source_hash = VALUES(source_hash), translation = VALUES(translation), status = 'approved'"
        );
        foreach ($archiveSharedSources as $sharedSegment) {
            $sharedTranslation = 'English';
            $sourceText = (string) ($sharedSegment['source'] ?? '');
            if (!cms_multilingual_translation_preserves_protected_tokens($sourceText, $sharedTranslation, 'en')
                || cms_multilingual_translation_is_source_copy($sourceText, $sharedTranslation, 'en')) {
                continue;
            }
            $archiveSharedUpsert->execute([
                'component_key' => (string) $sharedSegment['key'],
                'source_hash' => hash('sha256', $sourceText),
                'translation' => $sharedTranslation,
            ]);
        }
        cms_multilingual_build_archive($pdo, 'en');
        $archiveRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'akampack' . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . 'blog';
        $archivePageOne = (string) file_get_contents($archiveRoot . DIRECTORY_SEPARATOR . 'index.html');
        $archivePageTwo = (string) file_get_contents($archiveRoot . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . '2' . DIRECTORY_SEPARATOR . 'index.html');
        $archiveSwitcher = '';
        if (preg_match('~<!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_START-->(.*?)<!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_END-->~s', $archivePageOne, $archiveSwitcherMatch) === 1) {
            $archiveSwitcher = $archiveSwitcherMatch[1];
        }
        $assert(str_contains($archiveSwitcher, '>Persian</a>')
            && !str_contains($archiveSwitcher, '>فارسی</a>'),
            'English archive stores its page-specific Persian language link in the switcher payload for shared-header composition');
        $assert(str_contains($archivePageOne, 'rel="next" href="/en/blog/page/2/"')
            && str_contains($archivePageTwo, 'rel="prev" href="/en/blog/"')
            && str_contains($archivePageTwo, 'rel="canonical" href="http://migration-test.example.test/en/blog/page/2/"'),
            'translated article archive pagination renders page-two canonical and reciprocal previous/next links');
        $categoryArchiveRoot = $archiveRoot . DIRECTORY_SEPARATOR . 'category' . DIRECTORY_SEPARATOR . 'legacy-category-en';
        $categoryArchivePageTwo = (string) file_get_contents($categoryArchiveRoot . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . '2' . DIRECTORY_SEPARATOR . 'index.html');
        $assert(str_contains($categoryArchivePageTwo, 'rel="canonical" href="http://migration-test.example.test/en/blog/category/legacy-category-en/page/2/"')
            && str_contains($categoryArchivePageTwo, 'rel="prev" href="/en/blog/category/legacy-category-en/"'),
            'translated category archive pagination renders locale-specific page-two canonical and previous link');
        $assert(str_contains($archivePageTwo, 'href="http://migration-test.example.test/blog/page/2/"'),
            'translated general archive page two links directly to the existing Persian page two');
        $assert(!str_contains($categoryArchivePageTwo, 'href="http://migration-test.example.test/blog/category/legacy-category/page/2/"'),
            'translated category page two omits the Persian switcher destination when the source category has no page two');

        $pdo->exec("UPDATE mod_multilingual_entries SET status = 'draft' WHERE locale = 'en' AND slug LIKE 'archive-english-%'");
        cms_multilingual_build_archive($pdo, 'en');
        $assert(!file_exists($archiveRoot . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . '2' . DIRECTORY_SEPARATOR . 'index.html')
            && !is_dir($archiveRoot . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . '2'),
            'reducing published article count prunes obsolete translated archive page-two output');
        $assert(!file_exists($categoryArchiveRoot . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . '2' . DIRECTORY_SEPARATOR . 'index.html')
            && !is_dir($categoryArchiveRoot . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . '2'),
            'reducing published category article count prunes obsolete translated category page-two output');
        $pdo->exec(
            "DELETE e FROM mod_multilingual_entries e
             INNER JOIN content_items c ON c.public_id = e.source_content_id
             WHERE c.slug LIKE 'archive-source-%'"
        );
        $pdo->exec("DELETE FROM content_items WHERE slug LIKE 'archive-source-%'");

        // Draft or unverified translations and noindex locales must never leak into
        // public sitemap URLs or hreflang alternates.
        $pdo->exec("UPDATE mod_multilingual_entries SET status = 'draft' WHERE source_content_id = " . $pdo->quote($articlePublicId) . " AND locale = 'en'");
        cms_multilingual_build_sitemap($pdo);
        $draftSitemap = (string) file_get_contents($sitemapFile);
        $draftParsed = $urlBlocks($draftSitemap);
        $assert(!isset($draftParsed[$translatedArticleUrl])
            && !isset($draftParsed[$sourceArticleUrl]['en']),
            'draft translations are excluded from sitemap locations and hreflang alternates');
        $pdo->exec("UPDATE mod_multilingual_entries SET status = 'published', equivalence_verified = 0 WHERE source_content_id = " . $pdo->quote($articlePublicId) . " AND locale = 'en'");
        cms_multilingual_build_sitemap($pdo);
        $unverifiedSitemap = (string) file_get_contents($sitemapFile);
        $unverifiedParsed = $urlBlocks($unverifiedSitemap);
        $assert(!isset($unverifiedParsed[$translatedArticleUrl])
            && !isset($unverifiedParsed[$sourceArticleUrl]['en']),
            'unverified translations are excluded from sitemap locations and hreflang alternates');
        $pdo->exec("UPDATE mod_multilingual_entries SET equivalence_verified = 1 WHERE source_content_id = " . $pdo->quote($articlePublicId) . " AND locale = 'en'");
        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'noindex,follow' WHERE locale = 'en'");
        cms_multilingual_build_sitemap($pdo);
        $noindexSitemap = (string) file_get_contents($sitemapFile);
        $noindexParsed = $urlBlocks($noindexSitemap);
        $assert(!isset($noindexParsed[$translatedArticleUrl])
            && !isset($noindexParsed[$sourceArticleUrl]['en']),
            'noindex locales are excluded from sitemap locations and hreflang alternates');
        $coreNoindexSitemap = $urlBlocks(cms_seo_sitemap_xml(
            $pdo,
            ['site_url' => 'http://migration-test.example.test'],
            'post'
        ));
        $assert(!isset($coreNoindexSitemap[$translatedArticleUrl])
            && !isset($coreNoindexSitemap[$sourceArticleUrl]['en']),
            'core SEO post sitemap also excludes noindex locale URLs and hreflang alternates');
        $noindexSourceDocument = cms_multilingual_build_document(
            $pdo, 'fa', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
            '/article/source-guide/', 'article', $articlePublicId, 'index,follow'
        );
        $noindexEnglishDocument = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'English guide', '', '<p>English text</p>',
            '/en/article/ready-guide-en/', 'article', $articlePublicId, 'noindex,follow'
        );
        $assert(!str_contains($noindexSourceDocument, '<link rel="alternate" hreflang="en"')
            && str_contains($noindexSourceDocument, 'href="/en/article/guide-english/"')
            && !str_contains($noindexEnglishDocument, '<link rel="alternate" hreflang=')
            && str_contains($noindexEnglishDocument, 'public-language-switcher'),
            'noindex translated pages remain available in the user switcher but are excluded from every document hreflang set');

        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'index,follow' WHERE locale = 'en'");
        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'noindex,follow' WHERE locale = 'fa'");
        $noindexSourceDocument = cms_multilingual_build_document(
            $pdo, 'fa', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
            '/article/source-guide/', 'article', $articlePublicId, 'noindex,follow'
        );
        $indexableEnglishDocument = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'English guide', '', '<p>English text</p>',
            '/en/article/ready-guide-en/', 'article', $articlePublicId, 'index,follow'
        );
        $assert(!str_contains($noindexSourceDocument, '<link rel="alternate" hreflang=')
            && str_contains($noindexSourceDocument, 'public-language-switcher')
            && !str_contains($indexableEnglishDocument, '<link rel="alternate" hreflang="fa"')
            && !str_contains($indexableEnglishDocument, '<link rel="alternate" hreflang="x-default"')
            && str_contains($indexableEnglishDocument, '<link rel="alternate" hreflang="en"'),
            'a noindex Persian source is omitted from translated hreflang and x-default while indexable locale peers remain linked; robots='
                . json_encode($pdo->query("SELECT locale, robots, is_enabled FROM mod_multilingual_languages ORDER BY locale")->fetchAll(PDO::FETCH_ASSOC))
                . '; alternate-tags=' . implode('|', preg_grep('/<link rel="alternate"/', preg_split('/(?=<link)/', $indexableEnglishDocument) ?: [])));
        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'index,follow' WHERE locale = 'fa'");
        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'noindex,follow' WHERE locale = 'en'");
        $noindexEnglishArchive = cms_multilingual_build_document(
            $pdo, 'fa', 'rtl', 'بلاگ', '', '<p>آرشیو فارسی</p>',
            '/blog/', 'article', '', 'index,follow', ['page' => 1]
        );
        $noindexCurrentArchive = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'Articles', '', '<p>English archive</p>',
            '/en/blog/', 'article', '', 'noindex,follow', ['page' => 1]
        );
        $assert(!str_contains($noindexEnglishArchive, '<link rel="alternate" hreflang="en"')
            && str_contains($noindexEnglishArchive, 'href="http://migration-test.example.test/en/blog/"')
            && !str_contains($noindexCurrentArchive, '<link rel="alternate" hreflang=')
            && str_contains($noindexCurrentArchive, 'public-language-switcher'),
            'noindex archive locales stay in navigation but never enter archive hreflang sets');

        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'noindex,follow' WHERE locale = 'fa'");
        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'index,follow' WHERE locale = 'en'");
        $noindexSourceArchive = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'Articles', '', '<p>English archive</p>',
            '/en/blog/', 'article', '', 'index,follow', ['page' => 1]
        );
        $assert(!str_contains($noindexSourceArchive, '<link rel="alternate" hreflang="fa"')
            && !str_contains($noindexSourceArchive, '<link rel="alternate" hreflang="x-default"')
            && str_contains($noindexSourceArchive, '<link rel="alternate" hreflang="en"')
            && str_contains($noindexSourceArchive, 'href="http://migration-test.example.test/blog/"'),
            'noindex Persian archive source is excluded from hreflang and x-default while its navigation link remains');

        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'index,follow' WHERE locale = 'fa'");
        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'index,follow' WHERE locale = 'en'");
        $pdo->exec("UPDATE content_items SET status = 'draft' WHERE public_id = " . $pdo->quote($articlePublicId));
        cms_multilingual_build_sitemap($pdo);
        $unpublishedSourceSitemap = (string) file_get_contents($sitemapFile);
        $assert(!str_contains($unpublishedSourceSitemap, $sourceArticleUrl)
            && !str_contains($unpublishedSourceSitemap, $translatedArticleUrl),
            'translations of an unpublished source article are excluded from the sitemap');
        $pdo->exec("UPDATE content_items SET status = 'published' WHERE public_id = " . $pdo->quote($articlePublicId));
        $withdrawPublicId = '01JGFJJ0000000000000000004';
        $withdrawSuffix = substr(hash('sha256', $uuid()), 0, 10);
        $withdrawSlugs = [
            'fa' => 'withdrawal-fa-' . $withdrawSuffix,
            'en' => 'withdrawal-en-' . $withdrawSuffix,
            'ar' => 'withdrawal-ar-' . $withdrawSuffix,
        ];
        $withdrawHash = str_repeat('e', 64);
        $withdrawSourcePath = 'published/fa/' . $withdrawSlugs['fa'] . '/index.html';
        $withdrawSourceFile = $project . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $withdrawSourcePath);
        $withdrawRedirectPaths = [];
        foreach (array_keys($withdrawSlugs) as $locale) {
            $temporaryArtifactDirectories[] = $publishedPath . DIRECTORY_SEPARATOR . $locale;
            $temporaryArtifactDirectories[] = $publishedPath . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . 'article';
        }
        foreach ($withdrawSlugs as $locale => $slug) {
            $redirectPath = $publishedPath . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . '_redirects.html';
            if (is_link($redirectPath)) throw new RuntimeException('Refusing to overwrite a symlinked locale redirect artifact.');
            if (!array_key_exists($redirectPath, $artifactSnapshots)) {
                $artifactSnapshots[$redirectPath] = is_file($redirectPath)
                    ? ['content' => (string) file_get_contents($redirectPath), 'mode' => fileperms($redirectPath) & 0777]
                    : null;
            }
            $outputPath = 'published/' . $locale . '/' . $slug . '/index.html';
            $outputFile = $project . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $outputPath);
            if (is_link($outputFile) || file_exists($outputFile)) {
                throw new RuntimeException('Refusing to overwrite an existing withdrawal fixture output.');
            }
            $artifactSnapshots[$outputFile] = null;
            $temporaryArtifactDirectories[] = dirname($outputFile);
            $outputDirectory = dirname($outputFile);
            if (!is_dir($outputDirectory) && !mkdir($outputDirectory, 0755, true) && !is_dir($outputDirectory)) {
                throw new RuntimeException('Could not create withdrawal fixture output directory.');
            }
            $outputHtml = '<!doctype html><html lang="' . $locale . '"><head><meta name="robots" content="index,follow"></head><body>withdrawal fixture</body></html>';
            if (file_put_contents($outputFile, $outputHtml, LOCK_EX) === false) {
                throw new RuntimeException('Could not write withdrawal fixture output.');
            }
            $withdrawRedirectPaths[$locale] = $redirectPath;
            if ($locale !== 'fa') {
                $insertTranslation = $pdo->prepare(
                    "INSERT INTO mod_multilingual_entries
                        (source_content_id, content_type, locale, slug, title, status, html_path, html_hash,
                         source_revision, source_hash, equivalence_verified, published_at)
                     VALUES (:source_id, 'article', :locale, :slug, :title, 'published', :html_path, :html_hash,
                             1, :source_hash, 1, CURRENT_TIMESTAMP)"
                );
                $insertTranslation->execute([
                    'source_id' => $withdrawPublicId,
                    'locale' => $locale,
                    'slug' => $slug,
                    'title' => 'Withdrawal fixture ' . $locale,
                    'html_path' => $outputPath,
                    'html_hash' => hash('sha256', $outputHtml),
                    'source_hash' => $withdrawHash,
                ]);
            }
        }
        $pdo->prepare(
            "INSERT INTO content_items
                (public_id, content_type, slug, title, excerpt, status, source_json_path, source_hash, author_id, published_at)
             VALUES (:public_id, 'article', :slug, 'Withdrawal fixture', '', 'published', 'fixture/withdrawal.json', :source_hash, :author_id, CURRENT_TIMESTAMP)"
        )->execute([
            'public_id' => $withdrawPublicId,
            'slug' => $withdrawSlugs['fa'],
            'source_hash' => $withdrawHash,
            'author_id' => $authorId,
        ]);
        $pdo->prepare(
            "INSERT INTO mod_multilingual_source_outputs
                (output_key, source_content_id, content_type, source_hash, html_path, html_hash)
             VALUES (:output_key, :source_id, 'article', :source_hash, :html_path, :html_hash)"
        )->execute([
            'output_key' => 'entry:' . $withdrawPublicId,
            'source_id' => $withdrawPublicId,
            'source_hash' => $withdrawHash,
            'html_path' => $withdrawSourcePath,
            'html_hash' => hash_file('sha256', $withdrawSourceFile),
        ]);
        $pdo->exec("UPDATE content_items SET status = 'draft' WHERE public_id = " . $pdo->quote($withdrawPublicId));
        $assert(cms_multilingual_build_source_entry($pdo, $withdrawPublicId),
            'unpublishing a source rebuilds its Persian output into a withdrawn state');
        $assert((int) $pdo->query("SELECT COUNT(*) FROM mod_multilingual_source_outputs WHERE output_key = " . $pdo->quote('entry:' . $withdrawPublicId))->fetchColumn() === 0,
            'unpublishing removes the source-output registry entry after deleting the Persian HTML file');
        foreach (['en', 'ar'] as $locale) {
            $translationQuery = $pdo->prepare(
                'SELECT * FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = :locale LIMIT 1'
            );
            $translationQuery->execute(['source_id' => $withdrawPublicId, 'locale' => $locale]);
            $translation = $translationQuery->fetch(PDO::FETCH_ASSOC);
            $assert(is_array($translation), 'unpublishing a source retains the locale record until the purge queue processes it');
            cms_multilingual_purge_deleted_source($pdo, $withdrawPublicId, $locale);
            $assert(!is_file($project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $locale
                    . DIRECTORY_SEPARATOR . 'article' . DIRECTORY_SEPARATOR . $withdrawSlugs[$locale] . DIRECTORY_SEPARATOR . 'index.html')
                && (int) $pdo->query("SELECT COUNT(*) FROM mod_multilingual_entries WHERE source_content_id = " . $pdo->quote($withdrawPublicId) . " AND locale = " . $pdo->quote($locale))->fetchColumn() === 0,
                'unpublishing a source removes the locale HTML and its active database mapping for ' . $locale);
        }
        $withdrawSitemap = (string) file_get_contents($project . DIRECTORY_SEPARATOR . cms_multilingual_build_sitemap($pdo));
        $withdrawUrls = [
            'fa' => 'http://migration-test.example.test/' . rawurlencode($withdrawSlugs['fa']) . '/',
            'en' => 'http://migration-test.example.test/en/' . rawurlencode($withdrawSlugs['en']) . '/',
            'ar' => 'http://migration-test.example.test/ar/' . rawurlencode($withdrawSlugs['ar']) . '/',
        ];
        foreach ($withdrawUrls as $locale => $url) {
            $redirects = is_file($withdrawRedirectPaths[$locale])
                ? json_decode((string) file_get_contents($withdrawRedirectPaths[$locale]), true)
                : null;
            $redirectKey = 'article:' . $withdrawSlugs[$locale];
            $outputPath = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $locale
                . DIRECTORY_SEPARATOR . 'article' . DIRECTORY_SEPARATOR . $withdrawSlugs[$locale] . DIRECTORY_SEPARATOR . 'index.html';
            $assert(!is_file($outputPath)
                && is_array($redirects)
                && (int) ($redirects[$redirectKey]['status'] ?? 0) === 410
                && !str_contains($withdrawSitemap, $url),
                'unpublishing removes the ' . $locale . ' HTML output, records a 410 slug and excludes its URL from sitemap');
        }
        $withdrawalState = $pdo->prepare(
            "SELECT status, equivalence_verified FROM mod_multilingual_entries
             WHERE source_content_id = :source_id AND locale = :locale"
        );
        foreach (['en', 'ar'] as $locale) {
            $withdrawalState->execute(['source_id' => $withdrawPublicId, 'locale' => $locale]);
            $state = $withdrawalState->fetch(PDO::FETCH_ASSOC);
            $assert($state === false,
                'unpublished source removes its ' . $locale . ' translation mapping after local HTML purge; GitHub artifact sync removes the remote file');
        }
        $pdo->prepare('DELETE FROM mod_multilingual_entries WHERE source_content_id = :source_id')
            ->execute(['source_id' => $withdrawPublicId]);
        $pdo->prepare('DELETE FROM mod_multilingual_source_outputs WHERE output_key = :output_key')
            ->execute(['output_key' => 'entry:' . $withdrawPublicId]);
        $pdo->prepare('DELETE FROM content_items WHERE public_id = :source_id')
            ->execute(['source_id' => $withdrawPublicId]);
        $deleteFixtureId = '01JGFJJ0000000000000000005';
        $deleteSuffix = substr(hash('sha256', $uuid()), 0, 10);
        $deleteSourceSlug = 'deleted-source-' . $deleteSuffix;
        $deleteEnglishSlug = 'deleted-translation-' . $deleteSuffix;
        $deleteSourcePath = 'published/fa/' . $deleteSourceSlug . '/index.html';
        $deleteEnglishPath = 'published/en/' . $deleteEnglishSlug . '/index.html';
        $deleteSourceFile = $project . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $deleteSourcePath);
        $deleteEnglishFile = $project . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $deleteEnglishPath);
        $deletePrivateRoot = $private . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'multilingual'
            . DIRECTORY_SEPARATOR . 'translations' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . 'article';
        $deleteBodyPath = 'modules/multilingual/translations/en/article/' . $deleteEnglishSlug . '.html';
        $deletePendingBodyPath = 'modules/multilingual/translations/en/article/' . $deleteEnglishSlug . '-pending.html';
        $deleteBodyFile = $private . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $deleteBodyPath);
        $deletePendingBodyFile = $private . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $deletePendingBodyPath);
        $deleteBodyHtml = '<p>private translated body fixture</p>';
        $deletePendingBodyHtml = '<p>pending translated body fixture</p>';
        $deletePublicFiles = [
            'fa' => $deleteSourceFile,
            'en' => $deleteEnglishFile,
        ];
        foreach (['fa', 'en'] as $locale) {
            $temporaryArtifactDirectories[] = $publishedPath . DIRECTORY_SEPARATOR . $locale;
            $temporaryArtifactDirectories[] = $publishedPath . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . 'article';
        }
        foreach ($deletePublicFiles as $locale => $outputFile) {
            $redirectPath = $publishedPath . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . '_redirects.html';
            if (is_link($redirectPath)) throw new RuntimeException('Refusing to overwrite a symlinked deleted-source redirect artifact.');
            if (!array_key_exists($redirectPath, $artifactSnapshots)) {
                $artifactSnapshots[$redirectPath] = is_file($redirectPath)
                    ? ['content' => (string) file_get_contents($redirectPath), 'mode' => fileperms($redirectPath) & 0777]
                    : null;
            }
            if (is_link($outputFile) || file_exists($outputFile)) {
                throw new RuntimeException('Refusing to overwrite an existing deleted-source fixture output.');
            }
            $artifactSnapshots[$outputFile] = null;
            $temporaryArtifactDirectories[] = dirname($outputFile);
            $outputDirectory = dirname($outputFile);
            if (!is_dir($outputDirectory) && !mkdir($outputDirectory, 0755, true) && !is_dir($outputDirectory)) {
                throw new RuntimeException('Could not create deleted-source public output directory.');
            }
            if (file_put_contents($outputFile, '<!doctype html><html><body>deleted fixture</body></html>', LOCK_EX) === false) {
                throw new RuntimeException('Could not write deleted-source public output.');
            }
        }
        if (!is_dir($deletePrivateRoot) && !mkdir($deletePrivateRoot, 0700, true) && !is_dir($deletePrivateRoot)) {
            throw new RuntimeException('Could not create deleted-source private translation directory.');
        }
        if (file_put_contents($deleteBodyFile, $deleteBodyHtml, LOCK_EX) === false
            || file_put_contents($deletePendingBodyFile, $deletePendingBodyHtml, LOCK_EX) === false) {
            throw new RuntimeException('Could not write deleted-source private translation fixtures.');
        }
        $pdo->prepare(
            "INSERT INTO content_items
                (public_id, content_type, slug, title, excerpt, status, source_json_path, source_hash, author_id, published_at)
             VALUES (:public_id, 'article', :slug, 'Deleted source fixture', '', 'published', 'fixture/deleted-source.json', :source_hash, :author_id, CURRENT_TIMESTAMP)"
        )->execute([
            'public_id' => $deleteFixtureId,
            'slug' => $deleteSourceSlug,
            'source_hash' => str_repeat('f', 64),
            'author_id' => $authorId,
        ]);
        $pdo->prepare(
            "INSERT INTO mod_multilingual_entries
                (source_content_id, content_type, locale, slug, title, status, html_path, html_hash,
                 body_html_path, pending_body_html_path,
                 source_revision, source_hash, equivalence_verified, published_at)
             VALUES (:source_id, 'article', 'en', :slug, 'Deleted translation fixture', 'published',
                     :html_path, :html_hash, :body_path, :pending_body_path,
                     1, :source_hash, 1, CURRENT_TIMESTAMP)"
        )->execute([
            'source_id' => $deleteFixtureId,
            'slug' => $deleteEnglishSlug,
            'html_path' => 'published/en/' . $deleteEnglishSlug . '/index.html',
            'html_hash' => hash_file('sha256', $deleteEnglishFile),
            'body_path' => $deleteBodyPath,
            'pending_body_path' => $deletePendingBodyPath,
            'source_hash' => str_repeat('f', 64),
        ]);
        $pdo->prepare(
            "INSERT INTO mod_multilingual_source_outputs
                (output_key, source_content_id, source_hash, html_path, html_hash)
             VALUES (:output_key, :source_id, :source_hash, :html_path, :html_hash)"
        )->execute([
            'output_key' => 'entry:' . $deleteFixtureId,
            'source_id' => $deleteFixtureId,
            'source_hash' => str_repeat('f', 64),
            'html_path' => $deleteSourcePath,
            'html_hash' => hash_file('sha256', $deleteSourceFile),
        ]);
        $pdo->exec("UPDATE mod_multilingual_languages SET is_enabled = 0 WHERE locale = 'en'");
        $pdo->beginTransaction();
        cms_multilingual_queue_deleted_source($pdo, $deleteFixtureId);
        $pdo->prepare('DELETE FROM content_items WHERE public_id = :source_id')
            ->execute(['source_id' => $deleteFixtureId]);
        $pdo->commit();
        $disabledDeleteQueue = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_build_queue
             WHERE target_type = 'entry' AND target_key = :source_id
               AND locale = 'en' AND reason = 'source-deleted' AND status = 'pending'"
        );
        $disabledDeleteQueue->execute(['source_id' => $deleteFixtureId]);
        $assert((int) $disabledDeleteQueue->fetchColumn() === 1,
            'deleting a source queues cleanup for its disabled translated locale');
        cms_multilingual_purge_deleted_source($pdo, $deleteFixtureId, 'fa');
        cms_multilingual_purge_deleted_source($pdo, $deleteFixtureId, 'en');
        $deletedTranslationCount = $pdo->prepare(
            'SELECT COUNT(*) FROM mod_multilingual_entries WHERE source_content_id = :source_id'
        );
        $deletedTranslationCount->execute(['source_id' => $deleteFixtureId]);
        $deletedSourceOutputCount = $pdo->prepare(
            'SELECT COUNT(*) FROM mod_multilingual_source_outputs WHERE output_key = :output_key'
        );
        $deletedSourceOutputCount->execute(['output_key' => 'entry:' . $deleteFixtureId]);
        $deleteRedirects = [];
        foreach (['fa' => $deleteSourceSlug, 'en' => $deleteEnglishSlug] as $locale => $slug) {
            $redirectPath = $publishedPath . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . '_redirects.html';
            $redirectData = is_file($redirectPath) ? json_decode((string) file_get_contents($redirectPath), true) : null;
            $deleteRedirects[$locale] = is_array($redirectData)
                && (int) ($redirectData['article:' . $slug]['status'] ?? 0) === 410;
        }
        $deleteCleanupChecks = [
            'fa_public_removed' => !is_file($deleteSourceFile),
            'en_public_removed' => !is_file($deleteEnglishFile),
            'en_body_removed' => !is_file($deleteBodyFile),
            'en_pending_body_removed' => !is_file($deletePendingBodyFile),
            'translation_rows_removed' => (int) $deletedTranslationCount->fetchColumn() === 0,
            'source_output_removed' => (int) $deletedSourceOutputCount->fetchColumn() === 0,
            'fa_410_written' => $deleteRedirects['fa'],
            'en_410_written' => $deleteRedirects['en'],
        ];
        $assert(!in_array(false, $deleteCleanupChecks, true),
            'deleting a source cleanup results: ' . json_encode($deleteCleanupChecks, JSON_UNESCAPED_SLASHES));
        $pdo->prepare(
            "DELETE FROM mod_multilingual_build_queue
             WHERE (target_type = 'entry' AND target_key = :source_id)
                OR (target_type = 'site' AND target_key = 'source-chrome' AND reason = 'source-deleted')"
        )->execute(['source_id' => $deleteFixtureId]);
        $pdo->exec("UPDATE mod_multilingual_languages SET is_enabled = 1 WHERE locale = 'en'");
        $pdo->exec("UPDATE mod_multilingual_entries SET status = 'draft' WHERE source_content_id = " . $pdo->quote($homepagePublicId) . " AND locale = 'en'");
        cms_multilingual_build_sitemap($pdo);
        $missingHomepageTranslationSitemap = (string) file_get_contents($sitemapFile);
        $missingHomepageParsed = $urlBlocks($missingHomepageTranslationSitemap);
        $assert(!isset($missingHomepageParsed['http://migration-test.example.test/en/'])
            && isset($missingHomepageParsed['http://migration-test.example.test/en/blog/']),
            'a locale without a published verified selected-homepage translation omits its locale root but retains its valid translated article archive; sitemap locations: ' . implode(' | ', array_keys($missingHomepageParsed)));
        $seoMissingHomepageEntries = $urlBlocks(cms_seo_sitemap_xml(
            $pdo,
            ['site_url' => 'http://migration-test.example.test'],
            'page'
        ));
        $assert(!isset($seoMissingHomepageEntries['http://migration-test.example.test/en/']),
            'core SEO sitemap also omits a locale root when the selected homepage translation is not published and verified');
        $pdo->exec("UPDATE mod_multilingual_entries SET status = 'published' WHERE source_content_id = " . $pdo->quote($homepagePublicId) . " AND locale = 'en'");

        // Exercise real language-setting transitions, not only the pure prefix-map helper.
        $languageSettings = [
            'locale' => 'en',
            'url_prefix' => 'eng',
            'native_name' => 'English',
            'english_name' => 'English',
            'direction' => 'ltr',
            'robots' => 'index,follow',
            'enabled' => true,
        ];
        cms_multilingual_save_language($pdo, $languageSettings);
        $localeMapPath = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'locale-map.html';
        $localeRedirectsPath = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'locale-redirects.html';
        $localePendingPath = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'locale-pending.html';
        $localeMap = json_decode((string) file_get_contents($localeMapPath), true);
        $localePending = json_decode((string) file_get_contents($localePendingPath), true);
        $localeReadiness = $pdo->query("SELECT is_public_ready FROM mod_multilingual_languages WHERE locale = 'en'")->fetchColumn();
        $assert((int) $localeReadiness === 0 && !isset($localeMap['eng'])
            && ($localePending['eng'] ?? null) === 'en'
            && ($localePending['en'] ?? null) === 'en'
            && !is_file($localeRedirectsPath),
            'changing a locale prefix keeps its new route and old-prefix redirect unpublished but marks both as temporarily pending');
        $renamedSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $renamedArticleUrl = 'http://migration-test.example.test/eng/article/ready-guide-en/';
        $assert(!isset($renamedSitemap[$renamedArticleUrl]),
            'renaming an unready locale prefix does not expose translated sitemap locations prematurely');
        // Subsequent redirect and sitemap assertions use a ready locale fixture.
        $pdo->exec("UPDATE mod_multilingual_languages SET is_public_ready = 1 WHERE locale = 'en'");
        cms_multilingual_build_locale_map($pdo);
        cms_multilingual_build_sitemap($pdo);
        $localeMap = json_decode((string) file_get_contents($localeMapPath), true);
        $localeRedirects = json_decode((string) file_get_contents($localeRedirectsPath), true);
        $localePendingAfterReady = is_file($localePendingPath)
            ? json_decode((string) file_get_contents($localePendingPath), true) : [];
        $renamedSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $assert(($localeMap['eng'] ?? null) === 'en'
            && !isset($localeMap['en'])
            && !isset($localePendingAfterReady['eng'])
            && !isset($localePendingAfterReady['en'])
            && ($localeRedirects['en'] ?? null) === 'eng'
            && isset($renamedSitemap[$renamedArticleUrl])
            && ($renamedSitemap[$sourceArticleUrl]['en'] ?? null) === $renamedArticleUrl,
            'after readiness is restored, the new prefix, old-prefix redirect and reciprocal sitemap hreflang are published together');

        // Keep one known published source untranslated so re-enabling the locale
        // exercises the private-until-complete path without relying on unrelated fixtures.
        $pdo->prepare(
            "UPDATE mod_multilingual_entries SET status = 'draft'
             WHERE source_content_id = :source_id AND locale = 'en'"
        )->execute(['source_id' => $homepagePublicId]);

        $preservedEnglishRows = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_entries WHERE locale = 'en'"
        );
        $preservedEnglishRows->execute();
        $englishRowsBeforeDisable = (int) $preservedEnglishRows->fetchColumn();
        $publishedEnglishRows = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_entries WHERE locale = 'en' AND status = 'published'"
        );
        $publishedEnglishRows->execute();
        $publishedEnglishRowsBeforeDisable = (int) $publishedEnglishRows->fetchColumn();
        $preservedEnglishSharedRows = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_shared WHERE locale = 'en'"
        );
        $preservedEnglishSharedRows->execute();
        $englishSharedRowsBeforeDisable = (int) $preservedEnglishSharedRows->fetchColumn();

        $languageSettings['enabled'] = false;
        $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
             VALUES ('site', 'disable-locale-fixture', 'en', 'test-disable-cleanup', 'pending')"
        )->execute();
        $disabledOutputDirectory = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en';
        if (!is_dir($disabledOutputDirectory)
            && !mkdir($disabledOutputDirectory, 0755, true) && !is_dir($disabledOutputDirectory)) {
            throw new RuntimeException('Could not create disabled-locale output fixture.');
        }
        $disabledOutputMarker = $disabledOutputDirectory . DIRECTORY_SEPARATOR . 'disable-fixture.html';
        if (file_put_contents($disabledOutputMarker, '<p>generated fixture</p>') === false) {
            throw new RuntimeException('Could not write disabled-locale output fixture.');
        }
        cms_multilingual_save_language($pdo, $languageSettings);
        $disabledLocaleMap = json_decode((string) file_get_contents($localeMapPath), true);
        $disabledPendingMap = is_file($localePendingPath)
            ? json_decode((string) file_get_contents($localePendingPath), true) : [];
        $disabledRedirectsExist = is_file($localeRedirectsPath);
        $disabledSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $assert(!isset($disabledLocaleMap['eng']) && !$disabledRedirectsExist
            && !isset($disabledPendingMap['eng']) && !isset($disabledPendingMap['en'])
            && !isset($disabledSitemap[$renamedArticleUrl])
            && !isset($disabledSitemap['http://migration-test.example.test/eng/']),
            'disabling a locale removes its active prefix, historical aliases and sitemap URLs');
        $pendingDisabledBuilds = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_build_queue WHERE locale = 'en'"
        );
        $pendingDisabledBuilds->execute();
        $assert((int) $pendingDisabledBuilds->fetchColumn() === 0,
            'disabling a locale clears pending and stale public-output rebuild queue rows');
        $preservedEnglishRows->execute();
        $preservedEnglishSharedRows->execute();
        $assert((int) $preservedEnglishRows->fetchColumn() === $englishRowsBeforeDisable
            && (int) $preservedEnglishSharedRows->fetchColumn() === $englishSharedRowsBeforeDisable,
            'disabling a locale preserves all SQL page/article and shared-component translations');
        $pdo->beginTransaction();
                cms_multilingual_queue_source_changes($pdo, [$articlePublicId], 'disabled-locale-check');
        cms_multilingual_queue_locale_url_rebuild($pdo, 'en');
        cms_multilingual_queue_locale_refresh($pdo, 'en');
        $disabledQueueAfterSourceChange = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_build_queue WHERE locale = 'en'"
        );
        $disabledQueueAfterSourceChange->execute();
        $assert((int) $disabledQueueAfterSourceChange->fetchColumn() === 0,
            'source edits and locale refresh helpers never enqueue public rebuild work for a disabled locale');
        cms_multilingual_queue_deleted_source($pdo, $articlePublicId);
        $disabledQueueAfterDeletion = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_build_queue
             WHERE locale = 'en' AND target_type = 'entry' AND target_key = :source_id
               AND reason = 'source-deleted' AND status = 'pending'"
        );
        $disabledQueueAfterDeletion->execute(['source_id' => $articlePublicId]);
        $assert((int) $disabledQueueAfterDeletion->fetchColumn() === 1,
            'source deletion enqueues cleanup for a disabled locale without scheduling public rebuild work');
        $pdo->rollBack();
        $assert(is_file($disabledOutputMarker)
            && is_dir($disabledOutputDirectory)
            && file_get_contents($disabledOutputMarker) === '<p>generated fixture</p>',
            'disabling a locale preserves its generated HTML files for safe re-enabling while removing public routes');
        $disabledEnglishDocument = cms_multilingual_build_document(
            $pdo, 'fa', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
            '/article/source-guide/', 'article', $articlePublicId
        );
        $assert(!str_contains($disabledEnglishDocument, 'hreflang="en"')
            && !str_contains($disabledEnglishDocument, 'href="http://migration-test.example.test/eng/'),
            'disabling a locale also removes its actual public-document hreflang and language-switcher links');

        $languageSettings['enabled'] = true;
        cms_multilingual_save_language($pdo, $languageSettings);
        $reenabledLocaleMap = json_decode((string) file_get_contents($localeMapPath), true);
        $reenabledPending = json_decode((string) file_get_contents($localePendingPath), true);
        $reenabledReadiness = $pdo->prepare('SELECT is_public_ready FROM mod_multilingual_languages WHERE locale = :locale');
        $reenabledReadiness->execute(['locale' => 'en']);
        $assert((int) $reenabledReadiness->fetchColumn() === 0
            && !isset($reenabledLocaleMap['eng'])
            && ($reenabledPending['eng'] ?? null) === 'en'
            && ($reenabledPending['en'] ?? null) === 'en'
            && !is_file($localeRedirectsPath),
            'a re-enabled locale remains absent from public routing and redirects until every translated output is rebuilt');
        $reenabledQueueStatus = cms_multilingual_locale_queue_status($pdo);
        $persianHomeHtml = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'fa' . DIRECTORY_SEPARATOR . 'index.html';
        $englishHomeHtml = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . 'index.html';
        $persianHomeBytes = is_file($persianHomeHtml) ? file_get_contents($persianHomeHtml) : false;
        $englishHomeBytes = is_file($englishHomeHtml) ? file_get_contents($englishHomeHtml) : false;
        $assert(!empty($reenabledQueueStatus['en']['is_enabled'])
            && empty($reenabledQueueStatus['en']['is_public_ready'])
            && (int) $reenabledQueueStatus['en']['build_pending'] === 0
            && !array_key_exists('translation_pending', $reenabledQueueStatus['en'])
            && is_string($persianHomeBytes) && is_string($englishHomeBytes)
            && str_contains($persianHomeBytes, 'lang="fa"')
            && str_contains($englishHomeBytes, 'lang="en"')
            && str_contains($englishHomeBytes, 'dir="ltr"')
            && str_contains($englishHomeBytes, 'rel="canonical" href="http://migration-test.example.test/en/')
            && str_contains($englishHomeBytes, 'property="og:locale" content="en"')
            && !hash_equals(hash('sha256', $persianHomeBytes), hash('sha256', $englishHomeBytes)),
            're-enabling a locale mirrors Persian HTML with locale-specific lang, dir, canonical and OG metadata without creating translation or static-build queue jobs');
        $sharedReadinessSources = cms_multilingual_shared_sources($pdo);
        $firstSharedSource = $sharedReadinessSources[0] ?? null;
        if (!is_array($firstSharedSource) || !isset($firstSharedSource['key'], $firstSharedSource['source'])) {
            throw new RuntimeException('Shared readiness test fixture has no registered source string.');
        }
        $sharedReadinessRowQuery = $pdo->prepare(
            'SELECT source_hash, translation, status FROM mod_multilingual_shared WHERE component_key = :key AND locale = :locale'
        );
        $sharedReadinessRowQuery->execute(['key' => $firstSharedSource['key'], 'locale' => 'en']);
        $sharedReadinessPrevious = $sharedReadinessRowQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($sharedReadinessPrevious)) {
            throw new RuntimeException('Shared readiness test fixture has no approved translation to temporarily remove.');
        }
        $pdo->prepare('DELETE FROM mod_multilingual_shared WHERE component_key = :key AND locale = :locale')
            ->execute(['key' => $firstSharedSource['key'], 'locale' => 'en']);
        $sharedTranslationsBlocked = !cms_multilingual_shared_translations_complete($pdo, 'en');
        cms_multilingual_finalize_locale_readiness($pdo);
        $sharedReadinessState = $pdo->query(
            "SELECT is_public_ready FROM mod_multilingual_languages WHERE locale = 'en'"
        )->fetchColumn();
        $sharedReadinessBlocked = $sharedTranslationsBlocked && (int) $sharedReadinessState === 0;
        $pdo->prepare(
            "INSERT INTO mod_multilingual_shared (component_key, locale, source_hash, translation, status)
             VALUES (:key, 'en', :source_hash, :translation, :status)
             ON DUPLICATE KEY UPDATE source_hash = VALUES(source_hash), translation = VALUES(translation), status = VALUES(status)"
        )->execute([
            'key' => $firstSharedSource['key'],
            'source_hash' => $sharedReadinessPrevious['source_hash'],
            'translation' => $sharedReadinessPrevious['translation'],
            'status' => $sharedReadinessPrevious['status'],
        ]);
        $sharedHtmlRestored = cms_multilingual_locale_shared_html_is_complete($pdo, 'en');
        $assert($sharedReadinessBlocked,
            'shared readiness keeps a re-enabled locale private when any current shared translation is missing');
        $assert($sharedHtmlRestored,
            'shared header/footer rebuild after restoring the approved translation');
        $pdo->exec("DELETE FROM mod_multilingual_build_queue WHERE target_key LIKE 'worker-recovery-probe-%' AND locale = 'en'");
        $staleProbeInsert = $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue
                (target_type, target_key, locale, reason, status, attempts, updated_at)
             VALUES ('site', :target, 'en', 'worker-recovery-test', 'processing', :attempts,
                     DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 11 MINUTE))"
        );
        $staleProbeInsert->execute(['target' => 'worker-recovery-probe-requeue', 'attempts' => 2]);
        $staleProbeInsert->execute(['target' => 'worker-recovery-probe-max-attempts', 'attempts' => 5]);
        $staleProbeInsert->execute(['target' => 'worker-recovery-probe-pending-duplicate', 'attempts' => 1]);
        $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue
                (target_type, target_key, locale, reason, status, attempts)
             VALUES ('site', 'worker-recovery-probe-pending-duplicate', 'en', 'worker-recovery-test', 'pending', 0)"
        )->execute();
        $staleProbeInsert->execute(['target' => 'worker-recovery-probe-existing-failed', 'attempts' => 5]);
        $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue
                (target_type, target_key, locale, reason, status, attempts)
             VALUES ('site', 'worker-recovery-probe-existing-failed', 'en', 'worker-recovery-test', 'failed', 5)"
        )->execute();
        $staleRecoveryResult = cms_multilingual_with_build_lock(
            static fn (): array => cms_multilingual_recover_stale_build_jobs($pdo)
        );
        $staleProbeRows = $pdo->query(
            "SELECT target_key, status FROM mod_multilingual_build_queue
             WHERE target_key LIKE 'worker-recovery-probe-%' AND locale = 'en'"
        )->fetchAll(PDO::FETCH_ASSOC);
        $staleProbeStates = [];
        foreach ($staleProbeRows as $staleProbeRow) {
            $staleProbeStates[(string) $staleProbeRow['target_key']][(string) $staleProbeRow['status']] = true;
        }
        $assert(isset($staleProbeStates['worker-recovery-probe-requeue']['pending'])
            && isset($staleProbeStates['worker-recovery-probe-max-attempts']['failed'])
            && isset($staleProbeStates['worker-recovery-probe-pending-duplicate']['failed'])
            && isset($staleProbeStates['worker-recovery-probe-pending-duplicate']['pending'])
            && isset($staleProbeStates['worker-recovery-probe-existing-failed']['failed'])
            && !isset($staleProbeStates['worker-recovery-probe-existing-failed']['processing'])
            && (int) ($staleRecoveryResult['requeued'] ?? 0) >= 1
            && (int) ($staleRecoveryResult['failed'] ?? 0) >= 3,
            'a stopped worker requeues recoverable jobs but fails exhausted or superseded processing rows without losing the newer pending job');
        $pdo->exec("DELETE FROM mod_multilingual_build_queue WHERE target_key LIKE 'worker-recovery-probe-%' AND locale = 'en'");
        $legacyJobsAfterRecovery = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_translation_jobs'")->fetchColumn();
        $legacyMemoryAfterRecovery = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_segment_memory'")->fetchColumn();
        $assert($legacyJobsAfterRecovery === false && $legacyMemoryAfterRecovery === false,
            'worker recovery and locale readiness do not recreate retired JSON/provider storage');

        $reenabledSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $assert(!isset($reenabledSitemap[$renamedArticleUrl])
            && cms_multilingual_finalize_locale_readiness($pdo) === 0,
            'an unready locale is excluded from sitemap and cannot finalize while translations or output jobs remain');
        $reactivatedBuilds = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_build_queue
             WHERE locale = 'en' AND target_type = 'entry' AND status = 'pending'"
        );
        $reactivatedBuilds->execute();
        $persianHomeBytes = is_file($persianHomeHtml) ? file_get_contents($persianHomeHtml) : false;
        $englishHomeBytes = is_file($englishHomeHtml) ? file_get_contents($englishHomeHtml) : false;
        $assert((int) $reactivatedBuilds->fetchColumn() === 0
            && is_string($persianHomeBytes) && is_string($englishHomeBytes)
            && str_contains($persianHomeBytes, 'lang="fa"')
            && str_contains($englishHomeBytes, 'lang="en"')
            && str_contains($englishHomeBytes, 'dir="ltr"')
            && str_contains($englishHomeBytes, 'rel="canonical" href="http://migration-test.example.test/en/')
            && str_contains($englishHomeBytes, 'property="og:locale" content="en"')
            && !hash_equals(hash('sha256', $persianHomeBytes), hash('sha256', $englishHomeBytes)),
            're-enabling a locale copies the complete Persian HTML tree with locale-specific SEO metadata and without translated rebuild jobs');
        $pdo->prepare(
            "UPDATE mod_multilingual_entries SET status = 'published'
             WHERE source_content_id = :source_id AND locale = 'en'"
        )->execute(['source_id' => $homepagePublicId]);
        // Subsequent sitemap and slug-edit fixtures exercise an already-ready locale;
        // the production readiness transition is covered by the assertions above.
        $pdo->prepare("UPDATE mod_multilingual_languages SET is_public_ready = 1 WHERE locale = 'en'")->execute();
        cms_multilingual_build_locale_map($pdo);
        cms_multilingual_build_sitemap($pdo);

        // A later source revision must revive completed or failed queue rows.
        $pdo->beginTransaction();
        $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status, attempts)
             VALUES ('entry', :source_id, 'fa', 'previous-source-revision', 'done', 4),
                    ('entry', :source_id, 'en', 'previous-source-revision', 'done', 4)
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'done',
                 attempts = 4, updated_at = CURRENT_TIMESTAMP"
        )->execute(['source_id' => $articlePublicId]);
        cms_multilingual_queue_source_changes($pdo, [$articlePublicId], 'queue-retry-regression');
        $revivedQueue = $pdo->prepare(
            "SELECT locale, status, attempts FROM mod_multilingual_build_queue
             WHERE target_type = 'entry' AND target_key = :source_id
               AND locale IN ('fa', 'en') AND status = 'pending' ORDER BY locale"
        );
        $revivedQueue->execute(['source_id' => $articlePublicId]);
        $revivedRows = $revivedQueue->fetchAll(PDO::FETCH_ASSOC);
        $assert(count($revivedRows) === 2
            && count(array_filter($revivedRows, static fn (array $row): bool =>
                $row['status'] === 'pending' && (int) $row['attempts'] === 0
            )) === 2,
            'a new source revision resets completed locale rebuild jobs to pending with a fresh retry budget');
        $pdo->rollBack();

        $redirectFixtureRoot = $private . DIRECTORY_SEPARATOR . 'multilingual-redirect-fixture';
        if (!mkdir($redirectFixtureRoot, 0700, true)) {
            throw new RuntimeException('Could not create isolated multilingual redirect fixture.');
        }
        cms_multilingual_record_slug_redirect($redirectFixtureRoot, 'en', 'article', 'alpha-guide', 'beta-guide', 302);
        cms_multilingual_record_slug_redirect($redirectFixtureRoot, 'en', 'article', 'beta-guide', 'gamma-guide', 301);
        $redirectFixturePath = $redirectFixtureRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . '_redirects.html';
        $redirectFixture = json_decode((string) file_get_contents($redirectFixturePath), true);
        $assert(($redirectFixture['article:alpha-guide']['status'] ?? null) === 302
            && ($redirectFixture['article:alpha-guide']['slug'] ?? null) === 'gamma-guide'
            && ($redirectFixture['article:beta-guide']['status'] ?? null) === 301
            && ($redirectFixture['article:beta-guide']['slug'] ?? null) === 'gamma-guide',
            'real multilingual slug changes flatten historical redirect chains while preserving each original status');
        cms_multilingual_record_slug_redirect($redirectFixtureRoot, 'en', 'article', 'gamma-guide', null, 410);
        $goneFixture = json_decode((string) file_get_contents($redirectFixturePath), true);
        $assert(($goneFixture['article:gamma-guide']['status'] ?? null) === 410
            && !isset($goneFixture['article:gamma-guide']['slug'])
            && ($goneFixture['article:alpha-guide']['status'] ?? null) === 302
            && ($goneFixture['article:alpha-guide']['slug'] ?? null) === 'gamma-guide'
            && ($goneFixture['article:beta-guide']['status'] ?? null) === 301
            && ($goneFixture['article:beta-guide']['slug'] ?? null) === 'gamma-guide',
            'withdrawing a published multilingual slug keeps historical redirects pointed directly at the latest canonical slug while the final slug returns 410');
        cms_multilingual_clear_slug_redirect($redirectFixtureRoot, 'en', 'article', 'gamma-guide');
        $clearedFixture = json_decode((string) file_get_contents($redirectFixturePath), true);
        $assert(!isset($clearedFixture['article:gamma-guide']),
            'republishing a withdrawn slug clears its obsolete terminal redirect');

        // A real translated slug edit must update rendered canonical/switcher and sitemap output.
        $slugRedirectRoot = $private . DIRECTORY_SEPARATOR . 'multilingual-slug-edit';
        if (!mkdir($slugRedirectRoot, 0700, true)) {
            throw new RuntimeException('Could not create isolated multilingual slug edit fixture.');
        }
        cms_multilingual_record_slug_redirect($slugRedirectRoot, 'en', 'article', 'ready-guide-en', 'ready-guide-en-updated', 301);
        $oldSlugHtmlPath = (string) $readyHtmlFixtures[1]['file'];
        $newSlugHtmlPath = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en'
            . DIRECTORY_SEPARATOR . 'article' . DIRECTORY_SEPARATOR . 'ready-guide-en-updated'
            . DIRECTORY_SEPARATOR . 'index.html';
        if (!is_dir(dirname($newSlugHtmlPath))
            && !mkdir(dirname($newSlugHtmlPath), 0755, true) && !is_dir(dirname($newSlugHtmlPath))) {
            throw new RuntimeException('Could not create the translated slug destination folder.');
        }
        if (!is_file($oldSlugHtmlPath) || !rename($oldSlugHtmlPath, $newSlugHtmlPath)) {
            throw new RuntimeException('Could not move the translated HTML when its slug changed.');
        }
        $readyHtmlFixtures[1]['file'] = $newSlugHtmlPath;
        $pdo->prepare(
            "UPDATE mod_multilingual_entries
             SET slug = 'ready-guide-en-updated', html_path = 'published/en/article/ready-guide-en-updated/index.html'
             WHERE source_content_id = :source_id AND locale = 'en' AND content_type = 'article'"
        )->execute(['source_id' => $articlePublicId]);
        cms_multilingual_build_sitemap($pdo);
        $slugEditedSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $oldPrefixArticleUrl = 'http://migration-test.example.test/eng/article/ready-guide-en/';
        $updatedArticleUrl = 'http://migration-test.example.test/eng/article/ready-guide-en-updated/';
        $updatedSourceDocument = cms_multilingual_build_document(
            $pdo, 'fa', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
            '/article/source-guide/', 'article', $articlePublicId
        );
        $updatedEnglishDocument = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'English guide', '', '<p>English text</p>',
            '/eng/article/ready-guide-en-updated/', 'article', $articlePublicId
        );
        $assert(isset($slugEditedSitemap[$updatedArticleUrl])
            && !isset($slugEditedSitemap[$oldPrefixArticleUrl])
            && ($slugEditedSitemap[$sourceArticleUrl]['en'] ?? null) === $updatedArticleUrl,
            'translated slug edits replace the old sitemap URL and update the source hreflang destination; locations: ' . implode(' | ', array_keys($slugEditedSitemap)) . '; source alternates: ' . json_encode($slugEditedSitemap[$sourceArticleUrl] ?? [], JSON_UNESCAPED_SLASHES));
        $assert(str_contains($updatedEnglishDocument, '<link rel="canonical" href="' . $updatedArticleUrl . '">')
            && str_contains($updatedSourceDocument, 'hreflang="en" href="' . $updatedArticleUrl . '"'),
            'translated slug edits immediately update the actual canonical and language-switcher target');
        $slugRedirects = json_decode((string) file_get_contents(
            $slugRedirectRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . '_redirects.html'
        ), true);
        $assert(($slugRedirects['article:ready-guide-en']['slug'] ?? null) === 'ready-guide-en-updated',
            'translated slug edit records the old public URL as a permanent redirect to the new slug');

        // Withdrawing a translation removes it from actual source HTML and all sitemap alternates.
        $pdo->exec(
            "UPDATE mod_multilingual_entries SET status = 'draft'
             WHERE source_content_id = " . $pdo->quote($articlePublicId) . " AND locale = 'en' AND content_type = 'article'"
        );
        cms_multilingual_build_sitemap($pdo);
        $withdrawnSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $withdrawnSourceDocument = cms_multilingual_build_document(
            $pdo, 'fa', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
            '/article/source-guide/', 'article', $articlePublicId
        );
        $assert(!isset($withdrawnSitemap[$updatedArticleUrl])
            && !isset($withdrawnSitemap[$sourceArticleUrl]['en'])
            && !str_contains($withdrawnSourceDocument, 'href="' . $updatedArticleUrl . '"')
            && str_contains($withdrawnSourceDocument, 'href="/eng/" hreflang="en"'),
            'withdrawing a translation removes its article URL and hreflang alternate but keeps the language picker with an English-home fallback');
        $pdo->exec(
            "UPDATE mod_multilingual_entries SET status = 'published'
             WHERE source_content_id = " . $pdo->quote($articlePublicId) . " AND locale = 'en' AND content_type = 'article'"
        );
        $restoredSlugHtmlPath = (string) $readyHtmlFixtures[1]['file'];
        $originalSlugHtmlPath = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en'
            . DIRECTORY_SEPARATOR . 'article' . DIRECTORY_SEPARATOR . 'ready-guide-en'
            . DIRECTORY_SEPARATOR . 'index.html';
        if (!is_dir(dirname($originalSlugHtmlPath))
            && !mkdir(dirname($originalSlugHtmlPath), 0755, true) && !is_dir(dirname($originalSlugHtmlPath))) {
            throw new RuntimeException('Could not recreate the original translated slug folder.');
        }
        if (!is_file($restoredSlugHtmlPath) || !rename($restoredSlugHtmlPath, $originalSlugHtmlPath)) {
            throw new RuntimeException('Could not restore the translated HTML folder after slug testing.');
        }
        $readyHtmlFixtures[1]['file'] = $originalSlugHtmlPath;
        $pdo->exec(
            "UPDATE mod_multilingual_entries SET slug = 'ready-guide-en',
                html_path = 'published/en/article/ready-guide-en/index.html'
             WHERE source_content_id = " . $pdo->quote($articlePublicId) . " AND locale = 'en' AND content_type = 'article'"
        );
        cms_multilingual_build_sitemap($pdo);
        $currentTranslatedArticleUrl = 'http://migration-test.example.test/eng/article/ready-guide-en/';
        cms_multilingual_save_entry_robots($pdo, $articlePublicId, 'en', 'noindex,follow');
        $savedTranslationRobots = $pdo->prepare(
            'SELECT robots FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = :locale'
        );
        $savedTranslationRobots->execute(['source_id' => $articlePublicId, 'locale' => 'en']);
        $robotsSavedSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $savedRobotsValue = $savedTranslationRobots->fetchColumn();
        $assert($savedRobotsValue === 'noindex,follow'
            && !isset($robotsSavedSitemap[$currentTranslatedArticleUrl])
            && !isset($robotsSavedSitemap[$sourceArticleUrl]['en']),
            'saving a translated page robots override persists independent SEO metadata and removes its URL and hreflang from the sitemap without rebuilding assistant-owned HTML');
        cms_multilingual_save_entry_robots($pdo, $articlePublicId, 'en', null);
        $robotsResetSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $assert(isset($robotsResetSitemap[$currentTranslatedArticleUrl])
            && ($robotsResetSitemap[$sourceArticleUrl]['en'] ?? null) === $currentTranslatedArticleUrl, 'clearing a translated page robots override restores its sitemap URL and reciprocal hreflang independently of translation HTML');
    }


    // Published-content repair reconciliation must advance through bounded, resumable batches.
    $reconcileBaseId = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM content_items')->fetchColumn();
    $reconcileIds = [];
    $reconcileInsert = $pdo->prepare(
        "INSERT INTO content_items
            (public_id, content_type, slug, title, excerpt, seo_title, seo_description, seo_keyword,
             status, source_json_path, source_hash, author_id, published_at)
         VALUES (:public_id, 'page', :slug, :title, '', :seo_title, :seo_description, :seo_keyword,
                 'published', :source_json_path, :source_hash, :author_id, CURRENT_TIMESTAMP)"
    );
    for ($reconcileIndex = 1; $reconcileIndex <= 25; $reconcileIndex++) {
        $reconcileId = cms_content_json_new_id();
        $reconcileIds[] = $reconcileId;
        $reconcileInsert->execute([
            'public_id' => $reconcileId,
            'slug' => 'reconcile-batch-' . $reconcileIndex,
            'title' => 'Reconciliation batch ' . $reconcileIndex,
            'seo_title' => 'Reconciliation batch ' . $reconcileIndex,
            'seo_description' => 'Bounded reconciliation fixture ' . $reconcileIndex,
            'seo_keyword' => 'reconciliation',
            'source_json_path' => 'pages/reconcile-batch-' . $reconcileIndex . '.json',
            'source_hash' => hash('sha256', 'reconcile-batch-' . $reconcileIndex),
            'author_id' => $authorId,
        ]);
    }
    $reconcileLockDirectory = cms_order_chatgpt_private_root() . '/locks';
    if (!is_dir($reconcileLockDirectory) && !mkdir($reconcileLockDirectory, 0700, true) && !is_dir($reconcileLockDirectory)) {
        throw new RuntimeException('Unable to create the reconciliation test lock directory.');
    }
    $reconcileStatePath = $reconcileLockDirectory . '/published-content-reconcile-v3.json';
    cms_order_chatgpt_json_write($reconcileStatePath, [
        'schema_version' => 1,
        'last_run_at' => 0,
        'after_id' => $reconcileBaseId,
    ]);
    $reconcileBatchOne = cms_order_chatgpt_reconcile_published_content_events($pdo, true, 10);
    $reconcileBatchTwo = cms_order_chatgpt_reconcile_published_content_events($pdo, true, 10);
    $reconcileBatchThree = cms_order_chatgpt_reconcile_published_content_events($pdo, true, 10);
    $reconcileThrottled = cms_order_chatgpt_reconcile_published_content_events($pdo, false, 10);
    $assert(($reconcileBatchOne['scanned'] ?? 0) === 10
        && ($reconcileBatchOne['queued'] ?? 0) === 10
        && ($reconcileBatchOne['cycle_complete'] ?? true) === false,
        'published-content reconciliation processes only the first bounded slice and stores its cursor');
    $assert(($reconcileBatchTwo['scanned'] ?? 0) === 10
        && ($reconcileBatchTwo['queued'] ?? 0) === 10
        && ($reconcileBatchTwo['cycle_complete'] ?? true) === false,
        'published-content reconciliation resumes from the previous cursor without rescanning earlier rows');
    $assert(($reconcileBatchThree['scanned'] ?? 0) === 5
        && ($reconcileBatchThree['queued'] ?? 0) === 5
        && ($reconcileBatchThree['cycle_complete'] ?? false) === true
        && ($reconcileBatchThree['after_id'] ?? -1) === 0,
        'published-content reconciliation completes the final partial batch and resets its cursor');
    $assert(($reconcileThrottled['status'] ?? '') === 'throttled'
        && ($reconcileThrottled['scanned'] ?? -1) === 0,
        'routine public-visit reconciliation is throttled between bounded batches');
    $reconcileEventsDirectory = cms_order_chatgpt_private_root() . '/events/content';
    foreach ($reconcileIds as $reconcileId) {
        foreach (glob($reconcileEventsDirectory . DIRECTORY_SEPARATOR . $reconcileId . '-*.json') ?: [] as $reconcileEventPath) {
            if (is_file($reconcileEventPath) && !is_link($reconcileEventPath)) @unlink($reconcileEventPath);
        }
    }
    if (is_file($reconcileStatePath) && !is_link($reconcileStatePath)) @unlink($reconcileStatePath);
    if (is_dir($reconcileLockDirectory)) @rmdir($reconcileLockDirectory);
    $reconcileDelete = $pdo->prepare('DELETE FROM content_items WHERE public_id = :public_id');
    foreach ($reconcileIds as $reconcileId) $reconcileDelete->execute(['public_id' => $reconcileId]);

    [$repeatExit, $repeatOut, $repeatErr] = $runMigration(['--apply']);
    $assert($repeatExit === 0, 'reapplying an up-to-date migration set is idempotent: ' . $repeatErr);
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 27,
        'idempotent reapplication creates no duplicate history');

    // Simulate a process crash after the final DDL changes committed but before
    // their history rows were inserted. The runner must recognize exact schemas.
    $pdo->exec("DELETE FROM schema_migrations WHERE version IN ('023_add_site_favicon', '024_default_article_category', '025_site_sync_bridge', '026_contact_form_email', '027_normalize_menu_slug_collations')");
    [$recoveryExit, $recoveryOut, $recoveryErr] = $runMigration(['--apply']);
    $assert($recoveryExit === 0, 'runner recovers exact pre-existing 023/024/025/026/027 schemas after interrupted history writes: ' . $recoveryErr);
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 27,
        'crash-recovery run restores the five missing final history rows');

    $validChecksum = (string) $pdo->query(
        "SELECT checksum FROM schema_migrations WHERE version = '020_media_original_filenames'"
    )->fetchColumn();
    $pdo->exec(
        "UPDATE schema_migrations SET checksum = REPEAT('0', 64)
         WHERE version = '020_media_original_filenames'"
    );
    [$tamperExit, $tamperOut, $tamperErr] = $runMigration(['--apply']);
    $assert($tamperExit !== 0 && str_contains($tamperErr, 'checksum does not match'),
        'edited historical migration checksum is rejected before schema changes');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 27,
        'checksum rejection leaves migration history untouched');
    $restore = $pdo->prepare(
        "UPDATE schema_migrations SET checksum = :checksum WHERE version = '020_media_original_filenames'"
    );
    $restore->execute(['checksum' => $validChecksum]);

    $lock = (string) $pdo->query("SELECT GET_LOCK('cms_schema_migrations', 0)")->fetchColumn();
    $assert($lock === '1', 'test connection acquires the named database migration lock');
    try {
        [$lockedExit, $lockedOut, $lockedErr] = $runMigration(['--apply']);
        $assert($lockedExit !== 0 && str_contains($lockedErr, 'Database migration lock could not be acquired'),
            'concurrent migration process is rejected by the database advisory lock');
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('cms_schema_migrations')")->fetchColumn();
    }

    echo 'MariaDB migration integration tests passed: ' . $checks . ' assertions.' . PHP_EOL;
} finally {
    if (is_callable($restoreMultilingualArtifacts)) {
        try { $restoreMultilingualArtifacts(); }
        catch (Throwable $restoreError) { error_log('Multilingual test artifact restoration failed: ' . $restoreError->getMessage()); }
    }
    try {
        $cleanupPdo = new PDO(
            sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $name),
            $user,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        foreach (['mod_multilingual_categories', 'mod_multilingual_languages', 'mod_multilingual_entries', 'mod_multilingual_shared', 'mod_multilingual_build_queue', 'mod_multilingual_translation_jobs', 'mod_multilingual_segment_memory', 'mod_multilingual_prefix_redirects', 'mod_multilingual_source_outputs'] as $table) {
            $cleanupPdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
    } catch (Throwable) {
        // Preserve the original integration failure if the database is unavailable during cleanup.
    }
    if (file_exists($configPath) && !is_link($configPath)) @unlink($configPath);
    $removeTree($private);
}
