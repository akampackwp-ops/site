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
    $contentMigration = '007_create_content_items';
    $mediaMigration = '008_create_media_items';
    $legacyMediaVisibilityMigration = '009_add_media_visibility';
    $contentSeoKeywordMigration = '013_add_content_seo_keyword';
    $mediaVisibilityRemovalMigration = '014_remove_media_visibility';
    $userProfileNamesMigration = '015_add_user_profile_names';
    $menuFooterBuilderMigration = '016_menu_footer_builder';
    $homepagePagesMigration = '017_site_homepage_pages';
    $contentCategoriesMigration = '018_create_content_categories';
    $navigationAppearanceMigration = '019_navigation_appearance';
    $navigationAppearanceMigrationSql = null;
    foreach ($manifest as $registeredMigration) {
        if ($registeredMigration['version'] === $navigationAppearanceMigration) {
            $navigationAppearanceMigrationSql = $registeredMigration['sql'];
            break;
        }
    }
    if (!is_string($navigationAppearanceMigrationSql)) {
        throw new RuntimeException('Registered migration 019 SQL is unavailable.');
    }
    $mediaOriginalFilenameMigration = '020_media_original_filenames';
    $contentRobotsMigration = '021_add_content_robots';
    $mediaContentSha256Migration = '022_add_media_content_sha256';
    $siteFaviconMigration = '023_add_site_favicon';
    $defaultArticleCategoryMigration = '024_default_article_category';
    $siteSyncBridgeMigration = '025_site_sync_bridge';
    $contactFormEmailMigration = '026_contact_form_email';
    $menuSlugCollationMigration = '027_normalize_menu_slug_collations';
    $menusMigration = '010_create_site_menus';
    $settingsMigration = '011_create_site_settings';
    $primaryMenuSettingMigration = '012_add_primary_menu_setting';
    $allowedPending = [$authVersionMigration, $contentMigration, $mediaMigration, $legacyMediaVisibilityMigration, $menusMigration, $settingsMigration, $primaryMenuSettingMigration, $contentSeoKeywordMigration, $mediaVisibilityRemovalMigration, $userProfileNamesMigration, $menuFooterBuilderMigration, $homepagePagesMigration, $contentCategoriesMigration, $navigationAppearanceMigration, $mediaOriginalFilenameMigration, $contentRobotsMigration, $mediaContentSha256Migration, $siteFaviconMigration, $defaultArticleCategoryMigration, $siteSyncBridgeMigration, $contactFormEmailMigration, $menuSlugCollationMigration];
    foreach ($plan['pending'] as $migration) {
        if (!in_array($migration['version'], $allowedPending, true)) {
            throw new RuntimeException(
                'This runner supports only explicitly reviewed migration paths through 027; a pending migration beyond the reviewed 027 path requires a separately reviewed upgrade path.'
            );
        }
    }

    $menuFooterBuilderState = cms_migration_menu_footer_builder_database_state($pdo);
    $menuFooterBuilderIsRecorded = in_array($menuFooterBuilderMigration, $plan['applied'], true);
    if ($menuFooterBuilderState['status'] === 'inconsistent'
        || ($menuFooterBuilderIsRecorded && $menuFooterBuilderState['status'] !== 'present')) {
        throw new RuntimeException('The menu/footer builder columns, index or relationship do not match migration 016.');
    }

    $userProfileNamesState = cms_migration_user_profile_names_database_state($pdo);
    $userProfileNamesIsRecorded = in_array($userProfileNamesMigration, $plan['applied'], true);
    if ($userProfileNamesState === 'inconsistent'
        || ($userProfileNamesIsRecorded && $userProfileNamesState !== 'present')) {
        throw new RuntimeException('The users profile-name columns do not match migration 015.');
    }

    $authVersionColumnState = cms_migration_auth_version_database_state($pdo);
    if ($authVersionColumnState === 'inconsistent') {
        throw new RuntimeException('The users.auth_version column exists but does not match migration 006 exactly.');
    }
    $authVersionIsRecorded = in_array($authVersionMigration, $plan['applied'], true);
    if ($authVersionIsRecorded && $authVersionColumnState !== 'present') {
        throw new RuntimeException('Migration 006 is recorded but its auth_version column is missing.');
    }

    $contentSchemaState = cms_migration_content_schema_state($pdo);
    $contentMigrationIsRecorded = in_array($contentMigration, $plan['applied'], true);
    if ($contentSchemaState === 'inconsistent'
        || ($contentMigrationIsRecorded && $contentSchemaState !== 'present')) {
        throw new RuntimeException(
            'The content_items table does not match migration 007 (schema state: '
            . $contentSchemaState . '; migration recorded: '
            . ($contentMigrationIsRecorded ? 'yes' : 'no') . ').'
        );
    }

    $mediaSchemaState = cms_migration_media_schema_state($pdo);
    $mediaMigrationIsRecorded = in_array($mediaMigration, $plan['applied'], true);
    if ($mediaSchemaState === 'inconsistent'
        || ($mediaMigrationIsRecorded && $mediaSchemaState !== 'present')) {
        throw new RuntimeException('The media_items table does not match the recorded migration 008 schema.');
    }

    $contentSeoKeywordState = cms_migration_content_seo_keyword_state($pdo);
    $contentSeoKeywordIsRecorded = in_array($contentSeoKeywordMigration, $plan['applied'], true);
    if ($contentSeoKeywordState === 'inconsistent'
        || ($contentSeoKeywordIsRecorded && $contentSeoKeywordState !== 'present')) {
        throw new RuntimeException('The content_items.seo_keyword column does not match the recorded migration 013 schema.');
    }

    $mediaVisibilityColumnCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items'
           AND COLUMN_NAME = 'visibility'"
    )->fetchColumn();
    $mediaVisibilityRemovalIsRecorded = in_array($mediaVisibilityRemovalMigration, $plan['applied'], true);
    if ($mediaVisibilityColumnCount > 1
        || ($mediaVisibilityRemovalIsRecorded && $mediaVisibilityColumnCount !== 0)) {
        throw new RuntimeException('The media visibility removal migration does not match the database schema.');
    }

    $menusSchemaState = cms_migration_menus_schema_state($pdo);
    $menusMigrationIsRecorded = in_array($menusMigration, $plan['applied'], true);
    if ($menusSchemaState === 'inconsistent'
        || ($menusMigrationIsRecorded && $menusSchemaState !== 'present')) {
        throw new RuntimeException('The site menu tables do not match the recorded migration 010 schema.');
    }

    $settingsSchemaState = cms_migration_settings_schema_state($pdo);
    $settingsMigrationIsRecorded = in_array($settingsMigration, $plan['applied'], true);
    if ($settingsSchemaState === 'inconsistent'
        || ($settingsMigrationIsRecorded && $settingsSchemaState !== 'present')) {
        throw new RuntimeException('The site_settings table does not match the recorded migration 011 schema.');
    }

    $homepagePagesMigrationIsRecorded = in_array($homepagePagesMigration, $plan['applied'], true);
    $homepagePagesState = cms_migration_homepage_pages_schema_state($pdo);
    if ($homepagePagesState === 'inconsistent'
        || ($homepagePagesMigrationIsRecorded && $homepagePagesState !== 'present')) {
        throw new RuntimeException('The homepage page columns, indexes or relationships do not match migration 017.');
    }

    $categoryMigrationIsRecorded = in_array($contentCategoriesMigration, $plan['applied'], true);
    $categorySchemaState = cms_migration_category_schema_state($pdo);
    if ($categorySchemaState === 'inconsistent'
        || ($categoryMigrationIsRecorded && $categorySchemaState !== 'present')) {
        throw new RuntimeException('The content category tables do not match the recorded migration 018 schema.');
    }

    $mediaOriginalFilenameState = cms_migration_media_original_filename_database_state($pdo);
    $mediaContentSha256State = cms_migration_media_content_sha256_database_state($pdo);
    $mediaContentSha256IsRecorded = in_array($mediaContentSha256Migration, $plan['applied'], true);
    $faviconSchemaState = cms_migration_site_favicon_schema_state($pdo);
    $contactFormEmailSchemaState = cms_migration_contact_form_email_schema_state($pdo);
    $contactFormEmailIsRecorded = in_array($contactFormEmailMigration, $plan['applied'], true);
    if ($contactFormEmailSchemaState === 'inconsistent'
        || ($contactFormEmailIsRecorded && $contactFormEmailSchemaState !== 'present')) {
        throw new RuntimeException('The site_settings.contact_form_email column does not match migration 026.');
    }
    $siteFaviconIsRecorded = in_array($siteFaviconMigration, $plan['applied'], true);
    $defaultArticleCategoryState = cms_migration_default_article_category_schema_state($pdo);
    $siteSyncBridgeState = cms_migration_site_sync_bridge_database_state($pdo);
    $siteSyncBridgeIsRecorded = in_array($siteSyncBridgeMigration, $plan['applied'], true);
    if ($siteSyncBridgeState === 'inconsistent'
        || ($siteSyncBridgeIsRecorded && $siteSyncBridgeState !== 'present')) {
        throw new RuntimeException('The site sync bridge tables do not match migration 025.');
    }


    $defaultArticleCategoryIsRecorded = in_array($defaultArticleCategoryMigration, $plan['applied'], true);
    if ($defaultArticleCategoryState === 'inconsistent' || $defaultArticleCategoryState === 'partial') {
        throw new RuntimeException('Migration 024 default article category schema is partial or inconsistent; no automatic DDL was attempted.');
    }
    if ($defaultArticleCategoryIsRecorded && $defaultArticleCategoryState === 'missing' && $apply) {
        $defaultArticleCategorySql = null;
        foreach ($manifest as $registeredMigration) {
            if ($registeredMigration['version'] === $defaultArticleCategoryMigration) {
                $defaultArticleCategorySql = $registeredMigration['sql'];
                break;
            }
        }
        if (!is_string($defaultArticleCategorySql)) {
            throw new RuntimeException('Registered migration 024 SQL is unavailable for safe recovery.');
        }
        $pdo->exec($defaultArticleCategorySql);
        $defaultArticleCategoryState = cms_migration_default_article_category_schema_state($pdo);
        if ($defaultArticleCategoryState !== 'present') {
            throw new RuntimeException('Migration 024 recovery did not reach its exact schema postcondition.');
        }
    }
    if ($defaultArticleCategoryIsRecorded && $defaultArticleCategoryState === 'missing' && !$apply) {
        fwrite(STDOUT, "Migration 024 is recorded but its schema is missing; use --apply to repair it.\\n");
    }
    if ($faviconSchemaState === 'inconsistent'
        || ($siteFaviconIsRecorded && $faviconSchemaState !== 'present')) {
        throw new RuntimeException('The site_settings.favicon_media_public_id column does not match migration 023.');
    }

    if ($mediaContentSha256State === 'inconsistent'
        || ($mediaContentSha256IsRecorded && $mediaContentSha256State !== 'present')) {
        throw new RuntimeException('The media_items.content_sha256 column or lookup index does not match migration 022.');
    }

    $contentRobotsState = cms_migration_content_robots_state($pdo);
    $contentRobotsIsRecorded = in_array($contentRobotsMigration, $plan['applied'], true);
    if ($contentRobotsState === 'inconsistent' || ($contentRobotsIsRecorded && $contentRobotsState !== 'present')) {
        throw new RuntimeException('The content_items.robots column does not match migration 021.');
    }
    $mediaOriginalFilenameIsRecorded = in_array($mediaOriginalFilenameMigration, $plan['applied'], true);
    if ($mediaOriginalFilenameState === 'inconsistent'
        || ($mediaOriginalFilenameIsRecorded && $mediaOriginalFilenameState !== 'present')) {
        throw new RuntimeException('The media_items.stored_name column does not match the recorded migration 020 schema.');
    }

    $navigationAppearanceState = cms_migration_navigation_appearance_schema_state($pdo);
    $navigationAppearanceIsRecorded = in_array($navigationAppearanceMigration, $plan['applied'], true);
    // Migration 027 is the reviewed recovery path for missing menu FKs and
    // same-family utf8mb4 collation drift. Do not let the older 012/019
    // preflight guards reject that exact repairable state before 027 runs.
    $menuSlugCollationCanRepair = in_array(
        $menuSlugCollationMigration,
        array_column($plan['pending'], 'version'),
        true
    ) && cms_migration_menu_slug_collation_schema_state($pdo) === 'needs_repair';
    if ($navigationAppearanceState === 'inconsistent' && !$menuSlugCollationCanRepair) {
        throw new RuntimeException('The menu and footer appearance schema is partially present or inconsistent with migration 019.');
    }
    $applyNavigationAppearanceMigration = static function () use ($pdo, $navigationAppearanceMigrationSql): void {
        $statements = preg_split('/;\\s*(?:\\r?\\n|$)/', trim($navigationAppearanceMigrationSql));
        $statements = is_array($statements)
            ? array_values(array_filter($statements, static fn (string $sql): bool => trim($sql) !== ''))
            : [];
        if (count($statements) !== 2) throw new RuntimeException('Migration 019 does not contain its two reviewed ALTER statements.');
        foreach (['site_menus', 'site_settings'] as $index => $table) {
            $state = cms_migration_navigation_appearance_table_state($pdo, $table);
            if ($state === 'inconsistent') throw new RuntimeException('Migration 019 table ' . $table . ' is partially present or inconsistent.');
            if ($state === 'missing') $pdo->exec(trim($statements[$index]));
        }
        if (cms_migration_navigation_appearance_schema_state($pdo) !== 'present') {
            throw new RuntimeException('Migration 019 repair failed its exact schema postcondition.');
        }
    };
    if ($navigationAppearanceIsRecorded && in_array($navigationAppearanceState, ['missing', 'partial'], true)) {
        if ($apply) {
            $applyNavigationAppearanceMigration();
            $navigationAppearanceState = 'present';
        } else {
            fwrite(STDOUT, "Migration 019 is recorded but its schema is missing or partial; use --apply to repair it.\\n");
        }
    } elseif ($navigationAppearanceIsRecorded && $navigationAppearanceState !== 'present' && !$menuSlugCollationCanRepair) {
        throw new RuntimeException('The menu and footer appearance schema does not match the recorded migration 019.');
    }

    $primaryMenuSettingState = cms_migration_primary_menu_setting_schema_state($pdo);
    $primaryMenuSettingIsRecorded = in_array($primaryMenuSettingMigration, $plan['applied'], true);
    if (($primaryMenuSettingState === 'inconsistent'
        || ($primaryMenuSettingIsRecorded && $primaryMenuSettingState !== 'present'))
        && !$menuSlugCollationCanRepair) {
        throw new RuntimeException('The primary menu setting does not match the recorded migration 012 schema.');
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
    fwrite(STDOUT, "Migration 015 profile-name schema state: " . $userProfileNamesState . "\n");
    fwrite(STDOUT, "Migration 016 menu/footer schema state: " . $menuFooterBuilderState['status'] . "\n");
    fwrite(STDOUT, "Migration 007 content schema state: " . $contentSchemaState . "\n");
    fwrite(STDOUT, "Migration 008 media schema state: " . $mediaSchemaState . "\n");
    fwrite(STDOUT, "Migration 009 legacy media column count: " . $mediaVisibilityColumnCount . "\n");
    fwrite(STDOUT, "Migration 013 SEO keyword state: " . $contentSeoKeywordState . "\n");
    fwrite(STDOUT, "Migration 014 media visibility column count: " . $mediaVisibilityColumnCount . "\n");
    fwrite(STDOUT, "Migration 010 menu schema state: " . $menusSchemaState . "\n");
    fwrite(STDOUT, "Migration 011 settings schema state: " . $settingsSchemaState . "\n");
    fwrite(STDOUT, "Migration 020 stored_name schema state: " . $mediaOriginalFilenameState . "\n");
    fwrite(STDOUT, "Migration 021 content robots schema state: " . $contentRobotsState . "\n");
    fwrite(STDOUT, "Migration 022 media digest schema state: " . $mediaContentSha256State . "\n");
    fwrite(STDOUT, "Migration 023 site favicon schema state: " . $faviconSchemaState . "\n");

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
            } elseif ($migration['version'] === $contentMigration && $contentSchemaState === 'missing') {
                // CREATE TABLE IF NOT EXISTS permits a safe retry if the process
                // stopped after the table DDL committed but before history insert.
                $pdo->exec($migration['sql']);
                $contentSchemaState = cms_migration_content_schema_state($pdo);
                if ($contentSchemaState !== 'present') {
                    throw new RuntimeException('Migration 007 ran but its exact content schema postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $mediaMigration && $mediaSchemaState === 'missing') {
                // Accept only an exact media table after DDL, including crash recovery.
                $pdo->exec($migration['sql']);
                $mediaSchemaState = cms_migration_media_schema_state($pdo);
                if ($mediaSchemaState !== 'present') {
                    throw new RuntimeException('Migration 008 ran but its exact media schema postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $legacyMediaVisibilityMigration) {
                if ($mediaVisibilityColumnCount === 0) {
                    $pdo->exec($migration['sql']);
                }
                $mediaVisibilityColumnCount = (int) $pdo->query(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items'
                       AND COLUMN_NAME = 'visibility'"
                )->fetchColumn();
                $mediaSchemaState = cms_migration_media_schema_state($pdo);
                if ($mediaVisibilityColumnCount !== 1 || $mediaSchemaState !== 'present') {
                    throw new RuntimeException('Legacy migration 009 did not reach its verified historical schema; history was not recorded.');
                }
            } elseif ($migration['version'] === $contentSeoKeywordMigration && $contentSeoKeywordState === 'missing') {
                $pdo->exec($migration['sql']);
                $contentSeoKeywordState = cms_migration_content_seo_keyword_state($pdo);
                if ($contentSeoKeywordState !== 'present') {
                    throw new RuntimeException('Migration 013 ran but its exact SEO keyword postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $mediaVisibilityRemovalMigration) {
                if ($mediaVisibilityColumnCount === 1) {
                    $pdo->exec($migration['sql']);
                }
                $mediaVisibilityColumnCount = (int) $pdo->query(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items'
                       AND COLUMN_NAME = 'visibility'"
                )->fetchColumn();
                $mediaSchemaState = cms_migration_media_schema_state($pdo);
                if ($mediaVisibilityColumnCount !== 0 || $mediaSchemaState !== 'present') {
                    throw new RuntimeException('Migration 014 ran but its exact media schema postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $menusMigration && $menusSchemaState === 'missing') {
                $pdo->exec($migration['sql']);
                $menusSchemaState = cms_migration_menus_schema_state($pdo);
                if ($menusSchemaState !== 'present') {
                    throw new RuntimeException('Migration 010 ran but its exact menu schema postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $settingsMigration && $settingsSchemaState === 'missing') {
                $pdo->exec($migration['sql']);
                $settingsSchemaState = cms_migration_settings_schema_state($pdo);
                if ($settingsSchemaState !== 'present') {
                    throw new RuntimeException('Migration 011 ran but its exact settings schema postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $primaryMenuSettingMigration && $primaryMenuSettingState === 'missing') {
                $pdo->exec($migration['sql']);
                $primaryMenuSettingState = cms_migration_primary_menu_setting_schema_state($pdo);
                if ($primaryMenuSettingState !== 'present') {
                    throw new RuntimeException('Migration 012 ran but its exact primary menu setting postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $userProfileNamesMigration && $userProfileNamesState === 'missing') {
                $pdo->exec($migration['sql']);
                $userProfileNamesState = cms_migration_user_profile_names_database_state($pdo);
                if ($userProfileNamesState !== 'present') {
                    throw new RuntimeException('Migration 015 ran but its exact profile-name postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $menuFooterBuilderMigration) {
                $statements = preg_split('/;\\s*(?:\\r?\\n|$)/', trim($migration['sql']));
                $statements = is_array($statements)
                    ? array_values(array_filter($statements, static fn (string $sql): bool => trim($sql) !== ''))
                    : [];
                if (count($statements) !== 3) {
                    throw new RuntimeException('Migration 016 does not contain its three reviewed ALTER statements.');
                }
                foreach (['items', 'menu', 'settings'] as $index => $component) {
                    if ($menuFooterBuilderState[$component] === 'missing') {
                        $pdo->exec(trim($statements[$index]));
                        $menuFooterBuilderState = cms_migration_menu_footer_builder_database_state($pdo);
                        if ($menuFooterBuilderState['status'] === 'inconsistent'
                            || $menuFooterBuilderState[$component] !== 'present') {
                            throw new RuntimeException('Migration 016 component ' . $component . ' failed its schema postcondition; history was not recorded.');
                        }
                    }
                }
                if ($menuFooterBuilderState['status'] !== 'present') {
                    throw new RuntimeException('Migration 016 did not reach its complete verified schema; history was not recorded.');
                }
            } elseif ($migration['version'] === $contentCategoriesMigration) {
                $statements = preg_split('/;\\s*(?:\\r?\\n|$)/', trim($migration['sql']));
                $statements = is_array($statements)
                    ? array_values(array_filter($statements, static fn (string $sql): bool => trim($sql) !== ''))
                    : [];
                if (count($statements) !== 2) {
                    throw new RuntimeException('Migration 018 does not contain its two reviewed CREATE TABLE statements.');
                }
                $statementByTable = [];
                foreach ($statements as $statement) {
                    if (preg_match('/\\ACREATE TABLE IF NOT EXISTS (content_categories|content_item_categories)\\s*\\(/i', trim($statement), $matches) !== 1
                        || isset($statementByTable[$matches[1]])) {
                        throw new RuntimeException('Migration 018 contains an unexpected or duplicate table definition.');
                    }
                    $statementByTable[$matches[1]] = $statement;
                }
                if (count($statementByTable) !== 2) {
                    throw new RuntimeException('Migration 018 must define both category tables exactly once.');
                }
                $schema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
                foreach (['content_categories', 'content_item_categories'] as $table) {
                    $tableState = cms_migration_category_table_state($pdo, $table, $schema);
                    if ($tableState === 'inconsistent') {
                        throw new RuntimeException('Migration 018 table ' . $table . ' exists but does not match its exact reviewed schema.');
                    }
                    if ($tableState === 'missing') {
                        $pdo->exec(trim($statementByTable[$table]));
                        $tableState = cms_migration_category_table_state($pdo, $table, $schema);
                    }
                    if ($tableState !== 'present') {
                        throw new RuntimeException('Migration 018 table ' . $table . ' failed its exact schema postcondition; history was not recorded.');
                    }
                }
            } elseif ($migration['version'] === $navigationAppearanceMigration) {
                if (in_array($navigationAppearanceState, ['missing', 'partial'], true)) $applyNavigationAppearanceMigration();
                $navigationAppearanceState = cms_migration_navigation_appearance_schema_state($pdo);
                if ($navigationAppearanceState !== 'present') {
                    throw new RuntimeException('Migration 019 ran but its exact menu/footer appearance schema postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $mediaOriginalFilenameMigration) {
                if ($mediaOriginalFilenameState !== 'present') {
                    $pdo->exec($migration['sql']);
                }
                $mediaOriginalFilenameState = cms_migration_media_original_filename_database_state($pdo);
                if ($mediaOriginalFilenameState !== 'present') {
                    throw new RuntimeException('Migration 020 ran but its exact stored_name schema postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $siteFaviconMigration) {
                if ($faviconSchemaState === 'missing') $pdo->exec($migration['sql']);
                $faviconSchemaState = cms_migration_site_favicon_schema_state($pdo);
                if ($faviconSchemaState !== 'present') {
                    throw new RuntimeException('Migration 023 ran but its exact favicon column postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $defaultArticleCategoryMigration) {
                if ($defaultArticleCategoryState === 'missing') $pdo->exec($migration['sql']);
                $defaultArticleCategoryState = cms_migration_default_article_category_schema_state($pdo);
                if ($defaultArticleCategoryState !== 'present') {
                    throw new RuntimeException('Migration 024 ran but its exact default article category schema postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $mediaContentSha256Migration) {
                if ($mediaContentSha256State !== 'present') $pdo->exec($migration['sql']);
                $mediaContentSha256State = cms_migration_media_content_sha256_database_state($pdo);
                if ($mediaContentSha256State !== 'present') {
                    throw new RuntimeException('Migration 022 ran but its exact digest column and index postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $contentRobotsMigration) {
                if ($contentRobotsState === 'missing') $pdo->exec($migration['sql']);
                $contentRobotsState = cms_migration_content_robots_state($pdo);
                if ($contentRobotsState !== 'present') {
                    throw new RuntimeException('Migration 021 ran but its exact content robots column postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $homepagePagesMigration) {
                $statements = preg_split('/;\\s*(?:\\r?\\n|$)/', trim($migration['sql']));
                $statements = is_array($statements)
                    ? array_values(array_filter($statements, static fn (string $sql): bool => trim($sql) !== ''))
                    : [];
                $columns = ['homepage_page_id', 'blog_homepage_page_id'];
                if (count($statements) !== 2) {
                    throw new RuntimeException('Migration 017 does not contain its two reviewed ALTER statements.');
                }
                $schema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
                foreach ($columns as $index => $column) {
                    $columnCheck = $pdo->prepare(
                        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
                         FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
                           AND COLUMN_NAME = :column_name"
                    );
                    $columnCheck->execute(['column_name' => $column]);
                    $columnRows = $columnCheck->fetchAll(PDO::FETCH_ASSOC);
                    if (count($columnRows) === 0) {
                        $pdo->exec(trim($statements[$index]));
                        $columnCheck->execute(['column_name' => $column]);
                        $columnRows = $columnCheck->fetchAll(PDO::FETCH_ASSOC);
                    }
                    if (count($columnRows) !== 1
                        || cms_migration_homepage_page_column_state($columnRows[0]) !== 'present') {
                        throw new RuntimeException('Migration 017 column ' . $column . ' failed exact type/nullability verification.');
                    }

                    $indexName = $column === 'homepage_page_id'
                        ? 'site_settings_homepage_page_index'
                        : 'site_settings_blog_homepage_page_index';
                    $indexCheck = $pdo->prepare(
                        "SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE
                         FROM information_schema.STATISTICS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
                           AND INDEX_NAME = :index_name"
                    );
                    $indexCheck->execute(['index_name' => $indexName]);
                    if (cms_migration_homepage_page_index_state($indexCheck->fetchAll(PDO::FETCH_ASSOC), $indexName, $column) !== 'present') {
                        throw new RuntimeException('Migration 017 index for ' . $column . ' failed exact verification.');
                    }

                    $foreignName = $column === 'homepage_page_id'
                        ? 'site_settings_homepage_page_fk'
                        : 'site_settings_blog_homepage_page_fk';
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
                    if (cms_migration_homepage_page_foreign_key_state($foreignCheck->fetchAll(PDO::FETCH_ASSOC), $schema, $foreignName, $column) !== 'present') {
                        throw new RuntimeException('Migration 017 relationship for ' . $column . ' failed exact verification.');
                    }
                }

            } elseif ($migration['version'] === $contactFormEmailMigration) {
                if ($contactFormEmailSchemaState !== 'present') $pdo->exec($migration['sql']);
                $contactFormEmailSchemaState = cms_migration_contact_form_email_schema_state($pdo);
                if ($contactFormEmailSchemaState !== 'present') {
                    throw new RuntimeException('Migration 026 ran but its exact contact form email column postcondition could not be verified; history was not recorded.');
                }
            } elseif ($migration['version'] === $menuSlugCollationMigration) {
                $menuSlugCollationState = cms_migration_menu_slug_collation_schema_state($pdo);
                if ($menuSlugCollationState !== 'present') {
                    cms_migration_repair_menu_slug_collations($pdo);
                }
                $menuSlugCollationState = cms_migration_menu_slug_collation_schema_state($pdo);
                if ($menuSlugCollationState !== 'present') {
                    throw new RuntimeException('Migration 027 did not reach the exact menu slug collation and foreign-key postcondition.');
                }
            } elseif ($migration['version'] === $siteSyncBridgeMigration) {
                $statements = preg_split('/;\\s*(?:\\r?\\n|$)/', trim($migration['sql']));
                $statements = is_array($statements)
                    ? array_values(array_filter($statements, static fn (string $sql): bool => trim($sql) !== ''))
                    : [];
                if (count($statements) !== 4
                    || preg_match('/\\ACREATE TABLE IF NOT EXISTS site_sync_api_keys\\s*\\(/i', trim($statements[0])) !== 1
                    || preg_match('/\\ACREATE TABLE IF NOT EXISTS site_sync_changes\\s*\\(/i', trim($statements[1])) !== 1
                    || preg_match('/\\ACREATE TABLE IF NOT EXISTS site_sync_idempotency\\s*\\(/i', trim($statements[2])) !== 1
                    || preg_match('/\\AINSERT INTO site_sync_changes\\s*\\(/i', trim($statements[3])) !== 1) {
                    throw new RuntimeException('Migration 025 does not contain its four reviewed bridge statements.');
                }
                if ($siteSyncBridgeState !== 'present') {
                    foreach ($statements as $statement) $pdo->exec(trim($statement));
                }
                $siteSyncBridgeState = cms_migration_site_sync_bridge_database_state($pdo);
                if ($siteSyncBridgeState !== 'present') {
                    throw new RuntimeException('Migration 025 ran but its exact bridge schema postcondition could not be verified; history was not recorded.');
                }
            }

            // Existing exact schema is accepted only as a crash-recovery
            // postcondition; no destructive or corrective DDL is attempted.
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
