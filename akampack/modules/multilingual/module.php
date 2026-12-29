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
                    is_public_ready TINYINT(1) NOT NULL DEFAULT 1,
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
                    pending_body_html_path VARCHAR(255) NULL,
                    html_hash CHAR(64) NULL,
                    source_revision INT UNSIGNED NOT NULL,
                    source_hash CHAR(64) NOT NULL,
                    source_meta_hash CHAR(64) NULL,
                    seo_title VARCHAR(360) NULL,
                    seo_description VARCHAR(500) NULL,
                    seo_keyword VARCHAR(255) NULL,
                    robots VARCHAR(30) NULL DEFAULT NULL,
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
            cms_multilingual_ensure_source_outputs_table($pdo);
            cms_multilingual_ensure_translation_notices_table($pdo);
            $source = $pdo->prepare(
                "INSERT INTO mod_multilingual_languages
                    (locale, url_prefix, native_name, english_name, direction, is_source, is_enabled)
                 VALUES ('fa', '', 'فارسی', 'Persian', 'rtl', 1, 1)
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
                "CREATE TABLE IF NOT EXISTS mod_multilingual_migrations (
                    migration_key VARCHAR(120) NOT NULL,
                    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (migration_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            cms_multilingual_seed_supported_languages($pdo);
            require_once dirname(__DIR__, 2) . '/app/order_chatgpt_automation.php';
            $installRevision = 'translation-reconcile-multilingual-install-' . gmdate('YmdHis');
            $lastId = 0;
            do {
                $backfill = $pdo->prepare(
                    "SELECT id, public_id FROM content_items
                     WHERE status = 'published' AND id > :last_id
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
            cms_multilingual_build_shared_chrome($pdo, 'fa');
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
            $activationRevision = 'translation-reconcile-multilingual-activate-' . gmdate('YmdHis');
            $lastId = 0;
            do {
                $backfill = $pdo->prepare(
                    "SELECT id, public_id FROM content_items
                     WHERE status = 'published' AND id > :last_id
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
            if (@file_put_contents($marker, "active\n", LOCK_EX) === false) {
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
            foreach (['locale-map.html', 'locale-redirects.html', 'locale-unavailable.html'] as $mapName) {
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
            cms_multilingual_ensure_translation_notices_table($pdo);
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS mod_multilingual_migrations (
                    migration_key VARCHAR(120) NOT NULL,
                    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (migration_key)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            // Merge old generated directories into their canonical paths without overwriting
            // a differing file. Identical tracked copies are safely deduplicated.
            $moveDirectorySafely = static function (string $oldDirectory, string $newDirectory): void {
                if (is_link($oldDirectory) || is_link($newDirectory)) {
                    throw new RuntimeException('مسیر پوشه خروجی شامل پیوند نمادین است و مهاجرت متوقف شد.');
                }
                if (!is_dir($oldDirectory)) return;
                if (!is_dir($newDirectory)) {
                    if (!@rename($oldDirectory, $newDirectory)) {
                        throw new RuntimeException('انتقال امن پوشه خروجی به مسیر جدید انجام نشد.');
                    }
                    return;
                }
                $oldRoot = realpath($oldDirectory);
                if ($oldRoot === false) throw new RuntimeException('پوشه قدیمی خروجی قابل شناسایی نیست.');
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($oldDirectory, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::SELF_FIRST
                );
                foreach ($iterator as $item) {
                    $sourcePath = $item->getPathname();
                    if (is_link($sourcePath)) throw new RuntimeException('پیوند نمادین در خروجی قدیمی شناسایی شد.');
                    $realSource = realpath($sourcePath);
                    if ($realSource === false || !str_starts_with($realSource, $oldRoot . DIRECTORY_SEPARATOR)) {
                        throw new RuntimeException('فایل خروجی قدیمی خارج از پوشه مجاز قرار دارد.');
                    }
                    $relativePath = substr($sourcePath, strlen($oldDirectory) + 1);
                    $targetPath = $newDirectory . DIRECTORY_SEPARATOR . $relativePath;
                    if ($item->isDir()) {
                        if (file_exists($targetPath) && !is_dir($targetPath)) {
                            throw new RuntimeException('تعارض فایل و پوشه در مهاجرت خروجی شناسایی شد.');
                        }
                        if (!is_dir($targetPath) && !@mkdir($targetPath, 0755, true) && !is_dir($targetPath)) {
                            throw new RuntimeException('ساخت پوشه مقصد در مهاجرت خروجی انجام نشد.');
                        }
                        continue;
                    }
                    if (!$item->isFile()) throw new RuntimeException('نوع فایل ناشناخته در خروجی قدیمی شناسایی شد.');
                    if (is_file($targetPath)) {
                        if (!hash_equals((string) @hash_file('sha256', $sourcePath), (string) @hash_file('sha256', $targetPath))) {
                            throw new RuntimeException('دو فایل متفاوت در مسیر خروجی جدید و قدیمی وجود دارند؛ برای جلوگیری از حذف محتوا مهاجرت متوقف شد.');
                        }
                        if (!@unlink($sourcePath)) throw new RuntimeException('حذف نسخه تکراری فایل خروجی انجام نشد.');
                        continue;
                    }
                    $targetParent = dirname($targetPath);
                    if (!is_dir($targetParent) && !@mkdir($targetParent, 0755, true) && !is_dir($targetParent)) {
                        throw new RuntimeException('ساخت مسیر فایل مقصد در مهاجرت خروجی انجام نشد.');
                    }
                    if (!@rename($sourcePath, $targetPath)) throw new RuntimeException('انتقال فایل خروجی به مسیر جدید انجام نشد.');
                }
                $directories = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($oldDirectory, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($directories as $directory) {
                    if ($directory->isDir() && !@rmdir($directory->getPathname())) {
                        throw new RuntimeException('پاک‌سازی پوشه قدیمی پس از انتقال کامل نشد.');
                    }
                }
                if (is_dir($oldDirectory) && !@rmdir($oldDirectory)) {
                    throw new RuntimeException('حذف پوشه قدیمی پس از انتقال کامل نشد.');
                }
            };
            // Migrate the Persian source locale from fa-IR to fa without dropping
            // source content, translations, queue records, or tracked HTML artifacts.
            $legacySource = $pdo->query("SELECT id FROM mod_multilingual_languages WHERE locale = 'fa-IR' AND is_source = 1 LIMIT 1")->fetchColumn();
            $newSource = $pdo->query("SELECT id FROM mod_multilingual_languages WHERE locale = 'fa' LIMIT 1")->fetchColumn();
            if ($legacySource !== false && $newSource !== false) {
                throw new RuntimeException('هر دو شناسه زبان مبدأ fa-IR و fa وجود دارند؛ مهاجرت خودکار برای جلوگیری از ادغام ناامن متوقف شد.');
            }
            if ($legacySource !== false) {
                $siteRoot = realpath(dirname(__DIR__, 2));
                if ($siteRoot === false) throw new RuntimeException('ریشه سایت برای مهاجرت مسیر فارسی در دسترس نیست.');
                $legacyDirectory = $siteRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'fa-IR';
                $newDirectory = $siteRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'fa';
                $localeTables = [
                    'mod_multilingual_categories' => ['locale'],
                    'mod_multilingual_entries' => ['locale', 'html_path', 'body_html_path', 'pending_body_html_path'],
                    'mod_multilingual_shared' => ['locale'],
                    'mod_multilingual_build_queue' => ['locale'],
                    'mod_multilingual_prefix_redirects' => ['locale'],
                    'mod_multilingual_source_outputs' => ['html_path'],
                    'mod_multilingual_github_artifacts' => ['html_path'],
                ];
                // Preflight every locale-bearing table before moving files or changing
                // any rows. This prevents a partial migration if a stray fa row would
                // collide with the legacy fa-IR row under a unique index.
                $availableByTable = [];
                foreach ($localeTables as $table => $columnsToMigrate) {
                    $exists = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table))->fetchColumn();
                    if ($exists === false) continue;
                    $availableColumns = $pdo->query("SHOW COLUMNS FROM `" . $table . "`")->fetchAll(PDO::FETCH_COLUMN);
                    $availableByTable[$table] = $availableColumns;
                    if (in_array('locale', $columnsToMigrate, true)
                        && in_array('locale', $availableColumns, true)) {
                        $targetRows = $pdo->query("SELECT COUNT(*) FROM `" . $table . "` WHERE `locale` = 'fa'")->fetchColumn();
                        if ((int) $targetRows > 0) {
                            throw new RuntimeException('ردیف‌های fa از قبل در جدول ' . $table . ' وجود دارند؛ برای جلوگیری از ادغام یا بازنویسی داده‌ها مهاجرت متوقف شد.');
                        }
                    }
                }
                if (isset($availableByTable['mod_multilingual_github_artifacts'])
                    && in_array('html_path', $availableByTable['mod_multilingual_github_artifacts'], true)) {
                    $pathCollision = $pdo->query(
                        "SELECT COUNT(*) FROM mod_multilingual_github_artifacts legacy
                         INNER JOIN mod_multilingual_github_artifacts current
                           ON current.html_path = REPLACE(legacy.html_path, 'published/fa-IR/', 'published/fa/')
                         WHERE legacy.html_path LIKE 'published/fa-IR/%'
                           AND current.html_path LIKE 'published/fa/%'"
                    )->fetchColumn();
                    if ((int) $pathCollision > 0) {
                        throw new RuntimeException('سوابق GitHub برای مسیرهای فارسی قدیمی و جدید هم‌زمان وجود دارند؛ مهاجرت بدون بررسی هش‌ها متوقف شد.');
                    }
                }
                $moveDirectorySafely($legacyDirectory, $newDirectory);
                $ownsTransaction = !$pdo->inTransaction();
                if ($ownsTransaction) $pdo->beginTransaction();
                try {
                    foreach ($localeTables as $table => $columnsToMigrate) {
                        if (!isset($availableByTable[$table])) continue;
                        $availableColumns = $availableByTable[$table];
                        foreach ($columnsToMigrate as $column) {
                            if (!in_array($column, $availableColumns, true)) continue;
                            if ($column === 'locale') {
                                $pdo->exec("UPDATE `" . $table . "` SET `locale` = 'fa' WHERE `locale` = 'fa-IR'");
                            } else {
                                $pdo->exec("UPDATE `" . $table . "` SET `" . $column . "` = REPLACE(`" . $column . "`, 'published/fa-IR/', 'published/fa/') WHERE `" . $column . "` LIKE 'published/fa-IR/%'");
                            }
                        }
                    }
                    $pdo->exec("UPDATE mod_multilingual_languages SET locale = 'fa' WHERE locale = 'fa-IR' AND is_source = 1");
                    if ($ownsTransaction) $pdo->commit();
                } catch (Throwable $migrationException) {
                    if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
                    throw $migrationException;
                }
            }
            // The former segment-memory table only supported JSON package/delivery imports.
            // Direct HTML review no longer reads or writes it.
            $legacySegmentMemory = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_segment_memory'")->fetchColumn();
            if ($legacySegmentMemory !== false) {
                $pdo->exec('DROP TABLE mod_multilingual_segment_memory');
            }
            // Permanently retire the old provider-driven translation job queue.
            // No active worker consumes this table; pending work is represented by
            // plain-text GitHub notices and direct destination-HTML edits instead.
            $legacyTranslationJobs = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_translation_jobs'")->fetchColumn();
            if ($legacyTranslationJobs !== false) {
                $pdo->exec(
                    "UPDATE mod_multilingual_translation_jobs
                     SET status = 'cancelled', last_error = 'Retired in favor of direct HTML review'
                     WHERE status IN ('pending', 'processing', 'failed')"
                );
                $pdo->exec('DROP TABLE mod_multilingual_translation_jobs');
            }

            $columns = $pdo->query('SHOW COLUMNS FROM mod_multilingual_entries')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('body_html_path', $columns, true)) {
                $pdo->exec('ALTER TABLE mod_multilingual_entries ADD COLUMN body_html_path VARCHAR(255) NULL AFTER html_path');
            }
            if (!in_array('pending_body_html_path', $columns, true)) {
                $pdo->exec('ALTER TABLE mod_multilingual_entries ADD COLUMN pending_body_html_path VARCHAR(255) NULL AFTER body_html_path');
            }
            // Give the Arabic AkamPack page an Arabic URL slug as well as Arabic copy.
            $arabicHomeSourceId = $pdo->query(
                "SELECT source_content_id FROM mod_multilingual_entries
                 WHERE locale = 'ar' AND content_type = 'page' AND slug = 'akam-pack' LIMIT 1"
            )->fetchColumn();
            if ($arabicHomeSourceId !== false) {
                $slugConflict = $pdo->prepare(
                    "SELECT 1 FROM mod_multilingual_entries
                     WHERE locale = 'ar' AND slug = 'أكام-باك' AND source_content_id <> :source_id LIMIT 1"
                );
                $slugConflict->execute(['source_id' => $arabicHomeSourceId]);
                if ($slugConflict->fetchColumn() !== false) {
                    throw new RuntimeException('نامک عربی أكام-باك از قبل برای محتوای دیگری استفاده شده است.');
                }
                $siteRoot = realpath(dirname(__DIR__, 2));
                if ($siteRoot === false) throw new RuntimeException('ریشه سایت برای تغییر نامک عربی در دسترس نیست.');
                $oldArabicDirectory = $siteRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'ar' . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . 'akam-pack';
                $newArabicDirectory = $siteRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'ar' . DIRECTORY_SEPARATOR . 'page' . DIRECTORY_SEPARATOR . 'أكام-باك';
                $moveDirectorySafely($oldArabicDirectory, $newArabicDirectory);
                $renameArabicSlug = $pdo->prepare(
                    "UPDATE mod_multilingual_entries
                     SET slug = 'أكام-باك',
                         html_path = REPLACE(html_path, 'akam-pack', 'أكام-باك'),
                         body_html_path = REPLACE(body_html_path, 'akam-pack', 'أكام-باك'),
                         pending_body_html_path = REPLACE(pending_body_html_path, 'akam-pack', 'أكام-باك')
                     WHERE source_content_id = :source_id AND locale = 'ar' AND slug = 'akam-pack'"
                );
                $renameArabicSlug->execute(['source_id' => $arabicHomeSourceId]);
                cms_multilingual_record_slug_redirect(
                    $siteRoot,
                    'ar',
                    'page',
                    'akam-pack',
                    'أكام-باك',
                    301
                );
                $artifactTable = $pdo->query("SHOW TABLES LIKE 'mod_multilingual_github_artifacts'")->fetchColumn();
                if ($artifactTable !== false) {
                    $oldArtifactPath = 'published/ar/page/akam-pack/index.html';
                    $newArtifactPath = 'published/ar/page/أكام-باك/index.html';
                    $findArtifact = $pdo->prepare('SELECT html_hash, github_sha FROM mod_multilingual_github_artifacts WHERE html_path = :path LIMIT 1');
                    $findArtifact->execute(['path' => $oldArtifactPath]);
                    $oldArtifact = $findArtifact->fetch(PDO::FETCH_ASSOC);
                    $findArtifact->execute(['path' => $newArtifactPath]);
                    $newArtifact = $findArtifact->fetch(PDO::FETCH_ASSOC);
                    if (is_array($oldArtifact) && is_array($newArtifact)) {
                        if (!hash_equals((string) $oldArtifact['html_hash'], (string) $newArtifact['html_hash'])
                            || !hash_equals((string) $oldArtifact['github_sha'], (string) $newArtifact['github_sha'])) {
                            throw new RuntimeException('سوابق متفاوت GitHub برای نامک قدیمی و جدید صفحه عربی وجود دارند.');
                        }
                        $pdo->prepare('DELETE FROM mod_multilingual_github_artifacts WHERE html_path = :path')
                            ->execute(['path' => $oldArtifactPath]);
                    } elseif (is_array($oldArtifact)) {
                        $pdo->prepare('UPDATE mod_multilingual_github_artifacts SET html_path = :new_path WHERE html_path = :old_path')
                            ->execute(['new_path' => $newArtifactPath, 'old_path' => $oldArtifactPath]);
                    }
                }
            }
            $languageColumns = $pdo->query('SHOW COLUMNS FROM mod_multilingual_languages')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('url_prefix', $languageColumns, true)) {
                $pdo->exec("ALTER TABLE mod_multilingual_languages ADD COLUMN url_prefix VARCHAR(35) NOT NULL DEFAULT '' AFTER locale");
            }
            if (!in_array('robots', $languageColumns, true)) {
                $pdo->exec("ALTER TABLE mod_multilingual_languages ADD COLUMN robots VARCHAR(30) NOT NULL DEFAULT 'index,follow' AFTER direction");
            }
            if (!in_array('is_public_ready', $languageColumns, true)) {
                $pdo->exec('ALTER TABLE mod_multilingual_languages ADD COLUMN is_public_ready TINYINT(1) NOT NULL DEFAULT 1 AFTER is_enabled');
            }
            $pdo->exec("UPDATE mod_multilingual_languages SET url_prefix = LOWER(REPLACE(locale, '_', '-')) WHERE is_source = 0 AND url_prefix = ''");
            $hasLanguagePrefixUnique = cms_multilingual_index_matches(
                $pdo,
                'mod_multilingual_languages',
                'mod_multilingual_languages_prefix_unique',
                ['url_prefix'],
                true
            );
            if (!$hasLanguagePrefixUnique) {
                cms_multilingual_assert_unique_url_prefixes($pdo);
                $pdo->exec("ALTER TABLE mod_multilingual_languages ADD UNIQUE KEY mod_multilingual_languages_prefix_unique (url_prefix)");
            }
            cms_multilingual_seed_supported_languages($pdo);
            $categoryColumns = $pdo->query('SHOW COLUMNS FROM mod_multilingual_categories')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('source_category_id', $categoryColumns, true)) {
                $pdo->exec('ALTER TABLE mod_multilingual_categories ADD COLUMN source_category_id BIGINT UNSIGNED NULL AFTER locale');
            }
            $hasSourceCategoryUnique = cms_multilingual_index_matches(
                $pdo,
                'mod_multilingual_categories',
                'mod_multilingual_categories_source_locale_unique',
                ['locale', 'source_category_id'],
                true
            );
            if (!$hasSourceCategoryUnique) {
                cms_multilingual_assert_unique_source_categories($pdo);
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
                cms_multilingual_assert_source_category_references($pdo);
                $pdo->exec(
                    'ALTER TABLE mod_multilingual_categories
                     ADD CONSTRAINT mod_multilingual_categories_source_fk
                     FOREIGN KEY (source_category_id) REFERENCES content_categories (id)
                     ON UPDATE RESTRICT ON DELETE SET NULL'
                );
            }
            $columns = $pdo->query('SHOW COLUMNS FROM mod_multilingual_entries')->fetchAll(PDO::FETCH_COLUMN);
            $entryColumns = [
                'pending_body_html_path' => 'VARCHAR(255) NULL',
                'source_meta_hash' => 'CHAR(64) NULL',
                'seo_keyword' => 'VARCHAR(255) NULL',
                'robots' => 'VARCHAR(30) NULL DEFAULT NULL',
            ];
            foreach ($entryColumns as $column => $definition) {
                if (!in_array($column, $columns, true)) {
                    $pdo->exec('ALTER TABLE mod_multilingual_entries ADD COLUMN ' . $column . ' ' . $definition);
                }
            }
            $columns = $pdo->query('SHOW COLUMNS FROM mod_multilingual_entries')->fetchAll(PDO::FETCH_COLUMN);
            foreach ([
                'body_html_hash', 'pending_category_id', 'pending_slug', 'pending_title', 'pending_excerpt',
                'pending_body_html_hash', 'pending_source_revision', 'pending_source_hash',
                'pending_source_meta_hash', 'pending_seo_title', 'pending_seo_description', 'pending_seo_keyword',
            ] as $obsoleteColumn) {
                if (in_array($obsoleteColumn, $columns, true)) {
                    $pdo->exec('ALTER TABLE mod_multilingual_entries DROP COLUMN ' . $obsoleteColumn);
                }
            }
            cms_multilingual_ensure_source_outputs_table($pdo);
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
            // source_meta_hash now tracks only the page title and slug. SEO fields
            // never participate in translation freshness or public readiness.
            $pdo->exec(
                "UPDATE mod_multilingual_entries e
                 INNER JOIN content_items c ON c.public_id = e.source_content_id
                 SET e.source_meta_hash = SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, '')), 256)
                 WHERE e.status = 'published' AND e.equivalence_verified = 1 AND e.source_hash = c.source_hash"
            );
            $pdo->exec(
                "UPDATE mod_multilingual_entries e
                 LEFT JOIN content_items c ON c.public_id = e.source_content_id
                 SET e.equivalence_verified = 0, e.verified_by = NULL, e.verified_at = NULL
                 WHERE e.status = 'published'
                   AND (c.public_id IS NULL OR c.status <> 'published' OR e.source_hash <> c.source_hash
                        OR e.source_meta_hash IS NULL
                        OR e.source_meta_hash <> SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, '')), 256))"
            );
            // Rebuild both target-language HTML trees from the canonical Persian source.
            // Git history preserves the old generated files; source JSON and translation rows remain intact.
            $resetMigrationKey = 'reset-ar-en-generated-html-v1';
            $resetCheck = $pdo->prepare('SELECT 1 FROM mod_multilingual_migrations WHERE migration_key = :migration_key LIMIT 1');
            $resetCheck->execute(['migration_key' => $resetMigrationKey]);
            if ($resetCheck->fetchColumn() === false) {
                $siteRoot = realpath(dirname(__DIR__, 2));
                if ($siteRoot === false) throw new RuntimeException('ریشه سایت برای بازسازی خروجی زبان‌ها در دسترس نیست.');
                $publishedRoot = $siteRoot . DIRECTORY_SEPARATOR . 'published';
                $publishedRootReal = realpath($publishedRoot);
                if ($publishedRootReal === false || is_link($publishedRoot)) {
                    throw new RuntimeException('ریشه خروجی منتشرشده معتبر نیست؛ بازسازی زبان‌ها متوقف شد.');
                }
                foreach (['ar', 'en'] as $resetLocale) {
                    $localeDirectory = $publishedRoot . DIRECTORY_SEPARATOR . $resetLocale;
                    if (is_link($localeDirectory)) throw new RuntimeException('پوشه خروجی زبان مقصد نمی‌تواند پیوند نمادین باشد.');
                    if (!is_dir($localeDirectory)) continue;
                    $localeReal = realpath($localeDirectory);
                    if ($localeReal === false || !str_starts_with($localeReal, $publishedRootReal . DIRECTORY_SEPARATOR)) {
                        throw new RuntimeException('پوشه خروجی زبان مقصد خارج از مسیر مجاز قرار دارد.');
                    }
                    $iterator = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($localeDirectory, FilesystemIterator::SKIP_DOTS),
                        RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($iterator as $item) {
                        $itemPath = $item->getPathname();
                        if ($item->isLink()) throw new RuntimeException('پیوند نمادین در خروجی قدیمی زبان مقصد شناسایی شد.');
                        if ($item->isDir()) {
                            $remaining = @scandir($itemPath);
                            if (is_array($remaining) && count($remaining) === 2 && !@rmdir($itemPath)) {
                                throw new RuntimeException('پاک‌سازی پوشه خالی خروجی زبان مقصد انجام نشد.');
                            }
                            continue;
                        }
                        if (!$item->isFile() || strtolower($item->getExtension()) !== 'html') continue;
                        if (dirname($itemPath) === $localeDirectory && $item->getFilename() === '_redirects.html') continue;
                        if (!@unlink($itemPath)) throw new RuntimeException('حذف خروجی HTML قدیمی زبان مقصد انجام نشد.');
                    }
                }
                $pdo->exec(
                    "UPDATE mod_multilingual_entries
                     SET status = 'draft', html_hash = NULL, published_at = NULL,
                         body_html_path = NULL, pending_body_html_path = NULL,
                         equivalence_verified = 0, verified_by = NULL, verified_at = NULL
                     WHERE locale IN ('ar', 'en')"
                );
                $pdo->exec("DELETE FROM mod_multilingual_build_queue WHERE locale IN ('ar', 'en')");
                $artifactTableExists = $pdo->query(
                    "SELECT 1 FROM information_schema.tables
                     WHERE table_schema = DATABASE() AND table_name = 'mod_multilingual_github_artifacts' LIMIT 1"
                )->fetchColumn();
                if ($artifactTableExists !== false) {
                    $pdo->exec(
                        "DELETE FROM mod_multilingual_github_artifacts
                         WHERE html_path LIKE 'published/ar/%' OR html_path LIKE 'published/en/%'"
                    );
                }
                $markReset = $pdo->prepare('INSERT INTO mod_multilingual_migrations (migration_key) VALUES (:migration_key)');
                $markReset->execute(['migration_key' => $resetMigrationKey]);
            }
            cms_multilingual_queue_all_switcher_rebuilds($pdo, 'module-upgrade');
            // Reconcile source HTML and GitHub-managed destination pages in bounded background batches.
            cms_multilingual_queue_rebuild($pdo, true);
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
                     SELECT 'entry', public_id, 'fa', 'module-upgrade', 'pending'
                     FROM content_items WHERE status = 'published'
                     ON DUPLICATE KEY UPDATE reason = VALUES(reason), updated_at = CURRENT_TIMESTAMP"
                );
                $sourceQueue->execute();
                $sourceChromeQueue = $pdo->prepare(
                    "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
                     VALUES ('site', 'source-chrome', 'fa', 'module-upgrade', 'pending')
                     ON DUPLICATE KEY UPDATE reason = VALUES(reason), updated_at = CURRENT_TIMESTAMP"
                );
                $sourceChromeQueue->execute();
            }
            // Re-evaluate every saved draft and published item once after the metadata-aware translation schema migration.
            require_once dirname(__DIR__, 2) . '/app/order_chatgpt_automation.php';
            $upgradeRevision = 'translation-reconcile-multilingual-upgrade-' . hash('sha256',
                (string) ($context['from_version'] ?? 'unknown') . ':' . (string) ($context['manifest']['version'] ?? 'unknown')
            );
            $lastId = 0;
            do {
                $backfill = $pdo->prepare(
                    "SELECT id, public_id FROM content_items
                     WHERE status = 'published' AND id > :last_id
                     ORDER BY id ASC LIMIT 200"
                );
                $backfill->execute(['last_id' => $lastId]);
                $rows = $backfill->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    $lastId = max($lastId, (int) $row['id']);
                    cms_order_chatgpt_enqueue_content_event($pdo, (string) $row['public_id'], $upgradeRevision);
                }
            } while (count($rows) === 200);
            cms_multilingual_build_locale_map($pdo);
            cms_multilingual_build_homepage_map($pdo);
            try {
                cms_multilingual_build_sitemap($pdo);
            } catch (Throwable $exception) {
                error_log('Multilingual sitemap refresh during module update failed: ' . $exception->getMessage());
            }
        },
    ],
    'routes' => [],
    'services' => [
        'translation.languages' => 'cms_multilingual_languages',
        'translation.save_language' => 'cms_multilingual_save_language',
        'translation.save_source_robots' => 'cms_multilingual_save_source_robots',
        'translation.save_entry_robots' => 'cms_multilingual_save_entry_robots',
        'translation.delete_language' => 'cms_multilingual_delete_language',
        'translation.queue_rebuild' => 'cms_multilingual_queue_rebuild',
        'translation.process_queue' => 'cms_multilingual_process_queue',
    ],
];
