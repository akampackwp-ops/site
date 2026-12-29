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
if (!mkdir($private, 0700, true)
    || !mkdir($private . DIRECTORY_SEPARATOR . 'json', 0700)
    || !mkdir($private . DIRECTORY_SEPARATOR . 'security', 0700)) {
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
        && str_contains($planOut, 'Pending migrations: 21'),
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
    $assert($applyExit === 0, 'all 26 migrations apply on MariaDB: ' . $applyErr . $applyDiagnostic);
    $assert(str_contains($applyOut, 'Migration run completed.'), 'runner confirms successful schema application');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 26,
        'all 25 migrations are recorded exactly once');
    $assert(cms_migration_settings_schema_state($pdo) === 'present',
        'the complete site_settings schema guard recognizes all nine later columns, including migration 026 contact_form_email');

    $history = $pdo->query('SELECT version, checksum FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_ASSOC);
    $assert(count($manifest) === 26 && count($history) === 26, 'code manifest and MariaDB history have matching lengths');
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
    $sitemapArtifactPath = $project . DIRECTORY_SEPARATOR . 'sitemap.xml';
    if (is_link($sitemapArtifactPath)) throw new RuntimeException('Refusing to overwrite a symlinked sitemap artifact.');
    $artifactSnapshots[$sitemapArtifactPath] = is_file($sitemapArtifactPath)
        ? ['content' => (string) file_get_contents($sitemapArtifactPath), 'mode' => fileperms($sitemapArtifactPath) & 0777]
        : null;
    $temporaryArtifactDirectories = [];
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
        $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_prefix_redirects');
        $pdo->exec('DROP TABLE IF EXISTS mod_multilingual_source_outputs');
        $lifecycleContext = ['database' => static fn (): PDO => $pdo];
        $installMultilingual($lifecycleContext);
        $pdo->exec("DELETE FROM mod_multilingual_languages WHERE locale NOT IN ('fa-IR', 'en')");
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
            'body_html_path', 'body_html_hash', 'pending_category_id', 'pending_slug',
            'pending_title', 'pending_excerpt', 'pending_body_html_path', 'pending_body_html_hash',
            'pending_source_revision', 'pending_source_hash', 'pending_source_meta_hash',
            'source_meta_hash', 'pending_seo_title', 'pending_seo_description',
            'pending_seo_keyword', 'seo_keyword',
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
        $upgradeContext = $lifecycleContext + [
            'from_version' => '1.17.0',
            'manifest' => ['version' => '1.18.10'],
        ];
        $interruptedUpgrade = false;
        try {
            $upgradeMultilingual($upgradeContext);
        } catch (RuntimeException $upgradeError) {
            $interruptedUpgrade = str_contains($upgradeError->getMessage(), 'پیشوند')
                || str_contains($upgradeError->getMessage(), 'prefix');
        }
        $partialColumns = $pdo->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_entries'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $assert($interruptedUpgrade
            && in_array('body_html_path', $partialColumns, true)
            && in_array('body_html_hash', $partialColumns, true),
            'a real legacy upgrade can stop after committed DDL while retaining a detectable partial schema');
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
        $upgradedColumns = $pdo->query(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_entries'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $assert(in_array('body_html_path', $upgradedColumns, true)
            && in_array('body_html_hash', $upgradedColumns, true)
            && in_array('pending_source_meta_hash', $upgradedColumns, true)
            && in_array('seo_keyword', $upgradedColumns, true),
            'real module upgrade restores all newer translation metadata columns');
        $upgradedLanguage = $pdo->query(
            "SELECT native_name, url_prefix, robots, is_enabled FROM mod_multilingual_languages WHERE locale = 'en'"
        )->fetch(PDO::FETCH_ASSOC);
        $assert(($upgradedLanguage['native_name'] ?? null) === 'English custom'
            && ($upgradedLanguage['url_prefix'] ?? null) === 'en'
            && ($upgradedLanguage['robots'] ?? null) === 'index,follow'
            && (int) ($upgradedLanguage['is_enabled'] ?? 1) === 0,
            'real module upgrade preserves existing locale identity, prefix and enabled state while adding robots defaults');
        $upgradedEntry = $pdo->query(
            "SELECT id, title, slug, status FROM mod_multilingual_entries WHERE source_content_id = " . $pdo->quote($sourceContentId) . " AND locale = 'en'"
        )->fetch(PDO::FETCH_ASSOC);
        $assert(is_array($legacyEntryBefore) && is_array($upgradedEntry)
            && (int) $upgradedEntry['id'] === (int) $legacyEntryBefore['id']
            && $upgradedEntry['title'] === $legacyEntryBefore['title']
            && $upgradedEntry['slug'] === $legacyEntryBefore['slug']
            && $upgradedEntry['status'] === $legacyEntryBefore['status'],
            'real module upgrade preserves existing translated content rows and their identifiers');
        $upgradedCategory = $pdo->query(
            "SELECT id, source_category_id, name, slug FROM mod_multilingual_categories WHERE locale = 'en' AND slug = 'legacy-category-en'"
        )->fetch(PDO::FETCH_ASSOC);
        $assert(is_array($legacyCategoryBefore) && is_array($upgradedCategory)
            && (int) $upgradedCategory['id'] === (int) $legacyCategoryBefore['id']
            && (int) $upgradedCategory['source_category_id'] === $sourceCategoryId
            && $upgradedCategory['name'] === $legacyCategoryBefore['name']
            && $upgradedCategory['slug'] === $legacyCategoryBefore['slug'],
            'real module upgrade preserves translated category mappings and their identifiers');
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

        $pdo->exec("DELETE FROM mod_multilingual_build_queue WHERE target_type = 'site' AND target_key = 'source-chrome' AND locale = 'fa-IR'");
        $pdo->exec(
            "INSERT INTO mod_multilingual_build_queue
                (target_type, target_key, locale, reason, status, attempts)
             VALUES ('site', 'source-chrome', 'fa-IR', 'old-source-archive-error', 'pending', 4)"
        );
        cms_multilingual_queue_source_archive_retry($pdo);
        cms_multilingual_queue_source_archive_retry($pdo);
        $sourceArchiveRetryRows = $pdo->query(
            "SELECT reason, status, attempts FROM mod_multilingual_build_queue
             WHERE target_type = 'site' AND target_key = 'source-chrome' AND locale = 'fa-IR' AND status = 'pending'"
        )->fetchAll(PDO::FETCH_ASSOC);
        $assert(count($sourceArchiveRetryRows) === 1,
            'repeated source-archive retry scheduling keeps exactly one pending MariaDB queue record');
        $assert(($sourceArchiveRetryRows[0]['reason'] ?? '') === 'source-archive-retry'
            && ($sourceArchiveRetryRows[0]['status'] ?? '') === 'pending'
            && (int) ($sourceArchiveRetryRows[0]['attempts'] ?? -1) === 0,
            'source-archive retry scheduling refreshes the durable reason, pending state and retry budget');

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
        $translationBodyPath = 'translations/en/article/guide-english.html';
        $translationBodyFile = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $translationBodyPath);
        if (!is_dir(dirname($translationBodyFile)) && !mkdir(dirname($translationBodyFile), 0700, true) && !is_dir(dirname($translationBodyFile))) {
            throw new RuntimeException('Could not create the private translated-body fixture directory.');
        }
        $translationBody = '<p>English guide body for robots override integration.</p>';
        if (file_put_contents($translationBodyFile, $translationBody, LOCK_EX) === false) {
            throw new RuntimeException('Could not create the private translated-body fixture.');
        }
        $pdo->prepare(
            "UPDATE mod_multilingual_entries SET body_html_path = :path, body_html_hash = :hash
             WHERE source_content_id = :source_id AND locale = 'en' AND content_type = 'article'"
        )->execute([
            'path' => $translationBodyPath,
            'hash' => hash('sha256', $translationBody),
            'source_id' => $articlePublicId,
        ]);
        $pdo->exec("UPDATE mod_multilingual_languages SET is_enabled = 1 WHERE locale IN ('en', 'ar')");

        // Exercise the real source JSON -> export -> import -> publish -> rebuild lifecycle on MariaDB.
        $runtimeSourceId = cms_content_json_new_id();
        $runtimeSourceContent = [
            'sections' => [[
                'type' => 'hero',
                'heading' => 'متوسط',
                'body' => 'متن آزمایشی برای ترجمه پایدار؛ بیش از ۲۵۰٪ و ضخامت ۲۵ میکرون',
            ]],
        ];
        $runtimeSaved = cms_content_json_save('page', $runtimeSourceId, $runtimeSourceContent);
        $runtimeSourceSlug = 'runtime-source-' . substr(hash('sha256', $runtimeSourceId), 0, 8);
        $runtimeTargetSlug = 'runtime-translation-' . substr(hash('sha256', $runtimeSourceId), 0, 8);
        $pdo->prepare(
            "INSERT INTO content_items
                (public_id, content_type, slug, title, excerpt, seo_title, seo_description, seo_keyword,
                 status, source_json_path, source_hash, author_id, published_at)
             VALUES (:public_id, 'page', :slug, :title, :excerpt, :seo_title, :seo_description, :seo_keyword,
                     'published', :source_json_path, :source_hash, :author_id, CURRENT_TIMESTAMP)"
        )->execute([
            'public_id' => $runtimeSourceId,
            'slug' => $runtimeSourceSlug,
            'title' => 'صفحه آزمایشی چندزبانه',
            'excerpt' => 'خلاصه آزمایشی محتوای فارسی',
            'seo_title' => 'عنوان سئوی آزمایشی',
            'seo_description' => 'توضیحات متای آزمایشی برای آزمون ترجمه',
            'seo_keyword' => 'کلیدواژه آزمایشی',
            'source_json_path' => $runtimeSaved['relative_path'],
            'source_hash' => $runtimeSaved['hash'],
            'author_id' => $authorId,
        ]);
        // An identical Arabic/Persian word is valid target text for Arabic and must survive memory delta selection.
        $sameSpellingSegment = null;
        foreach (cms_multilingual_collect_segments($runtimeSourceContent) as $sourceSegment) {
            if (($sourceSegment['source'] ?? null) === 'متوسط') {
                $sameSpellingSegment = $sourceSegment;
                break;
            }
        }
        $assert(is_array($sameSpellingSegment), 'runtime source fixture includes the Arabic/Persian same-spelling word');
        $pdo->prepare(
            "INSERT INTO mod_multilingual_segment_memory
                (source_content_id, locale, segment_id, path, field_name, source_hash,
                 source_text, translation, status, source_revision)
             VALUES (:source_id, 'ar', :segment_id, :path, :field_name, :source_hash,
                     :source_text, 'متوسط', 'approved', 1)"
        )->execute([
            'source_id' => $runtimeSourceId,
            'segment_id' => $sameSpellingSegment['id'],
            'path' => $sameSpellingSegment['path'],
            'field_name' => cms_multilingual_segment_field_name($sameSpellingSegment['path']),
            'source_hash' => hash('sha256', $sameSpellingSegment['source']),
            'source_text' => $sameSpellingSegment['source'],
        ]);
        $arabicDeltaPackage = cms_multilingual_export_package($pdo, $runtimeSourceId, 'ar');
        $arabicSameWordRequeued = false;
        foreach (($arabicDeltaPackage['segments'] ?? []) as $deltaSegment) {
            if (($deltaSegment['id'] ?? null) === $sameSpellingSegment['id']) $arabicSameWordRequeued = true;
        }
        $assert(!$arabicSameWordRequeued,
            'real MariaDB Arabic delta export retains an approved same-spelling translation instead of requeueing it as Persian source copy');

        $runtimePackage = cms_multilingual_export_package($pdo, $runtimeSourceId, 'en');
        $runtimePackage['target']['title'] = 'Multilingual Runtime Test';
        $runtimePackage['target']['slug'] = $runtimeTargetSlug;
        $runtimePackage['target']['excerpt'] = 'Runtime integration test excerpt';
        $runtimePackage['target']['seo_title'] = 'Runtime Integration Test | Kaveh';
        $runtimePackage['target']['seo_description'] = 'A complete runtime test of translated content storage and publication.';
        $runtimePackage['target']['seo_keyword'] = 'runtime translation integration';
        $runtimeTranslations = [];
        $numericSegmentIndex = null;
        foreach ($runtimePackage['segments'] as $index => &$runtimeSegment) {
            if (str_contains((string) ($runtimeSegment['source'] ?? ''), '۲۵۰٪')) {
                $numericSegmentIndex = $index;
                $runtimeSegment['translation'] = 'Runtime translated content; more than 250% and thickness 25 microns';
            } else {
                $runtimeSegment['translation'] = 'Runtime translated content ' . chr(97 + $index);
            }
            $runtimeTranslations[] = $runtimeSegment['translation'];
        }
        unset($runtimeSegment);
        $assert(is_int($numericSegmentIndex), 'runtime source fixture includes a segment with Persian digits and measurement units');

        // A delta delivery may omit a segment only when approved memory already covers it.
        // Never reconstruct a publishable body by silently copying an omitted Persian source segment.
        $omittedPersianSegmentPackage = $runtimePackage;
        $omittedPersianSegmentIndex = null;
        foreach ($omittedPersianSegmentPackage['segments'] as $index => $segment) {
            if (preg_match('/[پچژگکیۀ]/u', (string) ($segment['source'] ?? '')) === 1) {
                $omittedPersianSegmentIndex = $index;
                break;
            }
        }
        if (!is_int($omittedPersianSegmentIndex)) {
            throw new RuntimeException('Runtime source fixture did not produce a Persian-specific text segment.');
        }
        array_splice($omittedPersianSegmentPackage['segments'], $omittedPersianSegmentIndex, 1);
        $omittedPersianSegmentRejected = false;
        try {
            cms_multilingual_import_and_store($pdo, $omittedPersianSegmentPackage);
        } catch (DomainException $omittedSegmentError) {
            $omittedPersianSegmentRejected = str_contains($omittedSegmentError->getMessage(), 'متن فارسی')
                || str_contains($omittedSegmentError->getMessage(), 'قطعه');
        }
        $omittedEntryCount = $pdo->prepare(
            'SELECT COUNT(*) FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = :locale'
        );
        $omittedEntryCount->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $omittedMemoryCount = $pdo->prepare(
            'SELECT COUNT(*) FROM mod_multilingual_segment_memory WHERE source_content_id = :source_id AND locale = :locale'
        );
        $omittedMemoryCount->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $omittedPrivatePageFiles = glob(
            $private . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'multilingual'
                . DIRECTORY_SEPARATOR . 'translations' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . 'page'
                . DIRECTORY_SEPARATOR . '*.html'
        ) ?: [];
        $assert($omittedPersianSegmentRejected
            && (int) $omittedEntryCount->fetchColumn() === 0
            && (int) $omittedMemoryCount->fetchColumn() === 0
            && $omittedPrivatePageFiles === [],
            'a delta delivery that omits an untranslated Persian source segment is rejected before SQL memory, pending entries or private HTML are written');

        // A delivery that changes the numeric value must be rejected before any database or file write.
        $invalidNumericPackage = $runtimePackage;
        $invalidNumericSegmentId = (string) $invalidNumericPackage['segments'][$numericSegmentIndex]['id'];
        $invalidNumericPackage['segments'][$numericSegmentIndex]['translation'] =
            'Runtime translated content; more than 251% and thickness 25 microns';
        $invalidNumericRejected = false;
        try {
            cms_multilingual_import_and_store($pdo, $invalidNumericPackage);
        } catch (Throwable $invalidNumericError) {
            $invalidNumericRejected = str_contains($invalidNumericError->getMessage(), $invalidNumericSegmentId);
        }
        $invalidNumericEntryCount = $pdo->prepare(
            'SELECT COUNT(*) FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = :locale'
        );
        $invalidNumericEntryCount->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $invalidNumericMemoryCount = $pdo->prepare(
            'SELECT COUNT(*) FROM mod_multilingual_segment_memory WHERE source_content_id = :source_id AND locale = :locale'
        );
        $invalidNumericMemoryCount->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $assert($invalidNumericRejected,
            'the real MariaDB importer rejects changed numeric values and reports the exact segment ID');
        $assert((int) $invalidNumericEntryCount->fetchColumn() === 0
            && (int) $invalidNumericMemoryCount->fetchColumn() === 0,
            'a rejected numeric delivery writes no translation entry or approved segment memory');

        // A later invalid package must reject the whole bundle before any candidate or memory write.
        $invalidRuntimePackage = $runtimePackage;
        if (!isset($invalidRuntimePackage['segments'][0])) {
            throw new RuntimeException('Runtime integration fixture did not produce any translatable body segments.');
        }
        $invalidRuntimePackage['segments'][0]['translation'] = '';
        $invalidBundleRejected = false;
        try {
            cms_multilingual_import_bundle($pdo, [
                'format' => 'kaveh-translation-bundle',
                'schema' => 2,
                'source_locale' => 'fa-IR',
                'content_packages' => [$runtimePackage, $invalidRuntimePackage],
                'shared_packages' => [],
            ], $authorId);
        } catch (InvalidArgumentException) {
            $invalidBundleRejected = true;
        }
        $runtimeEntryCount = $pdo->prepare(
            'SELECT COUNT(*) FROM mod_multilingual_entries WHERE source_content_id = :source_id'
        );
        $runtimeEntryCount->execute(['source_id' => $runtimeSourceId]);
        $runtimeMemoryCount = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_segment_memory
             WHERE source_content_id = :source_id AND locale = 'en'"
        );
        $runtimeMemoryCount->execute(['source_id' => $runtimeSourceId]);
        $assert($invalidBundleRejected
            && (int) $runtimeEntryCount->fetchColumn() === 0
            && (int) $runtimeMemoryCount->fetchColumn() === 0,
            'the complete bundle is validated before any earlier valid package can write translation memory or pending entries');

        // Force the entry INSERT to fail after memory writes begin; the SQL transaction and candidate file must roll back together.
        $runtimeFailureTrigger = 'test_multilingual_import_failure_' . bin2hex(random_bytes(4));
        $pdo->exec('DROP TRIGGER IF EXISTS ' . $runtimeFailureTrigger);
        $pdo->exec(
            "CREATE TRIGGER {$runtimeFailureTrigger} BEFORE INSERT ON mod_multilingual_entries
             FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated multilingual publish candidate failure'"
        );
        $runtimeWriteRolledBack = false;
        try {
            cms_multilingual_import_and_store($pdo, $runtimePackage);
        } catch (Throwable) {
            $runtimeWriteRolledBack = true;
        } finally {
            $pdo->exec('DROP TRIGGER IF EXISTS ' . $runtimeFailureTrigger);
        }
        $runtimeEntryCount->execute(['source_id' => $runtimeSourceId]);
        $runtimeMemoryCount->execute(['source_id' => $runtimeSourceId]);
        $runtimePrivatePageFiles = glob(
            $private . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'multilingual'
                . DIRECTORY_SEPARATOR . 'translations' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . 'page'
                . DIRECTORY_SEPARATOR . '*.html'
        ) ?: [];
        $assert($runtimeWriteRolledBack
            && (int) $runtimeEntryCount->fetchColumn() === 0
            && (int) $runtimeMemoryCount->fetchColumn() === 0
            && $runtimePrivatePageFiles === [],
            'a database failure rolls back segment memory and removes the uncommitted private translated-body file');

        // A delivery exported before a Persian edit must be rejected; a fresh export in the same worker must then succeed.
        $runtimePreImportChangedContent = $runtimeSourceContent;
        $runtimePreImportChangedContent['sections'][0]['body'] =
            'متن فارسی تغییر یافته پیش از ترجمه؛ بیش از ۲۵۰٪ و ضخامت ۲۵ میکرون';
        $runtimePreImportSaved = cms_content_json_save(
            'page',
            $runtimeSourceId,
            $runtimePreImportChangedContent,
            $runtimeSaved['hash']
        );
        $pdo->prepare('UPDATE content_items SET source_hash = :source_hash WHERE public_id = :source_id')
            ->execute(['source_hash' => $runtimePreImportSaved['hash'], 'source_id' => $runtimeSourceId]);
        $runtimeStaleSnapshotRejected = false;
        try {
            cms_multilingual_import_and_store($pdo, $runtimePackage);
        } catch (DomainException) {
            $runtimeStaleSnapshotRejected = true;
        }
        $runtimeEntryCount->execute(['source_id' => $runtimeSourceId]);
        $runtimeMemoryCount->execute(['source_id' => $runtimeSourceId]);
        $runtimePrivatePageFiles = glob(
            $private . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'multilingual'
                . DIRECTORY_SEPARATOR . 'translations' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . 'page'
                . DIRECTORY_SEPARATOR . '*.html'
        ) ?: [];
        $assert($runtimeStaleSnapshotRejected
            && (int) $runtimeEntryCount->fetchColumn() === 0
            && (int) $runtimeMemoryCount->fetchColumn() === 0
            && $runtimePrivatePageFiles === [],
            'a Persian source revision after export rejects the stale delivery before SQL memory, pending entries or private HTML are written');

        $runtimeSaved = $runtimePreImportSaved;
        $runtimeSourceContent = $runtimePreImportChangedContent;
        $runtimePackage = cms_multilingual_export_package($pdo, $runtimeSourceId, 'en');
        $runtimePackage['target']['title'] = 'Multilingual Runtime Test';
        $runtimePackage['target']['slug'] = $runtimeTargetSlug;
        $runtimePackage['target']['excerpt'] = 'Runtime integration test excerpt';
        $runtimePackage['target']['seo_title'] = 'Runtime Integration Test | Kaveh';
        $runtimePackage['target']['seo_description'] = 'A complete runtime test of translated content storage and publication.';
        $runtimePackage['target']['seo_keyword'] = 'runtime translation integration';
        $runtimeTranslations = [];
        foreach ($runtimePackage['segments'] as $index => &$runtimeSegment) {
            $runtimeSegment['translation'] = str_contains((string) ($runtimeSegment['source'] ?? ''), '۲۵۰٪')
                ? 'Runtime translated content; more than 250% and thickness 25 microns'
                : 'Runtime translated content ' . chr(97 + $index);
            $runtimeTranslations[] = $runtimeSegment['translation'];
        }
        unset($runtimeSegment);

        $runtimeStored = cms_multilingual_import_and_store($pdo, $runtimePackage);
        $runtimePendingFile = $private . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, (string) $runtimeStored['pending_body_html_path']);
        $assert(($runtimeStored['status'] ?? null) === 'review'
            && is_file($runtimePendingFile)
            && hash_file('sha256', $runtimePendingFile) === ($runtimeStored['body_html_hash'] ?? null),
            'a valid delivery is reconstructed from the current source and approved segment memory into a hash-verified private candidate');
        $runtimeOutputRelative = 'published/en/page/' . $runtimeTargetSlug . '/index.html';
        $runtimeOutputFile = $project . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $runtimeOutputRelative);
        if (is_link($runtimeOutputFile) || file_exists($runtimeOutputFile)) {
            throw new RuntimeException('Refusing to overwrite an existing runtime translation integration output.');
        }
        $artifactSnapshots[$runtimeOutputFile] = null;
        $runtimePageDirectory = dirname($runtimeOutputFile);
        $runtimeTypeDirectory = dirname($runtimePageDirectory);
        $runtimeTypeDirectoryExisted = is_dir($runtimeTypeDirectory);
        if (!$runtimeTypeDirectoryExisted) $temporaryArtifactDirectories[] = $runtimeTypeDirectory;
        $temporaryArtifactDirectories[] = $runtimePageDirectory;
        $runtimePublish = cms_multilingual_publish_entry($pdo, $runtimeSourceId, 'en', 0, true);
        $runtimeEntryQuery = $pdo->prepare(
            'SELECT * FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = :locale LIMIT 1'
        );
        $runtimeEntryQuery->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $runtimeEntry = $runtimeEntryQuery->fetch(PDO::FETCH_ASSOC);
        $runtimePublishedHtml = is_file($runtimeOutputFile) ? (string) file_get_contents($runtimeOutputFile) : '';
        $assert(($runtimePublish['path'] ?? null) === $runtimeOutputRelative
            && is_array($runtimeEntry)
            && ($runtimeEntry['status'] ?? null) === 'published'
            && ($runtimeEntry['html_path'] ?? null) === $runtimeOutputRelative
            && is_file($runtimeOutputFile)
            && hash_equals((string) ($runtimeEntry['html_hash'] ?? ''), hash('sha256', $runtimePublishedHtml))
            && ($runtimeTranslations !== [] && str_contains($runtimePublishedHtml, $runtimeTranslations[0]))
            && str_contains($runtimePublishedHtml, '250%')
            && str_contains($runtimePublishedHtml, '25 microns'),
            'the real publish transaction atomically exposes translated HTML, preserves numeric values with English ASCII digits and localized units, and commits matching SQL metadata');
        $assert(cms_multilingual_rebuild_published_entry($pdo, $runtimeEntry)
            && is_file($runtimeOutputFile)
            && str_contains((string) file_get_contents($runtimeOutputFile), $runtimeTranslations[0]),
            'a subsequent locale rebuild preserves the translated body instead of regenerating it from Persian source');

        // Exercise real multi-package staging failure, partial publication failure,
        // and replay of the exact same delivery against MariaDB.
        $faultSourceId = cms_content_json_new_id();
        $faultSourceContent = [
            'sections' => [[
                'type' => 'hero',
                'heading' => 'صفحه دوم آزمایشی',
                'body' => 'متن مستقل صفحه دوم برای آزمون بازیابی سفارش چندمحتوایی',
            ]],
        ];
        $faultSaved = cms_content_json_save('page', $faultSourceId, $faultSourceContent);
        $faultSourceSlug = 'runtime-fault-source-' . substr(hash('sha256', $faultSourceId), 0, 8);
        $faultTargetSlug = 'runtime-fault-target-' . substr(hash('sha256', $faultSourceId), 0, 8);
        $pdo->prepare(
            "INSERT INTO content_items
                (public_id, content_type, slug, title, excerpt, seo_title, seo_description, seo_keyword,
                 status, source_json_path, source_hash, author_id, published_at)
             VALUES (:public_id, 'page', :slug, :title, :excerpt, :seo_title, :seo_description, :seo_keyword,
                     'published', :source_json_path, :source_hash, :author_id, CURRENT_TIMESTAMP)"
        )->execute([
            'public_id' => $faultSourceId,
            'slug' => $faultSourceSlug,
            'title' => 'صفحه دوم آزمایشی',
            'excerpt' => 'خلاصه صفحه دوم',
            'seo_title' => 'عنوان سئوی صفحه دوم',
            'seo_description' => 'توضیحات متای صفحه دوم برای آزمون بازیابی',
            'seo_keyword' => 'آزمون بازیابی چندمحتوایی',
            'source_json_path' => $faultSaved['relative_path'],
            'source_hash' => $faultSaved['hash'],
            'author_id' => $authorId,
        ]);
        $faultPackage = cms_multilingual_export_package($pdo, $faultSourceId, 'en');
        $faultPackage['target']['title'] = 'Second Runtime Recovery Page';
        $faultPackage['target']['slug'] = $faultTargetSlug;
        $faultPackage['target']['excerpt'] = 'Second runtime recovery excerpt';
        $faultPackage['target']['seo_title'] = 'Second Runtime Recovery | Kaveh';
        $faultPackage['target']['seo_description'] = 'A second page for multi-content delivery recovery tests.';
        $faultPackage['target']['seo_keyword'] = 'multi content recovery';
        // Shared translation may commit before content staging begins. Ensure the
        // site meets the same SEO prerequisite as a real eligible installation.
        $pdo->exec("UPDATE site_settings SET site_name = 'نام آزمایشی سایت' WHERE id = 1");
        $pdo->exec(
            "UPDATE content_items
             SET seo_title = CASE WHEN TRIM(COALESCE(seo_title, '')) = '' THEN CONCAT(title, ' | SEO') ELSE seo_title END,
                 seo_description = CASE WHEN TRIM(COALESCE(seo_description, '')) = '' THEN CONCAT('SEO description for ', slug) ELSE seo_description END,
                 seo_keyword = CASE WHEN TRIM(COALESCE(seo_keyword, '')) = '' THEN CONCAT('keyword ', slug) ELSE seo_keyword END
             WHERE status = 'published' AND content_type IN ('page','article')"
        );
        // Verify the production upgrade removed the legacy queue, then recreate
        // an isolated test-only fixture for compatibility tests of historical bundle
        // import helpers. No runtime manifest or worker creates or consumes this table.
        $legacyJobsTable = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_translation_jobs'")->fetchColumn();
        $retiredJobs = cms_multilingual_process_translation_jobs($pdo);
        $assert($legacyJobsTable === false
            && ($retiredJobs['retired'] ?? false) === true
            && (int) ($retiredJobs['remaining'] ?? -1) === 0,
            'provider translation jobs are absent after upgrade and the legacy processor cannot execute automatic translation');
        $pdo->exec(
            "CREATE TABLE mod_multilingual_translation_jobs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                source_content_id CHAR(26) NOT NULL,
                locale VARCHAR(35) NOT NULL,
                source_hash CHAR(64) NOT NULL,
                status ENUM('pending','processing','done','failed','cancelled') NOT NULL DEFAULT 'pending',
                attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                last_error VARCHAR(500) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY mod_multilingual_translation_job_unique (source_content_id, locale, source_hash, status),
                KEY mod_multilingual_translation_job_queue_index (status, updated_at, id),
                KEY mod_multilingual_translation_job_source_index (source_content_id, locale)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $faultSharedPackage = cms_multilingual_export_shared($pdo, 'en');
        foreach ($faultSharedPackage['segments'] as $index => &$sharedSegment) {
            $sharedSegment['translation'] = ($sharedSegment['key'] ?? '') === 'site:footer:site_name'
                ? 'Migration Test Site'
                : 'English shared component ' . chr(65 + $index);
        }
        unset($sharedSegment);
        $faultSharedSourceHash = cms_multilingual_shared_source_hash($pdo, 'en');
        $pdo->prepare(
            "INSERT INTO mod_multilingual_translation_jobs
                (source_content_id, locale, source_hash, status, attempts, last_error)
             VALUES (:source_id, 'en', :source_hash, 'processing', 1, NULL)"
        )->execute([
            'source_id' => CMS_MULTILINGUAL_SHARED_JOB_ID,
            'source_hash' => $faultSharedSourceHash,
        ]);
        $sharedJobQuery = $pdo->prepare(
            'SELECT status, last_error FROM mod_multilingual_translation_jobs
             WHERE source_content_id = :source_id AND locale = :locale AND source_hash = :source_hash
             ORDER BY id DESC LIMIT 1'
        );
        $sharedJobQuery->execute([
            'source_id' => CMS_MULTILINGUAL_SHARED_JOB_ID,
            'locale' => 'en',
            'source_hash' => $faultSharedSourceHash,
        ]);
        $sharedDirectory = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en'
            . DIRECTORY_SEPARATOR . '_shared';
        foreach (['header.html', 'footer.html'] as $sharedFilename) {
            $sharedPath = $sharedDirectory . DIRECTORY_SEPARATOR . $sharedFilename;
            if (is_link($sharedPath)) throw new RuntimeException('Refusing to overwrite a symlinked shared chrome test artifact.');
            if (!array_key_exists($sharedPath, $artifactSnapshots)) {
                $artifactSnapshots[$sharedPath] = is_file($sharedPath)
                    ? ['content' => (string) file_get_contents($sharedPath), 'mode' => fileperms($sharedPath) & 0777]
                    : null;
            }
        }
        if (!is_dir($sharedDirectory)) $temporaryArtifactDirectories[] = $sharedDirectory;

        foreach ($faultPackage['segments'] as $index => &$faultSegment) {
            $faultSegment['translation'] = 'Second page translated content with clear context';
        }
        unset($faultSegment);
        $faultBundle = [
            'format' => 'kaveh-translation-bundle',
            'schema' => 2,
            'source_locale' => 'fa-IR',
            'content_packages' => [$runtimePackage, $faultPackage],
            'shared_packages' => [$faultSharedPackage],
        ];
        $faultEntryQuery = $pdo->prepare(
            'SELECT * FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = :locale LIMIT 1'
        );
        $faultSecondOutput = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en'
            . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . $faultTargetSlug . DIRECTORY_SEPARATOR . 'index.html';
        if (is_link($faultSecondOutput) || file_exists($faultSecondOutput)) {
            throw new RuntimeException('Refusing to overwrite an existing second-page fault-injection output.');
        }
        $artifactSnapshots[$faultSecondOutput] = null;
        $faultSecondDirectory = dirname($faultSecondOutput);
        if (!is_dir($faultSecondDirectory)) $temporaryArtifactDirectories[] = $faultSecondDirectory;
        $faultRuntimeOutputBefore = (string) file_get_contents($runtimeOutputFile);

        $stageFailureTrigger = 'test_multilingual_stage_fail_' . bin2hex(random_bytes(4));
        $pdo->exec(
            "CREATE TRIGGER {$stageFailureTrigger} BEFORE INSERT ON mod_multilingual_entries
             FOR EACH ROW
             BEGIN
                 IF NEW.source_content_id = " . $pdo->quote($faultSourceId) . " THEN
                     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated second package staging failure';
                 END IF;
             END"
        );
        $stageFailureObserved = false;
        $stageFailureMessage = '';
        try {
            cms_multilingual_import_bundle($pdo, $faultBundle, $authorId);
        } catch (Throwable $stageError) {
            $stageFailureMessage = $stageError->getMessage();
            $stageFailureObserved = str_contains($stageFailureMessage, 'simulated second package staging failure');
        } finally {
            $pdo->exec('DROP TRIGGER IF EXISTS ' . $stageFailureTrigger);
        }
        $runtimeEntryQuery->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $afterFirstStageFailure = $runtimeEntryQuery->fetch(PDO::FETCH_ASSOC);
        $faultEntryQuery->execute(['source_id' => $faultSourceId, 'locale' => 'en']);
        $afterSecondStageFailure = $faultEntryQuery->fetch(PDO::FETCH_ASSOC);
        $assert($stageFailureObserved,
            'the injected database trigger really interrupts staging package two; observed error: ' . $stageFailureMessage);
        $sharedJobQuery->execute([
            'source_id' => CMS_MULTILINGUAL_SHARED_JOB_ID,
            'locale' => 'en',
            'source_hash' => $faultSharedSourceHash,
        ]);
        $sharedJobAfterStageFailure = $sharedJobQuery->fetch(PDO::FETCH_ASSOC);
        $assert(is_array($sharedJobAfterStageFailure)
            && ($sharedJobAfterStageFailure['status'] ?? '') === 'done'
            && ($sharedJobAfterStageFailure['last_error'] ?? null) === null
            && is_file($sharedDirectory . DIRECTORY_SEPARATOR . 'header.html')
            && is_file($sharedDirectory . DIRECTORY_SEPARATOR . 'footer.html'),
            'shared translations committed before a later page-stage failure still rebuild complete header/footer and finalize their independent job');
        $assert(is_array($afterFirstStageFailure) && ($afterFirstStageFailure['status'] ?? '') === 'published',
            'staging failure leaves package one live in its prior published state');
        $assert(is_array($afterFirstStageFailure) && (string) ($afterFirstStageFailure['pending_body_html_path'] ?? '') !== '',
            'staging failure retains package one as a pending correction candidate');
        $assert($afterSecondStageFailure === false,
            'staging failure leaves package two without a SQL translation entry');
        $assert((string) file_get_contents($runtimeOutputFile) === $faultRuntimeOutputBefore
            && !file_exists($faultSecondOutput),
            'staging failure does not change either public page');

        $publishFailureTrigger = 'test_multilingual_publish_fail_' . bin2hex(random_bytes(4));
        $pdo->exec(
            "CREATE TRIGGER {$publishFailureTrigger} BEFORE UPDATE ON mod_multilingual_entries
             FOR EACH ROW
             BEGIN
                 IF NEW.source_content_id = " . $pdo->quote($faultSourceId) . "
                    AND NEW.status = 'published' AND OLD.status <> 'published' THEN
                     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated second page publication failure';
                 END IF;
             END"
        );
        $publishFailureObserved = false;
        try {
            // Retry the identical delivery: both candidates stage, page one publishes,
            // and the injected failure stops page two without undoing page one.
            cms_multilingual_import_bundle($pdo, $faultBundle, $authorId);
        } catch (Throwable $publishError) {
            $publishFailureObserved = str_contains($publishError->getMessage(), 'simulated second page publication failure');
        } finally {
            $pdo->exec('DROP TRIGGER IF EXISTS ' . $publishFailureTrigger);
        }
        $runtimeEntryQuery->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $afterFirstPublished = $runtimeEntryQuery->fetch(PDO::FETCH_ASSOC);
        $faultEntryQuery->execute(['source_id' => $faultSourceId, 'locale' => 'en']);
        $afterSecondPublishFailure = $faultEntryQuery->fetch(PDO::FETCH_ASSOC);
        $assert($publishFailureObserved
            && is_array($afterFirstPublished)
            && ($afterFirstPublished['status'] ?? '') === 'published'
            && is_file($runtimeOutputFile)
            && is_array($afterSecondPublishFailure)
            && ($afterSecondPublishFailure['status'] ?? '') === 'review'
            && (string) ($afterSecondPublishFailure['pending_body_html_path'] ?? '') !== ''
            && !file_exists($faultSecondOutput),
            'a real failure publishing package two keeps package one published and package two safely in review with its pending candidate intact');

        // Replay the exact same delivery once more. Existing entries and approved
        // memory must be updated in place, not duplicated, and both pages must converge.
        $faultRetryResult = cms_multilingual_import_bundle($pdo, $faultBundle, $authorId);
        $runtimeEntryQuery->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $afterFinalRuntimeRetry = $runtimeEntryQuery->fetch(PDO::FETCH_ASSOC);
        $faultEntryQuery->execute(['source_id' => $faultSourceId, 'locale' => 'en']);
        $afterFinalFaultRetry = $faultEntryQuery->fetch(PDO::FETCH_ASSOC);
        $faultPairCount = $pdo->prepare(
            'SELECT COUNT(*) FROM mod_multilingual_entries WHERE source_content_id IN (:first_id, :second_id) AND locale = :locale'
        );
        $faultPairCount->execute(['first_id' => $runtimeSourceId, 'second_id' => $faultSourceId, 'locale' => 'en']);
        $faultMemoryCount = $pdo->prepare(
            'SELECT COUNT(*) FROM mod_multilingual_segment_memory WHERE source_content_id IN (:first_id, :second_id) AND locale = :locale'
        );
        $faultMemoryCount->execute(['first_id' => $runtimeSourceId, 'second_id' => $faultSourceId, 'locale' => 'en']);
        $assert(($faultRetryResult['content_count'] ?? 0) === 2
            && is_array($afterFinalRuntimeRetry) && ($afterFinalRuntimeRetry['status'] ?? '') === 'published'
            && is_array($afterFinalFaultRetry) && ($afterFinalFaultRetry['status'] ?? '') === 'published'
            && is_file($runtimeOutputFile) && is_file($faultSecondOutput)
            && (int) $faultPairCount->fetchColumn() === 2
            && (int) $faultMemoryCount->fetchColumn() === count($runtimePackage['segments']) + count($faultPackage['segments'])
                + 12,
            'replaying the same delivery after partial staging and publication converges both pages without duplicate entries or approved memory');

        // If a committed shared package omits a required header string, the
        // independent shared job must be failed rather than falsely completed.
        $sharedHeaderBeforeIncomplete = (string) file_get_contents($sharedDirectory . DIRECTORY_SEPARATOR . 'header.html');
        $sharedFooterBeforeIncomplete = (string) file_get_contents($sharedDirectory . DIRECTORY_SEPARATOR . 'footer.html');
        $pdo->prepare(
            "DELETE FROM mod_multilingual_shared
             WHERE locale = 'en' AND component_key = 'site:footer:site_name'"
        )->execute();
        $pdo->prepare(
            "UPDATE mod_multilingual_translation_jobs
             SET status = 'processing', attempts = attempts + 1, last_error = NULL
             WHERE source_content_id = :source_id AND locale = 'en' AND source_hash = :source_hash AND status = 'done'"
        )->execute([
            'source_id' => CMS_MULTILINGUAL_SHARED_JOB_ID,
            'source_hash' => $faultSharedSourceHash,
        ]);
        $partialSharedPackage = $faultSharedPackage;
        $partialSharedPackage['segments'] = array_values(array_filter(
            $partialSharedPackage['segments'],
            static fn (array $segment): bool => ($segment['key'] ?? '') !== 'site:footer:site_name'
        ));
        $partialSharedBundle = $faultBundle;
        $partialSharedBundle['shared_packages'] = [$partialSharedPackage];
        $partialStageTrigger = 'test_multilingual_partial_shared_' . bin2hex(random_bytes(4));
        $pdo->exec(
            "CREATE TRIGGER {$partialStageTrigger} BEFORE INSERT ON mod_multilingual_entries
             FOR EACH ROW
             BEGIN
                 IF NEW.source_content_id = " . $pdo->quote($faultSourceId) . " THEN
                     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated content staging failure after partial shared commit';
                 END IF;
             END"
        );
        try {
            cms_multilingual_import_bundle($pdo, $partialSharedBundle, $authorId);
            throw new RuntimeException('Partial shared delivery should have stopped at the injected page staging failure.');
        } catch (Throwable $partialSharedError) {
            if (!str_contains($partialSharedError->getMessage(), 'simulated content staging failure after partial shared commit')) {
                throw $partialSharedError;
            }
        } finally {
            $pdo->exec('DROP TRIGGER IF EXISTS ' . $partialStageTrigger);
        }
        $sharedJobQuery->execute([
            'source_id' => CMS_MULTILINGUAL_SHARED_JOB_ID,
            'locale' => 'en',
            'source_hash' => $faultSharedSourceHash,
        ]);
        $incompleteSharedJob = $sharedJobQuery->fetch(PDO::FETCH_ASSOC);
        $assert(is_array($incompleteSharedJob)
            && ($incompleteSharedJob['status'] ?? '') === 'failed'
            && str_contains((string) ($incompleteSharedJob['last_error'] ?? ''), 'untranslated')
            && (string) file_get_contents($sharedDirectory . DIRECTORY_SEPARATOR . 'header.html') === $sharedHeaderBeforeIncomplete
            && (string) file_get_contents($sharedDirectory . DIRECTORY_SEPARATOR . 'footer.html') === $sharedFooterBeforeIncomplete,
            'a partially translated shared package is marked failed after a later page-stage error and never overwrites the last valid shared chrome');

        $cmsSharedRestore = cms_multilingual_import_bundle($pdo, $faultBundle, $authorId);
        $sharedJobQuery->execute([
            'source_id' => CMS_MULTILINGUAL_SHARED_JOB_ID,
            'locale' => 'en',
            'source_hash' => $faultSharedSourceHash,
        ]);
        $restoredSharedJob = $sharedJobQuery->fetch(PDO::FETCH_ASSOC);
        $assert(($cmsSharedRestore['content_count'] ?? 0) === 2
            && is_array($restoredSharedJob) && ($restoredSharedJob['status'] ?? '') === 'done'
            && is_file($sharedDirectory . DIRECTORY_SEPARATOR . 'header.html')
            && is_file($sharedDirectory . DIRECTORY_SEPARATOR . 'footer.html'),
            'a later complete shared delivery restores the chrome and returns its failed job to done');

        $runtimeEntryQuery->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $runtimeEntry = $runtimeEntryQuery->fetch(PDO::FETCH_ASSOC);

        // A legacy published body with an untranslated accessibility attribute must be retained but removed from the index.
        $runtimeEntryId = (int) ($runtimeEntry['id'] ?? 0);
        $runtimeBodyPath = $private . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, (string) ($runtimeEntry['body_html_path'] ?? ''));
        $runtimeOriginalBody = is_file($runtimeBodyPath) ? (string) file_get_contents($runtimeBodyPath) : '';
        if ($runtimeOriginalBody === '') throw new RuntimeException('Runtime translated body fixture is unavailable for coverage audit.');
        $runtimeIncompleteBody = $runtimeOriginalBody . '<img src="/media/k7.webp" alt="پرچم ترکیه">';
        cms_multilingual_write_html(dirname($runtimeBodyPath), basename($runtimeBodyPath), $runtimeIncompleteBody);
        $pdo->prepare('UPDATE mod_multilingual_entries SET body_html_hash = :hash WHERE id = :id')
            ->execute(['hash' => hash('sha256', $runtimeIncompleteBody), 'id' => $runtimeEntryId]);
        $runtimeEntryQuery->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $runtimeIncompleteEntry = $runtimeEntryQuery->fetch(PDO::FETCH_ASSOC);
        $runtimeIncompleteRebuilt = is_array($runtimeIncompleteEntry)
            && cms_multilingual_rebuild_published_entry($pdo, $runtimeIncompleteEntry);
        $runtimeEntryQuery->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $runtimeAfterCoverageAudit = $runtimeEntryQuery->fetch(PDO::FETCH_ASSOC);
        $runtimeNoindexHtml = is_file($runtimeOutputFile) ? (string) file_get_contents($runtimeOutputFile) : '';
        $assert($runtimeIncompleteRebuilt
            && is_array($runtimeAfterCoverageAudit)
            && (int) ($runtimeAfterCoverageAudit['equivalence_verified'] ?? 1) === 0
            && str_contains($runtimeNoindexHtml, 'noindex,follow')
            && str_contains($runtimeNoindexHtml, 'alt="پرچم ترکیه"'),
            'an existing published translation with Persian image alt is preserved for review but automatically removed from the index');

        cms_multilingual_write_html(dirname($runtimeBodyPath), basename($runtimeBodyPath), $runtimeOriginalBody);
        $pdo->prepare('UPDATE mod_multilingual_entries SET body_html_hash = :hash, equivalence_verified = 1 WHERE id = :id')
            ->execute(['hash' => hash('sha256', $runtimeOriginalBody), 'id' => $runtimeEntryId]);
        $runtimeEntryQuery->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $runtimeRestoredEntry = $runtimeEntryQuery->fetch(PDO::FETCH_ASSOC);
        $runtimeRestoredRebuilt = is_array($runtimeRestoredEntry)
            && cms_multilingual_rebuild_published_entry($pdo, $runtimeRestoredEntry);
        $runtimeRestoredHtml = is_file($runtimeOutputFile) ? (string) file_get_contents($runtimeOutputFile) : '';
        $assert($runtimeRestoredRebuilt && str_contains($runtimeRestoredHtml, 'index,follow'),
            'a fully localized restored body can be verified and indexed again after its translation is repaired');


        // Simulate both crash windows around the file/SQL publication commit.
        // A committed row must restore the new artifact from its stage file.
        $publishJournalDirectory = cms_multilingual_publish_journal_directory();
        $publishJournalPath = $publishJournalDirectory . DIRECTORY_SEPARATOR
            . 'publish-' . hash('sha256', $runtimeSourceId . '|en') . '.json';
        $publishEntryId = (int) ($runtimeEntry['id'] ?? 0);
        $committedHtml = (string) file_get_contents($runtimeOutputFile);
        $committedStageName = 'index-stage-' . bin2hex(random_bytes(8)) . '.html';
        $committedBackupName = 'index.html.backup.' . bin2hex(random_bytes(8));
        $committedStagePath = cms_multilingual_write_html(dirname($runtimeOutputFile), $committedStageName, $committedHtml);
        $committedBackupPath = $publishJournalDirectory . DIRECTORY_SEPARATOR . $committedBackupName;
        cms_multilingual_copy_publish_backup($runtimeOutputFile, $committedBackupPath);
        $committedJournal = [
            'version' => 1,
            'source_id' => $runtimeSourceId,
            'locale' => 'en',
            'entry_id' => $publishEntryId,
            'output_relative' => $runtimeOutputRelative,
            'stage_name' => $committedStageName,
            'backup_name' => $committedBackupName,
            'had_old' => true,
            'old_hash' => hash_file('sha256', $committedBackupPath),
            'new_hash' => hash('sha256', $committedHtml),
        ];
        cms_multilingual_write_publish_journal($publishJournalPath, $committedJournal);
        if (!@unlink($runtimeOutputFile)) throw new RuntimeException('Could not simulate a missing committed multilingual output.');
        $committedRecovery = cms_multilingual_recover_publish_journal($pdo, $runtimeSourceId, 'en');
        $assert($committedRecovery
            && is_file($runtimeOutputFile)
            && hash_equals((string) $committedJournal['new_hash'], (string) hash_file('sha256', $runtimeOutputFile))
            && !is_file($committedStagePath)
            && !is_file($committedBackupPath)
            && !is_file($publishJournalPath),
            'crash recovery restores a committed translated HTML artifact from its verified stage and removes temporary journal files');

        // If SQL did not commit, the previous public file must be restored.
        $oldHtmlBeforeInterruptedSwap = (string) file_get_contents($runtimeOutputFile);
        $interruptedBackupName = 'index.html.backup.' . bin2hex(random_bytes(8));
        $interruptedStageName = 'index-stage-' . bin2hex(random_bytes(8)) . '.html';
        $interruptedBackupPath = $publishJournalDirectory . DIRECTORY_SEPARATOR . $interruptedBackupName;
        $interruptedStagePath = cms_multilingual_write_html(
            dirname($runtimeOutputFile),
            $interruptedStageName,
            str_replace('Runtime', 'Interrupted', $oldHtmlBeforeInterruptedSwap)
        );
        cms_multilingual_copy_publish_backup($runtimeOutputFile, $interruptedBackupPath);
        $interruptedHtml = (string) file_get_contents($interruptedStagePath);
        $interruptedJournal = [
            'version' => 1,
            'source_id' => $runtimeSourceId,
            'locale' => 'en',
            'entry_id' => $publishEntryId,
            'output_relative' => $runtimeOutputRelative,
            'stage_name' => $interruptedStageName,
            'backup_name' => $interruptedBackupName,
            'had_old' => true,
            'old_hash' => hash_file('sha256', $interruptedBackupPath),
            'new_hash' => hash('sha256', $interruptedHtml),
        ];
        cms_multilingual_write_publish_journal($publishJournalPath, $interruptedJournal);
        cms_multilingual_write_html(dirname($runtimeOutputFile), 'index.html', $interruptedHtml);
        $pdo->prepare("UPDATE mod_multilingual_entries SET status = 'review' WHERE id = :id")
            ->execute(['id' => $publishEntryId]);
        $interruptedRecovery = cms_multilingual_recover_publish_journal($pdo, $runtimeSourceId, 'en');
        $pdo->prepare("UPDATE mod_multilingual_entries SET status = 'published' WHERE id = :id")
            ->execute(['id' => $publishEntryId]);
        $assert($interruptedRecovery
            && hash_equals(hash('sha256', $oldHtmlBeforeInterruptedSwap), (string) hash_file('sha256', $runtimeOutputFile))
            && !is_file($interruptedStagePath)
            && !is_file($interruptedBackupPath)
            && !is_file($publishJournalPath),
            'crash recovery rolls back an uncommitted translated HTML swap to the verified previous public artifact');


        // Exercise the Arabic filesystem path with a Unicode slug and a locale-specific approved same-spelling memory delta.
        $runtimeArabicPackage = cms_multilingual_export_package($pdo, $runtimeSourceId, 'ar');
        $runtimeArabicTargetSlug = 'اختبار-الترجمة-' . substr(hash('sha256', $runtimeSourceId), 0, 8);
        $runtimeArabicPackage['target']['title'] = 'اختبار الترجمة';
        $runtimeArabicPackage['target']['slug'] = $runtimeArabicTargetSlug;
        $runtimeArabicPackage['target']['excerpt'] = 'ملخص اختبار الترجمة';
        $runtimeArabicPackage['target']['seo_title'] = 'اختبار الترجمة | Kaveh';
        $runtimeArabicPackage['target']['seo_description'] = 'وصف تجريبي لاختبار الترجمة';
        $runtimeArabicPackage['target']['seo_keyword'] = 'اختبار الترجمة';
        $runtimeArabicTranslations = [];
        foreach ($runtimeArabicPackage['segments'] as $index => &$runtimeArabicSegment) {
            $runtimeArabicSegment['translation'] = str_contains((string) ($runtimeArabicSegment['source'] ?? ''), '۲۵۰٪')
                ? 'محتوى تجريبي مترجم؛ أكثر من ۲۵۰٪ وسماكة ۲۵ ميكرون'
                : 'محتوى تجريبي مترجم ' . chr(97 + $index);
            $runtimeArabicTranslations[] = $runtimeArabicSegment['translation'];
        }
        unset($runtimeArabicSegment);
        $runtimeArabicOutputRelative = 'published/ar/page/' . $runtimeArabicTargetSlug . '/index.html';
        $runtimeArabicOutputFile = $project . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $runtimeArabicOutputRelative);
        if (is_link($runtimeArabicOutputFile) || file_exists($runtimeArabicOutputFile)) {
            throw new RuntimeException('Refusing to overwrite an existing runtime Arabic translation integration output.');
        }
        $artifactSnapshots[$runtimeArabicOutputFile] = null;
        $runtimeArabicPageDirectory = dirname($runtimeArabicOutputFile);
        $runtimeArabicTypeDirectory = dirname($runtimeArabicPageDirectory);
        if (!is_dir($runtimeArabicTypeDirectory)) $temporaryArtifactDirectories[] = $runtimeArabicTypeDirectory;
        $temporaryArtifactDirectories[] = $runtimeArabicPageDirectory;
        // The canonical page builder now requires localized shared chrome for
        // every locale; prepare the Arabic header/footer before publishing this fixture.
        $runtimeArabicSharedPackage = cms_multilingual_export_shared($pdo, 'ar');
        foreach ($runtimeArabicSharedPackage['segments'] as $index => &$runtimeArabicSharedSegment) {
            $runtimeArabicSharedSegment['translation'] = ($runtimeArabicSharedSegment['key'] ?? '') === 'site:footer:site_name'
                ? 'موقع الاختبار'
                : 'نص عربي للمكوّن المشترك';
        }
        unset($runtimeArabicSharedSegment);
        cms_multilingual_import_shared($pdo, $runtimeArabicSharedPackage, true);
        $runtimeArabicChrome = cms_multilingual_build_shared_chrome($pdo, 'ar', true);
        $assert(!is_array($runtimeArabicChrome) || ($runtimeArabicChrome['status'] ?? '') !== 'needs_translation',
            'Arabic shared header/footer is fully localized before the canonical page publish test');
        $runtimeArabicStored = cms_multilingual_import_and_store($pdo, $runtimeArabicPackage);
        $runtimeArabicPublish = cms_multilingual_publish_entry($pdo, $runtimeSourceId, 'ar', 0, true);
        $runtimeArabicEntryQuery = $pdo->prepare(
            'SELECT * FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = :locale LIMIT 1'
        );
        $runtimeArabicEntryQuery->execute(['source_id' => $runtimeSourceId, 'locale' => 'ar']);
        $runtimeArabicEntry = $runtimeArabicEntryQuery->fetch(PDO::FETCH_ASSOC);
        $runtimeArabicHtml = is_file($runtimeArabicOutputFile) ? (string) file_get_contents($runtimeArabicOutputFile) : '';
        $assert(($runtimeArabicStored['status'] ?? null) === 'review'
            && ($runtimeArabicPublish['path'] ?? null) === $runtimeArabicOutputRelative
            && is_array($runtimeArabicEntry)
            && ($runtimeArabicEntry['status'] ?? null) === 'published'
            && ($runtimeArabicEntry['html_path'] ?? null) === $runtimeArabicOutputRelative
            && is_file($runtimeArabicOutputFile)
            && str_contains($runtimeArabicHtml, 'محتوى تجريبي مترجم')
            && str_contains($runtimeArabicHtml, '۲۵۰٪')
            && str_contains($runtimeArabicHtml, '۲۵ ميكرون'),
            'Arabic delivery publishes to a Unicode slug path while retaining locale-specific approved same-spelling memory and exact numeric tokens');

        $runtimeChangedContent = $runtimeSourceContent;
        $runtimeChangedContent['sections'][0]['body'] = 'متن فارسی پس از انتشار تغییر کرد';
        $runtimeUpdatedSource = cms_content_json_save('page', $runtimeSourceId, $runtimeChangedContent, $runtimeSaved['hash']);
        $pdo->prepare('UPDATE content_items SET source_hash = :source_hash WHERE public_id = :source_id')
            ->execute(['source_hash' => $runtimeUpdatedSource['hash'], 'source_id' => $runtimeSourceId]);
        $runtimeSourceChromeQueueQuery = $pdo->prepare(
            "SELECT id, reason, status, attempts, updated_at FROM mod_multilingual_build_queue
             WHERE target_type = 'site' AND target_key = 'source-chrome' AND locale = 'fa-IR' LIMIT 1"
        );
        $runtimeSourceChromeQueueQuery->execute();
        $runtimePreviousSourceChromeQueue = $runtimeSourceChromeQueueQuery->fetch(PDO::FETCH_ASSOC);
        cms_multilingual_queue_source_changes($pdo, [$runtimeSourceId], 'runtime-source-change');
        $runtimeEntryQuery->execute(['source_id' => $runtimeSourceId, 'locale' => 'en']);
        $runtimeStaleEntry = $runtimeEntryQuery->fetch(PDO::FETCH_ASSOC);
        $assert(is_array($runtimeStaleEntry) && (int) ($runtimeStaleEntry['equivalence_verified'] ?? 1) === 0,
            'a Persian source revision marks the published translation stale without deleting its approved translated record');
        $assert(cms_multilingual_rebuild_published_entry($pdo, $runtimeStaleEntry)
            && is_file($runtimeOutputFile)
            && str_contains((string) file_get_contents($runtimeOutputFile), $runtimeTranslations[0])
            && str_contains((string) file_get_contents($runtimeOutputFile), 'noindex,follow'),
            'a stale translation keeps its previous translated body live for review while removing indexing eligibility');
        $runtimeArabicEntryQuery->execute(['source_id' => $runtimeSourceId, 'locale' => 'ar']);
        $runtimeArabicStaleEntry = $runtimeArabicEntryQuery->fetch(PDO::FETCH_ASSOC);
        $assert(is_array($runtimeArabicStaleEntry) && (int) ($runtimeArabicStaleEntry['equivalence_verified'] ?? 1) === 0,
            'a Persian source revision also marks the Unicode-slug Arabic translation stale');
        $assert(cms_multilingual_rebuild_published_entry($pdo, $runtimeArabicStaleEntry)
            && is_file($runtimeArabicOutputFile)
            && str_contains((string) file_get_contents($runtimeArabicOutputFile), 'محتوى تجريبي مترجم')
            && str_contains((string) file_get_contents($runtimeArabicOutputFile), '۲۵۰٪')
            && str_contains((string) file_get_contents($runtimeArabicOutputFile), '۲۵ ميكرون')
            && str_contains((string) file_get_contents($runtimeArabicOutputFile), 'noindex,follow'),
            'the stale Arabic translation preserves its Unicode public path and approved translated body while removing indexing eligibility');
        $runtimeBodyPaths = [
            (string) ($runtimeStaleEntry['body_html_path'] ?? ''),
            (string) ($runtimeArabicStaleEntry['body_html_path'] ?? ''),
        ];
        $pdo->prepare('DELETE FROM mod_multilingual_build_queue WHERE target_key = :source_id')
            ->execute(['source_id' => $runtimeSourceId]);
        if (is_array($runtimePreviousSourceChromeQueue)) {
            $pdo->prepare(
                'UPDATE mod_multilingual_build_queue
                 SET reason = :reason, status = :status, attempts = :attempts, updated_at = :updated_at
                 WHERE id = :id'
            )->execute([
                'reason' => $runtimePreviousSourceChromeQueue['reason'],
                'status' => $runtimePreviousSourceChromeQueue['status'],
                'attempts' => $runtimePreviousSourceChromeQueue['attempts'],
                'updated_at' => $runtimePreviousSourceChromeQueue['updated_at'],
                'id' => $runtimePreviousSourceChromeQueue['id'],
            ]);
        } else {
            $pdo->prepare(
                "DELETE FROM mod_multilingual_build_queue
                 WHERE target_type = 'site' AND target_key = 'source-chrome'
                   AND locale = 'fa-IR' AND reason = 'runtime-source-change'"
            )->execute();
        }
        $pdo->prepare('DELETE FROM mod_multilingual_translation_jobs WHERE source_content_id = :source_id')
            ->execute(['source_id' => $runtimeSourceId]);
        $pdo->prepare('DELETE FROM mod_multilingual_segment_memory WHERE source_content_id = :source_id')
            ->execute(['source_id' => $runtimeSourceId]);
        $pdo->prepare('DELETE FROM mod_multilingual_entries WHERE source_content_id = :source_id')
            ->execute(['source_id' => $runtimeSourceId]);
        $pdo->prepare('DELETE FROM content_items WHERE public_id = :source_id')
            ->execute(['source_id' => $runtimeSourceId]);
        foreach ($runtimeBodyPaths as $runtimeBodyPath) {
            if ($runtimeBodyPath !== '') {
                $removeTree($private . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $runtimeBodyPath));
            }
        }
        foreach (['en', 'ar'] as $runtimeLocale) {
            $removeTree($private . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'multilingual'
                . DIRECTORY_SEPARATOR . 'translations' . DIRECTORY_SEPARATOR . $runtimeLocale . DIRECTORY_SEPARATOR . 'page');
        }
        $removeTree(CMS_JSON_PATH . DIRECTORY_SEPARATOR . 'pages' . DIRECTORY_SEPARATOR . $runtimeSourceId . '.json');
        $removeTree(CMS_JSON_PATH . DIRECTORY_SEPARATOR . 'pages' . DIRECTORY_SEPARATOR . 'revisions'
            . DIRECTORY_SEPARATOR . $runtimeSourceId);
        @unlink(CMS_JSON_PATH . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . $runtimeSourceId . '.lock');

        cms_multilingual_build_locale_map($pdo);
        cms_multilingual_record_equivalent_slug_aliases($pdo, $project, [
            'source_content_id' => $articlePublicId,
            'content_type' => 'article',
            'locale' => 'ar',
            'slug' => 'dalil-arabi',
        ], 'dalil-arabi');
        $arabicSlugAliases = json_decode(
            (string) file_get_contents($project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'ar' . DIRECTORY_SEPARATOR . '_redirects.html'),
            true
        );
        $assert(is_array($arabicSlugAliases)
            && ($arabicSlugAliases['article:source-guide']['slug'] ?? null) === 'dalil-arabi'
            && ($arabicSlugAliases['article:guide-english']['slug'] ?? null) === 'dalil-arabi',
            'source and sibling-language slugs redirect to the canonical translated slug instead of returning 404');

        // Render actual public documents for Persian, English and Arabic against
        // MariaDB rows; verify canonical, hreflang and in-page language switcher output.
        $sourceDocument = cms_multilingual_build_document(
            $pdo, 'fa-IR', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
            '/article/source-guide/', 'article', $articlePublicId
        );
        $englishDocument = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'English guide', '', '<p>English text</p>',
            '/en/article/guide-english/', 'article', $articlePublicId
        );
        $arabicDocument = cms_multilingual_build_document(
            $pdo, 'ar', 'rtl', 'دليل عربي', '', '<p>نص عربي</p>',
            '/ar/article/dalil-arabi/', 'article', $articlePublicId
        );
        $assert(str_contains($sourceDocument, '<link rel="canonical" href="http://migration-test.example.test/article/source-guide/">')
            && str_contains($sourceDocument, 'hreflang="en" href="http://migration-test.example.test/en/article/guide-english/"')
            && str_contains($sourceDocument, 'hreflang="ar" href="http://migration-test.example.test/ar/article/dalil-arabi/"')
            && str_contains($sourceDocument, 'public-language-switcher')
            && str_contains($sourceDocument, 'hreflang="fa-IR" aria-current="page"'),
            'rendered Persian article has its own canonical plus verified English and Arabic alternates and switcher');
        $assert(str_contains($englishDocument, '<link rel="canonical" href="http://migration-test.example.test/en/article/guide-english/">')
            && str_contains($englishDocument, 'hreflang="fa-IR" href="http://migration-test.example.test/article/source-guide/"')
            && str_contains($englishDocument, 'hreflang="ar" href="http://migration-test.example.test/ar/article/dalil-arabi/"')
            && str_contains($englishDocument, 'public-language-switcher')
            && str_contains($englishDocument, 'hreflang="en" aria-current="page"'),
            'rendered English article has reciprocal Persian and Arabic hreflang and direct same-article switcher links');
        $assert(str_contains($arabicDocument, '<link rel="canonical" href="http://migration-test.example.test/ar/article/dalil-arabi/">')
            && str_contains($arabicDocument, 'hreflang="fa-IR" href="http://migration-test.example.test/article/source-guide/"')
            && str_contains($arabicDocument, 'hreflang="en" href="http://migration-test.example.test/en/article/guide-english/"')
            && str_contains($arabicDocument, 'public-language-switcher')
            && str_contains($arabicDocument, 'hreflang="ar" aria-current="page"'),
            'rendered Arabic article has reciprocal Persian and English hreflang and direct same-article switcher links');
        $homepageMapPath = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'locale-home-map.html';
        $localeMapPath = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'locale-map.html';
        $homepageMap = json_decode((string) file_get_contents($homepageMapPath), true);
        $localeMap = json_decode((string) file_get_contents($localeMapPath), true);
        $assert(is_array($homepageMap)
            && ($homepageMap['selected'] ?? false) === true
            && ($homepageMap['locales']['fa-IR'] ?? null) === 'home-source'
            && ($homepageMap['locales']['en'] ?? null) === 'home-english'
            && ($homepageMap['blog_is_homepage'] ?? false) === true
            && ($homepageMap['blog_locales']['en'] ?? null) === 'home-english',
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
        $assert(($switchedHomepageMap['locales']['fa-IR'] ?? null) === 'home-next'
            && ($switchedHomepageMap['locales']['en'] ?? null) === 'home-next-english',
            'changing the selected homepage rebuilds the locale root map with the new Persian and English slugs');
        $assert(($switchedHomepageMap['blog_is_homepage'] ?? true) === false
            && ($switchedHomepageMap['blog_locales']['en'] ?? null) === 'home-english',
            'a separately selected blog landing page keeps its own translated route map');
        preg_match('~<url><loc>http://migration-test\\.example\\.test/</loc>(.*?)</url>~', $switchedHomepageSitemapXml, $persianRootSitemapBlock);
        preg_match('~<url><loc>http://migration-test\\.example\\.test/en/</loc>(.*?)</url>~', $switchedHomepageSitemapXml, $englishRootSitemapBlock);
        $assert(isset($persianRootSitemapBlock[1], $englishRootSitemapBlock[1])
            && str_contains($persianRootSitemapBlock[1], '<xhtml:link rel="alternate" hreflang="en" href="http://migration-test.example.test/en/"/>')
            && str_contains($englishRootSitemapBlock[1], '<xhtml:link rel="alternate" hreflang="fa-IR" href="http://migration-test.example.test/"/>'),
            'switching the selected homepage keeps reciprocal locale-root sitemap alternates on the root URLs');
        $assert(!str_contains($persianRootSitemapBlock[1] ?? '', 'http://migration-test.example.test/en/home-english/')
            && !str_contains($englishRootSitemapBlock[1] ?? '', 'http://migration-test.example.test/en/home-english/'),
            'the previous homepage translation is not advertised as a locale-root alternate');

        // Restore the original homepage and select a distinct blog landing page;
        // the blog route map must follow that selection independently.
        $pdo->exec('UPDATE site_settings SET homepage_page_id = ' . $homepageId . ', blog_homepage_page_id = ' . $nextHomepageId . ' WHERE id = 1');
        cms_multilingual_build_homepage_map($pdo);
        $separateBlogMap = json_decode((string) file_get_contents($homepageMapPath), true);
        $assert(($separateBlogMap['locales']['en'] ?? null) === 'home-english'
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
            && str_contains($sitemapXml, 'hreflang="fa-IR"')
            && str_contains($sitemapXml, 'hreflang="en"')
            && str_contains($sitemapXml, 'hreflang="x-default"')
            && str_contains($sitemapXml, 'http://migration-test.example.test/article/source-guide/')
            && str_contains($sitemapXml, 'http://migration-test.example.test/en/article/guide-english/'),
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
        $translatedArticleUrl = 'http://migration-test.example.test/en/article/guide-english/';
        $assert(($parsedSitemap[$sourceArticleUrl]['en'] ?? null) === $translatedArticleUrl
            && ($parsedSitemap[$translatedArticleUrl]['fa-IR'] ?? null) === $sourceArticleUrl
            && ($parsedSitemap[$sourceArticleUrl]['x-default'] ?? null) === $sourceArticleUrl,
            'source and translated article sitemap entries contain reciprocal canonical hreflang and x-default links');

        $seoPageXml = cms_seo_sitemap_xml($pdo, ['site_url' => 'http://migration-test.example.test'], 'page');
        $seoPageEntries = $urlBlocks($seoPageXml);
        $seoHomeUrl = 'http://migration-test.example.test/';
        $seoEnglishHomeUrl = 'http://migration-test.example.test/en/';
        $assert(($seoPageEntries[$seoHomeUrl]['en'] ?? null) === $seoEnglishHomeUrl
            && ($seoPageEntries[$seoEnglishHomeUrl]['fa-IR'] ?? null) === $seoHomeUrl
            && ($seoPageEntries[$seoHomeUrl]['x-default'] ?? null) === $seoHomeUrl,
            'core SEO page sitemap emits reciprocal canonical hreflang for the selected translated homepage');
        $seoPostXml = cms_seo_sitemap_xml($pdo, ['site_url' => 'http://migration-test.example.test'], 'post');
        $seoPostEntries = $urlBlocks($seoPostXml);
        $assert(($seoPostEntries[$sourceArticleUrl]['en'] ?? null) === $translatedArticleUrl
            && ($seoPostEntries[$translatedArticleUrl]['fa-IR'] ?? null) === $sourceArticleUrl,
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
        $translatedCategoryUrl = 'http://migration-test.example.test/en/articles/category/legacy-category-en/';
        $assert(($seoCategoryEntries[$sourceCategoryUrl]['en'] ?? null) === $translatedCategoryUrl
            && ($seoCategoryEntries[$translatedCategoryUrl]['fa-IR'] ?? null) === $sourceCategoryUrl,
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
        $archiveSharedPackage = cms_multilingual_export_shared($pdo, 'en');
        $archiveSharedUpsert = $pdo->prepare(
            "INSERT INTO mod_multilingual_shared (component_key, locale, source_hash, translation, status)
             VALUES (:component_key, 'en', :source_hash, :translation, 'approved')
             ON DUPLICATE KEY UPDATE source_hash = VALUES(source_hash), translation = VALUES(translation), status = 'approved'"
        );
        foreach (($archiveSharedPackage['segments'] ?? []) as $sharedSegment) {
            $sharedTranslation = 'English';
            if (!cms_multilingual_translation_preserves_protected_tokens(
                (string) $sharedSegment['source'],
                $sharedTranslation,
                'en'
            ) || cms_multilingual_translation_is_source_copy((string) $sharedSegment['source'], $sharedTranslation, 'en')) {
                throw new RuntimeException('Could not create a valid English shared fixture for ' . (string) ($sharedSegment['key'] ?? 'unknown'));
            }
            $archiveSharedUpsert->execute([
                'component_key' => $sharedSegment['key'],
                'source_hash' => $sharedSegment['source_hash'],
                'translation' => $sharedTranslation,
            ]);
        }
        cms_multilingual_build_archive($pdo, 'en');
        $archiveRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'akampack' . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . 'articles';
        $archivePageOne = (string) file_get_contents($archiveRoot . DIRECTORY_SEPARATOR . 'index.html');
        $archivePageTwo = (string) file_get_contents($archiveRoot . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . '2' . DIRECTORY_SEPARATOR . 'index.html');
        $assert(str_contains($archivePageOne, 'rel="next" href="/en/articles/page/2/"')
            && str_contains($archivePageTwo, 'rel="prev" href="/en/articles/"')
            && str_contains($archivePageTwo, 'rel="canonical" href="http://migration-test.example.test/en/articles/page/2/"'),
            'translated article archive pagination renders page-two canonical and reciprocal previous/next links');
        $categoryArchiveRoot = $archiveRoot . DIRECTORY_SEPARATOR . 'category' . DIRECTORY_SEPARATOR . 'legacy-category-en';
        $categoryArchivePageTwo = (string) file_get_contents($categoryArchiveRoot . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . '2' . DIRECTORY_SEPARATOR . 'index.html');
        $assert(str_contains($categoryArchivePageTwo, 'rel="canonical" href="http://migration-test.example.test/en/articles/category/legacy-category-en/page/2/"')
            && str_contains($categoryArchivePageTwo, 'rel="prev" href="/en/articles/category/legacy-category-en/"'),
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
            $pdo, 'fa-IR', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
            '/article/source-guide/', 'article', $articlePublicId, 'index,follow'
        );
        $noindexEnglishDocument = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'English guide', '', '<p>English text</p>',
            '/en/article/guide-english/', 'article', $articlePublicId, 'noindex,follow'
        );
        $assert(!str_contains($noindexSourceDocument, '<link rel="alternate" hreflang="en"')
            && str_contains($noindexSourceDocument, 'href="/en/article/guide-english/"')
            && !str_contains($noindexEnglishDocument, '<link rel="alternate" hreflang=')
            && str_contains($noindexEnglishDocument, 'public-language-switcher'),
            'noindex translated pages remain available in the user switcher but are excluded from every document hreflang set');

        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'index,follow' WHERE locale = 'en'");
        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'noindex,follow' WHERE locale = 'fa-IR'");
        $noindexSourceDocument = cms_multilingual_build_document(
            $pdo, 'fa-IR', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
            '/article/source-guide/', 'article', $articlePublicId, 'noindex,follow'
        );
        $indexableEnglishDocument = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'English guide', '', '<p>English text</p>',
            '/en/article/guide-english/', 'article', $articlePublicId, 'index,follow'
        );
        $assert(!str_contains($noindexSourceDocument, '<link rel="alternate" hreflang=')
            && str_contains($noindexSourceDocument, 'public-language-switcher')
            && !str_contains($indexableEnglishDocument, '<link rel="alternate" hreflang="fa-IR"')
            && !str_contains($indexableEnglishDocument, '<link rel="alternate" hreflang="x-default"')
            && str_contains($indexableEnglishDocument, '<link rel="alternate" hreflang="en"'),
            'a noindex Persian source is omitted from translated hreflang and x-default while indexable locale peers remain linked; robots='
                . json_encode($pdo->query("SELECT locale, robots, is_enabled FROM mod_multilingual_languages ORDER BY locale")->fetchAll(PDO::FETCH_ASSOC))
                . '; alternate-tags=' . implode('|', preg_grep('/<link rel="alternate"/', preg_split('/(?=<link)/', $indexableEnglishDocument) ?: [])));
        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'index,follow' WHERE locale = 'fa-IR'");
        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'noindex,follow' WHERE locale = 'en'");
        $noindexEnglishArchive = cms_multilingual_build_document(
            $pdo, 'fa-IR', 'rtl', 'بلاگ', '', '<p>آرشیو فارسی</p>',
            '/blog/', 'article', '', 'index,follow', ['page' => 1]
        );
        $noindexCurrentArchive = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'Articles', '', '<p>English archive</p>',
            '/en/articles/', 'article', '', 'noindex,follow', ['page' => 1]
        );
        $assert(!str_contains($noindexEnglishArchive, '<link rel="alternate" hreflang="en"')
            && str_contains($noindexEnglishArchive, 'href="http://migration-test.example.test/en/articles/"')
            && !str_contains($noindexCurrentArchive, '<link rel="alternate" hreflang=')
            && str_contains($noindexCurrentArchive, 'public-language-switcher'),
            'noindex archive locales stay in navigation but never enter archive hreflang sets');

        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'noindex,follow' WHERE locale = 'fa-IR'");
        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'index,follow' WHERE locale = 'en'");
        $noindexSourceArchive = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'Articles', '', '<p>English archive</p>',
            '/en/articles/', 'article', '', 'index,follow', ['page' => 1]
        );
        $assert(!str_contains($noindexSourceArchive, '<link rel="alternate" hreflang="fa-IR"')
            && !str_contains($noindexSourceArchive, '<link rel="alternate" hreflang="x-default"')
            && str_contains($noindexSourceArchive, '<link rel="alternate" hreflang="en"')
            && str_contains($noindexSourceArchive, 'href="http://migration-test.example.test/blog/"'),
            'noindex Persian archive source is excluded from hreflang and x-default while its navigation link remains');

        $pdo->exec("UPDATE mod_multilingual_languages SET robots = 'index,follow' WHERE locale = 'fa-IR'");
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
            'fa-IR' => 'withdrawal-fa-' . $withdrawSuffix,
            'en' => 'withdrawal-en-' . $withdrawSuffix,
            'ar' => 'withdrawal-ar-' . $withdrawSuffix,
        ];
        $withdrawHash = str_repeat('e', 64);
        $withdrawSourcePath = 'published/fa-IR/article/' . $withdrawSlugs['fa-IR'] . '/index.html';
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
            $outputPath = 'published/' . $locale . '/article/' . $slug . '/index.html';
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
            if ($locale !== 'fa-IR') {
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
            'slug' => $withdrawSlugs['fa-IR'],
            'source_hash' => $withdrawHash,
            'author_id' => $authorId,
        ]);
        $pdo->prepare(
            "INSERT INTO mod_multilingual_source_outputs
                (output_key, source_content_id, source_hash, html_path, html_hash)
             VALUES (:output_key, :source_id, :source_hash, :html_path, :html_hash)"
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
            $assert(is_array($translation) && !cms_multilingual_rebuild_published_entry($pdo, $translation),
                'unpublishing a source rejects the published ' . $locale . ' translation output');
        }
        $withdrawSitemap = (string) file_get_contents($project . DIRECTORY_SEPARATOR . cms_multilingual_build_sitemap($pdo));
        $withdrawUrls = [
            'fa-IR' => 'http://migration-test.example.test/article/' . rawurlencode($withdrawSlugs['fa-IR']) . '/',
            'en' => 'http://migration-test.example.test/en/article/' . rawurlencode($withdrawSlugs['en']) . '/',
            'ar' => 'http://migration-test.example.test/ar/article/' . rawurlencode($withdrawSlugs['ar']) . '/',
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
            $assert(is_array($state) && $state['status'] === 'review' && (int) $state['equivalence_verified'] === 0,
                'unpublished source moves its ' . $locale . ' translation back to review and revokes equivalence verification');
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
        $deleteSourcePath = 'published/fa-IR/article/' . $deleteSourceSlug . '/index.html';
        $deleteEnglishPath = 'published/en/article/' . $deleteEnglishSlug . '/index.html';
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
            'fa-IR' => $deleteSourceFile,
            'en' => $deleteEnglishFile,
        ];
        foreach (['fa-IR', 'en'] as $locale) {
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
                 body_html_path, body_html_hash, pending_body_html_path, pending_body_html_hash,
                 source_revision, source_hash, equivalence_verified, published_at)
             VALUES (:source_id, 'article', 'en', :slug, 'Deleted translation fixture', 'published',
                     :html_path, :html_hash, :body_path, :body_hash, :pending_body_path, :pending_body_hash,
                     1, :source_hash, 1, CURRENT_TIMESTAMP)"
        )->execute([
            'source_id' => $deleteFixtureId,
            'slug' => $deleteEnglishSlug,
            'html_path' => 'published/en/article/' . $deleteEnglishSlug . '/index.html',
            'html_hash' => hash_file('sha256', $deleteEnglishFile),
            'body_path' => $deleteBodyPath,
            'body_hash' => hash('sha256', $deleteBodyHtml),
            'pending_body_path' => $deletePendingBodyPath,
            'pending_body_hash' => hash('sha256', $deletePendingBodyHtml),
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
        cms_multilingual_purge_deleted_source($pdo, $deleteFixtureId, 'fa-IR');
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
        foreach (['fa-IR' => $deleteSourceSlug, 'en' => $deleteEnglishSlug] as $locale => $slug) {
            $redirectPath = $publishedPath . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . '_redirects.html';
            $redirectData = is_file($redirectPath) ? json_decode((string) file_get_contents($redirectPath), true) : null;
            $deleteRedirects[$locale] = is_array($redirectData)
                && (int) ($redirectData['article:' . $slug]['status'] ?? 0) === 410;
        }
        $assert(!is_file($deleteSourceFile) && !is_file($deleteEnglishFile)
            && !is_file($deleteBodyFile) && !is_file($deletePendingBodyFile)
            && (int) $deletedTranslationCount->fetchColumn() === 0
            && (int) $deletedSourceOutputCount->fetchColumn() === 0
            && $deleteRedirects['fa-IR'] && $deleteRedirects['en'],
            'deleting a source purges Persian and disabled-locale public/private files, removes translation rows and records terminal 410 redirects');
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
            && isset($missingHomepageParsed['http://migration-test.example.test/en/articles/']),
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
        $renamedArticleUrl = 'http://migration-test.example.test/eng/article/guide-english/';
        $assert(!isset($renamedSitemap[$renamedArticleUrl]),
            'renaming an unready locale prefix does not expose translated sitemap locations prematurely');
        // Subsequent redirect and sitemap assertions use a ready locale fixture.
        $pdo->exec("UPDATE mod_multilingual_languages SET is_public_ready = 1 WHERE locale = 'en'");
        cms_multilingual_build_locale_map($pdo);
        cms_multilingual_build_sitemap($pdo);
        $localeMap = json_decode((string) file_get_contents($localeMapPath), true);
        $localeRedirects = json_decode((string) file_get_contents($localeRedirectsPath), true);
        $renamedSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $assert(($localeMap['eng'] ?? null) === 'en'
            && !isset($localeMap['en'])
            && !is_file($localePendingPath)
            && ($localeRedirects['en'] ?? null) === 'eng'
            && isset($renamedSitemap[$renamedArticleUrl])
            && ($renamedSitemap[$sourceArticleUrl]['en'] ?? null) === $renamedArticleUrl,
            'after readiness is restored, the new prefix, old-prefix redirect and reciprocal sitemap hreflang are published together');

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
        $disabledRedirectsExist = is_file($localeRedirectsPath);
        $disabledSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $assert(!isset($disabledLocaleMap['eng']) && !$disabledRedirectsExist
            && !is_file($localePendingPath)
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
        cms_multilingual_queue_source_equivalent_rebuilds($pdo, $articlePublicId, 'disabled-locale-check');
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
        $assert(!file_exists($disabledOutputMarker) && !is_dir($disabledOutputDirectory),
            'disabling a locale removes its complete generated public output directory');
        $disabledEnglishDocument = cms_multilingual_build_document(
            $pdo, 'fa-IR', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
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
        $assert(!empty($reenabledQueueStatus['en']['is_enabled'])
            && empty($reenabledQueueStatus['en']['is_public_ready'])
            && (int) $reenabledQueueStatus['en']['build_pending'] > 0
            && (int) $reenabledQueueStatus['en']['translation_pending'] > 0,
            'the language settings status reports current translation and output queues while a locale is being reactivated');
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
        $sharedReadinessBlocked = !cms_multilingual_shared_translations_complete($pdo, 'en');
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
        $assert($sharedReadinessBlocked,
            'a locale cannot pass shared-translation readiness while any current shared string lacks an approved current translation');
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
        $staleRecoveryResult = cms_multilingual_with_publish_lock(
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
        $translationProbeIds = [
            '00000000000000000000000001',
            '00000000000000000000000002',
            '00000000000000000000000003',
            '00000000000000000000000004',
        ];
        $pdo->prepare(
            "DELETE FROM mod_multilingual_translation_jobs
             WHERE source_content_id IN (:id1, :id2, :id3, :id4) AND locale = 'en'"
        )->execute([
            'id1' => $translationProbeIds[0], 'id2' => $translationProbeIds[1],
            'id3' => $translationProbeIds[2], 'id4' => $translationProbeIds[3],
        ]);
        $staleTranslationInsert = $pdo->prepare(
            "INSERT INTO mod_multilingual_translation_jobs
                (source_content_id, locale, source_hash, status, attempts, updated_at)
             VALUES (:source_id, 'en', :source_hash, 'processing', :attempts,
                     DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 11 MINUTE))"
        );
        foreach ($translationProbeIds as $probeIndex => $probeId) {
            $staleTranslationInsert->execute([
                'source_id' => $probeId,
                'source_hash' => hash('sha256', 'translation-worker-recovery-' . $probeIndex),
                'attempts' => $probeIndex === 1 || $probeIndex === 3 ? 5 : 2,
            ]);
        }
        $translationProbeHashes = [];
        foreach ($translationProbeIds as $probeIndex => $probeId) {
            $translationProbeHashes[$probeId] = hash('sha256', 'translation-worker-recovery-' . $probeIndex);
        }
        $translationProbeDuplicate = $pdo->prepare(
            "INSERT INTO mod_multilingual_translation_jobs
                (source_content_id, locale, source_hash, status, attempts)
             VALUES (:source_id, 'en', :source_hash, :status, 0)"
        );
        $translationProbeDuplicate->execute([
            'source_id' => $translationProbeIds[2], 'source_hash' => $translationProbeHashes[$translationProbeIds[2]],
            'status' => 'pending',
        ]);
        $translationProbeDuplicate->execute([
            'source_id' => $translationProbeIds[3], 'source_hash' => $translationProbeHashes[$translationProbeIds[3]],
            'status' => 'failed',
        ]);
        $translationRecoveryResult = cms_multilingual_recover_stale_translation_jobs($pdo);
        $translationProbeRows = $pdo->prepare(
            "SELECT source_content_id, status FROM mod_multilingual_translation_jobs
             WHERE source_content_id IN (:id1, :id2, :id3, :id4) AND locale = 'en'"
        );
        $translationProbeRows->execute([
            'id1' => $translationProbeIds[0], 'id2' => $translationProbeIds[1],
            'id3' => $translationProbeIds[2], 'id4' => $translationProbeIds[3],
        ]);
        $translationProbeStates = [];
        foreach ($translationProbeRows->fetchAll(PDO::FETCH_ASSOC) as $translationProbeRow) {
            $translationProbeStates[(string) $translationProbeRow['source_content_id']][(string) $translationProbeRow['status']] = true;
        }
        $assert(isset($translationProbeStates[$translationProbeIds[0]]['pending'])
            && isset($translationProbeStates[$translationProbeIds[1]]['failed'])
            && isset($translationProbeStates[$translationProbeIds[2]]['failed'])
            && isset($translationProbeStates[$translationProbeIds[2]]['pending'])
            && isset($translationProbeStates[$translationProbeIds[3]]['failed'])
            && !isset($translationProbeStates[$translationProbeIds[3]]['processing'])
            && (int) ($translationRecoveryResult['requeued'] ?? 0) >= 1
            && (int) ($translationRecoveryResult['failed'] ?? 0) >= 3,
            'stale provider translation jobs recover with bounded retries and preserve pending or failed duplicates safely');
        $pdo->prepare(
            "DELETE FROM mod_multilingual_translation_jobs
             WHERE source_content_id IN (:id1, :id2, :id3, :id4) AND locale = 'en'"
        )->execute([
            'id1' => $translationProbeIds[0], 'id2' => $translationProbeIds[1],
            'id3' => $translationProbeIds[2], 'id4' => $translationProbeIds[3],
        ]);

        $reenabledSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $assert(!isset($reenabledSitemap[$renamedArticleUrl])
            && cms_multilingual_finalize_locale_readiness($pdo) === 0,
            'an unready locale is excluded from sitemap and cannot finalize while translations or output jobs remain');
        $reactivatedBuilds = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_build_queue
             WHERE locale = 'en' AND target_type = 'entry' AND status = 'pending'"
        );
        $reactivatedBuilds->execute();
        $assert((int) $reactivatedBuilds->fetchColumn() >= $publishedEnglishRowsBeforeDisable,
            're-enabling a locale queues every retained published translation for a fresh HTML rebuild');
        // Subsequent sitemap and slug-edit fixtures exercise an already-ready locale;
        // the production readiness transition is covered by the assertions above.
        $pdo->prepare("UPDATE mod_multilingual_languages SET is_public_ready = 1 WHERE locale = 'en'")->execute();
        cms_multilingual_build_locale_map($pdo);
        cms_multilingual_build_sitemap($pdo);

        // A later source revision must revive completed or failed queue rows.
        $pdo->beginTransaction();
        $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status, attempts)
             VALUES ('entry', :source_id, 'fa-IR', 'previous-source-revision', 'done', 4),
                    ('entry', :source_id, 'en', 'previous-source-revision', 'done', 4)
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'done',
                 attempts = 4, updated_at = CURRENT_TIMESTAMP"
        )->execute(['source_id' => $articlePublicId]);
        cms_multilingual_queue_source_changes($pdo, [$articlePublicId], 'queue-retry-regression');
        $revivedQueue = $pdo->prepare(
            "SELECT locale, status, attempts FROM mod_multilingual_build_queue
             WHERE target_type = 'entry' AND target_key = :source_id
               AND locale IN ('fa-IR', 'en') AND status = 'pending' ORDER BY locale"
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
        cms_multilingual_record_slug_redirect($slugRedirectRoot, 'en', 'article', 'guide-english', 'guide-english-updated', 301);
        $pdo->prepare(
            "UPDATE mod_multilingual_entries SET slug = 'guide-english-updated'
             WHERE source_content_id = :source_id AND locale = 'en' AND content_type = 'article'"
        )->execute(['source_id' => $articlePublicId]);
        cms_multilingual_build_sitemap($pdo);
        $slugEditedSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $oldPrefixArticleUrl = 'http://migration-test.example.test/eng/article/guide-english/';
        $updatedArticleUrl = 'http://migration-test.example.test/eng/article/guide-english-updated/';
        $updatedSourceDocument = cms_multilingual_build_document(
            $pdo, 'fa-IR', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
            '/article/source-guide/', 'article', $articlePublicId
        );
        $updatedEnglishDocument = cms_multilingual_build_document(
            $pdo, 'en', 'ltr', 'English guide', '', '<p>English text</p>',
            '/eng/article/guide-english-updated/', 'article', $articlePublicId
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
        $assert(($slugRedirects['article:guide-english']['slug'] ?? null) === 'guide-english-updated',
            'translated slug edit records the old public URL as a permanent redirect to the new slug');

        // Withdrawing a translation removes it from actual source HTML and all sitemap alternates.
        $pdo->exec(
            "UPDATE mod_multilingual_entries SET status = 'draft'
             WHERE source_content_id = " . $pdo->quote($articlePublicId) . " AND locale = 'en' AND content_type = 'article'"
        );
        cms_multilingual_build_sitemap($pdo);
        $withdrawnSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $withdrawnSourceDocument = cms_multilingual_build_document(
            $pdo, 'fa-IR', 'rtl', 'راهنمای فارسی', '', '<p>متن فارسی</p>',
            '/article/source-guide/', 'article', $articlePublicId
        );
        $assert(!isset($withdrawnSitemap[$updatedArticleUrl])
            && !isset($withdrawnSitemap[$sourceArticleUrl]['en'])
            && !str_contains($withdrawnSourceDocument, 'hreflang="en"')
            && !str_contains($withdrawnSourceDocument, $updatedArticleUrl),
            'withdrawing a translation removes its URL, hreflang and language-switcher link from public outputs');
        $pdo->exec(
            "UPDATE mod_multilingual_entries SET status = 'published'
             WHERE source_content_id = " . $pdo->quote($articlePublicId) . " AND locale = 'en' AND content_type = 'article'"
        );
        $pdo->exec(
            "UPDATE mod_multilingual_entries SET slug = 'guide-english'
             WHERE source_content_id = " . $pdo->quote($articlePublicId) . " AND locale = 'en' AND content_type = 'article'"
        );
        cms_multilingual_build_sitemap($pdo);
        $currentTranslatedArticleUrl = 'http://migration-test.example.test/eng/article/guide-english/';
        cms_multilingual_save_entry_robots($pdo, $articlePublicId, 'en', 'noindex,follow');
        $savedTranslationRobots = $pdo->prepare(
            'SELECT robots FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = :locale'
        );
        $savedTranslationRobots->execute(['source_id' => $articlePublicId, 'locale' => 'en']);
        $robotsSavedSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $translatedRobotsHtmlPath = $project . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR
            . 'en' . DIRECTORY_SEPARATOR . 'article' . DIRECTORY_SEPARATOR . 'guide-english' . DIRECTORY_SEPARATOR . 'index.html';
        $translatedRobotsHtml = is_file($translatedRobotsHtmlPath) ? (string) file_get_contents($translatedRobotsHtmlPath) : '';
        $savedRobotsValue = $savedTranslationRobots->fetchColumn();
        $assert($savedRobotsValue === 'noindex,follow'
            && !isset($robotsSavedSitemap[$currentTranslatedArticleUrl])
            && !isset($robotsSavedSitemap[$sourceArticleUrl]['en'])
            && str_contains($translatedRobotsHtml, '<meta name="robots" content="noindex,follow">'),
            'saving a translated page robots override persists noindex in the document and removes its URL and hreflang from the generated sitemap; stored='
            . var_export($savedRobotsValue, true) . '; urls=' . implode(' | ', array_keys($robotsSavedSitemap))
            . '; source-alternates=' . json_encode($robotsSavedSitemap[$sourceArticleUrl] ?? [], JSON_UNESCAPED_SLASHES)
            . '; html=' . $translatedRobotsHtml);
        cms_multilingual_save_entry_robots($pdo, $articlePublicId, 'en', null);
        $robotsResetSitemap = $urlBlocks((string) file_get_contents($sitemapFile));
        $translatedRobotsHtml = is_file($translatedRobotsHtmlPath) ? (string) file_get_contents($translatedRobotsHtmlPath) : '';
        $assert(isset($robotsResetSitemap[$currentTranslatedArticleUrl])
            && ($robotsResetSitemap[$sourceArticleUrl]['en'] ?? null) === $currentTranslatedArticleUrl
            && str_contains($translatedRobotsHtml, '<meta name="robots" content="index,follow">'),
            'clearing a translated page robots override restores the locale default in HTML and reciprocal sitemap links');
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
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 26,
        'idempotent reapplication creates no duplicate history');

    // Simulate a process crash after the final DDL changes committed but before
    // their history rows were inserted. The runner must recognize exact schemas.
    $pdo->exec("DELETE FROM schema_migrations WHERE version IN ('023_site_favicon', '024_default_article_category', '025_site_sync_bridge', '026_contact_form_email')");
    [$recoveryExit, $recoveryOut, $recoveryErr] = $runMigration(['--apply']);
    $assert($recoveryExit === 0, 'runner recovers exact pre-existing 023/024/025/026 schemas after interrupted history writes: ' . $recoveryErr);
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 26,
        'crash-recovery run restores the four missing final history rows');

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
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 26,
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
        foreach (['mod_multilingual_categories', 'mod_multilingual_languages', 'mod_multilingual_entries', 'mod_multilingual_shared', 'mod_multilingual_build_queue', 'mod_multilingual_translation_jobs', 'mod_multilingual_prefix_redirects', 'mod_multilingual_source_outputs'] as $table) {
            $cleanupPdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
    } catch (Throwable) {
        // Preserve the original integration failure if the database is unavailable during cleanup.
    }
    if (file_exists($configPath) && !is_link($configPath)) @unlink($configPath);
    $removeTree($private);
}
