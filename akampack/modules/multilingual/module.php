<?php
declare(strict_types=1);

require_once __DIR__ . '/translation_service.php';

return [
    'lifecycle' => [
        'install' => static function (array $context): void {
            $pdo = ($context['database'])();
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_languages (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    locale VARCHAR(35) NOT NULL,
                    url_prefix VARCHAR(35) NOT NULL DEFAULT '',
                    native_name VARCHAR(100) NOT NULL,
                    english_name VARCHAR(100) NOT NULL,
                    direction ENUM('ltr','rtl') NOT NULL DEFAULT 'ltr',
                    robots VARCHAR(30) NOT NULL DEFAULT 'index,follow',
                    is_source TINYINT(1) NOT NULL DEFAULT 0,
                    is_enabled TINYINT(1) NOT NULL DEFAULT 1,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY mod_multilingual_languages_locale_unique (locale),
                    UNIQUE KEY mod_multilingual_languages_prefix_unique (url_prefix),
                    KEY mod_multilingual_languages_enabled_index (is_enabled, locale)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_categories (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    locale VARCHAR(35) NOT NULL,
                    source_category_id BIGINT UNSIGNED NULL,
                    name VARCHAR(190) NOT NULL,
                    slug VARCHAR(190) NOT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY mod_multilingual_categories_locale_slug_unique (locale, slug),
                    UNIQUE KEY mod_multilingual_categories_source_locale_unique (locale, source_category_id),
                    KEY mod_multilingual_categories_locale_name_index (locale, name),
                    CONSTRAINT mod_multilingual_categories_source_fk
                        FOREIGN KEY (source_category_id) REFERENCES content_categories (id)
                        ON UPDATE RESTRICT ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_entries (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    source_content_id CHAR(26) NOT NULL,
                    content_type ENUM('page','article') NOT NULL,
                    locale VARCHAR(35) NOT NULL,
                    category_id BIGINT UNSIGNED NULL,
                    slug VARCHAR(190) NOT NULL,
                    title VARCHAR(360) NOT NULL,
                    excerpt VARCHAR(1000) NULL,
                    status ENUM('draft','review','published','archived') NOT NULL DEFAULT 'draft',
                    html_path VARCHAR(255) NULL,
                    body_html_path VARCHAR(255) NULL,
                    body_html_hash CHAR(64) NULL,
                    pending_category_id BIGINT UNSIGNED NULL,
                    pending_slug VARCHAR(190) NULL,
                    pending_title VARCHAR(360) NULL,
                    pending_excerpt VARCHAR(1000) NULL,
                    pending_body_html_path VARCHAR(255) NULL,
                    pending_body_html_hash CHAR(64) NULL,
                    pending_source_revision INT UNSIGNED NULL,
                    pending_source_hash CHAR(64) NULL,
                    pending_source_meta_hash CHAR(64) NULL,
                    pending_seo_title VARCHAR(360) NULL,
                    pending_seo_description VARCHAR(500) NULL,
                    pending_seo_keyword VARCHAR(255) NULL,
                    html_hash CHAR(64) NULL,
                    source_revision INT UNSIGNED NOT NULL,
                    source_hash CHAR(64) NOT NULL,
                    source_meta_hash CHAR(64) NULL,
                    seo_title VARCHAR(360) NULL,
                    seo_description VARCHAR(500) NULL,
                    seo_keyword VARCHAR(255) NULL,
                    equivalence_verified TINYINT(1) NOT NULL DEFAULT 0,
                    verified_by BIGINT UNSIGNED NULL,
                    verified_at TIMESTAMP NULL DEFAULT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    published_at TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY mod_multilingual_entries_source_locale_unique (source_content_id, locale),
                    UNIQUE KEY mod_multilingual_entries_locale_slug_unique (locale, slug),
                    KEY mod_multilingual_entries_locale_status_published_index (locale, status, published_at),
                    KEY mod_multilingual_entries_category_index (category_id, status, published_at),
                    KEY mod_multilingual_entries_source_index (source_content_id),
                    CONSTRAINT mod_multilingual_entries_category_fk
                        FOREIGN KEY (category_id) REFERENCES mod_multilingual_categories (id)
                        ON UPDATE RESTRICT ON DELETE SET NULL,
                    CONSTRAINT mod_multilingual_entries_verified_by_fk
                        FOREIGN KEY (verified_by) REFERENCES users (id)
                        ON UPDATE RESTRICT ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_source_outputs (
                    output_key VARCHAR(190) NOT NULL,
                    source_content_id CHAR(26) NULL,
                    source_hash CHAR(64) NOT NULL,
                    html_path VARCHAR(255) NOT NULL,
                    html_hash CHAR(64) NOT NULL,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (output_key),
                    KEY mod_multilingual_source_outputs_content_index (source_content_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $source = $pdo->prepare(
                "INSERT INTO mod_multilingual_languages
                    (locale, url_prefix, native_name, english_name, direction, is_source, is_enabled)
                 VALUES ('fa-IR', '', 'فارسی', 'Persian', 'rtl', 1, 1)
                 ON DUPLICATE KEY UPDATE native_name = VALUES(native_name),
                    english_name = VALUES(english_name), direction = VALUES(direction),
                    is_source = VALUES(is_source), is_enabled = VALUES(is_enabled)"
            );
            $source->execute();
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_shared (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    component_key VARCHAR(190) NOT NULL,
                    locale VARCHAR(35) NOT NULL,
                    source_hash CHAR(64) NOT NULL,
                    translation TEXT NOT NULL,
                    status ENUM('draft','approved') NOT NULL DEFAULT 'draft',
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY mod_multilingual_shared_key_locale_unique (component_key, locale),
                    KEY mod_multilingual_shared_locale_status_index (locale, status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_build_queue (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    target_type ENUM('entry','shared','site') NOT NULL,
                    target_key VARCHAR(190) NOT NULL,
                    locale VARCHAR(35) NOT NULL,
                    reason VARCHAR(80) NOT NULL,
                    status ENUM('pending','processing','done','failed') NOT NULL DEFAULT 'pending',
                    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY mod_multilingual_queue_unique (target_type, target_key, locale, status),
                    KEY mod_multilingual_queue_pending_index (status, id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_translation_jobs (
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
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_prefix_redirects (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    old_prefix VARCHAR(35) NOT NULL,
                    locale VARCHAR(35) NOT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY mod_multilingual_prefix_redirect_old_unique (old_prefix),
                    KEY mod_multilingual_prefix_redirect_locale_index (locale)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $targets = $pdo->prepare(
                "INSERT INTO mod_multilingual_languages
                    (locale, url_prefix, native_name, english_name, direction, is_source, is_enabled)
                 VALUES (:locale, :url_prefix, :native_name, :english_name, :direction, 0, 0)
                 ON DUPLICATE KEY UPDATE native_name = VALUES(native_name),
                    english_name = VALUES(english_name), direction = VALUES(direction)"
            );
            foreach ([
                ['locale' => 'en', 'url_prefix' => 'en', 'native_name' => 'English', 'english_name' => 'English', 'direction' => 'ltr'],
                ['locale' => 'ar', 'url_prefix' => 'ar', 'native_name' => 'العربية', 'english_name' => 'Arabic', 'direction' => 'rtl'],
            ] as $language) {
                $targets->execute($language);
            }
            require_once dirname(__DIR__, 2) . '/app/order_chatgpt_automation.php';
            $installRevision = 'multilingual-install-' . gmdate('YmdHis');
            $lastId = 0;
            do {
                $backfill = $pdo->prepare(
                    "SELECT id, public_id FROM content_items
                     WHERE status IN ('draft', 'published') AND id > :last_id
                     ORDER BY id ASC LIMIT 200"
                );
                $backfill->execute(['last_id' => $lastId]);
                $rows = $backfill->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $lastId = max($lastId, (int) $row['id']);
                    cms_order_chatgpt_enqueue_content_event($pdo, (string) $row['public_id'], $installRevision);
                }
            } while (count($rows) === 200);
        },
        'update' => static function (array $context): void {
            $pdo = ($context['database'])();
            cms_multilingual_build_locale_map($pdo);
            cms_multilingual_build_homepage_map($pdo);
            try {
                cms_multilingual_build_sitemap($pdo);
            } catch (Throwable $exception) {
                error_log('Multilingual sitemap refresh during module update failed: ' . $exception->getMessage());
            }
        },
        'activate' => static function (array $context): void {
            $root = realpath(dirname(__DIR__, 2));
            if ($root === false) throw new RuntimeException('ریشه نصب ماژول چندزبانه معتبر نیست.');
            $directory = $root . DIRECTORY_SEPARATOR . 'published';
            if (is_link($directory)) throw new RuntimeException('پوشه خروجی چندزبانه نمی‌تواند symlink باشد.');
            if (!is_dir($directory) && !@mkdir($directory, 0755) && !is_dir($directory)) {
                throw new RuntimeException('پوشه خروجی چندزبانه ساخته نشد.');
            }
            $pdo = ($context['database'])();
            cms_multilingual_queue_rebuild($pdo, false);
            cms_multilingual_queue_all_switcher_rebuilds($pdo, 'module-activated');
            cms_multilingual_build_shared_chrome($pdo, 'fa-IR');
            $locales = $pdo->query(
                'SELECT locale FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0'
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($locales as $locale) cms_multilingual_build_shared_chrome($pdo, (string) $locale);
            cms_multilingual_build_locale_map($pdo);
            try {
                cms_multilingual_build_sitemap($pdo);
            } catch (Throwable $exception) {
                error_log('Multilingual sitemap build during activation failed: ' . $exception->getMessage());
            }
            require_once dirname(__DIR__, 2) . '/app/order_chatgpt_automation.php';
            $activationRevision = 'multilingual-activate-' . gmdate('YmdHis');
            $lastId = 0;
            do {
                $backfill = $pdo->prepare(
                    "SELECT id, public_id FROM content_items
                     WHERE status IN ('draft', 'published') AND id > :last_id
                     ORDER BY id ASC LIMIT 200"
                );
                $backfill->execute(['last_id' => $lastId]);
                $rows = $backfill->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $lastId = max($lastId, (int) $row['id']);
                    cms_order_chatgpt_enqueue_content_event($pdo, (string) $row['public_id'], $activationRevision);
                }
            } while (count($rows) === 200);
            $marker = $directory . DIRECTORY_SEPARATOR . '.multilingual-active';
            if (is_link($marker) || (file_exists($marker) && !is_file($marker))) {
                throw new RuntimeException('نشانگر فعال‌بودن ماژول معتبر نیست.');
            }
            if (@file_put_contents($marker, "active\\n", LOCK_EX) === false) {
                throw new RuntimeException('نشانگر فعال‌بودن ماژول ذخیره نشد.');
            }
            if (PHP_OS_FAMILY !== 'Windows') @chmod($marker, 0600);
        },
        'deactivate' => static function (array $context): void {
            $root = realpath(dirname(__DIR__, 2));
            if ($root === false) return;
            $pdo = ($context['database'])();
            $published = $root . DIRECTORY_SEPARATOR . 'published';
            try {
                cms_multilingual_build_sitemap($pdo, false);
            } catch (Throwable $exception) {
                error_log('Source-only sitemap rebuild during multilingual deactivation failed: ' . $exception->getMessage());
                $sitemap = $root . DIRECTORY_SEPARATOR . 'sitemap.xml';
                if (is_link($sitemap)) throw new RuntimeException('فایل sitemap نمی‌تواند symlink باشد.');
                if (is_file($sitemap) && !@unlink($sitemap)) {
                    throw new RuntimeException('sitemap چندزبانه حذف نشد.');
                }
            }
            foreach (['locale-map.html', 'locale-redirects.html'] as $mapName) {
                $map = $published . DIRECTORY_SEPARATOR . $mapName;
                if (is_link($map)) throw new RuntimeException('نقشه مسیر زبان نمی‌تواند symlink باشد.');
                if (is_file($map) && !@unlink($map)) {
                    throw new RuntimeException('نقشه مسیر زبان حذف نشد.');
                }
            }
            $marker = $published . DIRECTORY_SEPARATOR . '.multilingual-active';
            if (is_link($marker)) throw new RuntimeException('نشانگر ماژول نمی‌تواند symlink باشد.');
            if (is_file($marker) && !@unlink($marker)) {
                throw new RuntimeException('نشانگر فعال‌بودن ماژول حذف نشد.');
            }
            // Translation data and generated page files remain intact; only multilingual routing is disabled.
        },
        'update' => static function (array $context): void {
            $pdo = ($context['database'])();
            $columns = $pdo->query('SHOW COLUMNS FROM mod_multilingual_entries')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('body_html_path', $columns, true)) {
                $pdo->exec('ALTER TABLE mod_multilingual_entries ADD COLUMN body_html_path VARCHAR(255) NULL AFTER html_path');
            }
            if (!in_array('body_html_hash', $columns, true)) {
                $pdo->exec('ALTER TABLE mod_multilingual_entries ADD COLUMN body_html_hash CHAR(64) NULL AFTER body_html_path');
            }
            $languageColumns = $pdo->query('SHOW COLUMNS FROM mod_multilingual_languages')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('url_prefix', $languageColumns, true)) {
                $pdo->exec("ALTER TABLE mod_multilingual_languages ADD COLUMN url_prefix VARCHAR(35) NOT NULL DEFAULT '' AFTER locale");
            }
            if (!in_array('robots', $languageColumns, true)) {
                $pdo->exec("ALTER TABLE mod_multilingual_languages ADD COLUMN robots VARCHAR(30) NOT NULL DEFAULT 'index,follow' AFTER direction");
            }
            $pdo->exec("UPDATE mod_multilingual_languages SET url_prefix = LOWER(REPLACE(locale, '_', '-')) WHERE is_source = 0 AND url_prefix = ''");
            $languageIndexes = $pdo->query('SHOW INDEX FROM mod_multilingual_languages')->fetchAll(PDO::FETCH_COLUMN, 2);
            if (!in_array('mod_multilingual_languages_prefix_unique', $languageIndexes, true)) {
                $pdo->exec("ALTER TABLE mod_multilingual_languages ADD UNIQUE KEY mod_multilingual_languages_prefix_unique (url_prefix)");
            }
            $categoryColumns = $pdo->query('SHOW COLUMNS FROM mod_multilingual_categories')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('source_category_id', $categoryColumns, true)) {
                $pdo->exec('ALTER TABLE mod_multilingual_categories ADD COLUMN source_category_id BIGINT UNSIGNED NULL AFTER locale');
            }
            $categoryIndexes = $pdo->query('SHOW INDEX FROM mod_multilingual_categories')->fetchAll(PDO::FETCH_ASSOC);
            $hasSourceCategoryUnique = false;
            foreach ($categoryIndexes as $indexRow) {
                if (($indexRow['Key_name'] ?? '') === 'mod_multilingual_categories_source_locale_unique') {
                    $hasSourceCategoryUnique = true;
                    break;
                }
            }
            if (!$hasSourceCategoryUnique) {
                $pdo->exec('ALTER TABLE mod_multilingual_categories ADD UNIQUE KEY mod_multilingual_categories_source_locale_unique (locale, source_category_id)');
            }
            $sourceCategoryForeign = $pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'mod_multilingual_categories'
                   AND CONSTRAINT_NAME = 'mod_multilingual_categories_source_fk'
                   AND COLUMN_NAME = 'source_category_id'
                   AND REFERENCED_TABLE_NAME = 'content_categories' AND REFERENCED_COLUMN_NAME = 'id'"
            );
            $sourceCategoryForeign->execute();
            if ((int) $sourceCategoryForeign->fetchColumn() === 0) {
                $pdo->exec(
                    'ALTER TABLE mod_multilingual_categories
                     ADD CONSTRAINT mod_multilingual_categories_source_fk
                     FOREIGN KEY (source_category_id) REFERENCES content_categories (id)
                     ON UPDATE RESTRICT ON DELETE SET NULL'
                );
            }
            $pendingColumns = [
                'pending_category_id' => 'BIGINT UNSIGNED NULL',
                'pending_slug' => 'VARCHAR(190) NULL',
                'pending_title' => 'VARCHAR(360) NULL',
                'pending_excerpt' => 'VARCHAR(1000) NULL',
                'pending_body_html_path' => 'VARCHAR(255) NULL',
                'pending_body_html_hash' => 'CHAR(64) NULL',
                'pending_source_revision' => 'INT UNSIGNED NULL',
                'pending_source_hash' => 'CHAR(64) NULL',
                'pending_source_meta_hash' => 'CHAR(64) NULL',
                'source_meta_hash' => 'CHAR(64) NULL',
                'pending_seo_title' => 'VARCHAR(360) NULL',
                'pending_seo_description' => 'VARCHAR(500) NULL',
                'pending_seo_keyword' => 'VARCHAR(255) NULL',
                'seo_keyword' => 'VARCHAR(255) NULL',
            ];
            foreach ($pendingColumns as $column => $definition) {
                if (!in_array($column, $columns, true)) {
                    $pdo->exec('ALTER TABLE mod_multilingual_entries ADD COLUMN ' . $column . ' ' . $definition);
                }
            }
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_shared (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    component_key VARCHAR(190) NOT NULL,
                    locale VARCHAR(35) NOT NULL,
                    source_hash CHAR(64) NOT NULL,
                    translation TEXT NOT NULL,
                    status ENUM('draft','approved') NOT NULL DEFAULT 'draft',
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY mod_multilingual_shared_key_locale_unique (component_key, locale),
                    KEY mod_multilingual_shared_locale_status_index (locale, status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_build_queue (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    target_type ENUM('entry','shared','site') NOT NULL,
                    target_key VARCHAR(190) NOT NULL,
                    locale VARCHAR(35) NOT NULL,
                    reason VARCHAR(80) NOT NULL,
                    status ENUM('pending','processing','done','failed') NOT NULL DEFAULT 'pending',
                    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY mod_multilingual_queue_unique (target_type, target_key, locale, status),
                    KEY mod_multilingual_queue_pending_index (status, id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_translation_jobs (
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
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_prefix_redirects (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    old_prefix VARCHAR(35) NOT NULL,
                    locale VARCHAR(35) NOT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY mod_multilingual_prefix_redirect_old_unique (old_prefix),
                    KEY mod_multilingual_prefix_redirect_locale_index (locale)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $pdo->exec(
                "UPDATE mod_multilingual_entries e
                 LEFT JOIN content_items c ON c.public_id = e.source_content_id
                 SET e.equivalence_verified = 0, e.verified_by = NULL, e.verified_at = NULL
                 WHERE e.status = 'published'
                   AND (c.public_id IS NULL OR c.status <> 'published' OR e.source_hash <> c.source_hash
                        OR e.source_meta_hash IS NULL
                        OR e.source_meta_hash <> SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, ''), CHAR(31), COALESCE(c.seo_title, ''), CHAR(31), COALESCE(c.seo_description, ''), CHAR(31), COALESCE(c.seo_keyword, '')), 256))"
            );
            cms_multilingual_queue_all_switcher_rebuilds($pdo, 'module-upgrade');
            cms_multilingual_build_locale_map($pdo);
            $activeLocales = $pdo->query(
                'SELECT locale FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0'
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($activeLocales as $locale) {
                cms_multilingual_build_shared_chrome($pdo, (string) $locale, true);
                cms_multilingual_queue_locale_url_rebuild($pdo, (string) $locale);
            }
            if ($activeLocales === []) {
                // Source pages also need their new root-page canonical URLs when no target locale is enabled yet.
                $sourceQueue = $pdo->prepare(
                    "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
                     SELECT 'entry', public_id, 'fa-IR', 'module-upgrade', 'pending'
                     FROM content_items WHERE status = 'published'
                     ON DUPLICATE KEY UPDATE reason = VALUES(reason), updated_at = CURRENT_TIMESTAMP"
                );
                $sourceQueue->execute();
                $sourceChromeQueue = $pdo->prepare(
                    "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
                     VALUES ('site', 'source-chrome', 'fa-IR', 'module-upgrade', 'pending')
                     ON DUPLICATE KEY UPDATE reason = VALUES(reason), updated_at = CURRENT_TIMESTAMP"
                );
                $sourceChromeQueue->execute();
            }
            // Re-evaluate every saved draft and published item once after the metadata-aware translation schema migration.
            require_once dirname(__DIR__, 2) . '/app/order_chatgpt_automation.php';
            $upgradeRevision = 'multilingual-upgrade-' . gmdate('YmdHis');
            $lastId = 0;
            do {
                $backfill = $pdo->prepare(
                    "SELECT id, public_id FROM content_items
                     WHERE status IN ('draft', 'published') AND id > :last_id
                     ORDER BY id ASC LIMIT 200"
                );
                $backfill->execute(['last_id' => $lastId]);
                $rows = $backfill->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $lastId = max($lastId, (int) $row['id']);
                    cms_order_chatgpt_enqueue_content_event($pdo, (string) $row['public_id'], $upgradeRevision);
                }
            } while (count($rows) === 200);
        },
    ],
    'routes' => [],
    'services' => [
        'translation.export_package' => 'cms_multilingual_export_package',
        'translation.import_package' => 'cms_multilingual_import_and_store',
        'translation.languages' => 'cms_multilingual_languages',
        'translation.save_language' => 'cms_multilingual_save_language',
        'translation.save_source_robots' => 'cms_multilingual_save_source_robots',
        'translation.delete_language' => 'cms_multilingual_delete_language',
        'translation.export_shared' => 'cms_multilingual_export_shared',
        'translation.import_shared' => 'cms_multilingual_import_shared',
        'translation.queue_rebuild' => 'cms_multilingual_queue_rebuild',
        'translation.publish_entry' => 'cms_multilingual_publish_entry',
        'translation.process_queue' => 'cms_multilingual_process_queue',
        'translation.export_bundle' => 'cms_multilingual_export_bundle',
        'translation.import_bundle' => 'cms_multilingual_import_bundle',
    ],
];
