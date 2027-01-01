<?php
declare(strict_types=1);

require_once __DIR__ . '/section_reconciliation.php';

/**
 * Queue one local plain-text review record per source and target locale.
 * The explicit GitHub Send action stores immutable, versioned order snapshots
 * (multilingual-[locale].txt followed by multilingual-join-[locale]-N.txt).
 * No JSON order or delivery file is created; unsent batches may be refreshed,
 * but sent batches and their GitHub files are never rewritten.
 */
/**
 * Persist section-level translation revisions without reviving the retired
 * provider/JSON segment-memory table. Rows are immutable per source fingerprint.
 */
function cms_multilingual_ensure_section_memory_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS mod_multilingual_section_memory (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_content_id CHAR(26) NOT NULL,
            locale VARCHAR(35) NOT NULL,
            section_id VARCHAR(80) NOT NULL,
            source_hash CHAR(64) NOT NULL,
            source_html MEDIUMTEXT NOT NULL,
            translation_html MEDIUMTEXT NULL,
            status ENUM('pending','approved','superseded') NOT NULL DEFAULT 'pending',
            translation_hash CHAR(64) NULL,
            approved_by BIGINT UNSIGNED NULL,
            approved_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY mod_multilingual_section_memory_revision_unique
                (source_content_id, locale, section_id, source_hash),
            KEY mod_multilingual_section_memory_locale_status_index
                (locale, status, updated_at),
            KEY mod_multilingual_section_memory_source_index
                (source_content_id, locale, section_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function cms_multilingual_ensure_translation_notices_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS mod_multilingual_translation_notices (
            notice_path VARCHAR(512) NOT NULL,
            source_content_id CHAR(26) NOT NULL,
            locale VARCHAR(35) NOT NULL,
            source_fingerprint CHAR(64) NOT NULL,
            body MEDIUMTEXT NOT NULL,
            status ENUM('pending','sent','closed') NOT NULL DEFAULT 'pending',
            github_sha CHAR(40) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            sent_at TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (notice_path),
            UNIQUE KEY mod_multilingual_translation_notices_source_revision_unique (source_content_id, locale, source_fingerprint),
            KEY mod_multilingual_translation_notices_status_updated_index (status, updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    // Upgrade legacy one-row-per-source/locale storage without discarding sent history.
    $indexes = $pdo->query("SHOW INDEX FROM mod_multilingual_translation_notices")->fetchAll(PDO::FETCH_ASSOC);
    $legacyIndex = [];
    $revisionIndex = [];
    foreach ($indexes as $index) {
        $name = (string) ($index['Key_name'] ?? '');
        if ($name === 'mod_multilingual_translation_notices_source_locale_unique') $legacyIndex[] = $index;
        if ($name === 'mod_multilingual_translation_notices_source_revision_unique') $revisionIndex[] = $index;
    }
    if ($legacyIndex !== []) {
        $columns = array_map(static fn(array $row): string => (string) $row['Column_name'], $legacyIndex);
        $unique = count(array_filter($legacyIndex, static fn(array $row): bool => (int) ($row['Non_unique'] ?? 1) === 0)) === count($legacyIndex);
        if ($columns !== ['source_content_id', 'locale'] || !$unique) {
            throw new RuntimeException('ساختار ایندکس قدیمی اعلان ترجمه با انتظار مهاجرت مطابقت ندارد.');
        }
        $pdo->exec('ALTER TABLE mod_multilingual_translation_notices DROP INDEX mod_multilingual_translation_notices_source_locale_unique');
    }
    if ($revisionIndex === []) {
        $pdo->exec(
            'ALTER TABLE mod_multilingual_translation_notices
             ADD UNIQUE KEY mod_multilingual_translation_notices_source_revision_unique
             (source_content_id, locale, source_fingerprint)'
        );
    } else {
        $columns = array_map(static fn(array $row): string => (string) $row['Column_name'], $revisionIndex);
        $unique = count(array_filter($revisionIndex, static fn(array $row): bool => (int) ($row['Non_unique'] ?? 1) === 0)) === count($revisionIndex);
        if ($columns !== ['source_content_id', 'locale', 'source_fingerprint'] || !$unique) {
            throw new RuntimeException('ساختار ایندکس نسخه‌های اعلان ترجمه معتبر نیست.');
        }
    }

    if (!defined('CMS_SITE_ID') || !is_string(CMS_SITE_ID)
        || preg_match('/\\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\\z/D', CMS_SITE_ID) !== 1) {
        $count = (int) $pdo->query('SELECT COUNT(*) FROM mod_multilingual_translation_notices')->fetchColumn();
        if ($count > 0) throw new RuntimeException('برای مهاجرت امن مسیر اعلان‌های قدیمی، شناسه سایت معتبر لازم است.');
        return;
    }
    $noticeRows = $pdo->query(
        'SELECT notice_path, source_content_id, locale, source_fingerprint
         FROM mod_multilingual_translation_notices'
    )->fetchAll(PDO::FETCH_ASSOC);
    $updatePath = $pdo->prepare(
        'UPDATE mod_multilingual_translation_notices SET notice_path = :new_path WHERE notice_path = :old_path'
    );
    foreach ($noticeRows as $noticeRow) {
        $contentId = (string) ($noticeRow['source_content_id'] ?? '');
        $locale = (string) ($noticeRow['locale'] ?? '');
        $fingerprint = (string) ($noticeRow['source_fingerprint'] ?? '');
        $oldPath = (string) ($noticeRow['notice_path'] ?? '');
        if (preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $contentId) !== 1
            || !cms_multilingual_locale_is_valid_target($locale)
            || preg_match('/\\A[a-f0-9]{64}\\z/D', $fingerprint) !== 1) {
            throw new RuntimeException('یکی از سوابق اعلان ترجمه برای مهاجرت نسخه‌ای معتبر نیست.');
        }
        $prefix = 'sites/' . CMS_SITE_ID . '/translation-notices/' . $locale . '/' . $contentId;
        $newPath = $prefix . '-' . $fingerprint . '.txt';
        if (hash_equals($newPath, $oldPath)) continue;
        if (!hash_equals($prefix . '.txt', $oldPath)) {
            throw new RuntimeException('مسیر یکی از اعلان‌های قدیمی با الگوی مورد انتظار مطابقت ندارد؛ مهاجرت متوقف شد.');
        }
        $updatePath->execute(['new_path' => $newPath, 'old_path' => $oldPath]);
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS mod_multilingual_translation_order_batches (
            batch_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            locale VARCHAR(35) NOT NULL,
            order_path VARCHAR(512) NOT NULL,
            body MEDIUMTEXT NOT NULL,
            body_hash CHAR(64) NOT NULL,
            notice_paths_json MEDIUMTEXT NOT NULL,
            shared_fingerprint CHAR(64) NOT NULL DEFAULT '',
            status ENUM('pending','sent') NOT NULL DEFAULT 'pending',
            github_sha CHAR(40) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            sent_at TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (batch_id),
            UNIQUE KEY mod_multilingual_translation_order_batches_path_unique (order_path),
            KEY mod_multilingual_translation_order_batches_locale_status_index (locale, status, batch_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/**
 * Queue one local plain-text notice per target locale. No GitHub API calls are
 * made here; the dashboard's explicit Send action publishes queued notices.
 */
function cms_multilingual_publish_translation_notices(PDO $pdo, string $contentId, ?array $targetLocales = null): array
{
    if (!defined('CMS_SITE_ID') || !is_string(CMS_SITE_ID)
        || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', CMS_SITE_ID) !== 1
        || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $contentId) !== 1) {
        throw new InvalidArgumentException('هویت سایت یا محتوای اعلان ترجمه معتبر نیست.');
    }
    cms_multilingual_ensure_translation_notices_table($pdo);
    $sourceQuery = $pdo->prepare(
        "SELECT public_id, content_type, title, slug, excerpt, source_hash
         FROM content_items WHERE public_id = :id AND status = 'published' LIMIT 1"
    );
    $sourceQuery->execute(['id' => $contentId]);
    $source = $sourceQuery->fetch(PDO::FETCH_ASSOC);
    if (!is_array($source) || !in_array($source['content_type'] ?? '', ['page', 'article'], true)) {
        return ['status' => 'not-published', 'queued' => [], 'unchanged' => []];
    }
    $sourceHash = (string) ($source['source_hash'] ?? '');
    if (preg_match('/\A[a-f0-9]{64}\z/D', $sourceHash) !== 1) {
        throw new RuntimeException('اثر انگشت محتوای فارسی برای اعلان ترجمه معتبر نیست.');
    }
    // Track only translation-relevant source content; SEO-only edits must never create translation work.
    $sourceFingerprint = hash(
        'sha256',
        implode("\x1f", [
            $sourceHash,
            (string) ($source['title'] ?? ''),
            (string) ($source['slug'] ?? ''),
            (string) ($source['excerpt'] ?? ''),
        ])
    );
    $locales = $targetLocales;
    if ($locales === null) {
        $locales = $pdo->query(
            'SELECT locale FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale'
        )->fetchAll(PDO::FETCH_COLUMN);
    }
    if (!is_array($locales)) throw new RuntimeException('فهرست زبان‌های مقصد معتبر نیست.');
    $enabledTargetLocale = $pdo->prepare(
        'SELECT 1 FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 LIMIT 1'
    );

    $type = (string) $source['content_type'];
    $sourceSlug = (string) $source['slug'];
    if (preg_match('/\A[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\z/uD', $sourceSlug) !== 1) {
        throw new RuntimeException('نامک محتوای منتشرشده برای اعلان ترجمه معتبر نیست.');
    }

    $sourcePath = cms_multilingual_content_html_path('fa', $type, $sourceSlug);
    $sourceOutputQuery = $pdo->prepare(
        'SELECT source_hash, html_hash FROM mod_multilingual_source_outputs
         WHERE output_key = :output_key AND html_path = :html_path LIMIT 1'
    );
    $siteRoot = realpath(dirname(__DIR__, 2));
    $sourceFile = $siteRoot !== false
        ? $siteRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourcePath) : '';
    $sourceOutputQuery->execute(['output_key' => 'entry:' . $contentId, 'html_path' => $sourcePath]);
    $sourceOutput = $sourceOutputQuery->fetch(PDO::FETCH_ASSOC);
    $sourceDiskHash = $sourceFile !== '' && !is_link($sourceFile) && is_file($sourceFile)
        ? @hash_file('sha256', $sourceFile) : false;
    $sourceOutputValid = is_array($sourceOutput)
        && hash_equals($sourceHash, (string) ($sourceOutput['source_hash'] ?? ''))
        && $siteRoot !== false && $sourceFile !== ''
        && cms_multilingual_path_within(realpath($sourceFile) ?: '', $siteRoot)
        && is_string($sourceDiskHash)
        && hash_equals((string) ($sourceOutput['html_hash'] ?? ''), $sourceDiskHash);
    if (!$sourceOutputValid) {
        // Sending a translation notice must never rebuild or replace the published Persian HTML.
        // Source publication/reconciliation owns that operation; the notice sender only verifies it.
        throw new RuntimeException('فایل HTML فارسی با رکورد خروجی و اثر انگشت فعلی منطبق نیست؛ برای جلوگیری از بازنویسی خودکار، ارسال سفارش ترجمه متوقف شد. ابتدا خروجی فارسی را از مسیر انتشار عادی CMS اصلاح کنید.');
    }

    $findEntry = $pdo->prepare(
        'SELECT slug, html_path, status, source_hash, source_meta_hash, equivalence_verified, pending_body_html_path FROM mod_multilingual_entries
         WHERE source_content_id = :source_id AND locale = :locale LIMIT 1'
    );
    $checkSlug = $pdo->prepare(
        'SELECT source_content_id FROM mod_multilingual_entries
         WHERE locale = :locale AND slug = :slug AND source_content_id <> :source_id LIMIT 1'
    );
    // Before translation is complete, this row may carry the Persian source slug
    // only as a temporary locator for the pending job. The translated slug exists
    // only in the private/GitHub HTML marker and must not be written to the DB here.
    // The receive path persists the translated slug/html_path only after full HTML
    // validation and successful canonical publication.
    $insertEntry = $pdo->prepare(
        "INSERT INTO mod_multilingual_entries
            (source_content_id, content_type, locale, slug, title, status, html_path, source_revision, source_hash)
         VALUES
            (:source_id, :content_type, :locale, :slug, :title, 'draft', :html_path, 1, :source_hash)"
    );
    $updateEntry = $pdo->prepare(
        "UPDATE mod_multilingual_entries
         SET content_type = :content_type,
             slug = IF(status = 'published', slug, :slug),
             title = IF(status = 'published', title, :title),
             html_path = IF(status = 'published' AND html_path IS NOT NULL, html_path, :html_path),
             source_hash = IF(status = 'published', source_hash, :source_hash),
             source_revision = GREATEST(source_revision, 1),
             status = IF(status = 'published', 'published', 'draft'),
             html_hash = IF(status = 'published', html_hash, NULL),
             published_at = IF(status = 'published', published_at, NULL)
         WHERE source_content_id = :source_id AND locale = :locale"
    );
    $queueDraftBuild = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('entry', :source_id, :locale, 'translation-requested', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending',
             attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $targets = [];
    $draftBuildCount = 0;
    foreach (array_values(array_unique($locales)) as $locale) {
        if (!is_string($locale)
            || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1
            || $locale === 'fa') {
            throw new InvalidArgumentException('زبان مقصد اعلان ترجمه معتبر نیست.');
        }
        $enabledTargetLocale->execute(['locale' => $locale]);
        if ($enabledTargetLocale->fetchColumn() === false) {
            continue;
        }
        $findEntry->execute(['source_id' => $contentId, 'locale' => $locale]);
        $entry = $findEntry->fetch(PDO::FETCH_ASSOC);
        $targetSlug = is_array($entry) && is_string($entry['slug'] ?? null)
            && preg_match('/\A[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\z/uD', $entry['slug']) === 1
            ? (string) $entry['slug'] : $sourceSlug;
        $targetPath = cms_multilingual_content_html_path($locale, $type, $targetSlug);
        $entryPathValid = is_array($entry)
            && is_string($entry['html_path'] ?? null)
            && hash_equals($targetPath, (string) $entry['html_path']);
        if (is_array($entry) && ($entry['status'] ?? '') === 'published' && !$entryPathValid) {
            throw new RuntimeException('مسیر HTML ترجمه منتشرشده با نوع محتوا و نامک ثبت‌شده آن یکسان نیست: ' . $locale);
        }
        if ($entryPathValid) $targetPath = (string) $entry['html_path'];
        $checkSlug->execute(['locale' => $locale, 'slug' => $targetSlug, 'source_id' => $contentId]);
        $slugOwner = $checkSlug->fetchColumn();
        if (is_string($slugOwner) && $slugOwner !== '') {
            throw new RuntimeException('نامک زبان مقصد برای محتوای دیگری رزرو شده است؛ اعلان ترجمه بدون بازنویسی صفحه دیگر متوقف شد: ' . $locale);
        }
        $entrySourceIsCurrent = is_array($entry)
            && is_string($entry['source_hash'] ?? null)
            && hash_equals($sourceHash, (string) $entry['source_hash']);
        $sourceMetaHash = hash('sha256', (string) $source['title'] . "\x1f" . (string) $source['slug'] . "\x1f" . (string) ($source['excerpt'] ?? ''));
        $entryMetaIsCurrent = is_array($entry)
            && is_string($entry['source_meta_hash'] ?? null)
            && hash_equals($sourceMetaHash, (string) $entry['source_meta_hash']);
        $hasPendingDraftPath = is_array($entry)
            && is_string($entry['pending_body_html_path'] ?? null)
            && trim((string) $entry['pending_body_html_path']) !== '';
        // Legacy published translations created before the source-fingerprint
        // contract cannot be safely promoted or assigned a translated slug.
        // Rebuild a private draft from the current Persian HTML so the translator
        // can review the complete document and return the required fingerprint
        // and cms-translated-slug markers. Never certify an old translation by
        // stamping a fingerprint onto it automatically.
        $publishedHtmlHasCurrentFingerprint = false;
        if (is_array($entry) && ($entry['status'] ?? '') === 'published'
            && !$hasPendingDraftPath && is_string($entry['html_path'] ?? null)
            && hash_equals($targetPath, (string) $entry['html_path'])) {
            $publishedHtmlFile = $root . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, (string) $entry['html_path']);
            if (!is_link($publishedHtmlFile) && is_file($publishedHtmlFile)
                && cms_multilingual_path_within(realpath($publishedHtmlFile) ?: '', $root)) {
                $publishedHtml = file_get_contents($publishedHtmlFile);
                $publishedHtmlHasCurrentFingerprint = is_string($publishedHtml)
                    && cms_multilingual_has_leading_source_fingerprint_marker($publishedHtml, $sourceFingerprint);
            }
        }
        $needsLegacyTranslationReview = is_array($entry)
            && ($entry['status'] ?? '') === 'published'
            && !$hasPendingDraftPath
            && !$publishedHtmlHasCurrentFingerprint;
        $needsDraftBuild = !is_array($entry)
            || !$entrySourceIsCurrent
            || !$entryMetaIsCurrent
            || $needsLegacyTranslationReview
            || (!$hasPendingDraftPath && (($entry['status'] ?? '') !== 'published'
                || (int) ($entry['equivalence_verified'] ?? 0) !== 1));
        $entryValues = [
            'source_id' => $contentId,
            'content_type' => $type,
            'locale' => $locale,
            'slug' => $targetSlug,
            'title' => (string) $source['title'],
            'html_path' => $targetPath,
            'source_hash' => $sourceHash,
        ];
        if (is_array($entry)) {
            $updateEntry->execute($entryValues);
        } else {
            $insertEntry->execute($entryValues);
        }
        // Queue only when the target has no draft yet or its source revision is stale.
        // Never rebuild an already-pending private draft during a routine settings save.
        if ($needsDraftBuild) {
            $queueDraftBuild->execute(['source_id' => $contentId, 'locale' => $locale]);
            $draftBuildCount++;
        }
        $targets[] = ['locale' => $locale, 'path' => $targetPath, 'draft_path' => cms_multilingual_content_translation_file_path($locale, $type, $targetSlug)];
    }



    $findNotice = $pdo->prepare(
        'SELECT body, status FROM mod_multilingual_translation_notices WHERE notice_path = :notice_path LIMIT 1'
    );
    $saveNotice = $pdo->prepare(
        "INSERT INTO mod_multilingual_translation_notices
            (notice_path, source_content_id, locale, source_fingerprint, body, status)
         VALUES (:notice_path, :source_content_id, :locale, :source_fingerprint, :body, 'pending')
         ON DUPLICATE KEY UPDATE
            source_fingerprint = VALUES(source_fingerprint),
            body = VALUES(body),
            status = 'pending',
            github_sha = NULL,
            sent_at = NULL,
            updated_at = CURRENT_TIMESTAMP"
    );
    $queued = [];
    $unchanged = [];
    foreach ($targets as $target) {
        $locale = $target['locale'];
        $targetPath = $target['path'];
        $draftPath = (string) $target['draft_path'];
        $pendingSectionQuery = $pdo->prepare(
            "SELECT section_id FROM mod_multilingual_section_memory
             WHERE source_content_id = :source_id AND locale = :locale AND status = 'pending'
             ORDER BY section_id"
        );
        $pendingSectionQuery->execute(['source_id' => $contentId, 'locale' => $locale]);
        $pendingSectionIds = $pendingSectionQuery->fetchAll(PDO::FETCH_COLUMN);
        $pendingSectionIds = array_values(array_filter(
            $pendingSectionIds,
            static fn ($sectionId): bool => is_string($sectionId)
                && preg_match('/\\A[A-Za-z0-9][A-Za-z0-9_-]{0,79}\\z/D', $sectionId) === 1
        ));
        $pendingSectionLine = $pendingSectionIds !== []
            ? 'سکشن‌های دارای revision جدید و نیازمند ترجمه: ' . implode(', ', $pendingSectionIds) . "\n"
            : '';
        $body = "محتوای منتشرشده یا تغییرکرده و نیازمند بررسی ترجمه\n"
            . 'عنوان: ' . trim((string) $source['title']) . "\n"
            . "تصویر شاخص: URL و فایل تصویر را تغییر نده؛ فقط متن alt موجود در HTML و ویژگی‌های دسترس‌پذیری را ترجمه کن.\n"
            . 'زبان مقصد: ' . $locale . "\n"
            . 'مبدأ انتشار: ' . $sourcePath . "\n"
            . "مسیرهای published/... نسبت به ریشه فایل‌های سایت هستند؛ در GitHub آن‌ها را زیر پوشه ریشه همین سایت باز کن، نه در ریشه مخزن مگر اینکه ریشه سایت همان ریشه مخزن باشد.\n"
            . 'فایل HTML مرجع فارسی برای مقایسه: ' . $sourcePath . "\n"
            . 'مسیر انتشار مقصد پس از تأیید: ' . $targetPath . "\n"
            . 'فایل HTML مقصد برای ترجمه: ' . $draftPath . "\n"
            . "فایل موقت مقصد از HTML کامل فارسی ساخته شده است؛ همین فایل را کامل ترجمه و ویرایش کن و آن را در همان مسیر موقت اعلام‌شده نگه دار تا CMS بتواند دریافتش کند. نامک و نام پوشه صفحه نیز بخشی از ترجمه است: مقدار نشانگر <!-- cms-translated-slug: ... --> را به یک نامک کوتاه و مناسب زبان مقصد تنظیم کن؛ اگر نامک موجود از قبل مناسب زبان مقصد است، همان را حفظ کن. تا وقتی تمام HTML ترجمه نشده و همه اعتبارسنجی‌ها موفق نشده‌اند، نامک ترجمه‌شده در وضعیت Hold است: آن را در دیتابیس ثبت نکن، پوشه را تغییر نام نده و فایل را جابه‌جا نکن. پس از دریافت و تأیید کامل، CMS خودش پوشه مقصد را با نامک ترجمه‌شده منتشر و فقط slug و html_path را در رکورد زبان مقصد ثبت می‌کند؛ محتوای HTML فقط در فایل باقی می‌ماند و وارد دیتابیس نمی‌شود. خودت مسیر جایگزین نساز.\n"
            . "پیش از ترجمه، پوشه docs-brand مربوط به همین سایت را در ریشه فایل‌های سایت پیدا کن و ابتدا README.md آن را بخوان؛ سپس فقط اسناد مرتبطی را که همان فایل معرفی می‌کند برای هویت برند، نام رسمی شرکت، محصولات، اصطلاحات تخصصی، لحن و اطلاعات تماس بررسی کن. اطلاعات تجاری را حدس نزن؛ اگر سند لازم در دسترس نیست، توقف کن و گزارش بده.\n"
            . "ویژگی data-translation-excerpt خلاصهٔ مستقل مقاله برای کارت‌های آرشیو است؛ متن داخل آن را هم ترجمه کن و نام و ساختار این ویژگی را حفظ کن.\n"
            . 'اثر انگشت نسخه محتوای فارسی (بدون وابستگی به سئو): ' . $sourceFingerprint . "\n"
            . $pendingSectionLine
            . 'نشانگر لازم در HTML مقصد: <!-- akampack-source-fingerprint: ' . $sourceFingerprint . " -->\n"
            . "اقدام: HTML کامل و فعلی فارسی را با HTML مقصد مقایسه کن. اگر هر بخش از یک سکشن تغییر کرده است (برای نمونه hero)، ابتدا کل سکشن متناظر در HTML مقصد را یک‌جا و به‌طور کامل با همان سکشن از HTML فارسی فعلی جایگزین کن؛ اصلاح چند متن، patch کردن چند تگ یا نگه‌داشتن markup قدیمی مجاز نیست. این جایگزینی باید پیش از ترجمه انجام شود و تمام تگ‌ها، عناصر، ترتیب، id، class، data-*، سایر ویژگی‌ها، لینک‌ها، منابع رسانه‌ای و ساختار ظاهری سکشن را دقیقاً از نسخه فارسی جدید منتقل کند. پس از جایگزینی کامل، فقط متن‌های قابل‌مشاهده و ویژگی‌های متنی دسترس‌پذیری همان سکشن را به زبان مقصد ترجمه کن. سکشن‌های بدون تغییر را دست‌نخورده نگه دار و هیچ متن فارسی در خروجی مقصد باقی نماند. متن alt تصویر شاخص و ویژگی‌های متنی دسترس‌پذیری را ترجمه کن، اما URL تصویر، فایل تصویر و شناسه رسانه را دقیقاً حفظ کن. robots، canonical، hreflang و آدرس‌های URL را ترجمه یا تغییر نده. نام برند، شرکت، محصولات و اصطلاحات را فقط مطابق اسناد مرتبط در docs-brand همین مخزن ترجمه کن؛ هیچ نام یا معادل رسمی را از خودت نساز. کدهای فنی PE، LDPE، LLDPE و HDPE و واحدها را تغییر نده؛ اعداد و مقادیر فنی را دقیقاً از منبع حفظ کن و در همه زبان‌های مقصد فقط از رقم‌های لاتین ASCII یعنی 0 تا 9 استفاده کن. هیچ استاندارد یا گواهی تازه‌ای اضافه نکن. امتیاز و تنظیمات فنی robots خارج از ترجمه‌اند و نباید تغییر کنند. نشانگر بالا را دقیقاً در ابتدای HTML مقصد نگه دار/به‌روز کن تا CMS نسخه ترجمه را تشخیص دهد. فایل اعلان را حذف نکن؛ Worker پس از دریافت HTML و تأیید نشانگر نسخه، آن را خودکار می‌بندد.\n";
        $noticePath = 'sites/' . CMS_SITE_ID . '/translation-notices/' . $locale . '/' . $contentId . '-' . $sourceFingerprint . '.txt';
        $findNotice->execute(['notice_path' => $noticePath]);
        $existing = $findNotice->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing) && is_string($existing['body'] ?? null)
            && hash_equals($body, $existing['body'])) {
            $unchanged[] = $locale;
            continue;
        }
        $saveNotice->execute([
            'notice_path' => $noticePath,
            'source_content_id' => $contentId,
            'locale' => $locale,
            'source_fingerprint' => $sourceFingerprint,
            'body' => $body,
        ]);
        $queued[] = $locale;
    }
    return [
        'status' => 'queued',
        'queued' => $queued,
        'unchanged' => $unchanged,
        'draft_builds_queued' => $draftBuildCount,
    ];
}

/**
 * Publish queued plain-text translation notices. This function is called only
 * from the GitHub dashboard's explicit Send action.
 */
function cms_multilingual_publish_queued_translation_notices(PDO $pdo, int $limit = 500): array
{
    require_once dirname(__DIR__, 2) . '/app/github.php';
    if (!defined('CMS_SITE_ID') || !is_string(CMS_SITE_ID)
        || preg_match('/\\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\\z/D', CMS_SITE_ID) !== 1) {
        throw new RuntimeException('هویت سایت برای ارسال اعلان‌های ترجمه معتبر نیست.');
    }
    cms_multilingual_ensure_translation_notices_table($pdo);
    $limit = max(1, min(500, $limit));
    // Never send stale notice snapshots (including notices created by older
    // SEO-coupled fingerprints). Only records matching the current translatable
    // source revision are eligible for the consolidated GitHub file.
    $currentFingerprintSql = "SHA2(CONCAT(source.source_hash, CHAR(31), COALESCE(source.title, ''), CHAR(31), COALESCE(source.slug, ''), CHAR(31), COALESCE(source.excerpt, '')), 256)";
    $localeQuery = $pdo->prepare(
        "SELECT DISTINCT notice.locale
         FROM mod_multilingual_translation_notices notice
         INNER JOIN content_items source ON source.public_id = notice.source_content_id
         INNER JOIN mod_multilingual_languages language
           ON language.locale = notice.locale AND language.is_enabled = 1 AND language.is_source = 0
         WHERE notice.status = 'pending'
           AND source.status = 'published'
           AND notice.source_fingerprint = {$currentFingerprintSql}
         ORDER BY notice.locale ASC
         LIMIT :limit"
    );
    $localeQuery->bindValue(':limit', $limit, PDO::PARAM_INT);
    $localeQuery->execute();
    $localeSet = array_fill_keys(array_map('strval', $localeQuery->fetchAll(PDO::FETCH_COLUMN)), true);
    $sharedReviewsByLocale = [];
    $sharedReviewFailures = [];
    $enabledLocales = $pdo->query(
        'SELECT locale FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale'
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($enabledLocales as $enabledLocaleValue) {
        $enabledLocale = (string) $enabledLocaleValue;
        try {
            $sharedReviews = cms_multilingual_shared_translation_review($pdo, $enabledLocale);
            if ($sharedReviews !== []) {
                $localeSet[$enabledLocale] = true;
                $sharedReviewsByLocale[$enabledLocale] = $sharedReviews;
            }
        } catch (Throwable $sharedReviewError) {
            $sharedReviewFailures[] = $enabledLocale;
            error_log('Shared translation order review failed for ' . $enabledLocale . ': ' . get_class($sharedReviewError));
        }
    }
    $locales = array_keys($localeSet);
    sort($locales);
    $locales = array_slice($locales, 0, $limit);
    $allNotices = $pdo->prepare(
        "SELECT notice.notice_path, notice.locale, notice.source_content_id,
                notice.source_fingerprint, notice.body, notice.status
         FROM mod_multilingual_translation_notices notice
         INNER JOIN content_items source ON source.public_id = notice.source_content_id
         INNER JOIN mod_multilingual_languages language
           ON language.locale = notice.locale AND language.is_enabled = 1 AND language.is_source = 0
         WHERE notice.locale = :locale
           AND notice.status = 'pending'
           AND source.status = 'published'
           AND notice.source_fingerprint = {$currentFingerprintSql}
         ORDER BY notice.source_content_id ASC"
    );
    $markNoticeSent = $pdo->prepare(
        "UPDATE mod_multilingual_translation_notices
         SET status = 'sent', github_sha = :github_sha, sent_at = COALESCE(sent_at, CURRENT_TIMESTAMP)
         WHERE notice_path = :notice_path AND status = 'pending'"
    );
    $findPendingBatch = $pdo->prepare(
        "SELECT batch_id, order_path, body, body_hash, notice_paths_json, shared_fingerprint
         FROM mod_multilingual_translation_order_batches
         WHERE locale = :locale AND status = 'pending'
         ORDER BY batch_id DESC LIMIT 1"
    );
    $findLastSentBatch = $pdo->prepare(
        "SELECT shared_fingerprint FROM mod_multilingual_translation_order_batches
         WHERE locale = :locale AND status = 'sent'
         ORDER BY batch_id DESC LIMIT 1"
    );
    $updatePendingBatch = $pdo->prepare(
        "UPDATE mod_multilingual_translation_order_batches
         SET body = :body, body_hash = :body_hash, notice_paths_json = :notice_paths_json,
             shared_fingerprint = :shared_fingerprint
         WHERE batch_id = :batch_id AND status = 'pending'"
    );
    $insertBatch = $pdo->prepare(
        "INSERT INTO mod_multilingual_translation_order_batches
         (locale, order_path, body, body_hash, notice_paths_json, shared_fingerprint, status)
         VALUES (:locale, :order_path, :body, :body_hash, :notice_paths_json, :shared_fingerprint, 'pending')"
    );
    $markBatchSent = $pdo->prepare(
        "UPDATE mod_multilingual_translation_order_batches
         SET status = 'sent', github_sha = :github_sha, sent_at = COALESCE(sent_at, CURRENT_TIMESTAMP)
         WHERE batch_id = :batch_id AND status = 'pending'"
    );
    $published = [];
    $unchanged = [];
    $failed = $sharedReviewFailures;
    foreach ($locales as $localeValue) {
        $locale = is_string($localeValue) ? $localeValue : '';
        if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1 || $locale === 'fa') {
            $failed[] = $locale !== '' ? $locale : 'unknown-locale';
            continue;
        }
        if (in_array($locale, $sharedReviewFailures, true)) continue;

        try {
            $allNotices->execute(['locale' => $locale]);
            $rows = $allNotices->fetchAll(PDO::FETCH_ASSOC);
            $sharedReviews = $sharedReviewsByLocale[$locale] ?? [];
            $sharedFingerprint = $sharedReviews !== []
                ? hash('sha256', json_encode(array_map(
                    static fn(array $review): array => [
                        (string) ($review['component_key'] ?? ''),
                        (string) ($review['source_hash'] ?? ''),
                    ],
                    $sharedReviews
                ), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
                : '';

            $findLastSentBatch->execute(['locale' => $locale]);
            $lastSentSharedFingerprint = $findLastSentBatch->fetchColumn();
            if ($sharedFingerprint !== '' && is_string($lastSentSharedFingerprint)
                && hash_equals($sharedFingerprint, $lastSentSharedFingerprint)) {
                $sharedReviews = [];
                $sharedFingerprint = '';
            }

            $pendingBatch = null;
            $findPendingBatch->execute(['locale' => $locale]);
            $candidateBatch = $findPendingBatch->fetch(PDO::FETCH_ASSOC);
            if (is_array($candidateBatch)) {
                $candidatePath = (string) ($candidateBatch['order_path'] ?? '');
                $candidateBody = (string) ($candidateBatch['body'] ?? '');
                $candidateHash = (string) ($candidateBatch['body_hash'] ?? '');
                $candidatePaths = json_decode((string) ($candidateBatch['notice_paths_json'] ?? ''), true);
                if ($candidatePath === '' || $candidateBody === ''
                    || !hash_equals(hash('sha256', $candidateBody), $candidateHash)
                    || !is_array($candidatePaths) || !array_is_list($candidatePaths)) {
                    throw new RuntimeException('پیش‌نویس ارسال سفارش تجمیعی در صف خروجی معتبر نیست.');
                }
                $remoteCandidate = cms_github_workspace_request('GET', $candidatePath);
                $remoteCandidateBody = is_string($remoteCandidate['content'] ?? null)
                    ? base64_decode((string) $remoteCandidate['content'], true) : false;
                $remoteCandidateSha = is_string($remoteCandidate['sha'] ?? null) ? (string) $remoteCandidate['sha'] : '';
                if ($remoteCandidate !== []) {
                    if (!is_string($remoteCandidateBody) || !hash_equals($candidateBody, $remoteCandidateBody)
                        || preg_match('/\\A[a-f0-9]{40}\\z/iD', $remoteCandidateSha) !== 1) {
                        throw new RuntimeException('مسیر سفارش در GitHub وجود دارد اما با snapshot صف خروجی یکسان نیست؛ برای جلوگیری از بازنویسی سفارش احتمالا ارسال‌شده، عملیات متوقف شد.');
                    }
                    foreach ($candidatePaths as $candidateNoticePath) {
                        if (!is_string($candidateNoticePath) || $candidateNoticePath === '') {
                            throw new RuntimeException('فهرست اعلان‌های متعلق به سفارش بازیابی‌شده معتبر نیست.');
                        }
                        $markNoticeSent->execute([
                            'github_sha' => $remoteCandidateSha,
                            'notice_path' => $candidateNoticePath,
                        ]);
                    }
                    $markBatchSent->execute([
                        'github_sha' => $remoteCandidateSha,
                        'batch_id' => (int) $candidateBatch['batch_id'],
                    ]);
                    $alreadyIncluded = array_fill_keys($candidatePaths, true);
                    $rows = array_values(array_filter($rows, static fn(array $row): bool =>
                        !isset($alreadyIncluded[(string) ($row['notice_path'] ?? '')])
                    ));
                    if ($sharedFingerprint !== ''
                        && hash_equals($sharedFingerprint, (string) ($candidateBatch['shared_fingerprint'] ?? ''))) {
                        $sharedReviews = [];
                        $sharedFingerprint = '';
                    }
                    $unchanged[] = $locale;
                } else {
                    $pendingBatch = $candidateBatch;
                }
            }

            $blocks = [];
            $validRows = [];
            $noticePaths = [];
            foreach ($rows as $row) {
                $noticePath = (string) ($row['notice_path'] ?? '');
                $contentId = (string) ($row['source_content_id'] ?? '');
                $fingerprint = (string) ($row['source_fingerprint'] ?? '');
                $body = trim((string) ($row['body'] ?? ''));
                $expectedNoticePath = 'sites/' . CMS_SITE_ID . '/translation-notices/' . $locale . '/' . $contentId . '-' . $fingerprint . '.txt';
                if (!hash_equals($expectedNoticePath, $noticePath)
                    || preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $contentId) !== 1
                    || preg_match('/\\A[a-f0-9]{64}\\z/D', $fingerprint) !== 1
                    || $body === '') {
                    throw new RuntimeException('یکی از اعلان‌های صفحه برای سفارش تجمیعی ' . $locale . ' معتبر نیست.');
                }
                $blocks[] = "شناسه محتوا: " . $contentId . "\n" . $body;
                $validRows[] = $row;
                $noticePaths[] = $noticePath;
            }
            if ($validRows === [] && $sharedReviews === []) continue;

            $aggregateBody = "# multilingual-" . $locale . "\n"
                . "تعداد موارد صفحه و مقاله: " . count($validRows) . "\n"
                . "تعداد اجزای مشترک: " . count($sharedReviews) . "\n"
                . "این snapshot یک سفارش مستقل است؛ سفارش‌های ارسال‌شده قبلی را تغییر نده.\n";
            if ($blocks !== []) {
                $aggregateBody .= "\n" . implode("\n\n==================================================\n\n", $blocks) . "\n";
            }
            if ($sharedReviews !== []) {
                $aggregateBody .= "\n\n" . cms_multilingual_shared_translation_notice_block($locale, $sharedReviews) . "\n";
            }
            $aggregateHash = hash('sha256', $aggregateBody);
            $noticePathsJson = json_encode($noticePaths, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            if (is_array($pendingBatch)) {
                $batchId = (int) $pendingBatch['batch_id'];
                $aggregatePath = (string) $pendingBatch['order_path'];
                $updatePendingBatch->execute([
                    'body' => $aggregateBody,
                    'body_hash' => $aggregateHash,
                    'notice_paths_json' => $noticePathsJson,
                    'shared_fingerprint' => $sharedFingerprint,
                    'batch_id' => $batchId,
                ]);
            } else {
                $noticeRoot = 'sites/' . CMS_SITE_ID . '/translation-notices';
                $directoryItems = cms_github_workspace_request('GET', $noticeRoot);
                if (!is_array($directoryItems)) {
                    throw new RuntimeException('فهرست سفارش‌های قبلی GitHub قابل خواندن نیست.');
                }
                $baseName = 'multilingual-' . $locale . '.txt';
                $baseExists = false;
                $maxJoin = 0;
                foreach ($directoryItems as $directoryItem) {
                    if (!is_array($directoryItem) || ($directoryItem['type'] ?? '') !== 'file'
                        || !is_string($directoryItem['name'] ?? null)) continue;
                    $name = (string) $directoryItem['name'];
                    if (hash_equals($baseName, $name)) $baseExists = true;
                    if (preg_match('/\\Amultilingual-join-' . preg_quote($locale, '/') . '-([1-9][0-9]{0,7})\\.txt\\z/D', $name, $joinMatch) === 1) {
                        $maxJoin = max($maxJoin, (int) $joinMatch[1]);
                    }
                }
                $aggregatePath = $baseExists || $maxJoin > 0
                    ? $noticeRoot . '/multilingual-join-' . $locale . '-' . ($maxJoin + 1) . '.txt'
                    : $noticeRoot . '/' . $baseName;
                $insertBatch->execute([
                    'locale' => $locale,
                    'order_path' => $aggregatePath,
                    'body' => $aggregateBody,
                    'body_hash' => $aggregateHash,
                    'notice_paths_json' => $noticePathsJson,
                    'shared_fingerprint' => $sharedFingerprint,
                ]);
                $batchId = (int) $pdo->lastInsertId();
            }

            $existingOrder = cms_github_workspace_request('GET', $aggregatePath);
            $existingBody = is_string($existingOrder['content'] ?? null)
                ? base64_decode((string) $existingOrder['content'], true) : false;
            $existingSha = is_string($existingOrder['sha'] ?? null) ? (string) $existingOrder['sha'] : '';
            if ($existingOrder !== []) {
                if (!is_string($existingBody) || !hash_equals($aggregateBody, $existingBody)
                    || preg_match('/\\A[a-f0-9]{40}\\z/iD', $existingSha) !== 1) {
                    throw new RuntimeException('فایل سفارش مقصد از قبل وجود دارد و محتوای آن متفاوت است؛ هیچ سفارش ارسالی بازنویسی نمی‌شود.');
                }
                $writtenSha = $existingSha;
                $unchanged[] = $locale;
            } else {
                $written = cms_github_workspace_request('PUT', $aggregatePath, [
                    'message' => 'Publish immutable multilingual translation order ' . basename($aggregatePath),
                    'content' => base64_encode($aggregateBody),
                ]);
                $writtenSha = $written['content']['sha'] ?? null;
                if (($written['content']['path'] ?? null) !== $aggregatePath
                    || !is_string($writtenSha) || preg_match('/\\A[a-f0-9]{40}\\z/iD', $writtenSha) !== 1) {
                    throw new RuntimeException('ثبت snapshot مستقل سفارش ترجمه در GitHub تأیید نشد: ' . $locale);
                }
                $published[] = $locale;
            }

            foreach ($noticePaths as $noticePath) {
                $markNoticeSent->execute(['github_sha' => $writtenSha, 'notice_path' => $noticePath]);
                // Per-page files are legacy transport artifacts; delete only after the immutable aggregate is confirmed.
                try {
                    $legacy = cms_github_workspace_request('GET', $noticePath);
                    $legacySha = is_string($legacy['sha'] ?? null) ? (string) $legacy['sha'] : '';
                    if (preg_match('/\\A[a-f0-9]{40}\\z/iD', $legacySha) === 1) {
                        cms_github_workspace_request('DELETE', $noticePath, [
                            'message' => 'Remove per-page notice after immutable aggregate confirmation',
                            'sha' => $legacySha,
                        ]);
                    }
                } catch (Throwable $cleanupError) {
                    error_log('Legacy multilingual notice cleanup deferred for ' . $locale . ': ' . get_class($cleanupError));
                }
            }
            $markBatchSent->execute(['github_sha' => $writtenSha, 'batch_id' => $batchId]);
        } catch (Throwable $exception) {
            $failed[] = $locale;
            error_log('Immutable multilingual translation order send failed for ' . $locale . ': ' . get_class($exception) . ' / ' . $exception->getMessage());
        }
    }
    $remainingQuery = $pdo->query(
        "SELECT COUNT(*)
         FROM mod_multilingual_translation_notices notice
         INNER JOIN content_items source ON source.public_id = notice.source_content_id
         INNER JOIN mod_multilingual_languages language
           ON language.locale = notice.locale AND language.is_enabled = 1 AND language.is_source = 0
         WHERE notice.status = 'pending'
           AND source.status = 'published'
           AND notice.source_fingerprint = {$currentFingerprintSql}"
    );
    $sharedRemaining = array_sum(array_map('count', $sharedReviewsByLocale));
    return ['published' => $published, 'unchanged' => $unchanged, 'failed' => $failed,
        'remaining' => (int) $remainingQuery->fetchColumn() + $sharedRemaining];
}

/** Marker interface for permanent translation failures that require a correction order. */
interface CmsMultilingualRecoverableTranslationViolation {}

/** Translation-content failures that historically used DomainException. */
class CmsMultilingualTranslationContentViolation extends DomainException implements CmsMultilingualRecoverableTranslationViolation {}

/** Source-language text remains in a translation response that historically used InvalidArgumentException. */
final class CmsMultilingualSourceCopyViolation extends InvalidArgumentException implements CmsMultilingualRecoverableTranslationViolation {}

/** Malformed or incomplete translation output that can be corrected from the immutable request. */
final class CmsMultilingualResponseViolation extends InvalidArgumentException implements CmsMultilingualRecoverableTranslationViolation {}

/** Numeric, technical-code, HTML or URL token validation failures. */
final class CmsMultilingualProtectedTokenViolation extends InvalidArgumentException implements CmsMultilingualRecoverableTranslationViolation {}

/** Verify a named database index has the exact expected columns and uniqueness. */
function cms_multilingual_index_matches(PDO $pdo, string $table, string $index, array $columns, bool $unique): bool
{
    foreach ([$table, $index, ...$columns] as $identifier) {
        if (!is_string($identifier) || preg_match('/\\A[a-zA-Z0-9_]{1,64}\\z/D', $identifier) !== 1) {
            throw new InvalidArgumentException('شناسه ایندکس چندزبانه معتبر نیست.');
        }
    }
    if ($columns === []) throw new InvalidArgumentException('ستون‌های ایندکس چندزبانه خالی هستند.');
    $statement = $pdo->prepare(
        'SELECT COLUMN_NAME, NON_UNIQUE, SEQ_IN_INDEX
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND INDEX_NAME = :index_name
         ORDER BY SEQ_IN_INDEX'
    );
    $statement->execute(['table_name' => $table, 'index_name' => $index]);
    $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) return false;
    $actualColumns = [];
    foreach ($rows as $row) {
        $actualColumns[] = (string) ($row['COLUMN_NAME'] ?? '');
        if ((int) ($row['NON_UNIQUE'] ?? 1) !== ($unique ? 0 : 1)) {
            throw new RuntimeException('ارتقای چندزبانه متوقف شد؛ تعریف ایندکس موجود با یکتایی مورد انتظار مطابقت ندارد: ' . $index);
        }
    }
    if ($actualColumns !== array_values($columns)) {
        throw new RuntimeException('ارتقای چندزبانه متوقف شد؛ ستون‌های ایندکس موجود با ساختار مورد انتظار مطابقت ندارند: ' . $index);
    }
    return true;
}

/** Reject legacy locale prefixes that would collide with the unique URL-prefix index. */
function cms_multilingual_assert_unique_url_prefixes(PDO $pdo): void
{
    $rows = $pdo->query(
        "SELECT url_prefix, COUNT(*) AS duplicate_count
         FROM mod_multilingual_languages
         GROUP BY url_prefix
         HAVING COUNT(*) > 1
         ORDER BY url_prefix
         LIMIT 10"
    )->fetchAll(PDO::FETCH_ASSOC);
    if ($rows !== []) {
        $prefixes = array_map(
            static fn (array $row): string => (string) ($row['url_prefix'] ?? '') . ' (' . (int) ($row['duplicate_count'] ?? 0) . ')',
            $rows
        );
        throw new RuntimeException('ارتقای چندزبانه متوقف شد؛ پیشوندهای URL تکراری هستند: ' . implode(', ', $prefixes));
    }
}

/** Reject duplicate source-category mappings before adding their unique index. */
function cms_multilingual_assert_unique_source_categories(PDO $pdo): void
{
    $rows = $pdo->query(
        "SELECT locale, source_category_id, COUNT(*) AS duplicate_count
         FROM mod_multilingual_categories
         WHERE source_category_id IS NOT NULL
         GROUP BY locale, source_category_id
         HAVING COUNT(*) > 1
         ORDER BY locale, source_category_id
         LIMIT 10"
    )->fetchAll(PDO::FETCH_ASSOC);
    if ($rows !== []) {
        throw new RuntimeException('ارتقای چندزبانه متوقف شد؛ نگاشت دسته‌بندی مبدأ برای یک زبان تکراری است.');
    }
}

/** Reject orphaned source-category references before creating the foreign key. */
function cms_multilingual_assert_source_category_references(PDO $pdo): void
{
    $orphans = (int) $pdo->query(
        'SELECT COUNT(*)
         FROM mod_multilingual_categories translated
         LEFT JOIN content_categories source ON source.id = translated.source_category_id
         WHERE translated.source_category_id IS NOT NULL AND source.id IS NULL'
    )->fetchColumn();
    if ($orphans > 0) {
        throw new RuntimeException('ارتقای چندزبانه متوقف شد؛ برخی دسته‌بندی‌های ترجمه‌شده به دسته‌بندی مبدأ ناموجود اشاره می‌کنند.');
    }
}

/** Create the private index for generated Persian source-page outputs on install and upgrade. */
function cms_multilingual_ensure_source_outputs_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS mod_multilingual_source_outputs (
            output_key VARCHAR(190) NOT NULL,
            source_content_id CHAR(26) NULL,
            content_type VARCHAR(16) NULL,
            source_hash CHAR(64) NOT NULL,
            html_path VARCHAR(255) NOT NULL,
            html_hash CHAR(64) NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (output_key),
            KEY mod_multilingual_source_outputs_content_index (source_content_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $column = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'mod_multilingual_source_outputs'
           AND COLUMN_NAME = 'content_type'"
    );
    if ((int) $column->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE mod_multilingual_source_outputs ADD COLUMN content_type VARCHAR(16) NULL AFTER source_content_id');
        $pdo->exec(
            "UPDATE mod_multilingual_source_outputs o
             INNER JOIN content_items c ON c.public_id = o.source_content_id
             SET o.content_type = c.content_type
             WHERE o.output_key LIKE 'entry:%' AND o.content_type IS NULL"
        );
    }
}

/** Track public HTML artifacts already committed to the private GitHub site repository. */
function cms_multilingual_ensure_github_artifacts_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS mod_multilingual_github_artifacts (
            html_path VARCHAR(255) NOT NULL,
            html_hash CHAR(64) NOT NULL,
            github_sha CHAR(40) NOT NULL,
            synced_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (html_path),
            KEY mod_multilingual_github_artifacts_synced_index (synced_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/**
 * Push generated page/article HTML from the CLI worker to GitHub after build
 * transactions have committed. A matching local hash is never pushed again,
 * so direct assistant edits to the target HTML are not overwritten on later runs.
 */
function cms_multilingual_has_leading_source_fingerprint_marker(string $html, string $fingerprint): bool
{
    if (preg_match('/\A[a-f0-9]{64}\z/D', $fingerprint) !== 1) return false;
    $withoutBom = preg_replace('/\A\xEF\xBB\xBF/', '', $html);
    if (!is_string($withoutBom)) return false;
    $marker = '<!-- akampack-source-fingerprint: ' . $fingerprint . ' -->';
    return str_starts_with($withoutBom, $marker);
}

function cms_multilingual_sync_published_html_to_github(PDO $pdo, int $limit = 100, string $direction = 'both'): array
{
    cms_multilingual_ensure_translation_notices_table($pdo);
    if ($limit < 1 || $limit > 500) throw new InvalidArgumentException('محدوده همگام‌سازی HTML معتبر نیست.');
    if (!in_array($direction, ['send', 'receive', 'both'], true)) {
        throw new InvalidArgumentException('جهت همگام‌سازی HTML معتبر نیست.');
    }
    cms_multilingual_ensure_github_artifacts_table($pdo);
    require_once dirname(__DIR__, 2) . '/app/github.php';
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $siteFolderName = basename($root);
    if (preg_match('/\\A[A-Za-z0-9_.-]+\\z/D', $siteFolderName) !== 1
        || in_array($siteFolderName, ['.', '..'], true)) {
        throw new RuntimeException('نام پوشه ریشه سایت برای مسیر GitHub معتبر نیست.');
    }
    $siteRemotePrefix = $siteFolderName . '/';
    $prefixLegacyArtifacts = $pdo->prepare(
        "UPDATE mod_multilingual_github_artifacts
         SET html_path = CONCAT(:prefix, html_path), github_sha = ''
         WHERE html_path LIKE 'published/%'"
    );
    $prefixLegacyArtifacts->execute(['prefix' => $siteRemotePrefix]);

    $rows = $pdo->query(
        "SELECT html_path, NULL AS pending_body_html_path, html_hash,
                1 AS is_source, 0 AS is_pending,
                NULL AS source_content_id, NULL AS current_source_hash,
                NULL AS translated_source_hash, NULL AS source_title, NULL AS source_slug, NULL AS source_excerpt,
                content_type
         FROM mod_multilingual_source_outputs
         WHERE html_path LIKE 'published/%/%/index.html'
            OR html_path LIKE 'published/%/article/%/index.html'
         UNION ALL
         SELECT entry.html_path, entry.pending_body_html_path, COALESCE(entry.html_hash, REPEAT('0', 64)) AS html_hash,
                0 AS is_source, IF(entry.status = 'draft' OR (entry.pending_body_html_path IS NOT NULL AND entry.pending_body_html_path <> ''), 1, 0) AS is_pending,
                entry.source_content_id, source.source_hash AS current_source_hash,
                entry.source_hash AS translated_source_hash,
                source.title AS source_title, source.slug AS source_slug, source.excerpt AS source_excerpt,
                entry.content_type AS content_type
         FROM mod_multilingual_entries entry
         INNER JOIN content_items source ON source.public_id = entry.source_content_id
             AND source.status = 'published'
         WHERE entry.status IN ('draft', 'published') AND entry.html_path IS NOT NULL
           AND (entry.html_path LIKE 'published/%/%/index.html'
             OR entry.html_path LIKE 'published/%/article/%/index.html')
         ORDER BY is_source DESC, html_path"
    )->fetchAll(PDO::FETCH_ASSOC);
    $active = [];
    $knownPaths = [];
    foreach ($rows as $row) {
        $path = (string) ($row['html_path'] ?? '');
        if (preg_match('/\\Apublished\\/([a-z]{2,3}(?:-[A-Za-z0-9]+)*)\\/(?:(page|article)\\/)?([\\p{L}\\p{M}\\p{N}\\x{200C}-]{1,190})\\/index\\.html\\z/uD', $path, $matches) !== 1) {
            continue;
        }
        $isSource = (int) ($row['is_source'] ?? 0) === 1;
        $pathType = ($matches[2] ?? '') === 'article' ? 'article'
            : (($matches[2] ?? '') === 'page' ? 'page' : '');
        $rowType = (string) ($row['content_type'] ?? '');
        $contentType = in_array($rowType, ['page', 'article'], true)
            ? $rowType : ($pathType !== '' ? $pathType : 'page');
        if ($pathType !== '' && $pathType !== $contentType) continue;
        $knownPaths[$siteRemotePrefix . $path] = true;
        $canonicalPath = cms_multilingual_content_html_path($matches[1], $contentType, $matches[3]);
        $knownPaths[$siteRemotePrefix . $canonicalPath] = true;
        $draftPath = cms_multilingual_content_translation_file_path($matches[1], $contentType, $matches[3]);
        $knownPaths[$siteRemotePrefix . $draftPath] = true;
        $hash = (string) ($row['html_hash'] ?? '');
        if (preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1) continue;
        $currentSourceHash = (string) ($row['current_source_hash'] ?? '');
        $sourceContentId = (string) ($row['source_content_id'] ?? '');
        $sourceFingerprint = '';
        if (!$isSource) {
            if (preg_match('/\A[a-f0-9]{64}\z/D', $currentSourceHash) !== 1
                || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $sourceContentId) !== 1) {
                continue;
            }
            $sourceFingerprint = hash(
                'sha256',
                $currentSourceHash . "\x1f" . (string) ($row['source_title'] ?? '') . "\x1f" . (string) ($row['source_slug'] ?? '') . "\x1f" . (string) ($row['source_excerpt'] ?? '')
            );
        }
        $active[$path] = [
            'hash' => $hash,
            'is_source' => $isSource,
            'is_pending' => (int) ($row['is_pending'] ?? 0) === 1,
            'source_content_id' => $sourceContentId,
            'current_source_hash' => $currentSourceHash,
            'translated_source_hash' => (string) ($row['translated_source_hash'] ?? ''),
            'source_title' => (string) ($row['source_title'] ?? ''),
            'source_slug' => (string) ($row['source_slug'] ?? ''),
            'source_excerpt' => (string) ($row['source_excerpt'] ?? ''),
            'pending_body_html_path' => (string) ($row['pending_body_html_path'] ?? ''),
            'source_fingerprint' => $sourceFingerprint,
            'locale' => $matches[1],
            'type' => $contentType,
            'slug' => $matches[3],
            'canonical_path' => $canonicalPath,
            'draft_path' => $draftPath,
        ];
    }

    $lookup = $pdo->prepare(
        'SELECT html_hash, github_sha FROM mod_multilingual_github_artifacts WHERE html_path = :path LIMIT 1'
    );
    $upsert = $pdo->prepare(
        'INSERT INTO mod_multilingual_github_artifacts (html_path, html_hash, github_sha)
         VALUES (:path, :hash, :sha)
         ON DUPLICATE KEY UPDATE html_hash = VALUES(html_hash), github_sha = VALUES(github_sha), synced_at = CURRENT_TIMESTAMP'
    );
    $updateTargetHash = $pdo->prepare(
        "UPDATE mod_multilingual_entries
         SET slug = :slug,
             html_path = :new_path,
             html_hash = :hash,
             pending_body_html_path = IF(:current_source = 1, NULL, pending_body_html_path),
             source_hash = IF(:current_source = 1, :source_hash, source_hash),
             source_meta_hash = IF(:current_source = 1, :source_meta_hash, source_meta_hash),
             equivalence_verified = IF(:current_source = 1, 1, equivalence_verified),
             verified_by = IF(:current_source = 1, NULL, verified_by),
             verified_at = IF(:current_source = 1, CURRENT_TIMESTAMP, verified_at),
             status = IF(:current_status = 1, 'published', status),
             title = CASE WHEN :title <> '' THEN :title ELSE title END,
             excerpt = IF(:current_source = 1, :excerpt, excerpt),
             published_at = IF(:current_published = 1, COALESCE(published_at, CURRENT_TIMESTAMP), published_at)
         WHERE html_path = :path AND status IN ('draft', 'published')"
    );
    $synced = [];
    $pulled = [];
    $unchanged = [];
    foreach ($active as $relativePath => $artifact) {
        $expectedHash = $artifact['hash'];
        $isSource = $artifact['is_source'];
        $remoteRelativePath = (!$isSource && !empty($artifact['is_pending']))
            ? (string) $artifact['draft_path'] : (string) $relativePath;
        $remotePath = $siteRemotePrefix . $remoteRelativePath;
        $remotePublishedPath = $siteRemotePrefix . (string) $relativePath;
        if (($direction === 'send' && !$isSource && empty($artifact['is_pending']))
            || ($direction === 'receive' && $isSource)) {
            continue;
        }
        $lookup->execute(['path' => $remotePath]);
        $stored = $lookup->fetch(PDO::FETCH_ASSOC);
        $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (is_link($file)
            || (file_exists(dirname($file)) && (is_link(dirname($file))
                || !cms_multilingual_path_within(realpath(dirname($file)) ?: '', $root)))) {
            throw new RuntimeException('مسیر HTML عمومی برای همگام‌سازی امن نیست: ' . $relativePath);
        }

        if (!$isSource) {
            // GitHub is authoritative for target HTML after an assistant edit.
            // Pull remote changes before any local legacy cache can be considered.
            try {
                $existing = cms_github_workspace_request('GET', $remotePath);
            } catch (CmsGitHubNotFoundException $missingDraft) {
                // A pending translation draft is created by the translator in the
                // exact path named in the notice. Its absence before that edit is normal.
                // Do not let this expected 404 abort the explicit Send action before
                // the consolidated locale order can be published.
                if (empty($artifact['is_pending']) || $remotePath === $remotePublishedPath) {
                    throw $missingDraft;
                }
                $existing = [];
            }
            $remoteSha = is_string($existing['sha'] ?? null) ? $existing['sha'] : '';
            if ($remoteSha !== '' && preg_match('/\A[a-f0-9]{40}\z/iD', $remoteSha) === 1) {
                $remoteHtml = is_string($existing['content'] ?? null)
                    ? base64_decode((string) $existing['content'], true) : false;
                if (!is_string($remoteHtml) || $remoteHtml === '' || strlen($remoteHtml) > 33554432
                    || preg_match('//u', $remoteHtml) !== 1
                    || stripos($remoteHtml, '<!doctype html') === false
                    || stripos($remoteHtml, '<html') === false
                    || stripos($remoteHtml, '</html>') === false
                    || stripos($remoteHtml, '<?php') !== false
                    || preg_match('~<[^>]+\son[a-z][a-z0-9_-]*\s*=|(?:href|src)\s*=\s*["\']\s*javascript:~i', $remoteHtml) === 1) {
                    throw new RuntimeException('HTML مقصد دریافت‌شده از GitHub معتبر یا امن نیست: ' . $relativePath);
                }
                $remoteHash = hash('sha256', $remoteHtml);
                $translationMatchesCurrentSource = $artifact['source_fingerprint'] !== ''
                    && cms_multilingual_has_leading_source_fingerprint_marker($remoteHtml, (string) $artifact['source_fingerprint']);
                if (!$translationMatchesCurrentSource) {
                    // GitHub may contain an older translation revision. Keep it as-is
                    // and leave the notice open until the assistant updates the marker.
                    $unchanged[] = $relativePath;
                    continue;
                }
                if (!empty($artifact['is_pending']) && $direction === 'send') {
                    // The initial source-language draft is already on GitHub. Do not
                    // treat it as a completed translation or overwrite assistant work.
                    $unchanged[] = $relativePath;
                    continue;
                }
                cms_multilingual_assert_target_html_localized($remoteHtml, $artifact['locale']);
                $sourceRelative = cms_multilingual_content_html_path('fa', $artifact['type'], (string) ($artifact['source_slug'] ?? ''));
                if (preg_match('/\\Apublished\\/fa\\/(?:article\\/)?[\\p{L}\\p{M}\\p{N}\\x{200C}-]+\\/index\\.html\\z/uD', $sourceRelative) !== 1) {
                    throw new RuntimeException('مسیر HTML فارسی مبدأ برای اعتبارسنجی ترجمه معتبر نیست.');
                }
                $sourceFile = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourceRelative);
                if (is_link($sourceFile) || !is_file($sourceFile)
                    || !cms_multilingual_path_within(realpath($sourceFile) ?: '', $root)) {
                    throw new RuntimeException('HTML فارسی مبدأ برای مقایسه ترجمه موجود نیست: ' . $sourceRelative);
                }
                $sourceHtml = file_get_contents($sourceFile);
                if (!is_string($sourceHtml) || $sourceHtml === '') {
                    throw new RuntimeException('خواندن HTML فارسی مبدأ برای مقایسه ترجمه ناموفق بود.');
                }
                $sourceHtml = cms_multilingual_set_translation_excerpt_source(
                    $sourceHtml,
                    $sourceHtml,
                    (string) ($artifact['source_excerpt'] ?? '')
                );
                cms_multilingual_assert_html_root_attributes_preserved($sourceHtml, $remoteHtml, $artifact['locale']);
                cms_multilingual_assert_html_translation_structure($sourceHtml, $remoteHtml, $artifact['locale']);
                if (in_array($artifact['type'], ['page', 'article'], true)) {
                    // Capture only after the current-source marker, localization and
                    // whole-document structure checks have all succeeded. Legacy
                    // content without IDs remains on the existing manual-HTML path.
                    cms_multilingual_section_memory_capture_validated_page(
                        $pdo,
                        (string) $artifact['source_content_id'],
                        (string) $artifact['locale'],
                        $sourceHtml,
                        $remoteHtml
                    );
                }
                $translatedSlug = cms_multilingual_extract_translated_slug($remoteHtml, (string) $artifact['locale']);
                if ($translatedSlug === null) {
                    if (!empty($artifact['is_pending'])) {
                        throw new RuntimeException('HTML ترجمه‌شده باید نشانگر نامک ترجمه‌شده داشته باشد: ' . $relativePath);
                    }
                    $translatedSlug = (string) $artifact['slug'];
                }
                $slugCollision = $pdo->prepare(
                    'SELECT source_content_id FROM mod_multilingual_entries
                     WHERE locale = :locale AND slug = :slug AND source_content_id <> :source_id LIMIT 1'
                );
                $slugCollision->execute([
                    'locale' => (string) $artifact['locale'],
                    'slug' => $translatedSlug,
                    'source_id' => (string) $artifact['source_content_id'],
                ]);
                if ($slugCollision->fetchColumn() !== false) {
                    throw new RuntimeException('نامک ترجمه‌شده برای محتوای دیگری در همین زبان استفاده شده است: ' . $translatedSlug);
                }
                $publishedRelativePath = cms_multilingual_content_html_path(
                    (string) $artifact['locale'],
                    (string) $artifact['type'],
                    $translatedSlug
                );
                if ((string) $artifact['type'] === 'page'
                    && preg_match(
                        '~\\Apublished/' . preg_quote((string) $artifact['locale'], '~')
                            . '/page/[\\p{L}\\p{M}\\p{N}\\x{200C}-]+/index\\.html\\z~uD',
                        $relativePath
                    ) === 1) {
                    // Preserve a legacy page directory layout while changing only
                    // the translated slug inside that established route family.
                    $publishedRelativePath = 'published/' . (string) $artifact['locale']
                        . '/page/' . $translatedSlug . '/index.html';
                }
                $publishedFile = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $publishedRelativePath);
                $publishedRemotePath = $siteRemotePrefix . $publishedRelativePath;
                if (is_link($publishedFile)
                    || (file_exists($publishedFile) && !is_file($publishedFile))) {
                    throw new RuntimeException('مسیر نامک ترجمه‌شده با فایل یا پیوند نامعتبر برخورد دارد: ' . $publishedRelativePath);
                }
                if ($publishedRelativePath !== $relativePath && is_file($publishedFile)) {
                    if (!cms_multilingual_path_within(realpath($publishedFile) ?: '', $root)) {
                        throw new RuntimeException('فایل مقصد نامک ترجمه‌شده خارج از ریشه سایت است.');
                    }
                    $existingPublishedHtml = file_get_contents($publishedFile);
                    $existingPublishedIdentity = is_string($existingPublishedHtml)
                        ? cms_multilingual_html_source_identity($existingPublishedHtml) : null;
                    if (!is_string($existingPublishedHtml)
                        || ($existingPublishedIdentity !== (string) $artifact['source_content_id']
                            && !hash_equals(hash('sha256', $existingPublishedHtml), $remoteHash))) {
                        throw new RuntimeException('فایل موجود در مسیر نامک ترجمه‌شده متعلق به محتوای دیگری است؛ انتشار متوقف شد.');
                    }
                }
                $slugChanged = $translatedSlug !== (string) $artifact['slug'];
                $localHash = is_file($file) ? (string) @hash_file('sha256', $file) : '';
                $storedSha = is_array($stored) ? (string) ($stored['github_sha'] ?? '') : '';
                $storedHash = is_array($stored) ? (string) ($stored['html_hash'] ?? '') : '';
                $sourceRevisionNeedsPromotion = $translationMatchesCurrentSource
                    && !hash_equals((string) $artifact['current_source_hash'], (string) $artifact['translated_source_hash']);
                if (!is_file($file) || !hash_equals($remoteHash, $localHash)
                    || !hash_equals($remoteSha, $storedSha) || !hash_equals($remoteHash, $storedHash)
                    || $sourceRevisionNeedsPromotion || !empty($artifact['is_pending']) || $slugChanged) {
                    $publishedSegments = explode('/', $publishedRelativePath);
                    if (array_pop($publishedSegments) !== 'index.html'
                        || count($publishedSegments) < 3
                        || $publishedSegments[0] !== 'published'
                        || $publishedSegments[1] !== (string) $artifact['locale']) {
                        throw new RuntimeException('مسیر محلی HTML مقصد برای انتشار ترجمه معتبر نیست: ' . $relativePath);
                    }
                    // Publish to GitHub before changing local HTML or the entry row.
                    // If the remote write fails, the source entry remains pending and the
                    // next sync can retry from the exact same validated remote draft.
                    $publishedSha = $remoteSha;
                    if ($remotePath !== $publishedRemotePath) {
                        $needsPublishedPut = true;
                        try {
                            $publishedExisting = cms_github_workspace_request('GET', $publishedRemotePath);
                        } catch (CmsGitHubNotFoundException $missingPublishedPath) {
                            $publishedExisting = [];
                        }
                        $publishedExistingSha = is_string($publishedExisting['sha'] ?? null)
                            ? (string) $publishedExisting['sha'] : '';
                        $publishedExistingHtml = is_string($publishedExisting['content'] ?? null)
                            ? base64_decode((string) $publishedExisting['content'], true) : false;
                        if ($publishedExisting !== []) {
                            if (!is_string($publishedExistingHtml) || $publishedExistingHtml === ''
                                || preg_match('/\\A[a-f0-9]{40}\\z/iD', $publishedExistingSha) !== 1) {
                                throw new RuntimeException('فایل HTML موجود در مسیر انتشار GitHub معتبر نیست: ' . $publishedRelativePath);
                            }
                            $publishedExistingIdentity = cms_multilingual_html_source_identity($publishedExistingHtml);
                            if ($publishedExistingIdentity !== (string) $artifact['source_content_id']
                                && !hash_equals(hash('sha256', $publishedExistingHtml), $remoteHash)) {
                                throw new RuntimeException('مسیر انتشار GitHub متعلق به محتوای دیگری است؛ از بازنویسی آن جلوگیری شد: ' . $publishedRelativePath);
                            }
                            if (hash_equals(hash('sha256', $publishedExistingHtml), $remoteHash)) {
                                $publishedSha = $publishedExistingSha;
                                $needsPublishedPut = false;
                            }
                        }
                        if ($needsPublishedPut) {
                            $publishedPayload = [
                                'message' => 'Publish reviewed locale HTML ' . $publishedRelativePath,
                                'content' => base64_encode($remoteHtml),
                            ];
                            if (preg_match('/\\A[a-f0-9]{40}\\z/iD', $publishedExistingSha) === 1) {
                                $publishedPayload['sha'] = $publishedExistingSha;
                            }
                            $publishedWritten = cms_github_workspace_request('PUT', $publishedRemotePath, $publishedPayload);
                            $publishedSha = $publishedWritten['content']['sha'] ?? null;
                            if (($publishedWritten['content']['path'] ?? null) !== $publishedRemotePath
                                || !is_string($publishedSha)
                                || preg_match('/\\A[a-f0-9]{40}\\z/iD', $publishedSha) !== 1) {
                                throw new RuntimeException('ثبت HTML ترجمه‌شده در مسیر انتشار GitHub تأیید نشد: ' . $publishedRelativePath);
                            }
                        }
                    }

                    // Only after GitHub confirms the canonical HTML may local publication proceed.
                    // A failure below is retryable because the remote artifact is now authoritative.
                    // Publish to the translated locale slug while preserving the
                    // stable source identity and the exact HTML structure.
                    $directory = cms_multilingual_ensure_directory($root, $publishedSegments);
                    cms_multilingual_write_html($directory, 'index.html', $remoteHtml);
                    $aliasDirectorySegments = ['published', (string) $artifact['locale']];
                    if ($artifact['type'] === 'article') $aliasDirectorySegments[] = 'article';
                    $aliasDirectory = cms_multilingual_ensure_directory($root, $aliasDirectorySegments);
                    cms_multilingual_write_html($aliasDirectory, $translatedSlug . '.html', $remoteHtml);
                    $translatedTitle = '';
                    if (preg_match('~<h1\\b[^>]*>(.*?)</h1\\s*>~is', $remoteHtml, $titleMatch) === 1) {
                        $translatedTitle = trim(html_entity_decode(
                            strip_tags((string) $titleMatch[1]),
                            ENT_QUOTES | ENT_HTML5,
                            'UTF-8'
                        ));
                    }
                    if (!empty($artifact['is_pending']) && $translationMatchesCurrentSource && $translatedTitle === '') {
                        throw new RuntimeException('HTML ترجمه‌شده باید عنوان اصلی h1 داشته باشد: ' . $relativePath);
                    }
                    $isCurrent = $translationMatchesCurrentSource ? 1 : 0;
                    $translatedExcerpt = cms_multilingual_extract_translation_excerpt($remoteHtml);
                    if ($slugChanged) {
                        $redirectEntry = [
                            'source_content_id' => (string) $artifact['source_content_id'],
                            'locale' => (string) $artifact['locale'],
                            'content_type' => (string) $artifact['type'],
                            'slug' => (string) $artifact['slug'],
                        ];
                        cms_multilingual_record_equivalent_slug_aliases(
                            $pdo,
                            $root,
                            $redirectEntry,
                            $translatedSlug
                        );
                        // Refresh local routes before any subsequent GitHub request can fail.
                        cms_multilingual_build_homepage_map($pdo);
                        $redirectRelativePath = 'published/' . (string) $artifact['locale'] . '/_redirects.html';
                        $redirectFile = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $redirectRelativePath);
                        if (is_link($redirectFile) || !is_file($redirectFile)
                            || !cms_multilingual_path_within(realpath($redirectFile) ?: '', $root)) {
                            throw new RuntimeException('فایل تغییر مسیر نامک ترجمه‌شده ساخته یا تأیید نشد.');
                        }
                    }
                    $updateTargetHash->execute([
                        'slug' => $translatedSlug,
                        'new_path' => $publishedRelativePath,
                        'hash' => $remoteHash,
                        'source_hash' => $artifact['current_source_hash'],
                        'source_meta_hash' => hash('sha256', (string) ($artifact['source_title'] ?? '') . "\x1f" . (string) ($artifact['source_slug'] ?? '') . "\x1f" . (string) ($artifact['source_excerpt'] ?? '')),
                        'current_source' => $isCurrent,
                        'current_status' => $isCurrent,
                        'current_published' => $isCurrent,
                        'title' => $translatedTitle,
                        'excerpt' => $translatedExcerpt,
                        'path' => $relativePath,
                    ]);
                    if ($slugChanged) {
                        // Rebuild once more after the entry row adopts the translated slug.
                        cms_multilingual_build_homepage_map($pdo);
                    }
                    $upsert->execute(['path' => $remotePath, 'hash' => $remoteHash, 'sha' => $remoteSha]);
                    if ($remotePath !== $publishedRemotePath) {
                        if ($slugChanged) {
                            // Keep the old canonical artifact until the retryable
                            // locale redirect map has been synchronized.
                            $pdo->prepare('DELETE FROM mod_multilingual_github_artifacts WHERE html_path = :path')
                                ->execute(['path' => $siteRemotePrefix . $relativePath]);
                        }
                        $upsert->execute(['path' => $publishedRemotePath, 'hash' => $remoteHash, 'sha' => $publishedSha]);
                    }
                    if ($isCurrent && (string) ($artifact['pending_body_html_path'] ?? '') !== '') {
                        try {
                            $privateRoot = defined('CMS_PRIVATE_PATH') && is_string(CMS_PRIVATE_PATH)
                                && !is_link(CMS_PRIVATE_PATH) ? realpath(CMS_PRIVATE_PATH) : false;
                            $privatePathPattern = '/\\A(?:modules\\/multilingual\\/)?translations\\/'
                                . preg_quote((string) $artifact['locale'], '/') . '\\/(?:page|article)\\/[A-Za-z0-9_-]+\\.html\\z/D';
                            if ($privateRoot !== false) {
                                cms_multilingual_purge_generated_file(
                                    $privateRoot,
                                    (string) $artifact['pending_body_html_path'],
                                    $privatePathPattern
                                );
                            }
                        } catch (Throwable $draftCleanupError) {
                            error_log('Approved translation draft cleanup deferred: ' . $draftCleanupError->getMessage());
                        }
                    }
                    $pulled[] = $remotePath;
                } else {
                    $unchanged[] = $relativePath;
                }
                // Close only the notice for this exact source revision. If a newer
                // source edit created a replacement notice, its fingerprint differs.
                if (defined('CMS_SITE_ID') && is_string(CMS_SITE_ID)
                    && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', CMS_SITE_ID) === 1
                    && preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', (string) $artifact['source_content_id']) === 1) {
                    $noticePath = 'sites/' . CMS_SITE_ID . '/translation-notices/' . $artifact['locale'] . '/' . $artifact['source_content_id'] . '-' . $artifact['source_fingerprint'] . '.txt';
                    $notice = cms_github_workspace_request('GET', $noticePath);
                    $noticeContent = is_string($notice['content'] ?? null)
                        ? base64_decode((string) $notice['content'], true) : false;
                    $noticeSha = is_string($notice['sha'] ?? null) ? $notice['sha'] : '';
                    if (is_string($noticeContent)
                        && str_contains($noticeContent, 'اثر انگشت نسخه محتوای فارسی (بدون وابستگی به سئو): ' . $artifact['source_fingerprint'])
                        && preg_match('/\A[a-f0-9]{40}\z/iD', $noticeSha) === 1) {
                        cms_github_workspace_request('DELETE', $noticePath, [
                            'message' => 'Close verified translation notice ' . $artifact['locale'] . ' ' . $artifact['source_content_id'],
                            'sha' => $noticeSha,
                                ]);
                        $closeLocalNotice = $pdo->prepare(
                            "UPDATE mod_multilingual_translation_notices
                             SET status = 'closed', github_sha = NULL, sent_at = COALESCE(sent_at, CURRENT_TIMESTAMP)
                             WHERE notice_path = :notice_path AND source_fingerprint = :source_fingerprint"
                        );
                        $closeLocalNotice->execute([
                            'notice_path' => $noticePath,
                            'source_fingerprint' => $artifact['source_fingerprint'],
                        ]);
                    }
                }
                continue;
            }
            if (empty($artifact['is_pending']) && is_array($stored)
                && preg_match('/\A[a-f0-9]{40}\z/iD', (string) ($stored['github_sha'] ?? '')) === 1) {
                // A missing remote target is not recreated from an old local translation cache.
                $unchanged[] = $relativePath;
                continue;
            }
        }

        if (!$isSource && !empty($artifact['is_pending'])) {
            if ($direction === 'receive') {
                $unchanged[] = $relativePath;
                continue;
            }
            $locale = (string) $artifact['locale'];
            $contentType = (string) $artifact['type'];
            $sourceId = (string) $artifact['source_content_id'];
            $privateRelative = (string) ($artifact['pending_body_html_path'] ?? '');
            $privatePattern = '/\\Amodules\\/multilingual\\/translations\\/'
                . preg_quote($locale, '/') . '\\/' . preg_quote($contentType, '/') . '\\/[A-Za-z0-9_-]{26}\\.html\\z/D';
            if (!defined('CMS_PRIVATE_PATH') || !is_string(CMS_PRIVATE_PATH)
                || is_link(CMS_PRIVATE_PATH) || !is_dir(CMS_PRIVATE_PATH)
                || preg_match($privatePattern, $privateRelative) !== 1) {
                throw new RuntimeException('مسیر پیش‌نویس خصوصی برای ارسال HTML مقصد معتبر نیست: ' . $relativePath);
            }
            $privateRoot = realpath(CMS_PRIVATE_PATH);
            if ($privateRoot === false) throw new RuntimeException('فضای خصوصی پیش‌نویس ترجمه در دسترس نیست.');
            $draftFile = $privateRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $privateRelative);
            if (is_link($draftFile) || !is_file($draftFile)
                || !cms_multilingual_path_within(realpath($draftFile) ?: '', $privateRoot)) {
                throw new RuntimeException('فایل HTML پیش‌نویس ترجمه پیدا نشد یا مسیر آن امن نیست: ' . $relativePath);
            }
            $draftHtml = file_get_contents($draftFile);
            if (!is_string($draftHtml) || $draftHtml === '' || strlen($draftHtml) > 33554432
                || preg_match('//u', $draftHtml) !== 1
                || !cms_multilingual_has_leading_source_fingerprint_marker($draftHtml, (string) $artifact['source_fingerprint'])
                || stripos($draftHtml, '<!doctype html') === false
                || stripos($draftHtml, '</html>') === false) {
                throw new RuntimeException('محتوای HTML پیش‌نویس یا نشانگر نسخه مبدأ معتبر نیست: ' . $relativePath);
            }
            $sourceRelative = cms_multilingual_content_html_path(
                'fa',
                $contentType,
                (string) ($artifact['source_slug'] ?? '')
            );
            $sourceFile = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourceRelative);
            if (is_link($sourceFile) || !is_file($sourceFile)
                || !cms_multilingual_path_within(realpath($sourceFile) ?: '', $root)) {
                throw new RuntimeException('HTML فارسی مبدأ برای ارسال پیش‌نویس موجود نیست: ' . $sourceRelative);
            }
            $sourceHtml = file_get_contents($sourceFile);
            if (!is_string($sourceHtml) || $sourceHtml === '') {
                throw new RuntimeException('خواندن HTML فارسی برای اعتبارسنجی پیش‌نویس ناموفق بود.');
            }
            cms_multilingual_assert_html_root_attributes_preserved($sourceHtml, $draftHtml, $locale);
            cms_multilingual_assert_html_translation_structure($sourceHtml, $draftHtml, $locale);
            if (count($synced) >= $limit) break;
            try {
                $existingDraft = cms_github_workspace_request('GET', $remotePath);
            } catch (CmsGitHubNotFoundException $missingDraftOnCreate) {
                $existingDraft = [];
            }
            if (is_string($existingDraft['sha'] ?? null)
                && preg_match('/\\A[a-f0-9]{40}\\z/iD', $existingDraft['sha']) === 1) {
                // A concurrent sender or assistant already created the target. Never
                // replace a remote draft with a local fallback copy.
                $unchanged[] = $relativePath;
                continue;
            }
            $writtenDraft = cms_github_workspace_request('PUT', $remotePath, [
                'message' => 'Create source-derived translation HTML draft ' . $locale . ' ' . $sourceId,
                'content' => base64_encode($draftHtml),
            ]);
            $draftSha = $writtenDraft['content']['sha'] ?? null;
            if (($writtenDraft['content']['path'] ?? null) !== $remotePath
                || !is_string($draftSha) || preg_match('/\\A[a-f0-9]{40}\\z/iD', $draftSha) !== 1) {
                throw new RuntimeException('ثبت HTML پایه ترجمه در GitHub تأیید نشد: ' . $relativePath);
            }
            $draftHash = hash('sha256', $draftHtml);
            $upsert->execute(['path' => $remotePath, 'hash' => $draftHash, 'sha' => $draftSha]);
            $synced[] = $remotePath;
            continue;
        }

        $sourceAliasStored = null;
        if ($isSource && (string) $artifact['draft_path'] !== $relativePath) {
            $lookup->execute(['path' => $siteRemotePrefix . (string) $artifact['draft_path']]);
            $sourceAliasStored = $lookup->fetch(PDO::FETCH_ASSOC);
        }
        $sourceAliasReady = $isSource
            && is_array($sourceAliasStored)
            && hash_equals($expectedHash, (string) ($sourceAliasStored['html_hash'] ?? ''))
            && preg_match('/\\A[a-f0-9]{40}\\z/iD', (string) ($sourceAliasStored['github_sha'] ?? '')) === 1;
        if ($isSource && is_array($stored)
            && hash_equals((string) $stored['html_hash'], $expectedHash)
            && preg_match('/\\A[a-f0-9]{40}\\z/iD', (string) $stored['github_sha']) === 1
            && is_file($file) && !is_link($file)
            && hash_equals($expectedHash, (string) @hash_file('sha256', $file))
            && $sourceAliasReady) {
            $unchanged[] = $relativePath;
            continue;
        }
        if (count($synced) >= $limit) break;
        if (!is_file($file) || is_link($file)
            || !cms_multilingual_path_within(realpath($file) ?: '', $root)) {
            throw new RuntimeException('فایل HTML عمومی برای همگام‌سازی امن یا موجود نیست: ' . $relativePath);
        }
        $html = file_get_contents($file);
        if (!is_string($html) || !hash_equals($expectedHash, hash('sha256', $html))) {
            throw new RuntimeException('هش فایل HTML عمومی با خروجی ثبت‌شده مطابقت ندارد: ' . $relativePath);
        }
        $existing = cms_github_workspace_request('GET', $remotePublishedPath);
        $payload = [
            'message' => 'Sync generated public HTML ' . $relativePath,
            'content' => base64_encode($html),
        ];
        if (is_string($existing['sha'] ?? null)
            && preg_match('/\A[a-f0-9]{40}\z/iD', $existing['sha']) === 1) {
            $payload['sha'] = $existing['sha'];
        }
        $written = cms_github_workspace_request('PUT', $remotePublishedPath, $payload);
        $githubSha = $written['content']['sha'] ?? null;
        if (($written['content']['path'] ?? null) !== $remotePublishedPath
            || !is_string($githubSha) || preg_match('/\A[a-f0-9]{40}\z/iD', $githubSha) !== 1) {
            throw new RuntimeException('ثبت فایل HTML عمومی در GitHub تأیید نشد: ' . $relativePath);
        }
        $upsert->execute(['path' => $remotePublishedPath, 'hash' => $expectedHash, 'sha' => $githubSha]);
        $synced[] = $relativePath;
        if ($isSource && (string) $artifact['draft_path'] !== $relativePath) {
            $aliasPath = $siteRemotePrefix . (string) $artifact['draft_path'];
            $aliasExisting = cms_github_workspace_request('GET', $aliasPath);
            $aliasPayload = [
                'message' => 'Sync same-name Persian translation source HTML ' . $aliasPath,
                'content' => base64_encode($html),
            ];
            if (is_string($aliasExisting['sha'] ?? null)
                && preg_match('/\\A[a-f0-9]{40}\\z/iD', $aliasExisting['sha']) === 1) {
                $aliasPayload['sha'] = $aliasExisting['sha'];
            }
            $aliasWritten = cms_github_workspace_request('PUT', $aliasPath, $aliasPayload);
            $aliasSha = $aliasWritten['content']['sha'] ?? null;
            if (($aliasWritten['content']['path'] ?? null) !== $aliasPath
                || !is_string($aliasSha) || preg_match('/\\A[a-f0-9]{40}\\z/iD', $aliasSha) !== 1) {
                throw new RuntimeException('ثبت فایل هم‌نام HTML فارسی در GitHub تأیید نشد: ' . $aliasPath);
            }
            $upsert->execute(['path' => $aliasPath, 'hash' => $expectedHash, 'sha' => $aliasSha]);
            $synced[] = $aliasPath;
        }
    }

    $deleted = [];
    if ($direction !== 'receive') {
        $trackedRows = $pdo->query('SELECT html_path FROM mod_multilingual_github_artifacts ORDER BY html_path')
            ->fetchAll(PDO::FETCH_COLUMN);
        foreach ($trackedRows as $trackedPath) {
            $trackedPath = (string) $trackedPath;
            if (isset($knownPaths[$trackedPath])) continue;
            if (count($deleted) >= $limit) break;
            $existing = cms_github_workspace_request('GET', $trackedPath);
            if (is_string($existing['sha'] ?? null)
                && preg_match('/\A[a-f0-9]{40}\z/iD', $existing['sha']) === 1) {
                cms_github_workspace_request('DELETE', $trackedPath, [
                    'message' => 'Remove unpublished public HTML ' . $trackedPath,
                    'sha' => $existing['sha'],
                ]);
            }
            $pdo->prepare('DELETE FROM mod_multilingual_github_artifacts WHERE html_path = :path')
                ->execute(['path' => $trackedPath]);
            $deleted[] = $trackedPath;
        }
    }
    if ($direction !== 'send') {
        // Receiving reviewed locale HTML may make previously missing published
        // destination files available; refresh page-to-page links after the pull.
        cms_multilingual_build_homepage_map($pdo);
    }
    $redirectSync = cms_multilingual_sync_locale_slug_redirects_to_github($pdo, $limit);
    return [
        'direction' => $direction,
        'synced' => $synced,
        'pulled' => $pulled,
        'unchanged' => $unchanged,
        'deleted' => $deleted,
        'slug_redirects' => $redirectSync,
    ];
}

function cms_multilingual_normalize_base_path(string $basePath, ?string $applicationRoot = null, ?string $documentRoot = null): string
{
    $basePath = trim(str_replace('\\', '/', $basePath));
    $isWindowsFilesystemPath = preg_match('/\\A[A-Za-z]:\\//', $basePath) === 1;
    if ($isWindowsFilesystemPath || str_starts_with($basePath, '//')) {
        $applicationRoot ??= realpath(dirname(__DIR__, 2)) ?: '';
        $documentRoot ??= isset($_SERVER['DOCUMENT_ROOT']) ? (realpath((string) $_SERVER['DOCUMENT_ROOT']) ?: '') : '';
        if ($applicationRoot === '' || $documentRoot === '') return '';
        $applicationPath = rtrim(str_replace('\\', '/', $applicationRoot), '/');
        $documentPath = rtrim(str_replace('\\', '/', $documentRoot), '/');
        $compareApplication = $isWindowsFilesystemPath ? strtolower($applicationPath) : $applicationPath;
        $compareDocument = $isWindowsFilesystemPath ? strtolower($documentPath) : $documentPath;
        if ($compareApplication === $compareDocument) return '';
        if (!str_starts_with($compareApplication, $compareDocument . '/')) return '';
        $basePath = substr($applicationPath, strlen($documentPath));
    }
    $basePath = '/' . trim(str_replace('\\', '/', $basePath), '/');
    if ($basePath === '/') return '';
    if (preg_match('#\\A/(?:[A-Za-z0-9._~-]+/)*[A-Za-z0-9._~-]+\\z#D', $basePath) !== 1
        || preg_match('~(?:^|/)\\.{1,2}(?:/|$)~', $basePath) === 1) return '';
    return $basePath;
}

function cms_multilingual_base_path(): string
{
    return cms_multilingual_normalize_base_path(defined('CMS_BASE_PATH') ? (string) CMS_BASE_PATH : '');
}

/** Detect Windows filesystem paths accidentally persisted as public HTML URLs. */
function cms_multilingual_html_has_filesystem_urls(string $html): bool
{
    return preg_match('~(?:href|src|action)\\s*=\\s*(["\\x27])[A-Za-z]:[\\\\/]~i', $html) === 1;
}

require_once dirname(__DIR__, 2) . '/app/content_json.php';
require_once dirname(__DIR__, 2) . '/app/content_renderer.php';
require_once dirname(__DIR__, 2) . '/app/settings_repository.php';
require_once dirname(__DIR__, 2) . '/app/redirects.php';

/**
 * SEO metadata is rendered only as page metadata. It is not a prerequisite,
 * trigger, freshness input, or approval condition for direct HTML translation.
 */

/** Escape one JSON Pointer token according to RFC 6901. */
function cms_multilingual_pointer_token(string $token): string
{
    return str_replace(['~', '/'], ['~0', '~1'], $token);
}

/** Collect user-facing fields and translate page-builder HTML one visible text node at a time. */
/**
 * Tokenize sanitized HTML without changing its tags or attributes and expose only visible text nodes.
 * Script, style, code, preformatted and SVG content is intentionally excluded.
 */
function cms_multilingual_html_text_transform(string $html, ?callable $translator = null): array
{
    if (strlen($html) > 1_048_576 || preg_match('//u', $html) !== 1) {
        throw new InvalidArgumentException('HTML متن ترجمه معتبر یا در اندازه مجاز نیست.');
    }
    $parts = preg_split('~(<!--.*?-->|<[^>]*>)~s', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) throw new RuntimeException('تقسیم متن HTML برای ترجمه ناموفق بود.');
    $skipTags = ['script', 'style', 'code', 'pre', 'template'];
    $voidTags = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
    $skipStack = [];
    $contextStack = [];
    $nodes = [];
    $nodeIndex = 0;
    foreach ($parts as $partIndex => $part) {
        if ($part === '') continue;
        if ($part[0] === '<') {
            if (preg_match('~^<\s*(/?)\s*([a-z][a-z0-9:-]*)\b~i', $part, $tagMatch) === 1) {
                $tagName = strtolower($tagMatch[2]);
                $isClosingTag = $tagMatch[1] === '/';
                $isSelfClosingTag = preg_match('~/\s*>$~', $part) === 1;
                if ($isClosingTag) {
                    for ($stackIndex = count($contextStack) - 1; $stackIndex >= 0; $stackIndex--) {
                        if ($contextStack[$stackIndex]['tag'] === $tagName) {
                            array_splice($contextStack, $stackIndex);
                            break;
                        }
                    }
                    if (in_array($tagName, $skipTags, true)) {
                        for ($stackIndex = count($skipStack) - 1; $stackIndex >= 0; $stackIndex--) {
                            if ($skipStack[$stackIndex] === $tagName) {
                                array_splice($skipStack, $stackIndex, 1);
                                break;
                            }
                        }
                    }
                } else {
                    $className = '';
                    if (preg_match('/\bclass\s*=\s*(["\x27])(.*?)\1/is', $part, $classMatch) === 1) {
                        $className = trim((string) $classMatch[2]);
                    }
                    if (!$isSelfClosingTag && !in_array($tagName, $voidTags, true)) {
                        $contextStack[] = ['tag' => $tagName, 'class' => $className];
                    }
                    if (in_array($tagName, $skipTags, true) && !$isSelfClosingTag) {
                        $skipStack[] = $tagName;
                    }
                }
            }
            continue;
        }
        if ($skipStack !== []) continue;
        $decoded = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('/\A[\s\p{Z}]*/u', $decoded, $leadingMatch) !== 1
            || preg_match('/[\s\p{Z}]*\z/u', $decoded, $trailingMatch) !== 1) {
            throw new InvalidArgumentException('متن HTML شامل UTF-8 معتبر نیست.');
        }
        $leading = (string) ($leadingMatch[0] ?? '');
        $trailing = (string) ($trailingMatch[0] ?? '');
        $coreLength = strlen($decoded) - strlen($leading) - strlen($trailing);
        if ($coreLength < 1) continue;
        $source = substr($decoded, strlen($leading), $coreLength);
        if ($source === '' || preg_match('/\p{L}/u', $source) !== 1) continue;
        $context = '';
        for ($stackIndex = count($contextStack) - 1; $stackIndex >= 0; $stackIndex--) {
            $element = $contextStack[$stackIndex];
            $tag = (string) $element['tag'];
            $classes = (string) $element['class'];
            $classTokens = preg_split('/\s+/', strtolower($classes), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $isButton = in_array($tag, ['a', 'button'], true)
                || array_intersect($classTokens, ['button', 'btn', 'cta', 'primary-button', 'secondary-button']) !== [];
            $isHeading = preg_match('/\Ah[1-6]\z/', $tag) === 1
                || array_intersect($classTokens, ['heading', 'title', 'hero-title', 'section-title']) !== [];
            if ($isButton) {
                $context = 'role=button; tag=' . $tag . ($classes !== '' ? '; class=' . $classes : '');
                break;
            }
            if ($isHeading) {
                $context = 'role=heading; tag=' . $tag . ($classes !== '' ? '; class=' . $classes : '');
                break;
            }
            if (in_array($tag, ['p', 'li', 'label'], true)) {
                $context = 'role=' . ($tag === 'p' ? 'paragraph' : ($tag === 'li' ? 'list-item' : 'label'))
                    . '; tag=' . $tag . ($classes !== '' ? '; class=' . $classes : '');
                break;
            }
        }
        $nodes[] = ['index' => $nodeIndex, 'source' => $source, 'context' => $context];
        if ($translator !== null) {
            $translation = $translator($nodeIndex, $source);
            if (is_string($translation) && $translation !== '' && $translation !== $source) {
                $parts[$partIndex] = $leading
                    . htmlspecialchars($translation, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . $trailing;
            }
        }
        $nodeIndex++;
    }
    return ['html' => implode('', $parts), 'nodes' => $nodes];
}
/** Convert visible text nodes in one custom HTML field into stable translation segments. */
function cms_multilingual_html_attribute_transform(string $html, ?callable $translator = null): array
{
    if (strlen($html) > 1_048_576 || preg_match('//u', $html) !== 1) {
        throw new InvalidArgumentException('HTML ویژگی‌های قابل‌ترجمه معتبر یا در اندازه مجاز نیست.');
    }
    $parts = preg_split('~(<!--.*?-->|<[^>]*>)~s', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) throw new RuntimeException('تقسیم ویژگی‌های HTML برای ترجمه ناموفق بود.');
    $skipTags = ['script', 'style', 'code', 'pre', 'template'];
    $skipStack = [];
    $nodes = [];
    $nodeIndex = 0;
    foreach ($parts as $partIndex => $part) {
        if ($part === '' || $part[0] !== '<') continue;
        if (preg_match('~^<\\s*(/?)\\s*([a-z][a-z0-9:-]*)\\b~i', $part, $tagMatch) !== 1) continue;
        $tagName = strtolower($tagMatch[2]);
        $isSkipTag = in_array($tagName, $skipTags, true);
        $isClosingTag = $tagMatch[1] === '/';
        $isSelfClosingTag = preg_match('~/\\s*>$~', $part) === 1;
        if ($isSkipTag && $isClosingTag) {
            for ($stackIndex = count($skipStack) - 1; $stackIndex >= 0; $stackIndex--) {
                if ($skipStack[$stackIndex] === $tagName) {
                    array_splice($skipStack, $stackIndex, 1);
                    break;
                }
            }
            continue;
        }
        if ($skipStack !== []) {
            if ($isSkipTag && !$isClosingTag && !$isSelfClosingTag) $skipStack[] = $tagName;
            continue;
        }
        if ($isSkipTag) {
            if (!$isClosingTag && !$isSelfClosingTag) $skipStack[] = $tagName;
            continue;
        }
        $updated = preg_replace_callback(
            '/(?<![A-Za-z0-9_:-])(alt|title|aria-label|aria-description|aria-valuetext|aria-roledescription|aria-placeholder|aria-braillelabel|aria-brailleroledescription|placeholder|label|data-tooltip|data-tooltip-content|data-title|data-original-title|data-bs-title|data-bs-content|data-description|data-label|data-caption|data-placeholder|data-alt|data-message|data-text|data-content|data-translation-excerpt|value)(\\s*=\\s*)(["\\x27])(.*?)\\3/is',
            static function (array $match) use (&$nodes, &$nodeIndex, $translator, $tagName, $part): string {
                $attributeName = strtolower((string) $match[1]);
                if ($attributeName === 'value') {
                    if ($tagName !== 'input') return $match[0];
                    $inputType = 'text';
                    if (preg_match('/\\btype\\s*=\\s*(["\\x27])(.*?)\\1/i', $part, $typeMatch) === 1) {
                        $inputType = strtolower(trim((string) $typeMatch[2]));
                    }
                    if (!in_array($inputType, ['text', 'search', 'button', 'submit', 'reset'], true)) {
                        return $match[0];
                    }
                }
                $decoded = html_entity_decode((string) $match[4], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (trim($decoded) === '' || preg_match('/\\p{L}/u', $decoded) !== 1) return $match[0];
                if (preg_match('/\\A[\\s\\p{Z}]*/u', $decoded, $leadingMatch) !== 1
                    || preg_match('/[\\s\\p{Z}]*\\z/u', $decoded, $trailingMatch) !== 1) {
                    throw new InvalidArgumentException('ویژگی HTML شامل UTF-8 معتبر نیست.');
                }
                $leading = (string) ($leadingMatch[0] ?? '');
                $trailing = (string) ($trailingMatch[0] ?? '');
                $coreLength = strlen($decoded) - strlen($leading) - strlen($trailing);
                if ($coreLength < 1) return $match[0];
                $source = substr($decoded, strlen($leading), $coreLength);
                $index = $nodeIndex++;
                $nodes[] = ['index' => $index, 'attribute' => strtolower((string) $match[1]), 'source' => $source];
                if ($translator === null) return $match[0];
                $translation = $translator($index, $source, strtolower((string) $match[1]));
                if (!is_string($translation) || $translation === '' || $translation === $source) return $match[0];
                $encoded = $leading . htmlspecialchars($translation, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . $trailing;
                return $match[1] . $match[2] . $match[3] . $encoded . $match[3];
            },
            $part
        );
        if (!is_string($updated)) throw new RuntimeException('بازنویسی ویژگی‌های متنی HTML ناموفق بود.');
        $parts[$partIndex] = $updated;
        if ($isSkipTag && !$isClosingTag && !$isSelfClosingTag) $skipStack[] = $tagName;
    }
    return ['html' => implode('', $parts), 'nodes' => $nodes];
}

/** Convert visible text and text-bearing accessibility attributes into stable translation segments. */
function cms_multilingual_html_attribute_replace(string $html, int $targetIndex, string $translation, ?string $targetAttribute = null): string
{
    if ($targetIndex < 0 || $translation === '' || preg_match('//u', $translation) !== 1) {
        throw new InvalidArgumentException('مقصد یا متن جایگزین ویژگی HTML معتبر نیست.');
    }
    $found = false;
    $result = cms_multilingual_html_attribute_transform(
        $html,
        static function (int $index, string $source, string $attribute) use ($targetIndex, $translation, $targetAttribute, &$found): ?string {
            if ($index !== $targetIndex || ($targetAttribute !== null && $attribute !== $targetAttribute)) return null;
            $found = true;
            return $translation;
        }
    );
    if (!$found) throw new InvalidArgumentException('شماره ویژگی HTML با منبع مطابقت ندارد.');
    return (string) $result['html'];
}

/** Replace exactly one visible text node while preserving every HTML tag, attribute and whitespace boundary. */
function cms_multilingual_html_text_replace(string $html, int $targetIndex, string $translation): string
{
    if ($targetIndex < 0 || $translation === '' || preg_match('//u', $translation) !== 1) {
        throw new InvalidArgumentException('مقصد یا متن جایگزین HTML معتبر نیست.');
    }
    $found = false;
    $result = cms_multilingual_html_text_transform(
        $html,
        static function (int $index, string $source) use ($targetIndex, $translation, &$found): ?string {
            if ($index !== $targetIndex) return null;
            $found = true;
            return $translation;
        }
    );
    if (!$found) throw new InvalidArgumentException('شماره گره متنی HTML با منبع مطابقت ندارد.');
    return (string) $result['html'];
}

/** Stable key namespace for one menu's custom HTML text nodes. */
function cms_multilingual_menu_html_key_prefix(string $menuSlug): string
{
    return 'menu:custom-html:' . substr(hash('sha256', $menuSlug), 0, 20);
}

/** Translate only visible text nodes in reusable custom HTML; markup and destinations remain byte-stable. */
function cms_multilingual_translate_shared_html(PDO $pdo, string $locale, string $html, string $keyPrefix): string
{
    if ($locale === 'fa' || $html === '') return $html;
    $result = cms_multilingual_html_text_transform(
        $html,
        static fn (int $index, string $source): string =>
            cms_multilingual_shared_value($pdo, $locale, $keyPrefix . ':' . $index, $source)
    );
    $attributes = cms_multilingual_html_attribute_transform(
        (string) $result['html'],
        static fn (int $index, string $source, string $attribute): string =>
            cms_multilingual_shared_value($pdo, $locale, $keyPrefix . ':attr:' . $attribute . ':' . $index, $source)
    );
    return (string) $attributes['html'];
}

/** Prefix root-relative navigation links in shared chrome for the current locale. */
function cms_multilingual_localize_shared_html_links(string $html, string $locale, string $basePath, string $urlPrefix): string
{
    if ($html === '' || $locale === 'fa' || $urlPrefix === '') return $html;
    $basePath = '/' . trim(str_replace('\\\\', '/', $basePath), '/');
    if ($basePath === '/') $basePath = '';
    $reservedRoots = [
        'admin', 'api', 'assets', 'files', 'media', 'published', 'storage', 'uploads',
        'contact-submit.php', 'search.php', 'sitemap.xml', 'robots.txt', 'favicon.ico',
        'manifest.json', 'service-worker.js',
    ];
    return preg_replace_callback(
        '~\\bhref\\s*=\\s*(["\\x27])(.*?)\\1~is',
        static function (array $match) use ($basePath, $urlPrefix, $reservedRoots): string {
            $href = trim(html_entity_decode((string) $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, '//')
                || preg_match('~\\A(?:[a-z][a-z0-9+.-]*:|data:)~i', $href) === 1) {
                return $match[0];
            }
            $parts = parse_url($href);
            $path = is_array($parts) && is_string($parts['path'] ?? null) ? $parts['path'] : '';
            if ($path === '' || !str_starts_with($path, '/')) return $match[0];

            $pathWithoutBase = $path;
            if ($basePath !== '' && ($pathWithoutBase === $basePath
                || str_starts_with($pathWithoutBase, $basePath . '/'))) {
                $pathWithoutBase = substr($pathWithoutBase, strlen($basePath));
                if ($pathWithoutBase === '') $pathWithoutBase = '/';
            }
            $segments = explode('/', trim($pathWithoutBase, '/'));
            $firstSegment = strtolower(rawurldecode((string) ($segments[0] ?? '')));
            if (in_array($firstSegment, $reservedRoots, true)
                || preg_match('/\\.(?:php|xml|json|pdf|zip|docx?|xlsx?|jpe?g|png|webp|svg|mp4|mp3|css|js)\\z/i', $pathWithoutBase) === 1) {
                return $match[0];
            }
            if (preg_match('~\\A/(?:fa|ar|en|ru|fr|tr|zh)(?:/|\\z)~i', $pathWithoutBase) === 1) {
                return $match[0];
            }

            $localizedPath = $basePath . '/' . $urlPrefix . '/'
                . ltrim($pathWithoutBase, '/');
            if ($pathWithoutBase === '/') $localizedPath = $basePath . '/' . $urlPrefix . '/';
            $suffix = '';
            if (is_array($parts) && isset($parts['query'])) $suffix .= '?' . $parts['query'];
            if (is_array($parts) && isset($parts['fragment'])) $suffix .= '#' . $parts['fragment'];
            $quote = (string) $match[1];
            return 'href=' . $quote
                . htmlspecialchars($localizedPath . $suffix, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . $quote;
        },
        $html
    ) ?? $html;
}

/** Insert the language picker into an authored semantic header without rebuilding its markup. */
function cms_multilingual_custom_html_ensure_switcher_slot(string $html): string
{
    if (str_contains($html, '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->')) return $html;
    // Prefer the navigation container when the custom header has one; otherwise
    // place the slot at the end of the semantic header without rebuilding HTML.
    $updated = preg_replace_callback(
        '~</nav\\s*>~i',
        static fn (array $match): string => '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->' . $match[0],
        $html,
        1,
        $count
    );
    if (is_string($updated) && $count > 0) return $updated;
    $updated = preg_replace_callback(
        '~</header\\s*>~i',
        static fn (array $match): string => '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->' . $match[0],
        $html,
        1,
        $count
    );
    if (is_string($updated) && $count > 0) return $updated;
    return $html . '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->';
}

/** Detect a root semantic element without requiring the optional DOM extension. */
function cms_multilingual_custom_html_has_root_tag(string $html, string $tag): bool
{
    if (!in_array($tag, ['header', 'nav', 'footer'], true)) return false;
    // The builder sanitizer may retain several wrapper divs around a full semantic
    // header/footer. In that case the semantic element still owns the custom fragment.
    if (preg_match('/<div\b[^>]*\bdata-cms-builder\s*=\s*(["\x27])1\1/i', $html) === 1) {
        return preg_match('~<' . preg_quote($tag, '~') . '\b~i', $html) === 1;
    }
    return preg_match('~\A\s*(?:<!--.*?-->\s*)*<' . preg_quote($tag, '~') . '\b~i', $html) === 1;
}

/**
 * Split multiline body fields without losing their original line separators.
 * A translated line can then be merged without rewriting neighboring paragraphs.
 */
function cms_multilingual_measurement_unit_key(string $unit): string
{
    $unit = trim($unit);
    $unit = function_exists('mb_strtolower') ? mb_strtolower($unit, 'UTF-8') : strtolower($unit);
    $aliases = [
        '%' => 'percent', '٪' => 'percent', 'percent' => 'percent', 'percentage' => 'percent', 'процент' => 'percent', 'процента' => 'percent', 'проценты' => 'percent', 'процентов' => 'percent', 'pourcent' => 'percent', 'pourcentage' => 'percent', 'yüzde' => 'percent', '百分比' => 'percent',
        'micron' => 'micron', 'microns' => 'micron', 'micrometer' => 'micron', 'micrometers' => 'micron',
        'micrometre' => 'micron', 'micrometres' => 'micron', 'µm' => 'micron', 'μm' => 'micron',
        'میکرون' => 'micron', 'ميكرون' => 'micron', 'میکرومتر' => 'micron', 'ميكرومتر' => 'micron',
        'микрон' => 'micron', 'микрона' => 'micron', 'микроны' => 'micron', 'микронов' => 'micron',
        'микрометр' => 'micron', 'микрометра' => 'micron', 'микрометры' => 'micron', 'микрометров' => 'micron', 'мкм' => 'micron',
        'micromètre' => 'micron', 'micromètres' => 'micron', 'mikron' => 'micron', 'mikronlar' => 'micron',
        'mikrometre' => 'micron', 'mikrometreler' => 'micron', '微米' => 'micron',
        'mm' => 'mm', 'millimeter' => 'mm', 'millimeters' => 'mm', 'millimetre' => 'mm', 'millimetres' => 'mm',
        'میلی‌متر' => 'mm', 'میلی متر' => 'mm', 'میلیمتر' => 'mm', 'ميليمتر' => 'mm', 'مليمتر' => 'mm', 'ملم' => 'mm', 'مم' => 'mm',
        'миллиметр' => 'mm', 'миллиметра' => 'mm', 'миллиметры' => 'mm', 'миллиметров' => 'mm', 'мм' => 'mm',
        'millimètre' => 'mm', 'millimètres' => 'mm', 'milimetre' => 'mm', 'milimetreler' => 'mm', '毫米' => 'mm',
        'cm' => 'cm', 'centimeter' => 'cm', 'centimeters' => 'cm', 'centimetre' => 'cm', 'centimetres' => 'cm',
        'سانتی‌متر' => 'cm', 'سانتی متر' => 'cm', 'سانتیمتر' => 'cm', 'سنتيمتر' => 'cm', 'سم' => 'cm',
        'сантиметр' => 'cm', 'сантиметра' => 'cm', 'сантиметры' => 'cm', 'сантиметров' => 'cm', 'см' => 'cm',
        'centimètre' => 'cm', 'centimètres' => 'cm', 'santimetre' => 'cm', 'santimetreler' => 'cm', '厘米' => 'cm',
        'm' => 'm', 'meter' => 'm', 'meters' => 'm', 'metre' => 'm', 'metres' => 'm', 'متر' => 'm',
        'метр' => 'm', 'метра' => 'm', 'метры' => 'm', 'метров' => 'm', 'м' => 'm',
        'mètre' => 'm', 'mètres' => 'm', 'metre' => 'm', 'metreler' => 'm', '米' => 'm',
        'kg' => 'kg', 'kilogram' => 'kg', 'kilograms' => 'kg', 'کیلوگرم' => 'kg', 'كيلوغرام' => 'kg', 'كغ' => 'kg', 'كجم' => 'kg',
        'килограмм' => 'kg', 'килограмма' => 'kg', 'килограммы' => 'kg', 'килограммов' => 'kg', 'кг' => 'kg',
        'kilogramme' => 'kg', 'kilogrammes' => 'kg', 'kilogramlar' => 'kg', '千克' => 'kg', '公斤' => 'kg',
        'g' => 'g', 'gram' => 'g', 'grams' => 'g', 'گرم' => 'g', 'غرام' => 'g',
        'грамм' => 'g', 'грамма' => 'g', 'граммы' => 'g', 'граммов' => 'g', 'г' => 'g',
        'gramme' => 'g', 'grammes' => 'g', 'gramlar' => 'g', '克' => 'g',
        'ton' => 'tonne', 'tons' => 'tonne', 'tonne' => 'tonne', 'tonnes' => 'tonne', 'تن' => 'tonne', 'طن' => 'tonne',
        'тонна' => 'tonne', 'тонны' => 'tonne', 'тонн' => 'tonne', 'т' => 'tonne',
        'tonne' => 'tonne', 'tonnes' => 'tonne', '吨' => 'tonne',
        'mil' => 'mil', 'mils' => 'mil', 'میل' => 'mil', 'ميل' => 'mil', 'gauge' => 'gauge', 'gauges' => 'gauge', 'گیج' => 'gauge', 'قيج' => 'gauge',
        '°c' => 'celsius', 'celsius' => 'celsius', 'درجة مئوية' => 'celsius', 'درجة مئويه' => 'celsius', 'градус цельсия' => 'celsius', 'градуса цельсия' => 'celsius', 'градусы цельсия' => 'celsius', 'градусов цельсия' => 'celsius', 'degré celsius' => 'celsius', 'degrés celsius' => 'celsius', 'derece celsius' => 'celsius', '摄氏度' => 'celsius',
        'درجه سانتی‌گراد' => 'celsius', 'درجه سانتی گراد' => 'celsius',
        '°f' => 'fahrenheit', 'fahrenheit' => 'fahrenheit', 'درجه فارنهایت' => 'fahrenheit', 'градус фаренгейта' => 'fahrenheit', 'градуса фаренгейта' => 'fahrenheit', 'градусы фаренгейта' => 'fahrenheit', 'градусов фаренгейта' => 'fahrenheit', 'degré fahrenheit' => 'fahrenheit', 'degrés fahrenheit' => 'fahrenheit', 'derece fahrenheit' => 'fahrenheit', '华氏度' => 'fahrenheit',
        'bar' => 'bar', 'mpa' => 'mpa',
    ];
    return $aliases[$unit] ?? $unit;
}

/** Validate numeric values and their measurement dimensions across localized unit spellings. */
function cms_multilingual_protected_translation_tokens(string $value, string $locale = ''): array
{
    $patterns = [
        'html_comment' => '/<!--[\\s\\S]*?-->/u',
        'html_tag' => '/<(?:\/?[a-zA-Z][^>]*|![A-Z][^>]*)>/u',
        'html_entity' => '/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]+);/iu',
        'placeholder' => '/\{\{[^{}\r\n]{1,200}\}\}|\$\{[^{}\r\n]{1,200}\}|\{[^{}\r\n]{1,200}\}|\[\[[^\]\r\n]{1,200}\]\]|%[0-9]*\$?[a-zA-Z]|\$[a-z_][a-z0-9_]*/iu',
        'url' => '/(?:https?:\/\/|ftp:\/\/|mailto:|www\.)[^\s<>"]+/iu',
        'relative_url' => '/(?<![\p{L}\p{N}])(?:\.\.?\/[^\s<>"]+|\/(?:media|uploads|assets|published|modules|article|articles|page|products?)\/[^\s<>"]+|#[A-Za-z][A-Za-z0-9_.:-]*)/u',
        // Arabic conjunctions must remain separated from Latin product codes (و LLDPE).
        // Unicode letter/digit boundaries reject attached forms such as وLLDPE.
        // Protect recognized technical abbreviations, not all-caps editorial headings.
        'technical_code' => '/(?<![\\p{L}\\p{N}])(?:LLDPE|LDPE|HDPE|BOPP|BOPA|PVDC|PVDF|POF|PVC|PET|CPP|OPP|EVA|TPU|TPE|PE|PP|PA|PS|ISO|MPa)(?![\\p{L}\\p{N}])/u',
        // Numeric values and order remain protected; English digits and separators are normalized.
        // Preserve numeric values independently from the localized measurement unit.
        'number' => '/(?<![\\p{Nd}])[+\\-−]?[\\p{Nd}]+(?:[.,٫٬][\\p{Nd}]+)*(?![\\p{Nd}])/u',
        'measurement' => '/(?<![\\p{Nd}])(?<number>[+\\-−]?[\\p{Nd}]+(?:[.,٫٬][\\p{Nd}]+)*)\\s*[-–—]?\\s*(?<unit>%|٪|percent(?:age)?|microns?|micrometers?|micrometres?|µm|μm|mm|millimeters?|millimetres?|cm|centimeters?|centimetres?|m|meters?|metres?|kg|kilograms?|g|grams?|tonnes?|tons?|mils?|gauge|gauges|میل|ميل|گیج|قيج|°C|°F|bar|MPa|میلی‌متر|میلی متر|میلیمتر|ميليمتر|مليمتر|ملم|مم|میکرون|ميكرون|میکرومتر|ميكرومتر|микрон(?:а|ы|ов)?|микрометр(?:а|ы|ов)?|мкм|micromètre(?:s)?|mikron(?:lar)?|mikrometre(?:ler)?|微米|миллиметр(?:а|ы|ов)?|мм|millimètre(?:s)?|milimetre(?:ler)?|毫米|сантиметр(?:а|ы|ов)?|см|centimètre(?:s)?|santimetre(?:ler)?|厘米|метр(?:а|ы|ов)?|м|mètre(?:s)?|metre(?:ler)?|米|килограмм(?:а|ы|ов)?|кг|kilogramme(?:s)?|kilogram(?:lar)?|千克|公斤|грамм(?:а|ы|ов)?|г|gramme(?:s)?|gram(?:lar)?|克|тонн(?:а|ы)?|т|吨|процент(?:а|ы|ов)?|pourcentage|pourcent|yüzde|百分比|градус(?:а|ы|ов)? цельсия|degré(?:s)? celsius|derece celsius|摄氏度|градус(?:а|ы|ов)? фаренгейта|degré(?:s)? fahrenheit|derece fahrenheit|华氏度|سانتی متر|سانتیمتر|سنتيمتر|سم|متر|کیلوگرم|كيلوغرام|كغ|كجم|گرم|غرام|تن|طن|درجه\\s*سانتی‌گراد|درجة\\s*مئوية|درجه\\s*فارنهایت)(?![\\p{L}\\p{N}])/iu',
    ];
    $tokens = [];
    $structure = [];
    $numberSequence = [];
    $measurementSequence = [];
    foreach ($patterns as $kind => $pattern) {
        if ($kind === 'measurement') {
            $count = preg_match_all($pattern, $value, $measurementMatches, PREG_SET_ORDER);
            if ($count === false) {
                throw new InvalidArgumentException('تشخیص واحدهای اندازه‌گیری متن ترجمه ممکن نیست.');
            }
            foreach ($measurementMatches as $measurementMatch) {
                $number = (string) ($measurementMatch['number'] ?? '');
                $unit = cms_multilingual_measurement_unit_key((string) ($measurementMatch['unit'] ?? ''));
                if ($locale !== '' && strtolower(explode('-', $locale)[0]) !== 'fa') {
                    $number = strtr($number, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','٫'=>'.','٬'=>',','−'=>'-']);
                }
                $measurementSequence[] = $number . "\0" . $unit;
            }
            continue;
        }
        $count = preg_match_all($pattern, $value, $matches, PREG_OFFSET_CAPTURE);
        if ($count === false) {
            throw new InvalidArgumentException('تشخیص نشانه‌های محافظت‌شده متن ترجمه ممکن نیست.');
        }
        foreach ($matches[0] as $match) {
            $token = (string) $match[0];
            if ($kind === 'number') {
                if ($locale !== '' && strtolower(explode('-', $locale)[0]) !== 'fa') {
                    $token = strtr($token, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','٫'=>'.','٬'=>',','−'=>'-']);
                }
                $numberSequence[] = $token;
            }
            if (in_array($kind, ['html_comment', 'html_tag'], true)) {
                $structure[(int) $match[1]] = $kind . "\0" . $token;
            } else {
                $tokens[] = $kind . "\0" . $token;
            }
        }
    }
    ksort($structure, SORT_NUMERIC);
    sort($tokens, SORT_STRING);
    return [
        'structure' => array_values($structure),
        'number_sequence' => $numberSequence,
        'measurement_sequence' => $measurementSequence,
        'tokens' => $tokens,
    ];
}

/** Validate numeric values, physical measurement dimensions, placeholders, HTML, URLs and technical codes while accepting localized unit spellings. */
function cms_multilingual_arabic_technical_codes_are_spaced(string $text): bool
{
    $pattern = '/(?<![\\p{L}\\p{N}])(?:LLDPE|LDPE|HDPE|BOPP|BOPA|PVDC|PVDF|POF|PVC|PET|CPP|OPP|EVA|TPU|TPE|PE|PP|PA|PS|ISO|MPa)(?![\\p{L}\\p{N}])/u';
    $count = preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
    if ($count === false) return false;
    foreach ($matches[0] as [$code, $offset]) {
        $before = substr($text, 0, (int) $offset);
        $after = substr($text, (int) $offset + strlen((string) $code));
        $leftCharacter = '';
        $rightCharacter = '';
        if ($before !== '' && preg_match('/(.)$/us', $before, $leftMatch) === 1) {
            $leftCharacter = (string) $leftMatch[1];
        }
        if ($after !== '' && preg_match('/^(.)/us', $after, $rightMatch) === 1) {
            $rightCharacter = (string) $rightMatch[1];
        }
        if ($leftCharacter !== '' && preg_match('/\\p{Arabic}/u', $leftCharacter) === 1
            && preg_match('/\\s$/u', $before) !== 1) return false;
        if ($rightCharacter !== '' && preg_match('/\\p{Arabic}/u', $rightCharacter) === 1
            && preg_match('/^\\s/u', $after) !== 1) return false;
    }
    return true;
}

function cms_multilingual_translation_preserves_protected_tokens(string $source, string $translation, string $locale = ''): bool
{
    if (preg_match('//u', $source) !== 1 || preg_match('//u', $translation) !== 1) return false;
    $nonAsciiDigitTranslation = preg_replace('/[0-9]/', '', $translation);
    if ($locale !== '' && strtolower(explode('-', $locale)[0]) !== 'fa'
        && is_string($nonAsciiDigitTranslation)
        && preg_match('/\\p{Nd}/u', $nonAsciiDigitTranslation) === 1) return false;
    if (strtolower(explode('-', $locale)[0]) === 'ar'
        && !cms_multilingual_arabic_technical_codes_are_spaced($translation)) return false;
    return cms_multilingual_protected_translation_tokens($source, $locale)
        === cms_multilingual_protected_translation_tokens($translation, $locale);
}

/**
 * Return the translatable field name represented by a JSON Pointer.
 * The field name is part of the fallback fingerprint so identical prose in
 * different semantic fields is never treated as interchangeable.
 */
function cms_multilingual_translation_is_source_copy(string $source, string $translation, string $locale = ''): bool
{
    $baseLocale = strtolower(explode('-', $locale)[0]);
    if ($locale !== '' && !cms_multilingual_target_translation_is_valid($translation, $locale)) return true;
    // Reject Persian-specific letters in every non-Persian target locale without
    // hardcoding any one installation's company or brand name. Standard Arabic-script
    // brand forms remain possible when approved by the active brand reference.
    if ($baseLocale !== '' && $baseLocale !== 'fa'
        && preg_match('/[پچژگکیۀ]/u', $translation) === 1) return true;

    if (!hash_equals($source, $translation) || preg_match('/\\p{Arabic}/u', $source) !== 1) return false;
    $normalizedSource = preg_replace('/[\\s\\p{Z}\\p{P}\\x{200C}\\x{200D}]+/u', '', trim($source));
    if (!is_string($normalizedSource)) return true;
    // A small set of truly shared Arabic words can be valid unchanged Arabic.
    if ($baseLocale === 'ar' && in_array($normalizedSource, ['متوسط'], true)) return false;
    return true;
}

/**
 * Compare the actual page body with its Persian source before accepting a direct
 * GitHub HTML edit. This protects layout, links, visible-node completeness,
 * accessibility attributes, numbers, units and technical tokens without JSON segments.
 */
function cms_multilingual_assert_html_fragment_translation_structure(
    string $sourceFragment,
    string $targetFragment,
    string $locale,
    string $label,
    bool $allowLocalizedLinks = false
): void {
    $sourceSignature = cms_multilingual_html_protected_signature($sourceFragment, $locale, $allowLocalizedLinks);
    $targetSignature = cms_multilingual_html_protected_signature($targetFragment, $locale, $allowLocalizedLinks);
    if ($sourceSignature !== $targetSignature) {
        throw new DomainException('ساختار تگ‌ها، کلاس‌ها، پیوندها یا مقادیر محافظت‌شده در بخش ' . $label . ' مقصد با مبدأ یکسان نیست.');
    }
    if ($allowLocalizedLinks) {
        preg_match_all('/\\bhref\\s*=\\s*(["\\x27])(.*?)\\1/is', $sourceFragment, $sourceLinks);
        preg_match_all('/\\bhref\\s*=\\s*(["\\x27])(.*?)\\1/is', $targetFragment, $targetLinks);
        if (count($sourceLinks[2] ?? []) !== count($targetLinks[2] ?? [])) {
            throw new DomainException('تعداد پیوندها در بخش ' . $label . ' مقصد با مبدأ یکسان نیست.');
        }
        foreach ($targetLinks[2] as $linkIndex => $targetLinkValue) {
            $sourceLink = trim(html_entity_decode((string) ($sourceLinks[2][$linkIndex] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $targetLink = trim(html_entity_decode((string) $targetLinkValue, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($targetLink === ''
                || preg_match('/\\A\\s*(?:javascript|data|vbscript):/i', (string) $targetLinkValue) === 1) {
                throw new DomainException('پیوند نامعتبر در بخش ' . $label . ' مقصد شناسایی شد.');
            }
            $sourceIsExternal = preg_match('/\\A(?:[a-z][a-z0-9+.-]*:|\\/\\/)/i', $sourceLink) === 1;
            $targetIsExternal = preg_match('/\\A(?:[a-z][a-z0-9+.-]*:|\\/\\/)/i', $targetLink) === 1;
            if ($sourceIsExternal || $targetIsExternal) {
                if (!$sourceIsExternal || !$targetIsExternal || !hash_equals($sourceLink, $targetLink)) {
                    throw new DomainException('نشانی پیوند خارجی در بخش ' . $label . ' مقصد باید دقیقاً مانند مبدأ حفظ شود.');
                }
                continue;
            }
            // Only absolute same-site paths may be localized. Anchors, query-only and
            // relative references are not localized by the shared-link rewriter.
            if (!str_starts_with($sourceLink, '/') || str_starts_with($sourceLink, '//')) {
                if (!hash_equals($sourceLink, $targetLink)) {
                    throw new DomainException('پیوند نسبی یا لنگر در بخش ' . $label . ' مقصد نباید تغییر کند.');
                }
            } elseif (!str_starts_with($targetLink, '/') || str_starts_with($targetLink, '//')) {
                throw new DomainException('پیوند داخلی در بخش ' . $label . ' مقصد نمی‌تواند به نشانی خارجی تبدیل شود.');
            }
        }
    }

    $sourceText = cms_multilingual_html_text_transform($sourceFragment);
    $targetText = cms_multilingual_html_text_transform($targetFragment);
    $sourceAttributes = cms_multilingual_html_attribute_transform($sourceFragment);
    $targetAttributes = cms_multilingual_html_attribute_transform($targetFragment);
    if (count($sourceText['nodes'] ?? []) !== count($targetText['nodes'] ?? [])
        || count($sourceAttributes['nodes'] ?? []) !== count($targetAttributes['nodes'] ?? [])) {
        throw new DomainException('تعداد متن‌های قابل‌مشاهده یا ویژگی‌های دسترس‌پذیری در بخش ' . $label . ' مقصد با مبدأ یکسان نیست.');
    }

    foreach ($sourceText['nodes'] as $index => $sourceNode) {
        $sourceValue = (string) ($sourceNode['source'] ?? '');
        $targetValue = (string) ($targetText['nodes'][$index]['source'] ?? '');
        if (cms_multilingual_translation_is_source_copy($sourceValue, $targetValue, $locale)
            || !cms_multilingual_translation_preserves_protected_tokens($sourceValue, $targetValue, $locale)
            || !cms_multilingual_target_translation_is_valid($targetValue, $locale)) {
            throw new DomainException('یکی از متن‌های قابل‌مشاهده بخش ' . $label . ' مقصد ترجمه نشده یا مقدار محافظت‌شده آن تغییر کرده است؛ شماره قطعه: ' . ($index + 1));
        }
    }
    foreach ($sourceAttributes['nodes'] as $index => $sourceNode) {
        $sourceAttribute = (string) ($sourceNode['attribute'] ?? '');
        $targetNode = $targetAttributes['nodes'][$index] ?? [];
        $targetAttribute = (string) ($targetNode['attribute'] ?? '');
        $sourceValue = (string) ($sourceNode['source'] ?? '');
        $targetValue = (string) ($targetNode['source'] ?? '');
        if ($sourceAttribute !== $targetAttribute
            || cms_multilingual_translation_is_source_copy($sourceValue, $targetValue, $locale)
            || !cms_multilingual_translation_preserves_protected_tokens($sourceValue, $targetValue, $locale)
            || !cms_multilingual_target_translation_is_valid($targetValue, $locale)) {
            throw new DomainException('یکی از ویژگی‌های دسترس‌پذیری بخش ' . $label . ' مقصد ترجمه نشده یا ساختار آن تغییر کرده است؛ شماره ویژگی: ' . ($index + 1));
        }
    }
}

function cms_multilingual_assert_html_translation_structure(string $sourceHtml, string $targetHtml, string $locale): void
{
    foreach (['header', 'main', 'footer'] as $tag) {
        if (in_array($tag, ['header', 'footer'], true)) {
            // Current published documents keep shared chrome outside page files.
            // Validate its stable placeholder instead of requiring a duplicated
            // semantic header/footer inside every translated page artifact.
            $marker = '<!--KAVEH_SHARED_' . strtoupper($tag) . '-->';
            $sourceMarkerCount = substr_count($sourceHtml, $marker);
            $targetMarkerCount = substr_count($targetHtml, $marker);
            if ($sourceMarkerCount > 0 || $targetMarkerCount > 0) {
                if ($sourceMarkerCount !== 1 || $targetMarkerCount !== 1) {
                    throw new DomainException('جای‌نگهدار بخش مشترک ' . $tag . ' باید دقیقاً یک‌بار در HTML مبدأ و مقصد وجود داشته باشد.');
                }
                continue;
            }
        }
        if (preg_match('~<' . $tag . '\\b[^>]*>.*?</' . $tag . '\\s*>~is', $sourceHtml, $sourceMatch) !== 1
            || preg_match('~<' . $tag . '\\b[^>]*>.*?</' . $tag . '\\s*>~is', $targetHtml, $targetMatch) !== 1) {
            throw new DomainException('HTML مبدأ و مقصد باید هر دو بخش ' . $tag . ' معتبر یا جای‌نگهدار مشترک متناظر داشته باشند.');
        }
        $sourceFragment = (string) $sourceMatch[0];
        $targetFragment = (string) $targetMatch[0];
        if ($tag === 'header') {
            $switcherPattern = '~<ul\\b(?=[^>]*\\bclass=["\\x27][^"\\x27]*public-language-switcher[^"\\x27]*["\\x27])[^>]*>.*?</ul\\s*>~is';
            $sourceFragment = preg_replace($switcherPattern, '', $sourceFragment) ?? $sourceFragment;
            $targetFragment = preg_replace($switcherPattern, '', $targetFragment) ?? $targetFragment;
        }
        cms_multilingual_assert_html_fragment_translation_structure(
            $sourceFragment,
            $targetFragment,
            $locale,
            $tag,
            $tag !== 'main'
        );
    }
    $sourceExcerpt = cms_multilingual_extract_translation_excerpt($sourceHtml);
    $targetExcerpt = cms_multilingual_extract_translation_excerpt($targetHtml);
    if ($sourceExcerpt !== null) {
        if ($targetExcerpt === null
            || cms_multilingual_translation_is_source_copy($sourceExcerpt, $targetExcerpt, $locale)) {
            throw new DomainException('خلاصهٔ مقاله در فایل ترجمه باید جداگانه و کامل به زبان مقصد ترجمه شود.');
        }
    } elseif ($targetExcerpt !== null) {
        throw new DomainException('فایل مقصد نباید خلاصه‌ای داشته باشد که در منبع فارسی وجود ندارد.');
    }
}

/** Ensure a translated full document changes only root lang/dir attributes. */
function cms_multilingual_assert_html_root_attributes_preserved(string $sourceHtml, string $targetHtml, string $locale): void
{
    if (!cms_multilingual_locale_is_valid_target($locale)) {
        throw new InvalidArgumentException('زبان مقصد برای بررسی ویژگی‌های ریشه HTML معتبر نیست.');
    }
    $extract = static function (string $html): array {
        if (preg_match('/<html\\b[^>]*>/i', $html, $rootMatch) !== 1) {
            throw new DomainException('سند HTML باید تگ ریشه html داشته باشد.');
        }
        $rootTag = (string) $rootMatch[0];
        preg_match_all('/\\b(lang|dir)\\s*=\\s*(["\\\'])(.*?)\\2/i', $rootTag, $attributeMatches, PREG_SET_ORDER);
        $attributes = [];
        foreach ($attributeMatches as $attributeMatch) {
            $name = strtolower((string) $attributeMatch[1]);
            if (isset($attributes[$name])) {
                throw new DomainException('ویژگی lang یا dir در تگ ریشه HTML تکراری است.');
            }
            $attributes[$name] = (string) $attributeMatch[3];
        }
        if (!isset($attributes['lang'], $attributes['dir'])) {
            throw new DomainException('تگ ریشه HTML باید دقیقاً یک ویژگی lang و dir داشته باشد.');
        }
        $normalized = preg_replace_callback(
            '/\\b(lang|dir)\\s*=\\s*(["\\\'])(.*?)\\2/i',
            static fn (array $match): string => strtolower((string) $match[1]) . '=' . $match[2] . '__ROOT_LANGUAGE__' . $match[2],
            $rootTag
        );
        if (!is_string($normalized)) throw new RuntimeException('نرمال‌سازی ویژگی‌های ریشه HTML ناموفق بود.');
        return [$attributes, $normalized];
    };
    [$sourceAttributes, $sourceRoot] = $extract($sourceHtml);
    [$targetAttributes, $targetRoot] = $extract($targetHtml);
    $expectedDirection = cms_multilingual_locale_direction($locale);
    if (strcasecmp((string) $targetAttributes['lang'], $locale) !== 0
        || strcasecmp((string) $targetAttributes['dir'], $expectedDirection) !== 0) {
        throw new DomainException('ویژگی‌های lang و dir ریشه HTML با زبان مقصد سازگار نیستند.');
    }
    if (!hash_equals((string) $sourceRoot, (string) $targetRoot)) {
        throw new DomainException('به‌جز ویژگی‌های lang و dir، هیچ ویژگی دیگری در تگ ریشه HTML نباید تغییر کند.');
    }
}

function cms_multilingual_assert_target_html_localized(string $html, string $locale): void
{
    $baseLocale = strtolower(explode('-', $locale)[0]);
    if ($baseLocale === 'fa') return;
    if (preg_match('//u', $html) !== 1) {
        throw new InvalidArgumentException('HTML مقصد برای بررسی زبان UTF-8 معتبر نیست.');
    }
    $html = preg_replace(
        '~<!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_START-->.*?<!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_END-->~s',
        '',
        $html
    ) ?? $html;
    $visibleHtml = preg_replace(
        '~<(script|style|code|pre|template)\\b[^>]*>.*?</\\1\\s*>~is',
        '',
        $html
    );
    if (!is_string($visibleHtml)) throw new RuntimeException('استخراج متن HTML مقصد ناموفق بود.');
    $visibleText = html_entity_decode(strip_tags($visibleHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $textResult = cms_multilingual_html_text_transform($visibleHtml);
    $attributeResult = cms_multilingual_html_attribute_transform($visibleHtml);
    $attributeText = implode(' ', array_map(
        static fn (array $node): string => (string) ($node['source'] ?? ''),
        $attributeResult['nodes']
    ));
    $checkedText = $visibleText . ' ' . $attributeText;
    $describeOffender = static function (array $node, string $kind): string {
        $snippet = preg_replace('/[\\s\\p{Z}]+/u', ' ', trim((string) ($node['source'] ?? ''))) ?? '';
        if (preg_match('/^(.{0,120})/us', $snippet, $match) === 1 && strlen($match[1]) < strlen($snippet)) {
            $snippet = $match[1] . '…';
        }
        $index = (string) ($node['index'] ?? '?');
        if ($kind === 'attribute') {
            $location = 'ویژگی ' . (string) ($node['attribute'] ?? 'متنی') . ' شماره ' . $index;
        } else {
            $location = 'متن قابل‌مشاهده شماره ' . $index;
            if (is_string($node['context'] ?? null) && $node['context'] !== '') {
                $location .= ' (' . $node['context'] . ')';
            }
        }
        return $location . ': «' . $snippet . '»';
    };
    $localizedPattern = $baseLocale === 'ar' ? '/[پچژگکیۀ]/u' : '/\\p{Arabic}/u';
    if (preg_match($localizedPattern, $checkedText) === 1) {
        $diagnostic = '';
        foreach (($textResult['nodes'] ?? []) as $node) {
            if (is_array($node) && preg_match($localizedPattern, (string) ($node['source'] ?? '')) === 1) {
                $diagnostic = $describeOffender($node, 'text');
                break;
            }
        }
        if ($diagnostic === '') {
            foreach (($attributeResult['nodes'] ?? []) as $node) {
                if (is_array($node) && preg_match($localizedPattern, (string) ($node['source'] ?? '')) === 1) {
                    $diagnostic = $describeOffender($node, 'attribute');
                    break;
                }
            }
        }
        throw new DomainException(
            'متن فارسی یا عربی در محتوای قابل‌مشاهده یا ویژگی‌های دسترس‌پذیری زبان مقصد باقی مانده است؛ قطعه‌های ناقص را ترجمه و بسته تازه دریافت کنید.'
            . ($diagnostic !== '' ? ' محل و نمونه: ' . $diagnostic : '')
        );
    }
    $nonAsciiDigitText = preg_replace('/[0-9]/', '', $checkedText);
    if ($baseLocale !== 'fa' && is_string($nonAsciiDigitText) && preg_match('/\\p{Nd}/u', $nonAsciiDigitText) === 1) {
        $diagnostic = '';
        $digitPattern = '/\\p{Nd}/u';
        foreach (($textResult['nodes'] ?? []) as $node) {
            $nodeText = is_array($node) ? (string) ($node['source'] ?? '') : '';
            $nodeText = preg_replace('/[0-9]/', '', $nodeText) ?? $nodeText;
            if ($nodeText !== '' && preg_match($digitPattern, $nodeText) === 1) {
                $diagnostic = $describeOffender($node, 'text');
                break;
            }
        }
        if ($diagnostic === '') {
            foreach (($attributeResult['nodes'] ?? []) as $node) {
                $nodeText = is_array($node) ? (string) ($node['source'] ?? '') : '';
                $nodeText = preg_replace('/[0-9]/', '', $nodeText) ?? $nodeText;
                if ($nodeText !== '' && preg_match($digitPattern, $nodeText) === 1) {
                    $diagnostic = $describeOffender($node, 'attribute');
                    break;
                }
            }
        }
        throw new DomainException(
            'در خروجی زبان مقصد رقم غیرلاتین باقی مانده است؛ همه اعداد باید با رقم لاتین 0 تا 9 نوشته شوند.'
            . ($diagnostic !== '' ? ' محل و نمونه: ' . $diagnostic : '')
        );
    }
}

function cms_multilingual_target_translation_is_valid(string $translation, string $locale): bool
{
    if ($locale === '') return true;
    try {
        cms_multilingual_assert_target_html_localized($translation, $locale);
        return true;
    } catch (DomainException | InvalidArgumentException) {
        return false;
    }
}

function cms_multilingual_html_protected_signature(string $html, string $locale, bool $allowLocalizedLinks = false): array
{
    if ($allowLocalizedLinks) {
        $html = preg_replace('/\\b(?:dir|lang)\\s*=\\s*(["\\x27]).*?\\1/is', '$1=""', $html) ?? $html;
        $html = preg_replace('/\\bhref\\s*=\\s*(["\\x27]).*?\\1/is', 'href="__LOCALIZED_LINK__"', $html) ?? $html;
    }
    $html = preg_replace_callback('/<input\\b[^>]*>/iu', static function (array $match): string {
        $tag = (string) $match[0];
        $inputType = 'text';
        if (preg_match('/\\btype\\s*=\\s*(["\\x27])(.*?)\\1/i', $tag, $typeMatch) === 1) {
            $inputType = strtolower(trim((string) $typeMatch[2]));
        }
        if (!in_array($inputType, ['text', 'search', 'button', 'submit', 'reset'], true)) return $tag;
        return preg_replace(
            '/(?<![A-Za-z0-9_:-])value(\\s*=\\s*)(["\\x27]).*?\\2/is',
            'value$1$2$2',
            $tag
        ) ?? $tag;
    }, $html) ?? $html;
    $tokens = cms_multilingual_protected_translation_tokens($html, $locale);
    $structure = [];
    foreach ($tokens['structure'] as $item) {
        [$kind, $value] = array_pad(explode("\0", (string) $item, 2), 2, '');
        if ($kind === 'html_tag') {
            $value = preg_replace(
                "/(?<![A-Za-z0-9_:-])(alt|title|aria-label|aria-description|aria-valuetext|aria-roledescription|aria-placeholder|aria-braillelabel|aria-brailleroledescription|placeholder|label|data-tooltip|data-tooltip-content|data-title|data-original-title|data-bs-title|data-bs-content|data-description|data-label|data-caption|data-placeholder|data-alt|data-message|data-text|data-content|data-translation-excerpt)\\s*=\\s*([\"']).*?\\2/is",
                '$1=""',
                $value
            ) ?? $value;
        }
        $structure[] = $kind . "\0" . $value;
    }
    return [
        'structure' => $structure,
        'tokens' => $tokens['tokens'],
        'number_sequence' => $tokens['number_sequence'],
        'measurement_sequence' => $tokens['measurement_sequence'],
    ];
}

function cms_multilingual_assert_html_fields_preserve_protected_tokens(array $source, array $target, string $locale): void
{
    foreach ($source as $key => $sourceValue) {
        if (!array_key_exists($key, $target)) {
            throw new CmsMultilingualTranslationContentViolation('ساختار محتوای ترجمه‌شده با منبع یکسان نیست.');
        }
        $targetValue = $target[$key];
        if (is_array($sourceValue)) {
            if (($sourceValue['type'] ?? null) === 'html' && is_string($sourceValue['html'] ?? null)) {
                $targetHtml = is_array($targetValue) ? ($targetValue['html'] ?? null) : null;
                if (!is_string($targetHtml)
                    || cms_multilingual_html_protected_signature($sourceValue['html'], $locale)
                        !== cms_multilingual_html_protected_signature($targetHtml, $locale)) {
                    throw new CmsMultilingualTranslationContentViolation('عدد، واحد، پیوند، کد فنی یا ساختار HTML در بخش سفارشی تغییر کرده است.');
                }
            }
            if (is_array($targetValue)) {
                cms_multilingual_assert_html_fields_preserve_protected_tokens($sourceValue, $targetValue, $locale);
            }
        }
    }
}

/**
 * Upgrade the retired ru-RU locale before the canonical locale catalog is seeded.
 * This also repairs sites where the old language row was removed manually.
 */
function cms_multilingual_migrate_legacy_russian_locale(PDO $pdo): bool
{
    $legacy = $pdo->query("SELECT id FROM mod_multilingual_languages WHERE locale = 'ru-RU' LIMIT 1")->fetchColumn();
    $hasLegacyRow = $legacy !== false;
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه سایت برای مهاجرت پوشه روسی در دسترس نیست.');
    $oldDirectory = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'ru-RU';
    $newDirectory = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'ru';
    $canonical = $pdo->query("SELECT id FROM mod_multilingual_languages WHERE locale = 'ru' LIMIT 1")->fetchColumn();
    if ($hasLegacyRow && $canonical !== false) {
        throw new RuntimeException('روسی قدیمی ru-RU و روسی استاندارد ru هم‌زمان در دیتابیس وجود دارند؛ ادغام خودکار امن نیست.');
    }
    $tables = [
        'mod_multilingual_categories' => ['locale'],
        'mod_multilingual_entries' => ['locale', 'html_path', 'body_html_path', 'pending_body_html_path'],
        'mod_multilingual_shared' => ['locale'],
        'mod_multilingual_build_queue' => ['locale'],
        'mod_multilingual_prefix_redirects' => ['locale'],
        'mod_multilingual_translation_notices' => ['locale'],
        'mod_multilingual_section_memory' => ['locale'],
        'mod_multilingual_source_outputs' => ['html_path'],
        'mod_multilingual_github_artifacts' => ['html_path'],
    ];
    $available = [];
    $legacyReferences = false;
    foreach ($tables as $table => $columns) {
        if ($pdo->query('SHOW TABLES LIKE ' . $pdo->quote($table))->fetchColumn() === false) continue;
        $tableColumns = $pdo->query('SHOW COLUMNS FROM ' . $table)->fetchAll(PDO::FETCH_COLUMN);
        $available[$table] = $tableColumns;
        foreach ($columns as $column) {
            if (!in_array($column, $tableColumns, true)) continue;
            $hasLegacyValue = $column === 'locale'
                ? (int) $pdo->query("SELECT COUNT(*) FROM " . $table . " WHERE locale = 'ru-RU'")->fetchColumn() > 0
                : (int) $pdo->query("SELECT COUNT(*) FROM " . $table . " WHERE " . $column . " LIKE 'published/ru-RU/%'")->fetchColumn() > 0;
            if ($hasLegacyValue) $legacyReferences = true;
        }
    }
    if (!$hasLegacyRow && !is_dir($oldDirectory) && !$legacyReferences) {
        $pdo->exec("UPDATE mod_multilingual_prefix_redirects SET locale = 'ru' WHERE locale = 'ru-RU'");
        return false;
    }
    foreach ($tables as $table => $columns) {
        if (!isset($available[$table]) || !in_array('locale', $columns, true)
            || !in_array('locale', $available[$table], true)) continue;
        $targetRows = (int) $pdo->query("SELECT COUNT(*) FROM " . $table . " WHERE locale = 'ru'")->fetchColumn();
        if ($targetRows > 0) {
            throw new RuntimeException('برای مهاجرت روسی، ردیف‌های ru از قبل در جدول ' . $table . ' وجود دارند؛ هیچ داده‌ای تغییر نکرد.');
        }
    }
    if (isset($available['mod_multilingual_github_artifacts'])
        && in_array('html_path', $available['mod_multilingual_github_artifacts'], true)) {
        $collision = (int) $pdo->query(
            "SELECT COUNT(*) FROM mod_multilingual_github_artifacts old_item
             INNER JOIN mod_multilingual_github_artifacts new_item
               ON new_item.html_path = REPLACE(old_item.html_path, 'published/ru-RU/', 'published/ru/')
             WHERE old_item.html_path LIKE 'published/ru-RU/%'
               AND new_item.html_path LIKE 'published/ru/%'"
        )->fetchColumn();
        if ($collision > 0) {
            throw new RuntimeException('سوابق GitHub برای مسیرهای روسی قدیمی و جدید هم‌زمان وجود دارند؛ هیچ سابقه‌ای حذف نشد.');
        }
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه سایت برای مهاجرت پوشه روسی در دسترس نیست.');
    $oldDirectory = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'ru-RU';
    $newDirectory = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'ru';
    if (is_link($oldDirectory) || is_link($newDirectory)) {
        throw new RuntimeException('پوشه روسی شامل پیوند نمادین است؛ مهاجرت متوقف شد.');
    }
    if (is_dir($oldDirectory) && !is_dir($newDirectory)) {
        if (!@rename($oldDirectory, $newDirectory)) throw new RuntimeException('انتقال پوشه خروجی روسی انجام نشد.');
    } elseif (is_dir($oldDirectory) && is_dir($newDirectory)) {
        $oldRoot = realpath($oldDirectory);
        if ($oldRoot === false) throw new RuntimeException('پوشه قدیمی روسی قابل شناسایی نیست.');
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($oldDirectory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $source = $item->getPathname();
            if (is_link($source)) throw new RuntimeException('پیوند نمادین در پوشه قدیمی روسی شناسایی شد.');
            $real = realpath($source);
            if ($real === false || !str_starts_with($real, $oldRoot . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('فایل روسی خارج از پوشه مجاز قرار دارد.');
            }
            $relative = substr($source, strlen($oldDirectory) + 1);
            $target = $newDirectory . DIRECTORY_SEPARATOR . $relative;
            if ($item->isDir()) {
                if (file_exists($target) && !is_dir($target)) throw new RuntimeException('تعارض فایل و پوشه در خروجی روسی شناسایی شد.');
                if (!is_dir($target) && !@mkdir($target, 0755, true) && !is_dir($target)) throw new RuntimeException('ساخت پوشه مقصد روسی انجام نشد.');
                continue;
            }
            if (!$item->isFile()) throw new RuntimeException('نوع فایل ناشناخته در خروجی روسی شناسایی شد.');
            if (is_file($target)) {
                $oldHash = hash_file('sha256', $source);
                $newHash = hash_file('sha256', $target);
                if (!is_string($oldHash) || !is_string($newHash) || !hash_equals($oldHash, $newHash)) {
                    throw new RuntimeException('دو فایل متفاوت در مسیر روسی قدیمی و جدید وجود دارند؛ هیچ‌کدام بازنویسی نشدند.');
                }
                if (!@unlink($source)) throw new RuntimeException('پاک‌سازی نسخه تکراری فایل روسی انجام نشد.');
                continue;
            }
            if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
                throw new RuntimeException('ساخت مسیر مقصد فایل روسی انجام نشد.');
            }
            if (!@rename($source, $target)) throw new RuntimeException('انتقال فایل روسی انجام نشد.');
        }
        $directories = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($oldDirectory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($directories as $directory) {
            if ($directory->isDir() && !@rmdir($directory->getPathname())) throw new RuntimeException('پاک‌سازی پوشه‌های خالی روسی انجام نشد.');
        }
        if (is_dir($oldDirectory) && !@rmdir($oldDirectory)) throw new RuntimeException('حذف پوشه قدیمی روسی انجام نشد.');
    }
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        foreach ($tables as $table => $columns) {
            if (!isset($available[$table])) continue;
            foreach ($columns as $column) {
                if (!in_array($column, $available[$table], true)) continue;
                if ($column === 'locale') {
                    $pdo->exec("UPDATE " . $table . " SET locale = 'ru' WHERE locale = 'ru-RU'");
                } else {
                    $pdo->exec("UPDATE " . $table . " SET " . $column . " = REPLACE(" . $column . ", 'published/ru-RU/', 'published/ru/') WHERE " . $column . " LIKE 'published/ru-RU/%'");
                }
            }
        }
        if ($hasLegacyRow) {
            $pdo->exec("UPDATE mod_multilingual_languages SET locale = 'ru', url_prefix = 'ru' WHERE locale = 'ru-RU'");
        }
        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    return $hasLegacyRow;
}

function cms_multilingual_seed_supported_languages(PDO $pdo): int
{
    cms_multilingual_migrate_legacy_russian_locale($pdo);
    $languages = [
        ['locale' => 'zh-CN', 'url_prefix' => 'zh', 'native_name' => '中文', 'english_name' => 'Chinese', 'direction' => 'ltr'],
        ['locale' => 'ar', 'url_prefix' => 'ar', 'native_name' => 'العربية', 'english_name' => 'Arabic', 'direction' => 'rtl'],
        ['locale' => 'fr-FR', 'url_prefix' => 'fr', 'native_name' => 'Français', 'english_name' => 'French', 'direction' => 'ltr'],
        ['locale' => 'en', 'url_prefix' => 'en', 'native_name' => 'English', 'english_name' => 'English', 'direction' => 'ltr'],
        ['locale' => 'ru', 'url_prefix' => 'ru', 'native_name' => 'Русский', 'english_name' => 'Russian', 'direction' => 'ltr'],
        ['locale' => 'tr-TR', 'url_prefix' => 'tr', 'native_name' => 'Türkçe', 'english_name' => 'Turkish', 'direction' => 'ltr'],
    ];
    $insert = $pdo->prepare(
        'INSERT IGNORE INTO mod_multilingual_languages
            (locale, url_prefix, native_name, english_name, direction, is_source, is_enabled)
         VALUES (:locale, :url_prefix, :native_name, :english_name, :direction, 0, 0)'
    );
    $inserted = 0;
    foreach ($languages as $language) {
        $insert->execute($language);
        $inserted += $insert->rowCount();
    }
    return $inserted;
}

function cms_multilingual_languages(PDO $pdo): array
{
    $statement = $pdo->query(
        "SELECT locale, url_prefix, native_name, english_name, direction, robots, is_source, is_enabled, is_public_ready
         FROM mod_multilingual_languages
         ORDER BY is_source DESC,
           CASE locale
             WHEN 'zh-CN' THEN 1 WHEN 'ar' THEN 2 WHEN 'fr-FR' THEN 3
             WHEN 'en' THEN 4 WHEN 'ru' THEN 5 WHEN 'tr-TR' THEN 6
             ELSE 7
           END,
           native_name ASC"
    );
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}


/** Resolve the public URL prefix independently from the locale identifier. */
function cms_multilingual_language_prefix(PDO $pdo, string $locale): string
{
    if ($locale === 'fa') return '';
    static $cache = [];
    $cacheKey = spl_object_id($pdo) . ':' . $locale;
    if (array_key_exists($cacheKey, $cache)) return $cache[$cacheKey];
    $statement = $pdo->prepare(
        'SELECT url_prefix FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 LIMIT 1'
    );
    $statement->execute(['locale' => $locale]);
    $prefix = $statement->fetchColumn();
    if (!is_string($prefix) || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $prefix) !== 1) {
        throw new RuntimeException('پیشوند URL زبان مقصد تنظیم نشده یا معتبر نیست.');
    }
    return $cache[$cacheKey] = $prefix;
}

/** Keep old translated category archive URLs alive after a translated category slug changes. */
function cms_multilingual_record_category_slug_change(PDO $pdo, string $locale, int $categoryId, string $oldSlug, string $newSlug): void
{
    if ($categoryId < 1 || $oldSlug === $newSlug
        || !cms_multilingual_slug_is_valid($oldSlug) || !cms_multilingual_slug_is_valid($newSlug)) return;
    $prefix = cms_multilingual_language_prefix($pdo, $locale);
    if ($prefix === '') throw new InvalidArgumentException('پیشوند زبان مقصد برای دسته ترجمه‌شده معتبر نیست.');
    $oldBase = '/' . $prefix . '/blog/category/' . $oldSlug;
    $newBase = '/' . $prefix . '/articles/category/' . $newSlug;
    $count = $pdo->prepare(
        "SELECT COUNT(*) FROM mod_multilingual_entries
         WHERE locale = :locale AND content_type = 'article' AND status = 'published' AND category_id = :category_id"
    );
    $count->execute(['locale' => $locale, 'category_id' => $categoryId]);
    $pages = max(1, (int) ceil((int) $count->fetchColumn() / 12));
    cms_redirect_rule_save($oldBase, $newBase, 301, true);
    for ($page = 2; $page <= $pages; $page++) {
        cms_redirect_rule_save($oldBase . '/page/' . $page, $newBase . '/page/' . $page, 301, true);
    }
}

/** Validate a public content slug, including Unicode letters used by Persian and Arabic. */
function cms_multilingual_slug_is_valid(string $slug): bool
{
    return strlen($slug) <= 190
        && preg_match('/\\A[\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*\\z/uD', $slug) === 1;
}

/** Ensure a translated public slug uses the writing system expected for its locale. */
function cms_multilingual_slug_is_valid_for_locale(string $slug, string $locale): bool
{
    if (!cms_multilingual_slug_is_valid($slug)
        || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1) {
        return false;
    }
    $baseLocale = strtolower(explode('-', $locale)[0]);
    if ($baseLocale === 'en') {
        return preg_match('/\\A[\\p{Latin}0-9]+(?:-[\\p{Latin}0-9]+)*\\z/uD', $slug) === 1;
    }
    if ($baseLocale === 'ru') {
        return preg_match('/\\A[\\p{Cyrillic}\\p{Latin}0-9]+(?:-[\\p{Cyrillic}\\p{Latin}0-9]+)*\\z/uD', $slug) === 1;
    }
    if ($baseLocale === 'ar') {
        return preg_match('/\\A[\\p{Arabic}\\p{Latin}0-9]+(?:-[\\p{Arabic}\\p{Latin}0-9]+)*\\z/uD', $slug) === 1
            && preg_match('/[پچژگک‌یۀ]/u', $slug) !== 1;
    }
    return true;
}

/** Build canonical public paths: pages use the locale root; articles use /article/. */
function cms_multilingual_content_url_path(string $prefix, string $contentType, string $slug): string
{
    if (!in_array($contentType, ['page', 'article'], true) || !cms_multilingual_slug_is_valid($slug)
        || ($prefix !== '' && (strlen($prefix) > 35
            || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $prefix) !== 1))) {
        throw new InvalidArgumentException('مسیر محتوای چندزبانه معتبر نیست.');
    }
    $path = $prefix !== '' ? trim($prefix, '/') . '/' : '';
    if ($contentType === 'article') $path .= 'article/';
    return $path . rawurlencode($slug) . '/';
}

/** Return the canonical on-disk HTML artifact path for a page or article. */
function cms_multilingual_content_html_path(string $locale, string $contentType, string $slug): string
{
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
        || !in_array($contentType, ['page', 'article'], true)
        || !cms_multilingual_slug_is_valid($slug)) {
        throw new InvalidArgumentException('مسیر فایل HTML محتوای چندزبانه معتبر نیست.');
    }
    return 'published/' . $locale . '/'
        . ($contentType === 'article' ? 'article/' : '')
        . $slug . '/index.html';
}

/**
 * Read the stable source-content identity embedded in a full HTML document.
 * The identity is deliberately independent of the Persian or translated slug.
 */
/**
 * Add stable source IDs to existing Persian page HTML without loading private JSON.
 */
function cms_multilingual_embed_source_identity_markers(PDO $pdo): int
{
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت برای ثبت شناسه صفحات در دسترس نیست.');
    $pathsBySource = [];
    $outputs = $pdo->query(
        "SELECT source_content_id, html_path FROM mod_multilingual_source_outputs
         WHERE output_key LIKE 'entry:%' AND source_content_id IS NOT NULL"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($outputs as $output) {
        $id = strtoupper((string) ($output['source_content_id'] ?? ''));
        $relative = str_replace('\\', '/', (string) ($output['html_path'] ?? ''));
        if (preg_match('/\A[A-Z0-9]{26}\z/D', $id) !== 1
            || preg_match('/\Apublished\/fa\/(?:article\/)?[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\/index\.html\z/uD', $relative) !== 1) {
            continue;
        }
        $pathsBySource[$id] = $relative;
    }
    $contentRows = $pdo->query(
        "SELECT public_id, content_type, slug FROM content_items WHERE status = 'published'"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($contentRows as $row) {
        $id = strtoupper((string) ($row['public_id'] ?? ''));
        if (preg_match('/\A[A-Z0-9]{26}\z/D', $id) !== 1 || isset($pathsBySource[$id])) continue;
        try {
            $pathsBySource[$id] = cms_multilingual_content_html_path(
                'fa',
                (string) ($row['content_type'] ?? ''),
                (string) ($row['slug'] ?? '')
            );
        } catch (Throwable) {
            continue;
        }
    }

    $updated = 0;
    $updateOutput = $pdo->prepare(
        'UPDATE mod_multilingual_source_outputs SET html_hash = :html_hash
         WHERE output_key = :output_key AND source_content_id = :source_id'
    );
    foreach ($pathsBySource as $sourceId => $relative) {
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (is_link($path) || !is_file($path)) continue;
        $realPath = realpath($path);
        if (!is_string($realPath) || !cms_multilingual_path_within($realPath, $root)) {
            throw new RuntimeException('مسیر HTML فارسی برای ثبت شناسه خارج از فضای مجاز است.');
        }
        $html = @file_get_contents($realPath);
        if (!is_string($html) || $html === '' || strlen($html) > 33554432 || preg_match('//u', $html) !== 1) {
            throw new RuntimeException('خواندن HTML فارسی برای ثبت شناسه صفحه ناموفق بود.');
        }
        if (cms_multilingual_html_source_identity($html) === $sourceId) continue;
        $rootCount = 0;
        $nextHtml = preg_replace_callback(
            '~<html\b([^>]*)>~i',
            static function (array $match) use ($sourceId): string {
                $attributes = preg_replace(
                    "/\s+data-cms-source-id\s*=\s*(?:\"[^\"]*\"|'[^']*'|[^\s>]+)/i",
                    '',
                    (string) $match[1]
                );
                return '<html' . (is_string($attributes) ? $attributes : (string) $match[1])
                    . ' data-cms-source-id="' . $sourceId . '">';
            },
            $html,
            1,
            $rootCount
        );
        if (!is_string($nextHtml) || $rootCount !== 1) {
            throw new RuntimeException('عنصر html برای ثبت شناسه ثابت صفحه پیدا نشد.');
        }
        $temporary = $realPath . '.identity.' . bin2hex(random_bytes(8));
        $written = @file_put_contents($temporary, $nextHtml, LOCK_EX);
        if ($written !== strlen($nextHtml) || !@rename($temporary, $realPath)) {
            @unlink($temporary);
            throw new RuntimeException('ثبت اتمیک شناسه ثابت صفحه در HTML فارسی ناموفق بود.');
        }
        $updateOutput->execute([
            'html_hash' => hash('sha256', $nextHtml),
            'output_key' => 'entry:' . $sourceId,
            'source_id' => $sourceId,
        ]);
        $updated++;
    }
    return $updated;
}

function cms_multilingual_embed_html_source_identity(string $html, string $sourceId): string
{
    if (preg_match('/\\A[A-Z0-9]{26}\\z/D', $sourceId) !== 1
        || $html === '' || strlen($html) > 33554432 || preg_match('//u', $html) !== 1) {
        throw new InvalidArgumentException('شناسه یا سند HTML برای ثبت هویت صفحه معتبر نیست.');
    }
    $rootCount = 0;
    $updated = preg_replace_callback(
        '~<html\\b([^>]*)>~i',
        static function (array $match) use ($sourceId): string {
            $attributes = preg_replace(
                "/\\s+data-cms-source-id\\s*=\\s*(?:\\\"[^\\\"]*\\\"|'[^']*'|[^\\s>]+)/i",
                '',
                (string) $match[1]
            );
            return '<html' . (is_string($attributes) ? $attributes : (string) $match[1])
                . ' data-cms-source-id="' . $sourceId . '">';
        },
        $html,
        1,
        $rootCount
    );
    if (!is_string($updated) || $rootCount !== 1) {
        throw new RuntimeException('عنصر html برای ثبت شناسه ثابت صفحه پیدا نشد.');
    }
    return $updated;
}

function cms_multilingual_html_source_identity(string $html): ?string
{
    if ($html === '' || strlen($html) > 33554432
        || preg_match("~<html\\b[^>]*\\bdata-cms-source-id\\s*=\\s*([\"'])([A-Z0-9]{26})\\1~i", $html, $matches) !== 1) {
        return null;
    }
    return strtoupper($matches[2]);
}

/**
 * Resolve a Persian file to its established translated path. Stable page identity
 * may change the filename or page directory; files without that identity (blog,
 * shared chrome, assets and other shared structures) always retain their exact path.
 */
function cms_multilingual_mirror_destination_relative_path(
    string $sourceRelativePath,
    ?string $identity,
    array $identityPaths,
    array $preferredPaths
): string {
    if ($sourceRelativePath === '' || str_starts_with($sourceRelativePath, '/')
        || preg_match('~(?:^|/)\\.\\.(?:/|$)|\\\\~', $sourceRelativePath) === 1) {
        throw new InvalidArgumentException('مسیر نسبی فایل فارسی برای همسان‌سازی معتبر نیست.');
    }
    if ($identity === null || !isset($identityPaths[$identity]) || !is_array($identityPaths[$identity])) {
        return $sourceRelativePath;
    }
    $candidates = [];
    foreach ($identityPaths[$identity] as $candidate) {
        if (!is_string($candidate) || $candidate === '' || str_starts_with($candidate, '/')
            || preg_match('~(?:^|/)\\.\\.(?:/|$)|\\\\~', $candidate) === 1) continue;
        $candidates[] = $candidate;
    }
    if ($candidates === []) return $sourceRelativePath;
    $preferred = $preferredPaths[$identity] ?? null;
    if (is_string($preferred) && in_array($preferred, $candidates, true)) return $preferred;
    foreach ($candidates as $candidate) {
        if ($candidate !== $sourceRelativePath) return $candidate;
    }
    return $candidates[0];
}

/**
 * Rewrite only locale-specific document metadata after the Persian HTML is mirrored.
 * Content and SEO copy remain untouched; URL paths follow the actual mirrored filename.
 */
/** Build SEO tags from the canonical keyword and featured-image descriptor. */
function cms_multilingual_featured_image_metadata(?array $featuredImage, string $siteOrigin): array
{
    $result = ['head' => '', 'url' => '', 'alt' => ''];
    if (!is_array($featuredImage)) return $result;
    $id = $featuredImage['id'] ?? null;
    $url = $featuredImage['url'] ?? null;
    $alt = $featuredImage['alt_text'] ?? '';
    if (!is_string($id) || preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $id) !== 1
        || !is_string($url) || $url === '' || !is_string($alt) || strlen($alt) > 500
        || preg_match('//u', $alt) !== 1) return $result;
    $validUrl = function_exists('cms_content_render_image_url_is_valid')
        ? cms_content_render_image_url_is_valid($url)
        : (str_starts_with($url, '/') && !str_starts_with($url, '//')
            && preg_match('~(?:^|/)\\.\\.(?:/|$)|[\\x00-\\x20\\x7f]~', $url) !== 1);
    if (!$validUrl) return $result;
    if (str_starts_with($url, '/')) {
        if ($siteOrigin === '') return $result;
        $url = rtrim($siteOrigin, '/') . $url;
    } elseif (!str_starts_with(strtolower($url), 'https://')) {
        return $result;
    }
    $escapedUrl = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedAlt = htmlspecialchars($alt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $result['url'] = $url;
    $result['alt'] = $alt;
    $result['head'] = '<meta property="og:image" content="' . $escapedUrl . '">'
        . '<meta property="og:image:alt" content="' . $escapedAlt . '">'
        . '<meta name="twitter:image" content="' . $escapedUrl . '">'
        . '<meta name="twitter:image:alt" content="' . $escapedAlt . '">';
    return $result;
}

/** Remove only the runtime chatbot widget; user-authored chatbot trigger links remain intact. */
function cms_multilingual_strip_chatbot_runtime_widget(string $html): string
{
    $html = preg_replace(
        '~<div\\b(?=[^>]*\\bid\\s*=\\s*"kaveh-chat-root")[^>]*>.*?</section>\\s*</div>~is',
        '',
        $html,
        1
    ) ?? $html;
    $html = preg_replace(
        '~<script\\b(?=[^>]*\\bsrc\\s*=\\s*"[^"]*/modules/chatbot/public\\.php\\?[^"]*asset=js[^"]*")[^>]*>\\s*</script>~i',
        '',
        $html
    ) ?? $html;
    $html = preg_replace(
        '~<link\\b(?=[^>]*\\bhref\\s*=\\s*"[^"]*/modules/chatbot/public\\.php\\?[^"]*asset=css[^"]*")[^>]*>~i',
        '',
        $html
    ) ?? $html;
    return $html;
}
function cms_multilingual_rewrite_mirrored_document_locale(
    string $html,
    string $locale,
    string $relativePath,
    string $urlPrefix,
    string $siteOrigin
): string {
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
        || $relativePath === '' || str_starts_with($relativePath, '/')
        || preg_match('~(?:^|/)\\.\\.(?:/|$)|\\\\~', $relativePath) === 1
        || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $urlPrefix) !== 1) {
        throw new InvalidArgumentException('اطلاعات زبان یا مسیر HTML مقصد برای تنظیم metadata معتبر نیست.');
    }
    if (preg_match('~<html\\b[^>]*>~i', $html, $rootMatch, PREG_OFFSET_CAPTURE) !== 1) return $html;

    $direction = cms_multilingual_locale_direction($locale);
    $rootTag = $rootMatch[0][0];
    $rootTag = preg_replace('/\s+lang\s*=\s*"[^"]*"/i', '', $rootTag) ?? $rootTag;
    $rootTag = preg_replace('/\s+dir\s*=\s*"[^"]*"/i', '', $rootTag) ?? $rootTag;
    $rootTag = preg_replace('/\\s*\\/>$/', '>', $rootTag) ?? $rootTag;
    $rootTag = substr($rootTag, 0, -1) . ' lang="' . htmlspecialchars($locale, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '" dir="' . $direction . '">';
    $html = substr_replace($html, $rootTag, $rootMatch[0][1], strlen($rootMatch[0][0]));

    $segments = explode('/', $relativePath);
    if (strtolower((string) end($segments)) === 'index.html') {
        array_pop($segments);
        $path = '/' . $urlPrefix . '/' . implode('/', array_map('rawurlencode', $segments));
        $path = rtrim($path, '/') . '/';
    } else {
        $path = '/' . $urlPrefix . '/' . implode('/', array_map('rawurlencode', $segments));
    }
    $canonical = rtrim($siteOrigin, '/') . $path;
    if ($siteOrigin === '') $canonical = $path;
    $escapedCanonical = htmlspecialchars($canonical, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $canonicalCount = 0;
    $html = preg_replace_callback(
        '~<link\b(?=[^>]*\brel\s*=\s*"canonical")[^>]*>~i',
        static function (array $match) use ($escapedCanonical, &$canonicalCount): string {
            $canonicalCount++;
            return preg_replace('/\bhref\s*=\s*"[^"]*"/i',
                'href="' . $escapedCanonical . '"', $match[0], 1) ?? $match[0];
        },
        $html,
        1
    ) ?? $html;
    if ($canonicalCount === 0) {
        $html = preg_replace('~</head>~i', '<link rel="canonical" href="' . $escapedCanonical . '"></head>', $html, 1) ?? $html;
    }
    $html = preg_replace_callback(
        '~<meta\b(?=[^>]*\bproperty\s*=\s*"og:url")[^>]*>~i',
        static fn (array $match): string => preg_replace('/\bcontent\s*=\s*"[^"]*"/i',
            'content="' . $escapedCanonical . '"', $match[0], 1) ?? $match[0],
        $html,
        1
    ) ?? $html;
    $html = preg_replace_callback(
        '~<meta\b(?=[^>]*\bproperty\s*=\s*"og:locale")[^>]*>~i',
        static fn (array $match): string => preg_replace('/\bcontent\s*=\s*"[^"]*"/i',
            'content="' . htmlspecialchars(str_replace('-', '_', $locale), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"',
            $match[0], 1) ?? $match[0],
        $html,
        1
    ) ?? $html;
    // Keep structured page language metadata in sync with the copied document.
    // This is metadata-only: titles, descriptions, body text and all markup remain untouched.
    $html = preg_replace_callback(
        '~(<script\b(?=[^>]*\btype\s*=\s*["\']application/ld\+json["\'])[^>]*>)(.*?)(</script\s*>)~is',
        static function (array $match) use ($locale, $canonical): string {
            try {
                $payload = json_decode($match[2], true, 64, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return $match[0];
            }
            if (!is_array($payload)) return $match[0];
            $rewriteStructuredMetadata = static function (&$node) use (&$rewriteStructuredMetadata, $locale, $canonical): void {
                if (!is_array($node)) return;
                $types = $node['@type'] ?? [];
                $types = is_array($types) ? $types : [$types];
                $pageTypes = ['webpage', 'article', 'blogposting', 'newsarticle', 'product',
                    'collectionpage', 'itempage', 'aboutpage', 'contactpage'];
                $isPageNode = false;
                foreach ($types as $type) {
                    if (is_string($type) && in_array(strtolower($type), $pageTypes, true)) {
                        $isPageNode = true;
                        break;
                    }
                }
                foreach ($node as $key => &$value) {
                    $normalizedKey = strtolower((string) $key);
                    if ($normalizedKey === 'inlanguage'
                        && is_string($value) && in_array(strtolower($value), ['fa', 'fa-ir'], true)) {
                        $value = $locale;
                    } elseif ($normalizedKey === 'url' && $isPageNode && is_string($value)) {
                        $value = $canonical;
                    } elseif (is_array($value)) {
                        $rewriteStructuredMetadata($value);
                    }
                }
                unset($value);
            };
            $rewriteStructuredMetadata($payload);
            $json = json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            );
            return is_string($json) ? $match[1] . $json . $match[3] : $match[0];
        },
        $html
    ) ?? $html;
    return $html;
}

/**
 * Prepare one mirrored HTML file without destroying translator-owned content.
 * Existing destination HTML is authoritative; only missing files receive a
 * fresh Persian source copy. Locale metadata is normalized in either case.
 */
function cms_multilingual_prepare_mirrored_html(
    string $sourceHtml,
    ?string $existingHtml,
    string $locale,
    string $relativePath,
    string $urlPrefix,
    string $siteOrigin
): string {
    $html = $sourceHtml;
    if ($existingHtml !== null) {
        if (strlen($existingHtml) > 33554432 || preg_match('//u', $existingHtml) !== 1) {
            throw new RuntimeException('HTML موجود زبان مقصد برای حفظ ترجمه معتبر نیست.');
        }
        $sourceIdentity = cms_multilingual_html_source_identity($sourceHtml);
        $existingIdentity = cms_multilingual_html_source_identity($existingHtml);
        if ($sourceIdentity !== null && $existingIdentity !== null
            && !hash_equals($sourceIdentity, $existingIdentity)) {
            throw new RuntimeException('شناسه صفحه در HTML مقصد با منبع فارسی متفاوت است؛ برای جلوگیری از حذف ترجمه همگام‌سازی متوقف شد.');
        }
        $html = $sourceIdentity !== null && $existingIdentity === null
            ? cms_multilingual_embed_html_source_identity($existingHtml, $sourceIdentity)
            : $existingHtml;
        $html = cms_multilingual_strip_chatbot_runtime_widget($html);
    } else {
        $html = cms_multilingual_strip_chatbot_runtime_widget($sourceHtml);
    }
    $assetService = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'assets.php';
    if (!function_exists('cms_asset_version_html') && !is_link($assetService) && is_file($assetService)) {
        require_once $assetService;
    }
    $html = cms_multilingual_rewrite_mirrored_document_locale(
        $html,
        $locale,
        $relativePath,
        $urlPrefix,
        $siteOrigin
    );
    if (function_exists('cms_asset_version_html') && defined('CMS_BASE_PATH') && defined('CMS_VERSION')) {
        $html = cms_asset_version_html($html);
    }
    return $html;
}

/**
 * Mirror Persian public files to enabled locales. For page/article HTML, match
 * the destination by its stable source ID before falling back to the Persian
 * relative path. Shared structures such as blog/, articles/ and _shared/ keep
 * their original directory names because they have no page identity.
 */
function cms_multilingual_sync_source_tree_to_enabled_locales(PDO $pdo): array
{
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    // Existing installations may still have Persian HTML generated before stable
    // source IDs were introduced. Embed those IDs before indexing translated files
    // so destination matching works even when the translated slug is different.
    cms_multilingual_embed_source_identity_markers($pdo);
    $source = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'fa';
    if (is_link($source) || !is_dir($source) || !cms_multilingual_path_within(realpath($source) ?: '', $root)) {
        throw new RuntimeException('پوشه خروجی فارسی برای همگام‌سازی معتبر نیست.');
    }
    $pageIdentityMapPath = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'locale-page-map.html';
    if (is_link($pageIdentityMapPath)) throw new RuntimeException('نقشه هویت صفحات چندزبانه symlink است.');
    if (is_file($pageIdentityMapPath) && !@unlink($pageIdentityMapPath)) {
        throw new RuntimeException('نقشه قبلی هویت صفحات چندزبانه پاک نشد.');
    }
    $pageIdentityRoutes = [];
    $sourceIdentityIterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($sourceIdentityIterator as $sourceIdentityEntry) {
        $sourceIdentityPath = $sourceIdentityEntry->getPathname();
        if (is_link($sourceIdentityPath) || !$sourceIdentityEntry->isFile()
            || strtolower(pathinfo($sourceIdentityPath, PATHINFO_EXTENSION)) !== 'html') continue;
        $sourceIdentityRelative = str_replace(DIRECTORY_SEPARATOR, '/', substr($sourceIdentityPath, strlen($source) + 1));
        $sourceIdentityTop = explode('/', $sourceIdentityRelative, 2)[0];
        if (in_array($sourceIdentityTop, ['blog', 'articles', '_shared', 'assets', 'media'], true)) continue;
        $sourceIdentityBytes = @file_get_contents($sourceIdentityPath);
        if (!is_string($sourceIdentityBytes)) throw new RuntimeException('خواندن HTML فارسی برای ساخت نقشه هویت صفحات ناموفق بود.');
        $sourceIdentity = cms_multilingual_html_source_identity($sourceIdentityBytes);
        if ($sourceIdentity !== null) $pageIdentityRoutes[$sourceIdentity]['fa'] = $sourceIdentityRelative;
    }
    $locales = $pdo->query(
        "SELECT locale FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale"
    )->fetchAll(PDO::FETCH_COLUMN);
    $synced = [];
    foreach ($locales as $localeValue) {
        $locale = (string) $localeValue;
        if (preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1) continue;
        $target = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $locale;
        if (is_link($target)) throw new RuntimeException('پوشه مقصد زبان نمی‌تواند symlink باشد.');
        if (!is_dir($target) && !@mkdir($target, 0755, true) && !is_dir($target)) {
            throw new RuntimeException('پوشه مقصد زبان ساخته نشد: ' . $locale);
        }
        $targetReal = realpath($target);
        if (!is_string($targetReal) || !cms_multilingual_path_within($targetReal, $root)) {
            throw new RuntimeException('مسیر مقصد زبان خارج از ریشه سایت است.');
        }

        // The translation table maps source identity to its established destination path.
        // Use that mapping to identify older translated files that predate HTML ID markers.
        $preferredPaths = [];
        $preferredIdentityByPath = [];
        $publicPreferredPaths = [];
        $preferredQuery = $pdo->prepare(
            'SELECT e.source_content_id, e.html_path, e.status, l.is_public_ready
             FROM mod_multilingual_entries e
             LEFT JOIN mod_multilingual_languages l ON l.locale = e.locale
             WHERE e.locale = :locale AND e.html_path IS NOT NULL'
        );
        $preferredQuery->execute(['locale' => $locale]);
        foreach ($preferredQuery->fetchAll(PDO::FETCH_ASSOC) as $preferredRow) {
            $sourceIdentity = strtoupper((string) ($preferredRow['source_content_id'] ?? ''));
            $storedPath = str_replace('\\', '/', (string) ($preferredRow['html_path'] ?? ''));
            $prefix = 'published/' . $locale . '/';
            if (preg_match('/\\A[A-Z0-9]{26}\\z/D', $sourceIdentity) !== 1
                || !str_starts_with($storedPath, $prefix)) continue;
            $relativePreferred = substr($storedPath, strlen($prefix));
            $preferredSegments = explode('/', $relativePreferred);
            if ($relativePreferred !== '' && !str_starts_with($relativePreferred, '/')
                && !str_contains($relativePreferred, '\\')
                && !in_array('', $preferredSegments, true)
                && !in_array('.', $preferredSegments, true)
                && !in_array('..', $preferredSegments, true)
                && preg_match('/[\\x00-\\x1f:]/', $relativePreferred) !== 1) {
                $preferredPaths[$sourceIdentity] = $relativePreferred;
                $preferredIdentityByPath[$relativePreferred] = $sourceIdentity;
                if (($preferredRow['status'] ?? '') === 'published'
                    && (int) ($preferredRow['is_public_ready'] ?? 0) === 1) {
                    $publicPreferredPaths[$sourceIdentity] = $relativePreferred;
                }
            }
        }

        // Index translated files by embedded identity, or by their trusted DB path
        // when they were generated before data-cms-source-id was introduced.
        $identityPaths = [];
        $targetIterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($targetReal, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($targetIterator as $targetEntry) {
            $targetPath = $targetEntry->getPathname();
            if (is_link($targetPath) || !$targetEntry->isFile()
                || strtolower(pathinfo($targetPath, PATHINFO_EXTENSION)) !== 'html') continue;
            $targetBytes = @file_get_contents($targetPath);
            if (!is_string($targetBytes)) continue;
            $targetRelative = str_replace(DIRECTORY_SEPARATOR, '/', substr($targetPath, strlen($targetReal) + 1));
            $identity = cms_multilingual_html_source_identity($targetBytes)
                ?? ($preferredIdentityByPath[$targetRelative] ?? null);
            if ($identity !== null) $identityPaths[$identity][] = $targetRelative;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        $chosenByIdentity = [];
        foreach ($iterator as $entry) {
            $sourcePath = $entry->getPathname();
            if (is_link($sourcePath) || !$entry->isFile()) continue;
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($sourcePath, strlen($source) + 1));
            if (!is_string($relative) || $relative === '') continue;
            $sourceBytes = @file_get_contents($sourcePath);
            if (!is_string($sourceBytes) || strlen($sourceBytes) > 33554432) {
                throw new RuntimeException('خواندن فایل فارسی برای همسان‌سازی ناموفق بود.');
            }
            if (strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION)) === 'html') {
                $sourceBytes = cms_multilingual_strip_chatbot_runtime_widget($sourceBytes);
            }
            $topLevelDirectory = explode('/', $relative, 2)[0];
            $isSharedStructure = in_array($topLevelDirectory, ['blog', 'articles', '_shared', 'assets', 'media'], true);
            $identity = !$isSharedStructure && strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION)) === 'html'
                ? cms_multilingual_html_source_identity($sourceBytes) : null;
            $destinationRelative = cms_multilingual_mirror_destination_relative_path(
                $relative,
                $identity,
                $identityPaths,
                $preferredPaths
            );
            $destination = $targetReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $destinationRelative);
            $currentParent = $targetReal;
            foreach (explode('/', $destinationRelative) as $segment) {
                $currentParent .= DIRECTORY_SEPARATOR . $segment;
                if (is_link($currentParent)) throw new RuntimeException('مسیر مقصد همسان‌سازی دارای symlink است.');
            }
            $destinationDirectory = dirname($destination);
            if (!is_dir($destinationDirectory) && !@mkdir($destinationDirectory, 0755, true) && !is_dir($destinationDirectory)) {
                throw new RuntimeException('مسیر فایل همسان زبان ساخته نشد.');
            }
            if (file_exists($destination) && !is_file($destination)) {
                throw new RuntimeException('فایل مقصد همسان‌سازی معتبر نیست.');
            }
            if (strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION)) === 'html') {
                $existingHtml = null;
                if (is_file($destination)) {
                    $existingHtml = @file_get_contents($destination);
                    if (!is_string($existingHtml)) {
                        throw new RuntimeException('خواندن HTML موجود زبان مقصد برای حفظ ترجمه ناموفق بود.');
                    }
                }
                $sourceBytes = cms_multilingual_prepare_mirrored_html(
                    $sourceBytes,
                    $existingHtml,
                    $locale,
                    $destinationRelative,
                    cms_multilingual_language_prefix($pdo, $locale),
                    cms_multilingual_site_origin()
                );
            }
            $temporary = $destination . '.sync.' . bin2hex(random_bytes(8));
            $written = @file_put_contents($temporary, $sourceBytes, LOCK_EX);
            if ($written !== strlen($sourceBytes) || !@rename($temporary, $destination)) {
                @unlink($temporary);
                throw new RuntimeException('کپی اتمیک فایل فارسی به زبان مقصد ناموفق بود.');
            }
            if ($identity !== null) {
                $chosenByIdentity[$identity] = $destinationRelative;
                if (($publicPreferredPaths[$identity] ?? null) === $destinationRelative) {
                    $pageIdentityRoutes[$identity][$locale] = $destinationRelative;
                }
            }
        }

        // Remove duplicate stale copies of the same source page only. Never
        // delete locale-owned files or shared archive folders such as blog/.
        foreach ($chosenByIdentity as $identity => $chosenRelative) {
            $chosenPath = $targetReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $chosenRelative);
            $chosenBytes = is_file($chosenPath) && !is_link($chosenPath) ? @file_get_contents($chosenPath) : false;
            if (!is_string($chosenBytes)) continue;
            foreach ($identityPaths[$identity] ?? [] as $candidate) {
                if ($candidate === $chosenRelative) continue;
                $duplicate = $targetReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $candidate);
                if (is_link($duplicate) || !is_file($duplicate)) continue;
                $duplicateBytes = @file_get_contents($duplicate);
                if (!is_string($duplicateBytes) || cms_multilingual_html_source_identity($duplicateBytes) !== $identity) continue;
                // Two files can share a source ID and still contain different
                // translated text. Delete only byte-identical duplicates.
                if (!hash_equals(hash('sha256', $chosenBytes), hash('sha256', $duplicateBytes))) {
                    error_log('Multilingual mirror kept a non-identical duplicate translation for ' . $locale . ': ' . $candidate);
                    continue;
                }
                if (!@unlink($duplicate)) throw new RuntimeException('حذف نسخه تکراری یک صفحه از پوشه زبان ناموفق بود.');
                $duplicateParent = dirname($duplicate);
                if (is_dir($duplicateParent) && !is_link($duplicateParent)) @rmdir($duplicateParent);
            }
        }
        $synced[] = $locale;
    }
    $pageIdentityPayload = ['schema' => 1, 'pages' => $pageIdentityRoutes];
    $pageIdentityJson = json_encode($pageIdentityPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($pageIdentityJson) > 8_388_608) {
        throw new RuntimeException('نقشه هویت صفحات چندزبانه از اندازه مجاز عبور کرده است.');
    }
    $publishedDirectory = cms_multilingual_ensure_directory($root, ['published']);
    cms_multilingual_write_html($publishedDirectory, 'locale-page-map.html', $pageIdentityJson);
    return $synced;
}
/** Stable same-name HTML file used as the editable translation artifact in each locale folder. */
function cms_multilingual_content_translation_file_path(string $locale, string $contentType, string $slug): string
{
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
        || !in_array($contentType, ['page', 'article'], true)
        || !cms_multilingual_slug_is_valid($slug)) {
        throw new InvalidArgumentException('مسیر فایل ترجمهٔ چندزبانه معتبر نیست.');
    }
    return 'published/' . $locale . '/'
        . ($contentType === 'article' ? 'article/' : '')
        . $slug . '.html';
}

/** Verify every currently registered shared string has a valid approved translation. */
function cms_multilingual_shared_translations_complete(PDO $pdo, string $locale): bool
{
    if ($locale === 'fa') return true;
    $sources = cms_multilingual_shared_sources($pdo);
    if ($sources === []) return true;
    $statement = $pdo->prepare(
        "SELECT component_key, source_hash, translation, status
         FROM mod_multilingual_shared WHERE locale = :locale"
    );
    $statement->execute(['locale' => $locale]);
    $translations = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $translations[(string) $row['component_key']] = $row;
    }
    foreach ($sources as $source) {
        $key = (string) ($source['key'] ?? '');
        $value = (string) ($source['source'] ?? '');
        $row = $translations[$key] ?? null;
        if (!is_array($row) || ($row['status'] ?? '') !== 'approved'
            || !is_string($row['source_hash'] ?? null)
            || !hash_equals(hash('sha256', $value), (string) $row['source_hash'])
            || !is_string($row['translation'] ?? null)
            || trim((string) $row['translation']) === '') {
            return false;
        }
        try {
            cms_multilingual_assert_target_html_localized((string) $row['translation'], $locale);
        } catch (Throwable) {
            return false;
        }
        if (cms_multilingual_translation_is_source_copy($value, (string) $row['translation'], $locale)
            || !cms_multilingual_translation_preserves_protected_tokens($value, (string) $row['translation'], $locale)) {
            return false;
        }
    }
    return true;
}

/** Return every missing, stale or invalid shared translation for one target locale. */
function cms_multilingual_shared_translation_review_from_rows(array $sources, array $translationRows, string $locale): array
{
    if (!cms_multilingual_locale_is_valid_target($locale)) {
        throw new InvalidArgumentException('زبان مقصد برای بررسی ترجمه مشترک معتبر نیست.');
    }
    $translations = [];
    foreach ($translationRows as $row) {
        if (!is_array($row) || !is_string($row['component_key'] ?? null)) continue;
        $translations[(string) $row['component_key']] = $row;
    }
    $reviews = [];
    foreach ($sources as $source) {
        if (!is_array($source)) continue;
        $key = is_string($source['key'] ?? null) ? (string) $source['key'] : '';
        $value = is_string($source['source'] ?? null) ? (string) $source['source'] : '';
        if ($key === '' || $value === '' || !cms_multilingual_shared_key_is_registered($key)) continue;
        $sourceHash = hash('sha256', $value);
        $row = $translations[$key] ?? null;
        $translation = is_array($row) && is_string($row['translation'] ?? null)
            ? (string) $row['translation'] : '';
        $reason = '';
        if (!is_array($row)) {
            $reason = 'missing';
        } elseif (!is_string($row['source_hash'] ?? null)
            || !hash_equals($sourceHash, (string) $row['source_hash'])) {
            $reason = 'source-changed';
        } elseif (($row['status'] ?? '') !== 'approved') {
            $reason = 'not-approved';
        } elseif (trim($translation) === '') {
            $reason = 'empty';
        } else {
            try {
                cms_multilingual_assert_target_html_localized($translation, $locale);
            } catch (Throwable) {
                $reason = 'invalid-language-or-digits';
            }
            if ($reason === '' && cms_multilingual_translation_is_source_copy($value, $translation, $locale)) {
                $reason = 'source-copy';
            }
            if ($reason === '' && !cms_multilingual_translation_preserves_protected_tokens($value, $translation, $locale)) {
                $reason = 'protected-token-mismatch';
            }
        }
        if ($reason !== '') {
            $reviews[] = [
                'component_key' => $key,
                'source' => $value,
                'source_hash' => $sourceHash,
                'translation' => $translation,
                'reason' => $reason,
            ];
        }
    }
    return $reviews;
}

/** Load the current shared-translation review list for one enabled target locale. */
function cms_multilingual_shared_translation_review(PDO $pdo, string $locale): array
{
    if (!cms_multilingual_locale_is_valid_target($locale)) {
        throw new InvalidArgumentException('زبان مقصد برای بررسی ترجمه مشترک معتبر نیست.');
    }
    $enabled = $pdo->prepare(
        'SELECT 1 FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 LIMIT 1'
    );
    $enabled->execute(['locale' => $locale]);
    if ($enabled->fetchColumn() === false) return [];
    $statement = $pdo->prepare(
        'SELECT component_key, source_hash, translation, status FROM mod_multilingual_shared WHERE locale = :locale'
    );
    $statement->execute(['locale' => $locale]);
    return cms_multilingual_shared_translation_review_from_rows(
        cms_multilingual_shared_sources($pdo),
        $statement->fetchAll(PDO::FETCH_ASSOC),
        $locale
    );
}

/** Summarize only current translation work and public-output jobs for the language settings panel. */
function cms_multilingual_locale_queue_status(PDO $pdo): array
{
    $locales = $pdo->query(
        'SELECT locale, is_enabled, is_public_ready FROM mod_multilingual_languages
         WHERE is_source = 0 ORDER BY locale'
    )->fetchAll(PDO::FETCH_ASSOC);
    $status = [];
    foreach ($locales as $row) {
        $locale = (string) $row['locale'];
        $status[$locale] = [
            'is_enabled' => (int) $row['is_enabled'] === 1,
            'is_public_ready' => (int) $row['is_public_ready'] === 1,
            'build_pending' => 0,
            'build_processing' => 0,
            'build_failed' => 0,
        ];
    }
    if ($status === []) return $status;
    $builds = $pdo->query(
        "SELECT locale,
            SUM(status = 'pending') AS pending_count,
            SUM(status = 'processing') AS processing_count,
            SUM(status = 'failed') AS failed_count
         FROM mod_multilingual_build_queue
         WHERE status IN ('pending','processing','failed')
         GROUP BY locale"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($builds as $row) {
        $locale = (string) $row['locale'];
        if (!isset($status[$locale])) continue;
        $status[$locale]['build_pending'] = (int) $row['pending_count'];
        $status[$locale]['build_processing'] = (int) $row['processing_count'];
        $status[$locale]['build_failed'] = (int) $row['failed_count'];
    }
    return $status;
}

/**
 * Rebuild and validate the current locale-specific shared header/footer before
 * a locale is exposed. Mirrored Persian fragments are never accepted as a
 * substitute for the current approved shared translations.
 */
function cms_multilingual_locale_shared_html_is_complete(PDO $pdo, string $locale): bool
{
    if ($locale === 'fa'
        || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1) {
        return false;
    }

    try {
        $built = cms_multilingual_build_shared_chrome($pdo, $locale, true);
        if (!is_array($built) || ($built['status'] ?? null) === 'needs_translation') return false;
        $expectedPaths = [
            'published/' . $locale . '/_shared/header.html',
            'published/' . $locale . '/_shared/footer.html',
        ];
        if (array_values($built) !== $expectedPaths) return false;

        $root = realpath(dirname(__DIR__, 2));
        if ($root === false) return false;
        $publishedRoot = $root . DIRECTORY_SEPARATOR . 'published';
        $localeRoot = $publishedRoot . DIRECTORY_SEPARATOR . $locale;
        if (is_link($publishedRoot) || is_link($localeRoot) || !is_dir($localeRoot)) return false;
        $publishedReal = realpath($publishedRoot);
        $localeReal = realpath($localeRoot);
        if (!is_string($publishedReal) || !is_string($localeReal)
            || !cms_multilingual_path_within($localeReal, $publishedReal)) return false;

        foreach (['header.html' => 'header', 'footer.html' => 'footer'] as $filename => $tag) {
            $file = $localeRoot . DIRECTORY_SEPARATOR . '_shared' . DIRECTORY_SEPARATOR . $filename;
            if (is_link($file) || !is_file($file) || !is_readable($file) || filesize($file) > 1_048_576) return false;
            $realFile = realpath($file);
            if (!is_string($realFile) || !cms_multilingual_path_within($realFile, $localeReal)) return false;
            $html = file_get_contents($realFile);
            if (!is_string($html) || $html === '' || preg_match('//u', $html) !== 1
                || preg_match('~<' . $tag . '\b~i', $html) !== 1) return false;
            cms_multilingual_assert_target_html_localized($html, $locale);
        }
        return true;
    } catch (Throwable $exception) {
        error_log('Multilingual shared HTML readiness check failed for ' . $locale . ': ' . get_class($exception));
        return false;
    }
}

/**
 * Verify the actual published HTML files before a locale can be exposed publicly.
 * Database approval alone is insufficient: source-tree mirroring may preserve an
 * older Persian placeholder at a translated destination path.
 */
function cms_multilingual_locale_public_html_is_complete(PDO $pdo, string $locale): bool
{
    if ($locale === 'fa'
        || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1) {
        return false;
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) return false;
    $publishedRoot = $root . DIRECTORY_SEPARATOR . 'published';
    $localeRootPath = $publishedRoot . DIRECTORY_SEPARATOR . $locale;
    if (is_link($publishedRoot) || is_link($localeRootPath) || !is_dir($localeRootPath)) return false;
    $publishedReal = realpath($publishedRoot);
    $localeReal = realpath($localeRootPath);
    if (!is_string($publishedReal) || !is_string($localeReal)
        || !cms_multilingual_path_within($localeReal, $publishedReal)) return false;

    // Start from every published source item, not from existing translations.
    // An INNER JOIN would silently hide a deleted or missing target row and leave
    // an incomplete locale publicly routable.
    $statement = $pdo->prepare(
        "SELECT c.public_id AS source_content_id, c.content_type AS source_content_type,
                c.source_hash AS current_source_hash,
                e.id AS translation_id, e.content_type AS translated_content_type,
                e.slug AS translated_slug,
                e.html_path, e.html_hash, e.status AS translation_status, e.equivalence_verified,
                e.source_hash AS translated_source_hash, e.source_meta_hash,
                SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, '')), 256) AS current_meta_hash
         FROM content_items c
         LEFT JOIN mod_multilingual_entries e
           ON e.source_content_id = c.public_id AND e.locale = :locale
         WHERE c.status = 'published' AND c.content_type IN ('page','article')
         ORDER BY c.public_id"
    );
    $statement->execute(['locale' => $locale]);
    $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) return true;

    $prefix = 'published/' . $locale . '/';
    $expectedDirection = cms_multilingual_locale_direction($locale);
    foreach ($rows as $row) {
        $sourceId = strtoupper((string) ($row['source_content_id'] ?? ''));
        $contentType = (string) ($row['source_content_type'] ?? '');
        $storedPath = str_replace('\\', '/', (string) ($row['html_path'] ?? ''));
        $translatedSlug = (string) ($row['translated_slug'] ?? '');
        if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $sourceId) !== 1
            || !in_array($contentType, ['page', 'article'], true)
            || !cms_multilingual_slug_is_valid_for_locale($translatedSlug, $locale)
            || !isset($row['translation_id'])
            || (string) ($row['translated_content_type'] ?? '') !== $contentType
            || (string) ($row['translation_status'] ?? '') !== 'published'
            || (int) ($row['equivalence_verified'] ?? 0) !== 1
            || !is_string($row['translated_source_hash'] ?? null)
            || !is_string($row['current_source_hash'] ?? null)
            || !hash_equals((string) $row['current_source_hash'], (string) $row['translated_source_hash'])
            || !is_string($row['source_meta_hash'] ?? null)
            || !is_string($row['current_meta_hash'] ?? null)
            || !hash_equals((string) $row['current_meta_hash'], (string) $row['source_meta_hash'])
            || !str_starts_with($storedPath, $prefix)) return false;
        try {
            $expectedTranslatedPaths = [cms_multilingual_content_html_path($locale, $contentType, $translatedSlug)];
        } catch (Throwable) {
            return false;
        }
        // Accept the former explicit /page/ directory for existing published rows;
        // new page copies use the source tree's current path without that segment.
        if ($contentType === 'page') {
            $expectedTranslatedPaths[] = 'published/' . $locale . '/page/' . $translatedSlug . '/index.html';
        }
        $pathMatchesSlug = false;
        foreach ($expectedTranslatedPaths as $expectedTranslatedPath) {
            if (hash_equals($expectedTranslatedPath, $storedPath)) {
                $pathMatchesSlug = true;
                break;
            }
        }
        if (!$pathMatchesSlug) return false;
        $relative = substr($storedPath, strlen($prefix));
        if ($contentType === 'article' && !str_starts_with($relative, 'article/')) return false;
        if ($contentType === 'page' && str_starts_with($relative, 'article/')) return false;
        if (preg_match('~\A(?:[\p{L}\p{M}\p{N}\x{200C}_-]+/)*index\.html\z~uD', $relative) !== 1) return false;

        $file = $localeRootPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (is_link($file) || !is_file($file)) return false;
        $realFile = realpath($file);
        if (!is_string($realFile) || !cms_multilingual_path_within($realFile, $localeReal)) return false;
        $publishedHtmlHash = @hash_file('sha256', $realFile);
        $storedHtmlHash = (string) ($row['html_hash'] ?? '');
        if (!is_string($publishedHtmlHash)
            || preg_match('/\\A[a-f0-9]{64}\\z/D', $storedHtmlHash) !== 1
            || !hash_equals($storedHtmlHash, $publishedHtmlHash)) return false;
        $html = @file_get_contents($realFile);
        if (!is_string($html) || $html === '' || strlen($html) > 33554432 || preg_match('//u', $html) !== 1) return false;

        try {
            cms_multilingual_assert_target_html_localized($html, $locale);
        } catch (Throwable) {
            return false;
        }
        if (preg_match('~<html\b([^>]*)>~i', $html, $htmlTag) !== 1
            || preg_match('/\blang\s*=\s*(["\x27])(.*?)\1/i', (string) $htmlTag[1], $langMatch) !== 1
            || preg_match('/\bdir\s*=\s*(["\x27])(.*?)\1/i', (string) $htmlTag[1], $dirMatch) !== 1
            || html_entity_decode((string) $langMatch[2], ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $locale
            || strtolower(html_entity_decode((string) $dirMatch[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== $expectedDirection) {
            return false;
        }
        $embeddedIdentity = cms_multilingual_html_source_identity($html);
        if ($embeddedIdentity !== null && !hash_equals($sourceId, $embeddedIdentity)) return false;
    }
    return true;
}

/** Promote a re-enabled locale only after all current translations and public-output jobs succeed. */
function cms_multilingual_finalize_locale_readiness(PDO $pdo): int
{
    if ($pdo->inTransaction()) throw new RuntimeException('نهایی‌سازی آمادگی زبان به اتصال بدون تراکنش نیاز دارد.');
    $locales = $pdo->query(
        'SELECT locale FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_source = 0 AND is_public_ready = 0 ORDER BY locale'
    )->fetchAll(PDO::FETCH_COLUMN);
    if ($locales === []) return 0;

    $missingEntries = $pdo->prepare(
        "SELECT COUNT(*) FROM content_items c
         LEFT JOIN mod_multilingual_entries e
           ON e.source_content_id = c.public_id AND e.locale = :locale
         WHERE c.status = 'published'
           AND (e.id IS NULL OR e.status <> 'published' OR COALESCE(e.equivalence_verified, 0) <> 1
                OR e.source_hash IS NULL OR e.source_hash <> c.source_hash
                OR e.source_meta_hash IS NULL
                OR e.source_meta_hash <> SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, '')), 256))"
    );
    $outstandingBuilds = $pdo->prepare(
        "SELECT COUNT(*) FROM mod_multilingual_build_queue
         WHERE locale = :locale AND status IN ('pending','processing','failed')"
    );
    $markReady = $pdo->prepare(
        'UPDATE mod_multilingual_languages SET is_public_ready = 1
         WHERE locale = :locale AND is_enabled = 1 AND is_public_ready = 0'
    );
    $ready = 0;
    $readyLocales = [];
    foreach ($locales as $localeValue) {
        $locale = (string) $localeValue;
        if (!cms_multilingual_shared_translations_complete($pdo, $locale)
            || !cms_multilingual_locale_shared_html_is_complete($pdo, $locale)) continue;
        $missingEntries->execute(['locale' => $locale]);
        if ((int) $missingEntries->fetchColumn() !== 0) continue;
        $outstandingBuilds->execute(['locale' => $locale]);
        if ((int) $outstandingBuilds->fetchColumn() !== 0) continue;
        if (!cms_multilingual_locale_public_html_is_complete($pdo, $locale)) continue;
        $markReady->execute(['locale' => $locale]);
        if ($markReady->rowCount() === 1) {
            $ready++;
            $readyLocales[] = $locale;
        }
    }
    if ($ready > 0) {
        try {
            cms_multilingual_build_locale_map($pdo);
            cms_multilingual_build_sitemap($pdo);
            // Rebuild source and target documents once the locale is routable so
            // their language switchers can include the newly ready locale.
            foreach ($readyLocales as $readyLocale) {
                cms_multilingual_queue_locale_url_rebuild($pdo, (string) $readyLocale);
            }
        } catch (Throwable $exception) {
            $pdo->prepare('UPDATE mod_multilingual_languages SET is_public_ready = 0 WHERE is_enabled = 1 AND locale IN ('
                . implode(',', array_fill(0, count($locales), '?')) . ')')->execute(array_map('strval', $locales));
            try { cms_multilingual_build_locale_map($pdo); } catch (Throwable $ignored) { error_log('Locale map rollback after readiness publication failed: ' . $ignored->getMessage()); }
            try { cms_multilingual_build_sitemap($pdo); } catch (Throwable $ignored) { error_log('Sitemap rollback after readiness publication failed: ' . $ignored->getMessage()); }
            throw $exception;
        }
    }
    return $ready;
}

/** Write the small public-prefix to locale map consumed by static.php without bootstrapping PHP. */
function cms_multilingual_build_locale_map(PDO $pdo): string
{
    // Recheck already-public locales as well: a mirrored Persian placeholder must
    // never remain routable merely because its database translation row is approved.
    $readyLocales = $pdo->query(
        'SELECT locale FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_source = 0 AND is_public_ready = 1 ORDER BY locale'
    )->fetchAll(PDO::FETCH_COLUMN);
    $revokeReady = $pdo->prepare(
        'UPDATE mod_multilingual_languages SET is_public_ready = 0
         WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 AND is_public_ready = 1'
    );
    $revokedAny = false;
    foreach ($readyLocales as $readyLocaleValue) {
        $readyLocale = (string) $readyLocaleValue;
        if (cms_multilingual_shared_translations_complete($pdo, $readyLocale)
            && cms_multilingual_locale_public_html_is_complete($pdo, $readyLocale)
            && cms_multilingual_locale_shared_html_is_complete($pdo, $readyLocale)) continue;
        $revokeReady->execute(['locale' => $readyLocale]);
        $revokedAny = $revokedAny || $revokeReady->rowCount() === 1;
    }

    $rows = $pdo->query(
        'SELECT locale, url_prefix FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_source = 0 AND is_public_ready = 1 ORDER BY url_prefix'
    )->fetchAll(PDO::FETCH_ASSOC);
    $map = [];
    $reservedPrefixes = ['api','admin','published','static','assets','media','install','login','logout','sitemap','robots','search','contact','about','about-us','products','product','blog','news','faq','privacy','terms','articles','article','page','uploads','storage','app','docs','modules','favicon','index','home'];
    foreach ($rows as $row) {
        $prefix = (string) $row['url_prefix'];
        $locale = (string) $row['locale'];
        if (preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $prefix) !== 1
            || in_array($prefix, $reservedPrefixes, true)
            || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
            || isset($map[$prefix])) {
            throw new RuntimeException('نقشه مسیر زبان‌ها دارای پیشوند نامعتبر یا تکراری است.');
        }
        $map[$prefix] = $locale;
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $directory = cms_multilingual_ensure_directory($root, ['published']);
    $pendingRows = $pdo->query(
        "SELECT r.old_prefix AS prefix, l.locale
         FROM mod_multilingual_prefix_redirects r
         INNER JOIN mod_multilingual_languages l
           ON l.locale = r.locale AND l.is_enabled = 1 AND l.is_public_ready = 0 AND l.is_source = 0
         UNION
         SELECT url_prefix AS prefix, locale FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_public_ready = 0 AND is_source = 0
         ORDER BY prefix"
    )->fetchAll(PDO::FETCH_ASSOC);
    $pendingMap = [];
    foreach ($pendingRows as $pendingRow) {
        $pendingPrefix = (string) ($pendingRow['prefix'] ?? '');
        $pendingLocale = (string) ($pendingRow['locale'] ?? '');
        if ($pendingPrefix !== '' && $pendingLocale !== '') $pendingMap[$pendingPrefix] = $pendingLocale;
    }
    $pendingPath = $directory . DIRECTORY_SEPARATOR . 'locale-pending.html';
    if (is_link($pendingPath)) throw new RuntimeException('نقشه زبان‌های در حال آماده‌سازی symlink است.');
    $pendingPath = $directory . DIRECTORY_SEPARATOR . 'locale-pending.html';
    if ($pendingMap !== []) {
        $pendingJson = json_encode($pendingMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($pendingJson) > 1_048_576) throw new RuntimeException('نقشه زبان‌های در حال آماده‌سازی از اندازه مجاز عبور کرده است.');
        cms_multilingual_write_html($directory, 'locale-pending.html', $pendingJson);
    } else {
        if (is_link($pendingPath)) throw new RuntimeException('نقشه زبان‌های در حال آماده‌سازی symlink است.');
        if (is_file($pendingPath) && !@unlink($pendingPath)) {
            throw new RuntimeException('نقشه قدیمی زبان‌های در حال آماده‌سازی پاک نشد.');
        }
    }
    $json = json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($json) > 1_048_576) throw new RuntimeException('نقشه زبان‌ها از اندازه مجاز عبور کرده است.');
    $mapPath = cms_multilingual_write_html($directory, 'locale-map.html', $json);

    $redirectRows = $pdo->query(
        "SELECT r.old_prefix, l.url_prefix AS current_prefix, r.locale
         FROM mod_multilingual_prefix_redirects r
         INNER JOIN mod_multilingual_languages l
           ON l.locale = r.locale AND l.is_enabled = 1 AND l.is_source = 0
         ORDER BY r.old_prefix"
    )->fetchAll(PDO::FETCH_ASSOC);
    $redirectMap = cms_multilingual_prefix_redirect_payload($map, $redirectRows);
    $redirectPath = $directory . DIRECTORY_SEPARATOR . 'locale-redirects.html';
    if ($redirectMap === []) {
        if (is_link($redirectPath)) throw new RuntimeException('نقشه تغییر مسیر پیشوندها symlink است.');
        if (is_file($redirectPath) && !@unlink($redirectPath)) {
            throw new RuntimeException('نقشه تغییر مسیر پیشوندها پاک نشد.');
        }
    } else {
        $redirectJson = json_encode($redirectMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($redirectJson) > 1_048_576) throw new RuntimeException('تاریخچه پیشوندهای زبان از اندازه مجاز عبور کرده است.');
        cms_multilingual_write_html($directory, 'locale-redirects.html', $redirectJson);
    }

    $unavailableRows = $pdo->query(
        "SELECT r.old_prefix AS prefix
         FROM mod_multilingual_prefix_redirects r
         LEFT JOIN mod_multilingual_languages l ON l.locale = r.locale
         WHERE l.locale IS NULL OR (l.is_enabled = 0 AND l.is_source = 0)
         UNION
         SELECT url_prefix AS prefix FROM mod_multilingual_languages
         WHERE is_enabled = 0 AND is_source = 0
         ORDER BY prefix"
    )->fetchAll(PDO::FETCH_ASSOC);
    $unavailableMap = cms_multilingual_unavailable_prefix_payload($map, $unavailableRows);
    $unavailablePath = $directory . DIRECTORY_SEPARATOR . 'locale-unavailable.html';
    if ($unavailableMap === []) {
        if (is_link($unavailablePath)) throw new RuntimeException('نقشه زبان‌های غیرفعال symlink است.');
        if (is_file($unavailablePath) && !@unlink($unavailablePath)) {
            throw new RuntimeException('نقشه زبان‌های غیرفعال پاک نشد.');
        }
    } else {
        $unavailableJson = json_encode($unavailableMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($unavailableJson) > 1_048_576) throw new RuntimeException('نقشه زبان‌های غیرفعال از اندازه مجاز عبور کرده است.');
        cms_multilingual_write_html($directory, 'locale-unavailable.html', $unavailableJson);
    }
    if ($pendingMap === []) {
        if (is_file($pendingPath) && !@unlink($pendingPath)) {
            throw new RuntimeException('نقشه زبان‌های در حال آماده‌سازی پاک نشد.');
        }
    }
    cms_multilingual_build_homepage_map($pdo);
    if ($revokedAny) {
        cms_multilingual_build_sitemap($pdo);
    }
    return $mapPath;
}

/** Build the public locale-root mapping for the selected, published homepage only. */
function cms_multilingual_homepage_map_locales(?array $source, array $translations, string $label): array
{
    $locales = [];
    $selected = is_array($source)
        && cms_content_json_id_is_valid((string) ($source['public_id'] ?? ''))
        && cms_multilingual_slug_is_valid((string) ($source['slug'] ?? ''));
    if (!$selected) return $locales;
    $locales['fa'] = (string) $source['slug'];
    foreach ($translations as $translation) {
        if (!is_array($translation)) continue;
        $locale = $translation['locale'] ?? null;
        $slug = $translation['slug'] ?? null;
        if (!is_string($locale)
            || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
            || $locale === 'fa'
            || !is_string($slug)
            || !cms_multilingual_slug_is_valid($slug)) {
            throw new RuntimeException('فراداده ترجمه‌شده ' . $label . ' معتبر نیست.');
        }
        if (isset($locales[$locale])) {
            throw new RuntimeException('برای ' . $label . ' بیش از یک ترجمه هم‌زبان ثبت شده است.');
        }
        $locales[$locale] = $slug;
    }
    return $locales;
}

/** Build the public route map for the selected homepage and blog landing page. */
function cms_multilingual_homepage_map_payload(
    ?array $source,
    array $translations,
    ?array $blogSource = null,
    array $blogTranslations = [],
    bool $blogIsHomepage = false
): array {
    $selected = is_array($source)
        && cms_content_json_id_is_valid((string) ($source['public_id'] ?? ''))
        && cms_multilingual_slug_is_valid((string) ($source['slug'] ?? ''));
    return [
        'schema' => 1,
        'selected' => $selected,
        'locales' => cms_multilingual_homepage_map_locales($source, $translations, 'صفحه اصلی'),
        'blog_selected' => is_array($blogSource)
            && cms_content_json_id_is_valid((string) ($blogSource['public_id'] ?? ''))
            && cms_multilingual_slug_is_valid((string) ($blogSource['slug'] ?? '')),
        'blog_locales' => cms_multilingual_homepage_map_locales($blogSource, $blogTranslations, 'صفحه ورودی بلاگ'),
        'blog_is_homepage' => $blogIsHomepage,
    ];
}

/** Remove a stale homepage map so a failed refresh can never serve an old locale slug. */
function cms_multilingual_invalidate_homepage_map(): void
{
    $root = dirname(__DIR__, 2);
    $published = $root . DIRECTORY_SEPARATOR . 'published';
    $path = $published . DIRECTORY_SEPARATOR . 'locale-home-map.html';
    if (is_link($published) || is_link($path)) {
        throw new RuntimeException('مسیر نقشه صفحه اصلی شامل symlink است.');
    }
    if (is_file($path) && !@unlink($path)) {
        throw new RuntimeException('نقشه قدیمی صفحه اصلی پاک نشد.');
    }
}

/** Build safe old-prefix aliases without overriding active locale routes. */
function cms_multilingual_prefix_history_owner_is_compatible(mixed $existingOwner, string $locale): bool
{
    return $existingOwner === false || $existingOwner === null || $existingOwner === $locale;
}

function cms_multilingual_prefix_redirect_payload(array $activeLocalesByPrefix, array $redirectRows): array
{
    $reservedPrefixes = ['api','admin','published','static','assets','media','install','login','logout','sitemap','robots','search','contact','about','about-us','products','product','blog','news','faq','privacy','terms','articles','article','page','uploads','storage','app','docs','modules','favicon','index','home'];
    $redirectMap = [];
    foreach ($redirectRows as $row) {
        if (!is_array($row) || !is_string($row['old_prefix'] ?? null)
            || !is_string($row['current_prefix'] ?? null) || !is_string($row['locale'] ?? null)) {
            continue;
        }
        $oldPrefix = $row['old_prefix'];
        $currentPrefix = $row['current_prefix'];
        $locale = $row['locale'];
        if (preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $oldPrefix) !== 1
            || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $currentPrefix) !== 1
            || in_array($oldPrefix, $reservedPrefixes, true)
            || $oldPrefix === $currentPrefix
            || isset($activeLocalesByPrefix[$oldPrefix])
            || ($activeLocalesByPrefix[$currentPrefix] ?? null) !== $locale
            || isset($redirectMap[$oldPrefix])) {
            continue;
        }
        $redirectMap[$oldPrefix] = $currentPrefix;
    }
    return $redirectMap;
}

/** Build terminal 410 routes for disabled or deleted locale prefixes. */
function cms_multilingual_unavailable_prefix_payload(array $activeLocalesByPrefix, array $rows): array
{
    $reservedPrefixes = ['api','admin','published','static','assets','media','install','login','logout','sitemap','robots','search','contact','about','about-us','products','product','blog','news','faq','privacy','terms','articles','article','page','uploads','storage','app','docs','modules','favicon','index','home'];
    $unavailable = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !is_string($row['prefix'] ?? null)) continue;
        $prefix = $row['prefix'];
        if (preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $prefix) !== 1
            || in_array($prefix, $reservedPrefixes, true)
            || isset($activeLocalesByPrefix[$prefix])) {
            continue;
        }
        $unavailable[$prefix] = true;
    }
    return $unavailable;
}

/** Persist the DB-free route map consumed by static.php for locale homepage requests. */
/**
 * Build a compact route manifest for root-level pages and legacy article redirects
 * so normal public static requests do not need a SQL connection.
 */
function cms_multilingual_build_route_type_map(PDO $pdo): string
{
    // Root-level routes are reserved for pages. Articles have their own
    // /article/ namespace and are listed separately only for legacy redirects.
    $routes = ['fa' => []];
    $legacyArticles = ['fa' => []];
    $sourceRows = $pdo->query(
        "SELECT content_type, slug FROM content_items
         WHERE status = 'published' AND content_type IN ('page','article')
         ORDER BY slug, content_type"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($sourceRows as $row) {
        $type = (string) ($row['content_type'] ?? '');
        $slug = (string) ($row['slug'] ?? '');
        if (!in_array($type, ['page', 'article'], true)
            || preg_match('/\\A[\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*\\z/uD', $slug) !== 1
            || strlen($slug) > 190) {
            throw new RuntimeException('مسیر محتوای فارسی برای نقشه نوع محتوا معتبر نیست.');
        }
        if ($type === 'page') {
            if (isset($routes['fa'][$slug])) {
                throw new RuntimeException('نامک تکراری در نقشه برگه‌های فارسی شناسایی شد.');
            }
            $routes['fa'][$slug] = 'page';
        } else {
            if (isset($legacyArticles['fa'][$slug])) {
                throw new RuntimeException('نامک تکراری در نقشه مقاله‌های فارسی شناسایی شد.');
            }
            $legacyArticles['fa'][$slug] = true;
        }
    }

    $targetRows = $pdo->query(
        "SELECT e.locale, e.content_type, e.slug
         FROM mod_multilingual_entries e
         INNER JOIN mod_multilingual_languages l
           ON l.locale = e.locale AND l.is_enabled = 1 AND l.is_public_ready = 1 AND l.is_source = 0
         WHERE e.status = 'published' AND e.content_type IN ('page','article')
         ORDER BY e.locale, e.slug, e.content_type"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($targetRows as $row) {
        $locale = (string) ($row['locale'] ?? '');
        $type = (string) ($row['content_type'] ?? '');
        $slug = (string) ($row['slug'] ?? '');
        if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
            || $locale === 'fa' || !in_array($type, ['page', 'article'], true)
            || preg_match('/\\A[\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*\\z/uD', $slug) !== 1
            || strlen($slug) > 190) {
            throw new RuntimeException('مسیر محتوای ترجمه‌شده برای نقشه نوع محتوا معتبر نیست.');
        }
        if (!isset($routes[$locale])) $routes[$locale] = [];
        if (!isset($legacyArticles[$locale])) $legacyArticles[$locale] = [];
        if ($type === 'page') {
            if (isset($routes[$locale][$slug])) {
                throw new RuntimeException('نامک تکراری در نقشه برگه‌های زبان مقصد شناسایی شد.');
            }
            $routes[$locale][$slug] = 'page';
        } else {
            if (isset($legacyArticles[$locale][$slug])) {
                throw new RuntimeException('نامک تکراری در نقشه مقاله‌های زبان مقصد شناسایی شد.');
            }
            $legacyArticles[$locale][$slug] = true;
        }
    }

    $payload = ['schema' => 2, 'routes' => $routes, 'legacy_articles' => $legacyArticles];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($json) > 8_388_608) {
        throw new RuntimeException('نقشه نوع مسیرها از اندازه مجاز عبور کرده است.');
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $directory = cms_multilingual_ensure_directory($root, ['published']);
    $routeMapPath = cms_multilingual_write_html($directory, 'locale-route-map.html', $json);
    cms_multilingual_build_page_identity_map($pdo);
    return $routeMapPath;
}

/** Build same-page language routes from published source and destination HTML records. */
function cms_multilingual_build_page_identity_map(PDO $pdo): string
{
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه سایت برای نقشه هویت صفحات در دسترس نیست.');
    $mapPath = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'locale-page-map.html';
    if (is_link($mapPath)) throw new RuntimeException('نقشه هویت صفحات چندزبانه symlink است.');
    if (is_file($mapPath) && !@unlink($mapPath)) {
        throw new RuntimeException('نقشه قبلی هویت صفحات چندزبانه پاک نشد.');
    }
    $pages = [];
    $sourceRows = $pdo->query(
        "SELECT public_id, content_type, slug FROM content_items
         WHERE status = 'published' AND content_type IN ('page','article')
         ORDER BY content_type, slug"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($sourceRows as $row) {
        $sourceId = strtoupper((string) ($row['public_id'] ?? ''));
        if (!cms_content_json_id_is_valid($sourceId)) continue;
        try {
            $storedPath = cms_multilingual_content_html_path(
                'fa',
                (string) ($row['content_type'] ?? ''),
                (string) ($row['slug'] ?? '')
            );
        } catch (Throwable) {
            continue;
        }
        $prefix = 'published/fa/';
        if (!str_starts_with($storedPath, $prefix)) continue;
        $relative = substr($storedPath, strlen($prefix));
        $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storedPath);
        if (is_link($file) || !is_file($file)) continue;
        $realFile = realpath($file);
        $localeRoot = realpath($root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'fa');
        if (!is_string($realFile) || !is_string($localeRoot)
            || !cms_multilingual_path_within($realFile, $localeRoot)) continue;
        $pages[$sourceId]['fa'] = $relative;
    }

    $targetRows = $pdo->query(
        "SELECT e.source_content_id, e.locale, e.content_type, e.slug, e.html_path
         FROM mod_multilingual_entries e
         INNER JOIN mod_multilingual_languages l
           ON l.locale = e.locale AND l.is_enabled = 1 AND l.is_public_ready = 1 AND l.is_source = 0
         WHERE e.status = 'published' AND e.content_type IN ('page','article')
         ORDER BY e.locale, e.slug"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($targetRows as $row) {
        $sourceId = strtoupper((string) ($row['source_content_id'] ?? ''));
        $locale = (string) ($row['locale'] ?? '');
        // A translated HTML file is routable only while its Persian source page
        // still exists in the published tree. This also drops stale orphan routes
        // after a source page is archived or deleted.
        if (!isset($pages[$sourceId]['fa'])
            || !cms_content_json_id_is_valid($sourceId)
            || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1) continue;
        $prefix = 'published/' . $locale . '/';
        $storedPath = str_replace('\\\\', '/', (string) ($row['html_path'] ?? ''));
        if ($storedPath === '') {
            try {
                $storedPath = cms_multilingual_content_html_path(
                    $locale,
                    (string) ($row['content_type'] ?? ''),
                    (string) ($row['slug'] ?? '')
                );
            } catch (Throwable) {
                continue;
            }
        }
        if (!str_starts_with($storedPath, $prefix)) continue;
        $relative = substr($storedPath, strlen($prefix));
        if (preg_match('~\\A(?:[\\p{L}\\p{M}\\p{N}\\x{200C}_-]+/)*index\\.html\\z~uD', $relative) !== 1) continue;
        $localeRootPath = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $locale;
        $file = $localeRootPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (is_link($localeRootPath) || is_link($file) || !is_file($file)) continue;
        $localeRoot = realpath($localeRootPath);
        $realFile = realpath($file);
        if (!is_string($localeRoot) || !is_string($realFile)
            || !cms_multilingual_path_within($realFile, $localeRoot)) continue;
        $pages[$sourceId][$locale] = $relative;
    }

    $payload = ['schema' => 1, 'pages' => $pages];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($json) > 8_388_608) throw new RuntimeException('نقشه هویت صفحات چندزبانه از اندازه مجاز عبور کرده است.');
    $directory = cms_multilingual_ensure_directory($root, ['published']);
    return cms_multilingual_write_html($directory, 'locale-page-map.html', $json);
}

/** Remove a stale route-type map; a failed refresh must not serve old route metadata. */
function cms_multilingual_invalidate_route_type_map(): void
{
    $root = dirname(__DIR__, 2);
    $published = $root . DIRECTORY_SEPARATOR . 'published';
    $path = $published . DIRECTORY_SEPARATOR . 'locale-route-map.html';
    if (is_link($published) || is_link($path)) {
        throw new RuntimeException('مسیر نقشه نوع مسیر شامل symlink است.');
    }
    if (is_file($path) && !@unlink($path)) {
        throw new RuntimeException('نقشه قدیمی نوع مسیر پاک نشد.');
    }
}

function cms_multilingual_build_homepage_map(PDO $pdo): string
{
    try {
        $sourceQuery = $pdo->query(
            "SELECT c.id, c.public_id, c.slug
             FROM site_settings s
             INNER JOIN content_items c ON c.id = s.homepage_page_id
             WHERE s.id = 1 AND c.content_type = 'page' AND c.status = 'published'
             LIMIT 1"
        );
        $source = $sourceQuery->fetch(PDO::FETCH_ASSOC);
        $blogQuery = $pdo->query(
            "SELECT c.id, c.public_id, c.slug
             FROM site_settings s
             INNER JOIN content_items c ON c.id = s.blog_homepage_page_id
             WHERE s.id = 1 AND c.content_type = 'page' AND c.status = 'published'
             LIMIT 1"
        );
        $blogSource = $blogQuery->fetch(PDO::FETCH_ASSOC);
        $loadTranslations = static function (mixed $selectedSource) use ($pdo): array {
            if (!is_array($selectedSource)) return [];
            $query = $pdo->prepare(
                "SELECT e.locale, e.slug
                 FROM mod_multilingual_entries e
                 INNER JOIN mod_multilingual_languages l
                   ON l.locale = e.locale AND l.is_enabled = 1 AND l.is_public_ready = 1 AND l.is_source = 0
                 WHERE e.source_content_id = :source_id
                   AND e.content_type = 'page' AND e.status = 'published'
                   AND e.equivalence_verified = 1
                 ORDER BY e.locale"
            );
            $query->execute(['source_id' => (string) $selectedSource['public_id']]);
            return $query->fetchAll(PDO::FETCH_ASSOC);
        };
        $translations = $loadTranslations($source);
        $blogTranslations = $loadTranslations($blogSource);
        $blogIsHomepage = is_array($source) && is_array($blogSource)
            && (int) ($source['id'] ?? 0) > 0
            && (int) $source['id'] === (int) ($blogSource['id'] ?? 0);
        $payload = cms_multilingual_homepage_map_payload(
            is_array($source) ? $source : null,
            $translations,
            is_array($blogSource) ? $blogSource : null,
            $blogTranslations,
            $blogIsHomepage
        );
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($json) > 65536) {
            throw new RuntimeException('نقشه صفحه اصلی چندزبانه از اندازه مجاز عبور کرده است.');
        }
        $root = realpath(dirname(__DIR__, 2));
        if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
        $directory = cms_multilingual_ensure_directory($root, ['published']);
        cms_multilingual_build_route_type_map($pdo);
        return cms_multilingual_write_html($directory, 'locale-home-map.html', $json);
    } catch (Throwable $exception) {
        try {
            cms_multilingual_invalidate_homepage_map();
            cms_multilingual_invalidate_route_type_map();
        } catch (Throwable $cleanupException) {
            error_log('Multilingual route/home map invalidation failed: ' . get_class($cleanupException));
        }
        throw $exception;
    }
}

/** Remove a generated locale directory without following symlinks or leaving its allowed root. */
function cms_multilingual_remove_tree(string $path, string $allowedRoot): void
{
    if (is_link($path)) throw new RuntimeException('مسیر حذف شامل symlink است و برای امنیت متوقف شد.');
    if (!file_exists($path)) return;
    $rootReal = realpath($allowedRoot);
    $pathReal = realpath($path);
    if ($rootReal === false || $pathReal === false || !cms_multilingual_path_within($pathReal, $rootReal)) {
        throw new RuntimeException('مسیر پاک‌سازی خارج از ریشه مجاز است.');
    }
    if (is_file($pathReal)) {
        if (!@unlink($pathReal)) throw new RuntimeException('حذف فایل تولیدشده ناموفق بود.');
        return;
    }
    if (!is_dir($pathReal)) throw new RuntimeException('نوع مسیر پاک‌سازی معتبر نیست.');
    foreach (new DirectoryIterator($pathReal) as $entry) {
        if ($entry->isDot()) continue;
        $child = $pathReal . DIRECTORY_SEPARATOR . $entry->getFilename();
        if ($entry->isLink()) throw new RuntimeException('پوشه زبان شامل symlink است و حذف نشد.');
        cms_multilingual_remove_tree($child, $rootReal);
    }
    if (!@rmdir($pathReal)) throw new RuntimeException('حذف پوشه تولیدشده ناموفق بود.');
}

/** Permanently remove one target locale and all module-owned data/output after explicit confirmation. */
function cms_multilingual_delete_language(PDO $pdo, string $locale, bool $confirmed): void
{
    if (!$confirmed) throw new InvalidArgumentException('برای حذف زبان، تأیید صریح لازم است.');
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
        || $locale === 'fa') {
        throw new InvalidArgumentException('زبان مبدأ یا کد زبان نامعتبر است.');
    }
    $language = $pdo->prepare(
        'SELECT is_source FROM mod_multilingual_languages WHERE locale = :locale LIMIT 1'
    );
    $language->execute(['locale' => $locale]);
    $isSource = $language->fetchColumn();
    if ($isSource === false) throw new RuntimeException('زبان موردنظر پیدا نشد.');
    if ((int) $isSource === 1) throw new RuntimeException('زبان مبدأ قابل حذف نیست.');

    $privateRoot = realpath(CMS_PRIVATE_PATH);
    $publicRoot = realpath(dirname(__DIR__, 2));
    if ($privateRoot === false || $publicRoot === false) {
        throw new RuntimeException('ریشه فایل‌های زبان معتبر نیست.');
    }
    $privateTranslationsRoot = $privateRoot . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'multilingual' . DIRECTORY_SEPARATOR . 'translations';
    $privateLocaleDirectory = $privateTranslationsRoot . DIRECTORY_SEPARATOR . $locale;
    $legacyPrivateTranslationsRoot = $privateRoot . DIRECTORY_SEPARATOR . 'translations';
    $legacyPrivateLocaleDirectory = $legacyPrivateTranslationsRoot . DIRECTORY_SEPARATOR . $locale;
    if (is_link($privateTranslationsRoot) || is_link($privateLocaleDirectory)
        || is_link($legacyPrivateTranslationsRoot) || is_link($legacyPrivateLocaleDirectory)) {
        throw new RuntimeException('پوشه ترجمه خصوصی symlink است و حذف نشد.');
    }
    foreach ([$privateLocaleDirectory, $legacyPrivateLocaleDirectory] as $privateLocalePath) {
        if (is_dir($privateLocalePath)) {
            $privateLocaleReal = realpath($privateLocalePath);
            if ($privateLocaleReal === false || !cms_multilingual_path_within($privateLocaleReal, $privateRoot)) {
                throw new RuntimeException('پوشه ترجمه خصوصی خارج از مسیر مجاز است.');
            }
        }
    }

    $publishedRoot = $publicRoot . DIRECTORY_SEPARATOR . 'published';
    if (is_link($publishedRoot)) throw new RuntimeException('ریشه خروجی زبان symlink است و حذف نشد.');
    $localeDirectory = $publishedRoot . DIRECTORY_SEPARATOR . $locale;
    if (is_link($localeDirectory)) throw new RuntimeException('پوشه خروجی زبان symlink است و حذف نشد.');
    if (is_dir($localeDirectory)) {
        $localeReal = realpath($localeDirectory);
        if ($localeReal === false || !cms_multilingual_path_within($localeReal, $publishedRoot)) {
            throw new RuntimeException('پوشه خروجی زبان خارج از مسیر مجاز است.');
        }
    }

    if ($pdo->inTransaction()) throw new RuntimeException('حذف زبان به اتصال بدون تراکنش نیاز دارد.');
    $pdo->beginTransaction();
    try {
        $lockLanguage = $pdo->prepare(
            'SELECT is_source, url_prefix FROM mod_multilingual_languages WHERE locale = :locale FOR UPDATE'
        );
        $lockLanguage->execute(['locale' => $locale]);
        $lockedLanguage = $lockLanguage->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedLanguage) || (int) $lockedLanguage['is_source'] === 1) {
            throw new RuntimeException('زبان هنگام حذف تغییر کرده یا زبان مبدأ است.');
        }
        $currentPrefix = (string) $lockedLanguage['url_prefix'];
        $rememberPrefix = $pdo->prepare(
            'INSERT INTO mod_multilingual_prefix_redirects (old_prefix, locale)
             SELECT :prefix, :locale
             WHERE NOT EXISTS (
                 SELECT 1 FROM mod_multilingual_prefix_redirects WHERE old_prefix = :existing_prefix
             )'
        );
        $rememberPrefix->execute([
            'prefix' => $currentPrefix,
            'locale' => $locale,
            'existing_prefix' => $currentPrefix,
        ]);
        foreach ([
            'DELETE FROM mod_multilingual_build_queue WHERE locale = :locale',
            'DELETE FROM mod_multilingual_entries WHERE locale = :locale',
            'DELETE FROM mod_multilingual_shared WHERE locale = :locale',
            'DELETE FROM mod_multilingual_categories WHERE locale = :locale',
            'DELETE FROM mod_multilingual_languages WHERE locale = :locale AND is_source = 0',
        ] as $sql) {
            $pdo->prepare($sql)->execute(['locale' => $locale]);
        }
        $pdo->commit();
        $databaseCommitted = true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    try {
        cms_multilingual_build_locale_map($pdo);
    } catch (Throwable $exception) {
        // Fail closed: never leave a stale public prefix pointing at a deleted locale.
        $mapPath = $publicRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'locale-map.html';
        if (is_link($mapPath)) throw new RuntimeException('نقشه مسیر زبان symlink است؛ حذف متوقف شد.');
        if (is_file($mapPath) && !@unlink($mapPath)) {
            throw new RuntimeException('نقشه مسیر زبان بازسازی یا غیرفعال نشد.');
        }
        error_log('Locale map rebuild failed after language deletion; multilingual routes were disabled: ' . $exception->getMessage());
    }

    // Database deletion commits first; the entire locale tree is removed afterwards.
    // A failed transaction therefore never destroys still-referenced published output.
    cms_multilingual_remove_tree($localeDirectory, $publishedRoot);
    cms_multilingual_remove_tree($privateLocaleDirectory, $privateRoot);
    cms_multilingual_remove_tree($legacyPrivateLocaleDirectory, $privateRoot);
    foreach ([$privateTranslationsRoot, $legacyPrivateTranslationsRoot] as $translationsRoot) {
        if (is_dir($translationsRoot) && !is_link($translationsRoot)) @rmdir($translationsRoot);
    }
    // Removing a locale must not enqueue new translation or rebuild jobs for other locales.
    try {
        cms_multilingual_build_sitemap($pdo);
    } catch (Throwable $exception) {
        error_log('Multilingual sitemap rebuild after locale deletion failed: ' . $exception->getMessage());
    }
}

/** Remove all generated public files for a disabled locale while retaining private translations. */
function cms_multilingual_remove_locale_outputs(string $locale, array $entries = []): void
{
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
        || $locale === 'fa') {
        throw new InvalidArgumentException('زبان مقصد برای پاک‌سازی خروجی معتبر نیست.');
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $publishedRoot = $root . DIRECTORY_SEPARATOR . 'published';
    if (is_link($publishedRoot)) throw new RuntimeException('ریشه خروجی عمومی symlink است.');
    if (!is_dir($publishedRoot)) return;
    $localeDirectory = $publishedRoot . DIRECTORY_SEPARATOR . $locale;
    if (is_link($localeDirectory)) throw new RuntimeException('پوشه خروجی زبان symlink است.');
    // The locale map and unavailable-prefix map hide disabled languages from
    // public routing. Keep their HTML on disk so re-enabling a locale can restore
    // the existing translations instead of rebuilding Persian placeholders.
    // Direct /published access is denied by Apache's published/.htaccess.
    return;
}

/** Validate and persist an optional target locale; disabling hides output but preserves all translation data. */
/** Validate and persist an optional target locale; the Persian source locale cannot be disabled. */
function cms_multilingual_save_language(PDO $pdo, array $input, bool $rebuildOutputs = true): void
{
    $locale = $input['locale'] ?? null;
    $urlPrefix = $input['url_prefix'] ?? null;
    $enabled = $input['enabled'] ?? null;
    $native = $input['native_name'] ?? null;
    $english = $input['english_name'] ?? null;
    $direction = $input['direction'] ?? null;
    $robots = $input['robots'] ?? 'index,follow';
    if (!is_string($locale)
        || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
        || $locale === 'fa' || strtolower($locale) === 'api'
        || !is_string($urlPrefix)
        || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $urlPrefix) !== 1
        || strlen($urlPrefix) > 35
        || in_array($urlPrefix, ['api','admin','published','static','assets','media','install','login','logout','sitemap','robots','search','contact','about','about-us','products','product','blog','news','faq','privacy','terms','articles','article','page','uploads','storage','app','docs','modules','favicon','index','home'], true)
        || !is_bool($enabled)
        || !is_string($native) || trim($native) === '' || strlen($native) > 100 || preg_match('//u', $native) !== 1
        || !is_string($english) || trim($english) === '' || strlen($english) > 100 || preg_match('//u', $english) !== 1
        || !is_string($direction) || !in_array($direction, ['ltr', 'rtl'], true)
        || !is_string($robots) || !in_array($robots, ['index,follow', 'index,nofollow', 'noindex,follow', 'noindex,nofollow'], true)) {
        throw new InvalidArgumentException('تنظیمات زبان مقصد معتبر نیست.');
    }
    // Direction is a property of the locale, never a user-editable preference.
    $direction = cms_multilingual_locale_direction($locale);
    // Older installs may have had the ru-RU language row deleted manually before
    // the canonical ru migration ran. In that case its historical prefix aliases
    // can still point at ru-RU and falsely block enabling the replacement locale.
    // Reassign only those orphaned aliases when no legacy language row remains.
    if ($locale === 'ru') {
        $legacyRussianExists = $pdo->query("SELECT 1 FROM mod_multilingual_languages WHERE locale = 'ru-RU' LIMIT 1")->fetchColumn();
        if ($legacyRussianExists === false) {
            $pdo->exec("UPDATE mod_multilingual_prefix_redirects SET locale = 'ru' WHERE locale = 'ru-RU'");
        }
    }

    // url_prefix is also unique in the languages table. MySQL's generic
    // ON DUPLICATE KEY UPDATE would otherwise update the other locale row when
    // this unique key collides, making the requested checkbox appear to vanish.
    $prefixLocaleOwner = $pdo->prepare(
        'SELECT locale FROM mod_multilingual_languages WHERE url_prefix = :prefix AND locale <> :locale LIMIT 1'
    );
    $prefixLocaleOwner->execute(['prefix' => $urlPrefix, 'locale' => $locale]);
    if ($prefixLocaleOwner->fetchColumn() !== false) {
        throw new InvalidArgumentException('این پیشوند در حال حاضر به زبان دیگری اختصاص دارد.');
    }
    $prefixAliasOwner = $pdo->prepare(
        'SELECT locale FROM mod_multilingual_prefix_redirects WHERE old_prefix = :prefix AND locale <> :locale LIMIT 1'
    );
    $prefixAliasOwner->execute(['prefix' => $urlPrefix, 'locale' => $locale]);
    $aliasOwner = $prefixAliasOwner->fetchColumn();
    $redirectTargetOwner = $pdo->prepare(
        'SELECT r.locale FROM mod_multilingual_prefix_redirects r
         INNER JOIN mod_multilingual_languages l ON l.locale = r.locale
         WHERE l.url_prefix = :prefix AND r.locale <> :locale LIMIT 1'
    );
    $redirectTargetOwner->execute(['prefix' => $urlPrefix, 'locale' => $locale]);
    if ($aliasOwner !== false || $redirectTargetOwner->fetchColumn() !== false) {
        throw new InvalidArgumentException('این پیشوند در تاریخچه تغییر مسیر زبان دیگری استفاده شده و قابل استفاده مجدد نیست.');
    }
    $existing = $pdo->prepare('SELECT is_enabled, is_public_ready, url_prefix, direction, robots, native_name, english_name FROM mod_multilingual_languages WHERE locale = :locale LIMIT 1');
    $existing->execute(['locale' => $locale]);
    $existingRow = $existing->fetch(PDO::FETCH_ASSOC);
    $wasEnabled = is_array($existingRow) ? $existingRow['is_enabled'] : false;
    $oldPrefix = is_array($existingRow) ? (string) $existingRow['url_prefix'] : null;
    if ($oldPrefix !== null && $oldPrefix !== $urlPrefix) {
        $oldPrefixOwnerQuery = $pdo->prepare(
            'SELECT locale FROM mod_multilingual_prefix_redirects WHERE old_prefix = :prefix LIMIT 1'
        );
        $oldPrefixOwnerQuery->execute(['prefix' => $oldPrefix]);
        if (!cms_multilingual_prefix_history_owner_is_compatible($oldPrefixOwnerQuery->fetchColumn(), $locale)) {
            throw new InvalidArgumentException('پیشوند قبلی این زبان در تاریخچه به زبان دیگری تعلق دارد و قابل بازنویسی نیست.');
        }
    }
    $settingsChanged = is_array($existingRow)
        && ((string) $existingRow['direction'] !== $direction
            || (string) $existingRow['native_name'] !== trim($native)
            || (string) $existingRow['robots'] !== $robots);
    $languageValues = [
        'locale' => $locale,
        'url_prefix' => $urlPrefix,
        'native_name' => trim($native),
        'english_name' => trim($english),
        'direction' => $direction,
        'robots' => $robots,
        'enabled' => $enabled ? 1 : 0,
    ];
    if (is_array($existingRow)) {
        // Update only the row identified by its locale primary identity. Never use
        // MySQL ON DUPLICATE KEY UPDATE here: a collision on the unique url_prefix
        // index can otherwise update a different language's row.
        $statement = $pdo->prepare(
            'UPDATE mod_multilingual_languages
             SET url_prefix = :url_prefix, native_name = :native_name,
                 english_name = :english_name, direction = :direction, robots = :robots,
                 is_enabled = :enabled, is_source = 0
             WHERE locale = :locale'
        );
        $statement->execute($languageValues);
    } else {
        // A plain INSERT intentionally lets the unique prefix constraint reject
        // a concurrent collision instead of silently mutating its owner.
        $statement = $pdo->prepare(
            'INSERT INTO mod_multilingual_languages
             (locale, url_prefix, native_name, english_name, direction, robots, is_source, is_enabled)
             VALUES (:locale, :url_prefix, :native_name, :english_name, :direction, :robots, 0, :enabled)'
        );
        try {
            $statement->execute($languageValues);
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new InvalidArgumentException('این زبان یا پیشوند URL آن هم‌زمان توسط تنظیم دیگری ثبت شده است.');
            }
            throw $exception;
        }
    }
    $needsFreshPublicBuild = !$enabled
        || !is_array($existingRow)
        || (int) $wasEnabled !== 1
        || ($oldPrefix !== null && $oldPrefix !== $urlPrefix);
    if ($needsFreshPublicBuild) {
        $pdo->prepare('UPDATE mod_multilingual_languages SET is_public_ready = 0 WHERE locale = :locale')
            ->execute(['locale' => $locale]);
    }
    if ($oldPrefix !== null && $oldPrefix !== $urlPrefix) {
        $pdo->prepare(
            "INSERT INTO mod_multilingual_prefix_redirects (old_prefix, locale)
             VALUES (:old_prefix, :locale)
             ON DUPLICATE KEY UPDATE old_prefix = VALUES(old_prefix)"
        )->execute(['old_prefix' => $oldPrefix, 'locale' => $locale]);
    }

    if ($rebuildOutputs) {
        try {
            cms_multilingual_build_locale_map($pdo);
        } catch (Throwable $exception) {
            // Fail closed rather than retaining a public prefix for a disabled locale.
            $mapPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'locale-map.html';
            if (is_link($mapPath)) throw new RuntimeException('نقشه مسیر زبان symlink است.');
            if (is_file($mapPath) && !@unlink($mapPath)) {
                throw new RuntimeException('نقشه مسیر زبان بازسازی یا غیرفعال نشد.');
            }
            error_log('Locale map rebuild failed after language settings change: ' . $exception->getMessage());
        }
        try {
            cms_multilingual_build_sitemap($pdo);
        } catch (Throwable $exception) {
            error_log('Multilingual sitemap refresh after language settings change failed: ' . $exception->getMessage());
        }
        if (!$enabled) {
            // Disabled locales must not retain queued public-output rebuilds.
            // Re-enabling the locale schedules a fresh, complete rebuild.
            $pdo->prepare('DELETE FROM mod_multilingual_build_queue WHERE locale = :locale')
                ->execute(['locale' => $locale]);
            cms_multilingual_remove_locale_outputs($locale);
        }
        if ($enabled) {
            // Enabling or editing a locale only mirrors the Persian source tree.
            // Do not enqueue translation, shared-component, or URL rebuild jobs here.
            cms_multilingual_sync_source_tree_to_enabled_locales($pdo);
        }
    }
}

/** Save robots policy for the immutable Persian source locale. */
function cms_multilingual_save_source_robots(PDO $pdo, string $robots): void
{
    if (!in_array($robots, ['index,follow', 'index,nofollow', 'noindex,follow', 'noindex,nofollow'], true)) {
        throw new InvalidArgumentException('تنظیم robots زبان فارسی معتبر نیست.');
    }
    $update = $pdo->prepare(
        "UPDATE mod_multilingual_languages SET robots = :robots WHERE locale = 'fa' AND is_source = 1"
    );
    $update->execute(['robots' => $robots]);
    if ($update->rowCount() === 0) {
        $current = $pdo->query("SELECT robots FROM mod_multilingual_languages WHERE locale = 'fa' AND is_source = 1")->fetchColumn();
        if (!is_string($current)) throw new RuntimeException('تنظیم زبان مبدأ پیدا نشد.');
        if ($current !== $robots) throw new RuntimeException('تنظیم robots زبان مبدأ ذخیره نشد.');
    }
    $sourceQueue = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'entry', public_id, 'fa', 'robots-changed', 'pending'
         FROM content_items WHERE status = 'published'
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $sourceQueue->execute();
    cms_multilingual_queue_source_chrome($pdo);
}

/** Save a page-specific robots override for one translated entry and refresh its public shell. */
function cms_multilingual_save_entry_robots(PDO $pdo, string $sourceId, string $locale, ?string $robots): array
{
    if (preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $sourceId) !== 1
        || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
        || ($robots !== null && !in_array($robots, ['index,follow', 'index,nofollow', 'noindex,follow', 'noindex,nofollow'], true))) {
        throw new InvalidArgumentException('تنظیم robots ترجمه معتبر نیست.');
    }
    $update = $pdo->prepare(
        'UPDATE mod_multilingual_entries SET robots = :robots, updated_at = CURRENT_TIMESTAMP
         WHERE source_content_id = :source_id AND locale = :locale'
    );
    $update->execute(['robots' => $robots, 'source_id' => $sourceId, 'locale' => $locale]);
    $query = $pdo->prepare(
        'SELECT * FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = :locale LIMIT 1'
    );
    $query->execute(['source_id' => $sourceId, 'locale' => $locale]);
    $entry = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($entry)) throw new RuntimeException('ترجمه موردنظر پیدا نشد.');
    // Published destination HTML is GitHub-authoritative; SEO/robots changes do not
    // invoke the retired private-body translation publisher.
    cms_multilingual_build_sitemap($pdo);
    return ['source_content_id' => $sourceId, 'locale' => $locale, 'robots' => $robots];
}

/** Read and validate the shared-component registry declared by this module. */
function cms_multilingual_shared_registry(): array
{
    static $registry = null;
    if (is_array($registry)) return $registry;
    $path = __DIR__ . DIRECTORY_SEPARATOR . 'module.json';
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new RuntimeException('تعریف اجزای مشترک ماژول چندزبانه در دسترس نیست.');
    }
    $raw = file_get_contents($path);
    $manifest = is_string($raw) ? json_decode($raw, true, 32, JSON_THROW_ON_ERROR) : null;
    $components = is_array($manifest) ? ($manifest['shared_components'] ?? null) : null;
    $strings = is_array($manifest) ? ($manifest['shared_strings'] ?? null) : null;
    if (!is_array($components) || array_is_list($components)
        || !is_array($strings) || !array_is_list($strings)) {
        throw new RuntimeException('فهرست اجزای مشترک در manifest معتبر نیست.');
    }
    foreach ($components as $name => $patterns) {
        if (!is_string($name) || preg_match('/\\A[a-z][a-z0-9_]{1,47}\\z/D', $name) !== 1
            || !is_array($patterns) || !array_is_list($patterns) || $patterns === []) {
            throw new RuntimeException('تعریف یکی از اجزای مشترک معتبر نیست.');
        }
        foreach ($patterns as $pattern) {
            if (!is_string($pattern) || $pattern === ''
                || preg_match('/\\A[a-z][a-z0-9_:-]{0,100}\\*?\\z/D', $pattern) !== 1) {
                throw new RuntimeException('الگوی شناسایی جزء مشترک معتبر نیست.');
            }
        }
    }
    foreach ($strings as $key) {
        if (!is_string($key) || preg_match('/\\A[a-z][a-z0-9_:-]{0,100}\\z/D', $key) !== 1) {
            throw new RuntimeException('شناسه رشته مشترک معتبر نیست.');
        }
    }
    return $registry = ['components' => $components, 'strings' => array_fill_keys($strings, true)];
}

function cms_multilingual_shared_key_is_registered(string $key): bool
{
    $registry = cms_multilingual_shared_registry();
    if (isset($registry['strings'][$key])) return true;
    foreach ($registry['components'] as $patterns) {
        foreach ($patterns as $pattern) {
            if (str_ends_with($pattern, '*')) {
                if (str_starts_with($key, substr($pattern, 0, -1))) return true;
            } elseif ($key === $pattern) {
                return true;
            }
        }
    }
    return false;
}

/** Read shared Persian UI strings declared by this module's manifest. */
function cms_multilingual_shared_sources(PDO $pdo): array
{
    require_once dirname(__DIR__, 2) . '/app/settings_repository.php';
    $sources = [];
    $settings = cms_settings_repository_get($pdo);
    if (is_array($settings)) {
        foreach (['site_name' => 'site:footer:site_name', 'site_tagline' => 'site:footer:tagline'] as $field => $key) {
            $value = trim((string) ($settings[$field] ?? ''));
            if ($value !== '') $sources[] = ['key' => $key, 'source' => $value];
        }
        $footerHtml = is_string($settings['footer_html'] ?? null) && trim($settings['footer_html']) !== ''
            ? cms_content_render_sanitize_html($settings['footer_html'], true) : '';
        if ($footerHtml !== '') {
            foreach (cms_multilingual_html_text_transform($footerHtml)['nodes'] as $node) {
                $sources[] = [
                    'key' => 'site:footer:custom-html:' . (int) $node['index'],
                    'source' => (string) $node['source'],
                ];
            }
            foreach (cms_multilingual_html_attribute_transform($footerHtml)['nodes'] as $node) {
                $sources[] = [
                    'key' => 'site:footer:custom-html:attr:' . (string) $node['attribute'] . ':' . (int) $node['index'],
                    'source' => (string) $node['source'],
                ];
            }
        }
    }
    $menuSlugs = [];
    foreach (['primary_menu_slug', 'footer_menu_slug'] as $settingKey) {
        $slug = is_string($settings[$settingKey] ?? null) ? trim($settings[$settingKey]) : '';
        if ($slug !== '' && !in_array($slug, $menuSlugs, true)) $menuSlugs[] = $slug;
    }
    $menuRows = [];
    if ($menuSlugs !== []) {
        $menuQuery = $pdo->prepare(
            "SELECT m.slug, m.custom_html, i.id, i.title
             FROM site_menus m LEFT JOIN site_menu_items i
               ON i.menu_id = m.id AND i.status = 'active'
             WHERE m.slug IN (:primary_slug, :footer_slug) AND m.status = 'published'
             ORDER BY m.slug, i.sort_order, i.id"
        );
        $menuQuery->execute([
            'primary_slug' => $menuSlugs[0] ?? '',
            'footer_slug' => $menuSlugs[1] ?? ($menuSlugs[0] ?? ''),
        ]);
        $menuRows = $menuQuery->fetchAll(PDO::FETCH_ASSOC);
    }
    $customMenusProcessed = [];
    foreach ($menuRows as $row) {
        $menuSlug = (string) $row['slug'];
        $customMenuHtml = is_string($row['custom_html'] ?? null)
            && trim($row['custom_html']) !== ''
            ? cms_content_render_sanitize_html($row['custom_html'], true) : '';
        if ($customMenuHtml !== '') {
            if (!isset($customMenusProcessed[$menuSlug])) {
                $prefix = cms_multilingual_menu_html_key_prefix($menuSlug);
                foreach (cms_multilingual_html_text_transform($customMenuHtml)['nodes'] as $node) {
                    $sources[] = [
                        'key' => $prefix . ':' . (int) $node['index'],
                        'source' => (string) $node['source'],
                    ];
                }
                foreach (cms_multilingual_html_attribute_transform($customMenuHtml)['nodes'] as $node) {
                    $sources[] = [
                        'key' => $prefix . ':attr:' . (string) $node['attribute'] . ':' . (int) $node['index'],
                        'source' => (string) $node['source'],
                    ];
                }
                $customMenusProcessed[$menuSlug] = true;
            }
            continue;
        }
        if ($row['id'] !== null) {
            $sources[] = [
                'key' => 'menu:' . $menuSlug . ':item:' . (int) $row['id'] . ':title',
                'source' => (string) $row['title'],
            ];
        }
    }
    foreach ([
        'nav:menu_toggle' => 'فهرست سایت',
        'nav:primary_label' => 'ناوبری اصلی',
        'nav:footer_label' => 'پیوندهای فوتر',
        'blog:published_heading' => 'مطالب منتشرشده',
        'content:article_label' => 'مقاله',
        'content:page_label' => 'برگه',
        'navigation:back_home' => 'بازگشت به صفحه اصلی',
        'content:not_found' => 'صفحه پیدا نشد',
        'blog:empty' => 'هنوز مطلبی منتشر نشده است.',
        'blog:search_label' => 'جستجو در مطالب',
        'blog:search_placeholder' => 'عبارت موردنظر',
        'blog:filter_label' => 'دسته‌بندی',
        'blog:category_all' => 'همه دسته‌ها',
        'blog:search_button' => 'جستجو',
        'blog:results_heading' => 'نتایج جستجو',
        'blog:no_results' => 'نتیجه‌ای پیدا نشد',
        'blog:next_page' => 'بعدی',
        'blog:previous_page' => 'قبلی',
        'blog:page_number' => 'صفحه',
        'blog:pagination_label' => 'صفحه‌بندی',
    ] as $key => $value) {
        $sources[] = ['key' => $key, 'source' => $value];
    }
    return array_values(array_filter($sources, static fn (array $item): bool =>
        cms_multilingual_shared_key_is_registered((string) $item['key'])
    ));
}

function cms_multilingual_queue_missing_source_html(PDO $pdo): int
{
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $rows = $pdo->query(
        "SELECT c.public_id, c.content_type, c.slug, c.source_hash,
                o.source_hash AS output_source_hash, o.html_path, o.html_hash
         FROM content_items c
         LEFT JOIN mod_multilingual_source_outputs o
           ON o.output_key = CONCAT('entry:', c.public_id)
         WHERE c.status = 'published'
         ORDER BY c.public_id"
    )->fetchAll(PDO::FETCH_ASSOC);
    $insertEntry = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('entry', :target_key, 'fa', 'source-html-backfill', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending',
             attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $queued = 0;
    foreach ($rows as $row) {
        $relative = cms_multilingual_content_html_path('fa', (string) $row['content_type'], (string) $row['slug']);
        $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $fileContent = !is_link($absolute) && is_file($absolute) ? file_get_contents($absolute) : false;
        $fileHash = is_string($fileContent) ? hash('sha256', $fileContent) : false;
        $hasFilesystemUrls = is_string($fileContent) && cms_multilingual_html_has_filesystem_urls($fileContent);
        $valid = !$hasFilesystemUrls
            && is_string($row['output_source_hash'] ?? null)
            && hash_equals((string) $row['source_hash'], (string) $row['output_source_hash'])
            && is_string($row['html_path'] ?? null)
            && hash_equals($relative, (string) $row['html_path'])
            && is_string($row['html_hash'] ?? null)
            && is_string($fileHash)
            && hash_equals((string) $row['html_hash'], $fileHash);
        if ($valid) continue;
        $insertEntry->execute(['target_key' => (string) $row['public_id']]);
        $queued += $insertEntry->rowCount() > 0 ? 1 : 0;
    }

    $articleHashes = $pdo->query(
        "SELECT source_hash FROM content_items
         WHERE content_type = 'article' AND status = 'published'
         ORDER BY published_at DESC, id DESC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $archiveHash = hash('sha256', implode('|', array_map('strval', $articleHashes)));

    $homepageQuery = $pdo->query(
        "SELECT c.id, c.source_hash
         FROM site_settings s
         INNER JOIN content_items c ON c.id = s.homepage_page_id
         WHERE s.id = 1 AND c.content_type = 'page' AND c.status = 'published'
         LIMIT 1"
    );
    $homepage = $homepageQuery->fetch(PDO::FETCH_ASSOC);
    $homepageHash = is_array($homepage)
        ? hash('sha256', 'homepage:' . (int) $homepage['id'] . ':' . (string) $homepage['source_hash'])
        : hash('sha256', 'archive:' . $archiveHash);

    $outputs = $pdo->prepare(
        'SELECT source_hash, html_path, html_hash FROM mod_multilingual_source_outputs WHERE output_key = :key LIMIT 1'
    );
    $checkOutput = static function (string $key, string $relative, string $expectedSourceHash) use ($outputs, $root): bool {
        $outputs->execute(['key' => $key]);
        $stored = $outputs->fetch(PDO::FETCH_ASSOC);
        $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $content = !is_link($absolute) && is_file($absolute) ? file_get_contents($absolute) : false;
        $fileHash = is_string($content) ? hash('sha256', $content) : false;
        return is_array($stored)
            && is_string($stored['source_hash'] ?? null)
            && hash_equals($expectedSourceHash, (string) $stored['source_hash'])
            && is_string($stored['html_path'] ?? null)
            && hash_equals($relative, (string) $stored['html_path'])
            && is_string($stored['html_hash'] ?? null)
            && is_string($fileHash)
            && !cms_multilingual_html_has_filesystem_urls((string) $content)
            && hash_equals((string) $stored['html_hash'], $fileHash);
    };

    $archiveValid = $checkOutput('site:archive', 'published/fa/blog/index.html', $archiveHash);
    $homepageValid = $checkOutput('site:home', 'published/fa/index.html', $homepageHash);
    if (!$archiveValid || !$homepageValid) {
        $queueSite = $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
             VALUES ('site', 'source-chrome', 'fa', 'source-html-backfill', 'pending')
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending',
                 attempts = 0, updated_at = CURRENT_TIMESTAMP"
        );
        $queueSite->execute();
        $queued += $queueSite->rowCount() > 0 ? 1 : 0;
    }
    return $queued;
}

function cms_multilingual_queue_rebuild(PDO $pdo, bool $force = false): int
{
    $locales = $pdo->query(
        'SELECT locale FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0'
    )->fetchAll(PDO::FETCH_COLUMN);
    $insert = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES (:target_type, :target_key, :locale, :reason, 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $count = 0;
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');

    $sourceRows = $pdo->query(
        "SELECT public_id, content_type, slug, source_hash
         FROM content_items WHERE status = 'published' ORDER BY public_id"
    )->fetchAll(PDO::FETCH_ASSOC);
    $sourceOutputLookup = $pdo->prepare(
        'SELECT source_hash, html_path, html_hash FROM mod_multilingual_source_outputs WHERE output_key = :key LIMIT 1'
    );
    foreach ($sourceRows as $sourceRow) {
        $key = 'entry:' . $sourceRow['public_id'];
        $sourceOutputLookup->execute(['key' => $key]);
        $stored = $sourceOutputLookup->fetch(PDO::FETCH_ASSOC);
        $relative = cms_multilingual_content_html_path('fa', (string) $sourceRow['content_type'], (string) $sourceRow['slug']);
        $output = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $outputHash = !is_link($output) && is_file($output) ? hash_file('sha256', $output) : false;
        $outdated = !is_array($stored)
            || !hash_equals((string) $stored['source_hash'], (string) $sourceRow['source_hash'])
            || !hash_equals((string) $stored['html_path'], $relative)
            || !is_string($outputHash)
            || !hash_equals((string) $stored['html_hash'], $outputHash);
        if ($force || $outdated) {
            $insert->execute([
                'target_type' => 'entry',
                'target_key' => $sourceRow['public_id'],
                'locale' => 'fa',
                'reason' => $force ? 'forced-rebuild' : 'source-html-outdated',
            ]);
            $count += $insert->rowCount() > 0 ? 1 : 0;
        }
    }

    $sourceArticles = $pdo->query(
        "SELECT source_hash FROM content_items
         WHERE content_type = 'article' AND status = 'published'
         ORDER BY published_at DESC, id DESC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $sourceArchiveHash = hash('sha256', implode('|', array_map('strval', $sourceArticles)));
    $homepageQuery = $pdo->query(
        "SELECT c.id, c.source_hash
         FROM site_settings s
         INNER JOIN content_items c ON c.id = s.homepage_page_id
         WHERE s.id = 1 AND c.content_type = 'page' AND c.status = 'published'
         LIMIT 1"
    );
    $homepage = $homepageQuery->fetch(PDO::FETCH_ASSOC);
    $homepageHash = is_array($homepage)
        ? hash('sha256', 'homepage:' . (int) $homepage['id'] . ':' . (string) $homepage['source_hash'])
        : hash('sha256', 'archive:' . $sourceArchiveHash);

    $archiveOutputLookup = $pdo->prepare(
        'SELECT source_hash, html_path, html_hash FROM mod_multilingual_source_outputs WHERE output_key = :key LIMIT 1'
    );
    $archiveOutputLookup->execute(['key' => 'site:archive']);
    $storedArchive = $archiveOutputLookup->fetch(PDO::FETCH_ASSOC);
    $sourceArchiveRelative = 'published/fa/blog/index.html';
    $sourceArchiveFile = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourceArchiveRelative);
    $sourceArchiveContent = !is_link($sourceArchiveFile) && is_file($sourceArchiveFile)
        ? file_get_contents($sourceArchiveFile) : false;
    $sourceArchiveFileHash = is_string($sourceArchiveContent) ? hash('sha256', $sourceArchiveContent) : false;
    $sourceArchiveOutdated = !is_array($storedArchive)
        || !is_string($storedArchive['source_hash'] ?? null)
        || !hash_equals($sourceArchiveHash, (string) $storedArchive['source_hash'])
        || !is_string($storedArchive['html_path'] ?? null)
        || !hash_equals($sourceArchiveRelative, (string) $storedArchive['html_path'])
        || !is_string($sourceArchiveFileHash)
        || cms_multilingual_html_has_filesystem_urls((string) $sourceArchiveContent)
        || !is_string($storedArchive['html_hash'] ?? null)
        || !hash_equals((string) $storedArchive['html_hash'], $sourceArchiveFileHash);

    $homeOutputLookup = $pdo->prepare(
        'SELECT source_hash, html_path, html_hash FROM mod_multilingual_source_outputs WHERE output_key = :key LIMIT 1'
    );
    $homeOutputLookup->execute(['key' => 'site:home']);
    $storedHome = $homeOutputLookup->fetch(PDO::FETCH_ASSOC);
    $sourceHomeRelative = 'published/fa/index.html';
    $sourceHomeFile = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourceHomeRelative);
    $sourceHomeContent = !is_link($sourceHomeFile) && is_file($sourceHomeFile)
        ? file_get_contents($sourceHomeFile) : false;
    $sourceHomeFileHash = is_string($sourceHomeContent) ? hash('sha256', $sourceHomeContent) : false;
    $sourceHomeOutdated = !is_array($storedHome)
        || !is_string($storedHome['source_hash'] ?? null)
        || !hash_equals($homepageHash, (string) $storedHome['source_hash'])
        || !is_string($storedHome['html_path'] ?? null)
        || !hash_equals($sourceHomeRelative, (string) $storedHome['html_path'])
        || !is_string($sourceHomeFileHash)
        || cms_multilingual_html_has_filesystem_urls((string) $sourceHomeContent)
        || !is_string($storedHome['html_hash'] ?? null)
        || !hash_equals((string) $storedHome['html_hash'], $sourceHomeFileHash);

    if ($force || $sourceArchiveOutdated || $sourceHomeOutdated) {
        $insert->execute([
            'target_type' => 'site',
            'target_key' => 'source-chrome',
            'locale' => 'fa',
            'reason' => $force ? 'forced-rebuild' : 'source-archive-outdated',
        ]);
        $count += $insert->rowCount() > 0 ? 1 : 0;
    }

    $entries = $pdo->query(
        "SELECT source_content_id, locale, content_type, slug, source_hash, html_hash
         FROM mod_multilingual_entries WHERE status = 'published'"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($entries as $entry) {
        if (!in_array($entry['locale'], $locales, true)) continue;
        $source = $pdo->prepare('SELECT source_hash FROM content_items WHERE public_id = :id');
        $source->execute(['id' => $entry['source_content_id']]);
        $currentHash = $source->fetchColumn();
        $outputRelative = cms_multilingual_content_html_path(
            (string) $entry['locale'],
            (string) $entry['content_type'],
            (string) $entry['slug']
        );
        $output = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $outputRelative);
        $outputHash = !is_link($output) && is_file($output) ? hash_file('sha256', $output) : false;
        if ($force || !is_string($currentHash) || !hash_equals((string) $entry['source_hash'], $currentHash)
            || is_link($output) || !is_file($output) || !is_string($outputHash)
            || !is_string($entry['html_hash']) || !hash_equals((string) $entry['html_hash'], $outputHash)) {
            $insert->execute([
                'target_type' => 'entry',
                'target_key' => $entry['source_content_id'],
                'locale' => $entry['locale'],
                'reason' => $force ? 'forced-rebuild' : 'entry-outdated-or-missing',
            ]);
            $count += $insert->rowCount() > 0 ? 1 : 0;
        }
    }

    $sharedSources = cms_multilingual_shared_sources($pdo);
    foreach ($locales as $locale) {
        $needsSharedRefresh = false;
        $sharedLookup = $pdo->prepare(
            "SELECT source_hash FROM mod_multilingual_shared
             WHERE locale = :locale AND component_key = :component_key AND status = 'approved' LIMIT 1"
        );
        foreach ($sharedSources as $shared) {
            $sharedLookup->execute(['locale' => $locale, 'component_key' => $shared['key']]);
            $storedHash = $sharedLookup->fetchColumn();
            if (!is_string($storedHash) || !hash_equals(hash('sha256', $shared['source']), $storedHash)) {
                $needsSharedRefresh = true;
                break;
            }
        }
        $archive = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $locale
            . DIRECTORY_SEPARATOR . 'blog' . DIRECTORY_SEPARATOR . 'index.html';
        if ($force || $needsSharedRefresh) {
            $count += cms_multilingual_queue_locale_refresh($pdo, (string) $locale);
        } elseif (is_link($archive) || !is_file($archive)) {
            $insert->execute([
                'target_type' => 'site',
                'target_key' => 'shared-chrome',
                'locale' => $locale,
                'reason' => 'archive-missing',
            ]);
            $count += $insert->rowCount() > 0 ? 1 : 0;
        }
    }
    return $count;
}

/** Create a private directory tree one segment at a time; symbolic links are never followed. */
function cms_multilingual_ensure_directory(string $root, array $segments): string
{
    if (is_link($root) || !is_dir($root) || realpath($root) === false) {
        throw new RuntimeException('ریشه ذخیره‌سازی ترجمه معتبر نیست.');
    }
    $path = rtrim($root, DIRECTORY_SEPARATOR);
    foreach ($segments as $segment) {
        if (!is_string($segment) || $segment === '' || $segment === '.' || $segment === '..'
            || preg_match('/\\A[\\p{L}\\p{M}\\p{N}\\x{200C}_-]+\\z/uD', $segment) !== 1) {
            throw new InvalidArgumentException('بخش مسیر فایل ترجمه معتبر نیست.');
        }
        $path .= DIRECTORY_SEPARATOR . $segment;
        if (is_link($path)) throw new RuntimeException('مسیر ذخیره ترجمه نمی‌تواند symlink باشد.');
        if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
            throw new RuntimeException('پوشه ذخیره ترجمه ساخته نشد.');
        }
        if (is_link($path) || realpath($path) === false
            || !cms_multilingual_path_within(realpath($path), realpath($root))) {
            throw new RuntimeException('مسیر ذخیره ترجمه از ریشه مجاز خارج شده است.');
        }
    }
    return $path;
}

function cms_multilingual_path_within(string $path, string $root): bool
{
    $path = rtrim(str_replace('\\', '/', $path), '/');
    $root = rtrim(str_replace('\\', '/', $root), '/');
    return $path === $root || str_starts_with($path, $root . '/');
}

/** Atomically replace one generated HTML file with a checked regular file. */
function cms_multilingual_write_html(string $directory, string $filename, string $html): string
{
    if (preg_match('/\\A[a-zA-Z0-9_-]+\\.(?:html|xml)\\z/D', $filename) !== 1
        || is_link($directory) || !is_dir($directory) || !is_writable($directory)
        || preg_match('//u', $html) !== 1 || strlen($html) > 33554432) {
        throw new InvalidArgumentException('مقصد یا محتوای HTML ترجمه معتبر نیست.');
    }
    $path = $directory . DIRECTORY_SEPARATOR . $filename;
    if (is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new RuntimeException('فایل مقصد HTML معتبر نیست.');
    }
    $temporary = $path . '.tmp.' . bin2hex(random_bytes(8));
    $handle = @fopen($temporary, 'x+b');
    if ($handle === false) throw new RuntimeException('فایل موقت HTML ساخته نشد.');
    try {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) {
            throw new RuntimeException('مجوز فایل موقت HTML امن نشد.');
        }
        $length = strlen($html);
        $written = 0;
        while ($written < $length) {
            $count = fwrite($handle, substr($html, $written));
            if (!is_int($count) || $count < 1) throw new RuntimeException('نوشتن HTML کامل نشد.');
            $written += $count;
        }
        if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
            throw new RuntimeException('همگام‌سازی HTML ناموفق بود.');
        }
    } catch (Throwable $exception) {
        fclose($handle);
        @unlink($temporary);
        throw $exception;
    }
    fclose($handle);
    if (is_link($path) || !@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('انتشار اتمیک فایل HTML ناموفق بود.');
    }
    if (PHP_OS_FAMILY !== 'Windows') @chmod($path, 0600);
    return $path;
}

/** Persist integrity metadata for generated Persian HTML without storing its body in SQL. */
function cms_multilingual_store_source_output(
    PDO $pdo,
    string $outputKey,
    ?string $sourceId,
    string $sourceHash,
    string $relativePath,
    string $htmlHash,
    ?string $contentType = null
): void {
    if (($contentType !== null && !in_array($contentType, ['page', 'article'], true))
        || preg_match('/\\A[A-Za-z0-9:-]{1,190}\\z/D', $outputKey) !== 1
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $sourceHash) !== 1
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $htmlHash) !== 1
        || preg_match('/\\Apublished\\/fa\\/(?:article\\/)?[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\\/index\\.html\\z/uD', $relativePath) !== 1
            && $relativePath !== 'published/fa/blog/index.html'
            && $relativePath !== 'published/fa/index.html') {
        throw new InvalidArgumentException('فراداده خروجی فارسی معتبر نیست.');
    }
    $statement = $pdo->prepare(
        'INSERT INTO mod_multilingual_source_outputs
            (output_key, source_content_id, content_type, source_hash, html_path, html_hash)
         VALUES (:output_key, :source_content_id, :content_type, :source_hash, :html_path, :html_hash)
         ON DUPLICATE KEY UPDATE source_content_id = VALUES(source_content_id),
            content_type = VALUES(content_type), source_hash = VALUES(source_hash),
            html_path = VALUES(html_path), html_hash = VALUES(html_hash)'
    );
    $statement->execute([
        'output_key' => $outputKey,
        'source_content_id' => $sourceId,
        'content_type' => $contentType,
        'source_hash' => $sourceHash,
        'html_path' => $relativePath,
        'html_hash' => $htmlHash,
    ]);
}

/** Save a validated translation as an HTML fragment and index only its metadata in SQL. */
function cms_multilingual_shared_value(PDO $pdo, string $locale, string $key, string $source): string
{
    if ($locale === 'fa') return $source;
    $statement = $pdo->prepare(
        "SELECT translation FROM mod_multilingual_shared
         WHERE locale = :locale AND component_key = :component_key
           AND source_hash = :source_hash AND status = 'approved' LIMIT 1"
    );
    $statement->execute([
        'locale' => $locale,
        'component_key' => $key,
        'source_hash' => hash('sha256', $source),
    ]);
    $translation = $statement->fetchColumn();
    if (!is_string($translation) || $translation === '') return $source;
    // Do not display copied Persian prose or untranslated legal company names.
    if (cms_multilingual_translation_is_source_copy($source, $translation, $locale)
        || !cms_multilingual_translation_preserves_protected_tokens($source, $translation, $locale)) return $source;
    return $translation;
}

/** Menu destinations are intentionally never localized or translated. */
/** Resolve the canonical site origin in HTTP and CLI contexts. */
function cms_multilingual_site_origin(): string
{
    static $cached = null;
    if (is_string($cached)) return $cached;
    $origin = '';
    $publicOrigin = getenv('CMS_PUBLIC_SITE_ORIGIN');
    $publicOrigin = is_string($publicOrigin) ? trim($publicOrigin) : '';
    // CLI maintenance workers have no HTTP_HOST. Permit an explicit deployment
    // origin for one CLI invocation; web requests remain config/host-derived.
    if (PHP_SAPI === 'cli') {
        $cliOrigin = getenv('CMS_SITE_ORIGIN');
        if (is_string($cliOrigin) && trim($cliOrigin) !== '') {
            $origin = trim($cliOrigin);
        }
    }
    $configPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'config.php';
    if (!is_link($configPath) && is_file($configPath) && is_readable($configPath)) {
        $config = require $configPath;
        if ($origin === '' && is_array($config) && is_string($config['site_origin'] ?? null)) {
            $origin = trim($config['site_origin']);
        }
        if ($publicOrigin === '' && is_array($config) && is_string($config['public_site_origin'] ?? null)) {
            $publicOrigin = trim($config['public_site_origin']);
        }
    }
    if ($origin === '' && isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
        $scheme = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
        $origin = $scheme . '://' . $_SERVER['HTTP_HOST'];
    }
    if ($origin === '' && $publicOrigin !== '') $origin = $publicOrigin;
    if ($origin === '') return $cached = '';
    $origin = rtrim($origin, '/');
    $parts = parse_url($origin);
    $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
    $isLocalOrigin = in_array($host, ['localhost', '127.0.0.1', '::1'], true)
        || str_ends_with($host, '.local')
        || str_ends_with($host, '.localhost');
    if ($isLocalOrigin) {
        // Static HTML and sitemap canonicals must never advertise a developer hostname
        // or fall back to a domain belonging to a particular installation.
        if ($publicOrigin === '') return $cached = '';
        $origin = rtrim($publicOrigin, '/');
        $parts = parse_url($origin);
    }
    if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || !isset($parts['host']) || $parts['host'] === ''
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || isset($parts['path']) && $parts['path'] !== '') {
        throw new RuntimeException('مبدأ دامنه سایت در تنظیمات معتبر نیست.');
    }
    return $cached = strtolower((string) $parts['scheme']) . '://' . $parts['host']
        . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
}

/** Assemble a complete standalone HTML document with one shared translated menu and footer. */
/** Build the one reusable header/footer fragment for a locale. */
function cms_multilingual_build_shared_chrome(PDO $pdo, string $locale, bool $force = false): array
{
    static $built = [];
    if (!$force && isset($built[$locale])) {
        $cachedRoot = realpath(dirname(__DIR__, 2));
        $cacheValid = $cachedRoot !== false;
        foreach ($built[$locale] as $cachedPath) {
            $cachedFile = $cachedRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $cachedPath);
            if (is_link($cachedFile) || !is_file($cachedFile)) {
                $cacheValid = false;
                break;
            }
        }
        if ($cacheValid) return $built[$locale];
        unset($built[$locale]);
    }
    require_once dirname(__DIR__, 2) . '/app/settings_repository.php';
    require_once dirname(__DIR__, 2) . '/app/menu_repository.php';
    require_once dirname(__DIR__, 2) . '/app/content_renderer.php';
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1) {
        throw new InvalidArgumentException('زبان اجزای مشترک معتبر نیست.');
    }
    $settings = cms_settings_repository_get($pdo);
    $basePath = ''; // Published HTML and sitemap URLs are always rooted at the domain, never the installation folder.
    $urlPrefix = cms_multilingual_language_prefix($pdo, $locale);
    $siteName = cms_multilingual_shared_value($pdo, $locale, 'site:footer:site_name', (string) ($settings['site_name'] ?? ''));
    $taglineSource = (string) ($settings['site_tagline'] ?? '');
    $tagline = $taglineSource !== ''
        ? cms_multilingual_shared_value($pdo, $locale, 'site:footer:tagline', $taglineSource)
        : '';
    $homeHref = $urlPrefix === '' ? $basePath . '/' : $basePath . '/' . $urlPrefix . '/';
    $menu = null;
    if (is_string($settings['primary_menu_slug'] ?? null) && $settings['primary_menu_slug'] !== '') {
        $menu = cms_menu_repository_find_published_by_slug($pdo, $settings['primary_menu_slug']);
    }
    $menuDisplayClass = is_array($menu) && !empty($menu['overlay_enabled']) ? ' menu-overlay' : (is_array($menu) && !empty($menu['sticky_enabled']) ? ' menu-sticky' : '');
    $customMenuRawHtml = is_array($menu) && is_string($menu['custom_html'] ?? null)
        ? $menu['custom_html'] : '';
    $customMenuHasSwitcherToken = str_contains($customMenuRawHtml, '{{KAVEH_LANGUAGE_SWITCHER}}');
    $customMenuHtml = trim($customMenuRawHtml) !== ''
        ? cms_content_render_sanitize_html($customMenuRawHtml, true) : '';
    if ($customMenuHtml !== '' && is_array($menu)) {
        $customMenuHtml = cms_multilingual_translate_shared_html(
            $pdo,
            $locale,
            $customMenuHtml,
            cms_multilingual_menu_html_key_prefix((string) $menu['slug'])
        );
        $customMenuHtml = cms_multilingual_localize_shared_html_links($customMenuHtml, $locale, $basePath, $urlPrefix);
    }
    if ($customMenuHasSwitcherToken) {
        $customMenuHtml = str_contains($customMenuHtml, '{{KAVEH_LANGUAGE_SWITCHER}}')
            ? str_replace('{{KAVEH_LANGUAGE_SWITCHER}}', '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->', $customMenuHtml)
            : $customMenuHtml . '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->';
    }
    if (cms_multilingual_custom_html_has_root_tag($customMenuHtml, 'header')) {
        // A page-builder header is already a complete semantic header. Do not nest it
        // inside a second header/nav shell or wrap its existing navigation in another nav.
        $header = cms_multilingual_custom_html_ensure_switcher_slot($customMenuHtml);
    } else {
        $header = '<header class="public-header' . $menuDisplayClass . '"><a class="public-brand" href="'
            . cms_content_render_escape($homeHref) . '">' . cms_content_render_escape($siteName) . '</a>';
        if (is_array($menu) && ($menu['items'] !== [] || $customMenuHtml !== '')) {
            $grouped = [];
            foreach ($menu['items'] as $item) {
                $parent = $item['parent_id'] === null ? 'root' : (string) $item['parent_id'];
                $grouped[$parent][] = $item;
            }
            $menuSlug = (string) $menu['slug'];
            $switcherMenuItemAdded = false;
            $renderItems = static function (array $items) use (&$renderItems, &$switcherMenuItemAdded, $grouped, $pdo, $locale, $basePath, $urlPrefix, $menuSlug): string {
                $html = '<ul>';
                foreach ($items as $item) {
                    $key = 'menu:' . $menuSlug . ':item:' . (int) $item['id'] . ':title';
                    $label = cms_multilingual_shared_value($pdo, $locale, $key, (string) $item['title']);
                    // URLs are identifiers/destinations, not translatable text; preserve the source value exactly.
                    $url = (string) $item['url'];
                    if (in_array($url, ['#kaveh-language-switcher', 'kaveh:language-switcher'], true)) {
                        $html .= '<li class="kaveh-language-switcher-menu-item"><!--KAVEH_LANGUAGE_SWITCHER_SLOT--></li>';
                        $switcherMenuItemAdded = true;
                        continue;
                    }
                    if (($item['link_type'] ?? 'static') === 'dynamic' && str_starts_with($url, '/')) {
                        $url = rtrim($basePath, '/') . '/' . ($urlPrefix !== '' ? $urlPrefix . '/' : '') . ltrim($url, '/');
                    }
                    $target = $item['target'] === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
                    $html .= '<li><a href="' . cms_content_render_escape($url) . '"' . $target . '>'
                        . cms_content_render_escape($label) . '</a>';
                    $children = $grouped[(string) $item['id']] ?? [];
                    if ($children !== []) $html .= $renderItems($children);
                    $html .= '</li>';
                }
                return $html . '</ul>';
            };
            if ($customMenuHtml !== '' && cms_multilingual_custom_html_has_root_tag($customMenuHtml, 'nav')) {
                $header .= cms_multilingual_custom_html_ensure_switcher_slot($customMenuHtml);
            } else {
                $toggle = cms_multilingual_shared_value($pdo, $locale, 'nav:menu_toggle', 'فهرست سایت');
                $navigationHtml = $customMenuHtml !== '' ? $customMenuHtml : $renderItems($grouped['root'] ?? []);
                if (!$switcherMenuItemAdded && !str_contains($navigationHtml, '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->')) {
                    $navigationHtml = cms_multilingual_custom_html_ensure_switcher_slot($navigationHtml);
                }
                $primaryNavigationLabel = cms_multilingual_shared_value($pdo, $locale, 'nav:primary_label', 'ناوبری اصلی');
                $header .= '<button class="public-menu-toggle" type="button" aria-controls="public-navigation" aria-expanded="false">'
                    . cms_content_render_escape($toggle) . '</button><nav class="public-nav" id="public-navigation" aria-label="'
                    . cms_content_render_escape($primaryNavigationLabel) . '">'
                    . $navigationHtml . '</nav>';
            }
        } else {
            // Keep the page-specific language switcher inside the header even without a primary menu.
            $header .= '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->';
        }
        if ($tagline !== '') $header .= '<p>' . cms_content_render_escape($tagline) . '</p>';
        $header .= '</header>';
    }
    // The page-specific language switcher is injected into the existing header slot at serve time.

    $email = (string) ($settings['contact_email'] ?? '');
    $phone = (string) ($settings['contact_phone'] ?? '');
    $phoneAscii = strtr($phone, [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ]);
    $phoneLink = preg_replace('/[^+0-9]/', '', $phoneAscii) ?: '';
    if (strtolower(explode('-', $locale)[0]) === 'en') $phone = $phoneAscii;
    $customFooterHtml = is_string($settings['footer_html'] ?? null) && trim($settings['footer_html']) !== ''
        ? cms_content_render_sanitize_html($settings['footer_html'], true) : '';
    $customFooterHtml = cms_multilingual_translate_shared_html($pdo, $locale, $customFooterHtml, 'site:footer:custom-html');
    $customFooterHtml = cms_multilingual_localize_shared_html_links($customFooterHtml, $locale, $basePath, $urlPrefix);
    $footerMenuSlug = is_string($settings['footer_menu_slug'] ?? null) ? $settings['footer_menu_slug'] : '';
    $footerMenu = $footerMenuSlug !== '' ? cms_menu_repository_find_published_by_slug($pdo, $footerMenuSlug) : null;
    $footerMenuCustomHtml = is_array($footerMenu) && is_string($footerMenu['custom_html'] ?? null) && trim($footerMenu['custom_html']) !== '' ? cms_content_render_sanitize_html($footerMenu['custom_html'], true) : '';
    if ($footerMenuCustomHtml !== '' && is_array($footerMenu)) {
        $footerMenuCustomHtml = cms_multilingual_translate_shared_html(
            $pdo,
            $locale,
            $footerMenuCustomHtml,
            cms_multilingual_menu_html_key_prefix((string) $footerMenu['slug'])
        );
        $footerMenuCustomHtml = cms_multilingual_localize_shared_html_links($footerMenuCustomHtml, $locale, $basePath, $urlPrefix);
    }
    $customFooterOwnsSemanticRoot = $customFooterHtml !== ''
        && cms_multilingual_custom_html_has_root_tag($customFooterHtml, 'footer');
    $footer = $customFooterOwnsSemanticRoot ? $customFooterHtml : '<footer class="public-footer">';
    if ($customFooterHtml === '') {
        $footer .= '<span>' . cms_content_render_escape($siteName) . '</span>';
        if ($email !== '') $footer .= '<a href="mailto:' . cms_content_render_escape($email) . '">' . cms_content_render_escape($email) . '</a>';
        if ($phoneLink !== '') $footer .= '<a href="tel:' . cms_content_render_escape($phoneLink) . '">' . cms_content_render_escape($phone) . '</a>';
    }
    if ($footerMenuCustomHtml !== '') {
        $footer .= '<div class="public-footer-nav">' . $footerMenuCustomHtml . '</div>';
    } elseif (is_array($footerMenu) && $footerMenu['items'] !== []) {
        $footerItemsByParent = [];
        foreach ($footerMenu['items'] as $footerItem) {
            $parentKey = $footerItem['parent_id'] === null ? 'root' : (string) $footerItem['parent_id'];
            $footerItemsByParent[$parentKey][] = $footerItem;
        }
        $renderFooterItems = static function (array $items) use (&$renderFooterItems, $footerItemsByParent, $pdo, $locale, $basePath, $urlPrefix, $footerMenu): string {
            $html = '<ul>';
            foreach ($items as $footerItem) {
                $key = 'menu:' . (string) $footerMenu['slug'] . ':item:' . (int) $footerItem['id'] . ':title';
                $label = cms_multilingual_shared_value($pdo, $locale, $key, (string) $footerItem['title']);
                $url = (string) $footerItem['url'];
                if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
                    $url = rtrim($basePath, '/') . '/' . ($urlPrefix !== '' ? $urlPrefix . '/' : '') . ltrim($url, '/');
                }
                $target = $footerItem['target'] === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
                $html .= '<li><a href="' . cms_content_render_escape($url) . '"' . $target . '>' . cms_content_render_escape($label) . '</a>';
                $children = $footerItemsByParent[(string) $footerItem['id']] ?? [];
                if ($children !== []) $html .= $renderFooterItems($children);
                $html .= '</li>';
            }
            return $html . '</ul>';
        };
        $footerNavigationLabel = cms_multilingual_shared_value($pdo, $locale, 'nav:footer_label', 'پیوندهای فوتر');
        $footer .= '<nav class="public-footer-nav" aria-label="' . cms_content_render_escape($footerNavigationLabel) . '">'
            . $renderFooterItems($footerItemsByParent['root'] ?? []) . '</nav>';
    }
    if (!$customFooterOwnsSemanticRoot) {
        $footer .= '</footer>';
    }

    try {
        cms_multilingual_assert_target_html_localized($header, $locale);
        cms_multilingual_assert_target_html_localized($footer, $locale);
    } catch (DomainException $exception) {
        error_log('Multilingual shared chrome rebuild deferred for ' . $locale . ': ' . substr($exception->getMessage(), 0, 500));
        return ['status' => 'needs_translation', 'locale' => $locale];
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $directory = cms_multilingual_ensure_directory($root, ['published', $locale, '_shared']);
    $written = [];
    foreach (['header.html' => $header, 'footer.html' => $footer] as $filename => $html) {
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        $current = !is_link($path) && is_file($path) ? file_get_contents($path) : false;
        if (!is_string($current) || !hash_equals(hash('sha256', $current), hash('sha256', $html))) {
            cms_multilingual_write_html($directory, $filename, $html);
        }
        $written[] = 'published/' . $locale . '/_shared/' . $filename;
    }
    $built[$locale] = $written;
    if ($locale === 'fa') cms_multilingual_sync_source_tree_to_enabled_locales($pdo);
    return $written;
}

/** Detect whether the shared header/footer contains content built with the page section builder. */
function cms_multilingual_shared_chrome_uses_builder(PDO $pdo): bool
{
    $settings = cms_settings_repository_get($pdo);
    $htmlCandidates = [
        is_string($settings['footer_html'] ?? null) ? $settings['footer_html'] : '',
    ];
    foreach (['primary_menu_slug', 'footer_menu_slug'] as $settingKey) {
        $slug = $settings[$settingKey] ?? null;
        if (!is_string($slug) || $slug === '') continue;
        $menu = cms_menu_repository_find_published_by_slug($pdo, $slug);
        if (is_array($menu) && is_string($menu['custom_html'] ?? null)) {
            $htmlCandidates[] = $menu['custom_html'];
        }
    }
    foreach ($htmlCandidates as $candidate) {
        // Builder asset detection must not silently fail when the optional DOM extension is unavailable.
        if (preg_match('/<div\\b[^>]*\\bdata-cms-builder\\s*=\\s*(["\\x27])1\\1/i', $candidate) === 1
            || cms_content_render_html_has_builder_marker($candidate)) return true;
    }
    return false;
}

/**
 * Render language names in the destination page language. Native labels can
 * contain Persian/Arabic text and must not leak untranslated text into a target
 * locale's visible/accessibility content.
 */
function cms_multilingual_language_display_name(string $pageLocale, string $languageLocale, string $nativeName): string
{
    $labels = [
        'en' => [
            'fa' => 'Persian', 'ar' => 'Arabic', 'en' => 'English',
            'fr-FR' => 'French', 'ru' => 'Russian', 'zh-CN' => 'Chinese', 'tr-TR' => 'Turkish',
        ],
        'ar' => [
            'fa' => 'الفارسية', 'ar' => 'العربية', 'en' => 'الإنجليزية',
            'fr-FR' => 'الفرنسية', 'ru' => 'الروسية', 'zh-CN' => 'الصينية', 'tr-TR' => 'التركية',
        ],
        'fa' => [
            'fa' => 'فارسی', 'ar' => 'عربی', 'en' => 'انگلیسی',
            'fr-FR' => 'فرانسوی', 'ru' => 'روسی', 'zh-CN' => 'چینی', 'tr-TR' => 'ترکی',
        ],
        'fr' => [
            'fa' => 'persan', 'ar' => 'arabe', 'en' => 'anglais',
            'fr-FR' => 'français', 'ru' => 'russe', 'zh-CN' => 'chinois', 'tr-TR' => 'turc',
        ],
        'ru' => [
            'fa' => 'персидский', 'ar' => 'арабский', 'en' => 'английский',
            'fr-FR' => 'французский', 'ru' => 'русский', 'zh-CN' => 'китайский', 'tr-TR' => 'турецкий',
        ],
        'tr' => [
            'fa' => 'Farsça', 'ar' => 'Arapça', 'en' => 'İngilizce',
            'fr-FR' => 'Fransızca', 'ru' => 'Rusça', 'zh-CN' => 'Çince', 'tr-TR' => 'Türkçe',
        ],
        'zh' => [
            'fa' => '波斯语', 'ar' => '阿拉伯语', 'en' => '英语',
            'fr-FR' => '法语', 'ru' => '俄语', 'zh-CN' => '中文', 'tr-TR' => '土耳其语',
        ],
    ];
    $pageLanguage = strtolower(explode('-', $pageLocale, 2)[0]);
    $localized = $labels[$pageLanguage][$languageLocale] ?? null;
    if (is_string($localized) && $localized !== '') return $localized;

    // Unknown language names fall back to English identifiers rather than
    // leaking a source-language label into a translated public page.
    return match ($languageLocale) {
        'fa' => 'Persian',
        'ar' => 'Arabic',
        'en' => 'English',
        'fr-FR' => 'French',
        'ru' => 'Russian',
        'zh-CN' => 'Chinese',
        'tr-TR' => 'Turkish',
        default => $nativeName,
    };
}

function cms_multilingual_build_document(
    PDO $pdo,
    string $locale,
    string $direction,
    string $title,
    string $description,
    string $bodyHtml,
    string $canonicalPath,
    string $contentType,
    string $sourceId,
    ?string $robots = null,
    ?array $archiveContext = null,
    string $translationExcerpt = '',
    string $seoKeyword = '',
    ?array $featuredImage = null
): string {
    $direction = cms_multilingual_locale_direction($locale);
    if ($robots === null) {
        static $robotsCache = [];
        $robotsCacheKey = spl_object_id($pdo) . ':' . $locale;
        if (!array_key_exists($robotsCacheKey, $robotsCache)) {
            $robotsQuery = $pdo->prepare('SELECT robots FROM mod_multilingual_languages WHERE locale = :locale LIMIT 1');
            $robotsQuery->execute(['locale' => $locale]);
            $configuredRobots = $robotsQuery->fetchColumn();
            $robotsCache[$robotsCacheKey] = is_string($configuredRobots) ? $configuredRobots : 'index,follow';
        }
        $robots = $robotsCache[$robotsCacheKey];
    }
    if (!in_array($robots, ['index,follow', 'index,nofollow', 'noindex,follow', 'noindex,nofollow'], true)) {
        throw new InvalidArgumentException('تنظیم robots خروجی چندزبانه معتبر نیست.');
    }
    require_once dirname(__DIR__, 2) . '/app/settings_repository.php';
    require_once dirname(__DIR__, 2) . '/app/menu_repository.php';
    require_once dirname(__DIR__, 2) . '/app/content_renderer.php';
    require_once dirname(__DIR__, 2) . '/app/assets.php';
    require_once dirname(__DIR__, 2) . '/app/media_repository.php';
    $faviconLink = cms_media_repository_favicon_link($pdo);
    $featuredImageMetadata = cms_multilingual_featured_image_metadata($featuredImage, cms_multilingual_site_origin());
    $seoKeyword = trim($seoKeyword);
    $basePath = ''; // Published HTML and sitemap URLs are always rooted at the domain, never the installation folder.
    $urlPrefix = cms_multilingual_language_prefix($pdo, $locale);
    $isSelectedHomepage = false;
    if ($sourceId !== '' && $contentType === 'page') {
        $homepageSource = $pdo->query(
            "SELECT c.public_id FROM site_settings s
             INNER JOIN content_items c ON c.id = s.homepage_page_id
             WHERE s.id = 1 AND c.content_type = 'page' AND c.status = 'published' LIMIT 1"
        )->fetchColumn();
        $isSelectedHomepage = is_string($homepageSource) && hash_equals($homepageSource, $sourceId);
        if ($isSelectedHomepage && $locale !== 'fa') {
            $verifiedHomepage = $pdo->prepare(
                "SELECT 1 FROM mod_multilingual_entries
                 WHERE source_content_id = :source_id AND locale = :locale
                   AND content_type = 'page' AND status = 'published' AND equivalence_verified = 1
                 LIMIT 1"
            );
            $verifiedHomepage->execute(['source_id' => $sourceId, 'locale' => $locale]);
            $isSelectedHomepage = $verifiedHomepage->fetchColumn() !== false;
        }
    }
    if ($isSelectedHomepage) $canonicalPath = $urlPrefix !== '' ? $urlPrefix . '/' : '';
    $canonical = rtrim(cms_multilingual_site_origin(), '/') . rtrim($basePath, '/') . '/' . ltrim($canonicalPath, '/');
    $escapedTitle = cms_content_render_escape($title);
    $sourceIdentityAttribute = $sourceId !== '' && preg_match('/\\A[A-Z0-9]{26}\\z/D', $sourceId) === 1
        ? ' data-cms-source-id="' . cms_content_render_escape($sourceId) . '"'
        : '';
    $html = '<!doctype html><html' . $sourceIdentityAttribute . ' lang="' . cms_content_render_escape($locale) . '" dir="'
        . cms_content_render_escape($direction) . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<base href="' . cms_content_render_escape(($basePath === '' ? '/' : $basePath . '/')) . '">'
        . '<title>' . $escapedTitle . '</title>' . $faviconLink;
    if ($description !== '') $html .= '<meta name="description" content="' . cms_content_render_escape($description) . '">';
    if ($seoKeyword !== '') $html .= '<meta name="keywords" content="' . cms_content_render_escape($seoKeyword) . '">';
    $html .= '<meta name="robots" content="' . cms_content_render_escape($robots) . '">'
        . '<meta property="og:type" content="' . ($contentType === 'article' && $sourceId !== '' ? 'article' : 'website') . '">'
        . '<meta property="og:title" content="' . cms_content_render_escape($title) . '">'
        . '<meta property="og:description" content="' . cms_content_render_escape($description) . '">'
        . '<meta property="og:url" content="' . cms_content_render_escape($canonical) . '">'
        . '<meta property="og:locale" content="' . cms_content_render_escape($locale) . '">'
        . '<meta name="twitter:title" content="' . cms_content_render_escape($title) . '">'
        . '<meta name="twitter:description" content="' . cms_content_render_escape($description) . '">'
        . '<meta name="twitter:card" content="' . ($featuredImageMetadata['url'] !== '' ? 'summary_large_image' : 'summary') . '">'
        . $featuredImageMetadata['head'];
    $structuredData = [
        '@context' => 'https://schema.org',
        '@type' => $contentType === 'article' && $sourceId !== '' ? 'Article' : 'WebPage',
        'headline' => $title,
        'description' => $description,
        'url' => $canonical,
        'inLanguage' => $locale,
    ];
    if ($featuredImageMetadata['url'] !== '') {
        $structuredData['image'] = [
            '@type' => 'ImageObject',
            'url' => $featuredImageMetadata['url'],
            'caption' => $featuredImageMetadata['alt'],
        ];
    }
    $html .= '<script type="application/ld+json">'
        . json_encode($structuredData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR)
        . '</script>';
    $homeHref = $urlPrefix === '' ? $basePath . '/' : $basePath . '/' . $urlPrefix . '/';
    $alternateLinks = '';
    $languageLinks = [];
    $sourceRow = null;
    $sourceLanguage = $pdo->query(
        "SELECT native_name, robots FROM mod_multilingual_languages WHERE locale = 'fa' LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    $sourceLocaleIndexable = is_array($sourceLanguage)
        && str_starts_with((string) ($sourceLanguage['robots'] ?? ''), 'index,');
    if ($sourceId !== '') {
        $sourceQuery = $pdo->prepare('SELECT content_type, slug, status, robots FROM content_items WHERE public_id = :id LIMIT 1');
        $sourceQuery->execute(['id' => $sourceId]);
        $sourceRow = $sourceQuery->fetch(PDO::FETCH_ASSOC);
    }
    if (is_array($sourceRow) && ($sourceRow['status'] ?? '') === 'published') {
        $sourcePath = $isSelectedHomepage
            ? rtrim(cms_multilingual_site_origin(), '/') . rtrim($basePath, '/') . '/'
            : rtrim(cms_multilingual_site_origin(), '/') . rtrim($basePath, '/') . '/'
                . cms_multilingual_content_url_path('', (string) $sourceRow['content_type'], (string) $sourceRow['slug']);
        $sourceName = cms_multilingual_language_display_name($locale, 'fa', is_string($sourceLanguage['native_name'] ?? null) ? $sourceLanguage['native_name'] : 'فارسی');
        $sourceLinkPath = $isSelectedHomepage
            ? rtrim($basePath, '/') . '/'
            : rtrim($basePath, '/') . '/' . cms_multilingual_content_url_path(
                '',
                (string) $sourceRow['content_type'],
                (string) $sourceRow['slug']
            );
        $sourceRobots = is_string($sourceRow['robots'] ?? null) ? (string) $sourceRow['robots'] : (string) ($sourceLanguage['robots'] ?? 'index,follow');
        $sourceLocaleIndexable = str_starts_with($sourceRobots, 'index,');
        $currentLocaleIndexable = str_starts_with($robots, 'index,');
        $alternates = $pdo->prepare(
            "SELECT e.locale, e.content_type, e.slug, l.native_name, l.url_prefix, e.equivalence_verified, COALESCE(e.robots, l.robots) AS robots
             FROM mod_multilingual_entries e
             INNER JOIN mod_multilingual_languages l ON l.locale = e.locale AND l.is_enabled = 1 AND l.is_public_ready = 1 AND l.is_source = 0
             WHERE e.source_content_id = :source_id AND e.content_type = :content_type
               AND e.status = 'published'
             ORDER BY e.locale"
        );
        $alternates->execute(['source_id' => $sourceId, 'content_type' => (string) $sourceRow['content_type']]);
        $alternateRows = $alternates->fetchAll(PDO::FETCH_ASSOC);
        $currentLocaleFound = $locale === 'fa';
        $currentLocaleVerified = $locale === 'fa';
        foreach ($alternateRows as $alternate) {
            if ((string) $alternate['locale'] === $locale) {
                $currentLocaleFound = true;
                $currentLocaleVerified = (int) ($alternate['equivalence_verified'] ?? 0) === 1;
                break;
            }
        }
        // Keep verified destinations in the user switcher, but advertise only indexable
        // equivalents to search engines. A noindex current page emits no hreflang set.
        if ($currentLocaleFound) {
            if ($locale !== 'fa') {
                $languageLinks[] = '<a href="' . cms_content_render_escape($sourceLinkPath) . '" hreflang="fa">'
                    . cms_content_render_escape($sourceName) . '</a>';
            }
            if ($currentLocaleVerified && $currentLocaleIndexable && $sourceLocaleIndexable) {
                $alternateLinks .= '<link rel="alternate" hreflang="fa" href="' . cms_content_render_escape($sourcePath) . '">'
                    . '<link rel="alternate" hreflang="x-default" href="' . cms_content_render_escape($sourcePath) . '">';
            }
            foreach ($alternateRows as $alternate) {
                $isCurrentLocale = (string) $alternate['locale'] === $locale;
                $path = $isSelectedHomepage
                    ? rtrim(cms_multilingual_site_origin(), '/') . rtrim($basePath, '/') . '/'
                        . (string) $alternate['url_prefix'] . '/'
                    : ($isCurrentLocale
                        ? $canonical
                        : rtrim(cms_multilingual_site_origin(), '/') . rtrim($basePath, '/') . '/'
                            . cms_multilingual_content_url_path((string) $alternate['url_prefix'], (string) $alternate['content_type'], (string) $alternate['slug']));
                if ($currentLocaleVerified && (int) ($alternate['equivalence_verified'] ?? 0) === 1
                    && $currentLocaleIndexable && str_starts_with((string) ($alternate['robots'] ?? ''), 'index,')) {
                    $alternateLinks .= '<link rel="alternate" hreflang="' . cms_content_render_escape($alternate['locale'])
                        . '" href="' . cms_content_render_escape($path) . '">';
                }
                $switcherPath = $isSelectedHomepage
                    ? rtrim($basePath, '/') . '/' . trim((string) $alternate['url_prefix'], '/') . '/'
                    : rtrim($basePath, '/') . '/' . cms_multilingual_content_url_path(
                        (string) $alternate['url_prefix'],
                        (string) $alternate['content_type'],
                        (string) $alternate['slug']
                    );
                if (!$isCurrentLocale) {
                    $languageLinks[] = '<a href="' . cms_content_render_escape($switcherPath) . '" hreflang="'
                        . cms_content_render_escape($alternate['locale']) . '">'
                        . cms_content_render_escape(cms_multilingual_language_display_name($locale, (string) $alternate['locale'], (string) $alternate['native_name'])) . '</a>';
                }
            }

        }
    } elseif ($sourceId === '') {
        $isArticleArchive = $archiveContext !== null
            || preg_match('~(?:^|/)blog(?:/|$)~', '/' . ltrim($canonicalPath, '/')) === 1;
        $archivePage = max(1, (int) ($archiveContext['page'] ?? 1));
        $archiveCategoryId = isset($archiveContext['source_category_id'])
            ? (int) $archiveContext['source_category_id'] : 0;
        $sourceArchivePath = '/';
        $archiveSourceValid = true;
        if (!$isArticleArchive) {
            $homepageSettings = cms_settings_repository_get($pdo);
            $selectedHomepageId = $homepageSettings['homepage_page_id'] ?? null;
            // A locale-root archive is not an equivalent homepage when a specific page is selected.
            if ($selectedHomepageId !== null && ctype_digit((string) $selectedHomepageId)
                && (int) $selectedHomepageId > 0) {
                $archiveSourceValid = false;
            }
        }
        if ($isArticleArchive) {
            $sourceArchivePath = '/blog' . ($archivePage > 1 ? '/page/' . $archivePage : '') . '/';
            if ($archiveCategoryId > 0) {
                $sourceCategory = $pdo->prepare('SELECT slug FROM content_categories WHERE id = :id LIMIT 1');
                $sourceCategory->execute(['id' => $archiveCategoryId]);
                $sourceCategorySlug = $sourceCategory->fetchColumn();
                if (!is_string($sourceCategorySlug) || $sourceCategorySlug === '') {
                    $archiveSourceValid = false;
                } else {
                    $sourceArchivePath = '/blog/category/' . rawurlencode($sourceCategorySlug)
                        . ($archivePage > 1 ? '/page/' . $archivePage : '') . '/';
                }
            }
        }
        if ($archiveSourceValid && $isArticleArchive) {
            if ($archiveCategoryId > 0) {
                $sourceArchiveCount = $pdo->prepare(
                    "SELECT COUNT(*) FROM content_items i
                     WHERE i.content_type = 'article' AND i.status = 'published'
                       AND EXISTS (
                           SELECT 1 FROM content_item_categories r
                           WHERE r.content_item_id = i.id AND r.category_id = :category_id
                       )"
                );
                $sourceArchiveCount->execute(['category_id' => $archiveCategoryId]);
            } else {
                $sourceArchiveCount = $pdo->query(
                    "SELECT COUNT(*) FROM content_items WHERE content_type = 'article' AND status = 'published'"
                );
            }
            $sourceArchiveTotal = (int) $sourceArchiveCount->fetchColumn();
            if ($archiveCategoryId > 0 && $sourceArchiveTotal < 1) $archiveSourceValid = false;
            $sourceArchivePages = max(1, (int) ceil($sourceArchiveTotal / 12));
            if ($archivePage > $sourceArchivePages) $archiveSourceValid = false;
        }
        if ($archiveSourceValid) {
            $sourcePath = rtrim(cms_multilingual_site_origin(), '/') . rtrim($basePath, '/') . $sourceArchivePath;
            $currentLocaleIndexable = str_starts_with($robots, 'index,');
            if ($currentLocaleIndexable && $sourceLocaleIndexable) {
                $alternateLinks .= '<link rel="alternate" hreflang="fa" href="' . cms_content_render_escape($sourcePath) . '">'
                    . '<link rel="alternate" hreflang="x-default" href="' . cms_content_render_escape($sourcePath) . '">';
            }
            $languageLinks[] = '<a href="' . cms_content_render_escape($sourcePath) . '" hreflang="fa"'
                . ($locale === 'fa' ? ' aria-current="page"' : '') . '>'
                . cms_content_render_escape(cms_multilingual_language_display_name($locale, 'fa', is_string($sourceLanguage['native_name'] ?? null) ? $sourceLanguage['native_name'] : 'فارسی')) . '</a>';
            $alternates = $pdo->query(
                "SELECT locale, native_name, url_prefix, robots FROM mod_multilingual_languages
                 WHERE is_enabled = 1 AND is_source = 0 ORDER BY native_name"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($alternates as $alternate) {
                $targetPath = $canonical;
                if ($isArticleArchive) {
                    if ($archiveCategoryId > 0) {
                        $targetCategory = $pdo->prepare(
                            'SELECT c.slug, c.id FROM mod_multilingual_categories c
                             WHERE c.locale = :locale AND c.source_category_id = :source_category_id LIMIT 1'
                        );
                        $targetCategory->execute([
                            'locale' => (string) $alternate['locale'],
                            'source_category_id' => $archiveCategoryId,
                        ]);
                        $targetCategoryRow = $targetCategory->fetch(PDO::FETCH_ASSOC);
                        if (!is_array($targetCategoryRow)) continue;
                        $targetCount = $pdo->prepare(
                            "SELECT COUNT(*) FROM mod_multilingual_entries
                             WHERE locale = :locale AND content_type = 'article' AND status = 'published' AND category_id = :category_id"
                        );
                        $targetCount->execute([
                            'locale' => (string) $alternate['locale'],
                            'category_id' => (int) $targetCategoryRow['id'],
                        ]);
                        $targetCategoryTotal = (int) $targetCount->fetchColumn();
                        if ($targetCategoryTotal < 1
                            || $archivePage > (int) ceil($targetCategoryTotal / 12)) continue;
                        $targetPath = rtrim(cms_multilingual_site_origin(), '/') . rtrim($basePath, '/') . '/'
                            . (string) $alternate['url_prefix'] . '/blog/category/'
                            . rawurlencode((string) $targetCategoryRow['slug'])
                            . ($archivePage > 1 ? '/page/' . $archivePage : '') . '/';
                    } else {
                        $targetCount = $pdo->prepare(
                            "SELECT COUNT(*) FROM mod_multilingual_entries
                             WHERE locale = :locale AND content_type = 'article' AND status = 'published'"
                        );
                        $targetCount->execute(['locale' => (string) $alternate['locale']]);
                        if ($archivePage > max(1, (int) ceil((int) $targetCount->fetchColumn() / 12))) continue;
                        $targetPath = rtrim(cms_multilingual_site_origin(), '/') . rtrim($basePath, '/') . '/'
                            . (string) $alternate['url_prefix'] . '/blog/'
                            . ($archivePage > 1 ? 'page/' . $archivePage . '/' : '');
                    }
                } else {
                    $targetPath = rtrim(cms_multilingual_site_origin(), '/') . rtrim($basePath, '/') . '/'
                        . (string) $alternate['url_prefix'] . '/';
                }
                if ($currentLocaleIndexable && str_starts_with((string) ($alternate['robots'] ?? ''), 'index,')) {
                    $alternateLinks .= '<link rel="alternate" hreflang="' . cms_content_render_escape((string) $alternate['locale'])
                        . '" href="' . cms_content_render_escape($targetPath) . '">';
                }
                $languageLinks[] = '<a href="' . cms_content_render_escape($targetPath) . '" hreflang="'
                    . cms_content_render_escape((string) $alternate['locale']) . '"'
                    . ((string) $alternate['locale'] === $locale ? ' aria-current="page"' : '') . '>'
                    . cms_content_render_escape(cms_multilingual_language_display_name($locale, (string) $alternate['locale'], (string) $alternate['native_name'])) . '</a>';
            }
        }
    }
    // Complete the picker on archive, category and other non-entry pages too.
    // Missing equivalents fall back to the enabled locale homepage.
    $knownSwitcherLocales = [];
    foreach ($languageLinks as $existingLanguageLink) {
        if (preg_match('~\\bhreflang=["\\x27]([^"\\x27]+)["\\x27]~i', $existingLanguageLink, $knownMatch) === 1) {
            $knownSwitcherLocales[(string) $knownMatch[1]] = true;
        }
    }
    $enabledSwitcherLocales = $pdo->query(
        "SELECT locale, native_name, url_prefix FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_public_ready = 1 ORDER BY is_source DESC, locale"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($enabledSwitcherLocales as $switcherLocale) {
        $switcherLocaleCode = (string) $switcherLocale['locale'];
        if ($switcherLocaleCode === $locale || isset($knownSwitcherLocales[$switcherLocaleCode])) continue;
        $fallbackPrefix = trim((string) ($switcherLocale['url_prefix'] ?? ''), '/');
        $fallbackHref = $switcherLocaleCode === 'fa'
            ? rtrim($basePath, '/') . '/'
            : ($fallbackPrefix !== '' ? rtrim($basePath, '/') . '/' . $fallbackPrefix . '/' : '');
        if ($fallbackHref === '') continue;
        $languageLinks[] = '<a href="' . cms_content_render_escape($fallbackHref) . '" hreflang="'
            . cms_content_render_escape($switcherLocaleCode) . '">'
            . cms_content_render_escape(cms_multilingual_language_display_name(
                $locale,
                $switcherLocaleCode,
                (string) $switcherLocale['native_name']
            )) . '</a>';
        $knownSwitcherLocales[$switcherLocaleCode] = true;
    }

    // The active locale is intentionally hidden from its own language menu.
    $languageLinks = array_values(array_filter(
        $languageLinks,
        static fn (string $link): bool => preg_match(
            '~\\bhreflang="' . preg_quote($locale, '~') . '"~',
            $link
        ) !== 1
    ));
    $languageSwitcher = $languageLinks !== []
        ? '<ul class="public-language-switcher" aria-label="Language">'
            . implode('', array_map(static fn (string $link): string => '<li>' . $link . '</li>', $languageLinks))
            . '</ul>'
        : '';
    $sharedChromeResult = cms_multilingual_build_shared_chrome($pdo, $locale);
    if (is_array($sharedChromeResult) && ($sharedChromeResult['status'] ?? '') === 'needs_translation') {
        throw new DomainException('هدر یا فوتر زبان مقصد هنوز ترجمه کامل ندارد؛ انتشار محتوای این زبان تا تکمیل اجزای مشترک متوقف شد.');
    }
    $sharedChromeUsesBuilder = cms_multilingual_shared_chrome_uses_builder($pdo);
    $loadPageAssets = $contentType === 'page' || $sharedChromeUsesBuilder;
    $loadContentRendererCss = $loadPageAssets || str_contains($bodyHtml, 'content-section') || str_contains($bodyHtml, 'data-section-type');
    $assetLinks = '<link rel="stylesheet" href="assets/typography.css">'
        . '<link rel="stylesheet" href="assets/style.css?v=global-page-split-2">'
        . '<link rel="stylesheet" href="assets/rtl.css">';
    if ($loadPageAssets) $assetLinks .= '<link rel="stylesheet" href="assets/page.css?v=page-sections-2">';
    if ($loadContentRendererCss) $assetLinks .= '<link rel="stylesheet" href="assets/content-renderer.css">';
    $assetLinks .= '<link rel="stylesheet" href="assets/public.css">';
    $assetScripts = '<script src="assets/script.js?v=global-page-split-2" defer></script>';
    // The custom page-builder navigation relies on site.js for its overlay, backdrop and mobile toggle.
    // Avoid duplicating it when a trusted theme asset profile already added the script to the body.
    if ($sharedChromeUsesBuilder && !str_contains($bodyHtml, 'assets/site.js')) {
        $assetScripts .= '<script src="assets/site.js" defer></script>';
    }
    if ($loadPageAssets) $assetScripts .= '<script src="assets/page.js?v=page-interactions-1" defer></script>';
    $assetScripts .= '<script src="assets/public.js" defer></script>';
    $html .= '<link rel="canonical" href="' . cms_content_render_escape($canonical) . '">' . $alternateLinks
        . $assetLinks
        . '</head><body class="public-site"><!--KAVEH_SHARED_HEADER--><!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_START-->'
        . $languageSwitcher . '<!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_END-->'
        . '<main' . ($translationExcerpt !== '' ? ' data-translation-excerpt="' . cms_content_render_escape($translationExcerpt) . '"' : '') . '><article class="public-content">' . $bodyHtml . '</article></main><!--KAVEH_SHARED_FOOTER-->'
        . $assetScripts . '</body></html>';

    // Store only the page-specific document and stable insertion points.
    // The latest locale header/footer are composed by static.php on every request,
    // so changing shared chrome never requires rewriting cached page files.
    // Keep the language-switcher payload page-specific; static.php inserts it
    // into the locale's shared header when serving this document.
    return cms_asset_version_html($html);
}

/** Persist a permanent redirect when a published locale-specific slug changes. */
function cms_multilingual_record_slug_redirect(
    string $publicRoot,
    string $locale,
    string $contentType,
    string $oldSlug,
    ?string $newSlug,
    int $status = 301
): void {
    if (!in_array($contentType, ['page', 'article'], true)
        || !cms_multilingual_slug_is_valid($oldSlug)
        || !in_array($status, [301, 302, 410], true)
        || ($status !== 410 && (!is_string($newSlug)
            || !cms_multilingual_slug_is_valid($newSlug)
            || $oldSlug === $newSlug))
        || ($status === 410 && $newSlug !== null)) {
        throw new InvalidArgumentException('اطلاعات تغییر مسیر چندزبانه معتبر نیست.');
    }
    $directory = cms_multilingual_ensure_directory($publicRoot, ['published', $locale]);
    $path = $directory . DIRECTORY_SEPARATOR . '_redirects.html';
    $redirects = [];
    if (is_link($path)) throw new RuntimeException('فایل تغییر مسیر نمی‌تواند symlink باشد.');
    if (is_file($path)) {
        if (filesize($path) > 1_048_576) throw new RuntimeException('فایل تغییر مسیر بیش از اندازه بزرگ است.');
        $raw = file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException('ساختار فایل تغییر مسیر معتبر نیست.');
        }
        $redirects = $decoded;
    }
    if ($status !== 410) {
        // Keep historical aliases pointed at the current slug. If it is withdrawn,
        // its terminal 410 response also retires every alias without losing history.
        foreach ($redirects as $key => &$redirect) {
            if (!is_string($key) || !str_starts_with($key, $contentType . ':')
                || !is_array($redirect)
                || !in_array((int) ($redirect['status'] ?? 0), [301, 302], true)
                || (string) ($redirect['slug'] ?? '') !== $oldSlug) {
                continue;
            }
            $redirect['slug'] = $newSlug;
        }
        unset($redirect);
    }
    $redirects[$contentType . ':' . $oldSlug] = $status === 410
        ? ['status' => 410]
        : ['status' => $status, 'slug' => $newSlug];
    $json = json_encode($redirects, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    cms_multilingual_write_html($directory, '_redirects.html', $json);
}

/** Remove a stale redirect when a previously withdrawn slug is published again. */
function cms_multilingual_clear_slug_redirect(
    string $publicRoot,
    string $locale,
    string $contentType,
    string $slug
): void {
    if (!in_array($contentType, ['page', 'article'], true)
        || !cms_multilingual_slug_is_valid($slug)) {
        throw new InvalidArgumentException('شناسه پاک‌سازی تغییر مسیر معتبر نیست.');
    }
    $directory = cms_multilingual_ensure_directory($publicRoot, ['published', $locale]);
    $path = $directory . DIRECTORY_SEPARATOR . '_redirects.html';
    if (is_link($path)) throw new RuntimeException('فایل تغییر مسیر نمی‌تواند symlink باشد.');
    if (!is_file($path)) return;
    if (filesize($path) > 1_048_576) throw new RuntimeException('فایل تغییر مسیر بیش از اندازه بزرگ است.');
    $raw = file_get_contents($path);
    $redirects = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($redirects) || array_is_list($redirects)) {
        throw new RuntimeException('ساختار فایل تغییر مسیر معتبر نیست.');
    }
    $key = $contentType . ':' . $slug;
    if (!array_key_exists($key, $redirects)) return;
    unset($redirects[$key]);
    if ($redirects === []) {
        if (!@unlink($path)) throw new RuntimeException('پاک‌سازی تغییر مسیر قدیمی ناموفق بود.');
        return;
    }
    cms_multilingual_write_html(
        $directory,
        '_redirects.html',
        json_encode($redirects, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
    );
}

/**
 * Retry syncing generated slug redirects for every enabled locale.
 * This map is independent of page HTML artifacts and can be safely retried.
 */
function cms_multilingual_sync_locale_slug_redirects_to_github(PDO $pdo, int $limit = 100): array
{
    require_once dirname(__DIR__, 2) . '/app/github.php';
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه سایت برای همگام‌سازی تغییر مسیرها در دسترس نیست.');
    $siteFolderName = basename($root);
    $locales = $pdo->query(
        "SELECT locale FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale"
    )->fetchAll(PDO::FETCH_COLUMN);
    $synced = [];
    $unchanged = [];
    $failed = [];
    foreach ($locales as $localeValue) {
        $locale = is_string($localeValue) ? $localeValue : '';
        if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1) {
            $failed[] = $locale !== '' ? $locale : 'unknown-locale';
            continue;
        }
        $relativePath = 'published/' . $locale . '/_redirects.html';
        $remotePath = $siteFolderName . '/' . $relativePath;
        $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!file_exists($file)) continue;
        try {
            if (is_link($file) || !is_file($file)
                || !cms_multilingual_path_within(realpath($file) ?: '', $root)
                || filesize($file) > 1_048_576 || !is_readable($file)) {
                throw new RuntimeException('فایل تغییر مسیر زبان معتبر یا امن نیست: ' . $relativePath);
            }
            $content = file_get_contents($file);
            $decoded = is_string($content) ? json_decode($content) : null;
            if (!is_string($content) || $content === '' || !is_object($decoded)) {
                throw new RuntimeException('ساختار فایل تغییر مسیر زبان معتبر نیست: ' . $relativePath);
            }
            try {
                $existing = cms_github_workspace_request('GET', $remotePath);
            } catch (CmsGitHubNotFoundException $missingRedirect) {
                $existing = [];
            }
            $existingContent = is_string($existing['content'] ?? null)
                ? base64_decode((string) $existing['content'], true) : false;
            $existingSha = is_string($existing['sha'] ?? null) ? (string) $existing['sha'] : '';
            if (is_string($existingContent) && hash_equals($content, $existingContent)
                && preg_match('/\\A[a-f0-9]{40}\\z/iD', $existingSha) === 1) {
                $unchanged[] = $remotePath;
                continue;
            }
            if (count($synced) >= $limit) break;
            $payload = [
                'message' => 'Sync translated locale slug redirects ' . $locale,
                'content' => base64_encode($content),
            ];
            if (preg_match('/\\A[a-f0-9]{40}\\z/iD', $existingSha) === 1) $payload['sha'] = $existingSha;
            $written = cms_github_workspace_request('PUT', $remotePath, $payload);
            $writtenSha = $written['content']['sha'] ?? null;
            if (($written['content']['path'] ?? null) !== $remotePath
                || !is_string($writtenSha) || preg_match('/\\A[a-f0-9]{40}\\z/iD', $writtenSha) !== 1) {
                throw new RuntimeException('ثبت فایل تغییر مسیر زبان در GitHub تأیید نشد: ' . $remotePath);
            }
            $synced[] = $remotePath;
        } catch (Throwable $exception) {
            $failed[] = $remotePath;
            error_log('Multilingual slug redirect sync failed for ' . $locale . ': ' . get_class($exception));
        }
    }
    return ['synced' => $synced, 'unchanged' => $unchanged, 'failed' => $failed];
}
function cms_multilingual_record_equivalent_slug_aliases(
    PDO $pdo,
    string $publicRoot,
    array $entry,
    string $targetSlug
): void {
    $sourceId = (string) ($entry['source_content_id'] ?? '');
    $locale = (string) ($entry['locale'] ?? '');
    $contentType = (string) ($entry['content_type'] ?? '');
    if (!cms_content_json_id_is_valid($sourceId)
        || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1
        || !in_array($contentType, ['page', 'article'], true)
        || !cms_multilingual_slug_is_valid($targetSlug)) {
        throw new InvalidArgumentException('اطلاعات نامک‌های هم‌ارز چندزبانه معتبر نیست.');
    }
    $aliases = [];
    $sourceSlugQuery = $pdo->prepare('SELECT slug FROM content_items WHERE public_id = :source_id AND content_type = :type LIMIT 1');
    $sourceSlugQuery->execute(['source_id' => $sourceId, 'type' => $contentType]);
    $sourceSlug = $sourceSlugQuery->fetchColumn();
    if (is_string($sourceSlug) && cms_multilingual_slug_is_valid($sourceSlug)) $aliases[$sourceSlug] = true;
    $otherLocaleSlugs = $pdo->prepare(
        "SELECT slug FROM mod_multilingual_entries
         WHERE source_content_id = :source_id AND content_type = :type
           AND locale <> :locale AND status = 'published'"
    );
    $otherLocaleSlugs->execute(['source_id' => $sourceId, 'type' => $contentType, 'locale' => $locale]);
    foreach ($otherLocaleSlugs->fetchAll(PDO::FETCH_COLUMN) as $slug) {
        if (is_string($slug) && cms_multilingual_slug_is_valid($slug)) $aliases[$slug] = true;
    }
    $collision = $pdo->prepare(
        'SELECT 1 FROM mod_multilingual_entries
         WHERE locale = :locale AND content_type = :type AND slug = :slug
           AND source_content_id <> :source_id LIMIT 1'
    );
    foreach (array_keys($aliases) as $aliasSlug) {
        if ($aliasSlug === $targetSlug) {
            cms_multilingual_clear_slug_redirect($publicRoot, $locale, $contentType, $aliasSlug);
            continue;
        }
        $collision->execute([
            'locale' => $locale,
            'type' => $contentType,
            'slug' => $aliasSlug,
            'source_id' => $sourceId,
        ]);
        if ($collision->fetchColumn() !== false) continue;
        $aliasRelativePath = cms_multilingual_content_html_path($locale, $contentType, $aliasSlug);
        $aliasFile = $publicRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $aliasRelativePath);
        $oldEntrySlug = (string) ($entry['slug'] ?? '');
        if (is_link($aliasFile) || (is_file($aliasFile) && $aliasSlug !== $oldEntrySlug)) continue;
        cms_multilingual_record_slug_redirect($publicRoot, $locale, $contentType, $aliasSlug, $targetSlug);
    }
}

/** Return the private directory used for crash-safe publication journals. */
/** Serialize source HTML builds and GitHub reconciliation with one private worker lock. */
function cms_multilingual_with_build_lock(callable $callback): mixed
{
    $privateRoot = realpath(CMS_PRIVATE_PATH);
    if ($privateRoot === false) throw new RuntimeException('فضای خصوصی برای قفل بازسازی در دسترس نیست.');
    $directory = cms_multilingual_ensure_directory($privateRoot, ['modules', 'multilingual', 'locks']);
    $lockPath = $directory . DIRECTORY_SEPARATOR . 'build.lock';
    if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
        throw new RuntimeException('قفل بازسازی چندزبانه معتبر نیست.');
    }
    $lock = @fopen($lockPath, 'c+b');
    if ($lock === false) throw new RuntimeException('قفل بازسازی چندزبانه در دسترس نیست.');
    try {
        if (PHP_OS_FAMILY !== 'Windows') @chmod($lockPath, 0600);
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('دریافت قفل بازسازی چندزبانه ناموفق بود.');
        return $callback();
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Remove obsolete archive pages beyond the current pagination range. */
function cms_multilingual_archive_prune_pages(string $root, string $directory, int $maxPage): void
{
    if (is_link($directory)) {
        throw new RuntimeException('مسیر آرشیو صفحه‌بندی شامل symlink است.');
    }
    if (!is_dir($directory)) return;
    $rootReal = realpath($root);
    $directoryReal = realpath($directory);
    if ($rootReal === false || $directoryReal === false
        || !cms_multilingual_path_within($directoryReal, $rootReal)) {
        throw new RuntimeException('مسیر آرشیو صفحه‌بندی خارج از ریشه عمومی است.');
    }
    $pageRoot = $directoryReal . DIRECTORY_SEPARATOR . 'page';
    if (is_link($pageRoot)) {
        throw new RuntimeException('پوشه صفحه‌بندی آرشیو شامل symlink است.');
    }
    if (!is_dir($pageRoot)) return;
    $names = scandir($pageRoot);
    if (!is_array($names)) throw new RuntimeException('خواندن فهرست صفحه‌بندی آرشیو ناموفق بود.');
    foreach ($names as $name) {
        if (preg_match('/\\A[1-9][0-9]{0,5}\\z/D', $name) !== 1 || (int) $name <= $maxPage) continue;
        $pageDirectory = $pageRoot . DIRECTORY_SEPARATOR . $name;
        $index = $pageDirectory . DIRECTORY_SEPARATOR . 'index.html';
        if (is_link($pageDirectory) || is_link($index)) {
            throw new RuntimeException('مسیر صفحه قدیمی آرشیو شامل symlink است.');
        }
        if (!is_dir($pageDirectory) || !is_file($index)) continue;
        $realIndex = realpath($index);
        if ($realIndex === false || !cms_multilingual_path_within($realIndex, $rootReal)) {
            throw new RuntimeException('فایل صفحه قدیمی آرشیو خارج از ریشه عمومی است.');
        }
        if (!@unlink($realIndex)) {
            throw new RuntimeException('حذف صفحه قدیمی آرشیو ناموفق بود.');
        }
        @rmdir($pageDirectory);
    }
    @rmdir($pageRoot);
}

/** Remove stale generated category archives only when their directories contain generated index files alone. */
function cms_multilingual_archive_prune_categories(string $root, string $articlesDirectory, array $activeSlugs): void
{
    if (is_link($articlesDirectory)) {
        throw new RuntimeException('مسیر آرشیو مطالب شامل symlink است.');
    }
    if (!is_dir($articlesDirectory)) return;
    $rootReal = realpath($root);
    $articlesReal = realpath($articlesDirectory);
    if ($rootReal === false || $articlesReal === false
        || !cms_multilingual_path_within($articlesReal, $rootReal)) {
        throw new RuntimeException('مسیر آرشیو مطالب خارج از ریشه عمومی است.');
    }
    $categoryRoot = $articlesReal . DIRECTORY_SEPARATOR . 'category';
    if (is_link($categoryRoot)) {
        throw new RuntimeException('پوشه دسته‌بندی آرشیو شامل symlink است.');
    }
    if (!is_dir($categoryRoot)) return;
    $slugs = scandir($categoryRoot);
    if (!is_array($slugs)) throw new RuntimeException('خواندن فهرست دسته‌بندی‌های آرشیو ناموفق بود.');
    foreach ($slugs as $slug) {
        if (preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $slug) !== 1 || in_array($slug, $activeSlugs, true)) continue;
        $categoryDirectory = $categoryRoot . DIRECTORY_SEPARATOR . $slug;
        if (is_link($categoryDirectory)) {
            throw new RuntimeException('مسیر دسته‌بندی قدیمی شامل symlink است.');
        }
        if (!is_dir($categoryDirectory)) continue;
        $index = $categoryDirectory . DIRECTORY_SEPARATOR . 'index.html';
        if (is_link($index)) {
            throw new RuntimeException('فایل آرشیو دسته‌بندی قدیمی شامل symlink است.');
        }
        if (is_file($index)) {
            $realIndex = realpath($index);
            if ($realIndex === false || !cms_multilingual_path_within($realIndex, $rootReal)) {
                throw new RuntimeException('فایل آرشیو دسته‌بندی قدیمی خارج از ریشه عمومی است.');
            }
            if (!@unlink($realIndex)) {
                throw new RuntimeException('حذف آرشیو دسته‌بندی قدیمی ناموفق بود.');
            }
        }
        cms_multilingual_archive_prune_pages($rootReal, $categoryDirectory, 0);
        @rmdir($categoryDirectory);
    }
    @rmdir($categoryRoot);
}

/** Generate the locale's latest-articles archive from SQL metadata, never from translated body text. */
function cms_multilingual_build_archive(PDO $pdo, string $locale): string
{
    require_once dirname(__DIR__, 2) . '/app/settings_repository.php';
    $language = $pdo->prepare(
        'SELECT direction FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 AND is_source = 0'
    );
    $language->execute(['locale' => $locale]);
    $direction = $language->fetchColumn();
    if (!is_string($direction)) throw new InvalidArgumentException('زبان آرشیو فعال نیست.');

    $pageSize = 12;
    $basePath = ''; // Published HTML and sitemap URLs are always rooted at the domain, never the installation folder.
    $urlPrefix = cms_multilingual_language_prefix($pdo, $locale);
    $archiveBase = $basePath . '/' . $urlPrefix . '/blog/';
    $heading = cms_multilingual_shared_value($pdo, $locale, 'blog:published_heading', 'مطالب منتشرشده');
    $articleLabel = cms_multilingual_shared_value($pdo, $locale, 'content:article_label', 'مقاله');
    $searchLabel = cms_multilingual_shared_value($pdo, $locale, 'blog:search_label', 'جستجو در مطالب');
    $filterLabel = cms_multilingual_shared_value($pdo, $locale, 'blog:filter_label', 'دسته‌بندی');
    $allLabel = cms_multilingual_shared_value($pdo, $locale, 'blog:category_all', 'همه دسته‌ها');
    $searchPlaceholder = cms_multilingual_shared_value($pdo, $locale, 'blog:search_placeholder', 'عبارت موردنظر');
    $searchButton = cms_multilingual_shared_value($pdo, $locale, 'blog:search_button', 'جستجو');
    $empty = cms_multilingual_shared_value($pdo, $locale, 'blog:empty', 'هنوز مطلبی منتشر نشده است.');
    $previousLabel = cms_multilingual_shared_value($pdo, $locale, 'blog:previous_page', 'قبلی');
    $nextLabel = cms_multilingual_shared_value($pdo, $locale, 'blog:next_page', 'بعدی');
    $pageNumberLabel = cms_multilingual_shared_value($pdo, $locale, 'blog:page_number', 'صفحه');
    $paginationLabel = cms_multilingual_shared_value($pdo, $locale, 'blog:pagination_label', 'صفحه‌بندی');
    $categoryQuery = $pdo->prepare(
        "SELECT DISTINCT c.id, c.source_category_id, c.name, c.slug FROM mod_multilingual_categories c
         INNER JOIN mod_multilingual_entries e ON e.category_id = c.id
         WHERE c.locale = :locale AND e.locale = :entry_locale AND e.content_type = 'article' AND e.status = 'published'
         ORDER BY c.name ASC"
    );
    $categoryQuery->execute(['locale' => $locale, 'entry_locale' => $locale]);
    $categories = $categoryQuery->fetchAll(PDO::FETCH_ASSOC);
    $settings = cms_settings_repository_get($pdo);
    $siteName = cms_multilingual_shared_value($pdo, $locale, 'site:footer:site_name', (string) $settings['site_name']);
    $siteTagline = cms_multilingual_shared_value($pdo, $locale, 'site:footer:tagline', (string) $settings['site_tagline']);
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');

    $buildOne = static function (?array $category, int $page) use (
        $pdo, $locale, $direction, $basePath, $urlPrefix, $archiveBase, $heading,
        $articleLabel, $searchLabel, $filterLabel, $allLabel, $searchPlaceholder,
        $searchButton, $empty, $previousLabel, $nextLabel, $pageSize, $siteName, $siteTagline, $pageNumberLabel, $paginationLabel, $root, $categories
    ): string {
        $where = "locale = :locale AND content_type = 'article' AND status = 'published'";
        if ($category !== null) $where .= ' AND category_id = :category_id';
        $count = $pdo->prepare('SELECT COUNT(*) FROM mod_multilingual_entries WHERE ' . $where);
        $count->bindValue(':locale', $locale, PDO::PARAM_STR);
        if ($category !== null) $count->bindValue(':category_id', (int) $category['id'], PDO::PARAM_INT);
        $count->execute();
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $pageSize));
        if ($page > $pages) return '';
        $rows = $pdo->prepare(
            'SELECT title, slug, excerpt, published_at FROM mod_multilingual_entries WHERE ' . $where
            . ' ORDER BY published_at DESC, id DESC LIMIT :row_limit OFFSET :row_offset'
        );
        $rows->bindValue(':locale', $locale, PDO::PARAM_STR);
        if ($category !== null) $rows->bindValue(':category_id', (int) $category['id'], PDO::PARAM_INT);
        $rows->bindValue(':row_limit', $pageSize, PDO::PARAM_INT);
        $rows->bindValue(':row_offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
        $rows->execute();
        $entries = $rows->fetchAll(PDO::FETCH_ASSOC);
        $categoryUrl = $category !== null
            ? $archiveBase . 'category/' . rawurlencode((string) $category['slug']) . '/'
            : $archiveBase;
        $searchForm = '<form class="public-search" method="get" action="' . cms_content_render_escape($basePath . '/search.php') . '">'
            . '<input type="hidden" name="locale" value="' . cms_content_render_escape($locale) . '">'
            . '<label>' . cms_content_render_escape($searchLabel)
            . '<input type="search" name="q" maxlength="120" placeholder="' . cms_content_render_escape($searchPlaceholder) . '"></label>'
            . '<label>' . cms_content_render_escape($filterLabel) . '<select name="category"><option value="">' . cms_content_render_escape($allLabel) . '</option>';
        foreach ($categories as $availableCategory) {
            $searchForm .= '<option value="' . cms_content_render_escape((string) $availableCategory['slug']) . '"'
                . ($category !== null && (int) $category['id'] === (int) $availableCategory['id'] ? ' selected' : '') . '>'
                . cms_content_render_escape((string) $availableCategory['name']) . '</option>';
        }
        $searchForm .= '</select></label><button type="submit">' . cms_content_render_escape($searchButton) . '</button></form>';
        $body = '<section class="public-list"><h1>' . cms_content_render_escape($category !== null ? (string) $category['name'] : $heading) . '</h1>'
            . $searchForm;
        $body .= '<nav class="public-categories" aria-label="' . cms_content_render_escape($filterLabel) . '">'
            . '<a href="' . cms_content_render_escape($archiveBase) . '"' . ($category === null ? ' aria-current="page"' : '') . '>'
            . cms_content_render_escape($allLabel) . '</a>';
        foreach ($categories as $availableCategory) {
            $categoryLink = $archiveBase . 'category/' . rawurlencode((string) $availableCategory['slug']) . '/';
            $body .= '<a href="' . cms_content_render_escape($categoryLink) . '"'
                . ($category !== null && (int) $category['id'] === (int) $availableCategory['id'] ? ' aria-current="page"' : '') . '>'
                . cms_content_render_escape((string) $availableCategory['name']) . '</a>';
        }
        $body .= '</nav>';
        $body .= '<div class="public-items">';
        foreach ($entries as $entry) {
            $url = $basePath . '/' . $urlPrefix . '/' . rawurlencode((string) $entry['slug']) . '/';
            $body .= '<article class="public-item"><span>' . cms_content_render_escape($articleLabel) . '</span><h2><a href="'
                . cms_content_render_escape($url) . '">' . cms_content_render_escape((string) $entry['title']) . '</a></h2>';
            if (is_string($entry['excerpt']) && $entry['excerpt'] !== '') $body .= '<p>' . cms_content_render_escape($entry['excerpt']) . '</p>';
            $body .= '</article>';
        }
        if ($entries === []) $body .= '<p>' . cms_content_render_escape($empty) . '</p>';
        $body .= '</div>';
        if ($pages > 1) {
            $body .= '<nav class="public-pagination" aria-label="' . cms_content_render_escape($paginationLabel) . '">';
            if ($page > 1) $body .= '<a rel="prev" href="' . cms_content_render_escape($page === 2 ? $categoryUrl : $categoryUrl . 'page/' . ($page - 1) . '/') . '">' . cms_content_render_escape($previousLabel) . '</a>';
            if ($page < $pages) $body .= '<a rel="next" href="' . cms_content_render_escape($categoryUrl . 'page/' . ($page + 1) . '/') . '">' . cms_content_render_escape($nextLabel) . '</a>';
            $body .= '</nav>';
        }
        $body .= '</section>';
        $canonicalPath = ($category !== null
            ? $urlPrefix . '/blog/category/' . rawurlencode((string) $category['slug']) . ($page > 1 ? '/page/' . $page : '') . '/'
            : $urlPrefix . '/blog/' . ($page > 1 ? 'page/' . $page . '/' : ''));
        $document = cms_multilingual_build_document(
            $pdo, $locale, $direction,
            ($category !== null ? (string) $category['name'] : $heading) . ($page > 1 ? ' — ' . $pageNumberLabel . ' ' . $page : '') . ' — ' . $siteName,
            $siteTagline, $body, $canonicalPath, 'article', '', null,
            ['page' => $page, 'source_category_id' => $category !== null ? (int) ($category['source_category_id'] ?? $category['id'] ?? 0) : 0]
        );
        cms_multilingual_assert_target_html_localized($document, $locale);
        $segments = ['published', $locale, 'blog'];
        if ($category !== null) {
            $segments[] = 'category';
            $segments[] = (string) $category['slug'];
        }
        if ($page > 1) {
            $segments[] = 'page';
            $segments[] = (string) $page;
        }
        $directory = cms_multilingual_ensure_directory($root, $segments);
        cms_multilingual_write_html($directory, 'index.html', $document);
        return $body;
    };

    // Cache the list for navigation without copying category content into the translated article body.
    $homeBody = $buildOne(null, 1);
    $totalQuery = $pdo->prepare(
        "SELECT COUNT(*) FROM mod_multilingual_entries WHERE locale = :locale AND content_type = 'article' AND status = 'published'"
    );
    $totalQuery->execute(['locale' => $locale]);
    $totalPages = max(1, (int) ceil((int) $totalQuery->fetchColumn() / $pageSize));
    for ($page = 2; $page <= $totalPages; $page++) $buildOne(null, $page);
    $articlesDirectory = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . 'blog';
    cms_multilingual_archive_prune_pages($root, $articlesDirectory, $totalPages);
    foreach ($categories as $category) {
        $buildOne($category, 1);
        $categoryCount = $pdo->prepare(
            "SELECT COUNT(*) FROM mod_multilingual_entries WHERE locale = :locale AND content_type = 'article' AND status = 'published' AND category_id = :category_id"
        );
        $categoryCount->execute(['locale' => $locale, 'category_id' => (int) $category['id']]);
        $categoryPages = max(1, (int) ceil((int) $categoryCount->fetchColumn() / $pageSize));
        for ($page = 2; $page <= $categoryPages; $page++) $buildOne($category, $page);
        $categoryDirectory = $articlesDirectory . DIRECTORY_SEPARATOR . 'category' . DIRECTORY_SEPARATOR . (string) $category['slug'];
        cms_multilingual_archive_prune_pages($root, $categoryDirectory, $categoryPages);
    }
    cms_multilingual_archive_prune_categories(
        $root,
        $articlesDirectory,
        array_map(static fn (array $category): string => (string) $category['slug'], $categories)
    );
    $homeDocument = cms_multilingual_build_document(
        $pdo, $locale, $direction, $heading . ' — ' . $siteName,
        $siteTagline,
        $homeBody,
        $urlPrefix !== '' ? $urlPrefix . '/' : '', 'article', '', null,
        ['page' => 1, 'source_category_id' => 0]
    );
    $blogDirectory = cms_multilingual_ensure_directory($root, ['published', $locale, 'blog']);
    cms_multilingual_write_html($blogDirectory, 'index.html', $homeDocument);
    return 'published/' . $locale . '/blog/index.html';
}

/** Queue a retry for the Persian source archive after a deferred rebuild fails. */
function cms_multilingual_queue_source_archive_retry(PDO $pdo): void
{
    $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'source-chrome', 'fa', 'source-archive-retry', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    )->execute();
}

/** Generate the Persian home archive from SQL metadata and the shared source-language shell. */
function cms_multilingual_build_source_archive(PDO $pdo): string
{
    $settings = cms_settings_repository_get($pdo);
    $pageSize = 12;
    $basePath = ''; // Published HTML and sitemap URLs are always rooted at the domain, never the installation folder.
    $archiveBase = $basePath . '/blog/';
    $heading = 'مطالب منتشرشده';
    $categories = $pdo->query(
        "SELECT DISTINCT c.id, c.name, c.slug FROM content_categories c
         INNER JOIN content_item_categories r ON r.category_id = c.id
         INNER JOIN content_items i ON i.id = r.content_item_id
         WHERE i.content_type = 'article' AND i.status = 'published'
         ORDER BY c.name ASC LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC);
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');

    $buildOne = static function (?array $category, int $page) use (
        $pdo, $settings, $pageSize, $basePath, $archiveBase, $heading, $categories, $root
    ): ?string {
        $where = "content_type = 'article' AND status = 'published'";
        if ($category !== null) $where .= ' AND EXISTS (
            SELECT 1 FROM content_item_categories r WHERE r.content_item_id = content_items.id AND r.category_id = :category_id
        )';
        $count = $pdo->prepare('SELECT COUNT(*) FROM content_items WHERE ' . $where);
        if ($category !== null) $count->bindValue(':category_id', (int) $category['id'], PDO::PARAM_INT);
        $count->execute();
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $pageSize));
        if ($page > $pages) return null;
        $rows = $pdo->prepare(
            'SELECT title, slug, excerpt, published_at FROM content_items WHERE ' . $where
            . ' ORDER BY published_at DESC, id DESC LIMIT :row_limit OFFSET :row_offset'
        );
        if ($category !== null) $rows->bindValue(':category_id', (int) $category['id'], PDO::PARAM_INT);
        $rows->bindValue(':row_limit', $pageSize, PDO::PARAM_INT);
        $rows->bindValue(':row_offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
        $rows->execute();
        $entries = $rows->fetchAll(PDO::FETCH_ASSOC);
        $categoryUrl = $category !== null
            ? $archiveBase . 'category/' . rawurlencode((string) $category['slug']) . '/'
            : $archiveBase;
        $body = '<section class="public-list"><h1>' . cms_content_render_escape($category !== null ? (string) $category['name'] : $heading) . '</h1>';
        $body .= '<nav class="public-categories" aria-label="دسته‌بندی">'
            . '<a href="' . cms_content_render_escape($archiveBase) . '"' . ($category === null ? ' aria-current="page"' : '') . '>همه مطالب</a>';
        foreach ($categories as $availableCategory) {
            $body .= '<a href="' . cms_content_render_escape($archiveBase . 'category/' . rawurlencode((string) $availableCategory['slug']) . '/') . '"'
                . ($category !== null && (int) $category['id'] === (int) $availableCategory['id'] ? ' aria-current="page"' : '') . '>'
                . cms_content_render_escape((string) $availableCategory['name']) . '</a>';
        }
        $body .= '</nav>';
        $body .= '<div class="public-items">';
        foreach ($entries as $entry) {
            $url = $basePath . '/' . rawurlencode((string) $entry['slug']) . '/';
            $body .= '<article class="public-item"><span>مقاله</span><h2><a href="'
                . cms_content_render_escape($url) . '">' . cms_content_render_escape((string) $entry['title']) . '</a></h2>';
            if (is_string($entry['excerpt']) && $entry['excerpt'] !== '') $body .= '<p>' . cms_content_render_escape($entry['excerpt']) . '</p>';
            $body .= '</article>';
        }
        if ($entries === []) $body .= '<p>هنوز مطلبی منتشر نشده است.</p>';
        $body .= '</div>';
        if ($pages > 1) {
            $body .= '<nav class="public-pagination" aria-label="صفحه‌بندی">';
            if ($page > 1) $body .= '<a rel="prev" href="' . cms_content_render_escape($page === 2 ? $categoryUrl : $categoryUrl . 'page/' . ($page - 1) . '/') . '">مطالب جدیدتر</a>';
            if ($page < $pages) $body .= '<a rel="next" href="' . cms_content_render_escape($categoryUrl . 'page/' . ($page + 1) . '/') . '">مطالب قدیمی‌تر</a>';
            $body .= '</nav>';
        }
        $body .= '</section>';
        $canonicalPath = $category !== null
            ? '/blog/category/' . rawurlencode((string) $category['slug']) . ($page > 1 ? '/page/' . $page : '')
            : '/blog' . ($page > 1 ? '/page/' . $page : '');
        $document = cms_multilingual_build_document(
            $pdo, 'fa', 'rtl',
            ($category !== null ? (string) $category['name'] : $heading) . ($page > 1 ? ' — صفحه ' . $page : '') . ' — ' . (string) $settings['site_name'],
            (string) $settings['site_tagline'], $body, $canonicalPath, 'article', '', null,
            ['page' => $page, 'source_category_id' => $category !== null ? (int) ($category['source_category_id'] ?? $category['id'] ?? 0) : 0]
        );
        $segments = ['published', 'fa', 'blog'];
        if ($category !== null) {
            $segments[] = 'category';
            $segments[] = (string) $category['slug'];
        }
        if ($page > 1) {
            $segments[] = 'page';
            $segments[] = (string) $page;
        }
        $directory = cms_multilingual_ensure_directory($root, $segments);
        cms_multilingual_write_html($directory, 'index.html', $document);
        return $body;
    };

    $homeBody = $buildOne(null, 1) ?? '';
    $countQuery = $pdo->query("SELECT COUNT(*) FROM content_items WHERE content_type = 'article' AND status = 'published'");
    $totalPages = max(1, (int) ceil((int) $countQuery->fetchColumn() / $pageSize));
    for ($page = 2; $page <= $totalPages; $page++) $buildOne(null, $page);
    $articlesDirectory = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'fa' . DIRECTORY_SEPARATOR . 'blog';
    cms_multilingual_archive_prune_pages($root, $articlesDirectory, $totalPages);
    foreach ($categories as $category) {
        $buildOne($category, 1);
        $categoryCount = $pdo->prepare(
            "SELECT COUNT(*) FROM content_items i
             INNER JOIN content_item_categories r ON r.content_item_id = i.id
             WHERE i.content_type = 'article' AND i.status = 'published' AND r.category_id = :category_id"
        );
        $categoryCount->execute(['category_id' => (int) $category['id']]);
        $categoryPages = max(1, (int) ceil((int) $categoryCount->fetchColumn() / $pageSize));
        for ($page = 2; $page <= $categoryPages; $page++) $buildOne($category, $page);
        $categoryDirectory = $articlesDirectory . DIRECTORY_SEPARATOR . 'category' . DIRECTORY_SEPARATOR . (string) $category['slug'];
        cms_multilingual_archive_prune_pages($root, $categoryDirectory, $categoryPages);
    }
    cms_multilingual_archive_prune_categories(
        $root,
        $articlesDirectory,
        array_map(static fn (array $category): string => (string) $category['slug'], $categories)
    );

    $archiveDocumentPath = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'fa'
        . DIRECTORY_SEPARATOR . 'blog' . DIRECTORY_SEPARATOR . 'index.html';
    $archiveDocument = !is_link($archiveDocumentPath) && is_file($archiveDocumentPath)
        ? file_get_contents($archiveDocumentPath) : false;
    if (!is_string($archiveDocument)) {
        throw new RuntimeException('ساخت خروجی آرشیو فارسی تأیید نشد.');
    }
    $sourceHashes = $pdo->query(
        "SELECT source_hash FROM content_items WHERE content_type = 'article' AND status = 'published' ORDER BY published_at DESC, id DESC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $aggregateHash = hash('sha256', implode('|', array_map('strval', $sourceHashes)));
    cms_multilingual_store_source_output(
        $pdo, 'site:archive', null, $aggregateHash,
        'published/fa/blog/index.html', hash('sha256', $archiveDocument)
    );

    // The domain root is a distinct static output: it must render the page
    // selected in Site Settings, not duplicate the article archive.
    $homepageQuery = $pdo->query(
        "SELECT c.id, c.public_id, c.title, c.slug, c.source_hash, c.seo_title, c.seo_description, c.seo_keyword, c.robots
         FROM site_settings s
         INNER JOIN content_items c ON c.id = s.homepage_page_id
         WHERE s.id = 1 AND c.content_type = 'page' AND c.status = 'published'
         LIMIT 1"
    );
    $homepage = $homepageQuery->fetch(PDO::FETCH_ASSOC);
    if (is_array($homepage) && cms_content_json_id_is_valid((string) $homepage['public_id'])) {
        $homepageSource = cms_content_json_load('page', (string) $homepage['public_id']);
        $homepageBody = cms_content_render_document($homepageSource['document']['content']);
        $homepageFeaturedImage = is_array($homepageSource['document']['content']['featured_image'] ?? null)
            ? $homepageSource['document']['content']['featured_image'] : null;
        $homepageDocument = cms_multilingual_build_document(
            $pdo,
            'fa',
            'rtl',
            (string) (($homepage['seo_title'] ?? '') !== '' ? $homepage['seo_title'] : $homepage['title']),
            (string) (($homepage['seo_description'] ?? '') !== '' ? $homepage['seo_description'] : $settings['site_tagline']),
            $homepageBody,
            '',
            'page',
            (string) $homepage['public_id'],
            is_string($homepage['robots'] ?? null) ? (string) $homepage['robots'] : null,
            null,
            '',
            is_string($homepage['seo_keyword'] ?? null) ? (string) $homepage['seo_keyword'] : '',
            $homepageFeaturedImage
        );
        $homepageHash = hash('sha256', 'homepage:' . (int) $homepage['id'] . ':' . (string) $homepage['source_hash']);
    } else {
        // With no configured homepage, preserve the article archive as a
        // deliberate fallback at the root while /blog/ remains its own URL.
        $homepageDocument = cms_multilingual_build_document(
            $pdo, 'fa', 'rtl', (string) $settings['site_name'],
            (string) $settings['site_tagline'], $homeBody, '', 'article', ''
        );
        $homepageHash = hash('sha256', 'archive:' . $aggregateHash);
    }
    $homeDirectory = cms_multilingual_ensure_directory($root, ['published', 'fa']);
    cms_multilingual_write_html($homeDirectory, 'index.html', $homepageDocument);
    cms_multilingual_store_source_output(
        $pdo,
        'site:home',
        is_array($homepage) ? (string) $homepage['public_id'] : null,
        $homepageHash,
        'published/fa/index.html',
        hash('sha256', $homepageDocument)
    );
    cms_multilingual_sync_source_tree_to_enabled_locales($pdo);
    return 'published/fa/blog/index.html';
}

/**
 * Remove a generated file only when its recorded relative path is canonical and
 * its resolved target remains inside the expected root. Missing files are OK.
 */
function cms_multilingual_purge_generated_file(string $root, string $relativePath, string $pattern): void
{
    if (preg_match($pattern, $relativePath) !== 1) {
        throw new RuntimeException('مسیر خروجی برای پاک‌سازی معتبر نیست.');
    }
    $file = $root;
    foreach (explode('/', $relativePath) as $segment) {
        $file .= DIRECTORY_SEPARATOR . $segment;
        if (is_link($file)) {
            throw new RuntimeException('مسیر خروجی دارای symlink است و برای جلوگیری از حذف ناامن دست‌نخورده باقی ماند.');
        }
        if (!file_exists($file)) return;
    }
    $resolved = realpath($file);
    if (!is_string($resolved) || !cms_multilingual_path_within($resolved, $root) || !is_file($resolved)) {
        throw new RuntimeException('مسیر فایل خروجی خارج از فضای مجاز است.');
    }
    if (!unlink($resolved) && file_exists($resolved)) {
        throw new RuntimeException('حذف فایل خروجی ناموفق بود.');
    }
}

/**
 * Idempotently purge all public/private translation artifacts after the source
 * SQL row has been deleted. Queue rows retain the source ID, so no source lookup
 * is required to complete cleanup after a retry.
 */
/**
 * Remove only the mirrored copy of one retired Persian page/article path.
 * Locale-owned routing files (for example _redirects.html) are never touched.
 */
function cms_multilingual_remove_mirrored_source_file(PDO $pdo, string $sourceRelativePath): void
{
    if (preg_match('/\\Apublished\\/fa\\/(?:(?:article)\\/)?[\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*\\/index\\.html\\z/uD', $sourceRelativePath) !== 1) {
        throw new InvalidArgumentException('مسیر فایل فارسی برای پاک‌سازی همسان معتبر نیست.');
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $locales = $pdo->query(
        "SELECT locale FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale"
    )->fetchAll(PDO::FETCH_COLUMN);
    $locales = array_values(array_unique(array_merge(['fa'], array_map('strval', $locales))));
    foreach ($locales as $locale) {
        if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1) continue;
        $relative = preg_replace('/\\Apublished\\/fa\\//', 'published/' . $locale . '/', $sourceRelativePath, 1);
        if (!is_string($relative)) continue;
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $currentPath = $root;
        foreach (explode('/', $relative) as $segment) {
            $currentPath .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($currentPath)) {
                throw new RuntimeException('مسیر فایل همسان برای پاک‌سازی symlink است.');
            }
        }
        $parent = dirname($path);
        if (is_file($path)) {
            $real = realpath($path);
            if (!is_string($real) || !cms_multilingual_path_within($real, $root) || !@unlink($real)) {
                throw new RuntimeException('حذف فایل قدیمی HTML از یکی از زبان‌ها ناموفق بود.');
            }
            if (is_dir($parent) && !is_link($parent)) @rmdir($parent);
        }
    }
}

function cms_multilingual_purge_deleted_source(PDO $pdo, string $sourceId, string $locale): void
{
    if (!cms_content_json_id_is_valid($sourceId)
        || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1) {
        throw new InvalidArgumentException('شناسه یا زبان محتوای حذف‌شده معتبر نیست.');
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');

    if ($locale === 'fa') {
        $output = $pdo->prepare(
            "SELECT html_path, content_type FROM mod_multilingual_source_outputs WHERE output_key = :output_key LIMIT 1"
        );
        $output->execute(['output_key' => 'entry:' . $sourceId]);
        $sourceOutput = $output->fetch(PDO::FETCH_ASSOC);
        if (is_array($sourceOutput)) {
            $relative = (string) ($sourceOutput['html_path'] ?? '');
            if (preg_match('/\\Apublished\\/fa\\/(?:(article)\\/)?([\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*)\\/index\\.html\\z/uD', $relative, $match) !== 1) {
                throw new RuntimeException('مسیر خروجی فارسی ثبت‌شده معتبر نیست.');
            }
            cms_multilingual_remove_mirrored_source_file($pdo, $relative);
            $contentType = in_array((string) ($sourceOutput['content_type'] ?? ''), ['page', 'article'], true)
                ? (string) $sourceOutput['content_type']
                : (($match[1] ?? '') === 'article' ? 'article' : '');
            if ($contentType === '') {
                $translationType = $pdo->prepare(
                    'SELECT content_type FROM mod_multilingual_entries WHERE source_content_id = :source_id LIMIT 1'
                );
                $translationType->execute(['source_id' => $sourceId]);
                $candidateType = $translationType->fetchColumn();
                $contentType = in_array($candidateType, ['page', 'article'], true) ? (string) $candidateType : 'page';
            }
            cms_multilingual_record_slug_redirect($root, 'fa', $contentType, $match[2], null, 410);
            cms_multilingual_purge_generated_file(
                $root,
                $relative,
                '/\Apublished\/fa\/(?:article\/)?[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\/index\.html\z/uD'
            );
        }
        $pdo->prepare('DELETE FROM mod_multilingual_source_outputs WHERE output_key = :output_key')
            ->execute(['output_key' => 'entry:' . $sourceId]);
        return;
    }

    $query = $pdo->prepare(
        'SELECT id, content_type, slug, html_path, body_html_path, pending_body_html_path
         FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = :locale LIMIT 1'
    );
    $query->execute(['source_id' => $sourceId, 'locale' => $locale]);
    $entry = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($entry)) return;

    $type = (string) $entry['content_type'];
    $slug = (string) $entry['slug'];
    if (!in_array($type, ['page', 'article'], true)
        || !cms_multilingual_slug_is_valid($slug)) {
        throw new RuntimeException('فراداده ترجمه برای پاک‌سازی معتبر نیست.');
    }
    $publicPath = (string) ($entry['html_path'] ?? '');
    if ($publicPath !== '') {
        $publicPattern = '/\\Apublished\\/' . preg_quote($locale, '/') . '\\/(?:(article)\\/)?([\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*)\\/index\\.html\\z/uD';
        if (preg_match($publicPattern, $publicPath, $publicMatch) !== 1) {
            throw new RuntimeException('مسیر HTML عمومی ترجمه معتبر نیست.');
        }
        // The translated entry carries the authoritative type; root-level slugs no longer encode it.
        cms_multilingual_record_slug_redirect($root, $locale, $type, $publicMatch[2], null, 410);
        cms_multilingual_purge_generated_file($root, $publicPath, $publicPattern);
    }

    $privateRoot = realpath(CMS_PRIVATE_PATH);
    if ($privateRoot === false) throw new RuntimeException('فضای خصوصی در دسترس نیست.');
    $privatePattern = '/\A(?:modules\/multilingual\/)?translations\/' . preg_quote($locale, '/') . '\/' . preg_quote($type, '/') . '\/[\p{L}\p{M}\p{N}\x{200C}-]+\.html\z/uD';
    foreach (array_unique([(string) ($entry['body_html_path'] ?? ''), (string) ($entry['pending_body_html_path'] ?? '')]) as $privatePath) {
        if ($privatePath === '') continue;
        cms_multilingual_purge_generated_file($privateRoot, $privatePath, $privatePattern);
    }
    $pdo->prepare('DELETE FROM mod_multilingual_entries WHERE id = :id')
        ->execute(['id' => (int) $entry['id']]);
}

/** Queue every locale's cleanup before deleting its source row, in the same SQL transaction. */
function cms_multilingual_queue_deleted_source(PDO $pdo, string $sourceId): int
{
    if (!cms_content_json_id_is_valid($sourceId) || !$pdo->inTransaction()) {
        throw new InvalidArgumentException('شناسه محتوای حذف‌شده یا تراکنش صف معتبر نیست.');
    }
    // Delete the route manifest before the deleted source row disappears so
    // public requests cannot trust a stale published route during worker delay.
    cms_multilingual_invalidate_route_type_map();
    $pdo->prepare(
        "UPDATE mod_multilingual_source_outputs o
         INNER JOIN content_items c ON c.public_id = o.source_content_id
         SET o.content_type = c.content_type
         WHERE o.output_key = :output_key"
    )->execute(['output_key' => 'entry:' . $sourceId]);
    $source = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('entry', :source_id, 'fa', 'source-deleted', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending',
             attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $source->execute(['source_id' => $sourceId]);
    $affected = $source->rowCount();

    $targets = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'entry', e.source_content_id, e.locale, 'source-deleted', 'pending'
         FROM mod_multilingual_entries e
         WHERE e.source_content_id = :source_id
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $targets->execute(['source_id' => $sourceId]);
    $affected += $targets->rowCount();

    cms_multilingual_queue_archive_rebuilds($pdo, 'source-deleted');
    return $affected;
}

/** Build the Persian source HTML directly from the canonical private JSON document. */
/**
 * Publish the Persian HTML mirror to every enabled locale and create the
 * normal translation records/notices for this exact source revision.
 *
 * Locale routes remain pending until every target HTML is translated, verified,
 * and published. The explicit translation Send action remains the only operation
 * that writes order snapshots to GitHub.
 */
function cms_multilingual_publish_source_translation_work(PDO $pdo, string $sourceId): array
{
    if (!cms_content_json_id_is_valid($sourceId) || $pdo->inTransaction()) {
        throw new InvalidArgumentException('شناسه محتوا یا وضعیت تراکنش برای همگام‌سازی ترجمه معتبر نیست.');
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $marker = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . '.multilingual-active';
    if (is_link($marker) || !is_file($marker)) {
        return ['status' => 'module-inactive', 'queued' => [], 'unchanged' => []];
    }
    $sourceQuery = $pdo->prepare(
        "SELECT content_type, status FROM content_items WHERE public_id = :id LIMIT 1"
    );
    $sourceQuery->execute(['id' => $sourceId]);
    $source = $sourceQuery->fetch(PDO::FETCH_ASSOC);
    if (!is_array($source) || ($source['status'] ?? '') !== 'published'
        || !in_array($source['content_type'] ?? '', ['page', 'article'], true)) {
        return ['status' => 'not-published', 'queued' => [], 'unchanged' => []];
    }

    // Build the canonical Persian document first. This also mirrors its HTML shell
    // into every enabled locale without replacing an existing translated document.
    cms_multilingual_build_source_entry($pdo, $sourceId);
    if (($source['content_type'] ?? '') === 'article') {
        cms_multilingual_build_source_archive($pdo);
    }

    // Create/update the database entry, private draft build and translation notice
    // for each enabled locale. The initial mirrored file keeps the Persian path;
    // the validated translated-slug marker moves only the locale copy at import.
    $result = cms_multilingual_publish_translation_notices($pdo, $sourceId);
    cms_multilingual_build_locale_map($pdo);
    return $result;
}

function cms_multilingual_build_source_entry(PDO $pdo, string $sourceId, bool $syncLocales = true): bool
{
    if (!cms_content_json_id_is_valid($sourceId)) throw new InvalidArgumentException('شناسه محتوای فارسی معتبر نیست.');
    cms_multilingual_invalidate_route_type_map();
    $query = $pdo->prepare(
        'SELECT public_id, content_type, slug, title, excerpt, status, seo_title, seo_description, seo_keyword, robots, source_hash
         FROM content_items WHERE public_id = :id LIMIT 1'
    );
    $query->execute(['id' => $sourceId]);
    $item = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($item)) {
        cms_multilingual_purge_deleted_source($pdo, $sourceId, 'fa');
        cms_multilingual_build_page_identity_map($pdo);
        return true;
    }
    $slugCollision = $pdo->prepare(
        "SELECT public_id FROM content_items
         WHERE slug = :slug AND status = 'published' AND content_type <> :content_type
         LIMIT 1"
    );
    $slugCollision->execute(['slug' => (string) $item['slug'], 'content_type' => (string) $item['content_type']]);
    if ($slugCollision->fetchColumn() !== false) {
        throw new RuntimeException('نامک برگه و مقاله منتشرشده یکسان است؛ ساخت HTML ریشه‌ای بدون بازنویسی محتوای دیگر متوقف شد.');
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $oldOutputQuery = $pdo->prepare(
        "SELECT html_path FROM mod_multilingual_source_outputs WHERE output_key = :key LIMIT 1"
    );
    $oldOutputQuery->execute(['key' => 'entry:' . $sourceId]);
    $oldOutputPath = $oldOutputQuery->fetchColumn();
    $oldSlug = null;
    if (is_string($oldOutputPath)
        && preg_match('/\\Apublished\\/fa\\/(?:(article)\\/)?([\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*)\\/index\\.html\\z/uD', $oldOutputPath, $oldMatch) === 1) {
        // Root-level public slugs no longer encode whether an item is a page or article.
        // The current source row is authoritative for the redirect type on withdrawal.
        $oldSlug = $oldMatch[2];
    }
    if ($item['status'] === 'published') {
        cms_multilingual_clear_slug_redirect(
            $root,
            'fa',
            (string) $item['content_type'],
            (string) $item['slug']
        );
    }
    if (is_string($oldOutputPath)
        && preg_match('/\\Apublished\\/fa\\/(?:(?:article)\\/)?[\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*\\/index\\.html\\z/uD', $oldOutputPath) === 1
        && ($oldSlug !== (string) $item['slug'] || $item['status'] !== 'published')) {
        cms_multilingual_remove_mirrored_source_file($pdo, $oldOutputPath);
    }
    if (is_string($oldSlug)
        && ($oldSlug !== $item['slug'] || $item['status'] !== 'published')) {
        $redirectStatus = $item['status'] === 'published' ? 301 : 410;
        cms_multilingual_record_slug_redirect(
            $root,
            'fa',
            (string) $item['content_type'],
            $oldSlug,
            $redirectStatus === 301 ? (string) $item['slug'] : null,
            $redirectStatus
        );
    }
    $sourcePath = cms_multilingual_content_html_path('fa', (string) $item['content_type'], (string) $item['slug']);
    $sourceSegments = ['published', 'fa'];
    if ($item['content_type'] === 'article') $sourceSegments[] = 'article';
    $sourceSegments[] = (string) $item['slug'];
    $directory = cms_multilingual_ensure_directory($root, $sourceSegments);
    $path = $directory . DIRECTORY_SEPARATOR . 'index.html';
    if ($item['status'] !== 'published') {
        cms_multilingual_remove_mirrored_source_file($pdo, $sourcePath);
        if (is_string($oldOutputPath)
            && preg_match('/\\Apublished\\/fa\\/(?:(article)\\/)?[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\\/index\\.html\\z/uD', $oldOutputPath) === 1) {
            $oldFile = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldOutputPath);
            if (!is_link($oldFile) && is_file($oldFile)
                && cms_multilingual_path_within(realpath($oldFile) ?: '', $root)) @unlink($oldFile);
        }
        if (!is_link($path) && is_file($path) && cms_multilingual_path_within(realpath($path) ?: '', $root)) @unlink($path);
        $pdo->prepare('DELETE FROM mod_multilingual_source_outputs WHERE output_key = :key')
            ->execute(['key' => 'entry:' . $sourceId]);
        cms_multilingual_build_page_identity_map($pdo);
        return true;
    }

    $source = cms_content_json_load((string) $item['content_type'], $sourceId);
    $body = cms_content_render_document($source['document']['content']);
    $settings = cms_settings_repository_get($pdo);
    $document = cms_multilingual_build_document(
        $pdo,
        'fa',
        'rtl',
        (string) (($item['seo_title'] ?? '') !== '' ? $item['seo_title'] : $item['title']),
        (string) (($item['seo_description'] ?? '') !== '' ? $item['seo_description'] : ($item['excerpt'] ?? $settings['site_tagline'])),
        $body,
        cms_multilingual_content_url_path('', (string) $item['content_type'], (string) $item['slug']),
        (string) $item['content_type'],
        $sourceId,
        is_string($item['robots'] ?? null) ? (string) $item['robots'] : null,
        null,
        is_string($item['excerpt'] ?? null) ? (string) $item['excerpt'] : '',
        is_string($item['seo_keyword'] ?? null) ? (string) $item['seo_keyword'] : '',
        is_array($source['document']['content']['featured_image'] ?? null)
            ? $source['document']['content']['featured_image'] : null
    );
    cms_multilingual_write_html($directory, 'index.html', $document);
    if ($syncLocales) cms_multilingual_sync_source_tree_to_enabled_locales($pdo);
    cms_multilingual_store_source_output(
        $pdo,
        'entry:' . $sourceId,
        $sourceId,
        (string) $item['source_hash'],
        $sourcePath,
        hash('sha256', $document),
        (string) $item['content_type']
    );
    cms_multilingual_build_page_identity_map($pdo);
    return true;
}

/** Rebuild every published locale version for one source so canonical and hreflang stay reciprocal. */
function cms_multilingual_queue_all_switcher_rebuilds(PDO $pdo, string $reason = 'language-list-changed'): int
{
    if (preg_match('/\\A[a-z0-9-]{1,80}\\z/D', $reason) !== 1) {
        throw new InvalidArgumentException('علت بازسازی زبان‌ها معتبر نیست.');
    }
    $source = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'entry', public_id, 'fa', :reason, 'pending'
         FROM content_items WHERE status = 'published'
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $source->execute(['reason' => $reason]);
    $targets = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'entry', e.source_content_id, e.locale, :reason, 'pending'
         FROM mod_multilingual_entries e
         INNER JOIN mod_multilingual_languages l ON l.locale = e.locale AND l.is_enabled = 1
         WHERE e.status = 'published'
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $targets->execute(['reason' => $reason]);
    return $source->rowCount() + $targets->rowCount();
}

/** Rebuild a published entry's outer HTML shell while retaining its translated HTML fragment. */
function cms_multilingual_build_sitemap(PDO $pdo, bool $includeTargets = true): string
{
    $origin = cms_multilingual_site_origin();
    if ($origin === '') throw new RuntimeException('دامنه اصلی سایت برای ساخت sitemap تنظیم نشده است.');
    $basePath = ''; // Published HTML and sitemap URLs are always rooted at the domain, never the installation folder.
    require_once dirname(__DIR__, 2) . '/app/settings_repository.php';
    $homepageSettings = cms_settings_repository_get($pdo);
    $homepageId = (int) ($homepageSettings['homepage_page_id'] ?? 0);
    $homepagePublicId = null;
    if ($homepageId > 0) {
        $homepageSource = $pdo->prepare(
            "SELECT public_id FROM content_items
             WHERE id = :id AND content_type = 'page' AND status = 'published' LIMIT 1"
        );
        $homepageSource->execute(['id' => $homepageId]);
        $homepagePublicId = $homepageSource->fetchColumn();
        if (!is_string($homepagePublicId) || !cms_content_json_id_is_valid($homepagePublicId)) {
            $homepagePublicId = null;
        }
    }
    $sourceRobots = $pdo->query(
        "SELECT robots FROM mod_multilingual_languages WHERE locale = 'fa' AND is_source = 1 LIMIT 1"
    )->fetchColumn();
    $sourceDefaultRobots = is_string($sourceRobots) ? $sourceRobots : 'index,follow';
    $includeSource = str_starts_with($sourceDefaultRobots, 'index,');
    $languages = $includeTargets ? $pdo->query(
        "SELECT locale, url_prefix, robots FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_public_ready = 1 AND is_source = 0 ORDER BY locale"
    )->fetchAll(PDO::FETCH_ASSOC) : [];
    $sourceRows = $pdo->query(
        "SELECT public_id, content_type, slug, robots FROM content_items
         WHERE status = 'published' ORDER BY public_id"
    )->fetchAll(PDO::FETCH_ASSOC);
    $translationRows = $includeTargets ? $pdo->query(
        "SELECT e.source_content_id, e.locale, e.content_type, e.slug, l.url_prefix,
                 COALESCE(e.robots, l.robots) AS robots
         FROM mod_multilingual_entries e
         INNER JOIN mod_multilingual_languages l
           ON l.locale = e.locale AND l.is_enabled = 1 AND l.is_public_ready = 1 AND l.is_source = 0
         WHERE e.status = 'published' AND e.equivalence_verified = 1
           AND COALESCE(e.robots, l.robots) NOT LIKE 'noindex%'
         ORDER BY e.source_content_id, e.locale"
    )->fetchAll(PDO::FETCH_ASSOC) : [];
    $translationsBySource = [];
    foreach ($translationRows as $translationRow) {
        $translationsBySource[(string) $translationRow['source_content_id']][] = $translationRow;
    }
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $xml = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'
        . ' xmlns:xhtml="http://www.w3.org/1999/xhtml">';
    $homeRootUrls = [];
    $homeAlternateUrls = [];
    $homepageSourceRobots = $sourceDefaultRobots;
    if (is_string($homepagePublicId)) {
        $homepageRobotsQuery = $pdo->prepare('SELECT robots FROM content_items WHERE public_id = :id LIMIT 1');
        $homepageRobotsQuery->execute(['id' => $homepagePublicId]);
        $homepageOverride = $homepageRobotsQuery->fetchColumn();
        if (is_string($homepageOverride)) $homepageSourceRobots = $homepageOverride;
    }
    if (str_starts_with($homepageSourceRobots, 'index,')) {
        $homeRootUrls['fa'] = $origin . $basePath . '/';
        $homeAlternateUrls['fa'] = $homeRootUrls['fa'];
    }
    $homepageTranslation = $pdo->prepare(
        "SELECT 1 FROM mod_multilingual_entries
         WHERE source_content_id = :source_id AND locale = :locale
           AND content_type = 'page' AND status = 'published' AND equivalence_verified = 1
         LIMIT 1"
    );
    foreach ($languages as $language) {
        $locale = (string) $language['locale'];
        if (!str_starts_with((string) ($language['robots'] ?? 'index,follow'), 'index,')) continue;
        $url = $origin . $basePath . '/' . $language['url_prefix'] . '/';
        // A selected homepage is a locale-root route only when that locale has
        // a published, equivalence-verified translation of the selected page.
        // Never publish a locale root that static routing will correctly return as 404.
        if ($homepagePublicId === null) {
            $homeRootUrls[$locale] = $url;
            $homeAlternateUrls[$locale] = $url;
        } else {
            $homepageTranslation->execute(['source_id' => $homepagePublicId, 'locale' => $locale]);
            if ($homepageTranslation->fetchColumn() !== false) {
                $homeRootUrls[$locale] = $url;
                $homeAlternateUrls[$locale] = $url;
            }
        }
    }
    $homeDefault = $homeAlternateUrls['fa'] ?? (reset($homeAlternateUrls) ?: '');
    foreach ($homeRootUrls as $locale => $url) {
        $xml .= '<url><loc>' . $escape($url) . '</loc>';
        if (isset($homeAlternateUrls[$locale])) {
            foreach ($homeAlternateUrls as $alternateLocale => $alternateUrl) {
                $xml .= '<xhtml:link rel="alternate" hreflang="' . $escape((string) $alternateLocale)
                    . '" href="' . $escape($alternateUrl) . '"/>';
            }
            if ($homeDefault !== '') {
                $xml .= '<xhtml:link rel="alternate" hreflang="x-default" href="' . $escape($homeDefault) . '"/>';
            }
        }
        $xml .= '</url>';
    }
    $archiveUrls = [];
    if ($includeSource) $archiveUrls['fa'] = $origin . $basePath . '/blog/';
    foreach ($languages as $language) {
        if (!str_starts_with((string) ($language['robots'] ?? 'index,follow'), 'index,')) continue;
        $archiveUrls[(string) $language['locale']] = $origin . $basePath . '/'
            . $language['url_prefix'] . '/blog/';
    }
    $archiveDefault = $archiveUrls['fa'] ?? (reset($archiveUrls) ?: '');
    foreach ($archiveUrls as $locale => $archiveUrl) {
        $xml .= '<url><loc>' . $escape($archiveUrl) . '</loc>';
        foreach ($archiveUrls as $alternateLocale => $alternateUrl) {
            $xml .= '<xhtml:link rel="alternate" hreflang="' . $escape((string) $alternateLocale)
                . '" href="' . $escape($alternateUrl) . '"/>';
        }
        if ($archiveDefault !== '') {
            $xml .= '<xhtml:link rel="alternate" hreflang="x-default" href="' . $escape($archiveDefault) . '"/>';
        }
        $xml .= '</url>';
    }

    foreach ($sourceRows as $source) {
        $type = (string) $source['content_type'];
        if (!in_array($type, ['page', 'article'], true)
            || ($type === 'page' && is_string($homepagePublicId)
                && (string) $source['public_id'] === $homepagePublicId)) continue;
        $versions = [];
        $sourceRobotsForEntry = is_string($source['robots'] ?? null) ? (string) $source['robots'] : $sourceDefaultRobots;
        if (str_starts_with($sourceRobotsForEntry, 'index,')) {
            $versions['fa'] = $origin . $basePath . '/'
                . cms_multilingual_content_url_path('', $type, (string) $source['slug']);
        }
        foreach ($translationsBySource[(string) $source['public_id']] ?? [] as $translation) {
            if ($translation['content_type'] !== $type) continue;
            $versions[(string) $translation['locale']] = $origin . $basePath . '/'
                . cms_multilingual_content_url_path((string) $translation['url_prefix'], $type, (string) $translation['slug']);
        }
        if ($versions === []) continue;
        $versionDefault = $versions['fa'] ?? (reset($versions) ?: '');
        foreach ($versions as $url) {
            $xml .= '<url><loc>' . $escape($url) . '</loc>';
            foreach ($versions as $alternateLocale => $alternateUrl) {
                $xml .= '<xhtml:link rel="alternate" hreflang="' . $escape((string) $alternateLocale)
                    . '" href="' . $escape($alternateUrl) . '"/>';
            }
            if ($versionDefault !== '') {
                $xml .= '<xhtml:link rel="alternate" hreflang="x-default" href="' . $escape($versionDefault) . '"/>';
            }
            $xml .= '</url>';
        }
    }
    $xml .= '</urlset>';
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    cms_multilingual_write_html($root, 'sitemap.xml', $xml);
    return 'sitemap.xml';
}

/** Process a bounded batch of rebuild jobs; invoke from a scheduled CLI worker, not a web request. */
function cms_multilingual_process_queue(PDO $pdo, int $limit = 10): array
{
    if ($limit < 1 || $limit > 100 || $pdo->inTransaction()) {
        throw new InvalidArgumentException('اندازه دسته بازسازی یا وضعیت تراکنش معتبر نیست.');
    }
    return cms_multilingual_with_build_lock(static function () use ($pdo, $limit): array {
            return cms_multilingual_process_queue_unlocked($pdo, $limit);
    });
}

/** Recover jobs abandoned by a terminated worker; callers must hold the static HTML build lock. */
function cms_multilingual_recover_stale_build_jobs(PDO $pdo): array
{
    if ($pdo->inTransaction()) throw new RuntimeException('بازیابی صف چندزبانه به اتصال بدون تراکنش نیاز دارد.');
    $staleJobs = $pdo->query(
        "SELECT id, target_type, target_key, locale, attempts
         FROM mod_multilingual_build_queue
         WHERE status = 'processing' AND updated_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 MINUTE)"
    )->fetchAll(PDO::FETCH_ASSOC);
    if ($staleJobs === []) return ['requeued' => 0, 'failed' => 0];
    $duplicateQuery = $pdo->prepare(
        "SELECT status FROM mod_multilingual_build_queue
         WHERE target_type = :type AND target_key = :target AND locale = :locale
           AND status IN ('pending','failed')"
    );
    $recoverStale = $pdo->prepare(
        "UPDATE mod_multilingual_build_queue SET status = :status, updated_at = CURRENT_TIMESTAMP
         WHERE id = :id AND status = 'processing'"
    );
    $deleteStale = $pdo->prepare(
        "DELETE FROM mod_multilingual_build_queue WHERE id = :id AND status = 'processing'"
    );
    $requeued = 0;
    $failed = 0;
    foreach ($staleJobs as $stale) {
        $duplicateQuery->execute([
            'type' => $stale['target_type'],
            'target' => $stale['target_key'],
            'locale' => $stale['locale'],
        ]);
        $duplicates = $duplicateQuery->fetchAll(PDO::FETCH_COLUMN);
        $hasPending = in_array('pending', $duplicates, true);
        $status = ((int) $stale['attempts'] >= 5 || $hasPending) ? 'failed' : 'pending';
        if ($status === 'failed' && in_array('failed', $duplicates, true)) {
            // Preserve the existing failure record instead of violating the
            // status-inclusive unique key when a newer processing copy crashed.
            $deleteStale->execute(['id' => (int) $stale['id']]);
            if ($deleteStale->rowCount() === 1) $failed++;
            continue;
        }
        $recoverStale->execute(['status' => $status, 'id' => (int) $stale['id']]);
        if ($recoverStale->rowCount() === 1) {
            if ($status === 'pending') $requeued++;
            else $failed++;
        }
    }
    return ['requeued' => $requeued, 'failed' => $failed];
}

/** Process a bounded queue batch while the caller holds the shared publication lock. */
function cms_multilingual_translation_entry_needs_draft(?array $entry, array $source, string $locale): bool
{
    if (!is_array($entry)) return true;
    $sourceHash = $source['source_hash'] ?? null;
    $entrySourceHash = $entry['source_hash'] ?? null;
    if (!is_string($sourceHash) || !is_string($entrySourceHash)
        || !hash_equals($sourceHash, $entrySourceHash)) return true;

    $pendingPath = is_string($entry['pending_body_html_path'] ?? null)
        ? trim((string) $entry['pending_body_html_path']) : '';
    if ($pendingPath !== '') {
        $sourceId = (string) ($source['public_id'] ?? '');
        $contentType = (string) ($source['content_type'] ?? '');
        $expectedPath = 'modules/multilingual/translations/' . $locale . '/' . $contentType . '/' . $sourceId . '.html';
        if (!hash_equals($expectedPath, $pendingPath)
            || !defined('CMS_PRIVATE_PATH') || !is_string(CMS_PRIVATE_PATH)
            || is_link(CMS_PRIVATE_PATH) || !is_dir(CMS_PRIVATE_PATH)) return true;
        $privateRoot = realpath(CMS_PRIVATE_PATH);
        if ($privateRoot === false) return true;
        $draftFile = $privateRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $pendingPath);
        if (is_link($draftFile) || !is_file($draftFile)
            || !cms_multilingual_path_within(realpath($draftFile) ?: '', $privateRoot)) return true;
        $draftHtml = file_get_contents($draftFile);
        $fingerprint = hash(
            'sha256',
            $sourceHash . "\x1f" . (string) ($source['title'] ?? '') . "\x1f" . (string) ($source['slug'] ?? '')
                . "\x1f" . (string) ($source['excerpt'] ?? '')
        );
        return !is_string($draftHtml)
            || !cms_multilingual_has_leading_source_fingerprint_marker($draftHtml, $fingerprint);
    }

    $expectedMetaHash = hash(
        'sha256',
        (string) ($source['title'] ?? '') . "\x1f" . (string) ($source['slug'] ?? '')
            . "\x1f" . (string) ($source['excerpt'] ?? '')
    );
    $sourceExcerpt = trim((string) ($source['excerpt'] ?? ''));
    $entryExcerpt = trim((string) ($entry['excerpt'] ?? ''));
    $excerptNeedsTranslation = $sourceExcerpt !== ''
        && ($entryExcerpt === '' || cms_multilingual_translation_is_source_copy($sourceExcerpt, $entryExcerpt, $locale));
    $publishedHtmlHasCurrentFingerprint = false;
    $publishedPath = is_string($entry['html_path'] ?? null) ? (string) $entry['html_path'] : '';
    if (($entry['status'] ?? '') === 'published' && $publishedPath !== '') {
        // The multilingual module lives under the public site root; unlike
        // CMS_PRIVATE_PATH there is no CMS_PUBLIC_PATH constant in this CMS.
        $publicRoot = realpath(dirname(__DIR__, 2));
        if ($publicRoot !== false) {
            $publishedFile = $publicRoot . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $publishedPath);
            if (!is_link($publishedFile) && is_file($publishedFile)
                && cms_multilingual_path_within(realpath($publishedFile) ?: '', $publicRoot)) {
                $publishedHtml = file_get_contents($publishedFile);
                $fingerprint = hash(
                    'sha256',
                    $sourceHash . "\x1f" . (string) ($source['title'] ?? '') . "\x1f"
                        . (string) ($source['slug'] ?? '') . "\x1f" . (string) ($source['excerpt'] ?? '')
                );
                $publishedHtmlHasCurrentFingerprint = is_string($publishedHtml)
                    && cms_multilingual_has_leading_source_fingerprint_marker($publishedHtml, $fingerprint);
            }
        }
    }
    return ($entry['status'] ?? '') !== 'published'
        || !$publishedHtmlHasCurrentFingerprint
        || !is_string($entry['source_meta_hash'] ?? null)
        || !hash_equals($expectedMetaHash, (string) $entry['source_meta_hash'])
        || (int) ($entry['equivalence_verified'] ?? 0) !== 1
        || $excerptNeedsTranslation;
}

function cms_multilingual_process_queue_unlocked(PDO $pdo, int $limit = 10): array
{
    if ($limit < 1 || $limit > 100 || $pdo->inTransaction()) {
        throw new InvalidArgumentException('اندازه دسته بازسازی یا وضعیت تراکنش معتبر نیست.');
    }
    cms_multilingual_recover_stale_build_jobs($pdo);
    $pendingDuplicate = $pdo->prepare(
        "SELECT 1 FROM mod_multilingual_build_queue
         WHERE target_type = :type AND target_key = :target AND locale = :locale
           AND status = 'pending' LIMIT 1"
    );
    // Exponential retry delay: 1, 2, 4 and 8 minutes. Five attempts maximum.
    $jobs = $pdo->query(
        "SELECT id, target_type, target_key, locale, reason, attempts
         FROM mod_multilingual_build_queue
         WHERE status = 'pending' AND attempts < 5
           AND TIMESTAMPDIFF(MINUTE, updated_at, CURRENT_TIMESTAMP) >=
               CASE attempts WHEN 0 THEN 0 WHEN 1 THEN 1 WHEN 2 THEN 2 WHEN 3 THEN 4 ELSE 8 END
         ORDER BY id ASC LIMIT " . (int) $limit
    )->fetchAll(PDO::FETCH_ASSOC);
    $completed = 0;
    $failed = 0;
    $sourceArchiveDirty = false;
    $noticeSourceIds = [];
    foreach ($jobs as $job) {
        $claim = $pdo->prepare(
            "UPDATE mod_multilingual_build_queue SET status = 'processing', attempts = attempts + 1
             WHERE id = :id AND status = 'pending'"
        );
        $claim->execute(['id' => (int) $job['id']]);
        if ($claim->rowCount() !== 1) continue;
        $entryTransaction = false;
        try {
            if ($job['target_type'] === 'entry') {
                // Hold the source row lock through artifact generation and queue completion.
                // Deletion uses the same row lock, so it can always enqueue a later purge.
                $pdo->beginTransaction();
                $entryTransaction = true;
                $sourceExists = $pdo->prepare(
                    'SELECT public_id, status, content_type, slug, title, excerpt, source_hash FROM content_items WHERE public_id = :source_id FOR UPDATE'
                );
                $sourceExists->execute(['source_id' => $job['target_key']]);
                $sourceRow = $sourceExists->fetch(PDO::FETCH_ASSOC);
                if (!is_array($sourceRow)) {
                    cms_multilingual_purge_deleted_source($pdo, (string) $job['target_key'], (string) $job['locale']);
                    if ($job['locale'] === 'fa') $sourceArchiveDirty = true;
                    // A deleted source may have been the selected homepage or blog landing page.
                    // Refresh the DB-free route map before committing the purge and completing the job.
                    cms_multilingual_build_homepage_map($pdo);
                    // Remove an older completed row before this queue item transitions to done.
                    $pdo->prepare(
                        "DELETE FROM mod_multilingual_build_queue
                         WHERE target_type = :type AND target_key = :target AND locale = :locale
                           AND status = 'done' AND id <> :id"
                    )->execute([
                        'type' => $job['target_type'], 'target' => $job['target_key'],
                        'locale' => $job['locale'], 'id' => (int) $job['id'],
                    ]);
                    $pdo->prepare("UPDATE mod_multilingual_build_queue SET status = 'done' WHERE id = :id")
                        ->execute(['id' => (int) $job['id']]);
                    $pdo->prepare("DELETE FROM mod_multilingual_build_queue
                        WHERE target_type = :type AND target_key = :target AND locale = :locale
                          AND status = 'failed' AND id <> :id")->execute([
                        'type' => $job['target_type'], 'target' => $job['target_key'],
                        'locale' => $job['locale'], 'id' => (int) $job['id'],
                    ]);
                    $pdo->commit();
                    $completed++;
                    continue;
                }
                if (($sourceRow['status'] ?? '') !== 'published') {
                    // Unpublishing a source removes its Persian and destination HTML.
                    // The artifact ledger later removes the corresponding GitHub files.
                    cms_multilingual_purge_deleted_source($pdo, (string) $job['target_key'], (string) $job['locale']);
                    if ($job['locale'] === 'fa') $sourceArchiveDirty = true;
                    cms_multilingual_build_homepage_map($pdo);
                    // Remove an older completed row before this queue item transitions to done.
                    $pdo->prepare(
                        "DELETE FROM mod_multilingual_build_queue
                         WHERE target_type = :type AND target_key = :target AND locale = :locale
                           AND status = 'done' AND id <> :id"
                    )->execute([
                        'type' => $job['target_type'], 'target' => $job['target_key'],
                        'locale' => $job['locale'], 'id' => (int) $job['id'],
                    ]);
                    $pdo->prepare("UPDATE mod_multilingual_build_queue SET status = 'done' WHERE id = :id")
                        ->execute(['id' => (int) $job['id']]);
                    $pdo->commit();
                    $completed++;
                    continue;
                }
            }
            // Serialize every locale output build against enable/disable changes.
            // The settings update locks this same language row; if a worker is
            // already building, disable waits and removes its output afterwards.
            // If disable wins first, this worker observes the disabled state.
            if (!$entryTransaction) {
                $pdo->beginTransaction();
                $entryTransaction = true;
            }
            $localeEnabled = $pdo->prepare(
                'SELECT is_enabled FROM mod_multilingual_languages WHERE locale = :locale LIMIT 1 FOR UPDATE'
            );
            $localeEnabled->execute(['locale' => $job['locale']]);
            if ($job['locale'] !== 'fa' && (int) $localeEnabled->fetchColumn() !== 1) {
                // Remove an older completed row before this queue item transitions to done.
                $pdo->prepare(
                    "DELETE FROM mod_multilingual_build_queue
                     WHERE target_type = :type AND target_key = :target AND locale = :locale
                       AND status = 'done' AND id <> :id"
                )->execute([
                    'type' => $job['target_type'], 'target' => $job['target_key'],
                    'locale' => $job['locale'], 'id' => (int) $job['id'],
                ]);
                $pdo->prepare("UPDATE mod_multilingual_build_queue SET status = 'done' WHERE id = :id")
                    ->execute(['id' => (int) $job['id']]);
                if ($entryTransaction) $pdo->commit();
                $completed++;
                continue;
            }

            if ($job['target_type'] === 'entry' && $job['locale'] === 'fa') {
                if (!cms_multilingual_build_source_entry($pdo, (string) $job['target_key'])) {
                    throw new RuntimeException('ساخت HTML فارسی برای صفحه منتشرشده تأیید نشد.');
                }
                $sourceArchiveDirty = true;
            } elseif ($job['target_type'] === 'entry') {
                $targetStateQuery = $pdo->prepare(
                    "SELECT status, source_hash, source_meta_hash, excerpt, equivalence_verified, html_path, pending_body_html_path
                     FROM mod_multilingual_entries
                     WHERE source_content_id = :source_id AND locale = :locale LIMIT 1"
                );
                $targetStateQuery->execute([
                    'source_id' => (string) $job['target_key'],
                    'locale' => (string) $job['locale'],
                ]);
                $targetState = $targetStateQuery->fetch(PDO::FETCH_ASSOC);
                $translationNeedsDraft = cms_multilingual_translation_entry_needs_draft(
                    is_array($targetState) ? $targetState : null,
                    $sourceRow,
                    (string) $job['locale']
                );
                // A queue item may only refresh routes, switchers or cached shells.
                // Do not turn those maintenance jobs into duplicate translation work.
                if ($translationNeedsDraft
                    && in_array((string) ($sourceRow['content_type'] ?? ''), ['page', 'article'], true)) {
                    // Record current section revisions for page and article translations.
                    // Legacy content without stable section IDs remains on the full-HTML notice path.
                    $sourceSlug = (string) ($sourceRow['slug'] ?? '');
                    $sourceRelative = cms_multilingual_content_html_path('fa', (string) ($sourceRow['content_type'] ?? ''), $sourceSlug);
                    $sourceOutputQuery = $pdo->prepare(
                        'SELECT html_hash FROM mod_multilingual_source_outputs
                         WHERE output_key = :output_key AND html_path = :html_path AND source_hash = :source_hash LIMIT 1'
                    );
                    $sourceOutputQuery->execute([
                        'output_key' => 'entry:' . (string) $job['target_key'],
                        'html_path' => $sourceRelative,
                        'source_hash' => (string) ($sourceRow['source_hash'] ?? ''),
                    ]);
                    $sourceOutputHash = $sourceOutputQuery->fetchColumn();
                    $sourceRoot = realpath(dirname(__DIR__, 2));
                    $sourceFile = $sourceRoot !== false
                        ? $sourceRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourceRelative) : '';
                    if (!is_string($sourceOutputHash) || preg_match('/\\A[a-f0-9]{64}\\z/D', $sourceOutputHash) !== 1
                        || $sourceRoot === false || $sourceFile === '' || is_link($sourceFile)
                        || !is_file($sourceFile) || !cms_multilingual_path_within(realpath($sourceFile) ?: '', $sourceRoot)
                        || !hash_equals($sourceOutputHash, (string) @hash_file('sha256', $sourceFile))) {
                        throw new RuntimeException('HTML فارسی جاری پیش از ثبت revisionهای سکشن مقصد آماده یا معتبر نیست.');
                    }
                    $sourceHtml = file_get_contents($sourceFile);
                    if (!is_string($sourceHtml) || $sourceHtml === '') {
                        throw new RuntimeException('خواندن HTML فارسی برای حافظه سکشن ناموفق بود.');
                    }
                    try {
                        cms_multilingual_build_section_translation_draft(
                            $pdo,
                            (string) $job['target_key'],
                            (string) $job['locale'],
                            $sourceHtml
                        );
                    } catch (DomainException | InvalidArgumentException $legacySectionError) {
                        // A legacy page/article without complete section IDs stays on
                        // the existing full-page manual translation workflow.
                        error_log('Section draft skipped for legacy content ' . (string) $job['target_key'] . ': ' . $legacySectionError->getMessage());
                    }
                    // Queue the full-HTML notice whether section draft generation
                    // succeeded or a legacy document had no stable section IDs.
                    $noticeSourceIds[] = (string) $job['target_key'];
                }
                // Only stale or explicitly pending translations receive a new private draft.
                // Current translations are left untouched by maintenance-only queue reasons.
            } elseif ($job['target_type'] === 'shared' && $job['locale'] !== 'fa') {
                $sharedBuildResult = cms_multilingual_build_shared_chrome($pdo, (string) $job['locale'], true);
                if (($sharedBuildResult['status'] ?? '') === 'needs_translation') {
                    throw new DomainException('اجزای مشترک این زبان هنوز ترجمه کامل ندارند؛ بازسازی پس از دریافت ترجمه دوباره تلاش می‌شود.');
                }
                cms_multilingual_build_archive($pdo, (string) $job['locale']);
            } elseif ($job['target_type'] === 'site' && $job['locale'] === 'fa') {
                cms_multilingual_build_shared_chrome($pdo, 'fa', true);
                cms_multilingual_build_source_archive($pdo);
                $sourceArchiveDirty = false;
            } elseif ($job['target_type'] === 'site') {
                $sharedBuildResult = cms_multilingual_build_shared_chrome($pdo, (string) $job['locale'], true);
                if (($sharedBuildResult['status'] ?? '') === 'needs_translation') {
                    throw new DomainException('اجزای مشترک این زبان هنوز ترجمه کامل ندارند؛ بازسازی پس از دریافت ترجمه دوباره تلاش می‌شود.');
                }
                cms_multilingual_build_archive($pdo, (string) $job['locale']);
            }
            cms_multilingual_build_homepage_map($pdo);
            // Remove an older completed row before this queue item transitions to done.
            $pdo->prepare(
                "DELETE FROM mod_multilingual_build_queue
                 WHERE target_type = :type AND target_key = :target AND locale = :locale
                   AND status = 'done' AND id <> :id"
            )->execute([
                'type' => $job['target_type'], 'target' => $job['target_key'],
                'locale' => $job['locale'], 'id' => (int) $job['id'],
            ]);
            $pdo->prepare("UPDATE mod_multilingual_build_queue SET status = 'done' WHERE id = :id")
                ->execute(['id' => (int) $job['id']]);
            $pdo->prepare("DELETE FROM mod_multilingual_build_queue
                WHERE target_type = :type AND target_key = :target AND locale = :locale
                  AND status = 'failed' AND id <> :id")->execute([
                'type' => $job['target_type'], 'target' => $job['target_key'],
                'locale' => $job['locale'], 'id' => (int) $job['id'],
            ]);
            if ($entryTransaction) $pdo->commit();

            // Defer GitHub notice writes until the worker has synchronized the
            // whole HTML batch once; this avoids one network sync per changed page.
            if ($job['target_type'] === 'entry' && $job['locale'] === 'fa') {
                $noticeSourceIds[] = (string) $job['target_key'];
            }
            $completed++;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            // A failed job may have changed publication state before the route
            // manifest could be refreshed. Remove it so requests use SQL fallback
            // until a later successful worker run publishes a fresh manifest.
            try {
                cms_multilingual_invalidate_route_type_map();
            } catch (Throwable $routeMapCleanupError) {
                error_log('Multilingual route map invalidation failed: ' . get_class($routeMapCleanupError));
            }
            error_log('Multilingual rebuild job failed: ' . $exception->getMessage());
            $pendingDuplicate->execute([
                'type' => $job['target_type'],
                'target' => $job['target_key'],
                'locale' => $job['locale'],
            ]);
            $hasPending = $pendingDuplicate->fetchColumn() !== false;
            $pdo->prepare(
                "UPDATE mod_multilingual_build_queue
                 SET status = :status, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND status = 'processing'"
            )->execute([
                'status' => ((int) $job['attempts'] + 1 >= 5 || $hasPending) ? 'failed' : 'pending',
                'id' => (int) $job['id'],
            ]);
            $failed++;
        }
    }

    if ($sourceArchiveDirty) {
        try {
            cms_multilingual_build_source_archive($pdo);
        } catch (Throwable $exception) {
            error_log('Persian source archive rebuild failed: ' . $exception->getMessage());
            cms_multilingual_queue_source_archive_retry($pdo);
            $failed++;
        }
    }

    if ($completed > 0) {
        try {
            cms_multilingual_build_sitemap($pdo);
        } catch (Throwable $exception) {
            error_log('Multilingual sitemap rebuild failed: ' . $exception->getMessage());
        }
    }
    try {
        cms_multilingual_finalize_locale_readiness($pdo);
    } catch (Throwable $exception) {
        error_log('Multilingual locale readiness finalization failed: ' . $exception->getMessage());
    }
    return [
        'processed' => $completed,
        'failed' => $failed,
        'remaining' => (int) $pdo->query("SELECT COUNT(*) FROM mod_multilingual_build_queue WHERE status = 'pending'")->fetchColumn(),
        'notice_source_ids' => array_values(array_unique($noticeSourceIds)),
    ];
}

/** Mark shared chrome as changed whenever the menu or public site settings are edited. */
function cms_multilingual_queue_source_chrome(PDO $pdo): void
{
    $statement = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'source-chrome', 'fa', 'language-list-changed', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $statement->execute();
}

/** Stable hash of every currently registered shared source string for one locale. */
function cms_multilingual_queue_locale_refresh(PDO $pdo, string $locale): int
{
    $enabled = $pdo->prepare('SELECT is_enabled FROM mod_multilingual_languages WHERE locale = :locale LIMIT 1');
    $enabled->execute(['locale' => $locale]);
    if ((int) $enabled->fetchColumn() !== 1) return 0;
    $statement = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'shared-chrome', :locale, 'shared-source-changed', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $statement->execute(['locale' => $locale]);
    $restorePublished = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'entry', source_content_id, locale, 'locale-reactivated', 'pending'
         FROM mod_multilingual_entries
         WHERE locale = :locale AND status = 'published'
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $restorePublished->execute(['locale' => $locale]);
    return $statement->rowCount() + $restorePublished->rowCount();
}

/** Rebuild only HTML shells affected by a locale URL-prefix change; never enqueue translations. */
function cms_multilingual_queue_locale_url_rebuild(PDO $pdo, string $locale): int
{
    $enabled = $pdo->prepare('SELECT is_enabled FROM mod_multilingual_languages WHERE locale = :locale LIMIT 1');
    $enabled->execute(['locale' => $locale]);
    if ((int) $enabled->fetchColumn() !== 1) return 0;
    $queue = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'entry', e.source_content_id, e.locale, 'locale-prefix-changed', 'pending'
         FROM mod_multilingual_entries e
         INNER JOIN mod_multilingual_languages l ON l.locale = e.locale AND l.is_enabled = 1
         WHERE e.locale = :locale AND e.status = 'published'
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $queue->execute(['locale' => $locale]);
    $count = $queue->rowCount();
    $sourceQueue = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'entry', public_id, 'fa', 'locale-prefix-changed', 'pending'
         FROM content_items WHERE status = 'published'
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $sourceQueue->execute();
    $count += $sourceQueue->rowCount();
    $siteQueue = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'shared-chrome', :locale, 'locale-prefix-changed', 'pending'),
                ('site', 'source-chrome', 'fa', 'locale-prefix-changed', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $siteQueue->execute(['locale' => $locale]);
    return $count + $siteQueue->rowCount();
}

function cms_multilingual_queue_shared_refresh(PDO $pdo): void
{
    $sourceArchive = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'source-chrome', 'fa', 'shared-source-changed', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $sourceArchive->execute();
    $locales = $pdo->query(
        'SELECT locale FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0'
    )->fetchAll(PDO::FETCH_COLUMN);
    $chromeQueue = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'shared-chrome', :locale, 'shared-source-changed', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    foreach ($locales as $locale) {
        $locale = (string) $locale;
        $chromeQueue->execute(['locale' => $locale]);
    }
}

/** Queue every source and translated blog archive after a category definition changes. */
function cms_multilingual_queue_archive_rebuilds(PDO $pdo, string $reason = 'category-structure-changed'): int
{
    if (preg_match('/\\A[a-z0-9-]{1,80}\\z/D', $reason) !== 1) {
        throw new InvalidArgumentException('درخواست بازسازی آرشیو معتبر نیست.');
    }
    $source = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'source-chrome', 'fa', :reason, 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $source->execute(['reason' => $reason]);
    $target = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'site', 'shared-chrome', locale, :reason, 'pending'
         FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $target->execute(['reason' => $reason]);
    return $source->rowCount() + $target->rowCount();
}

/** Queue source output, sibling locale shells and only stale translation jobs in bounded batches. */
function cms_multilingual_queue_source_changes(PDO $pdo, array $sourceIds, string $reason = 'source-changed'): int
{
    if (preg_match('/\\A[a-z0-9-]{1,80}\\z/D', $reason) !== 1) {
        throw new InvalidArgumentException('علت صف تغییر محتوای منبع معتبر نیست.');
    }
    $ids = [];
    foreach ($sourceIds as $sourceId) {
        if (is_string($sourceId) && cms_content_json_id_is_valid($sourceId)) $ids[$sourceId] = true;
    }
    $ids = array_keys($ids);
    if ($ids === []) return 0;
    if (count($ids) > 20000) throw new InvalidArgumentException('تعداد شناسه‌های صف از حد مجاز بیشتر است.');
    // Source publish/unpublish/slug changes become effective in SQL before the
    // asynchronous worker runs. Remove the old manifest now so requests use the
    // canonical SQL fallback during that short interval.
    cms_multilingual_invalidate_route_type_map();

    $archiveQueue = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'source-chrome', 'fa', :reason, 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $archiveQueue->execute(['reason' => $reason]);
    $affected = $archiveQueue->rowCount();

    foreach (array_chunk($ids, 500) as $chunk) {
        $params = [];
        $holders = [];
        foreach ($chunk as $index => $id) {
            $name = 'id' . $index;
            $holders[] = ':' . $name;
            $params[$name] = $id;
        }
        $in = implode(',', $holders);

        $sourceQueue = $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
             SELECT 'entry', c.public_id, 'fa', :reason, 'pending'
             FROM content_items c WHERE c.public_id IN ($in)
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
        );
        $sourceQueue->execute(['reason' => $reason] + $params);
        $affected += $sourceQueue->rowCount();

        $equivalentQueue = $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
             SELECT 'entry', e.source_content_id, e.locale, 'source-equivalent-changed', 'pending'
             FROM mod_multilingual_entries e
             INNER JOIN mod_multilingual_languages l ON l.locale = e.locale AND l.is_enabled = 1
             WHERE e.source_content_id IN ($in) AND e.status = 'published'
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
        );
        $equivalentQueue->execute($params);
        $affected += $equivalentQueue->rowCount();

        $markStale = $pdo->prepare(
            "UPDATE mod_multilingual_entries e
             INNER JOIN content_items c ON c.public_id = e.source_content_id
             SET e.equivalence_verified = 0, e.verified_by = NULL, e.verified_at = NULL
             WHERE c.public_id IN ($in) AND e.status = 'published'
               AND (c.status <> 'published' OR e.source_hash <> c.source_hash
                    OR COALESCE(e.source_meta_hash, '') <> SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, '')), 256))"
        );
        $markStale->execute($params);
        $affected += $markStale->rowCount();


    }
    return $affected;
}

function cms_multilingual_queue_source_change(PDO $pdo, string $sourceId, string $reason = 'source-changed'): void
{
    if (!cms_content_json_id_is_valid($sourceId)) return;
    cms_multilingual_queue_source_changes($pdo, [$sourceId], $reason);
}

/** Recover translation jobs abandoned by a terminated provider worker. */

/**
 * Build a private, non-public page or article draft from approved section memory.
 * The current published destination file is used only as a shell; its main
 * content is replaced in the private copy and never modified here.
 *
 * @return array{path:string,pending_section_ids:list<string>,preserved_section_ids:list<string>}
 */
/** Normalize a source-derived draft to its destination locale and attach the exact source revision marker. */
function cms_multilingual_extract_translation_excerpt(string $html): ?string
{
    if (preg_match('~<main\\b[^>]*\\bdata-translation-excerpt=(["\\x27])(.*?)\\1~is', $html, $match) !== 1) {
        return null;
    }
    $excerpt = html_entity_decode((string) $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $excerpt = trim($excerpt);
    if ($excerpt === '') return null;
    $characterCount = preg_match_all('/./us', $excerpt, $characters);
    if ($characterCount === false || $characterCount > 1000) {
        throw new DomainException('خلاصهٔ ترجمه‌شده نباید بیش از ۱۰۰۰ نویسه باشد.');
    }
    return $excerpt;
}

/** Replace the draft excerpt with the current Persian source text before translation. */
function cms_multilingual_set_translation_excerpt_source(
    string $targetHtml,
    string $sourceHtml,
    ?string $sourceExcerptOverride = null
): string {
    $sourceExcerpt = $sourceExcerptOverride === null
        ? cms_multilingual_extract_translation_excerpt($sourceHtml)
        : (trim($sourceExcerptOverride) !== '' ? trim($sourceExcerptOverride) : null);
    $mainCount = 0;
    $updated = preg_replace_callback(
        '~<main\\b[^>]*>~i',
        static function (array $match) use ($sourceExcerpt, &$mainCount): string {
            $mainCount++;
            $tag = (string) $match[0];
            if ($sourceExcerpt === null) {
                $tag = preg_replace('~\\s+data-translation-excerpt=(["\\x27]).*?\\1~is', '', $tag) ?? $tag;
                return $tag;
            }
            $encoded = htmlspecialchars($sourceExcerpt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if (preg_match('~\\bdata-translation-excerpt=(["\\x27]).*?\\1~is', $tag) === 1) {
                return preg_replace_callback(
                    '~(\\bdata-translation-excerpt=)(["\\x27]).*?\\2~is',
                    static fn (array $attributeMatch): string => $attributeMatch[1] . '"' . $encoded . '"',
                    $tag,
                    1
                ) ?? $tag;
            }
            return preg_replace('~<main\\b~i', '<main data-translation-excerpt="' . $encoded . '"', $tag, 1) ?? $tag;
        },
        $targetHtml
    );
    if (!is_string($updated) || $mainCount !== 1) {
        throw new DomainException('بخش main برای همگام‌سازی خلاصهٔ ترجمه پیدا نشد یا یکتا نیست.');
    }
    return $updated;
}

function cms_multilingual_prepare_translation_draft_html(string $html, string $locale, string $sourceFingerprint, string $translatedSlug): string
{
    if (!cms_multilingual_locale_is_valid_target($locale)
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $sourceFingerprint) !== 1
        || !cms_multilingual_slug_is_valid($translatedSlug)
        || $html === '' || strlen($html) > 33554432 || preg_match('//u', $html) !== 1
        || stripos($html, '<!doctype html') === false
        || stripos($html, '</html>') === false) {
        throw new InvalidArgumentException('HTML پایه پیش‌نویس ترجمه معتبر نیست.');
    }
    $direction = cms_multilingual_locale_direction($locale);
    $htmlCount = 0;
    $html = preg_replace_callback(
        '~<html\\b([^>]*)>~i',
        static function (array $match) use ($locale, $direction): string {
            $attributes = preg_replace(
                '/\\s+(?:lang|dir)\\s*=\\s*(?:"[^"]*"|\\\'[^\\\']*\\\'|[^\\s>]+)/i',
                '',
                (string) $match[1]
            );
            return '<html' . (is_string($attributes) ? $attributes : (string) $match[1])
                . ' lang="' . $locale . '" dir="' . $direction . '">';
        },
        $html,
        1,
        $htmlCount
    ) ?? '';
    if ($htmlCount !== 1 || $html === '') {
        throw new InvalidArgumentException('عنصر ریشه HTML برای تعیین زبان مقصد پیدا نشد.');
    }
    $html = preg_replace(
        '/<!--[ \\t]*akampack-source-fingerprint:[ \\t]*[a-f0-9]{64}[ \\t]*-->[ \\t]*\\r?\\n?/i',
        '',
        $html
    ) ?? $html;
    $html = preg_replace('/<!--[ \\t]*cms-translated-slug:[ \\t]*[^<>]*-->[ \\t]*\\r?\\n?/i', '', $html) ?? $html;
    $marker = '<!-- akampack-source-fingerprint: ' . $sourceFingerprint . ' -->';
    $slugMarker = '<!-- cms-translated-slug: ' . $translatedSlug . ' -->';
    $bom = str_starts_with($html, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
    if ($bom !== '') $html = substr($html, 3);
    $html = $bom . $marker . "\n" . $slugMarker . "\n" . $html;
    if ($html === '' || !str_contains($html, $marker) || !str_contains($html, $slugMarker)) {
        throw new RuntimeException('نشانگر نسخه مبدأ به HTML پیش‌نویس اضافه نشد.');
    }
    return $html;
}

function cms_multilingual_extract_translated_slug(string $html, string $locale = ''): ?string
{
    $matches = [];
    $count = preg_match_all(
        '~<!--[ \\t]*cms-translated-slug:[ \\t]*([^\\s<>]+)[ \\t]*-->~u',
        $html,
        $matches
    );
    if ($count === false) {
        throw new DomainException('نشانگر نامک ترجمه‌شده قابل خواندن نیست.');
    }
    if ($count === 0) return null;
    if ($count !== 1 || !is_string($matches[1][0] ?? null)) {
        throw new DomainException('HTML باید دقیقاً یک نشانگر نامک ترجمه‌شده داشته باشد.');
    }
    $slug = trim($matches[1][0]);
    if (!cms_multilingual_slug_is_valid($slug)) {
        throw new DomainException('نامک ترجمه‌شده با قواعد مسیر عمومی سازگار نیست.');
    }
    if ($locale !== '' && $locale !== 'fa' && !cms_multilingual_slug_is_valid_for_locale($slug, $locale)) {
        throw new DomainException('نامک ترجمه‌شده با خط نوشتاری زبان مقصد سازگار نیست.');
    }
    $baseLocale = $locale !== '' ? strtolower(explode('-', $locale)[0]) : '';
    if ($baseLocale !== '' && $baseLocale !== 'fa') {
        $nonAsciiDigits = preg_replace('/[0-9]/', '', $slug);
        if (is_string($nonAsciiDigits) && preg_match('/\\p{Nd}/u', $nonAsciiDigits) === 1) {
            throw new DomainException('نامک زبان مقصد باید برای همه اعداد از رقم لاتین 0 تا 9 استفاده کند.');
        }
    }
    return $slug;
}

function cms_multilingual_build_section_translation_draft(
    PDO $pdo,
    string $sourceContentId,
    string $locale,
    string $sourceHtml
): array {
    if (!cms_content_json_id_is_valid($sourceContentId) || !cms_multilingual_locale_is_valid_target($locale)
        || $pdo->inTransaction() === false || $sourceHtml === '') {
        throw new InvalidArgumentException('پارامترهای ساخت پیش‌نویس ترجمه معتبر نیستند.');
    }
    $entryQuery = $pdo->prepare(
        "SELECT content_type, slug, html_path FROM mod_multilingual_entries
         WHERE source_content_id = :source_id AND locale = :locale LIMIT 1"
    );
    $entryQuery->execute(['source_id' => $sourceContentId, 'locale' => $locale]);
    $entry = $entryQuery->fetch(PDO::FETCH_ASSOC);
    $contentType = is_array($entry) ? (string) ($entry['content_type'] ?? '') : '';
    if (!is_array($entry) || !in_array($contentType, ['page', 'article'], true)
        || !is_string($entry['slug'] ?? null)
        || preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $entry['slug']) !== 1) {
        throw new RuntimeException('رکورد برگه مقصد برای ساخت پیش‌نویس پیدا نشد یا معتبر نیست.');
    }

    $sourceMetaQuery = $pdo->prepare(
        "SELECT source_hash, title, slug, excerpt FROM content_items
         WHERE public_id = :source_id AND status = 'published' LIMIT 1"
    );
    $sourceMetaQuery->execute(['source_id' => $sourceContentId]);
    $sourceMeta = $sourceMetaQuery->fetch(PDO::FETCH_ASSOC);
    if (!is_array($sourceMeta)
        || preg_match('/\\A[a-f0-9]{64}\\z/D', (string) ($sourceMeta['source_hash'] ?? '')) !== 1
        || !cms_multilingual_slug_is_valid((string) ($sourceMeta['slug'] ?? ''))) {
        throw new RuntimeException('نسخه فعلی محتوای فارسی برای ساخت پیش‌نویس ترجمه معتبر نیست.');
    }
    $sourceExcerpt = is_string($sourceMeta['excerpt'] ?? null) ? (string) $sourceMeta['excerpt'] : '';
    $sourceHtml = cms_multilingual_set_translation_excerpt_source($sourceHtml, $sourceHtml, $sourceExcerpt);
    $sourceFingerprint = hash(
        'sha256',
        (string) $sourceMeta['source_hash'] . "\x1f" . (string) ($sourceMeta['title'] ?? '')
            . "\x1f" . (string) $sourceMeta['slug'] . "\x1f" . $sourceExcerpt
    );
    $hasStableSections = true;
    try {
        $sourceSections = cms_multilingual_extract_section_records($sourceHtml);
        $reconciled = cms_multilingual_section_memory_reconcile(
            $pdo,
            $sourceContentId,
            $locale,
            $sourceSections
        );
    } catch (DomainException $sectionIdentityError) {
        if (!str_contains($sectionIdentityError->getMessage(), 'شناسه پایدار')
            && !str_contains($sectionIdentityError->getMessage(), 'هیچ سکشن')) {
            throw $sectionIdentityError;
        }
        // Legacy pages without stable section IDs still receive a complete HTML
        // draft; they use full-document translation instead of section memory.
        $hasStableSections = false;
        $reconciled = ['pending_section_ids' => [], 'preserved_section_ids' => []];
    }

    $publicRoot = realpath(dirname(__DIR__, 2));
    if ($publicRoot === false) throw new RuntimeException('ریشه سایت برای پوسته پیش‌نویس در دسترس نیست.');
    $targetPath = (string) ($entry['html_path'] ?? '');
    $expectedTargetPath = cms_multilingual_content_html_path($locale, $contentType, (string) $entry['slug']);
    $legacyPagePath = 'published/' . $locale . '/page/' . (string) $entry['slug'] . '/index.html';
    if ($targetPath !== '' && $targetPath !== $expectedTargetPath
        && !($contentType === 'page' && $targetPath === $legacyPagePath)) {
        throw new RuntimeException('مسیر HTML مقصد برای ساخت پیش‌نویس با نامک ثبت‌شده مطابقت ندارد.');
    }
    $shellHtml = $sourceHtml;
    if ($targetPath !== '') {
        $targetFile = $publicRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $targetPath);
        if (is_link($targetFile) || (file_exists($targetFile) && !is_file($targetFile))) {
            throw new RuntimeException('فایل HTML مقصد برای ساخت پوسته پیش‌نویس معتبر نیست.');
        }
        if (is_file($targetFile)) {
            if (!cms_multilingual_path_within(realpath($targetFile) ?: '', $publicRoot)) {
                throw new RuntimeException('پوسته HTML مقصد از ریشه عمومی خارج شده است.');
            }
            $existingTargetHtml = file_get_contents($targetFile);
            if (!is_string($existingTargetHtml) || $existingTargetHtml === '') {
                throw new RuntimeException('خواندن پوسته HTML مقصد ناموفق بود.');
            }
            $shellHtml = $existingTargetHtml;
        }
    }

    $draftHtml = $hasStableSections
        ? cms_multilingual_replace_main_sections_for_draft(
            $shellHtml,
            $reconciled['sections'],
            $locale
        )
        : $sourceHtml;
    if ($hasStableSections) {
        $draftHtml = cms_multilingual_set_translation_excerpt_source($draftHtml, $sourceHtml);
    }
    $draftHtml = cms_multilingual_prepare_translation_draft_html($draftHtml, $locale, $sourceFingerprint, (string) $entry['slug']);
    if (!defined('CMS_PRIVATE_PATH') || !is_string(CMS_PRIVATE_PATH)
        || is_link(CMS_PRIVATE_PATH) || !is_dir(CMS_PRIVATE_PATH)) {
        throw new RuntimeException('فضای خصوصی برای پیش‌نویس ترجمه در دسترس یا امن نیست.');
    }
    $privateRoot = realpath(CMS_PRIVATE_PATH);
    if ($privateRoot === false) throw new RuntimeException('ریشه فضای خصوصی ترجمه در دسترس نیست.');
    $directory = cms_multilingual_ensure_directory(
        $privateRoot,
        ['modules', 'multilingual', 'translations', $locale, $contentType]
    );
    $filename = $sourceContentId . '.html';
    cms_multilingual_write_html($directory, $filename, $draftHtml);
    $relativePrivatePath = 'modules/multilingual/translations/' . $locale . '/' . $contentType . '/' . $filename;
    $update = $pdo->prepare(
        "UPDATE mod_multilingual_entries
         SET pending_body_html_path = :path,
             source_hash = :source_hash,
             source_meta_hash = :source_meta_hash
         WHERE source_content_id = :source_id AND locale = :locale"
    );
    $update->execute([
        'path' => $relativePrivatePath,
        'source_hash' => (string) $sourceMeta['source_hash'],
        'source_meta_hash' => hash('sha256', (string) ($sourceMeta['title'] ?? '') . "\x1f" . (string) $sourceMeta['slug'] . "\x1f" . $sourceExcerpt),
        'source_id' => $sourceContentId,
        'locale' => $locale,
    ]);
    if ($update->rowCount() !== 1) {
        $verify = $pdo->prepare(
            'SELECT pending_body_html_path FROM mod_multilingual_entries
             WHERE source_content_id = :source_id AND locale = :locale LIMIT 1'
        );
        $verify->execute(['source_id' => $sourceContentId, 'locale' => $locale]);
        if ($verify->fetchColumn() !== $relativePrivatePath) {
            throw new RuntimeException('ثبت مسیر پیش‌نویس خصوصی در رکورد ترجمه تأیید نشد.');
        }
    }

    return [
        'path' => $relativePrivatePath,
        'pending_section_ids' => $reconciled['pending_section_ids'],
        'preserved_section_ids' => $reconciled['preserved_section_ids'],
    ];
}

/** Validate an already stored shared translation against its exact current source and locale. */
function cms_multilingual_shared_translation_is_valid_for_source(string $source, string $translation, string $locale): bool
{
    if ($source === '' || trim($translation) === '') return false;
    try {
        cms_multilingual_assert_target_html_localized($translation, $locale);
    } catch (Throwable) {
        return false;
    }
    return !cms_multilingual_translation_is_source_copy($source, $translation, $locale)
        && cms_multilingual_translation_preserves_protected_tokens($source, $translation, $locale);
}

/** Save one shared header/footer/menu/UI string against the exact currently registered Persian source. */
function cms_multilingual_shared_translation_approve(
    PDO $pdo,
    string $locale,
    string $componentKey,
    string $source,
    string $translation
): void {
    if (!cms_multilingual_locale_is_valid_target($locale)
        || !cms_multilingual_shared_key_is_registered($componentKey)
        || $source === '' || $translation === ''
        || strlen($source) > 65535 || strlen($translation) > 65535
        || preg_match('//u', $source) !== 1 || preg_match('//u', $translation) !== 1) {
        throw new InvalidArgumentException('شناسه یا متن ترجمهٔ مشترک معتبر نیست.');
    }
    $currentSource = null;
    foreach (cms_multilingual_shared_sources($pdo) as $item) {
        if (($item['key'] ?? null) === $componentKey) {
            $currentSource = (string) ($item['source'] ?? '');
            break;
        }
    }
    if (!is_string($currentSource) || !hash_equals(hash('sha256', $currentSource), hash('sha256', $source))) {
        throw new DomainException('متن فارسی این مؤلفه تغییر کرده است؛ فهرست را تازه‌سازی و دوباره ترجمه کنید.');
    }
    $enabled = $pdo->prepare(
        'SELECT 1 FROM mod_multilingual_languages
         WHERE locale = :locale AND is_source = 0 AND is_enabled = 1 LIMIT 1'
    );
    $enabled->execute(['locale' => $locale]);
    if ($enabled->fetchColumn() === false) {
        throw new DomainException('زبان مقصد برای ترجمهٔ مؤلفهٔ مشترک فعال نیست.');
    }
    if (cms_multilingual_translation_is_source_copy($source, $translation, $locale)
        || !cms_multilingual_translation_preserves_protected_tokens($source, $translation, $locale)) {
        throw new DomainException('ترجمهٔ مشترک از نظر زبان یا توکن‌های محافظت‌شده معتبر نیست.');
    }
    $upsert = $pdo->prepare(
        "INSERT INTO mod_multilingual_shared
            (component_key, locale, source_hash, translation, status)
         VALUES (:component_key, :locale, :source_hash, :translation, 'approved')
         ON DUPLICATE KEY UPDATE source_hash = VALUES(source_hash),
             translation = VALUES(translation), status = 'approved',
             updated_at = CURRENT_TIMESTAMP"
    );
    $upsert->execute([
        'component_key' => $componentKey,
        'locale' => $locale,
        'source_hash' => hash('sha256', $source),
        'translation' => $translation,
    ]);
    cms_multilingual_queue_locale_refresh($pdo, $locale);
}

/** Atomically approve a validated shared-translation delivery for one locale. */
function cms_multilingual_shared_translation_approve_batch(PDO $pdo, string $locale, array $items): array
{
    if (!cms_multilingual_locale_is_valid_target($locale) || $pdo->inTransaction()
        || !array_is_list($items) || count($items) < 1 || count($items) > 2000) {
        throw new InvalidArgumentException('بسته ترجمه مشترک یا وضعیت تراکنش معتبر نیست.');
    }
    $enabled = $pdo->prepare(
        'SELECT 1 FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 LIMIT 1'
    );
    $enabled->execute(['locale' => $locale]);
    if ($enabled->fetchColumn() === false) {
        throw new DomainException('زبان مقصد برای دریافت ترجمه‌های مشترک فعال نیست.');
    }
    $sourcesByKey = [];
    foreach (cms_multilingual_shared_sources($pdo) as $sourceItem) {
        if (is_array($sourceItem) && is_string($sourceItem['key'] ?? null)
            && is_string($sourceItem['source'] ?? null)) {
            $sourcesByKey[(string) $sourceItem['key']] = (string) $sourceItem['source'];
        }
    }
    $existingQuery = $pdo->prepare(
        'SELECT component_key, source_hash, translation, status
         FROM mod_multilingual_shared WHERE locale = :locale'
    );
    $existingQuery->execute(['locale' => $locale]);
    $existingByKey = [];
    foreach ($existingQuery->fetchAll(PDO::FETCH_ASSOC) as $existing) {
        $existingByKey[(string) ($existing['component_key'] ?? '')] = $existing;
    }

    $validated = [];
    $seen = [];
    $unchanged = 0;
    foreach ($items as $item) {
        if (!is_array($item)
            || !is_string($item['component_key'] ?? null)
            || !is_string($item['source_hash'] ?? null)
            || !is_string($item['translation'] ?? null)) {
            throw new InvalidArgumentException('ساختار یکی از ترجمه‌های مشترک معتبر نیست.');
        }
        $key = trim($item['component_key']);
        $sourceHash = strtolower(trim($item['source_hash']));
        $translation = trim($item['translation']);
        if ($key === '' || strlen($key) > 190 || isset($seen[$key])
            || preg_match('/\A[a-f0-9]{64}\z/D', $sourceHash) !== 1
            || $translation === '' || strlen($translation) > 65535 || preg_match('//u', $translation) !== 1
            || !cms_multilingual_shared_key_is_registered($key)) {
            throw new InvalidArgumentException('کلید، اثرانگشت یا متن یکی از ترجمه‌های مشترک معتبر نیست.');
        }
        $source = $sourcesByKey[$key] ?? null;
        if (!is_string($source) || !hash_equals(hash('sha256', $source), $sourceHash)) {
            throw new DomainException('متن فارسی یکی از مؤلفه‌ها تغییر کرده است؛ بسته ترجمه تازه‌سازی شود.');
        }
        try {
            cms_multilingual_assert_target_html_localized($translation, $locale);
        } catch (Throwable $validationError) {
            throw new DomainException('ترجمهٔ مشترک از نظر زبان مقصد یا رقم‌های لاتین معتبر نیست.', 0, $validationError);
        }
        if (cms_multilingual_translation_is_source_copy($source, $translation, $locale)
            || !cms_multilingual_translation_preserves_protected_tokens($source, $translation, $locale)) {
            throw new DomainException('ترجمهٔ مشترک از نظر توکن‌های محافظت‌شده معتبر نیست.');
        }
        $seen[$key] = true;
        $existing = $existingByKey[$key] ?? null;
        if (is_array($existing)
            && ($existing['status'] ?? '') === 'approved'
            && is_string($existing['source_hash'] ?? null)
            && hash_equals($sourceHash, (string) $existing['source_hash'])
            && is_string($existing['translation'] ?? null)) {
            if (hash_equals($translation, (string) $existing['translation'])) {
                $unchanged++;
                continue;
            }
            if (cms_multilingual_shared_translation_is_valid_for_source(
                $source,
                (string) $existing['translation'],
                $locale
            )) {
                throw new DomainException('ترجمهٔ تأییدشدهٔ این مؤلفه بدون تغییر منبع قابل جایگزینی نیست.');
            }
            // A previously approved but invalid translation must remain repairable.
        }
        $validated[] = [$key, $source, $translation];
    }

    if ($validated === []) {
        return ['imported' => 0, 'unchanged' => $unchanged];
    }
    $pdo->beginTransaction();
    try {
        $upsert = $pdo->prepare(
            "INSERT INTO mod_multilingual_shared
                (component_key, locale, source_hash, translation, status)
             VALUES (:component_key, :locale, :source_hash, :translation, 'approved')
             ON DUPLICATE KEY UPDATE source_hash = VALUES(source_hash),
                 translation = VALUES(translation), status = 'approved',
                 updated_at = CURRENT_TIMESTAMP"
        );
        foreach ($validated as [$key, $source, $translation]) {
            $upsert->execute([
                'component_key' => $key,
                'locale' => $locale,
                'source_hash' => hash('sha256', $source),
                'translation' => $translation,
            ]);
        }
        cms_multilingual_queue_locale_refresh($pdo, $locale);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    return ['imported' => count($validated), 'unchanged' => $unchanged];
}

/** Return the exact GitHub path used for a locale's shared-translation delivery. */
function cms_multilingual_shared_translation_delivery_path(string $locale): string
{
    if (!cms_multilingual_locale_is_valid_target($locale)
        || !defined('CMS_SITE_ID') || !is_string(CMS_SITE_ID)
        || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', CMS_SITE_ID) !== 1) {
        throw new InvalidArgumentException('مسیر تحویل ترجمه مشترک برای این زبان معتبر نیست.');
    }
    return 'sites/' . CMS_SITE_ID . '/translation-notices/shared-translations/multilingual-' . $locale . '.json';
}

/** Build the shared-string section used by both the aggregate order and the ChatGPT prompt. */
function cms_multilingual_shared_translation_notice_block(string $locale, array $reviews): string
{
    if ($reviews === []) return '';
    if (count($reviews) > 2000) {
        throw new LengthException('تعداد اجزای مشترک معوق از سقف یک بسته تحویل بیشتر است.');
    }
    $deliveryPath = cms_multilingual_shared_translation_delivery_path($locale);
    $lines = [
        '## اجزای مشترک سربرگ، منو، پابرگ و متن‌های عمومی',
        'این موارد در SQL ذخیره می‌شوند؛ فایل‌های published/' . $locale . '/_shared/header.html و footer.html را مستقیم ویرایش نکن.',
        'فایل تحویل JSON را فقط در این مسیر بساز یا به‌روزرسانی کن: ' . $deliveryPath,
        'فایل باید UTF-8 بدون BOM و JSON معتبر بدون Markdown باشد. CMS پس از اعتبارسنجی و ثبت موفق، فایل تحویل را حذف می‌کند.',
        'همه موارد فهرست‌شده را در یک بسته کامل قرار بده و component_key و source_hash را دقیقاً حفظ کن.',
        'متن منو، سربرگ، دکمه‌ها و برچسب‌های کوتاه باید موجز و نزدیک به طول متن مبدأ باشند تا عرض، شکست خط و چیدمان اجزای رابط تغییر نکند.',
    ];
    $payload = [];
    $seen = [];
    foreach ($reviews as $review) {
        if (!is_array($review)
            || !is_string($review['component_key'] ?? null)
            || !is_string($review['source_hash'] ?? null)
            || !is_string($review['source'] ?? null)) {
            throw new InvalidArgumentException('یکی از موارد دستورکار اجزای مشترک معتبر نیست.');
        }
        $key = (string) $review['component_key'];
        $sourceHash = (string) $review['source_hash'];
        if ($key === '' || isset($seen[$key])
            || preg_match('/\A[a-f0-9]{64}\z/D', $sourceHash) !== 1) {
            throw new InvalidArgumentException('کلید یا اثرانگشت یکی از اجزای مشترک معتبر نیست.');
        }
        $seen[$key] = true;
        $lines[] = '- component_key: ' . $key
            . ' | source_hash: ' . $sourceHash
            . ' | متن فارسی: ' . json_encode((string) $review['source'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $payload[] = [
            'component_key' => $key,
            'source_hash' => $sourceHash,
            'translation' => '<متن ترجمه‌شده>',
        ];
    }
    $lines[] = 'محتوای فایل JSON تحویل دقیقاً با این ساختار باشد و متن ترجمه‌شده جایگزین placeholder شود:';
    $lines[] = json_encode(
        ['locale' => $locale, 'translations' => $payload],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );
    return implode("\n", $lines);
}

/** Refresh or remove an existing aggregate order after a delivery changes its open items. */
function cms_multilingual_refresh_sent_aggregate_order(PDO $pdo, string $locale): array
{
    if (!cms_multilingual_locale_is_valid_target($locale)) {
        throw new InvalidArgumentException('زبان سفارش تجمیعی برای بررسی سابقه معتبر نیست.');
    }

    // A sent aggregate is an immutable historical instruction. Delivery receipt
    // may close local notice rows, but must never rewrite or delete the GitHub order.
    return ['status' => 'immutable', 'locale' => $locale];
}

/** Receive one GitHub JSON delivery per enabled locale and consume it only after validation. */
function cms_multilingual_receive_shared_translation_deliveries(PDO $pdo, int $limit = 100): array
{
    if ($limit < 1 || $limit > 500 || $pdo->inTransaction()
        || !defined('CMS_SITE_ID') || !is_string(CMS_SITE_ID)
        || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', CMS_SITE_ID) !== 1) {
        throw new InvalidArgumentException('پارامترهای دریافت ترجمه مشترک معتبر نیستند.');
    }
    require_once dirname(__DIR__, 2) . '/app/github.php';
    $summary = [
        'checked' => 0, 'imported' => 0, 'unchanged' => 0, 'deleted' => 0,
        'orders_updated' => 0, 'orders_deleted' => 0, 'orders_unchanged' => 0, 'failed' => [],
    ];
    $locales = $pdo->query(
        'SELECT locale FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale'
    )->fetchAll(PDO::FETCH_COLUMN);
    $processed = 0;
    foreach ($locales as $localeValue) {
        if ($processed >= $limit) break;
        $locale = (string) $localeValue;
        if (!cms_multilingual_locale_is_valid_target($locale)) continue;
        $remotePath = cms_multilingual_shared_translation_delivery_path($locale);
        try {
            try {
                $remote = cms_github_workspace_request('GET', $remotePath);
            } catch (CmsGitHubNotFoundException) {
                // No delivery file is the normal idle state for an enabled locale.
                continue;
            }
            if ($remote === []) continue;
            $summary['checked']++;
            $processed++;
            $sha = is_string($remote['sha'] ?? null) ? (string) $remote['sha'] : '';
            $encoded = is_string($remote['content'] ?? null) ? (string) $remote['content'] : '';
            if (($remote['type'] ?? '') !== 'file' || ($remote['path'] ?? '') !== $remotePath
                || preg_match('/\A[a-f0-9]{40}\z/iD', $sha) !== 1
                || ($remote['encoding'] ?? '') !== 'base64' || $encoded === '') {
                throw new RuntimeException('ساختار فایل تحویل ترجمه مشترک در GitHub معتبر نیست.');
            }
            if (strlen($encoded) > 1_398_104 || (isset($remote['size']) && (int) $remote['size'] > 1_048_576)) {
                throw new RuntimeException('اندازه فایل تحویل ترجمه مشترک از حد مجاز بیشتر است.');
            }
            $raw = base64_decode($encoded, true);
            if (!is_string($raw) || $raw === '' || strlen($raw) > 1_048_576 || preg_match('//u', $raw) !== 1
                || (isset($remote['size']) && (int) $remote['size'] !== strlen($raw))) {
                throw new RuntimeException('محتوای فایل تحویل ترجمه مشترک معتبر یا در محدوده اندازه مجاز نیست.');
            }
            try {
                $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new RuntimeException('JSON فایل تحویل ترجمه مشترک قابل خواندن نیست.');
            }
            if (!is_array($payload) || array_is_list($payload)
                || !is_string($payload['locale'] ?? null)
                || !hash_equals($locale, (string) $payload['locale'])
                || !is_array($payload['translations'] ?? null)
                || !array_is_list($payload['translations'])) {
                throw new RuntimeException('زبان یا ساختار فایل تحویل ترجمه مشترک با مسیر آن مطابقت ندارد.');
            }
            $currentReviews = cms_multilingual_shared_translation_review($pdo, $locale);
            if ($currentReviews !== []) {
                $expectedKeys = [];
                foreach ($currentReviews as $currentReview) {
                    if (is_array($currentReview) && is_string($currentReview['component_key'] ?? null)) {
                        $expectedKeys[] = (string) $currentReview['component_key'];
                    }
                }
                $deliveredKeys = [];
                foreach ($payload['translations'] as $deliveryItem) {
                    if (!is_array($deliveryItem) || !is_string($deliveryItem['component_key'] ?? null)) {
                        throw new RuntimeException('بسته تحویل باید برای همه موارد مشترک معوق، کلید معتبر داشته باشد.');
                    }
                    $deliveredKeys[] = trim((string) $deliveryItem['component_key']);
                }
                sort($expectedKeys, SORT_STRING);
                sort($deliveredKeys, SORT_STRING);
                if ($expectedKeys !== $deliveredKeys) {
                    throw new RuntimeException('بسته تحویل همه موارد مشترک معوق این زبان را دقیقاً پوشش نمی‌دهد؛ هیچ ترجمه‌ای ثبت نشد.');
                }
            }
            $approved = cms_multilingual_shared_translation_approve_batch($pdo, $locale, $payload['translations']);
            if ($currentReviews === []
                && ((int) ($approved['imported'] ?? 0) !== 0
                    || (int) ($approved['unchanged'] ?? 0) !== count($payload['translations']))) {
                throw new RuntimeException('بسته تحویل تکراری با ترجمه‌های تأییدشده فعلی مطابقت ندارد.');
            }
            $summary['imported'] += (int) ($approved['imported'] ?? 0);
            $summary['unchanged'] += (int) ($approved['unchanged'] ?? 0);
            cms_github_workspace_request('DELETE', $remotePath, [
                'message' => 'Consume validated shared translation delivery ' . $locale,
                'sha' => $sha,
            ]);
            try {
                $remainingDelivery = cms_github_workspace_request('GET', $remotePath);
            } catch (CmsGitHubNotFoundException) {
                $remainingDelivery = [];
            }
            if ($remainingDelivery !== []) {
                throw new RuntimeException('حذف فایل تحویل ترجمه مشترک پس از ثبت موفق تأیید نشد.');
            }
            $summary['deleted']++;
        } catch (Throwable $exception) {
            $summary['failed'][] = ['locale' => $locale, 'path' => $remotePath];
            error_log('Shared translation delivery receive failed for ' . $locale . ': ' . get_class($exception) . ' / ' . $exception->getMessage());
        }
    }
    foreach ($locales as $localeValue) {
        $locale = (string) $localeValue;
        if (!cms_multilingual_locale_is_valid_target($locale)) continue;
        try {
            $aggregateRefresh = cms_multilingual_refresh_sent_aggregate_order($pdo, $locale);
            if (($aggregateRefresh['status'] ?? '') === 'updated') $summary['orders_updated']++;
            elseif (($aggregateRefresh['status'] ?? '') === 'deleted') $summary['orders_deleted']++;
            elseif (($aggregateRefresh['status'] ?? '') === 'unchanged') $summary['orders_unchanged']++;
        } catch (Throwable $aggregateRefreshError) {
            $summary['failed'][] = ['locale' => $locale, 'stage' => 'aggregate-refresh'];
            error_log('Shared delivery aggregate refresh failed for ' . $locale . ': ' . get_class($aggregateRefreshError) . ' / ' . $aggregateRefreshError->getMessage());
        }
    }
    return $summary;
}
