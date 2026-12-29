<?php
declare(strict_types=1);

/**
 * Publish one small plain-text GitHub notice per target locale. This is deliberately
 * outside order-chatgpt: no JSON order, delivery, status or private outbox is created.
 * Repeated source changes update the same notice file until the translation is handled.
 */
function cms_multilingual_publish_translation_notices(PDO $pdo, string $contentId, ?array $targetLocales = null): array
{
    if (!defined('CMS_SITE_ID') || !is_string(CMS_SITE_ID)
        || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', CMS_SITE_ID) !== 1
        || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $contentId) !== 1) {
        throw new InvalidArgumentException('هویت سایت یا محتوای اعلان ترجمه معتبر نیست.');
    }
    $sourceQuery = $pdo->prepare(
        "SELECT public_id, content_type, title, slug, source_hash
         FROM content_items WHERE public_id = :id AND status = 'published' LIMIT 1"
    );
    $sourceQuery->execute(['id' => $contentId]);
    $source = $sourceQuery->fetch(PDO::FETCH_ASSOC);
    if (!is_array($source) || !in_array($source['content_type'] ?? '', ['page', 'article'], true)) {
        return ['status' => 'not-published', 'published' => [], 'unchanged' => []];
    }
    $sourceHash = (string) ($source['source_hash'] ?? '');
    if (preg_match('/\A[a-f0-9]{64}\z/D', $sourceHash) !== 1) {
        throw new RuntimeException('اثر انگشت محتوای فارسی برای اعلان ترجمه معتبر نیست.');
    }
    // Include title and slug so metadata-only content changes refresh the notice;
    // SEO fields are deliberately excluded from this translation fingerprint.
    $sourceFingerprint = hash(
        'sha256',
        $sourceHash . "\x1f" . (string) ($source['title'] ?? '') . "\x1f" . (string) ($source['slug'] ?? '')
    );
    $locales = $targetLocales;
    if ($locales === null) {
        $locales = $pdo->query(
            'SELECT locale FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale'
        )->fetchAll(PDO::FETCH_COLUMN);
    }
    if (!is_array($locales)) throw new RuntimeException('فهرست زبان‌های مقصد معتبر نیست.');

    $type = (string) $source['content_type'];
    $sourceSlug = (string) $source['slug'];
    if (preg_match('/\A[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\z/uD', $sourceSlug) !== 1) {
        throw new RuntimeException('نامک محتوای منتشرشده برای اعلان ترجمه معتبر نیست.');
    }

    $findEntry = $pdo->prepare(
        'SELECT slug, html_path, status FROM mod_multilingual_entries
         WHERE source_content_id = :source_id AND locale = :locale LIMIT 1'
    );
    $checkSlug = $pdo->prepare(
        'SELECT source_content_id FROM mod_multilingual_entries
         WHERE locale = :locale AND slug = :slug AND source_content_id <> :source_id LIMIT 1'
    );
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
    $targets = [];
    foreach (array_values(array_unique($locales)) as $locale) {
        if (!is_string($locale)
            || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1
            || $locale === 'fa-IR') {
            throw new InvalidArgumentException('زبان مقصد اعلان ترجمه معتبر نیست.');
        }
        $findEntry->execute(['source_id' => $contentId, 'locale' => $locale]);
        $entry = $findEntry->fetch(PDO::FETCH_ASSOC);
        $targetSlug = is_array($entry) && is_string($entry['slug'] ?? null)
            && preg_match('/\A[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\z/uD', $entry['slug']) === 1
            ? (string) $entry['slug'] : $sourceSlug;
        $targetPath = 'published/' . $locale . '/' . $type . '/' . $targetSlug . '/index.html';
        $entryPathValid = false;
        $entryPathSlug = '';
        if (is_array($entry) && is_string($entry['html_path'] ?? null)) {
            $entryPathValid = preg_match(
                '/\Apublished\/' . preg_quote($locale, '/') . '\/' . preg_quote($type, '/') . '\/([\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*)\/index\.html\z/uD',
                $entry['html_path'],
                $entryPathMatch
            ) === 1;
            if ($entryPathValid) $entryPathSlug = (string) ($entryPathMatch[1] ?? '');
            if (($entry['status'] ?? '') === 'published'
                && (!$entryPathValid || !hash_equals($targetSlug, $entryPathSlug))) {
                throw new RuntimeException('مسیر HTML ترجمه منتشرشده با نامک ثبت‌شده آن یکسان نیست: ' . $locale);
            }
            if ($entryPathValid && hash_equals($targetSlug, $entryPathSlug)) {
                $targetPath = (string) $entry['html_path'];
            }
        }
        $checkSlug->execute(['locale' => $locale, 'slug' => $targetSlug, 'source_id' => $contentId]);
        $slugOwner = $checkSlug->fetchColumn();
        if (is_string($slugOwner) && $slugOwner !== '') {
            throw new RuntimeException('نامک زبان مقصد برای محتوای دیگری رزرو شده است؛ اعلان ترجمه بدون بازنویسی صفحه دیگر متوقف شد: ' . $locale . '/' . $targetSlug);
        }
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
        $targets[] = ['locale' => $locale, 'path' => $targetPath];
    }

    $sourcePath = 'published/fa-IR/' . $type . '/' . $sourceSlug . '/index.html';
    // Publish the current canonical Persian HTML before creating any notice.
    if (!cms_multilingual_build_source_entry($pdo, $contentId)) {
        throw new RuntimeException('ساخت HTML فارسی پیش از اعلان ترجمه تأیید نشد.');
    }
    $syncResult = cms_multilingual_sync_published_html_to_github($pdo, 500);
    $availableSourcePaths = array_merge(
        is_array($syncResult['synced'] ?? null) ? $syncResult['synced'] : [],
        is_array($syncResult['unchanged'] ?? null) ? $syncResult['unchanged'] : []
    );
    if (!in_array($sourcePath, $availableSourcePaths, true)) {
        throw new RuntimeException('ثبت HTML فارسی در GitHub پیش از اعلان ترجمه تأیید نشد.');
    }

    $published = [];
    $unchanged = [];
    foreach ($targets as $target) {
        $locale = $target['locale'];
        $targetPath = $target['path'];
        $body = "محتوای منتشرشده یا تغییرکرده و نیازمند بررسی ترجمه\n"
            . 'عنوان: ' . trim((string) $source['title']) . "\n"
            . 'زبان مقصد: ' . $locale . "\n"
            . 'مبدأ: ' . $sourcePath . "\n"
            . 'مقصد: ' . $targetPath . "\n"
            . 'اثر انگشت نسخه محتوای فارسی (بدون وابستگی به سئو): ' . $sourceFingerprint . "\n"
            . 'نشانگر لازم در HTML مقصد: <!-- akampack-source-fingerprint: ' . $sourceFingerprint . " -->\n"
            . "اقدام: HTML فارسی را با HTML مقصد مقایسه کن؛ فقط بخش‌های تغییرکرده را ترجمه و مستقیماً در فایل HTML مقصد اعمال کن. ساختار HTML، کلاس‌ها، پیوندها و ویژگی‌های دسترس‌پذیری را حفظ کن. نشانگر بالا را دقیقاً در ابتدای HTML مقصد نگه دار/به‌روز کن تا CMS نسخه ترجمه را تشخیص دهد. فایل اعلان را حذف نکن؛ Worker پس از دریافت HTML و تأیید نشانگر نسخه، آن را خودکار می‌بندد.\n";
        $noticePath = 'sites/' . CMS_SITE_ID . '/translation-notices/' . $locale . '/' . $contentId . '.txt';
        $existing = cms_github_workspace_request('GET', $noticePath);
        $existingContent = is_string($existing['content'] ?? null)
            ? base64_decode((string) $existing['content'], true) : false;
        if (is_string($existingContent) && hash_equals($body, $existingContent)) {
            $unchanged[] = $locale;
            continue;
        }
        $payload = [
            'message' => 'Update plain-text translation notice for ' . $locale . ' ' . $contentId,
            'content' => base64_encode($body),
            'branch' => 'main',
        ];
        if (is_string($existing['sha'] ?? null)
            && preg_match('/\A[a-f0-9]{40}\z/iD', $existing['sha']) === 1) {
            $payload['sha'] = $existing['sha'];
        }
        $written = cms_github_workspace_request('PUT', $noticePath, $payload);
        if (($written['content']['path'] ?? null) !== $noticePath
            || !is_string($written['content']['sha'] ?? null)
            || preg_match('/\A[a-f0-9]{40}\z/iD', $written['content']['sha']) !== 1) {
            throw new RuntimeException('ثبت اعلان متنی ترجمه در GitHub تأیید نشد: ' . $locale);
        }
        $published[] = $locale;
    }
    return ['status' => 'published', 'published' => $published, 'unchanged' => $unchanged];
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
            source_hash CHAR(64) NOT NULL,
            html_path VARCHAR(255) NOT NULL,
            html_hash CHAR(64) NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (output_key),
            KEY mod_multilingual_source_outputs_content_index (source_content_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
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
function cms_multilingual_sync_published_html_to_github(PDO $pdo, int $limit = 100): array
{
    if ($limit < 1 || $limit > 500) throw new InvalidArgumentException('محدوده همگام‌سازی HTML معتبر نیست.');
    cms_multilingual_ensure_github_artifacts_table($pdo);
    require_once dirname(__DIR__, 2) . '/app/github.php';
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');

    $rows = $pdo->query(
        "SELECT html_path, html_hash, 1 AS is_source, 0 AS is_pending,
                NULL AS source_content_id, NULL AS current_source_hash,
                NULL AS translated_source_hash, NULL AS source_title, NULL AS source_slug
         FROM mod_multilingual_source_outputs
         WHERE html_path LIKE 'published/%/page/%/index.html'
            OR html_path LIKE 'published/%/article/%/index.html'
         UNION ALL
         SELECT entry.html_path, COALESCE(entry.html_hash, REPEAT('0', 64)) AS html_hash,
                0 AS is_source, IF(entry.status = 'draft', 1, 0) AS is_pending,
                entry.source_content_id, source.source_hash AS current_source_hash,
                entry.source_hash AS translated_source_hash,
                source.title AS source_title, source.slug AS source_slug
         FROM mod_multilingual_entries entry
         INNER JOIN content_items source ON source.public_id = entry.source_content_id
             AND source.status = 'published'
         WHERE entry.status IN ('draft', 'published') AND entry.html_path IS NOT NULL
           AND (entry.html_path LIKE 'published/%/page/%/index.html'
             OR entry.html_path LIKE 'published/%/article/%/index.html')
         ORDER BY is_source DESC, html_path"
    )->fetchAll(PDO::FETCH_ASSOC);
    $active = [];
    foreach ($rows as $row) {
        $path = (string) ($row['html_path'] ?? '');
        if (preg_match('/\Apublished\/([a-z]{2,3}(?:-[A-Za-z0-9]+)*)\/(page|article)\/([\p{L}\p{M}\p{N}\x{200C}-]{1,190})\/index\.html\z/uD', $path, $matches) !== 1) {
            continue;
        }
        $hash = (string) ($row['html_hash'] ?? '');
        if (preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1) continue;
        $isSource = (int) ($row['is_source'] ?? 0) === 1;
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
                $currentSourceHash . "\x1f" . (string) ($row['source_title'] ?? '') . "\x1f" . (string) ($row['source_slug'] ?? '')
            );
        }
        $active[$path] = [
            'hash' => $hash,
            'is_source' => $isSource,
            'is_pending' => (int) ($row['is_pending'] ?? 0) === 1,
            'source_content_id' => $sourceContentId,
            'current_source_hash' => $currentSourceHash,
            'translated_source_hash' => (string) ($row['translated_source_hash'] ?? ''),
            'source_fingerprint' => $sourceFingerprint,
            'locale' => $matches[1],
            'type' => $matches[2],
            'slug' => $matches[3],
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
         SET html_hash = :hash,
             source_hash = IF(:current_source = 1, :source_hash, source_hash),
             status = IF(:current_status = 1, 'published', status),
             title = CASE WHEN :title <> '' THEN :title ELSE title END,
             published_at = IF(:current_published = 1, COALESCE(published_at, CURRENT_TIMESTAMP), published_at)
         WHERE html_path = :path AND status IN ('draft', 'published')"
    );
    $synced = [];
    $pulled = [];
    $unchanged = [];
    foreach ($active as $relativePath => $artifact) {
        $expectedHash = $artifact['hash'];
        $isSource = $artifact['is_source'];
        $lookup->execute(['path' => $relativePath]);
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
            $existing = cms_github_workspace_request('GET', $relativePath);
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
                cms_multilingual_assert_target_html_localized($remoteHtml, $artifact['locale']);
                $remoteHash = hash('sha256', $remoteHtml);
                $sourceMarker = '<!-- akampack-source-fingerprint: ' . $artifact['source_fingerprint'] . ' -->';
                $translationMatchesCurrentSource = $artifact['source_fingerprint'] !== ''
                    && str_contains($remoteHtml, $sourceMarker);
                if (!$translationMatchesCurrentSource) {
                    // GitHub may contain an older translation revision. Keep it as-is
                    // and leave the notice open until the assistant updates the marker.
                    $unchanged[] = $relativePath;
                    continue;
                }
                $localHash = is_file($file) ? (string) @hash_file('sha256', $file) : '';
                $storedSha = is_array($stored) ? (string) ($stored['github_sha'] ?? '') : '';
                $storedHash = is_array($stored) ? (string) ($stored['html_hash'] ?? '') : '';
                $sourceRevisionNeedsPromotion = $translationMatchesCurrentSource
                    && !hash_equals((string) $artifact['current_source_hash'], (string) $artifact['translated_source_hash']);
                if (!is_file($file) || !hash_equals($remoteHash, $localHash)
                    || !hash_equals($remoteSha, $storedSha) || !hash_equals($remoteHash, $storedHash)
                    || $sourceRevisionNeedsPromotion || !empty($artifact['is_pending'])) {
                    $directory = cms_multilingual_ensure_directory(
                        $root,
                        ['published', $artifact['locale'], $artifact['type'], $artifact['slug']]
                    );
                    cms_multilingual_write_html($directory, 'index.html', $remoteHtml);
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
                    $updateTargetHash->execute([
                        'hash' => $remoteHash,
                        'source_hash' => $artifact['current_source_hash'],
                        'current_source' => $isCurrent,
                        'current_status' => $isCurrent,
                        'current_published' => $isCurrent,
                        'title' => $translatedTitle,
                        'path' => $relativePath,
                    ]);
                    $upsert->execute(['path' => $relativePath, 'hash' => $remoteHash, 'sha' => $remoteSha]);
                    $pulled[] = $relativePath;
                } else {
                    $unchanged[] = $relativePath;
                }
                // Close only the notice for this exact source revision. If a newer
                // source edit created a replacement notice, its fingerprint differs.
                if (defined('CMS_SITE_ID') && is_string(CMS_SITE_ID)
                    && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', CMS_SITE_ID) === 1
                    && preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', (string) $artifact['source_content_id']) === 1) {
                    $noticePath = 'sites/' . CMS_SITE_ID . '/translation-notices/' . $artifact['locale'] . '/' . $artifact['source_content_id'] . '.txt';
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
                            'branch' => 'main',
                        ]);
                    }
                }
                continue;
            }
            if (is_array($stored)
                && preg_match('/\A[a-f0-9]{40}\z/iD', (string) ($stored['github_sha'] ?? '')) === 1) {
                // A missing remote target is not recreated from an old local translation cache.
                $unchanged[] = $relativePath;
                continue;
            }
        }

        if (!$isSource && !empty($artifact['is_pending'])) {
            // A draft target is only a path reservation. Never upload an old local
            // cache or source-language fallback into the destination locale.
            $unchanged[] = $relativePath;
            continue;
        }

        if ($isSource && is_array($stored)
            && hash_equals((string) $stored['html_hash'], $expectedHash)
            && preg_match('/\A[a-f0-9]{40}\z/iD', (string) $stored['github_sha']) === 1
            && is_file($file) && !is_link($file)
            && hash_equals($expectedHash, (string) @hash_file('sha256', $file))) {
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
        $existing = cms_github_workspace_request('GET', $relativePath);
        $payload = [
            'message' => 'Sync generated public HTML ' . $relativePath,
            'content' => base64_encode($html),
            'branch' => 'main',
        ];
        if (is_string($existing['sha'] ?? null)
            && preg_match('/\A[a-f0-9]{40}\z/iD', $existing['sha']) === 1) {
            $payload['sha'] = $existing['sha'];
        }
        $written = cms_github_workspace_request('PUT', $relativePath, $payload);
        $githubSha = $written['content']['sha'] ?? null;
        if (($written['content']['path'] ?? null) !== $relativePath
            || !is_string($githubSha) || preg_match('/\A[a-f0-9]{40}\z/iD', $githubSha) !== 1) {
            throw new RuntimeException('ثبت فایل HTML عمومی در GitHub تأیید نشد: ' . $relativePath);
        }
        $upsert->execute(['path' => $relativePath, 'hash' => $expectedHash, 'sha' => $githubSha]);
        $synced[] = $relativePath;
    }

    $trackedRows = $pdo->query('SELECT html_path FROM mod_multilingual_github_artifacts ORDER BY html_path')
        ->fetchAll(PDO::FETCH_COLUMN);
    $deleted = [];
    foreach ($trackedRows as $trackedPath) {
        $trackedPath = (string) $trackedPath;
        if (isset($active[$trackedPath])) continue;
        if (count($deleted) >= $limit) break;
        $existing = cms_github_workspace_request('GET', $trackedPath);
        if (is_string($existing['sha'] ?? null)
            && preg_match('/\A[a-f0-9]{40}\z/iD', $existing['sha']) === 1) {
            cms_github_workspace_request('DELETE', $trackedPath, [
                'message' => 'Remove unpublished public HTML ' . $trackedPath,
                'sha' => $existing['sha'],
                'branch' => 'main',
            ]);
        }
        $pdo->prepare('DELETE FROM mod_multilingual_github_artifacts WHERE html_path = :path')
            ->execute(['path' => $trackedPath]);
        $deleted[] = $trackedPath;
    }
    return ['synced' => $synced, 'pulled' => $pulled, 'unchanged' => $unchanged, 'deleted' => $deleted];
}

function cms_multilingual_ensure_segment_memory_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS mod_multilingual_segment_memory (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_content_id CHAR(26) NOT NULL,
            locale VARCHAR(35) NOT NULL,
            segment_id VARCHAR(64) NOT NULL,
            path VARCHAR(1024) NOT NULL,
            field_name VARCHAR(80) NOT NULL,
            source_hash CHAR(64) NOT NULL,
            source_text MEDIUMTEXT NOT NULL,
            translation MEDIUMTEXT NOT NULL,
            status ENUM('approved','stale') NOT NULL DEFAULT 'approved',
            source_revision INT UNSIGNED NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY mod_multilingual_segment_memory_identity (source_content_id, locale, segment_id),
            KEY mod_multilingual_segment_memory_lookup (source_content_id, locale, status),
            KEY mod_multilingual_segment_memory_hash (locale, source_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/**
 * Existing installations do not gain indexes when CREATE TABLE IF NOT EXISTS
 * runs after a module update. Ensure the composite lookup index used by package
 * export exists before reading translation memory for a source/locale pair.
 */
function cms_multilingual_ensure_segment_memory_lookup_index(PDO $pdo): void
{
    static $checkedConnections = [];
    $connectionKey = (string) spl_object_id($pdo);
    if (isset($checkedConnections[$connectionKey])) return;

    $indexExists = $pdo->prepare(
        "SELECT 1 FROM information_schema.statistics
         WHERE table_schema = DATABASE()
           AND table_name = 'mod_multilingual_segment_memory'
           AND index_name = 'mod_multilingual_segment_memory_lookup'
         LIMIT 1"
    );
    $indexExists->execute();
    if ($indexExists->fetchColumn() === false) {
        try {
            $pdo->exec(
                'ALTER TABLE mod_multilingual_segment_memory
                 ADD INDEX mod_multilingual_segment_memory_lookup (source_content_id, locale, status)'
            );
        } catch (PDOException $exception) {
            // Another request may have created the same index concurrently.
            $indexExists->execute();
            if ($indexExists->fetchColumn() === false) throw $exception;
        }
    }
    $checkedConnections[$connectionKey] = true;
}

/** Return the installation URL prefix calculated by the central bootstrap. */
function cms_multilingual_base_path(): string
{
    return defined('CMS_BASE_PATH') ? (string) CMS_BASE_PATH : '';
}

require_once dirname(__DIR__, 2) . '/app/content_json.php';
require_once dirname(__DIR__, 2) . '/app/content_renderer.php';
require_once dirname(__DIR__, 2) . '/app/settings_repository.php';
require_once dirname(__DIR__, 2) . '/app/redirects.php';
require_once __DIR__ . '/provider_adapter.php';
if (!defined('CMS_MULTILINGUAL_SHARED_JOB_ID')) define('CMS_MULTILINGUAL_SHARED_JOB_ID', '00000000000000000000000000');

/**
 * SEO metadata is a prerequisite for translating any published page or article.
 * Keep this policy in the shared service so both order creation and delivery
 * import enforce the same rule.
 */
function cms_multilingual_content_seo_ready(array $source): bool
{
    foreach (['seo_title', 'seo_description', 'seo_keyword'] as $field) {
        $value = (string) ($source[$field] ?? '');
        // Match the JSON Schema \\S rule, including Unicode whitespace such
        // as non-breaking and em spaces; PHP trim() only removes ASCII bytes.
        if (preg_match('/\\S/u', $value) !== 1) return false;
    }
    return true;
}

/**
 * Shared navigation/footer translation is site-wide, so wait until every
 * published page and article has complete SEO metadata before creating it.
 */
function cms_multilingual_site_seo_ready(PDO $pdo): bool
{
    $rows = $pdo->query(
        "SELECT seo_title, seo_description, seo_keyword
         FROM content_items
         WHERE status = 'published' AND content_type IN ('page', 'article')"
    );
    // Reuse the exact per-content Unicode-aware rule instead of SQL TRIM(),
    // whose whitespace behavior differs between database engines.
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (!cms_multilingual_content_seo_ready($row)) return false;
    }
    // An empty site (or a site with no published pages/articles yet) has no
    // SEO prerequisites outstanding, so shared strings may still be translated.
    return true;
}

/** Hash every translatable source metadata field independently from the body JSON revision. */
function cms_multilingual_source_metadata_hash(array $source): string
{
    return hash('sha256', implode("\x1F", [
        (string) ($source['title'] ?? ''),
        (string) ($source['slug'] ?? ''),
        (string) ($source['excerpt'] ?? ''),
        (string) ($source['seo_title'] ?? ''),
        (string) ($source['seo_description'] ?? ''),
        (string) ($source['seo_keyword'] ?? ''),
    ]));
}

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
    $skipTags = ['script', 'style', 'code', 'pre', 'textarea', 'svg', 'noscript', 'template'];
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
    $skipTags = ['script', 'style', 'code', 'pre', 'textarea', 'svg', 'noscript', 'template'];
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
        // SVG accessible labels and textarea placeholders are user-facing text;
        // keep their contents skipped while still translating these opening-tag attributes.
        if ($isSkipTag && !in_array($tagName, ['svg', 'textarea'], true)) {
            if (!$isClosingTag && !$isSelfClosingTag) $skipStack[] = $tagName;
            continue;
        }
        $updated = preg_replace_callback(
            '/(?<![A-Za-z0-9_:-])(alt|title|aria-label|placeholder)(\\s*=\\s*)(["\\x27])(.*?)\\3/is',
            static function (array $match) use (&$nodes, &$nodeIndex, $translator): string {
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
function cms_multilingual_html_text_segments(string $html, string $basePath): array
{
    $result = cms_multilingual_html_text_transform($html);
    $segments = [];
    foreach ($result['nodes'] as $node) {
        $path = $basePath . '/@text/' . (int) $node['index'];
        $segments[] = [
            'id' => 's_' . substr(hash('sha256', $path), 0, 20),
            'path' => $path,
            'source' => (string) $node['source'],
            'translation' => '',
            'context' => (string) ($node['context'] ?? ''),
        ];
    }
    $attributes = cms_multilingual_html_attribute_transform($html);
    foreach ($attributes['nodes'] as $node) {
        $path = $basePath . '/@attr/' . (string) $node['attribute'] . '/' . (int) $node['index'];
        $segments[] = [
            'id' => 's_' . substr(hash('sha256', $path), 0, 20),
            'path' => $path,
            'source' => (string) $node['source'],
            'translation' => '',
        ];
    }
    return $segments;
}

/** Replace exactly one text-bearing HTML attribute while preserving the original tag and all other attributes. */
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
    if ($locale === 'fa-IR' || $html === '') return $html;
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
function cms_multilingual_body_line_parts(string $value): array
{
    $parts = preg_split('/(\r\n|\n|\r)/', $value, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) return [['text' => $value, 'separator' => '']];
    $lines = [];
    for ($index = 0, $line = 0; $index < count($parts); $index += 2, $line++) {
        $lines[] = [
            'text' => (string) ($parts[$index] ?? ''),
            'separator' => (string) ($parts[$index + 1] ?? ''),
        ];
    }
    return $lines;
}

function cms_multilingual_collect_segments(array $value, string $path = '', bool $legacySchema3 = false): array
{
    $translatable = ['title', 'eyebrow', 'heading', 'body', 'image_alt', 'image_caption'];
    $segments = [];
    foreach ($value as $key => $child) {
        $childPath = $path . '/' . cms_multilingual_pointer_token((string) $key);
        $containsHtml = !$legacySchema3 && is_string($child)
            && in_array((string) $key, $translatable, true)
            && preg_match('~</?[a-z][^>]*>~i', $child) === 1;
        if (is_string($child) && trim($child) !== ''
            && (((string) $key === 'html' && ($value['type'] ?? null) === 'html') || $containsHtml)) {
            // Translate HTML-backed text fields and explicitly typed custom HTML
            // sections only. Unrelated root HTML/configuration fields stay excluded.
            // Tags, classes, IDs, URLs, assets and scripts remain unchanged.
            $segments = array_merge($segments, cms_multilingual_html_text_segments($child, $childPath));
        } elseif (is_string($child) && in_array((string) $key, $translatable, true) && trim($child) !== '') {
            if ((string) $key === 'body' && preg_match('/\r\n|\n|\r/', $child) === 1
                && preg_match('/<\/?[a-zA-Z][^>]*>/', $child) !== 1) {
                foreach (cms_multilingual_body_line_parts($child) as $lineIndex => $line) {
                    if (trim($line['text']) === '') continue;
                    $linePath = $childPath . '/@line/' . $lineIndex;
                    $segments[] = [
                        'id' => 's_' . substr(hash('sha256', $linePath), 0, 20),
                        'path' => $linePath,
                        'source' => $line['text'],
                        'translation' => '',
                    ];
                }
            } else {
                $segments[] = [
                    'id' => 's_' . substr(hash('sha256', $childPath), 0, 20),
                    'path' => $childPath,
                    'source' => $child,
                    'translation' => '',
                ];
            }
        } elseif (is_array($child) && !array_is_list($child)) {
            $segments = array_merge($segments, cms_multilingual_collect_segments($child, $childPath, $legacySchema3));
        } elseif (is_array($child) && array_is_list($child)) {
            foreach ($child as $index => $item) {
                if (is_array($item)) {
                    $segments = array_merge($segments, cms_multilingual_collect_segments($item, $childPath . '/' . $index, $legacySchema3));
                }
            }
        }
    }
    return $segments;
}
function cms_multilingual_measurement_unit_key(string $unit): string
{
    $unit = strtolower(trim($unit));
    $aliases = [
        '%' => 'percent', '٪' => 'percent', 'percent' => 'percent', 'percentage' => 'percent',
        'micron' => 'micron', 'microns' => 'micron', 'micrometer' => 'micron', 'micrometers' => 'micron',
        'micrometre' => 'micron', 'micrometres' => 'micron', 'µm' => 'micron', 'μm' => 'micron',
        'میکرون' => 'micron', 'ميكرون' => 'micron', 'میکرومتر' => 'micron', 'ميكرومتر' => 'micron',
        'mm' => 'mm', 'millimeter' => 'mm', 'millimeters' => 'mm', 'millimetre' => 'mm', 'millimetres' => 'mm',
        'میلی‌متر' => 'mm', 'میلی متر' => 'mm', 'میلیمتر' => 'mm', 'ميليمتر' => 'mm', 'مليمتر' => 'mm', 'ملم' => 'mm', 'مم' => 'mm',
        'cm' => 'cm', 'centimeter' => 'cm', 'centimeters' => 'cm', 'centimetre' => 'cm', 'centimetres' => 'cm',
        'سانتی‌متر' => 'cm', 'سانتی متر' => 'cm', 'سانتیمتر' => 'cm', 'سنتيمتر' => 'cm', 'سم' => 'cm',
        'm' => 'm', 'meter' => 'm', 'meters' => 'm', 'metre' => 'm', 'metres' => 'm', 'متر' => 'm',
        'kg' => 'kg', 'kilogram' => 'kg', 'kilograms' => 'kg', 'کیلوگرم' => 'kg', 'كيلوغرام' => 'kg', 'كغ' => 'kg', 'كجم' => 'kg',
        'g' => 'g', 'gram' => 'g', 'grams' => 'g', 'گرم' => 'g', 'غرام' => 'g',
        'ton' => 'tonne', 'tons' => 'tonne', 'tonne' => 'tonne', 'tonnes' => 'tonne', 'تن' => 'tonne', 'طن' => 'tonne',
        'mil' => 'mil', 'mils' => 'mil', 'میل' => 'mil', 'ميل' => 'mil', 'gauge' => 'gauge', 'gauges' => 'gauge', 'گیج' => 'gauge', 'قيج' => 'gauge',
        '°c' => 'celsius', 'celsius' => 'celsius', 'درجة مئوية' => 'celsius', 'درجة مئويه' => 'celsius',
        'درجه سانتی‌گراد' => 'celsius', 'درجه سانتی گراد' => 'celsius',
        '°f' => 'fahrenheit', 'fahrenheit' => 'fahrenheit', 'درجه فارنهایت' => 'fahrenheit',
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
        'measurement' => '/(?<![\\p{Nd}])(?<number>[+\\-−]?[\\p{Nd}]+(?:[.,٫٬][\\p{Nd}]+)*)\\s*[-–—]?\\s*(?<unit>%|٪|percent(?:age)?|microns?|micrometers?|micrometres?|µm|μm|mm|millimeters?|millimetres?|cm|centimeters?|centimetres?|m|meters?|metres?|kg|kilograms?|g|grams?|tonnes?|tons?|mils?|gauge|gauges|میل|ميل|گیج|قيج|°C|°F|bar|MPa|میلی‌متر|میلی متر|میلیمتر|ميليمتر|مليمتر|ملم|مم|میکرون|ميكرون|میکرومتر|ميكرومتر|سانتی‌متر|سانتی متر|سانتیمتر|سنتيمتر|سم|متر|کیلوگرم|كيلوغرام|كغ|كجم|گرم|غرام|تن|طن|درجه\\s*سانتی‌گراد|درجة\\s*مئوية|درجه\\s*فارنهایت)(?![\\p{L}\\p{N}])/iu',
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
                if (strtolower(explode('-', $locale)[0]) === 'en') {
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
                if (strtolower(explode('-', $locale)[0]) === 'en') {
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
function cms_multilingual_translation_preserves_protected_tokens(string $source, string $translation, string $locale = ''): bool
{
    if (preg_match('//u', $source) !== 1 || preg_match('//u', $translation) !== 1) return false;
    if (strtolower(explode('-', $locale)[0]) === 'en'
        && preg_match('/[۰-۹٠-٩]/u', $translation) === 1) return false;
    return cms_multilingual_protected_translation_tokens($source, $locale)
        === cms_multilingual_protected_translation_tokens($translation, $locale);
}

/**
 * Return the translatable field name represented by a JSON Pointer.
 * The field name is part of the fallback fingerprint so identical prose in
 * different semantic fields is never treated as interchangeable.
 */
function cms_multilingual_segment_field_name(string $pointer): string
{
    if ($pointer === '' || $pointer[0] !== '/') return '';
    $tokens = explode('/', substr($pointer, 1));
    $count = count($tokens);
    if ($count >= 2 && $tokens[$count - 2] === '@line'
        && preg_match('/\\A[0-9]+\\z/D', (string) $tokens[$count - 1]) === 1) {
        $tokens = array_slice($tokens, 0, -2);
    }
    foreach (array_reverse($tokens) as $token) {
        $field = str_replace(['~1', '~0'], ['/', '~'], (string) $token);
        if ($field !== '' && preg_match('/\\A[0-9]+\\z/D', $field) !== 1) return $field;
    }
    return '';
}

/** Stable source fingerprint independent of a segment's current array index. */
function cms_multilingual_segment_fingerprint(array $segment): string
{
    $source = $segment['source'] ?? $segment['source_text'] ?? null;
    $field = $segment['field_name'] ?? cms_multilingual_segment_field_name((string) ($segment['path'] ?? ''));
    if (!is_string($source) || !is_string($field) || $field === '' || preg_match('//u', $source) !== 1) {
        throw new InvalidArgumentException('هویت قطعه ترجمه معتبر نیست.');
    }
    return hash('sha256', $field . "\\0" . $source);
}

/**
 * Select only source segments that have no unambiguous approved translation.
 * Exact ID/path matches win; a unique field+source match survives list reordering.
 * Ambiguous duplicate text is deliberately sent again rather than guessed.
 */
/** Identify Persian source text copied unchanged into a target locale. */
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
 * Reject incomplete target HTML before it can become a publishable translation.
 * Language names in the public switcher are not page content and are excluded.
 */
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
        '~<(script|style|code|pre|textarea|svg|noscript|template)\\b[^>]*>.*?</\\1\\s*>~is',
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
    if ($baseLocale === 'en' && preg_match('/[۰-۹٠-٩]/u', $checkedText) === 1) {
        $diagnostic = '';
        $digitPattern = '/[۰-۹٠-٩]/u';
        foreach (($textResult['nodes'] ?? []) as $node) {
            if (is_array($node) && preg_match($digitPattern, (string) ($node['source'] ?? '')) === 1) {
                $diagnostic = $describeOffender($node, 'text');
                break;
            }
        }
        if ($diagnostic === '') {
            foreach (($attributeResult['nodes'] ?? []) as $node) {
                if (is_array($node) && preg_match($digitPattern, (string) ($node['source'] ?? '')) === 1) {
                    $diagnostic = $describeOffender($node, 'attribute');
                    break;
                }
            }
        }
        throw new DomainException(
            'در خروجی انگلیسی رقم فارسی یا عربی باقی مانده است؛ همه اعداد باید با رقم لاتین نوشته شوند.'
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

function cms_multilingual_html_protected_signature(string $html, string $locale): array
{
    $tokens = cms_multilingual_protected_translation_tokens($html, $locale);
    $structure = [];
    foreach ($tokens['structure'] as $item) {
        [$kind, $value] = array_pad(explode("\0", (string) $item, 2), 2, '');
        if ($kind === 'html_tag') {
            $value = preg_replace(
                "/(?<![A-Za-z0-9_:-])(alt|title|aria-label|placeholder)\\s*=\\s*([\"']).*?\\2/is",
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

function cms_multilingual_assert_complete_target_segments(
    array $sourceSegments,
    array $sourceContent,
    array $targetContent,
    string $locale,
    string $contentId = ''
): void {
    cms_multilingual_assert_html_fields_preserve_protected_tokens($sourceContent, $targetContent, $locale);
    $targetSegments = cms_multilingual_collect_segments($targetContent);
    $sourceById = [];
    $targetById = [];
    foreach ($sourceSegments as $segment) {
        if (!is_array($segment) || !is_string($segment['id'] ?? null)) {
            throw new InvalidArgumentException('شناسه قطعه منبع برای بررسی کامل‌بودن ترجمه معتبر نیست.');
        }
        $sourceById[$segment['id']] = $segment;
    }
    foreach ($targetSegments as $segment) {
        if (!is_array($segment) || !is_string($segment['id'] ?? null) || isset($targetById[$segment['id']])) {
            throw new CmsMultilingualTranslationContentViolation('ساختار قطعه‌های ترجمه‌شده تکراری یا نامعتبر است؛ content_id=' . $contentId . '؛ segment_id=' . (string) ($segment['id'] ?? 'نامعتبر') . '؛ path=' . (string) ($segment['path'] ?? 'نامشخص'));
        }
        $targetById[$segment['id']] = $segment;
    }
    if (count($sourceById) !== count($targetById)) {
        $missingIds = array_values(array_diff(array_keys($sourceById), array_keys($targetById)));
        $missingSegment = $missingIds !== [] ? ($sourceById[$missingIds[0]] ?? []) : [];
        throw new CmsMultilingualTranslationContentViolation(
            'یک یا چند قطعه از محتوای فارسی در خروجی زبان مقصد ترجمه نشده است؛ بسته کامل و تازه لازم است.'
            . ' content_id=' . $contentId
            . '; segment_id=' . (string) ($missingIds[0] ?? 'unknown')
            . '; path=' . (string) ($missingSegment['path'] ?? 'unknown')
        );
    }
    foreach ($sourceById as $id => $sourceSegment) {
        $targetSegment = $targetById[$id] ?? null;
        if (!is_array($targetSegment)
            || ($targetSegment['path'] ?? null) !== ($sourceSegment['path'] ?? null)
            || !is_string($sourceSegment['source'] ?? null)
            || !is_string($targetSegment['source'] ?? null)) {
            throw new CmsMultilingualTranslationContentViolation('قطعه ترجمه‌شده ناقص یا با مسیر منبع ناسازگار است؛ content_id=' . $contentId . '; segment_id=' . $id . '; path=' . (string) ($sourceSegment['path'] ?? 'unknown'));
        }
        if (cms_multilingual_translation_is_source_copy($sourceSegment['source'], $targetSegment['source'], $locale)) {
            throw new CmsMultilingualTranslationContentViolation('متن فارسی یا عربی منبع در قطعه مقصد باقی مانده است؛ content_id=' . $contentId . '; segment_id=' . $id . '; path=' . (string) ($sourceSegment['path'] ?? 'unknown'));
        }
        if (!cms_multilingual_translation_preserves_protected_tokens($sourceSegment['source'], $targetSegment['source'], $locale)) {
            throw new CmsMultilingualTranslationContentViolation('مقدار یا ترتیب عددی، کد فنی، ساختار HTML یا پیوند در قطعه تغییر کرده است؛ content_id=' . $contentId . '; segment_id=' . $id . '; path=' . (string) ($sourceSegment['path'] ?? 'unknown'));
        }
        if (!cms_multilingual_target_translation_is_valid($targetSegment['source'], $locale)) {
            throw new CmsMultilingualTranslationContentViolation('متن قطعه با زبان مقصد سازگار نیست؛ content_id=' . $contentId . '; segment_id=' . $id . '; path=' . (string) ($sourceSegment['path'] ?? 'unknown'));
        }
    }
}
function cms_multilingual_segment_delta(array $segments, array $memoryRows, string $locale = ''): array
{
    $exact = [];
    $fingerprints = [];
    foreach ($memoryRows as $row) {
        if (!is_array($row) || ($row['status'] ?? 'approved') !== 'approved'
            || !is_string($row['segment_id'] ?? null)
            || !is_string($row['path'] ?? null)
            || !is_string($row['source_hash'] ?? null)
            || preg_match('/\\A[a-f0-9]{64}\\z/D', $row['source_hash']) !== 1
            || !is_string($row['source_text'] ?? null)
            || !is_string($row['translation'] ?? null)
            || trim($row['translation']) === '') continue;
        // Reject copied source-language prose, including untranslated legal company names.
        if (cms_multilingual_translation_is_source_copy($row['source_text'], $row['translation'], $locale)
            || !cms_multilingual_translation_preserves_protected_tokens($row['source_text'], $row['translation'], $locale)
            || !cms_multilingual_target_translation_is_valid($row['translation'], $locale)) continue;
        if (!hash_equals(hash('sha256', $row['source_text']), $row['source_hash'])) continue;
        try {
            $fingerprint = cms_multilingual_segment_fingerprint([
                'path' => $row['path'],
                'source' => $row['source_text'],
            ]);
        } catch (InvalidArgumentException) {
            // Corrupt legacy memory is not authoritative; the current source segment is re-exported.
            continue;
        }
        $exact[$row['segment_id'] . "\\0" . $row['path'] . "\\0" . $row['source_hash']] = true;
        $fingerprints[$fingerprint][] = $row;
    }

    $delta = [];
    foreach ($segments as $segment) {
        if (!is_array($segment) || !is_string($segment['id'] ?? null)
            || !is_string($segment['path'] ?? null) || !is_string($segment['source'] ?? null)) {
            throw new InvalidArgumentException('فهرست قطعه‌های منبع معتبر نیست.');
        }
        $sourceHash = hash('sha256', $segment['source']);
        $exactKey = $segment['id'] . "\\0" . $segment['path'] . "\\0" . $sourceHash;
        if (isset($exact[$exactKey])) continue;
        $matches = $fingerprints[cms_multilingual_segment_fingerprint($segment)] ?? [];
        if (count($matches) === 1) continue;
        $delta[] = $segment;
    }
    return $delta;
}

/** Overlay approved translations without changing any source structure or non-text value. */
function cms_multilingual_apply_segment_memory(array $document, array $segments, array $memoryRows, string $locale = ''): array
{
    $exact = [];
    $fingerprints = [];
    foreach ($memoryRows as $row) {
        if (!is_array($row) || ($row['status'] ?? 'approved') !== 'approved'
            || !is_string($row['segment_id'] ?? null) || !is_string($row['path'] ?? null)
            || !is_string($row['source_hash'] ?? null) || !is_string($row['source_text'] ?? null)
            || !is_string($row['translation'] ?? null) || trim($row['translation']) === ''
            || !hash_equals(hash('sha256', $row['source_text']), $row['source_hash'])
            // Never overlay copied source-language prose, including company names.
            || cms_multilingual_translation_is_source_copy($row['source_text'], $row['translation'], $locale)
            || !cms_multilingual_translation_preserves_protected_tokens($row['source_text'], $row['translation'], $locale)
            || !cms_multilingual_target_translation_is_valid($row['translation'], $locale)) continue;
        $key = $row['segment_id'] . "\\0" . $row['path'] . "\\0" . $row['source_hash'];
        try {
            $fingerprint = cms_multilingual_segment_fingerprint(['path' => $row['path'], 'source' => $row['source_text']]);
        } catch (InvalidArgumentException) {
            continue;
        }
        $exact[$key] = $row['translation'];
        $fingerprints[$fingerprint][] = $row;
    }

    foreach ($segments as $segment) {
        if (!is_array($segment) || !is_string($segment['id'] ?? null)
            || !is_string($segment['path'] ?? null) || !is_string($segment['source'] ?? null)) {
            throw new InvalidArgumentException('فهرست قطعه‌های منبع برای ادغام معتبر نیست.');
        }
        $sourceHash = hash('sha256', $segment['source']);
        $key = $segment['id'] . "\\0" . $segment['path'] . "\\0" . $sourceHash;
        $translation = $exact[$key] ?? null;
        if (!is_string($translation)) {
            $matches = $fingerprints[cms_multilingual_segment_fingerprint($segment)] ?? [];
            if (count($matches) === 1) $translation = (string) $matches[0]['translation'];
        }
        if (is_string($translation) && trim($translation) !== '') {
            cms_multilingual_pointer_set($document, $segment['path'], $translation);
        }
    }
    return $document;
}

/** Build a portable translation package; this package is an exchange file, not persistent content storage. */
function cms_multilingual_export_package(PDO $pdo, string $sourceContentId, string $targetLocale): array
{
    if (!cms_content_json_id_is_valid($sourceContentId)
        || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $targetLocale) !== 1
        || $targetLocale === 'fa-IR') {
        throw new InvalidArgumentException('شناسه محتوا یا زبان مقصد معتبر نیست.');
    }

    static $enabledLocales = [];
    static $sourceCache = [];
    $connectionKey = (string) spl_object_id($pdo);
    $localeCacheKey = $connectionKey . ':' . $targetLocale;
    if (!array_key_exists($localeCacheKey, $enabledLocales)) {
        $enabledLocale = $pdo->prepare(
            'SELECT 1 FROM mod_multilingual_languages
             WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 LIMIT 1'
        );
        $enabledLocale->execute(['locale' => $targetLocale]);
        $enabledLocales[$localeCacheKey] = $enabledLocale->fetchColumn() !== false;
    }
    if (!$enabledLocales[$localeCacheKey]) {
        throw new InvalidArgumentException('زبان مقصد فعال نیست.');
    }

    $query = $pdo->prepare(
        'SELECT id, public_id, content_type, slug, title, excerpt, seo_keyword, seo_title, seo_description, status, source_hash
         FROM content_items WHERE public_id = :public_id LIMIT 1'
    );
    $query->execute(['public_id' => $sourceContentId]);
    $source = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($source)) {
        throw new RuntimeException('محتوای فارسی موردنظر پیدا نشد.');
    }
    if (!cms_multilingual_content_seo_ready($source)) {
        throw new RuntimeException('تهیه بسته ترجمه تا تکمیل عنوان سئو، توضیحات متا و کلمه کلیدی اصلی مجاز نیست.');
    }
    if (!is_string($source['source_hash'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $source['source_hash']) !== 1) {
        throw new RuntimeException('هش محتوای فارسی در پایگاه داده معتبر نیست.');
    }
    // Include the current source hash so a long-running worker cannot reuse a stale JSON snapshot after an edit.
    $sourceCacheKey = $connectionKey . ':' . $sourceContentId . ':' . $source['source_hash'];
    if (!isset($sourceCache[$sourceCacheKey])) {
        // Keep only the current source revision in memory; exports are ordered by source ID and locale.
        $sourceCache = [];
        $loaded = cms_content_json_load((string) $source['content_type'], $sourceContentId);
        if (!hash_equals($source['source_hash'], $loaded['hash'])) {
            throw new RuntimeException('فراداده SQL با فایل JSON محتوای فارسی همگام نیست.');
        }
        $sourceCache[$sourceCacheKey] = $loaded;
    }
    $loaded = $sourceCache[$sourceCacheKey];
    $categoryQuery = $pdo->prepare(
        'SELECT c.id, c.name, c.slug FROM content_item_categories r
         INNER JOIN content_categories c ON c.id = r.category_id
         WHERE r.content_item_id = :content_id ORDER BY c.name ASC, c.id ASC'
    );
    $categoryQuery->execute(['content_id' => (int) $source['id']]);
    $sourceCategories = $categoryQuery->fetchAll(PDO::FETCH_ASSOC);
    $targetCategory = ['name' => '', 'slug' => '', 'source_category_id' => null];
    // Read the existing entry's category and route in one indexed lookup.
    // The unique (source_content_id, locale) key makes this a single-row read.
    $existingCategoryQuery = $pdo->prepare(
        'SELECT c.name, c.slug AS category_slug, c.source_category_id, e.slug AS entry_slug
         FROM mod_multilingual_entries e
         LEFT JOIN mod_multilingual_categories c ON c.id = e.category_id
         WHERE e.source_content_id = :source_id AND e.locale = :locale LIMIT 1'
    );
    $existingCategoryQuery->execute(['source_id' => $sourceContentId, 'locale' => $targetLocale]);
    $existingCategory = $existingCategoryQuery->fetch(PDO::FETCH_ASSOC);
    if (is_array($existingCategory) && is_string($existingCategory['name'] ?? null)
        && is_string($existingCategory['category_slug'] ?? null)) {
        $targetCategory = [
            'name' => (string) $existingCategory['name'],
            'slug' => (string) $existingCategory['category_slug'],
            'source_category_id' => $existingCategory['source_category_id'] === null
                ? null : (int) $existingCategory['source_category_id'],
        ];
    }
    // Existing translated routes are stable identifiers. Keep the current
    // target slug even when legacy segment memory is incomplete, so a body
    // backfill cannot silently rename or orphan an already-published page.
    $existingTargetSlug = is_array($existingCategory) && is_string($existingCategory['entry_slug'] ?? null)
        && cms_multilingual_slug_is_valid((string) $existingCategory['entry_slug'])
        ? (string) $existingCategory['entry_slug'] : null;
    $allSegments = cms_multilingual_collect_segments($loaded['document']['content']);
    cms_multilingual_ensure_segment_memory_lookup_index($pdo);
    $memoryQuery = $pdo->prepare(
        "SELECT segment_id, path, source_hash, source_text, translation, status
         FROM mod_multilingual_segment_memory
         WHERE source_content_id = :source_id AND locale = :locale"
    );
    $memoryQuery->execute(['source_id' => $sourceContentId, 'locale' => $targetLocale]);
    $memoryRows = $memoryQuery->fetchAll(PDO::FETCH_ASSOC);
    $bodyMemoryRows = array_values(array_filter(
        $memoryRows,
        static fn (array $row): bool => !str_starts_with((string) ($row['segment_id'] ?? ''), 'meta_')
    ));
    // Existing sites without body memory receive one safe full baseline once.
    // From the next source revision onward, only changed/new body segments are exported.
    $segments = $bodyMemoryRows === []
        ? $allSegments
        : cms_multilingual_segment_delta($allSegments, $bodyMemoryRows, $targetLocale);

    $metadataFields = ['title', 'slug', 'excerpt', 'seo_title', 'seo_description', 'seo_keyword'];
    $metadataMemory = [];
    foreach ($memoryRows as $memoryRow) {
        $segmentId = (string) ($memoryRow['segment_id'] ?? '');
        if (str_starts_with($segmentId, 'meta_')) $metadataMemory[substr($segmentId, 5)] = $memoryRow;
    }
    $targetMetadata = [];
    $metadataSegments = [];
    foreach ($metadataFields as $field) {
        $sourceValue = (string) ($source[$field] ?? '');
        if ($field === 'slug' && $existingTargetSlug !== null) {
            $targetMetadata[$field] = $existingTargetSlug;
            continue;
        }
        $known = $metadataMemory[$field] ?? null;
        if ($sourceValue !== '' && is_array($known)
            && ($known['status'] ?? '') === 'approved'
            && is_string($known['source_hash'] ?? null)
            && hash_equals(hash('sha256', $sourceValue), $known['source_hash'])
            && ($known['source_text'] ?? null) === $sourceValue
            && is_string($known['translation'] ?? null)
            && trim($known['translation']) !== ''
            && cms_multilingual_target_translation_is_valid($known['translation'], $targetLocale)
            && !cms_multilingual_translation_is_source_copy($sourceValue, $known['translation'], $targetLocale)
            && cms_multilingual_translation_preserves_protected_tokens($sourceValue, $known['translation'], $targetLocale)) {
            $targetMetadata[$field] = (string) $known['translation'];
            continue;
        }
        $targetMetadata[$field] = '';
        if ($sourceValue !== '') {
            $metadataSegments[] = [
                'id' => 'meta_' . $field,
                'field' => $field,
                'source' => $sourceValue,
                'source_hash' => hash('sha256', $sourceValue),
            ];
        }
    }

    return [
        'format' => 'kaveh-translation-package',
        'schema' => 3,
        'segmenter_version' => 2,
        'delta_segments_only' => true,
        'source' => [
            'content_id' => $sourceContentId,
            'content_type' => $source['content_type'],
            'slug' => $source['slug'],
            'locale' => 'fa-IR',
            'revision' => $loaded['document']['revision'],
            'sha256' => $loaded['hash'],
            'metadata_sha256' => cms_multilingual_source_metadata_hash($source),
            'title' => $source['title'],
            'excerpt' => $source['excerpt'],
            'seo_title' => $source['seo_title'],
            'seo_description' => $source['seo_description'],
            'seo_keyword' => $source['seo_keyword'],
            'categories' => $sourceCategories,
        ],
        'target' => [
            'locale' => $targetLocale,
            'title' => $targetMetadata['title'],
            'excerpt' => $targetMetadata['excerpt'],
            'slug' => $targetMetadata['slug'],
            'category' => $targetCategory['name'],
            'category_slug' => $targetCategory['slug'],
            'source_category_id' => $targetCategory['source_category_id'],
            'seo_title' => $targetMetadata['seo_title'],
            'seo_description' => $targetMetadata['seo_description'],
            'seo_keyword' => $targetMetadata['seo_keyword'],
        ],
        'segments' => $segments,
        'metadata_segments' => $metadataSegments,
        'instructions' => [
            'The target locale is fixed by target.locale; translate only into that language.',
            'Preserve every source identifier, revision, sha256, metadata_sha256, segmenter_version, segment id, path and source value exactly.',
            'Fill only the target metadata fields named in metadata_segments; preserve all other target metadata values exactly. Translate only the listed body segments.',
            'If target.slug is already populated for an existing translated entry, preserve it exactly; never rename an existing page or article during a body-translation backfill.',
            'Use a concise hyphen-separated target.slug in the target language script (English in Latin letters, Arabic in Arabic letters) only when no existing target slug is supplied; if target.category is used, provide target.category_slug and source_category_id from source.categories.',
            'Do not remove placeholders, product codes, measurements, URLs, HTML entities or section order.',
            'Translate every listed segment exactly once: do not omit, duplicate, merge, split, reorder, or invent segment IDs. Before returning, compare the output IDs against the input and confirm a one-to-one match with no missing or duplicate IDs.',
            'Preserve every numeric value, decimal value, range and sequence exactly, but use the target locale digit convention: English must use ASCII digits (30, 250, 1400), never Persian or Arabic-Indic digits; Arabic must preserve the exact source digit glyphs and never convert them between Persian, Arabic-Indic or Latin forms (if the source has 2, return 2—not ۲ or ٢; if the source has ۲, return ۲—not 2 or ٢). Do not spell out numbers written as digits in the source; translate word-based ordinals/numbers in words (for example, اولین becomes first or its Arabic equivalent, never 1st or 1); never add ISO, certification, standard or measurement codes unless the exact code exists in that source segment or is explicitly approved in the active brand reference. Never round, change values/order or convert Solar Hijri dates.',
            'Translate measurement units and surrounding wording naturally for the target language while preserving each numeric value, physical dimension and scale. Never convert microns to millimeters, kilograms to grams, gauge to mil or otherwise change the measurement.',
            'Keep all protected Latin tokens as standalone exact strings, including polymer abbreviations, product codes, placeholders, URLs and technical terms. In RTL text, insert spaces around Latin tokens where needed; never attach native-script letters to them.',
            'Translate every human-readable segment naturally into the fixed target language. Do not leave Persian source copy in any non-Persian target language. For Arabic, use standard Arabic spellings and do not retain Persian-specific letters. Preserve source text only when it is already correctly in the target language or is a protected token.',
            'Before returning JSON, perform a complete self-check: every input segment has one non-empty translation; no translation is accidentally duplicated; protected tokens, numeric values/order and measurement dimensions match after target-locale normalization; all IDs, paths, hashes, source values and package structure remain unchanged.',
            'If any segment cannot be translated confidently while preserving its technical meaning and protected values, do not guess or return a partial bundle. Keep the entire delivery out of the import flow and report the exact segment IDs requiring review.',
            'Preserve every technical abbreviation, product code and Latin token found in the source or active brand_reference exactly; never translate or transliterate protected tokens.',
            'Read the active site brand_reference attached to this bundle for approved product terminology. Keep distinct products, materials and applications separate; never conflate one product type with another.',
            'In Arabic and other right-to-left languages, separate Latin technical codes from native-script conjunctions and prepositions with a space. Never attach native-script letters directly to a protected Latin code.',
            'Read the active site brand_reference documents before translating company or brand names. Use only approved public brand and company-name forms from those documents. Do not leave Persian source copy in any non-Persian target language. For Arabic, use standard Arabic spellings and do not retain Persian-specific letters. If an official English or Arabic legal name is not confirmed there, do not invent one; use the approved public brand/site name.',
            'Translate all visible prose and accessibility values, including image alt, title, aria-label and placeholder. Translate country names to conventional target-language names. Preserve HTML tags, classes, URLs, image sources, layout and non-translatable attributes exactly; translate only text nodes and designated accessibility values.',
            'Use segment context hints such as role=button, role=heading, role=paragraph and parent classes when choosing wording. For page-builder pages, preserve visual compactness: keep button labels concise and close to source visual width (aim for no more than about 20% expansion when meaning allows), keep headings short, preserve explicit line breaks and avoid adding a visual line. Articles may use freer, fuller phrasing.',
            'Return valid UTF-8 JSON using this same schema. Keep metadata_segments and segment identities unchanged.',
        ],
    ];
}

/** Resolve a JSON Pointer against an array and replace its terminal string value. */
function cms_multilingual_pointer_set(array &$document, string $pointer, string $translation): void
{
    if ($pointer === '' || $pointer[0] !== '/') throw new InvalidArgumentException('مسیر قطعه ترجمه معتبر نیست.');
    $tokens = array_map(
        static fn (string $token): string => str_replace(['~1', '~0'], ['/', '~'], $token),
        explode('/', substr($pointer, 1))
    );
    $lineIndex = null;
    $htmlTextIndex = null;
    $htmlAttributeIndex = null;
    $htmlAttributeName = null;
    $tokenCount = count($tokens);
    if ($tokenCount >= 3 && $tokens[$tokenCount - 2] === '@line'
        && preg_match('/\A(?:0|[1-9][0-9]{0,5})\z/D', (string) $tokens[$tokenCount - 1]) === 1) {
        $lineIndex = (int) $tokens[$tokenCount - 1];
        $tokens = array_slice($tokens, 0, -2);
    } elseif ($tokenCount >= 3 && $tokens[$tokenCount - 2] === '@text'
        && preg_match('/\A(?:0|[1-9][0-9]{0,5})\z/D', (string) $tokens[$tokenCount - 1]) === 1) {
        $htmlTextIndex = (int) $tokens[$tokenCount - 1];
        $tokens = array_slice($tokens, 0, -2);
    } elseif ($tokenCount >= 3 && $tokens[$tokenCount - 2] === '@attr'
        && preg_match('/\\A(?:0|[1-9][0-9]{0,5})\\z/D', (string) $tokens[$tokenCount - 1]) === 1) {
        $htmlAttributeIndex = (int) $tokens[$tokenCount - 1];
        $tokens = array_slice($tokens, 0, -2);
    } elseif ($tokenCount >= 4 && $tokens[$tokenCount - 3] === '@attr'
        && in_array($tokens[$tokenCount - 2], ['alt', 'title', 'aria-label', 'placeholder'], true)
        && preg_match('/\\A(?:0|[1-9][0-9]{0,5})\\z/D', (string) $tokens[$tokenCount - 1]) === 1) {
        $htmlAttributeName = $tokens[$tokenCount - 2];
        $htmlAttributeIndex = (int) $tokens[$tokenCount - 1];
        $tokens = array_slice($tokens, 0, -3);
    }
    $translatableFields = ['title', 'eyebrow', 'heading', 'body', 'image_alt', 'image_caption', 'html'];
    $targetField = $tokens === [] ? '' : $tokens[count($tokens) - 1];
    if (!in_array($targetField, $translatableFields, true)
        || ($lineIndex !== null && $targetField !== 'body')
        || ($htmlTextIndex !== null && !in_array($targetField, ['html', 'body'], true))
        || ($htmlAttributeIndex !== null && (!in_array($targetField, ['html', 'body'], true) || $htmlAttributeName === null))
        || ($targetField === 'html' && $htmlTextIndex === null && $htmlAttributeIndex === null)) {
        throw new InvalidArgumentException('این فیلد ساختاری یا غیرقابل‌ترجمه است.');
    }
    $cursor =& $document;
    foreach ($tokens as $index => $token) {
        if ($index === count($tokens) - 1) {
            if (!array_key_exists($token, $cursor) || !is_string($cursor[$token])) {
                throw new InvalidArgumentException('مسیر قطعه با ساختار منبع مطابقت ندارد.');
            }
            if ($htmlTextIndex !== null) {
                $cursor[$token] = cms_multilingual_html_text_replace($cursor[$token], $htmlTextIndex, $translation);
                return;
            }
            if ($htmlAttributeIndex !== null) {
                $cursor[$token] = cms_multilingual_html_attribute_replace($cursor[$token], $htmlAttributeIndex, $translation, $htmlAttributeName);
                return;
            }
            if ($lineIndex === null) {
                $cursor[$token] = $translation;
                return;
            }
            $parts = cms_multilingual_body_line_parts($cursor[$token]);
            if (!array_key_exists($lineIndex, $parts) || trim($parts[$lineIndex]['text']) === '') {
                throw new InvalidArgumentException('شماره خط ترجمه با متن منبع مطابقت ندارد.');
            }
            $parts[$lineIndex]['text'] = $translation;
            $cursor[$token] = implode('', array_map(static fn (array $part): string => $part['text'] . $part['separator'], $parts));
            return;
        }
        if (!array_key_exists($token, $cursor) || !is_array($cursor[$token])) {
            throw new InvalidArgumentException('مسیر قطعه با ساختار منبع مطابقت ندارد.');
        }
        $cursor =& $cursor[$token];
    }
}

function cms_multilingual_import_package(PDO $pdo, array $package): array
{
    if (($package['format'] ?? null) !== 'kaveh-translation-package'
        || !in_array(($package['schema'] ?? null), [1, 2, 3], true)
        || !is_array($package['source'] ?? null)
        || !is_array($package['target'] ?? null)
        || !is_array($package['segments'] ?? null)
        || !array_is_list($package['segments'])
        || (($package['schema'] ?? null) === 3 && (!is_array($package['metadata_segments'] ?? null)
            || !array_is_list($package['metadata_segments'])))
        || (($package['schema'] ?? null) === 3 && ($package['delta_segments_only'] ?? null) !== true)
        || (($package['schema'] ?? null) === 3 && array_key_exists('segmenter_version', $package)
            && !in_array($package['segmenter_version'], [1, 2], true))
        || (($package['schema'] ?? null) !== 3 && array_key_exists('delta_segments_only', $package))) {
        throw new InvalidArgumentException('ساختار فایل تبادل ترجمه معتبر نیست.');
    }

    $source = $package['source'];
    $target = $package['target'];
    foreach (['seo_title', 'seo_description', 'seo_keyword'] as $seoField) {
        if (!is_string($source[$seoField] ?? null)) {
            throw new InvalidArgumentException('بسته ترجمه باید هر سه فیلد SEO مبدأ را به‌صورت غیرخالی داشته باشد.');
        }
    }
    if (!cms_multilingual_content_seo_ready($source)) {
        throw new InvalidArgumentException('بسته ترجمه باید هر سه فیلد SEO مبدأ را به‌صورت غیرخالی داشته باشد.');
    }
    $id = $source['content_id'] ?? null;
    $type = $source['content_type'] ?? null;
    $locale = $target['locale'] ?? null;
    if (!is_string($id) || !cms_content_json_id_is_valid($id)
        || !is_string($type) || !cms_content_json_type_is_valid($type)
        || !is_string($locale)
        || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1
        || $locale === 'fa-IR'
        || !is_int($source['revision'] ?? null)
        || !is_string($source['sha256'] ?? null)
        || preg_match('/\A[a-f0-9]{64}\z/D', $source['sha256']) !== 1
        || !is_string($source['metadata_sha256'] ?? null)
        || preg_match('/\A[a-f0-9]{64}\z/D', $source['metadata_sha256']) !== 1) {
        throw new InvalidArgumentException('فراداده منبع یا زبان مقصد معتبر نیست.');
    }

    static $sourceDocumentCache = [];
    static $enabledLocaleCache = [];
    $connectionKey = (string) spl_object_id($pdo);
    $sourceRowQuery = $pdo->prepare(
        'SELECT content_type, source_hash, status, title, slug, excerpt, seo_title, seo_description, seo_keyword FROM content_items WHERE public_id = :id LIMIT 1'
    );
    $sourceRowQuery->execute(['id' => $id]);
    $sourceRow = $sourceRowQuery->fetch(PDO::FETCH_ASSOC);
    if (!is_array($sourceRow) || $sourceRow['content_type'] !== $type) {
        throw new InvalidArgumentException('نوع محتوای منبع با شناسه آن مطابقت ندارد.');
    }
    if (!cms_multilingual_content_seo_ready($sourceRow)) {
        throw new RuntimeException('ترجمه تا تکمیل عنوان سئو، توضیحات متا و کلمه کلیدی اصلی مجاز نیست.');
    }
    $sourceMetaHash = cms_multilingual_source_metadata_hash($sourceRow);
    if (!hash_equals($sourceMetaHash, (string) $source['metadata_sha256'])) {
        throw new DomainException('فراداده منبع پس از تهیه بسته ترجمه تغییر کرده است؛ سفارش ترجمه جدید لازم است.');
    }
    $localeCacheKey = $connectionKey . ':' . $locale;
    if (!array_key_exists($localeCacheKey, $enabledLocaleCache)) {
        $targetEnabled = $pdo->prepare(
            'SELECT 1 FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 LIMIT 1'
        );
        $targetEnabled->execute(['locale' => $locale]);
        $enabledLocaleCache[$localeCacheKey] = $targetEnabled->fetchColumn() !== false;
    }
    if (!$enabledLocaleCache[$localeCacheKey]) {
        throw new InvalidArgumentException('زبان مقصد بسته ترجمه فعال نیست.');
    }
    $sourceCacheKey = $connectionKey . ':' . $id . ':' . (string) ($sourceRow['source_hash'] ?? '');
    if (!isset($sourceDocumentCache[$sourceCacheKey])) {
        // Cache by source revision so a changed SQL hash forces a fresh JSON read in a long-running worker.
        $sourceDocumentCache = [];
        $sourceDocumentCache[$sourceCacheKey] = cms_content_json_load($type, $id);
    }
    $loaded = $sourceDocumentCache[$sourceCacheKey];
    if ($loaded['document']['revision'] !== $source['revision']
        || !hash_equals($loaded['hash'], $source['sha256'])
        || !hash_equals((string) $sourceRow['source_hash'], $loaded['hash'])) {
        throw new DomainException('منبع فارسی پس از تهیه فایل ترجمه تغییر کرده است؛ خروجی جدید بگیرید.');
    }

    // Schema-3 packages created before segmenter_version was introduced used
    // the original collector. Keep that manifest stable for old deliveries.
    $segmenterVersion = ($package['schema'] ?? null) === 3
        ? (int) ($package['segmenter_version'] ?? 1) : 1;
    $expected = cms_multilingual_collect_segments($loaded['document']['content'], '', $segmenterVersion < 2);
    $expectedById = [];
    foreach ($expected as $segment) $expectedById[$segment['id']] = $segment;

    $deltaSegmentsOnly = ($package['schema'] ?? null) === 3 && ($package['delta_segments_only'] ?? null) === true;
    if ((!$deltaSegmentsOnly && count($package['segments']) !== count($expectedById))
        || count($package['segments']) > count($expectedById)) {
        throw new InvalidArgumentException('تعداد قطعه‌های فایل ترجمه با نسخه منبع برابر نیست (دریافتی: '
            . count($package['segments']) . '، مورد انتظار: ' . count($expectedById) . ').');
    }

    $seen = [];
    $translated = $loaded['document']['content'];
    foreach ($package['segments'] as $segment) {
        if (!is_array($segment)
            || !is_string($segment['id'] ?? null)
            || !is_string($segment['path'] ?? null)
            || !is_string($segment['translation'] ?? null)) {
            throw new InvalidArgumentException('ساختار یکی از قطعه‌های ترجمه معتبر نیست.');
        }
        $segmentId = $segment['id'];
        $segmentPath = $segment['path'];
        if (!isset($expectedById[$segmentId])) {
            throw new InvalidArgumentException('شناسه قطعه در نسخه منبع این سفارش وجود ندارد؛ content_id=' . $id . '; segment_id=' . $segmentId . '; path=' . $segmentPath);
        }
        if (isset($seen[$segmentId])) {
            throw new InvalidArgumentException('شناسه قطعه ترجمه تکراری است؛ content_id=' . $id . '; segment_id=' . $segmentId . '; path=' . $segmentPath);
        }
        if ($expectedById[$segmentId]['path'] !== $segmentPath) {
            throw new InvalidArgumentException('مسیر قطعه با نسخه منبع مطابقت ندارد؛ content_id=' . $id . '; segment_id=' . $segmentId . '; expected_path=' . (string) $expectedById[$segmentId]['path'] . '; received_path=' . $segmentPath);
        }
        if ($expectedById[$segmentId]['source'] !== ($segment['source'] ?? null)) {
            throw new InvalidArgumentException('متن مبدأ قطعه با نسخه ثبت‌شده مطابقت ندارد؛ content_id=' . $id . '; segment_id=' . $segmentId . '; path=' . $segmentPath);
        }
        if (trim($segment['translation']) === '' || strlen($segment['translation']) > 20000
            || preg_match('//u', $segment['translation']) !== 1) {
            throw new InvalidArgumentException('ترجمه قطعه خالی، بیش‌ازحد بلند یا UTF-8 نامعتبر است؛ content_id=' . $id . '; segment_id=' . $segmentId . '; path=' . $segmentPath);
        }
        $sourceText = (string) $expectedById[$segmentId]['source'];
        if (cms_multilingual_translation_is_source_copy($sourceText, $segment['translation'], $locale)) {
            throw new CmsMultilingualSourceCopyViolation('متن فارسی بدون ترجمه در قطعه باقی مانده است؛ content_id=' . $id . '; segment_id=' . $segmentId . '; path=' . $segmentPath);
        }
        if (!cms_multilingual_translation_preserves_protected_tokens($sourceText, $segment['translation'], $locale)) {
            throw new CmsMultilingualProtectedTokenViolation('مقدار یا ترتیب عددی، کد فنی، ساختار HTML یا پیوند در قطعه تغییر کرده است؛ content_id=' . $id . '; segment_id=' . $segmentId . '; path=' . $segmentPath);
        }
        $seen[$segmentId] = true;
        cms_multilingual_pointer_set($translated, $segmentPath, $segment['translation']);
    }

    foreach (['title', 'slug'] as $required) {
        if (!is_string($target[$required] ?? null) || trim($target[$required]) === '') {
            throw new InvalidArgumentException('عنوان و نامک زبان مقصد الزامی است.');
        }
    }
    if (!cms_multilingual_slug_is_valid($target['slug'])) {
        throw new InvalidArgumentException('نامک زبان مقصد معتبر نیست.');
    }
    $allowedMetadataFields = ['title', 'slug', 'excerpt', 'seo_title', 'seo_description', 'seo_keyword'];
    // Validate every populated target metadata value, not only fields listed in
    // metadata_segments. Existing approved memory and legacy bundles must not
    // bypass language or protected-token checks.
    foreach ($allowedMetadataFields as $field) {
        $sourceValue = is_string($source[$field] ?? null) ? $source[$field] : '';
        $targetValue = is_string($target[$field] ?? null) ? $target[$field] : '';
        if ($sourceValue !== '' && $targetValue !== '') {
            if (cms_multilingual_translation_is_source_copy($sourceValue, $targetValue, $locale)) {
                throw new CmsMultilingualTranslationContentViolation('فیلد metadata مقصد ترجمه نشده است: ' . $field);
            }
            if (!cms_multilingual_translation_preserves_protected_tokens($sourceValue, $targetValue, $locale)) {
                throw new CmsMultilingualProtectedTokenViolation('مقدار عددی یا نشانه فنی فیلد metadata تغییر کرده است: ' . $field);
            }
        }
    }
    if (($package['schema'] ?? null) === 3) {
        $seenMetadataFields = [];
        foreach ($package['metadata_segments'] as $metadataSegment) {
            $field = is_array($metadataSegment) && is_string($metadataSegment['field'] ?? null)
                ? $metadataSegment['field'] : '';
            $sourceValue = is_string($source[$field] ?? null) ? $source[$field] : null;
            if (!is_array($metadataSegment)
                || !in_array($field, $allowedMetadataFields, true)
                || isset($seenMetadataFields[$field])
                || ($metadataSegment['id'] ?? null) !== 'meta_' . $field
                || !is_string($metadataSegment['source'] ?? null)
                || $sourceValue === null
                || $metadataSegment['source'] !== $sourceValue
                || !is_string($metadataSegment['source_hash'] ?? null)
                || !hash_equals(hash('sha256', $sourceValue), $metadataSegment['source_hash'])
                || !is_string($target[$field] ?? null)
                || trim($target[$field]) === '') {
                throw new CmsMultilingualTranslationContentViolation('فیلد metadata ترجمه ناقص یا تکراری است: ' . $field);
            }
            if (cms_multilingual_translation_is_source_copy($sourceValue, $target[$field], $locale)) {
                throw new CmsMultilingualTranslationContentViolation('فیلد metadata هنوز به زبان مبدأ است: ' . $field);
            }
            if (!cms_multilingual_translation_preserves_protected_tokens($sourceValue, $target[$field], $locale)) {
                throw new CmsMultilingualProtectedTokenViolation('مقدار عددی یا نشانه فنی فیلد metadata تغییر کرده است: ' . $field);
            }
            $seenMetadataFields[$field] = true;
        }
    }

    if (($package['schema'] ?? null) !== 3) {
        foreach ($allowedMetadataFields as $field) {
            $sourceValue = $source[$field] ?? null;
            $targetValue = $target[$field] ?? null;
            if (is_string($sourceValue) && $sourceValue !== ''
                && is_string($targetValue) && $targetValue !== ''
                && !cms_multilingual_translation_preserves_protected_tokens($sourceValue, $targetValue, $locale)) {
                throw new CmsMultilingualProtectedTokenViolation('مقدار عددی یا نشانه فنی یکی از فیلدهای metadata تغییر کرده است: ' . $field);
            }
        }
    }

    $metadataLimits = [
        'title' => 360,
        'excerpt' => 1000,
        'category' => 190,
        'seo_title' => 360,
        'seo_description' => 500,
        'seo_keyword' => 255,
    ];
    foreach ($metadataLimits as $field => $limit) {
        if (isset($target[$field]) && (!is_string($target[$field])
            || strlen($target[$field]) > $limit
            || preg_match('//u', $target[$field]) !== 1)) {
            throw new InvalidArgumentException('طول یا قالب فراداده ترجمه معتبر نیست: ' . $field);
        }
    }

    $sourceCategoryQuery = $pdo->prepare(
        'SELECT c.id FROM content_item_categories r
         INNER JOIN content_categories c ON c.id = r.category_id
         INNER JOIN content_items i ON i.id = r.content_item_id
         WHERE i.public_id = :source_id ORDER BY c.id'
    );
    $sourceCategoryQuery->execute(['source_id' => $id]);
    $availableSourceCategoryIds = array_map('intval', $sourceCategoryQuery->fetchAll(PDO::FETCH_COLUMN));
    $sourceCategoryId = null;
    if (trim((string) ($target['category'] ?? '')) !== '') {
        $rawSourceCategoryId = $target['source_category_id'] ?? null;
        if ($rawSourceCategoryId === null && count($availableSourceCategoryIds) === 1) {
            $sourceCategoryId = $availableSourceCategoryIds[0];
        } elseif ((is_int($rawSourceCategoryId) || (is_string($rawSourceCategoryId) && preg_match('/\\A[1-9][0-9]{0,18}\\z/D', $rawSourceCategoryId) === 1))
            && in_array((int) $rawSourceCategoryId, $availableSourceCategoryIds, true)) {
            $sourceCategoryId = (int) $rawSourceCategoryId;
        } else {
            throw new InvalidArgumentException('برای دسته ترجمه‌شده باید شناسه یکی از دسته‌های مقاله فارسی در source_category_id مشخص شود.');
        }
    } elseif (isset($target['source_category_id']) && $target['source_category_id'] !== null) {
        throw new InvalidArgumentException('شناسه دسته منبع بدون دسته ترجمه‌شده مجاز نیست.');
    }

    return [
        'source_content_id' => $id,
        'content_type' => $type,
        'source_status' => (string) $sourceRow['status'],
        'locale' => $locale,
        'content' => $translated,
        'metadata' => [
            'title' => trim($target['title']),
            'slug' => $target['slug'],
            'excerpt' => trim((string) ($target['excerpt'] ?? '')),
            'category' => trim((string) ($target['category'] ?? '')),
            'source_category_id' => $sourceCategoryId,
            'seo_title' => trim((string) ($target['seo_title'] ?? '')),
            'seo_description' => trim((string) ($target['seo_description'] ?? '')),
            'seo_keyword' => trim((string) ($target['seo_keyword'] ?? '')),
        ],
        'source_revision' => $loaded['document']['revision'],
        'source_hash' => $loaded['hash'],
        'source_meta_hash' => $sourceMetaHash,
    ];
}

/** Return enabled locale definitions without loading any translated HTML. */
/** Seed the supported target-language choices without changing existing site settings. */
function cms_multilingual_seed_supported_languages(PDO $pdo): int
{
    $languages = [
        ['locale' => 'zh-CN', 'url_prefix' => 'zh', 'native_name' => '中文', 'english_name' => 'Chinese', 'direction' => 'ltr'],
        ['locale' => 'ar', 'url_prefix' => 'ar', 'native_name' => 'العربية', 'english_name' => 'Arabic', 'direction' => 'rtl'],
        ['locale' => 'fr-FR', 'url_prefix' => 'fr', 'native_name' => 'Français', 'english_name' => 'French', 'direction' => 'ltr'],
        ['locale' => 'en', 'url_prefix' => 'en', 'native_name' => 'English', 'english_name' => 'English', 'direction' => 'ltr'],
        ['locale' => 'ru-RU', 'url_prefix' => 'ru', 'native_name' => 'Русский', 'english_name' => 'Russian', 'direction' => 'ltr'],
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
             WHEN 'en' THEN 4 WHEN 'ru-RU' THEN 5 WHEN 'tr-TR' THEN 6
             ELSE 7
           END,
           native_name ASC"
    );
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}


/** Resolve the public URL prefix independently from the locale identifier. */
function cms_multilingual_language_prefix(PDO $pdo, string $locale): string
{
    if ($locale === 'fa-IR') return '';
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
    $oldBase = '/' . $prefix . '/articles/category/' . $oldSlug;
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
        && preg_match('/\A[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\z/uD', $slug) === 1;
}

/** Build the canonical public path: pages live at the locale root; articles retain /article/. */
function cms_multilingual_content_url_path(string $prefix, string $contentType, string $slug): string
{
    if (!in_array($contentType, ['page', 'article'], true) || !cms_multilingual_slug_is_valid($slug)
        || ($prefix !== '' && (strlen($prefix) > 35
            || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $prefix) !== 1))) {
        throw new InvalidArgumentException('مسیر محتوای چندزبانه معتبر نیست.');
    }
    $path = $prefix !== '' ? trim($prefix, '/') . '/' : '';
    if ($contentType === 'article') $path .= 'article/';
    return $path . rawurlencode($slug) . '/';
}

/** Verify every currently registered shared string has a valid approved translation. */
function cms_multilingual_shared_translations_complete(PDO $pdo, string $locale): bool
{
    if ($locale === 'fa-IR') return true;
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
            || trim((string) $row['translation']) === ''
            || cms_multilingual_translation_is_source_copy($value, (string) $row['translation'], $locale)
            || !cms_multilingual_translation_preserves_protected_tokens($value, (string) $row['translation'], $locale)) {
            return false;
        }
    }
    return true;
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
            'translation_pending' => 0,
            'translation_processing' => 0,
            'translation_failed' => 0,
            'build_pending' => 0,
            'build_processing' => 0,
            'build_failed' => 0,
        ];
    }
    if ($status === []) return $status;
    $translations = $pdo->query(
        "SELECT j.locale,
            SUM(j.status = 'pending') AS pending_count,
            SUM(j.status = 'processing') AS processing_count,
            SUM(j.status = 'failed') AS failed_count
         FROM mod_multilingual_translation_jobs j
         WHERE j.status IN ('pending','processing','failed')
           AND (j.source_content_id = " . $pdo->quote(CMS_MULTILINGUAL_SHARED_JOB_ID) . " OR EXISTS (
               SELECT 1 FROM content_items c
               WHERE c.public_id = j.source_content_id AND c.status = 'published'
                 AND c.source_hash = j.source_hash
           ))
         GROUP BY j.locale"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($translations as $row) {
        $locale = (string) $row['locale'];
        if (!isset($status[$locale])) continue;
        $status[$locale]['translation_pending'] = (int) $row['pending_count'];
        $status[$locale]['translation_processing'] = (int) $row['processing_count'];
        $status[$locale]['translation_failed'] = (int) $row['failed_count'];
    }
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

/** Promote a re-enabled locale only after all current translations and public-output jobs succeed. */
function cms_multilingual_finalize_locale_readiness(PDO $pdo): int
{
    if ($pdo->inTransaction()) throw new RuntimeException('نهایی‌سازی آمادگی زبان به اتصال بدون تراکنش نیاز دارد.');
    $locales = $pdo->query(
        'SELECT locale FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_source = 0 AND is_public_ready = 0 ORDER BY locale'
    )->fetchAll(PDO::FETCH_COLUMN);
    if ($locales === []) return 0;

    $outstandingTranslations = $pdo->prepare(
        "SELECT COUNT(*) FROM mod_multilingual_translation_jobs j
         WHERE j.locale = :locale AND j.status IN ('pending','processing','failed')
           AND (j.source_content_id = :shared_id OR EXISTS (
               SELECT 1 FROM content_items c
               WHERE c.public_id = j.source_content_id AND c.status = 'published'
                 AND c.source_hash = j.source_hash
           ))"
    );
    $missingEntries = $pdo->prepare(
        "SELECT COUNT(*) FROM content_items c
         LEFT JOIN mod_multilingual_entries e
           ON e.source_content_id = c.public_id AND e.locale = :locale
         WHERE c.status = 'published'
           AND (e.id IS NULL OR e.status <> 'published' OR COALESCE(e.equivalence_verified, 0) <> 1
                OR e.source_hash IS NULL OR e.source_hash <> c.source_hash
                OR e.source_meta_hash IS NULL
                OR e.source_meta_hash <> SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, ''), CHAR(31), COALESCE(c.seo_title, ''), CHAR(31), COALESCE(c.seo_description, ''), CHAR(31), COALESCE(c.seo_keyword, '')), 256))"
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
        $outstandingTranslations->execute(['locale' => $locale, 'shared_id' => CMS_MULTILINGUAL_SHARED_JOB_ID]);
        if ((int) $outstandingTranslations->fetchColumn() !== 0) continue;
        if (!cms_multilingual_shared_translations_complete($pdo, $locale)) continue;
        $missingEntries->execute(['locale' => $locale]);
        if ((int) $missingEntries->fetchColumn() !== 0) continue;
        $outstandingBuilds->execute(['locale' => $locale]);
        if ((int) $outstandingBuilds->fetchColumn() !== 0) continue;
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
    if ($pendingMap !== []) {
        $pendingJson = json_encode($pendingMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($pendingJson) > 1_048_576) throw new RuntimeException('نقشه زبان‌های در حال آماده‌سازی از اندازه مجاز عبور کرده است.');
        cms_multilingual_write_html($directory, 'locale-pending.html', $pendingJson);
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
    $locales['fa-IR'] = (string) $source['slug'];
    foreach ($translations as $translation) {
        if (!is_array($translation)) continue;
        $locale = $translation['locale'] ?? null;
        $slug = $translation['slug'] ?? null;
        if (!is_string($locale)
            || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
            || $locale === 'fa-IR'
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
        return cms_multilingual_write_html($directory, 'locale-home-map.html', $json);
    } catch (Throwable $exception) {
        try {
            cms_multilingual_invalidate_homepage_map();
        } catch (Throwable $cleanupException) {
            error_log('Multilingual homepage map invalidation failed: ' . $cleanupException->getMessage());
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
        || $locale === 'fa-IR') {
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
            'DELETE FROM mod_multilingual_translation_jobs WHERE locale = :locale',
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
    cms_multilingual_queue_all_switcher_rebuilds($pdo, 'language-deleted');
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
        || $locale === 'fa-IR') {
        throw new InvalidArgumentException('زبان مقصد برای پاک‌سازی خروجی معتبر نیست.');
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $publishedRoot = $root . DIRECTORY_SEPARATOR . 'published';
    if (is_link($publishedRoot)) throw new RuntimeException('ریشه خروجی عمومی symlink است.');
    if (!is_dir($publishedRoot)) return;
    $localeDirectory = $publishedRoot . DIRECTORY_SEPARATOR . $locale;
    if (is_link($localeDirectory)) throw new RuntimeException('پوشه خروجی زبان symlink است.');
    cms_multilingual_remove_tree($localeDirectory, $publishedRoot);
}

/** Validate and persist an optional target locale; disabling hides output but preserves all translation data. */
/** Validate and persist an optional target locale; the Persian source locale cannot be disabled. */
function cms_multilingual_save_language(PDO $pdo, array $input): void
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
        || $locale === 'fa-IR' || strtolower($locale) === 'api'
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
    $statement = $pdo->prepare(
        'INSERT INTO mod_multilingual_languages (locale, url_prefix, native_name, english_name, direction, robots, is_source, is_enabled)
         VALUES (:locale, :url_prefix, :native_name, :english_name, :direction, :robots, 0, :enabled)
         ON DUPLICATE KEY UPDATE url_prefix = VALUES(url_prefix), native_name = VALUES(native_name),
            english_name = VALUES(english_name), direction = VALUES(direction), robots = VALUES(robots),
            is_enabled = VALUES(is_enabled), is_source = 0'
    );
    $statement->execute([
        'locale' => $locale,
        'url_prefix' => $urlPrefix,
        'native_name' => trim($native),
        'english_name' => trim($english),
        'direction' => $direction,
        'robots' => $robots,
        'enabled' => $enabled ? 1 : 0,
    ]);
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
        $pdo->prepare(
            "UPDATE mod_multilingual_translation_jobs
             SET status = 'cancelled', updated_at = CURRENT_TIMESTAMP
             WHERE locale = :locale AND status IN ('pending','processing','failed')"
        )->execute(['locale' => $locale]);
        // Disabled locales must not retain queued public-output rebuilds.
        // Re-enabling the locale schedules a fresh, complete rebuild.
        $pdo->prepare('DELETE FROM mod_multilingual_build_queue WHERE locale = :locale')
            ->execute(['locale' => $locale]);
        cms_multilingual_remove_locale_outputs($locale);
    }
    cms_multilingual_queue_source_chrome($pdo);
    cms_multilingual_queue_all_switcher_rebuilds($pdo);
    if ($enabled && ($wasEnabled === false || $wasEnabled === '0' || $wasEnabled === 0 || $wasEnabled === null)) {
        cms_multilingual_queue_locale_refresh($pdo, $locale);
        cms_multilingual_queue_locale_url_rebuild($pdo, $locale);
    } elseif ($enabled && (($oldPrefix !== null && $oldPrefix !== $urlPrefix) || $settingsChanged)) {
        cms_multilingual_build_shared_chrome($pdo, $locale, true);
        cms_multilingual_queue_locale_url_rebuild($pdo, $locale);
    }
}

/** Save robots policy for the immutable Persian source locale. */
function cms_multilingual_save_source_robots(PDO $pdo, string $robots): void
{
    if (!in_array($robots, ['index,follow', 'index,nofollow', 'noindex,follow', 'noindex,nofollow'], true)) {
        throw new InvalidArgumentException('تنظیم robots زبان فارسی معتبر نیست.');
    }
    $update = $pdo->prepare(
        "UPDATE mod_multilingual_languages SET robots = :robots WHERE locale = 'fa-IR' AND is_source = 1"
    );
    $update->execute(['robots' => $robots]);
    if ($update->rowCount() === 0) {
        $current = $pdo->query("SELECT robots FROM mod_multilingual_languages WHERE locale = 'fa-IR' AND is_source = 1")->fetchColumn();
        if (!is_string($current)) throw new RuntimeException('تنظیم زبان مبدأ پیدا نشد.');
        if ($current !== $robots) throw new RuntimeException('تنظیم robots زبان مبدأ ذخیره نشد.');
    }
    $sourceQueue = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'entry', public_id, 'fa-IR', 'robots-changed', 'pending'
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
    if ($entry['status'] === 'published') {
        $enabled = $pdo->prepare('SELECT is_enabled FROM mod_multilingual_languages WHERE locale = :locale LIMIT 1');
        $enabled->execute(['locale' => $locale]);
        if ((int) $enabled->fetchColumn() === 1 && !cms_multilingual_rebuild_published_entry($pdo, $entry)) {
            throw new RuntimeException('بازسازی خروجی ترجمه پس از تغییر robots انجام نشد.');
        }
    }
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

function cms_multilingual_export_shared(PDO $pdo, string $targetLocale): array
{
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $targetLocale) !== 1
        || $targetLocale === 'fa-IR') {
        throw new InvalidArgumentException('زبان مقصد معتبر نیست.');
    }
    $enabledLocale = $pdo->prepare(
        'SELECT 1 FROM mod_multilingual_languages
         WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 LIMIT 1'
    );
    $enabledLocale->execute(['locale' => $targetLocale]);
    if ($enabledLocale->fetchColumn() === false) throw new InvalidArgumentException('زبان مقصد فعال نیست.');
    $segments = [];
    foreach (cms_multilingual_shared_sources($pdo) as $item) {
        $segments[] = [
            'id' => 'sh_' . substr(hash('sha256', $item['key']), 0, 20),
            'key' => $item['key'],
            'source' => $item['source'],
            'source_hash' => hash('sha256', $item['source']),
            'translation' => '',
        ];
    }
    return [
        'format' => 'kaveh-shared-translation-package',
        'schema' => 1,
        'source_locale' => 'fa-IR',
        'target_locale' => $targetLocale,
        'segments' => $segments,
        'instructions' => [
            'Translate each shared segment exactly once for this locale.',
            'Preserve every id, key and source_hash.',
            'These strings are shared by all pages; do not create page-specific copies.',
            'Read the brand_reference entrypoint and the documents listed in brand_reference.documents attached to this bundle before translating company or brand names. Use only its approved public brand and company-name forms; do not invent an unconfirmed English or Arabic legal name or leave Persian source copy in non-Persian output.',
            'Follow product terminology in the active site brand_reference. Keep distinct products, materials and applications separate; never conflate one product type with another.',
            'Preserve all technical abbreviations, product codes and Latin tokens found in the source or brand_reference exactly; keep them separate from RTL-script letters with spaces.',
            'Translate each shared segment exactly once: do not omit, duplicate, merge, split, reorder, or invent IDs or keys. Return one non-empty translation per input segment.',
            'Preserve numeric values and order exactly while using target-locale digits (English ASCII digits; Arabic preserves the exact source digit glyphs). Translate unit names naturally but preserve each physical dimension and scale; percent signs may use the target locale convention.',
            'Before returning, verify one-to-one ID/key coverage, absence of duplicate translations, exact preservation of protected Latin tokens, and unchanged source_hash values and package structure. If uncertain, flag the exact key rather than guessing.'
        ],
    ];
}

/** Import reusable site chrome translations; stale or unknown source strings are rejected. */
function cms_multilingual_import_shared(PDO $pdo, array $package, bool $deferBuild = false): int
{
    if (($package['format'] ?? null) !== 'kaveh-shared-translation-package'
        || ($package['schema'] ?? null) !== 1
        || ($package['source_locale'] ?? null) !== 'fa-IR'
        || !is_string($package['target_locale'] ?? null)
        || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $package['target_locale']) !== 1
        || $package['target_locale'] === 'fa-IR'
        || !is_array($package['segments'] ?? null)
        || !array_is_list($package['segments'])) {
        throw new InvalidArgumentException('ساختار بسته ترجمه اجزای مشترک معتبر نیست.');
    }
    $locale = $package['target_locale'];
    $enabled = $pdo->prepare('SELECT 1 FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 AND is_source = 0');
    $enabled->execute(['locale' => $locale]);
    if ($enabled->fetchColumn() === false) {
        throw new InvalidArgumentException('زبان مقصد فعال نیست.');
    }
    $current = [];
    foreach (cms_multilingual_shared_sources($pdo) as $item) $current[$item['key']] = $item['source'];
    if (count($package['segments']) > count($current)) {
        throw new RuntimeException('تعداد اجزای بسته مشترک معتبر نیست.');
    }
    $validated = [];
    $seen = [];
    foreach ($package['segments'] as $segment) {
        if (!is_array($segment)
            || !is_string($segment['key'] ?? null)
            || !is_string($segment['id'] ?? null)
            || !is_string($segment['source'] ?? null)
            || !is_string($segment['source_hash'] ?? null)
            || !is_string($segment['translation'] ?? null)
            || !isset($current[$segment['key']])
            || isset($seen[$segment['key']])) {
            throw new CmsMultilingualTranslationContentViolation('قطعه مشترک ناقص یا تکراری است: ' . (is_array($segment) && is_string($segment['key'] ?? null) ? $segment['key'] : 'unknown'));
        }
        if ($current[$segment['key']] !== $segment['source']
            || !hash_equals(hash('sha256', $current[$segment['key']]), $segment['source_hash'])
            || $segment['id'] !== 'sh_' . substr(hash('sha256', $segment['key']), 0, 20)) {
            throw new CmsMultilingualTranslationContentViolation('قطعه مشترک با نسخه فعلی منبع تطبیق ندارد: ' . $segment['key']);
        }
        if (trim($segment['translation']) === '' || strlen($segment['translation']) > 2000
            || preg_match('//u', $segment['translation']) !== 1) {
            throw new CmsMultilingualTranslationContentViolation('ترجمه قطعه مشترک ناقص یا نامعتبر است: ' . $segment['key']);
        }
        if (cms_multilingual_translation_is_source_copy($segment['source'], $segment['translation'], $locale)
            || !cms_multilingual_target_translation_is_valid($segment['translation'], $locale)) {
            throw new CmsMultilingualTranslationContentViolation('ترجمه قطعه مشترک هنوز با زبان مقصد سازگار نیست: ' . $segment['key']);
        }
        if (!cms_multilingual_translation_preserves_protected_tokens($segment['source'], $segment['translation'], $locale)) {
            throw new CmsMultilingualProtectedTokenViolation('نشانه فنی یا عددی قطعه مشترک تغییر کرده است: ' . $segment['key']);
        }
        $seen[$segment['key']] = true;
        $validated[] = $segment;
    }
    if ($pdo->inTransaction()) throw new RuntimeException('ورود ترجمه مشترک به اتصال بدون تراکنش نیاز دارد.');
    $pdo->beginTransaction();
    try {
        // Recheck and lock the locale row inside the write transaction. A concurrent
        // language-disable operation must not race this import into an inactive locale.
        $lockEnabledLocale = $pdo->prepare(
            'SELECT 1 FROM mod_multilingual_languages
             WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 FOR UPDATE'
        );
        $lockEnabledLocale->execute(['locale' => $locale]);
        if ($lockEnabledLocale->fetchColumn() === false) {
            throw new InvalidArgumentException('زبان مقصد هنگام ورود ترجمه غیرفعال شده است.');
        }
        $upsert = $pdo->prepare(
            "INSERT INTO mod_multilingual_shared (component_key, locale, source_hash, translation, status)
             VALUES (:component_key, :locale, :source_hash, :translation, 'approved')
             ON DUPLICATE KEY UPDATE source_hash = VALUES(source_hash),
                translation = VALUES(translation), status = 'approved'"
        );
        foreach ($validated as $segment) {
            $upsert->execute([
                'component_key' => $segment['key'],
                'locale' => $locale,
                'source_hash' => $segment['source_hash'],
                'translation' => trim($segment['translation']),
            ]);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
    if (!$deferBuild) {
        $chromeResult = cms_multilingual_build_shared_chrome($pdo, $locale, true);
        if (!is_array($chromeResult) || ($chromeResult['status'] ?? '') !== 'needs_translation') {
            try {
                cms_multilingual_build_archive($pdo, $locale);
            } catch (DomainException $archiveError) {
                error_log('Multilingual archive rebuild deferred for ' . $locale . ': ' . substr($archiveError->getMessage(), 0, 500));
            }
        }
    }
    return count($seen);
}

/** Queue all currently known translations for a safe, bounded background rebuild. */
/**
 * Queue only missing or stale Persian HTML artifacts. Unlike the full locale
 * reconciliation, this bounded path avoids per-entry translated-locale lookups
 * on every two-minute worker tick.
 */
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
    $insert = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('entry', :target_key, 'fa-IR', 'source-html-backfill', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending',
             attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $queued = 0;
    foreach ($rows as $row) {
        $relative = 'published/fa-IR/' . $row['content_type'] . '/' . $row['slug'] . '/index.html';
        $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $fileHash = !is_link($absolute) && is_file($absolute) ? hash_file('sha256', $absolute) : false;
        $valid = is_string($row['output_source_hash'] ?? null)
            && hash_equals((string) $row['source_hash'], (string) $row['output_source_hash'])
            && is_string($row['html_path'] ?? null)
            && hash_equals($relative, (string) $row['html_path'])
            && is_string($row['html_hash'] ?? null)
            && is_string($fileHash)
            && hash_equals((string) $row['html_hash'], $fileHash);
        if ($valid) continue;
        $insert->execute(['target_key' => (string) $row['public_id']]);
        $queued += $insert->rowCount() > 0 ? 1 : 0;
    }

    $articleHashes = $pdo->query(
        "SELECT source_hash FROM content_items
         WHERE content_type = 'article' AND status = 'published'
         ORDER BY published_at DESC, id DESC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $archiveHash = hash('sha256', implode('|', $articleHashes));
    $archiveQuery = $pdo->prepare(
        "SELECT source_hash, html_path, html_hash FROM mod_multilingual_source_outputs
         WHERE output_key = 'site:home' LIMIT 1"
    );
    $archiveQuery->execute();
    $archive = $archiveQuery->fetch(PDO::FETCH_ASSOC);
    $archiveRelative = 'published/fa-IR/index.html';
    $archiveAbsolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $archiveRelative);
    $archiveFileHash = !is_link($archiveAbsolute) && is_file($archiveAbsolute)
        ? hash_file('sha256', $archiveAbsolute) : false;
    $archiveValid = is_array($archive)
        && is_string($archive['source_hash'] ?? null)
        && hash_equals($archiveHash, (string) $archive['source_hash'])
        && is_string($archive['html_path'] ?? null)
        && hash_equals($archiveRelative, (string) $archive['html_path'])
        && is_string($archive['html_hash'] ?? null)
        && is_string($archiveFileHash)
        && hash_equals((string) $archive['html_hash'], $archiveFileHash);
    if (!$archiveValid) {
        $queueArchive = $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
             VALUES ('site', 'source-chrome', 'fa-IR', 'source-html-backfill', 'pending')
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending',
                 attempts = 0, updated_at = CURRENT_TIMESTAMP"
        );
        $queueArchive->execute();
        $queued += $queueArchive->rowCount() > 0 ? 1 : 0;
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
        $relative = 'published/fa-IR/' . $sourceRow['content_type'] . '/' . $sourceRow['slug'] . '/index.html';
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
                'locale' => 'fa-IR',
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
    $sourceArchiveHash = hash('sha256', implode('|', $sourceArticles));
    $archiveOutputLookup = $pdo->prepare(
        "SELECT source_hash, html_path, html_hash FROM mod_multilingual_source_outputs
         WHERE output_key = 'site:home' LIMIT 1"
    );
    $archiveOutputLookup->execute();
    $storedArchive = $archiveOutputLookup->fetch(PDO::FETCH_ASSOC);
    $sourceArchiveRelative = 'published/fa-IR/index.html';
    $sourceArchiveFile = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourceArchiveRelative);
    $sourceArchiveFileHash = !is_link($sourceArchiveFile) && is_file($sourceArchiveFile)
        ? hash_file('sha256', $sourceArchiveFile) : false;
    $sourceArchiveOutdated = !is_array($storedArchive)
        || !hash_equals((string) $storedArchive['source_hash'], $sourceArchiveHash)
        || !hash_equals((string) $storedArchive['html_path'], $sourceArchiveRelative)
        || !is_string($sourceArchiveFileHash)
        || !hash_equals((string) $storedArchive['html_hash'], $sourceArchiveFileHash);
    if ($force || $sourceArchiveOutdated) {
        $insert->execute([
            'target_type' => 'site',
            'target_key' => 'source-chrome',
            'locale' => 'fa-IR',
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
        $output = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $entry['locale']
            . DIRECTORY_SEPARATOR . $entry['content_type'] . DIRECTORY_SEPARATOR . $entry['slug']
            . DIRECTORY_SEPARATOR . 'index.html';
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
            . DIRECTORY_SEPARATOR . 'articles' . DIRECTORY_SEPARATOR . 'index.html';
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
    string $htmlHash
): void {
    if (preg_match('/\\A[a-z0-9:-]{1,190}\\z/D', $outputKey) !== 1
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $sourceHash) !== 1
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $htmlHash) !== 1
        || preg_match('/\\Apublished\\/fa-IR\\/(?:page|article)\\/[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\\/index\\.html\\z/uD', $relativePath) !== 1
            && $relativePath !== 'published/fa-IR/index.html') {
        throw new InvalidArgumentException('فراداده خروجی فارسی معتبر نیست.');
    }
    $statement = $pdo->prepare(
        'INSERT INTO mod_multilingual_source_outputs
            (output_key, source_content_id, source_hash, html_path, html_hash)
         VALUES (:output_key, :source_content_id, :source_hash, :html_path, :html_hash)
         ON DUPLICATE KEY UPDATE source_content_id = VALUES(source_content_id),
            source_hash = VALUES(source_hash), html_path = VALUES(html_path), html_hash = VALUES(html_hash)'
    );
    $statement->execute([
        'output_key' => $outputKey,
        'source_content_id' => $sourceId,
        'source_hash' => $sourceHash,
        'html_path' => $relativePath,
        'html_hash' => $htmlHash,
    ]);
}

/** Save a validated translation as an HTML fragment and index only its metadata in SQL. */
function cms_multilingual_import_and_store(PDO $pdo, array $package): array
{
    $result = cms_multilingual_import_package($pdo, $package);
    if (($result['source_status'] ?? null) !== 'published') {
        throw new DomainException('محتوای منبع هنگام ورود بسته دیگر منتشرشده نیست.');
    }
    $enabled = $pdo->prepare(
        'SELECT direction FROM mod_multilingual_languages
         WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 LIMIT 1'
    );
    $enabled->execute(['locale' => $result['locale']]);
    $language = $enabled->fetch(PDO::FETCH_ASSOC);
    if (!is_array($language)) throw new InvalidArgumentException('زبان مقصد فعال نیست.');

    if ($pdo->inTransaction()) {
        throw new RuntimeException('ورود ترجمه به اتصال بدون تراکنش نیاز دارد.');
    }

    $categorySlug = null;
    $previousCategorySlug = null;
    $changedCategoryId = null;
    if ($result['metadata']['category'] !== '') {
        $categorySlug = $package['target']['category_slug'] ?? '';
        if (!is_string($categorySlug)
            || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $categorySlug) !== 1
            || strlen($categorySlug) > 190) {
            throw new InvalidArgumentException('برای دسته ترجمه‌شده، نامک لاتین معتبر لازم است.');
        }
    }

    $oldEntryQuery = $pdo->prepare(
        'SELECT pending_body_html_path FROM mod_multilingual_entries
         WHERE source_content_id = :source_id AND locale = :locale LIMIT 1'
    );
    $oldEntryQuery->execute([
        'source_id' => $result['source_content_id'],
        'locale' => $result['locale'],
    ]);
    $oldEntry = $oldEntryQuery->fetch(PDO::FETCH_ASSOC);

    // Reconstruct the complete translated document from the current source,
    // the approved segment memory and only the incoming delta segments.
    $sourceLoaded = cms_content_json_load($result['content_type'], $result['source_content_id']);
    $currentSourceSegments = cms_multilingual_collect_segments($sourceLoaded['document']['content']);
    $memoryRead = $pdo->prepare(
        "SELECT segment_id, path, source_hash, source_text, translation, status
         FROM mod_multilingual_segment_memory
         WHERE source_content_id = :source_id AND locale = :locale"
    );
    $memoryRead->execute([
        'source_id' => $result['source_content_id'],
        'locale' => $result['locale'],
    ]);
    $storedSegmentMemory = $memoryRead->fetchAll(PDO::FETCH_ASSOC);
    $storedBodyMemory = array_values(array_filter(
        $storedSegmentMemory,
        static fn (array $row): bool => !str_starts_with((string) ($row['segment_id'] ?? ''), 'meta_')
    ));
    $mergedContent = cms_multilingual_apply_segment_memory(
        $sourceLoaded['document']['content'],
        $currentSourceSegments,
        $storedBodyMemory,
        $result['locale']
    );
    foreach (($package['segments'] ?? []) as $incomingSegment) {
        cms_multilingual_pointer_set(
            $mergedContent,
            (string) $incomingSegment['path'],
            (string) $incomingSegment['translation']
        );
    }
    cms_multilingual_assert_complete_target_segments(
        $currentSourceSegments,
        $sourceLoaded['document']['content'],
        $mergedContent,
        $result['locale'],
        (string) $result['source_content_id']
    );
    $result['content'] = $mergedContent;

    $html = cms_content_render_document($result['content']);
    cms_multilingual_assert_target_html_localized($html, $result['locale']);
    $privateRoot = realpath(CMS_PRIVATE_PATH);
    if ($privateRoot === false) throw new RuntimeException('فضای خصوصی در دسترس نیست.');
    $directory = cms_multilingual_ensure_directory(
        $privateRoot,
        ['modules', 'multilingual', 'translations', $result['locale'], $result['content_type']]
    );
    $htmlHash = hash('sha256', $html);
    // Private staging filenames must remain ASCII-safe even when the translated slug uses Arabic or another Unicode script.
    $filename = 'translation-' . substr($htmlHash, 0, 20) . '-' . bin2hex(random_bytes(4)) . '.html';
    $path = cms_multilingual_write_html($directory, $filename, $html);
    $relative = 'modules/multilingual/translations/' . $result['locale'] . '/' . $result['content_type'] . '/' . $filename;

    try {
        $pdo->beginTransaction();
        // Serialize translation import with source deletion/publication changes.
        // If deletion acquired the source row lock first, this import must abort.
        $lockedSource = $pdo->prepare(
            'SELECT source_hash, status, title, slug, excerpt, seo_title, seo_description, seo_keyword FROM content_items WHERE public_id = :id FOR UPDATE'
        );
        $lockedSource->execute(['id' => $result['source_content_id']]);
        $lockedSourceRow = $lockedSource->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedSourceRow) || $lockedSourceRow['status'] !== 'published') {
            throw new DomainException('محتوای منبع هنگام ذخیره ترجمه دیگر منتشرشده یا در دسترس نیست.');
        }
        if (!cms_multilingual_content_seo_ready($lockedSourceRow)) {
            throw new RuntimeException('ذخیره ترجمه تا تکمیل عنوان سئو، توضیحات متا و کلمه کلیدی اصلی متوقف شد.');
        }
        if (!is_string($lockedSourceRow['source_hash'])
            || !hash_equals((string) $result['source_hash'], $lockedSourceRow['source_hash'])
            || !hash_equals((string) $result['source_meta_hash'], cms_multilingual_source_metadata_hash($lockedSourceRow))) {
            throw new DomainException('محتوا یا فراداده منبع هنگام ذخیره ترجمه تغییر کرده است؛ سفارش جدید لازم است.');
        }
        $memoryWrite = $pdo->prepare(
            "INSERT INTO mod_multilingual_segment_memory
                (source_content_id, locale, segment_id, path, field_name, source_hash,
                 source_text, translation, status, source_revision)
             VALUES
                (:source_id, :locale, :segment_id, :path, :field_name, :source_hash,
                 :source_text, :translation, 'approved', :source_revision)
             ON DUPLICATE KEY UPDATE path = VALUES(path), field_name = VALUES(field_name),
                source_hash = VALUES(source_hash), source_text = VALUES(source_text),
                translation = VALUES(translation), status = 'approved',
                source_revision = VALUES(source_revision), updated_at = CURRENT_TIMESTAMP"
        );
        foreach (($package['segments'] ?? []) as $incomingSegment) {
            $memoryWrite->execute([
                'source_id' => $result['source_content_id'],
                'locale' => $result['locale'],
                'segment_id' => $incomingSegment['id'],
                'path' => $incomingSegment['path'],
                'field_name' => cms_multilingual_segment_field_name($incomingSegment['path']),
                'source_hash' => hash('sha256', $incomingSegment['source']),
                'source_text' => $incomingSegment['source'],
                'translation' => $incomingSegment['translation'],
                'source_revision' => $result['source_revision'],
            ]);
        }
        $metadataToStore = ($package['schema'] ?? null) === 3
            ? array_map(static fn (array $item): string => (string) $item['field'], $package['metadata_segments'])
            : ['title', 'slug', 'excerpt', 'seo_title', 'seo_description', 'seo_keyword'];
        foreach ($metadataToStore as $field) {
            $sourceValue = (string) ($package['source'][$field] ?? '');
            $translationValue = (string) ($package['target'][$field] ?? '');
            if ($sourceValue === '' || $translationValue === '') continue;
            $memoryWrite->execute([
                'source_id' => $result['source_content_id'],
                'locale' => $result['locale'],
                'segment_id' => 'meta_' . $field,
                'path' => '@metadata/' . $field,
                'field_name' => 'meta:' . $field,
                'source_hash' => hash('sha256', $sourceValue),
                'source_text' => $sourceValue,
                'translation' => $translationValue,
                'source_revision' => $result['source_revision'],
            ]);
        }
        $categoryId = null;
        if ($categorySlug !== null) {
            $mappedCategory = $pdo->prepare(
                'SELECT id FROM mod_multilingual_categories
                 WHERE locale = :locale AND source_category_id = :source_category_id LIMIT 1 FOR UPDATE'
            );
            $mappedCategory->execute([
                'locale' => $result['locale'],
                'source_category_id' => $result['metadata']['source_category_id'],
            ]);
            $mappedCategoryId = $mappedCategory->fetchColumn();
            if ($mappedCategoryId !== false) {
                $changedCategoryId = (int) $mappedCategoryId;
                $oldCategorySlug = $pdo->prepare('SELECT slug FROM mod_multilingual_categories WHERE id = :id LIMIT 1');
                $oldCategorySlug->execute(['id' => $changedCategoryId]);
                $previousCategorySlug = $oldCategorySlug->fetchColumn();
                $categoryUpdate = $pdo->prepare(
                    'UPDATE mod_multilingual_categories SET name = :name, slug = :slug WHERE id = :id'
                );
                $categoryUpdate->execute([
                    'name' => $result['metadata']['category'],
                    'slug' => $categorySlug,
                    'id' => $changedCategoryId,
                ]);
            } else {
                $slugCategory = $pdo->prepare(
                    'SELECT id, source_category_id FROM mod_multilingual_categories
                     WHERE locale = :locale AND slug = :slug LIMIT 1 FOR UPDATE'
                );
                $slugCategory->execute(['locale' => $result['locale'], 'slug' => $categorySlug]);
                $slugCategoryRow = $slugCategory->fetch(PDO::FETCH_ASSOC);
                if (is_array($slugCategoryRow)) {
                    if ($slugCategoryRow['source_category_id'] !== null
                        && (int) $slugCategoryRow['source_category_id'] !== (int) $result['metadata']['source_category_id']) {
                        throw new RuntimeException('نامک دسته مقصد قبلاً به دسته اصلی دیگری متصل شده است.');
                    }
                    $categoryUpdate = $pdo->prepare(
                        'UPDATE mod_multilingual_categories
                         SET source_category_id = :source_category_id, name = :name WHERE id = :id'
                    );
                    $categoryUpdate->execute([
                        'source_category_id' => $result['metadata']['source_category_id'],
                        'name' => $result['metadata']['category'],
                        'id' => (int) $slugCategoryRow['id'],
                    ]);
                } else {
                    $categoryInsert = $pdo->prepare(
                        'INSERT INTO mod_multilingual_categories (locale, source_category_id, name, slug)
                         VALUES (:locale, :source_category_id, :name, :slug)'
                    );
                    $categoryInsert->execute([
                        'locale' => $result['locale'],
                        'source_category_id' => $result['metadata']['source_category_id'],
                        'name' => $result['metadata']['category'],
                        'slug' => $categorySlug,
                    ]);
                }
            }
            $findCategory = $pdo->prepare(
                'SELECT id FROM mod_multilingual_categories WHERE locale = :locale AND slug = :slug'
            );
            $findCategory->execute(['locale' => $result['locale'], 'slug' => $categorySlug]);
            $categoryId = (int) $findCategory->fetchColumn();
        }

        $statement = $pdo->prepare(
            "INSERT INTO mod_multilingual_entries
                (source_content_id, content_type, locale, slug, title, source_revision, source_hash, status,
                 pending_category_id, pending_slug, pending_title, pending_excerpt,
                 pending_body_html_path, pending_body_html_hash, pending_source_revision,
                 pending_source_hash, pending_source_meta_hash, pending_seo_title, pending_seo_description, pending_seo_keyword)
             VALUES
                (:source_content_id, :content_type, :locale, :slug, :title, :source_revision, :source_hash, 'review',
                 :category_id, :pending_slug, :pending_title, :excerpt, :body_html_path, :body_html_hash,
                   :pending_source_revision, :pending_source_hash, :source_meta_hash, :seo_title, :seo_description, :seo_keyword)
             ON DUPLICATE KEY UPDATE
                pending_category_id = VALUES(pending_category_id),
                pending_slug = VALUES(pending_slug),
                pending_title = VALUES(pending_title),
                pending_excerpt = VALUES(pending_excerpt),
                pending_body_html_path = VALUES(pending_body_html_path),
                pending_body_html_hash = VALUES(pending_body_html_hash),
                pending_source_revision = VALUES(pending_source_revision),
                pending_source_hash = VALUES(pending_source_hash),
                pending_source_meta_hash = VALUES(pending_source_meta_hash),
                pending_seo_title = VALUES(pending_seo_title),
                pending_seo_description = VALUES(pending_seo_description),
                pending_seo_keyword = VALUES(pending_seo_keyword)"
        );
        $statement->execute([
            'source_content_id' => $result['source_content_id'],
            'content_type' => $result['content_type'],
            'locale' => $result['locale'],
            'category_id' => $categoryId,
            'slug' => $result['metadata']['slug'],
            'title' => $result['metadata']['title'],
            'pending_slug' => $result['metadata']['slug'],
            'pending_title' => $result['metadata']['title'],
            'excerpt' => $result['metadata']['excerpt'] !== '' ? $result['metadata']['excerpt'] : null,
            'body_html_path' => $relative,
            'body_html_hash' => $htmlHash,
            'source_revision' => $result['source_revision'],
            'source_hash' => $result['source_hash'],
            'pending_source_revision' => $result['source_revision'],
            'pending_source_hash' => $result['source_hash'],
            'source_meta_hash' => $result['source_meta_hash'],
            'seo_title' => $result['metadata']['seo_title'] !== '' ? $result['metadata']['seo_title'] : null,
            'seo_description' => $result['metadata']['seo_description'] !== '' ? $result['metadata']['seo_description'] : null,
            'seo_keyword' => $result['metadata']['seo_keyword'] !== '' ? $result['metadata']['seo_keyword'] : null,
        ]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!is_link($path) && is_file($path)) @unlink($path);
        throw $exception;
    }

    if (is_int($changedCategoryId) && is_string($previousCategorySlug)
        && $previousCategorySlug !== $categorySlug) {
        cms_multilingual_record_category_slug_change(
            $pdo, $result['locale'], $changedCategoryId, $previousCategorySlug, (string) $categorySlug
        );
    }

    // Only discard a superseded unpublished candidate. The active published
    // body and HTML remain untouched until the replacement is fully published.
    if (is_array($oldEntry)) {
        $oldPendingPath = (string) ($oldEntry['pending_body_html_path'] ?? '');
        if ($oldPendingPath !== '' && $oldPendingPath !== $relative
            && preg_match('/\\A(?:modules\\/multilingual\\/)?translations\\/' . preg_quote($result['locale'], '/') . '\\/' . preg_quote($result['content_type'], '/') . '\\/[\p{L}\p{M}\p{N}\x{200C}-]+\\.html\\z/uD', $oldPendingPath) === 1) {
            $oldPendingFile = $privateRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldPendingPath);
            if (!is_link($oldPendingFile) && is_file($oldPendingFile)
                && cms_multilingual_path_within(realpath($oldPendingFile) ?: '', $privateRoot)) @unlink($oldPendingFile);
        }
    }

    return [
        'source_content_id' => $result['source_content_id'],
        'locale' => $result['locale'],
        'title' => $result['metadata']['title'],
        'status' => 'review',
        'pending_body_html_path' => $relative,
        'body_html_hash' => $htmlHash,
    ];
}

/** Return one reusable UI translation only while its Persian source hash still matches. */
function cms_multilingual_shared_value(PDO $pdo, string $locale, string $key, string $source): string
{
    if ($locale === 'fa-IR') return $source;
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
    $configPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'config.php';
    if (!is_link($configPath) && is_file($configPath) && is_readable($configPath)) {
        $config = require $configPath;
        if (is_array($config) && is_string($config['site_origin'] ?? null)) {
            $origin = trim($config['site_origin']);
        }
    }
    if ($origin === '' && isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
        $scheme = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
        $origin = $scheme . '://' . $_SERVER['HTTP_HOST'];
    }
    if ($origin === '') return $cached = '';
    $origin = rtrim($origin, '/');
    $parts = parse_url($origin);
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
    if (!$force && isset($built[$locale])) return $built[$locale];
    require_once dirname(__DIR__, 2) . '/app/settings_repository.php';
    require_once dirname(__DIR__, 2) . '/app/menu_repository.php';
    require_once dirname(__DIR__, 2) . '/app/content_renderer.php';
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1) {
        throw new InvalidArgumentException('زبان اجزای مشترک معتبر نیست.');
    }
    $settings = cms_settings_repository_get($pdo);
    $basePath = cms_multilingual_base_path();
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
    ?array $archiveContext = null
): string {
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
    $basePath = cms_multilingual_base_path();
    $urlPrefix = cms_multilingual_language_prefix($pdo, $locale);
    $isSelectedHomepage = false;
    if ($sourceId !== '' && $contentType === 'page') {
        $homepageSource = $pdo->query(
            "SELECT c.public_id FROM site_settings s
             INNER JOIN content_items c ON c.id = s.homepage_page_id
             WHERE s.id = 1 AND c.content_type = 'page' AND c.status = 'published' LIMIT 1"
        )->fetchColumn();
        $isSelectedHomepage = is_string($homepageSource) && hash_equals($homepageSource, $sourceId);
        if ($isSelectedHomepage && $locale !== 'fa-IR') {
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
    $html = '<!doctype html><html lang="' . cms_content_render_escape($locale) . '" dir="'
        . cms_content_render_escape($direction) . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<base href="' . cms_content_render_escape(($basePath === '' ? '/' : $basePath . '/')) . '">'
        . '<title>' . $escapedTitle . '</title>';
    if ($description !== '') $html .= '<meta name="description" content="' . cms_content_render_escape($description) . '">';
    $html .= '<meta name="robots" content="' . cms_content_render_escape($robots) . '">'
        . '<meta property="og:type" content="' . ($contentType === 'article' && $sourceId !== '' ? 'article' : 'website') . '">'
        . '<meta property="og:title" content="' . cms_content_render_escape($title) . '">'
        . '<meta property="og:description" content="' . cms_content_render_escape($description) . '">'
        . '<meta property="og:url" content="' . cms_content_render_escape($canonical) . '">'
        . '<meta property="og:locale" content="' . cms_content_render_escape($locale) . '">'
        . '<meta name="twitter:card" content="summary">';
    $structuredData = [
        '@context' => 'https://schema.org',
        '@type' => $contentType === 'article' && $sourceId !== '' ? 'Article' : 'WebPage',
        'headline' => $title,
        'description' => $description,
        'url' => $canonical,
        'inLanguage' => $locale,
    ];
    $html .= '<script type="application/ld+json">'
        . json_encode($structuredData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR)
        . '</script>';
    $homeHref = $urlPrefix === '' ? $basePath . '/' : $basePath . '/' . $urlPrefix . '/';
    $alternateLinks = '';
    $languageLinks = [];
    $sourceRow = null;
    $sourceLanguage = $pdo->query(
        "SELECT native_name, robots FROM mod_multilingual_languages WHERE locale = 'fa-IR' LIMIT 1"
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
        $sourceName = is_string($sourceLanguage['native_name'] ?? null) ? $sourceLanguage['native_name'] : 'فارسی';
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
        $currentLocaleFound = $locale === 'fa-IR';
        $currentLocaleVerified = $locale === 'fa-IR';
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
            $languageLinks[] = '<a href="' . cms_content_render_escape($sourceLinkPath) . '" hreflang="fa-IR"'
                . ($locale === 'fa-IR' ? ' aria-current="page"' : '') . '>'
                . cms_content_render_escape($sourceName) . '</a>';
            if ($currentLocaleVerified && $currentLocaleIndexable && $sourceLocaleIndexable) {
                $alternateLinks .= '<link rel="alternate" hreflang="fa-IR" href="' . cms_content_render_escape($sourcePath) . '">'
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
                $languageLinks[] = '<a href="' . cms_content_render_escape($switcherPath) . '" hreflang="'
                    . cms_content_render_escape($alternate['locale']) . '"'
                    . ($isCurrentLocale ? ' aria-current="page"' : '') . '>' . cms_content_render_escape($alternate['native_name']) . '</a>';
            }
        }
    } elseif ($sourceId === '') {
        $isArticleArchive = str_starts_with($canonicalPath, '/blog')
            || str_contains($canonicalPath, '/articles/');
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
                $alternateLinks .= '<link rel="alternate" hreflang="fa-IR" href="' . cms_content_render_escape($sourcePath) . '">'
                    . '<link rel="alternate" hreflang="x-default" href="' . cms_content_render_escape($sourcePath) . '">';
            }
            $languageLinks[] = '<a href="' . cms_content_render_escape($sourcePath) . '" hreflang="fa-IR"'
                . ($locale === 'fa-IR' ? ' aria-current="page"' : '') . '>'
                . cms_content_render_escape(is_string($sourceLanguage['native_name'] ?? null) ? $sourceLanguage['native_name'] : 'فارسی') . '</a>';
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
                            . (string) $alternate['url_prefix'] . '/articles/category/'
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
                            . (string) $alternate['url_prefix'] . '/articles/'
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
                    . cms_content_render_escape((string) $alternate['native_name']) . '</a>';
            }
        }
    }
    $languageSwitcher = count($languageLinks) > 1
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
        . '<main><article class="public-content">' . $bodyHtml . '</article></main><!--KAVEH_SHARED_FOOTER-->'
        . $assetScripts . '</body></html>';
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
 * Make equivalent slugs from the source and other published locales resolve to this locale's canonical slug.
 * This keeps language switching and manually reused cross-language links from ending in a false 404.
 */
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
        $aliasFile = $publicRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR
            . $locale . DIRECTORY_SEPARATOR . $contentType . DIRECTORY_SEPARATOR
            . $aliasSlug . DIRECTORY_SEPARATOR . 'index.html';
        $oldEntrySlug = (string) ($entry['slug'] ?? '');
        if (is_link($aliasFile) || (is_file($aliasFile) && $aliasSlug !== $oldEntrySlug)) continue;
        cms_multilingual_record_slug_redirect($publicRoot, $locale, $contentType, $aliasSlug, $targetSlug);
    }
}

/** Return the private directory used for crash-safe publication journals. */
function cms_multilingual_publish_journal_directory(): string
{
    if (!defined('CMS_PRIVATE_PATH') || !is_string(CMS_PRIVATE_PATH)) {
        throw new RuntimeException('فضای خصوصی برای ثبت عملیات انتشار در دسترس نیست.');
    }
    $root = realpath(CMS_PRIVATE_PATH);
    if ($root === false || is_link(CMS_PRIVATE_PATH)) {
        throw new RuntimeException('ریشه فضای خصوصی برای ثبت عملیات انتشار معتبر نیست.');
    }
    $directory = cms_multilingual_ensure_directory($root, ['modules', 'multilingual', 'publish-journal']);
    if (PHP_OS_FAMILY !== 'Windows' && !@chmod($directory, 0700)) {
        throw new RuntimeException('مجوز پوشه سابقه انتشار امن نیست.');
    }
    return $directory;
}

/** Copy and flush the previous public artifact before the journal makes it recoverable. */
function cms_multilingual_copy_publish_backup(string $source, string $destination): void
{
    if (is_link($source) || !is_file($source) || is_link($destination) || file_exists($destination)) {
        throw new RuntimeException('مسیر نسخه پشتیبان انتشار معتبر نیست.');
    }
    $input = @fopen($source, 'rb');
    if ($input === false) throw new RuntimeException('فایل خروجی قبلی برای پشتیبان‌گیری باز نشد.');
    $output = @fopen($destination, 'x+b');
    if ($output === false) {
        fclose($input);
        throw new RuntimeException('فایل نسخه پشتیبان انتشار ساخته نشد.');
    }
    try {
        $copied = stream_copy_to_stream($input, $output);
        if (!is_int($copied) || !fflush($output)
            || (function_exists('fsync') && !fsync($output))) {
            throw new RuntimeException('ثبت پایدار نسخه پشتیبان انتشار ناموفق بود.');
        }
    } catch (Throwable $exception) {
        fclose($input);
        fclose($output);
        @unlink($destination);
        throw $exception;
    }
    fclose($input);
    fclose($output);
    if (PHP_OS_FAMILY !== 'Windows' && !@chmod($destination, 0600)) {
        @unlink($destination);
        throw new RuntimeException('مجوز نسخه پشتیبان انتشار امن نشد.');
    }
}

/** Atomically persist one publication journal before changing a public file. */
function cms_multilingual_write_publish_journal(string $path, array $journal): void
{
    $json = json_encode($journal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($json) > 16384) throw new LengthException('سابقه انتشار بیش از اندازه بزرگ است.');
    $temporary = $path . '.tmp.' . bin2hex(random_bytes(8));
    $handle = @fopen($temporary, 'x+b');
    if ($handle === false) throw new RuntimeException('فایل موقت سابقه انتشار ساخته نشد.');
    try {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) {
            throw new RuntimeException('مجوز سابقه انتشار امن نشد.');
        }
        $length = strlen($json);
        $written = 0;
        while ($written < $length) {
            $count = fwrite($handle, substr($json, $written));
            if (!is_int($count) || $count < 1) throw new RuntimeException('ثبت سابقه انتشار کامل نشد.');
            $written += $count;
        }
        if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
            throw new RuntimeException('همگام‌سازی سابقه انتشار ناموفق بود.');
        }
    } catch (Throwable $exception) {
        fclose($handle);
        @unlink($temporary);
        throw $exception;
    }
    fclose($handle);
    if (!@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('ثبت اتمیک سابقه انتشار ناموفق بود.');
    }
    if (PHP_OS_FAMILY !== 'Windows') @chmod($path, 0600);
}

/**
 * Recover an interrupted publication for one source/locale.
 * The database row is the commit authority; an unavailable/ambiguous DB never triggers file changes.
 */
function cms_multilingual_recover_publish_journal(PDO $pdo, string $sourceId, string $locale): bool
{
    $directory = cms_multilingual_publish_journal_directory();
    $journalPath = $directory . DIRECTORY_SEPARATOR . 'publish-' . hash('sha256', $sourceId . '|' . $locale) . '.json';
    if (is_link($journalPath)) throw new RuntimeException('سابقه انتشار نمی‌تواند symlink باشد.');
    if (!is_file($journalPath)) return false;
    $journalSize = filesize($journalPath);
    if (!is_int($journalSize) || $journalSize > 16384) {
        throw new RuntimeException('اندازه سابقه انتشار معتبر نیست.');
    }
    $raw = file_get_contents($journalPath);
    $journal = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($journal) || ($journal['version'] ?? null) !== 1
        || ($journal['source_id'] ?? null) !== $sourceId || ($journal['locale'] ?? null) !== $locale
        || !is_int($journal['entry_id'] ?? null)
        || !is_string($journal['output_relative'] ?? null)
        || !is_string($journal['stage_name'] ?? null)
        || !is_string($journal['backup_name'] ?? null)
        || !is_bool($journal['had_old'] ?? null)
        || !is_string($journal['old_hash'] ?? null)
        || !is_string($journal['new_hash'] ?? null)
        || preg_match('/\\Apublished\\/[a-zA-Z0-9_-]+\\/[a-zA-Z0-9_-]+\\/[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\\/index\\.html\\z/uD', $journal['output_relative']) !== 1
        || preg_match('/\Aindex-stage-[a-f0-9]{16}\.html\z/D', $journal['stage_name']) !== 1
        || preg_match('/\Aindex\.html\.backup\.[a-f0-9]{16}\z/D', $journal['backup_name']) !== 1
        || preg_match('/\A[a-f0-9]{64}\z/D', $journal['new_hash']) !== 1
        || ($journal['had_old'] && preg_match('/\A[a-f0-9]{64}\z/D', $journal['old_hash']) !== 1)
        || (!$journal['had_old'] && $journal['old_hash'] !== '')) {
        throw new RuntimeException('ساختار سابقه انتشار معتبر نیست؛ بازیابی خودکار متوقف شد.');
    }

    $rowQuery = $pdo->prepare(
        'SELECT source_content_id, locale, content_type, status, slug, pending_slug, html_path, html_hash FROM mod_multilingual_entries WHERE id = :id LIMIT 1'
    );
    $rowQuery->execute(['id' => $journal['entry_id']]);
    $row = $rowQuery->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || (string) $row['source_content_id'] !== $sourceId || (string) $row['locale'] !== $locale) {
        throw new RuntimeException('رکورد دیتابیس سابقه انتشار پیدا نشد؛ سابقه برای بررسی حفظ شد.');
    }

    $parts = explode('/', $journal['output_relative']);
    $expectedSlug = (string) (($row['pending_slug'] ?? '') !== ''
        ? $row['pending_slug']
        : $row['slug']);
    if (count($parts) !== 5 || $parts[0] !== 'published' || $parts[1] !== $locale
        || $parts[2] !== (string) $row['content_type']
        || $parts[3] !== $expectedSlug) {
        throw new RuntimeException('مسیر ثبت‌شده با زبان، نوع محتوا و نامک مورد انتظار دیتابیس مطابقت ندارد.');
    }
    $publicRoot = realpath(dirname(__DIR__, 2));
    if ($publicRoot === false) throw new RuntimeException('ریشه عمومی برای بازیابی انتشار در دسترس نیست.');
    $outputDirectory = cms_multilingual_ensure_directory($publicRoot, array_slice($parts, 0, 4));
    $output = $outputDirectory . DIRECTORY_SEPARATOR . 'index.html';
    $stage = $outputDirectory . DIRECTORY_SEPARATOR . $journal['stage_name'];
    $backup = $directory . DIRECTORY_SEPARATOR . $journal['backup_name'];
    foreach ([$output, $stage, $backup] as $candidate) {
        if (is_link($candidate) || (file_exists($candidate) && !is_file($candidate))) {
            throw new RuntimeException('یکی از فایل‌های بازیابی انتشار معتبر نیست.');
        }
    }

    $committed = $row['status'] === 'published'
        && $row['html_path'] === $journal['output_relative']
        && is_string($row['html_hash'])
        && hash_equals($journal['new_hash'], $row['html_hash']);

    $outputHash = is_file($output) ? hash_file('sha256', $output) : false;
    if ($committed) {
        if (!is_string($outputHash) || !hash_equals($journal['new_hash'], $outputHash)) {
            $stageHash = is_file($stage) ? hash_file('sha256', $stage) : false;
            $stageHtml = is_file($stage) ? file_get_contents($stage) : false;
            if (!is_string($stageHash) || !hash_equals($journal['new_hash'], $stageHash)
                || !is_string($stageHtml)) {
                throw new RuntimeException('نسخه commit‌شده HTML قابل بازیابی نیست؛ سابقه و نسخه پشتیبان حفظ شدند.');
            }
            cms_multilingual_write_html($outputDirectory, 'index.html', $stageHtml);
            if (is_file($stage) && !@unlink($stage)) {
                throw new RuntimeException('پاک‌سازی مرحله بازیابی HTML ناموفق بود؛ سابقه حفظ شد.');
            }
        }
    } elseif ($journal['had_old']) {
        if (!is_string($outputHash) || !hash_equals($journal['old_hash'], $outputHash)) {
            $backupHash = is_file($backup) ? hash_file('sha256', $backup) : false;
            if (!is_string($backupHash) || !hash_equals($journal['old_hash'], $backupHash)) {
                throw new RuntimeException('نسخه قبلی HTML برای rollback معتبر یا در دسترس نیست؛ سابقه حفظ شد.');
            }
            $oldHtml = file_get_contents($backup);
            if (!is_string($oldHtml)) throw new RuntimeException('خواندن نسخه پشتیبان انتشار ناموفق بود.');
            cms_multilingual_write_html($outputDirectory, 'index.html', $oldHtml);
        }
    } elseif (is_string($outputHash) && hash_equals($journal['new_hash'], $outputHash)) {
        if (!@unlink($output)) throw new RuntimeException('حذف خروجی انتشار commit‌نشده ناموفق بود.');
    } elseif (is_string($outputHash)) {
        throw new RuntimeException('فایل مقصد با هیچ‌یک از نسخه‌های ثبت‌شده مطابقت ندارد؛ سابقه حفظ شد.');
    }

    foreach ([$stage, $backup] as $temporaryFile) {
        if (is_file($temporaryFile) && !@unlink($temporaryFile)) {
            throw new RuntimeException('پاک‌سازی فایل موقت بازیابی انتشار ناموفق بود؛ سابقه حفظ شد.');
        }
    }
    if (!@unlink($journalPath)) throw new RuntimeException('پاک‌سازی سابقه بازیابی انتشار ناموفق بود.');
    return true;
}

/** Reconcile every pending publication journal before starting another publish operation. */
function cms_multilingual_recover_all_publish_journals(PDO $pdo): int
{
    $directory = cms_multilingual_publish_journal_directory();
    $recovered = 0;
    foreach (glob($directory . DIRECTORY_SEPARATOR . 'publish-*.json') ?: [] as $journalPath) {
        if (is_link($journalPath) || !is_file($journalPath)
            || preg_match('/\\Apublish-[a-f0-9]{64}\\.json\\z/D', basename($journalPath)) !== 1) {
            throw new RuntimeException('یک فایل سابقه انتشار ناشناخته یا ناامن پیدا شد.');
        }
        $size = filesize($journalPath);
        if (!is_int($size) || $size > 16384) {
            throw new RuntimeException('اندازه یکی از سوابق انتشار معتبر نیست.');
        }
        $raw = file_get_contents($journalPath);
        $journal = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($journal) || !is_string($journal['source_id'] ?? null)
            || !is_string($journal['locale'] ?? null)
            || basename($journalPath) !== 'publish-' . hash('sha256', $journal['source_id'] . '|' . $journal['locale']) . '.json') {
            throw new RuntimeException('هویت یکی از سوابق انتشار معتبر نیست؛ انتشار جدید متوقف شد.');
        }
        if (cms_multilingual_recover_publish_journal($pdo, $journal['source_id'], $journal['locale'])) {
            $recovered++;
        }
    }
    return $recovered;
}

/** Serialize every publisher and builder with journal recovery under one process lock. */
function cms_multilingual_with_publish_lock(callable $callback): mixed
{
    $directory = cms_multilingual_publish_journal_directory();
    $lockPath = $directory . DIRECTORY_SEPARATOR . 'publish.lock';
    if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
        throw new RuntimeException('قفل انتشار ترجمه معتبر نیست.');
    }
    $lock = @fopen($lockPath, 'c+b');
    if ($lock === false) throw new RuntimeException('قفل انتشار ترجمه در دسترس نیست.');
    try {
        if (PHP_OS_FAMILY !== 'Windows') @chmod($lockPath, 0600);
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('دریافت قفل انتشار ترجمه ناموفق بود.');
        return $callback();
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Publish a reviewed translation only after reconciling every interrupted publication. */
function cms_multilingual_publish_entry(PDO $pdo, string $sourceId, string $locale, int $actorId, bool $deferRelatedBuilds = false): array
{
    return cms_multilingual_with_publish_lock(static function () use ($pdo, $sourceId, $locale, $actorId, $deferRelatedBuilds): array {
        cms_multilingual_recover_all_publish_journals($pdo);
        return cms_multilingual_publish_entry_unlocked($pdo, $sourceId, $locale, $actorId, $deferRelatedBuilds);
    });
}

/** Publish a reviewed translation into a locale-specific static HTML path. */
function cms_multilingual_publish_entry_unlocked(PDO $pdo, string $sourceId, string $locale, int $actorId, bool $deferRelatedBuilds = false): array
{
    if (!cms_content_json_id_is_valid($sourceId) || $actorId < 0) {
        throw new InvalidArgumentException('شناسه محتوا یا کاربر معتبر نیست.');
    }
    $query = $pdo->prepare(
        "SELECT e.*, c.content_type AS source_type, c.slug AS source_slug, c.status AS source_status
         FROM mod_multilingual_entries e
         INNER JOIN content_items c ON c.public_id = e.source_content_id
         WHERE e.source_content_id = :source_id AND e.locale = :locale LIMIT 1"
    );
    $query->execute(['source_id' => $sourceId, 'locale' => $locale]);
    $entry = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($entry)
        || (($entry['pending_body_html_path'] ?? null) === null && $entry['status'] !== 'review')) {
        throw new RuntimeException('ترجمه برای بازبینی یا انتشار آماده نیست.');
    }
    // Pending values are staged separately so an already-published translation
    // remains live until its replacement has passed validation and is published.
    // Once a locale URL has been published, keep that canonical slug stable.
    // Body/SEO refreshes must update the existing page in place rather than
    // silently moving it to a new directory and removing the URL visitors use.
    $existingPublishedSlug = '';
    if (($entry['status'] ?? '') === 'published') {
        $storedSlug = trim((string) ($entry['slug'] ?? ''));
        if (cms_multilingual_slug_is_valid($storedSlug)) {
            $existingPublishedSlug = $storedSlug;
        } else {
            // Recover the exact live URL segment from the previously published
            // path when legacy SQL metadata contains a malformed slug.
            $oldPublicPath = (string) ($entry['html_path'] ?? '');
            $oldPathPattern = '~\\Apublished/' . preg_quote($locale, '~') . '/'
                . preg_quote((string) $entry['content_type'], '~')
                . '/([\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*)/index\\.html\\z~uD';
            if (preg_match($oldPathPattern, $oldPublicPath, $oldPathMatch) === 1
                && cms_multilingual_slug_is_valid((string) $oldPathMatch[1])) {
                $existingPublishedSlug = (string) $oldPathMatch[1];
            }
        }
    }
    $publishSlug = $existingPublishedSlug !== ''
        ? $existingPublishedSlug
        : (string) (($entry['pending_slug'] ?? '') !== '' ? $entry['pending_slug'] : $entry['slug']);
    $publishTitle = (string) (($entry['pending_title'] ?? '') !== '' ? $entry['pending_title'] : $entry['title']);
    $publishExcerpt = (string) (($entry['pending_excerpt'] ?? '') !== '' ? $entry['pending_excerpt'] : ($entry['excerpt'] ?? ''));
    $publishSeoTitle = (string) (($entry['pending_seo_title'] ?? '') !== '' ? $entry['pending_seo_title'] : ($entry['seo_title'] ?? ''));
    $publishSeoDescription = (string) (($entry['pending_seo_description'] ?? '') !== '' ? $entry['pending_seo_description'] : ($entry['seo_description'] ?? ''));
    $publishSeoKeyword = (string) (($entry['pending_seo_keyword'] ?? '') !== '' ? $entry['pending_seo_keyword'] : ($entry['seo_keyword'] ?? ''));
    $publishCategoryId = $entry['pending_category_id'] ?? $entry['category_id'];
    $publishSourceHash = (string) (($entry['pending_source_hash'] ?? '') !== '' ? $entry['pending_source_hash'] : $entry['source_hash']);
    $publishSourceMetaHash = (string) (($entry['pending_source_meta_hash'] ?? '') !== '' ? $entry['pending_source_meta_hash'] : ($entry['source_meta_hash'] ?? ''));
    $publishSourceRevision = $entry['pending_source_revision'] ?? $entry['source_revision'];
    if ($entry['source_type'] !== $entry['content_type'] || $entry['source_status'] !== 'published') {
        throw new RuntimeException('ابتدا محتوای فارسی را منتشر کنید.');
    }
    $currentSource = $pdo->prepare('SELECT source_hash, status, title, slug, excerpt, seo_title, seo_description, seo_keyword FROM content_items WHERE public_id = :id');
    $currentSource->execute(['id' => $sourceId]);
    $currentSourceRow = $currentSource->fetch(PDO::FETCH_ASSOC);
    if (!is_array($currentSourceRow) || $currentSourceRow['status'] !== 'published'
        || !is_string($currentSourceRow['source_hash'])
        || !hash_equals($publishSourceHash, $currentSourceRow['source_hash'])
        || $publishSourceMetaHash === ''
        || !hash_equals($publishSourceMetaHash, cms_multilingual_source_metadata_hash($currentSourceRow))) {
        throw new RuntimeException('منبع فارسی تغییر کرده یا از انتشار خارج شده است؛ ترجمه باید به‌روزرسانی شود.');
    }
    $privateRoot = realpath(CMS_PRIVATE_PATH);
    if ($privateRoot === false) throw new RuntimeException('فضای خصوصی در دسترس نیست.');
    $relative = (string) (($entry['pending_body_html_path'] ?? '') !== '' ? $entry['pending_body_html_path'] : $entry['body_html_path']);
    if (preg_match('/\\A(?:modules\\/multilingual\\/)?translations\\/' . preg_quote($locale, '/') . '\\/' . preg_quote($entry['content_type'], '/') . '\\/[\p{L}\p{M}\p{N}\x{200C}-]+\\.html\\z/uD', $relative) !== 1) {
        throw new RuntimeException('مسیر HTML ترجمه معتبر نیست.');
    }
    $sourceHtml = $privateRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    if (is_link($sourceHtml) || !is_file($sourceHtml) || !cms_multilingual_path_within(realpath($sourceHtml) ?: '', $privateRoot)) {
        throw new RuntimeException('فایل HTML ترجمه پیدا نشد یا امن نیست.');
    }
    $bodyHtml = file_get_contents($sourceHtml);
    if (!is_string($bodyHtml) || strlen($bodyHtml) > 33554432
        || !hash_equals((string) (($entry['pending_body_html_hash'] ?? '') !== '' ? $entry['pending_body_html_hash'] : $entry['body_html_hash']), hash('sha256', $bodyHtml))) {
        throw new RuntimeException('فایل HTML ترجمه تغییر کرده یا معتبر نیست.');
    }
    cms_multilingual_assert_target_html_localized($bodyHtml, $locale);
    $language = $pdo->prepare('SELECT direction FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1');
    $language->execute(['locale' => $locale]);
    $direction = $language->fetchColumn();
    if (!is_string($direction)) throw new RuntimeException('زبان مقصد غیرفعال است.');

    $urlPrefix = cms_multilingual_language_prefix($pdo, $locale);
    $canonicalPath = cms_multilingual_content_url_path($urlPrefix, (string) $entry['content_type'], (string) $publishSlug);
    $document = cms_multilingual_build_document(
        $pdo,
        $locale,
        $direction,
        ($publishSeoTitle !== '' ? $publishSeoTitle : $publishTitle),
        ($publishSeoDescription !== '' ? $publishSeoDescription : $publishExcerpt),
        $bodyHtml,
        $canonicalPath,
        $entry['content_type'],
        $sourceId,
        is_string($entry['robots'] ?? null) ? (string) $entry['robots'] : null
    );
    $appRoot = dirname(__DIR__, 2);
    $publicRoot = realpath($appRoot);
    if ($publicRoot === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $outputDir = cms_multilingual_ensure_directory(
        $publicRoot,
        ['published', $locale, $entry['content_type'], $publishSlug]
    );
    $output = $outputDir . DIRECTORY_SEPARATOR . 'index.html';
    if (is_link($output) || (file_exists($output) && !is_file($output))) {
        throw new RuntimeException('فایل خروجی مقصد معتبر نیست.');
    }
    $stageName = 'index-stage-' . bin2hex(random_bytes(8)) . '.html';
    $stagePath = cms_multilingual_write_html($outputDir, $stageName, $document);
    $publicRelative = 'published/' . $locale . '/' . $entry['content_type'] . '/' . $publishSlug . '/index.html';
    $journalDirectory = cms_multilingual_publish_journal_directory();
    $journalPath = $journalDirectory . DIRECTORY_SEPARATOR . 'publish-' . hash('sha256', $sourceId . '|' . $locale) . '.json';
    if (is_link($journalPath) || file_exists($journalPath)) {
        @unlink($stagePath);
        throw new RuntimeException('سابقه انتشار قبلی هنوز تعیین تکلیف نشده است؛ ابتدا بازیابی لازم است.');
    }
    $hadOldOutput = is_file($output);
    $oldOutputHash = $hadOldOutput ? hash_file('sha256', $output) : false;
    if ($hadOldOutput && (!is_string($oldOutputHash) || preg_match('/\A[a-f0-9]{64}\z/D', $oldOutputHash) !== 1)) {
        @unlink($stagePath);
        throw new RuntimeException('محاسبه اثرانگشت خروجی قبلی ناموفق بود.');
    }
    $backupPath = null;
    $backupName = 'index.html.backup.' . bin2hex(random_bytes(8));
    if ($hadOldOutput) {
        $backupPath = $journalDirectory . DIRECTORY_SEPARATOR . $backupName;
        try {
            cms_multilingual_copy_publish_backup($output, $backupPath);
        } catch (Throwable $exception) {
            @unlink($stagePath);
            throw $exception;
        }
        $backupHash = hash_file('sha256', $backupPath);
        if (!is_string($backupHash) || !hash_equals((string) $oldOutputHash, $backupHash)) {
            @unlink($stagePath);
            @unlink($backupPath);
            throw new RuntimeException('نسخه پشتیبان خروجی قبلی با فایل اصلی مطابقت ندارد.');
        }
    }
    $journal = [
        'version' => 1,
        'source_id' => $sourceId,
        'locale' => $locale,
        'entry_id' => (int) $entry['id'],
        'output_relative' => $publicRelative,
        'stage_name' => $stageName,
        'backup_name' => $backupName,
        'had_old' => $hadOldOutput,
        'old_hash' => $hadOldOutput ? (string) $oldOutputHash : '',
        'new_hash' => hash('sha256', $document),
    ];
    try {
        cms_multilingual_write_publish_journal($journalPath, $journal);
    } catch (Throwable $exception) {
        @unlink($stagePath);
        if (is_string($backupPath) && is_file($backupPath)) @unlink($backupPath);
        throw $exception;
    }
    $slugChanged = ($entry['status'] ?? '') === 'published'
        && (string) $entry['slug'] !== $publishSlug
        && (string) ($entry['html_path'] ?? '') !== '';
    if ($pdo->inTransaction()) {
        @unlink($stagePath);
        if (is_string($backupPath) && is_file($backupPath)) @unlink($backupPath);
        throw new RuntimeException('انتشار ترجمه به اتصال بدون تراکنش نیاز دارد.');
    }
    $transactionStarted = false;
    $swapped = false;
    try {
        $pdo->beginTransaction();
        $transactionStarted = true;
        $lockedSource = $pdo->prepare(
            'SELECT source_hash, status, title, slug, excerpt, seo_title, seo_description, seo_keyword FROM content_items WHERE public_id = :id FOR UPDATE'
        );
        $lockedSource->execute(['id' => $sourceId]);
        $lockedSourceRow = $lockedSource->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedSourceRow) || $lockedSourceRow['status'] !== 'published'
            || !is_string($lockedSourceRow['source_hash'])
            || !hash_equals($publishSourceHash, $lockedSourceRow['source_hash'])
            || !hash_equals($publishSourceMetaHash, cms_multilingual_source_metadata_hash($lockedSourceRow))) {
            throw new RuntimeException('منبع فارسی هنگام انتشار تغییر کرده است؛ ترجمه باید دوباره ساخته شود.');
        }
        $lockedLanguage = $pdo->prepare(
            'SELECT is_enabled, is_source, url_prefix, direction FROM mod_multilingual_languages WHERE locale = :locale FOR UPDATE'
        );
        $lockedLanguage->execute(['locale' => $locale]);
        $lockedLanguageRow = $lockedLanguage->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedLanguageRow) || (int) $lockedLanguageRow['is_enabled'] !== 1
            || (int) $lockedLanguageRow['is_source'] === 1
            || (string) $lockedLanguageRow['url_prefix'] !== $urlPrefix
            || (string) $lockedLanguageRow['direction'] !== $direction) {
            throw new RuntimeException('تنظیمات زبان مقصد هنگام انتشار تغییر کرده است؛ خروجی باید دوباره ساخته شود.');
        }
        $lockedEntry = $pdo->prepare(
            'SELECT status, pending_body_html_path, pending_body_html_hash, pending_source_hash, pending_source_meta_hash
             FROM mod_multilingual_entries WHERE id = :id FOR UPDATE'
        );
        $lockedEntry->execute(['id' => (int) $entry['id']]);
        $lockedEntryRow = $lockedEntry->fetch(PDO::FETCH_ASSOC);
        if (!is_array($lockedEntryRow)
            || (string) $lockedEntryRow['status'] !== (string) $entry['status']
            || (string) ($lockedEntryRow['pending_body_html_path'] ?? '') !== (string) ($entry['pending_body_html_path'] ?? '')
            || (string) ($lockedEntryRow['pending_body_html_hash'] ?? '') !== (string) ($entry['pending_body_html_hash'] ?? '')
            || (string) ($lockedEntryRow['pending_source_hash'] ?? '') !== (string) ($entry['pending_source_hash'] ?? '')
            || (string) ($lockedEntryRow['pending_source_meta_hash'] ?? '') !== (string) ($entry['pending_source_meta_hash'] ?? '')) {
            throw new RuntimeException('بسته ترجمه هنگام انتشار با نسخه جدیدتری جایگزین شده است.');
        }
        $update = $pdo->prepare(
            "UPDATE mod_multilingual_entries
             SET category_id = :category_id, slug = :slug, title = :title, excerpt = :excerpt,
                 body_html_path = :body_html_path, body_html_hash = :body_html_hash,
                 source_revision = :source_revision, source_hash = :source_hash, source_meta_hash = :source_meta_hash,
                 seo_title = :seo_title, seo_description = :seo_description, seo_keyword = :seo_keyword,
                 pending_category_id = NULL, pending_slug = NULL, pending_title = NULL,
                 pending_excerpt = NULL, pending_body_html_path = NULL, pending_body_html_hash = NULL,
                 pending_source_revision = NULL, pending_source_hash = NULL, pending_source_meta_hash = NULL,
                 pending_seo_title = NULL, pending_seo_description = NULL, pending_seo_keyword = NULL,
                 status = 'published', html_path = :html_path, html_hash = :html_hash,
                 equivalence_verified = 1, verified_by = :actor, verified_at = CURRENT_TIMESTAMP,
                 published_at = CURRENT_TIMESTAMP
             WHERE id = :id"
        );
        $update->execute([
            'category_id' => $publishCategoryId !== null ? (int) $publishCategoryId : null,
            'slug' => $publishSlug,
            'title' => $publishTitle,
            'excerpt' => $publishExcerpt !== '' ? $publishExcerpt : null,
            'body_html_path' => $relative,
            'body_html_hash' => hash('sha256', $bodyHtml),
            'source_revision' => (int) $publishSourceRevision,
            'source_hash' => $publishSourceHash,
            'source_meta_hash' => $publishSourceMetaHash,
            'seo_title' => $publishSeoTitle !== '' ? $publishSeoTitle : null,
            'seo_description' => $publishSeoDescription !== '' ? $publishSeoDescription : null,
            'seo_keyword' => $publishSeoKeyword !== '' ? $publishSeoKeyword : null,
            'html_path' => $publicRelative,
            'html_hash' => hash('sha256', $document),
            'actor' => $actorId > 0 ? $actorId : null,
            'id' => (int) $entry['id'],
        ]);
        $verify = $pdo->prepare(
            "SELECT html_path, html_hash, status FROM mod_multilingual_entries WHERE id = :id LIMIT 1"
        );
        $verify->execute(['id' => (int) $entry['id']]);
        $verifiedRow = $verify->fetch(PDO::FETCH_ASSOC);
        if (!is_array($verifiedRow) || $verifiedRow['status'] !== 'published'
            || $verifiedRow['html_path'] !== $publicRelative
            || !is_string($verifiedRow['html_hash'])
            || !hash_equals($verifiedRow['html_hash'], hash('sha256', $document))) {
            throw new RuntimeException('فراداده ترجمه پیش از جایگزینی خروجی تأیید نشد.');
        }
        if (!@rename($stagePath, $output)) {
            throw new RuntimeException('جایگزینی اتمیک خروجی ترجمه ناموفق بود.');
        }
        $swapped = true;
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($transactionStarted && $pdo->inTransaction()) $pdo->rollBack();
        $databaseCommitted = false;
        $databaseStateKnown = false;
        try {
            $stateQuery = $pdo->prepare(
                'SELECT status, html_path, html_hash FROM mod_multilingual_entries WHERE id = :id LIMIT 1'
            );
            $stateQuery->execute(['id' => (int) $entry['id']]);
            $stateRow = $stateQuery->fetch(PDO::FETCH_ASSOC);
            $databaseStateKnown = is_array($stateRow);
            $databaseCommitted = $databaseStateKnown
                && $stateRow['status'] === 'published'
                && $stateRow['html_path'] === $publicRelative
                && is_string($stateRow['html_hash'])
                && hash_equals($journal['new_hash'], $stateRow['html_hash']);
        } catch (Throwable $stateException) {
            error_log('Multilingual publish recovery could not determine database commit state: ' . $stateException->getMessage());
        }

        $rollbackSafe = $databaseStateKnown && !$databaseCommitted;
        if ($rollbackSafe && $swapped) {
            if ($journal['had_old']) {
                $backupHash = is_string($backupPath) && is_file($backupPath) && !is_link($backupPath)
                    ? hash_file('sha256', $backupPath)
                    : false;
                $oldHtml = is_string($backupPath) && is_file($backupPath) && !is_link($backupPath)
                    ? file_get_contents($backupPath)
                    : false;
                if (!is_string($backupHash) || !hash_equals($journal['old_hash'], $backupHash)
                    || !is_string($oldHtml)) {
                    $rollbackSafe = false;
                } else {
                    try {
                        cms_multilingual_write_html($outputDir, 'index.html', $oldHtml);
                    } catch (Throwable $restoreException) {
                        $rollbackSafe = false;
                        error_log('Critical: previous multilingual output could not be restored: ' . $restoreException->getMessage());
                    }
                }
            } elseif (is_file($output) && !is_link($output)) {
                $currentHash = hash_file('sha256', $output);
                if (is_string($currentHash) && hash_equals($journal['new_hash'], $currentHash)) {
                    $rollbackSafe = @unlink($output);
                } else {
                    $rollbackSafe = false;
                }
            }
        }

        if ($rollbackSafe) {
            if (is_file($stagePath) && !is_link($stagePath)) @unlink($stagePath);
            if (is_string($backupPath) && is_file($backupPath) && !is_link($backupPath)) @unlink($backupPath);
            if (is_file($journalPath) && !is_link($journalPath)) @unlink($journalPath);
        } elseif ($databaseCommitted) {
            error_log('Multilingual publish committed despite an exception; recovery journal retained for reconciliation.');
        } else {
            error_log('Multilingual publish outcome is uncertain; recovery journal and backup retained.');
        }
        throw $exception;
    }
    if (is_string($backupPath) && is_file($backupPath) && !is_link($backupPath)) {
        if (!@unlink($backupPath)) error_log('Multilingual publish backup cleanup failed: ' . $backupPath);
    }
    if (is_file($journalPath) && !is_link($journalPath) && !@unlink($journalPath)) {
        error_log('Multilingual publish journal cleanup failed: ' . $journalPath);
    }
    // The newly published canonical slug must never retain an older redirect target.
    try {
        cms_multilingual_clear_slug_redirect($publicRoot, $locale, (string) $entry['content_type'], $publishSlug);
    } catch (Throwable $exception) {
        error_log('Multilingual stale slug redirect cleanup failed: ' . $exception->getMessage());
    }
    try {
        cms_multilingual_record_equivalent_slug_aliases($pdo, $publicRoot, $entry, $publishSlug);
    } catch (Throwable $exception) {
        error_log('Multilingual equivalent slug aliases could not be refreshed: ' . $exception->getMessage());
    }
    $redirectCreated = !$slugChanged;
    if ($slugChanged) {
        try {
            cms_multilingual_record_slug_redirect(
                $publicRoot,
                $locale,
                (string) $entry['content_type'],
                (string) $entry['slug'],
                $publishSlug
            );
            $redirectCreated = true;
        } catch (Throwable $exception) {
            // Keep the old public file below if the redirect cannot be recorded.
            error_log('Multilingual slug redirect creation failed: ' . $exception->getMessage());
        }
    }
    // Retire old generated files only after the new output, metadata and redirect are committed.
    $oldPublic = (string) ($entry['html_path'] ?? '');
    if ($redirectCreated && $oldPublic !== '' && $oldPublic !== $publicRelative
        && preg_match('/\\Apublished\\/' . preg_quote($locale, '/') . '\\/' . preg_quote($entry['content_type'], '/') . '\\/[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\\/index\\.html\\z/uD', $oldPublic) === 1) {
        $oldFile = $publicRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldPublic);
        if (!is_link($oldFile) && is_file($oldFile)
            && cms_multilingual_path_within(realpath($oldFile) ?: '', $publicRoot)) @unlink($oldFile);
    }
    $oldBody = (string) ($entry['body_html_path'] ?? '');
    if ($oldBody !== '' && $oldBody !== $relative
        && preg_match('/\\A(?:modules\\/multilingual\\/)?translations\\/' . preg_quote($locale, '/') . '\\/' . preg_quote($entry['content_type'], '/') . '\\/[\p{L}\p{M}\p{N}\x{200C}-]+\\.html\\z/uD', $oldBody) === 1) {
        $oldFile = $privateRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldBody);
        if (!is_link($oldFile) && is_file($oldFile)
            && cms_multilingual_path_within(realpath($oldFile) ?: '', $privateRoot)) @unlink($oldFile);
    }
    try {
        cms_multilingual_build_homepage_map($pdo);
    } catch (Throwable $exception) {
        error_log('Multilingual homepage map refresh after publish failed: ' . $exception->getMessage());
    }
    if (!$deferRelatedBuilds) {
        try {
            cms_multilingual_build_sitemap($pdo);
        } catch (Throwable $exception) {
            error_log('Multilingual sitemap rebuild failed: ' . $exception->getMessage());
        }
        try {
            cms_multilingual_build_archive($pdo, $locale);
        } catch (Throwable $exception) {
            error_log('Multilingual archive rebuild was queued after publish: ' . $exception->getMessage());
            $queue = $pdo->prepare(
                "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
                 VALUES ('site', 'shared-chrome', :locale, 'archive-after-publish', 'pending')
                 ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
            );
            $queue->execute(['locale' => $locale]);
        }
        try {
            cms_multilingual_build_source_entry($pdo, (string) $entry['source_content_id']);
            cms_multilingual_queue_source_equivalent_rebuilds(
                $pdo,
                (string) $entry['source_content_id'],
                'translation-published'
            );
        } catch (Throwable $exception) {
            error_log('Multilingual alternate-link refresh was queued: ' . $exception->getMessage());
            cms_multilingual_queue_source_change($pdo, (string) $entry['source_content_id'], 'translation-published');
        }
    }
    return ['path' => $publicRelative, 'url' => $canonicalPath];
}

/** Remove only stale numeric archive page folders created by this module. */
function cms_multilingual_archive_prune_pages(string $root, string $directory, int $maxPage): void
{
    if (is_link($directory) || !is_dir($directory)) return;
    $rootReal = realpath($root);
    $directoryReal = realpath($directory);
    if ($rootReal === false || $directoryReal === false
        || !cms_multilingual_path_within($directoryReal, $rootReal)) return;
    $pageRoot = $directoryReal . DIRECTORY_SEPARATOR . 'page';
    if (is_link($pageRoot) || !is_dir($pageRoot)) return;
    foreach (scandir($pageRoot) ?: [] as $name) {
        if (preg_match('/\\A[1-9][0-9]{0,5}\\z/D', $name) !== 1 || (int) $name <= $maxPage) continue;
        $pageDirectory = $pageRoot . DIRECTORY_SEPARATOR . $name;
        $index = $pageDirectory . DIRECTORY_SEPARATOR . 'index.html';
        if (is_link($pageDirectory) || !is_dir($pageDirectory) || is_link($index) || !is_file($index)) continue;
        $realIndex = realpath($index);
        if ($realIndex === false || !cms_multilingual_path_within($realIndex, $rootReal)) continue;
        if (@unlink($realIndex)) @rmdir($pageDirectory);
    }
    @rmdir($pageRoot);
}

/** Remove stale generated category archives only when their directories contain generated index files alone. */
function cms_multilingual_archive_prune_categories(string $root, string $articlesDirectory, array $activeSlugs): void
{
    if (is_link($articlesDirectory) || !is_dir($articlesDirectory)) return;
    $rootReal = realpath($root);
    $articlesReal = realpath($articlesDirectory);
    if ($rootReal === false || $articlesReal === false
        || !cms_multilingual_path_within($articlesReal, $rootReal)) return;
    $categoryRoot = $articlesReal . DIRECTORY_SEPARATOR . 'category';
    if (is_link($categoryRoot) || !is_dir($categoryRoot)) return;
    foreach (scandir($categoryRoot) ?: [] as $slug) {
        if (preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $slug) !== 1 || in_array($slug, $activeSlugs, true)) continue;
        $categoryDirectory = $categoryRoot . DIRECTORY_SEPARATOR . $slug;
        if (is_link($categoryDirectory) || !is_dir($categoryDirectory)) continue;
        $index = $categoryDirectory . DIRECTORY_SEPARATOR . 'index.html';
        if (!is_link($index) && is_file($index)) {
            $realIndex = realpath($index);
            if ($realIndex !== false && cms_multilingual_path_within($realIndex, $rootReal)) @unlink($realIndex);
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
    $basePath = cms_multilingual_base_path();
    $urlPrefix = cms_multilingual_language_prefix($pdo, $locale);
    $archiveBase = $basePath . '/' . $urlPrefix . '/articles/';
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
            $url = $basePath . '/' . $urlPrefix . '/article/' . rawurlencode((string) $entry['slug']) . '/';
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
            ? $urlPrefix . '/articles/category/' . rawurlencode((string) $category['slug']) . ($page > 1 ? '/page/' . $page : '') . '/'
            : $urlPrefix . '/articles/' . ($page > 1 ? 'page/' . $page . '/' : ''));
        $document = cms_multilingual_build_document(
            $pdo, $locale, $direction,
            ($category !== null ? (string) $category['name'] : $heading) . ($page > 1 ? ' — ' . $pageNumberLabel . ' ' . $page : '') . ' — ' . $siteName,
            $siteTagline, $body, $canonicalPath, 'article', '', null,
            ['page' => $page, 'source_category_id' => $category !== null ? (int) ($category['source_category_id'] ?? $category['id'] ?? 0) : 0]
        );
        cms_multilingual_assert_target_html_localized($document, $locale);
        $segments = ['published', $locale, 'articles'];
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
    $articlesDirectory = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . 'articles';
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
        $urlPrefix !== '' ? $urlPrefix . '/' : '', 'article', ''
    );
    $localeDirectory = cms_multilingual_ensure_directory($root, ['published', $locale]);
    cms_multilingual_write_html($localeDirectory, 'index.html', $homeDocument);
    return 'published/' . $locale . '/articles/index.html';
}

/** Queue a retry for the Persian source archive after a deferred rebuild fails. */
function cms_multilingual_queue_source_archive_retry(PDO $pdo): void
{
    $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'source-chrome', 'fa-IR', 'source-archive-retry', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    )->execute();
}

/** Generate the Persian home archive from SQL metadata and the shared source-language shell. */
function cms_multilingual_build_source_archive(PDO $pdo): string
{
    $settings = cms_settings_repository_get($pdo);
    $pageSize = 12;
    $basePath = cms_multilingual_base_path();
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
            $url = $basePath . '/article/' . rawurlencode((string) $entry['slug']) . '/';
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
            $pdo, 'fa-IR', 'rtl',
            ($category !== null ? (string) $category['name'] : $heading) . ($page > 1 ? ' — صفحه ' . $page : '') . ' — ' . (string) $settings['site_name'],
            (string) $settings['site_tagline'], $body, $canonicalPath, 'article', '', null,
            ['page' => $page, 'source_category_id' => $category !== null ? (int) ($category['source_category_id'] ?? $category['id'] ?? 0) : 0]
        );
        $segments = ['published', 'fa-IR', 'articles'];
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
    $articlesDirectory = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'fa-IR' . DIRECTORY_SEPARATOR . 'articles';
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

    $homeDocument = cms_multilingual_build_document(
        $pdo, 'fa-IR', 'rtl', (string) $settings['site_name'],
        (string) $settings['site_tagline'],
        $homeBody,
        '', 'article', ''
    );
    $homeDirectory = cms_multilingual_ensure_directory($root, ['published', 'fa-IR']);
    cms_multilingual_write_html($homeDirectory, 'index.html', $homeDocument);
    $sourceHashes = $pdo->query(
        "SELECT source_hash FROM content_items WHERE content_type = 'article' AND status = 'published' ORDER BY published_at DESC, id DESC"
    )->fetchAll(PDO::FETCH_COLUMN);
    $aggregateHash = hash('sha256', implode('|', array_map('strval', $sourceHashes)));
    cms_multilingual_store_source_output(
        $pdo, 'site:home', null, $aggregateHash,
        'published/fa-IR/index.html', hash('sha256', $homeDocument)
    );
    return 'published/fa-IR/articles/index.html';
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
function cms_multilingual_purge_deleted_source(PDO $pdo, string $sourceId, string $locale): void
{
    if (!cms_content_json_id_is_valid($sourceId)
        || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1) {
        throw new InvalidArgumentException('شناسه یا زبان محتوای حذف‌شده معتبر نیست.');
    }
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');

    if ($locale === 'fa-IR') {
        $output = $pdo->prepare(
            "SELECT html_path FROM mod_multilingual_source_outputs WHERE output_key = :output_key LIMIT 1"
        );
        $output->execute(['output_key' => 'entry:' . $sourceId]);
        $relative = $output->fetchColumn();
        if (is_string($relative)) {
            if (preg_match('/\Apublished\/fa-IR\/(page|article)\/([\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*)\/index\.html\z/uD', $relative, $match) !== 1) {
                throw new RuntimeException('مسیر خروجی فارسی ثبت‌شده معتبر نیست.');
            }
            cms_multilingual_record_slug_redirect($root, 'fa-IR', $match[1], $match[2], null, 410);
            cms_multilingual_purge_generated_file(
                $root,
                $relative,
                '/\Apublished\/fa-IR\/(?:page|article)\/[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\/index\.html\z/uD'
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
        $publicPattern = '/\\Apublished\\/' . preg_quote($locale, '/') . '\\/(page|article)\\/([\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*)\\/index\\.html\\z/uD';
        if (preg_match($publicPattern, $publicPath, $publicMatch) !== 1) {
            throw new RuntimeException('مسیر HTML عمومی ترجمه معتبر نیست.');
        }
        cms_multilingual_record_slug_redirect($root, $locale, $publicMatch[1], $publicMatch[2], null, 410);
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
    $source = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('entry', :source_id, 'fa-IR', 'source-deleted', 'pending')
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

    $pdo->prepare(
        "UPDATE mod_multilingual_translation_jobs
         SET status = 'cancelled', last_error = 'Source content was deleted', updated_at = CURRENT_TIMESTAMP
         WHERE source_content_id = :source_id AND status IN ('pending','processing','failed')"
    )->execute(['source_id' => $sourceId]);

    cms_multilingual_queue_archive_rebuilds($pdo, 'source-deleted');
    return $affected;
}

/** Build the Persian source HTML directly from the canonical private JSON document. */
function cms_multilingual_build_source_entry(PDO $pdo, string $sourceId): bool
{
    if (!cms_content_json_id_is_valid($sourceId)) throw new InvalidArgumentException('شناسه محتوای فارسی معتبر نیست.');
    $query = $pdo->prepare(
        'SELECT public_id, content_type, slug, title, excerpt, status, seo_title, seo_description, robots, source_hash
         FROM content_items WHERE public_id = :id LIMIT 1'
    );
    $query->execute(['id' => $sourceId]);
    $item = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($item)) {
        cms_multilingual_purge_deleted_source($pdo, $sourceId, 'fa-IR');
        return true;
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
        && preg_match('/\\Apublished\\/fa-IR\\/(page|article)\\/([\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*)\\/index\\.html\\z/uD', $oldOutputPath, $oldMatch) === 1
        && $oldMatch[1] === $item['content_type']) {
        $oldSlug = $oldMatch[2];
    }
    if ($item['status'] === 'published') {
        cms_multilingual_clear_slug_redirect(
            $root,
            'fa-IR',
            (string) $item['content_type'],
            (string) $item['slug']
        );
    }
    if (is_string($oldSlug)
        && ($oldSlug !== $item['slug'] || $item['status'] !== 'published')) {
        $redirectStatus = $item['status'] === 'published' ? 301 : 410;
        cms_multilingual_record_slug_redirect(
            $root,
            'fa-IR',
            (string) $item['content_type'],
            $oldSlug,
            $redirectStatus === 301 ? (string) $item['slug'] : null,
            $redirectStatus
        );
    }
    $directory = cms_multilingual_ensure_directory(
        $root,
        ['published', 'fa-IR', $item['content_type'], $item['slug']]
    );
    $path = $directory . DIRECTORY_SEPARATOR . 'index.html';
    if ($item['status'] !== 'published') {
        if (is_string($oldOutputPath)
            && preg_match('/\\Apublished\\/fa-IR\\/(page|article)\\/[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\\/index\\.html\\z/uD', $oldOutputPath) === 1) {
            $oldFile = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldOutputPath);
            if (!is_link($oldFile) && is_file($oldFile)
                && cms_multilingual_path_within(realpath($oldFile) ?: '', $root)) @unlink($oldFile);
        }
        if (!is_link($path) && is_file($path) && cms_multilingual_path_within(realpath($path) ?: '', $root)) @unlink($path);
        $pdo->prepare('DELETE FROM mod_multilingual_source_outputs WHERE output_key = :key')
            ->execute(['key' => 'entry:' . $sourceId]);
        return true;
    }

    $source = cms_content_json_load((string) $item['content_type'], $sourceId);
    $body = cms_content_render_document($source['document']['content']);
    $settings = cms_settings_repository_get($pdo);
    $document = cms_multilingual_build_document(
        $pdo,
        'fa-IR',
        'rtl',
        (string) (($item['seo_title'] ?? '') !== '' ? $item['seo_title'] : $item['title']),
        (string) (($item['seo_description'] ?? '') !== '' ? $item['seo_description'] : ($item['excerpt'] ?? $settings['site_tagline'])),
        $body,
        cms_multilingual_content_url_path('', (string) $item['content_type'], (string) $item['slug']),
        (string) $item['content_type'],
        $sourceId,
        is_string($item['robots'] ?? null) ? (string) $item['robots'] : null
    );
    cms_multilingual_write_html($directory, 'index.html', $document);
    cms_multilingual_store_source_output(
        $pdo,
        'entry:' . $sourceId,
        $sourceId,
        (string) $item['source_hash'],
        'published/fa-IR/' . $item['content_type'] . '/' . $item['slug'] . '/index.html',
        hash('sha256', $document)
    );
    return true;
}

/** Rebuild every published locale version for one source so canonical and hreflang stay reciprocal. */
function cms_multilingual_rebuild_source_equivalents(PDO $pdo, string $sourceId): int
{
    if (!cms_content_json_id_is_valid($sourceId)) throw new InvalidArgumentException('شناسه محتوای منبع معتبر نیست.');
    $query = $pdo->prepare(
        "SELECT * FROM mod_multilingual_entries
         WHERE source_content_id = :source_id AND status = 'published'
         ORDER BY locale"
    );
    $query->execute(['source_id' => $sourceId]);
    $count = 0;
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $entry) {
        cms_multilingual_rebuild_published_entry($pdo, $entry);
        $count++;
    }
    return $count;
}

/** Queue every published locale version for a source after its URL or publication state changes. */
function cms_multilingual_queue_source_equivalent_rebuilds(PDO $pdo, string $sourceId, string $reason): int
{
    if (!cms_content_json_id_is_valid($sourceId)
        || preg_match('/\\A[a-z0-9-]{1,80}\\z/D', $reason) !== 1) {
        throw new InvalidArgumentException('پارامترهای بازسازی نسخه‌های زبان معتبر نیستند.');
    }
    $statement = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'entry', e.source_content_id, e.locale, :reason, 'pending'
         FROM mod_multilingual_entries e
         INNER JOIN mod_multilingual_languages l ON l.locale = e.locale AND l.is_enabled = 1
         WHERE e.source_content_id = :source_id AND e.status = 'published'
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $statement->execute(['reason' => $reason, 'source_id' => $sourceId]);
    return $statement->rowCount();
}

/** Refresh source and target language switchers when the active language set changes. */
function cms_multilingual_queue_all_switcher_rebuilds(PDO $pdo, string $reason = 'language-list-changed'): int
{
    if (preg_match('/\\A[a-z0-9-]{1,80}\\z/D', $reason) !== 1) {
        throw new InvalidArgumentException('علت بازسازی زبان‌ها معتبر نیست.');
    }
    $source = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'entry', public_id, 'fa-IR', :reason, 'pending'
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
function cms_multilingual_rebuild_published_entry(PDO $pdo, array $entry): bool
{
    $robotsQuery = $pdo->prepare('SELECT robots FROM mod_multilingual_entries WHERE id = :id LIMIT 1');
    $robotsQuery->execute(['id' => (int) $entry['id']]);
    $entry['robots'] = $robotsQuery->fetchColumn() ?: null;
    $source = $pdo->prepare('SELECT source_hash, status FROM content_items WHERE public_id = :id');
    $source->execute(['id' => $entry['source_content_id']]);
    $sourceRow = $source->fetch(PDO::FETCH_ASSOC);
    if (!is_array($sourceRow)) {
        throw new RuntimeException('محتوای منبع ترجمه دیگر وجود ندارد.');
    }
    if ($sourceRow['status'] !== 'published') {
        $pdo->prepare(
            "UPDATE mod_multilingual_entries SET status = 'review', equivalence_verified = 0,
             verified_by = NULL, verified_at = NULL WHERE id = :id"
        )->execute(['id' => (int) $entry['id']]);
        $oldPath = (string) ($entry['html_path'] ?? '');
        $root = realpath(dirname(__DIR__, 2));
        if ($root !== false && preg_match('/\\Apublished\\/[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\/(?:page|article)\\/[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\\/index\\.html\\z/uD', $oldPath) === 1) {
            cms_multilingual_record_slug_redirect(
                $root,
                (string) $entry['locale'],
                (string) $entry['content_type'],
                (string) $entry['slug'],
                null,
                410
            );
            $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldPath);
            if (!is_link($file) && is_file($file) && cms_multilingual_path_within(realpath($file) ?: '', $root)) @unlink($file);
        }
        return false;
    }
    // Keep the old translated body live while refreshing only canonical and alternate links.
    // The translation job replaces the body after the new candidate has been validated.

    $privateRoot = realpath(CMS_PRIVATE_PATH);
    $bodyPath = (string) ($entry['body_html_path'] ?? '');
    if ($privateRoot === false
        || preg_match('/\\A(?:modules\\/multilingual\\/)?translations\\/' . preg_quote((string) $entry['locale'], '/') . '\\/' . preg_quote((string) $entry['content_type'], '/') . '\\/[\p{L}\p{M}\p{N}\x{200C}-]+\\.html\\z/uD', $bodyPath) !== 1) {
        throw new RuntimeException('مسیر بدنه HTML ترجمه معتبر نیست.');
    }
    $bodyFile = $privateRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $bodyPath);
    if (is_link($bodyFile) || !is_file($bodyFile) || !cms_multilingual_path_within(realpath($bodyFile) ?: '', $privateRoot)) {
        throw new RuntimeException('بدنه HTML ترجمه پیدا نشد.');
    }
    $body = file_get_contents($bodyFile);
    if (!is_string($body) || !hash_equals((string) $entry['body_html_hash'], hash('sha256', $body))) {
        throw new RuntimeException('هش بدنه HTML ترجمه با فایل ذخیره‌شده مطابقت ندارد.');
    }
    $equivalenceVerified = (int) ($entry['equivalence_verified'] ?? 0) === 1;
    if ($equivalenceVerified) {
        if (!is_string($sourceRow['source_hash'] ?? null)
            || !is_string($entry['source_hash'] ?? null)
            || !hash_equals((string) $sourceRow['source_hash'], (string) $entry['source_hash'])) {
            $equivalenceVerified = false;
        } else {
            try {
                cms_multilingual_assert_target_html_localized($body, (string) $entry['locale']);
            } catch (DomainException | InvalidArgumentException $bodyCoverageError) {
                $equivalenceVerified = false;
                error_log('Multilingual published HTML is not fully localized for ' . (string) $entry['source_content_id']
                    . '/' . (string) $entry['locale'] . ': ' . substr($bodyCoverageError->getMessage(), 0, 400));
            }
            if ($equivalenceVerified) {
                try {
                    $sourceContent = cms_content_json_load(
                        (string) $entry['content_type'],
                        (string) $entry['source_content_id']
                    );
                    if (is_array($sourceContent) && is_array($sourceContent['document']['content'] ?? null)) {
                        $sourceSegments = cms_multilingual_collect_segments($sourceContent['document']['content']);
                        $memoryQuery = $pdo->prepare(
                            'SELECT segment_id, path, source_hash, source_text, translation, status
                             FROM mod_multilingual_segment_memory
                             WHERE source_content_id = :source_id AND locale = :locale'
                        );
                        $memoryQuery->execute([
                            'source_id' => (string) $entry['source_content_id'],
                            'locale' => (string) $entry['locale'],
                        ]);
                        $memoryRows = $memoryQuery->fetchAll(PDO::FETCH_ASSOC);
                        try {
                            if (cms_multilingual_segment_delta($sourceSegments, $memoryRows, (string) $entry['locale']) !== []) {
                                $equivalenceVerified = false;
                            }
                        } catch (InvalidArgumentException $identityError) {
                            error_log('Multilingual segment coverage unavailable for ' . (string) $entry['source_content_id']
                                . '/' . (string) $entry['locale'] . ': ' . substr($identityError->getMessage(), 0, 400));
                        }
                    } else {
                        error_log('Multilingual segment coverage skipped because the private source JSON is unavailable for '
                            . (string) $entry['source_content_id'] . '/' . (string) $entry['locale']);
                    }
                } catch (Throwable $coverageError) {
                    error_log('Multilingual segment coverage unavailable for ' . (string) $entry['source_content_id']
                        . '/' . (string) $entry['locale'] . ': ' . substr($coverageError->getMessage(), 0, 400));
                }
            }
        }
        if (!$equivalenceVerified) {
            $pdo->prepare(
                'UPDATE mod_multilingual_entries
                 SET equivalence_verified = 0, verified_by = NULL, verified_at = NULL
                 WHERE id = :id AND equivalence_verified = 1'
            )->execute(['id' => (int) $entry['id']]);
            $entry['equivalence_verified'] = 0;
        }
    }
    $language = $pdo->prepare('SELECT direction FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1');
    $language->execute(['locale' => $entry['locale']]);
    $direction = $language->fetchColumn();
    if (!is_string($direction)) return false;
    $entryPrefix = cms_multilingual_language_prefix($pdo, (string) $entry['locale']);
    $canonicalPath = cms_multilingual_content_url_path($entryPrefix, (string) $entry['content_type'], (string) $entry['slug']);
    $document = cms_multilingual_build_document(
        $pdo,
        (string) $entry['locale'],
        $direction,
        (string) (($entry['seo_title'] ?? '') !== '' ? $entry['seo_title'] : $entry['title']),
        (string) ($entry['seo_description'] ?? $entry['excerpt'] ?? ''),
        $body,
        $canonicalPath,
        (string) $entry['content_type'],
        (string) $entry['source_content_id'],
        $equivalenceVerified
            ? (is_string($entry['robots'] ?? null) ? (string) $entry['robots'] : null)
            : 'noindex,follow'
    );
    $root = realpath(dirname(__DIR__, 2));
    if ($root === false) throw new RuntimeException('ریشه عمومی سایت در دسترس نیست.');
    $directory = cms_multilingual_ensure_directory(
        $root,
        ['published', (string) $entry['locale'], (string) $entry['content_type'], (string) $entry['slug']]
    );
    cms_multilingual_write_html($directory, 'index.html', $document);
    $relative = 'published/' . $entry['locale'] . '/' . $entry['content_type'] . '/' . $entry['slug'] . '/index.html';
    $pdo->prepare('UPDATE mod_multilingual_entries SET html_path = :path, html_hash = :hash WHERE id = :id')
        ->execute(['path' => $relative, 'hash' => hash('sha256', $document), 'id' => (int) $entry['id']]);
    try {
        cms_multilingual_record_equivalent_slug_aliases($pdo, $root, $entry, (string) $entry['slug']);
    } catch (Throwable $exception) {
        error_log('Multilingual equivalent slug aliases could not be rebuilt: ' . $exception->getMessage());
    }
    return true;
}

/** Build a multilingual XML sitemap from published source and verified target metadata. */
function cms_multilingual_build_sitemap(PDO $pdo, bool $includeTargets = true): string
{
    $origin = cms_multilingual_site_origin();
    if ($origin === '') throw new RuntimeException('دامنه اصلی سایت برای ساخت sitemap تنظیم نشده است.');
    $basePath = cms_multilingual_base_path();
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
        "SELECT robots FROM mod_multilingual_languages WHERE locale = 'fa-IR' AND is_source = 1 LIMIT 1"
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
        $homeRootUrls['fa-IR'] = $origin . $basePath . '/';
        $homeAlternateUrls['fa-IR'] = $homeRootUrls['fa-IR'];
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
    $homeDefault = $homeAlternateUrls['fa-IR'] ?? (reset($homeAlternateUrls) ?: '');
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
    if ($includeSource) $archiveUrls['fa-IR'] = $origin . $basePath . '/blog/';
    foreach ($languages as $language) {
        if (!str_starts_with((string) ($language['robots'] ?? 'index,follow'), 'index,')) continue;
        $archiveUrls[(string) $language['locale']] = $origin . $basePath . '/'
            . $language['url_prefix'] . '/articles/';
    }
    $archiveDefault = $archiveUrls['fa-IR'] ?? (reset($archiveUrls) ?: '');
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
            $versions['fa-IR'] = $origin . $basePath . '/'
                . cms_multilingual_content_url_path('', $type, (string) $source['slug']);
        }
        foreach ($translationsBySource[(string) $source['public_id']] ?? [] as $translation) {
            if ($translation['content_type'] !== $type) continue;
            $versions[(string) $translation['locale']] = $origin . $basePath . '/'
                . cms_multilingual_content_url_path((string) $translation['url_prefix'], $type, (string) $translation['slug']);
        }
        if ($versions === []) continue;
        $versionDefault = $versions['fa-IR'] ?? (reset($versions) ?: '');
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
    return cms_multilingual_with_publish_lock(static function () use ($pdo, $limit): array {
        cms_multilingual_recover_all_publish_journals($pdo);
        return cms_multilingual_process_queue_unlocked($pdo, $limit);
    });
}

/** Recover jobs abandoned by a terminated worker; callers must hold the publication lock. */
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
                    'SELECT public_id FROM content_items WHERE public_id = :source_id FOR UPDATE'
                );
                $sourceExists->execute(['source_id' => $job['target_key']]);
                if ($sourceExists->fetchColumn() === false) {
                    cms_multilingual_purge_deleted_source($pdo, (string) $job['target_key'], (string) $job['locale']);
                    if ($job['locale'] === 'fa-IR') $sourceArchiveDirty = true;
                    // A deleted source may have been the selected homepage or blog landing page.
                    // Refresh the DB-free route map before committing the purge and completing the job.
                    cms_multilingual_build_homepage_map($pdo);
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
            if ($job['locale'] !== 'fa-IR' && (int) $localeEnabled->fetchColumn() !== 1) {
                $pdo->prepare("UPDATE mod_multilingual_build_queue SET status = 'done' WHERE id = :id")
                    ->execute(['id' => (int) $job['id']]);
                if ($entryTransaction) $pdo->commit();
                $completed++;
                continue;
            }

            if ($job['target_type'] === 'entry' && $job['locale'] === 'fa-IR') {
                if (!cms_multilingual_build_source_entry($pdo, (string) $job['target_key'])) {
                    throw new RuntimeException('ساخت HTML فارسی برای صفحه منتشرشده تأیید نشد.');
                }
                $sourceArchiveDirty = true;
            } elseif ($job['target_type'] === 'entry') {
                $query = $pdo->prepare(
                    "SELECT * FROM mod_multilingual_entries
                     WHERE source_content_id = :source_id AND locale = :locale LIMIT 1"
                );
                $query->execute(['source_id' => $job['target_key'], 'locale' => $job['locale']]);
                $entry = $query->fetch(PDO::FETCH_ASSOC);
                if (is_array($entry) && $entry['status'] === 'published') {
                    cms_multilingual_rebuild_published_entry($pdo, $entry);
                }
            } elseif ($job['target_type'] === 'shared' && $job['locale'] !== 'fa-IR') {
                $sharedBuildResult = cms_multilingual_build_shared_chrome($pdo, (string) $job['locale'], true);
                if (($sharedBuildResult['status'] ?? '') === 'needs_translation') {
                    throw new DomainException('اجزای مشترک این زبان هنوز ترجمه کامل ندارند؛ بازسازی پس از دریافت ترجمه دوباره تلاش می‌شود.');
                }
                cms_multilingual_build_archive($pdo, (string) $job['locale']);
            } elseif ($job['target_type'] === 'site' && $job['locale'] === 'fa-IR') {
                cms_multilingual_build_shared_chrome($pdo, 'fa-IR', true);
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
            $pdo->prepare("UPDATE mod_multilingual_build_queue SET status = 'done' WHERE id = :id")
                ->execute(['id' => (int) $job['id']]);
            $pdo->prepare("DELETE FROM mod_multilingual_build_queue
                WHERE target_type = :type AND target_key = :target AND locale = :locale
                  AND status = 'failed' AND id <> :id")->execute([
                'type' => $job['target_type'], 'target' => $job['target_key'],
                'locale' => $job['locale'], 'id' => (int) $job['id'],
            ]);
            if ($entryTransaction) $pdo->commit();
            $completed++;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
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
    return ['processed' => $completed, 'failed' => $failed, 'remaining' => (int) $pdo->query(
        "SELECT COUNT(*) FROM mod_multilingual_build_queue WHERE status = 'pending'"
    )->fetchColumn()];
}

/** Mark shared chrome as changed whenever the menu or public site settings are edited. */
function cms_multilingual_queue_source_chrome(PDO $pdo): void
{
    $statement = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'source-chrome', 'fa-IR', 'language-list-changed', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $statement->execute();
}

/** Stable hash of every currently registered shared source string for one locale. */
function cms_multilingual_shared_source_hash(PDO $pdo, string $locale): string
{
    $package = cms_multilingual_export_shared($pdo, $locale);
    $parts = [];
    foreach ($package['segments'] as $segment) {
        $parts[] = $segment['key'] . ':' . $segment['source_hash'];
    }
    return hash('sha256', implode("\\n", $parts));
}

/** Enqueue shared component translation once per locale/source hash. */
function cms_multilingual_queue_shared_job(PDO $pdo, string $locale): void
{
    $sourceHash = cms_multilingual_shared_source_hash($pdo, $locale);
    $pdo->prepare(
        "UPDATE mod_multilingual_translation_jobs
         SET status = 'cancelled', last_error = 'Shared sources changed',
             updated_at = CURRENT_TIMESTAMP
         WHERE source_content_id = :shared_id AND locale = :locale
           AND source_hash <> :source_hash AND status IN ('pending','processing','failed')"
    )->execute([
        'shared_id' => CMS_MULTILINGUAL_SHARED_JOB_ID,
        'locale' => $locale,
        'source_hash' => $sourceHash,
    ]);
    $pdo->prepare(
        "INSERT INTO mod_multilingual_translation_jobs (source_content_id, locale, source_hash, status)
         SELECT :shared_id, :locale, :source_hash, 'pending'
         WHERE NOT EXISTS (
             SELECT 1 FROM mod_multilingual_translation_jobs
             WHERE source_content_id = :check_shared_id AND locale = :check_locale
               AND source_hash = :check_source_hash AND status IN ('pending','processing')
         )
         ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP"
    )->execute([
        'shared_id' => CMS_MULTILINGUAL_SHARED_JOB_ID,
        'locale' => $locale,
        'source_hash' => $sourceHash,
        'check_shared_id' => CMS_MULTILINGUAL_SHARED_JOB_ID,
        'check_locale' => $locale,
        'check_source_hash' => $sourceHash,
    ]);
}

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
    $translations = $pdo->prepare(
        "INSERT INTO mod_multilingual_translation_jobs (source_content_id, locale, source_hash, status)
         SELECT c.public_id, :locale, c.source_hash, 'pending'
         FROM content_items c
         LEFT JOIN mod_multilingual_entries e
           ON e.source_content_id = c.public_id AND e.locale = :entry_locale
         WHERE c.status = 'published'
           AND (e.id IS NULL OR e.source_hash IS NULL OR e.source_hash <> c.source_hash
                OR e.source_meta_hash IS NULL
                OR e.source_meta_hash <> SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, ''), CHAR(31), COALESCE(c.seo_title, ''), CHAR(31), COALESCE(c.seo_description, ''), CHAR(31), COALESCE(c.seo_keyword, '')), 256)
                OR e.status <> 'published' OR e.equivalence_verified <> 1)
           AND NOT EXISTS (
               SELECT 1 FROM mod_multilingual_translation_jobs j
               WHERE j.source_content_id = c.public_id AND j.locale = :job_locale
                 AND j.source_hash = c.source_hash AND j.status IN ('pending','processing')
           )
         ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP"
    );
    $translations->execute(['locale' => $locale, 'entry_locale' => $locale, 'job_locale' => $locale]);
    $restorePublished = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         SELECT 'entry', source_content_id, locale, 'locale-reactivated', 'pending'
         FROM mod_multilingual_entries
         WHERE locale = :locale AND status = 'published'
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $restorePublished->execute(['locale' => $locale]);
    cms_multilingual_queue_shared_job($pdo, $locale);
    return $statement->rowCount() + $translations->rowCount() + $restorePublished->rowCount();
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
         SELECT 'entry', public_id, 'fa-IR', 'locale-prefix-changed', 'pending'
         FROM content_items WHERE status = 'published'
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $sourceQueue->execute();
    $count += $sourceQueue->rowCount();
    $siteQueue = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'shared-chrome', :locale, 'locale-prefix-changed', 'pending'),
                ('site', 'source-chrome', 'fa-IR', 'locale-prefix-changed', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
    );
    $siteQueue->execute(['locale' => $locale]);
    return $count + $siteQueue->rowCount();
}

function cms_multilingual_queue_shared_refresh(PDO $pdo): void
{
    $sourceArchive = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'source-chrome', 'fa-IR', 'shared-source-changed', 'pending')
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
        cms_multilingual_queue_shared_job($pdo, $locale);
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
         VALUES ('site', 'source-chrome', 'fa-IR', :reason, 'pending')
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

    $archiveQueue = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'source-chrome', 'fa-IR', :reason, 'pending')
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
             SELECT 'entry', c.public_id, 'fa-IR', :reason, 'pending'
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

        $cancelOldJobs = $pdo->prepare(
            "UPDATE mod_multilingual_translation_jobs j
             INNER JOIN content_items c ON c.public_id = j.source_content_id
             SET j.status = 'cancelled',
                 j.last_error = CASE WHEN c.status <> 'published'
                     THEN 'Source is not published' ELSE 'Superseded by a newer source revision' END,
                 j.updated_at = CURRENT_TIMESTAMP
             WHERE c.public_id IN ($in)
               AND j.status IN ('pending','processing','failed')
               AND (c.status <> 'published' OR j.source_hash <> c.source_hash)"
        );
        $cancelOldJobs->execute($params);
        $affected += $cancelOldJobs->rowCount();

        $markStale = $pdo->prepare(
            "UPDATE mod_multilingual_entries e
             INNER JOIN content_items c ON c.public_id = e.source_content_id
             SET e.equivalence_verified = 0, e.verified_by = NULL, e.verified_at = NULL
             WHERE c.public_id IN ($in) AND e.status = 'published'
               AND (c.status <> 'published' OR e.source_hash <> c.source_hash
                    OR COALESCE(e.source_meta_hash, '') <> SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31), COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, ''), CHAR(31), COALESCE(c.seo_title, ''), CHAR(31), COALESCE(c.seo_description, ''), CHAR(31), COALESCE(c.seo_keyword, '')), 256))"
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
function cms_multilingual_recover_stale_translation_jobs(PDO $pdo): array
{
    if ($pdo->inTransaction()) throw new RuntimeException('بازیابی صف ترجمه به اتصال بدون تراکنش نیاز دارد.');
    $staleJobs = $pdo->query(
        "SELECT id, source_content_id, locale, source_hash, attempts
         FROM mod_multilingual_translation_jobs
         WHERE status = 'processing' AND updated_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 MINUTE)"
    )->fetchAll(PDO::FETCH_ASSOC);
    if ($staleJobs === []) return ['requeued' => 0, 'failed' => 0];
    $duplicateQuery = $pdo->prepare(
        "SELECT status FROM mod_multilingual_translation_jobs
         WHERE source_content_id = :source_id AND locale = :locale AND source_hash = :source_hash
           AND status IN ('pending','failed')"
    );
    $recoverStale = $pdo->prepare(
        "UPDATE mod_multilingual_translation_jobs SET status = :status,
            last_error = 'Worker lease expired', updated_at = CURRENT_TIMESTAMP
         WHERE id = :id AND status = 'processing'"
    );
    $deleteStale = $pdo->prepare(
        "DELETE FROM mod_multilingual_translation_jobs WHERE id = :id AND status = 'processing'"
    );
    $requeued = 0;
    $failed = 0;
    foreach ($staleJobs as $stale) {
        $duplicateQuery->execute([
            'source_id' => $stale['source_content_id'],
            'locale' => $stale['locale'],
            'source_hash' => $stale['source_hash'],
        ]);
        $duplicates = $duplicateQuery->fetchAll(PDO::FETCH_COLUMN);
        $hasPending = in_array('pending', $duplicates, true);
        $status = ((int) $stale['attempts'] >= 5 || $hasPending) ? 'failed' : 'pending';
        if ($status === 'failed' && in_array('failed', $duplicates, true)) {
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

/** Process automatic translation jobs when an optional provider is configured. */
function cms_multilingual_process_translation_jobs(PDO $pdo, int $limit = 5): array
{
    if ($limit < 1 || $limit > 25 || $pdo->inTransaction()) {
        throw new InvalidArgumentException('اندازه دسته ترجمه یا وضعیت تراکنش معتبر نیست.');
    }
    $configuration = cms_multilingual_provider_configuration();
    cms_multilingual_recover_stale_translation_jobs($pdo);
    $pendingDuplicate = $pdo->prepare(
        "SELECT 1 FROM mod_multilingual_translation_jobs
         WHERE source_content_id = :source_id AND locale = :locale AND source_hash = :source_hash
           AND status = 'pending' LIMIT 1"
    );

    if ($configuration === null) {
        return [
            'processed' => 0,
            'failed' => 0,
            'remaining' => (int) $pdo->query("SELECT COUNT(*) FROM mod_multilingual_translation_jobs WHERE status = 'pending'")->fetchColumn(),
            'provider_configured' => false,
        ];
    }

    $jobs = $pdo->query(
        "SELECT id, source_content_id, locale, source_hash, attempts
         FROM mod_multilingual_translation_jobs
         WHERE status = 'pending' AND attempts < 5
           AND TIMESTAMPDIFF(MINUTE, updated_at, CURRENT_TIMESTAMP) >=
               CASE attempts WHEN 0 THEN 0 WHEN 1 THEN 1 WHEN 2 THEN 2 WHEN 3 THEN 4 ELSE 8 END
         ORDER BY id ASC LIMIT " . (int) $limit
    )->fetchAll(PDO::FETCH_ASSOC);

    $completed = 0;
    $failed = 0;
    $localesToRefresh = [];
    $sourceIdsToRefresh = [];
    $claim = $pdo->prepare(
        "UPDATE mod_multilingual_translation_jobs
         SET status = 'processing', attempts = attempts + 1
         WHERE id = :id AND status = 'pending'"
    );
    foreach ($jobs as $job) {
        $claim->execute(['id' => (int) $job['id']]);
        if ($claim->rowCount() !== 1) continue;
        try {
            $activeLocale = $pdo->prepare(
                'SELECT 1 FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 AND is_source = 0'
            );
            $activeLocale->execute(['locale' => $job['locale']]);
            if ($activeLocale->fetchColumn() === false) {
                $pdo->prepare("UPDATE mod_multilingual_translation_jobs SET status = 'cancelled' WHERE id = :id AND status = 'processing'")
                    ->execute(['id' => (int) $job['id']]);
                continue;
            }
            if ((string) $job['source_content_id'] === CMS_MULTILINGUAL_SHARED_JOB_ID) {
                $sharedPackage = cms_multilingual_export_shared($pdo, (string) $job['locale']);
                $sharedHash = cms_multilingual_shared_source_hash($pdo, (string) $job['locale']);
                if (!hash_equals((string) $job['source_hash'], $sharedHash)) {
                    $pdo->prepare(
                        "UPDATE mod_multilingual_translation_jobs
                         SET status = 'cancelled', last_error = 'Shared sources changed'
                         WHERE id = :id AND status = 'processing'"
                    )->execute(['id' => (int) $job['id']]);
                    continue;
                }
                $knownShared = $pdo->prepare(
                    "SELECT source_hash, translation FROM mod_multilingual_shared
                     WHERE locale = :locale AND component_key = :key AND status = 'approved' LIMIT 1"
                );
                $deltaSegments = [];
                foreach ($sharedPackage['segments'] as $segment) {
                    $knownShared->execute(['locale' => $job['locale'], 'key' => $segment['key']]);
                    $known = $knownShared->fetch(PDO::FETCH_ASSOC);
                    $knownHash = is_array($known) ? (string) ($known['source_hash'] ?? '') : '';
                    $knownTranslation = is_array($known) ? (string) ($known['translation'] ?? '') : '';
                    $invalidKnownTranslation = !is_array($known)
                        || !cms_multilingual_target_translation_is_valid($knownTranslation, (string) $job['locale'])
                        || cms_multilingual_translation_is_source_copy((string) $segment['source'], $knownTranslation, (string) $job['locale'])
                        || !cms_multilingual_translation_preserves_protected_tokens((string) $segment['source'], $knownTranslation, (string) $job['locale']);
                    if (!is_string($knownHash) || !hash_equals($segment['source_hash'], $knownHash) || $invalidKnownTranslation) {
                        $deltaSegments[] = $segment;
                    }
                }
                if ($deltaSegments !== []) {
                    $sharedPackage['segments'] = $deltaSegments;
                    $translatedShared = cms_multilingual_provider_translate_shared($sharedPackage);
                    if (($translatedShared['target_locale'] ?? null) !== $job['locale']) {
                        throw new RuntimeException('پاسخ ترجمه اجزای مشترک متعلق به زبان دیگری است.');
                    }
                    $jobState = $pdo->prepare('SELECT status FROM mod_multilingual_translation_jobs WHERE id = :id');
                    $jobState->execute(['id' => (int) $job['id']]);
                    if ($jobState->fetchColumn() !== 'processing') continue;
                    cms_multilingual_import_shared($pdo, $translatedShared, true);
                }
                $chromeResult = cms_multilingual_build_shared_chrome($pdo, (string) $job['locale'], true);
                if (is_array($chromeResult) && ($chromeResult['status'] ?? '') === 'needs_translation') {
                    throw new RuntimeException('Shared header/footer still contains untranslated source text; the shared translation job remains incomplete.');
                }
                $localesToRefresh[(string) $job['locale']] = true;
                $pdo->prepare(
                    "UPDATE mod_multilingual_translation_jobs
                     SET status = 'done', last_error = NULL WHERE id = :id AND status = 'processing'"
                )->execute(['id' => (int) $job['id']]);
                $pdo->prepare("DELETE FROM mod_multilingual_translation_jobs
                    WHERE source_content_id = :source_id AND locale = :locale AND source_hash = :source_hash
                      AND status = 'failed' AND id <> :id")->execute([
                    'source_id' => $job['source_content_id'], 'locale' => $job['locale'],
                    'source_hash' => $job['source_hash'], 'id' => (int) $job['id'],
                ]);
                $completed++;
                continue;
            }

            $source = $pdo->prepare(
                'SELECT status, source_hash FROM content_items WHERE public_id = :id LIMIT 1'
            );
            $source->execute(['id' => $job['source_content_id']]);
            $current = $source->fetch(PDO::FETCH_ASSOC);
            if (!is_array($current) || $current['status'] !== 'published'
                || !is_string($current['source_hash'])
                || !hash_equals((string) $job['source_hash'], $current['source_hash'])) {
                $pdo->prepare(
                    "UPDATE mod_multilingual_translation_jobs
                     SET status = 'cancelled', last_error = 'Source changed or is not published'
                     WHERE id = :id"
                )->execute(['id' => (int) $job['id']]);
                continue;
            }

            $package = cms_multilingual_export_package(
                $pdo,
                (string) $job['source_content_id'],
                (string) $job['locale']
            );
            $translated = cms_multilingual_provider_translate($package);
            if (($translated['target']['locale'] ?? null) !== $job['locale']
                || ($translated['source']['content_id'] ?? null) !== $job['source_content_id']
                || ($translated['source']['sha256'] ?? null) !== $job['source_hash']) {
                throw new RuntimeException('پاسخ سرویس ترجمه متعلق به منبع یا زبان دیگری است.');
            }
            $jobState = $pdo->prepare('SELECT status FROM mod_multilingual_translation_jobs WHERE id = :id');
            $jobState->execute(['id' => (int) $job['id']]);
            if ($jobState->fetchColumn() !== 'processing') continue;
            cms_multilingual_import_and_store($pdo, $translated);
            $activeLocale->execute(['locale' => $job['locale']]);
            if ($activeLocale->fetchColumn() === false) {
                throw new RuntimeException('زبان مقصد هنگام انتشار غیرفعال شده است.');
            }
            cms_multilingual_publish_entry(
                $pdo,
                (string) $job['source_content_id'],
                (string) $job['locale'],
                0,
                true
            );
            $localesToRefresh[(string) $job['locale']] = true;
            $sourceIdsToRefresh[(string) $job['source_content_id']] = true;
            $pdo->prepare(
                "UPDATE mod_multilingual_translation_jobs
                 SET status = 'done', last_error = NULL WHERE id = :id AND status = 'processing'"
            )->execute(['id' => (int) $job['id']]);
            $pdo->prepare("DELETE FROM mod_multilingual_translation_jobs
                WHERE source_content_id = :source_id AND locale = :locale AND source_hash = :source_hash
                  AND status = 'failed' AND id <> :id")->execute([
                'source_id' => $job['source_content_id'], 'locale' => $job['locale'],
                'source_hash' => $job['source_hash'], 'id' => (int) $job['id'],
            ]);
            $completed++;
        } catch (Throwable $exception) {
            error_log('Multilingual translation job failed: ' . $exception->getMessage());
            $pendingDuplicate->execute([
                'source_id' => $job['source_content_id'],
                'locale' => $job['locale'],
                'source_hash' => $job['source_hash'],
            ]);
            $hasPending = $pendingDuplicate->fetchColumn() !== false;
            $pdo->prepare(
                "UPDATE mod_multilingual_translation_jobs
                 SET status = :status, last_error = :error, updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND status = 'processing'"
            )->execute([
                'status' => ((int) $job['attempts'] + 1 >= 5 || $hasPending) ? 'failed' : 'pending',
                'error' => substr($exception->getMessage(), 0, 500),
                'id' => (int) $job['id'],
            ]);
            $failed++;
        }
    }

    foreach (array_keys($localesToRefresh) as $locale) {
        try {
            cms_multilingual_build_archive($pdo, (string) $locale);
        } catch (Throwable $exception) {
            error_log('Multilingual archive rebuild after automatic translation failed: ' . $exception->getMessage());
            $pdo->prepare(
                "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
                 VALUES ('site', 'shared-chrome', :locale, 'translation-archive-retry', 'pending')
                 ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
            )->execute(['locale' => $locale]);
        }
    }
    foreach (array_keys($sourceIdsToRefresh) as $sourceId) {
        try {
            cms_multilingual_build_source_entry($pdo, (string) $sourceId);
            cms_multilingual_rebuild_source_equivalents($pdo, (string) $sourceId);
        } catch (Throwable $exception) {
            error_log('Multilingual alternate-link rebuild after automatic translation failed: ' . $exception->getMessage());
            cms_multilingual_queue_source_change($pdo, (string) $sourceId, 'translation-switcher-retry');
        }
    }
    if ($sourceIdsToRefresh !== []) {
        try {
            cms_multilingual_build_source_archive($pdo);
        } catch (Throwable $exception) {
            error_log('Persian archive rebuild after automatic translation failed: ' . $exception->getMessage());
        }
    }
    if ($completed > 0) {
        try {
            cms_multilingual_build_sitemap($pdo);
        } catch (Throwable $exception) {
            error_log('Multilingual sitemap rebuild after automatic translation failed: ' . $exception->getMessage());
        }
    }

    return [
        'processed' => $completed,
        'failed' => $failed,
        'remaining' => (int) $pdo->query("SELECT COUNT(*) FROM mod_multilingual_translation_jobs WHERE status = 'pending'")->fetchColumn(),
        'provider_configured' => true,
    ];
}

/** Cancel a queued or failed automatic translation without deleting its history. */
function cms_multilingual_cancel_translation_job(PDO $pdo, int $jobId): bool
{
    if ($jobId < 1) throw new InvalidArgumentException('شناسه کار ترجمه معتبر نیست.');
    $statement = $pdo->prepare(
        "UPDATE mod_multilingual_translation_jobs
         SET status = 'cancelled', updated_at = CURRENT_TIMESTAMP
         WHERE id = :id AND status IN ('pending','failed')"
    );
    $statement->execute(['id' => $jobId]);
    return $statement->rowCount() === 1;
}

function cms_multilingual_export_bundle(PDO $pdo): array
{
    if (!function_exists('cms_order_chatgpt_brand_reference')) {
        throw new RuntimeException('مرجع برند نصب فعال در هسته بارگذاری نشده است؛ تهیه بسته ترجمه متوقف شد.');
    }
    $brandReference = cms_order_chatgpt_brand_reference();
    if (!is_array($brandReference) || trim((string) ($brandReference['entrypoint'] ?? '')) === '') {
        throw new RuntimeException('مرجع برند نصب فعال معتبر نیست؛ تهیه بسته ترجمه متوقف شد.');
    }
    if (!cms_multilingual_site_seo_ready($pdo)) {
        throw new RuntimeException('تهیه بسته یکپارچه ترجمه تا تکمیل سئوی همه برگه‌ها و مقاله‌های منتشرشده مجاز نیست.');
    }
    $locales = $pdo->query(
        'SELECT locale FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale'
    )->fetchAll(PDO::FETCH_COLUMN);
    // Do not trust entry status/equivalence alone as proof that the body is
    // translated. Older entries could have been marked published while their
    // segment memory contained only a translated title or copied source text.
    // Scan published, SEO-ready sources and let export_package() calculate the
    // actual missing/changed body and metadata segments for each enabled locale.
    $deltaRows = $pdo->query(
        "SELECT c.public_id, l.locale
         FROM content_items c
         INNER JOIN mod_multilingual_languages l ON l.is_enabled = 1 AND l.is_source = 0
         WHERE c.status = 'published'
           AND TRIM(COALESCE(c.seo_title, '')) <> ''
           AND TRIM(COALESCE(c.seo_description, '')) <> ''
           AND TRIM(COALESCE(c.seo_keyword, '')) <> ''
         ORDER BY c.public_id, l.locale"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (count($deltaRows) > 20000) {
        throw new RuntimeException('بسته ترجمه از سقف ۲۰٬۰۰۰ محتوای تغییرکرده عبور کرده است؛ خروجی را به چند نوبت تقسیم کنید.');
    }
    $contentPackages = [];
    $sharedPackages = [];
    $pending = 0;
    foreach ($deltaRows as $delta) {
        $package = cms_multilingual_export_package(
            $pdo,
            (string) $delta['public_id'],
            (string) $delta['locale']
        );
        // Fully translated, unchanged entries produce no package and therefore
        // do not create empty repeat orders.
        if (($package['segments'] ?? []) === [] && ($package['metadata_segments'] ?? []) === []) {
            continue;
        }
        $contentPackages[] = $package;
        $pending++;
    }

    foreach ($locales as $locale) {
        $shared = cms_multilingual_export_shared($pdo, (string) $locale);
        $knownShared = $pdo->prepare(
            "SELECT component_key, source_hash, translation FROM mod_multilingual_shared
             WHERE locale = :locale AND status = 'approved'"
        );
        $knownShared->execute(['locale' => $locale]);
        $knownHashes = [];
        foreach ($knownShared->fetchAll(PDO::FETCH_ASSOC) as $knownRow) {
            $knownHashes[(string) $knownRow['component_key']] = [
                'source_hash' => (string) $knownRow['source_hash'],
                'translation' => (string) ($knownRow['translation'] ?? ''),
            ];
        }
        $deltaSegments = [];
        foreach ($shared['segments'] as $segment) {
            $known = $knownHashes[$segment['key']] ?? null;
            $copiedSource = is_array($known)
                && cms_multilingual_translation_is_source_copy(
                    (string) $segment['source'],
                    (string) $known['translation'],
                    (string) $locale
                );
            $invalidStoredTranslation = is_array($known)
                && !cms_multilingual_translation_preserves_protected_tokens(
                    (string) $segment['source'],
                    (string) $known['translation'],
                    (string) $locale
                );
            if (!is_array($known) || !hash_equals($segment['source_hash'], (string) $known['source_hash'])
                || $copiedSource || $invalidStoredTranslation) {
                $deltaSegments[] = $segment;
                $pending++;
            }
        }
        if ($deltaSegments !== []) {
            $shared['segments'] = $deltaSegments;
            $shared['delta'] = true;
            $sharedPackages[] = $shared;
        }
    }

    return [
        'format' => 'kaveh-translation-bundle',
        'schema' => 2,
        'source_locale' => 'fa-IR',
        'created_at' => gmdate('c'),
        'brand_reference' => $brandReference,
        'pending_count' => $pending,
        'content_packages' => $contentPackages,
        'shared_packages' => $sharedPackages,
        'instructions' => [
            'This is a delta bundle. Translate only the included content packages and shared segments.',
            'Each content package has its own fixed target.locale. Never mix target languages.',
            'Preserve every segment id, path, source and source hash. Fill translation fields and target metadata.',
            'For every package, return every requested segment exactly once with a non-empty translation; never omit, duplicate, merge, split, reorder, or invent segments.',
            'Preserve every numeric value, decimal value, range and sequence exactly, but use the target locale digit convention: English must use ASCII digits (30, 250, 1400), never Persian or Arabic-Indic digits; Arabic must preserve the exact source digit glyphs and never convert them between Persian, Arabic-Indic or Latin forms. Do not spell out numbers written as digits in the source; if an ordinal or number is written in words, translate it in words and do not introduce new digits. Never change values, reorder numbers or convert Solar Hijri years/dates to Gregorian.',
            'Translate measurement units and surrounding wording naturally for the target locale (for example, ۲۵ میکرون may become 25 microns and ۵۰۰ میلی‌متر may become 500 mm in English), while preserving every numeric value, its order and physical dimension. Never convert microns to millimeters, kilograms to grams or otherwise change the measurement scale. Percent signs may use the target locale convention.',
            'Preserve every technical abbreviation, product code and Latin token found in the source or brand_reference.documents exactly. Keep Latin tokens separate from RTL-script letters with spaces; never attach a conjunction or preposition directly to a code.',
            'Run a final completeness and consistency check before returning: compare input and output segment IDs one by one, check for accidental duplicate or source-copied translations, preserve protected tokens and numeric values/order/measurement dimensions, and keep source fields and hashes unchanged. Digit glyphs may follow the target locale.',
            'If the source snapshot appears inconsistent or a segment cannot be translated reliably, report the exact issue; never fabricate a replacement source or modify source identifiers, revisions or hashes.',
            'Translate all visible text and accessibility attributes, including image alt, title, aria-label and placeholder. Translate country names to the conventional target-language name (for example, Türkiye becomes Turkey in English and «پرچم ترکیه» becomes Flag of Turkey).',
            'Read the active site brand_reference documents attached to this bundle before translating company, brand or product names. Use only approved public forms and product terminology from those documents; keep distinct products and materials separate. Do not leave Persian source copy in any non-Persian target language. For Arabic, use standard Arabic spellings and do not retain Persian-specific letters. If an official English or Arabic legal name is not confirmed there, do not invent one; use the approved public brand/site name.',
            'Use segment context hints such as role=button, role=heading and role=paragraph when choosing wording. For page-builder pages, preserve visual compactness: keep button labels concise and close to the source visual width (aim for no more than about 20% expansion when meaning allows), keep headings short, preserve existing explicit line breaks and avoid adding a visual line. Articles may use freer, fuller phrasing.',
            'Preserve all HTML tags, classes, URLs, image sources, layout and non-translatable attributes exactly. Translate only text nodes and the designated accessibility values alt, title, aria-label and placeholder.',
            'Shared segments are global navigation/footer/site strings. Translate each key once; never duplicate them per page.',
            'Return this exact bundle structure as valid UTF-8 JSON. Do not remove unchanged or unknown fields.',
        ],
    ];
}

/** Validate and import a delta bundle, then publish only its changed translated entries. */
function cms_multilingual_import_bundle(PDO $pdo, array $bundle, int $actorId): array
{
    if (($bundle['format'] ?? null) !== 'kaveh-translation-bundle'
        || !in_array(($bundle['schema'] ?? null), [1, 2], true)
        || ($bundle['source_locale'] ?? null) !== 'fa-IR'
        || !is_array($bundle['content_packages'] ?? null)
        || !array_is_list($bundle['content_packages'])
        || !is_array($bundle['shared_packages'] ?? null)
        || !array_is_list($bundle['shared_packages'])
        || $actorId < 1
        || count($bundle['content_packages']) > 20000
        || count($bundle['shared_packages']) > 100) {
        throw new InvalidArgumentException('ساختار بسته یکپارچه ترجمه معتبر نیست.');
    }
    if (($bundle['shared_packages'] ?? []) !== [] && !cms_multilingual_site_seo_ready($pdo)) {
        throw new RuntimeException('ورود ترجمه اجزای مشترک سایت تا تکمیل سئوی همه برگه‌ها و مقاله‌های منتشرشده مجاز نیست.');
    }

    // Validate the entire bundle before writing any translated body or shared data.
    $seenContent = [];
    $seenSlugs = [];
    $slugsByLocale = [];
    foreach ($bundle['content_packages'] as $package) {
        if (!is_array($package)) throw new InvalidArgumentException('یکی از بسته‌های محتوا معتبر نیست.');
        $validated = cms_multilingual_import_package($pdo, $package);
        $contentKey = $validated['source_content_id'] . ':' . $validated['locale'];
        $slugKey = $validated['locale'] . ':' . $validated['metadata']['slug'];
        if (isset($seenContent[$contentKey]) || isset($seenSlugs[$slugKey])) {
            throw new InvalidArgumentException('بسته شامل محتوای تکراری یا نامک تکراری در یک زبان است.');
        }
        if (($validated['source_status'] ?? null) !== 'published') {
            throw new InvalidArgumentException('فقط محتوای فارسی منتشرشده را می‌توان در بسته گروهی منتشر کرد.');
        }
        $seenContent[$contentKey] = true;
        $seenSlugs[$slugKey] = true;
        $slugsByLocale[$validated['locale']][$validated['metadata']['slug']] = $validated['source_content_id'];
    }
    // Check existing slug ownership in bounded queries rather than one query per page.
    foreach ($slugsByLocale as $locale => $localeSlugs) {
        foreach (array_chunk(array_keys($localeSlugs), 500) as $slugChunk) {
            $placeholders = implode(',', array_fill(0, count($slugChunk), '?'));
            $owners = $pdo->prepare(
                'SELECT slug, source_content_id FROM mod_multilingual_entries WHERE locale = ? AND slug IN (' . $placeholders . ')'
            );
            $owners->execute(array_merge([$locale], $slugChunk));
            foreach ($owners->fetchAll(PDO::FETCH_ASSOC) as $owner) {
                if (($localeSlugs[$owner['slug']] ?? null) !== $owner['source_content_id']) {
                    throw new InvalidArgumentException('نامک ترجمه با محتوای دیگری در همان زبان تداخل دارد.');
                }
            }
        }
    }
    $seenSharedLocales = [];
    foreach ($bundle['shared_packages'] as $package) {
        if (!is_array($package)
            || ($package['format'] ?? null) !== 'kaveh-shared-translation-package'
            || ($package['schema'] ?? null) !== 1
            || ($package['source_locale'] ?? null) !== 'fa-IR'
            || !is_string($package['target_locale'] ?? null)
            || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $package['target_locale']) !== 1
            || $package['target_locale'] === 'fa-IR'
            || !is_array($package['segments'] ?? null)
            || !array_is_list($package['segments'])) {
            throw new InvalidArgumentException('یکی از بسته‌های اجزای مشترک معتبر نیست.');
        }
        $locale = $package['target_locale'];
        if (isset($seenSharedLocales[$locale])) {
            throw new InvalidArgumentException('برای هر زبان فقط یک بسته اجزای مشترک مجاز است.');
        }
        $seenSharedLocales[$locale] = true;
        $enabled = $pdo->prepare(
            'SELECT 1 FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 AND is_source = 0'
        );
        $enabled->execute(['locale' => $locale]);
        if ($enabled->fetchColumn() === false) throw new InvalidArgumentException('زبان مشترک بسته فعال نیست.');
        $current = [];
        foreach (cms_multilingual_shared_sources($pdo) as $item) $current[$item['key']] = $item['source'];
        $seen = [];
        foreach ($package['segments'] as $segment) {
            if (!is_array($segment)
                || !is_string($segment['key'] ?? null)
                || !is_string($segment['id'] ?? null)
                || !is_string($segment['source'] ?? null)
                || !is_string($segment['source_hash'] ?? null)
                || !is_string($segment['translation'] ?? null)
                || !isset($current[$segment['key']])
                || isset($seen[$segment['key']])
                || $current[$segment['key']] !== $segment['source']
                || !hash_equals(hash('sha256', $current[$segment['key']]), $segment['source_hash'])
                || $segment['id'] !== 'sh_' . substr(hash('sha256', $segment['key']), 0, 20)
                || trim($segment['translation']) === ''
                || strlen($segment['translation']) > 2000
                || preg_match('//u', $segment['translation']) !== 1) {
                throw new InvalidArgumentException('یکی از قطعه‌های مشترک ناقص، تکراری یا قدیمی است.');
            }
            $seen[$segment['key']] = true;
        }
    }

    $published = 0;
    $sharedCount = 0;
    $localesToRefresh = [];
    $localesWithSharedChanges = [];
    $sourceIdsToRefresh = [];
    $publishFailure = null;
    $sharedJobsToFinalize = [];
    foreach ($bundle['shared_packages'] as $package) {
        $sharedCount += cms_multilingual_import_shared($pdo, $package, true);
        $locale = (string) $package['target_locale'];
        $sharedJobsToFinalize[$locale] = cms_multilingual_shared_source_hash($pdo, $locale);
        $localesToRefresh[$locale] = true;
        $localesWithSharedChanges[$locale] = true;
    }
    try {
        foreach ($bundle['content_packages'] as $package) {
            // Re-read and validate one source at a time so memory remains bounded for large bundles.
            $result = cms_multilingual_import_and_store($pdo, $package);
            $localesToRefresh[$result['locale']] = true;
        }
    } catch (Throwable $stagingFailure) {
        // Shared translations are committed independently before content staging.
        // If a later page fails, do not strand their job in "processing": build the
        // shared chrome and record whether it is genuinely complete before retrying
        // the failed content package.
        foreach ($sharedJobsToFinalize as $locale => $sourceHash) {
            $sharedStatus = 'done';
            $sharedError = null;
            try {
                $chromeResult = cms_multilingual_build_shared_chrome($pdo, (string) $locale, true);
                if (is_array($chromeResult) && ($chromeResult['status'] ?? '') === 'needs_translation') {
                    $sharedStatus = 'failed';
                    $sharedError = 'Shared header/footer still contains untranslated source text';
                }
            } catch (Throwable $sharedBuildFailure) {
                $sharedStatus = 'failed';
                $sharedError = substr($sharedBuildFailure->getMessage(), 0, 500);
            }
            try {
                $pdo->prepare(
                    "UPDATE mod_multilingual_translation_jobs
                     SET status = :status, last_error = :error
                     WHERE source_content_id = :shared_id AND locale = :locale
                       AND source_hash = :source_hash AND status IN ('pending','processing','failed')"
                )->execute([
                    'status' => $sharedStatus,
                    'error' => $sharedError,
                    'shared_id' => CMS_MULTILINGUAL_SHARED_JOB_ID,
                    'locale' => (string) $locale,
                    'source_hash' => (string) $sourceHash,
                ]);
            } catch (Throwable $sharedJobUpdateFailure) {
                error_log('Multilingual shared job finalization failed after content staging error: '
                    . substr($sharedJobUpdateFailure->getMessage(), 0, 500));
            }
        }
        throw $stagingFailure;
    }

    // One locale fragment serves every page. Rebuild it once, even if thousands
    // of content packages are included in this import.
    foreach (array_keys($localesToRefresh) as $locale) {
        $chromeResult = cms_multilingual_build_shared_chrome($pdo, $locale, isset($localesWithSharedChanges[$locale]));
        if (array_key_exists($locale, $sharedJobsToFinalize)) {
            $needsTranslation = is_array($chromeResult) && ($chromeResult['status'] ?? '') === 'needs_translation';
            $pdo->prepare(
                "UPDATE mod_multilingual_translation_jobs
                 SET status = :status, last_error = :error
                 WHERE source_content_id = :shared_id AND locale = :locale
                   AND source_hash = :source_hash AND status IN ('pending','processing','failed')"
            )->execute([
                'status' => $needsTranslation ? 'failed' : 'done',
                'error' => $needsTranslation ? 'Shared header/footer still contains untranslated source text' : null,
                'shared_id' => CMS_MULTILINGUAL_SHARED_JOB_ID,
                'locale' => $locale,
                'source_hash' => $sharedJobsToFinalize[$locale],
            ]);
        }
    }
    // Each page publication has its own filesystem journal and database
    // transaction. If a later page fails, finalize every earlier successful
    // publication before propagating the original failure so its sitemap,
    // archives and source-language alternates are not left stale.
    foreach ($bundle['content_packages'] as $package) {
        try {
            cms_multilingual_publish_entry(
                $pdo,
                (string) $package['source']['content_id'],
                (string) $package['target']['locale'],
                $actorId,
                true
            );
            $published++;
            $localesToRefresh[(string) $package['target']['locale']] = true;
            $sourceIdsToRefresh[(string) $package['source']['content_id']] = true;
            $pdo->prepare(
                "UPDATE mod_multilingual_translation_jobs
                 SET status = 'done', last_error = NULL
                 WHERE source_content_id = :source_id AND locale = :locale
                   AND source_hash = :source_hash AND status IN ('pending','processing','failed')"
            )->execute([
                'source_id' => (string) $package['source']['content_id'],
                'locale' => (string) $package['target']['locale'],
                'source_hash' => (string) $package['source']['sha256'],
            ]);
        } catch (Throwable $exception) {
            $publishFailure = $exception;
            break;
        }
    }
    foreach (array_keys($localesToRefresh) as $locale) {
        if ($locale === 'fa-IR') continue;
        try {
            cms_multilingual_build_archive($pdo, $locale);
        } catch (Throwable $exception) {
            error_log('Multilingual archive rebuild deferred after bundle import: ' . $exception->getMessage());
            $pdo->prepare(
                "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
                 VALUES ('site', 'archive-after-publish', :locale, 'archive-after-publish', 'pending')
                 ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
            )->execute(['locale' => $locale]);
        }
    }
    // A source page's language switcher depends on its published translations.
    if ($sourceIdsToRefresh !== []) {
        cms_multilingual_queue_source_changes($pdo, array_keys($sourceIdsToRefresh), 'translation-published');
    }
    if ($sourceIdsToRefresh !== []) {
        try {
            cms_multilingual_build_source_archive($pdo);
        } catch (Throwable $exception) {
            error_log('Persian archive rebuild deferred after bundle import: ' . $exception->getMessage());
        }
    }
    try {
        cms_multilingual_build_sitemap($pdo);
    } catch (Throwable $exception) {
        error_log('Multilingual sitemap rebuild deferred after bundle import: ' . $exception->getMessage());
        $pdo->prepare(
            "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
             VALUES ('site', 'sitemap-refresh', 'fa-IR', 'sitemap-refresh', 'pending')
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
        )->execute();
    }

    if ($publishFailure instanceof Throwable) {
        throw $publishFailure;
    }

    return [
        'content_count' => $published,
        'shared_count' => $sharedCount,
        'locale_count' => count($localesToRefresh),
    ];
}
