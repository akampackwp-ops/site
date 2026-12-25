<?php
declare(strict_types=1);

/** Real MariaDB integration tests for the CLI migration runner and recovery guards. */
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

try {
    $siteId = $uuid();
    $installationId = $uuid();
    $config = [
        'site_name' => 'Kaveh Migration Integration',
        'site_id' => $siteId,
        'installation_id' => $installationId,
        'brand_reference_folder' => 'akampack/docs-brand',
        'site_origin' => 'https://migration-test.invalid',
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
        && str_contains($planOut, 'Pending migrations: 15'),
        'upgrade plan distinguishes the five installer-owned migrations from 15 supported upgrades');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 5,
        'read-only upgrade plan does not change the five existing history rows');

    [$applyExit, $applyOut, $applyErr] = $runMigration(['--apply']);
    $assert($applyExit === 0, 'all 20 migrations apply on MariaDB: ' . $applyErr);
    $assert(str_contains($applyOut, 'Migration run completed.'), 'runner confirms successful schema application');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 20,
        'all 20 migrations are recorded exactly once');

    $history = $pdo->query('SELECT version, checksum FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_ASSOC);
    $assert(count($manifest) === 20 && count($history) === 20, 'code manifest and MariaDB history have matching lengths');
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
    $assert($columnExists('site_menus', 'overlay_enabled'), 'migration 019 adds the navigation overlay setting');
    $assert($columnExists('site_settings', 'footer_menu_slug'), 'migration 019 adds the footer menu setting');
    $storedName = $pdo->query(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items' AND COLUMN_NAME = 'stored_name'"
    )->fetchColumn();
    $assert(strtolower((string) $storedName) === 'varchar(255)', 'migration 020 expands media stored_name to 255 characters');

    require_once $project . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'multilingual' . DIRECTORY_SEPARATOR . 'translation_service.php';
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


    [$repeatExit, $repeatOut, $repeatErr] = $runMigration(['--apply']);
    $assert($repeatExit === 0, 'reapplying an up-to-date migration set is idempotent: ' . $repeatErr);
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 20,
        'idempotent reapplication creates no duplicate history');

    // Simulate a process crash after both final DDL changes committed but before
    // their history rows were inserted. The runner must recognize exact schemas.
    $pdo->exec("DELETE FROM schema_migrations WHERE version IN ('019_navigation_appearance', '020_media_original_filenames')");
    [$recoveryExit, $recoveryOut, $recoveryErr] = $runMigration(['--apply']);
    $assert($recoveryExit === 0, 'runner recovers exact pre-existing 019/020 schemas after interrupted history writes: ' . $recoveryErr);
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 20,
        'crash-recovery run restores the two missing history rows');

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
    $assert((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 20,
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
    try {
        $cleanupPdo = new PDO(
            sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $name),
            $user,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $cleanupPdo->exec('DROP TABLE IF EXISTS mod_multilingual_categories');
        $cleanupPdo->exec('DROP TABLE IF EXISTS mod_multilingual_languages');
    } catch (Throwable) {
        // Preserve the original integration failure if the database is unavailable during cleanup.
    }
    if (file_exists($configPath) && !is_link($configPath)) @unlink($configPath);
    $removeTree($private);
}
