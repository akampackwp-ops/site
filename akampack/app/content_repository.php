<?php
declare(strict_types=1);

require_once __DIR__ . '/content_json.php';
require_once __DIR__ . '/media_repository.php';

/**
 * Validate content metadata before it reaches SQL.
 * Slugs preserve Unicode letters and digits; whitespace is normalized to hyphens.
 */
function cms_content_slug_is_valid(string $slug): bool
{
    return strlen($slug) <= 190
        && preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $slug) === 1;
}

function cms_content_slug_from_title(string $title): string
{
    $slug = strtolower(trim($title));
    $slug = preg_replace('/\\s+/u', '-', $slug) ?? $slug;
    $slug = preg_replace('/[^\\p{L}\\p{N}-]+/u', '-', $slug) ?? $slug;
    $slug = preg_replace('/-+/u', '-', $slug) ?? $slug;
    return trim($slug, '-');
}

/**
 * Persist stable IDs for every page-builder section when canonical Persian JSON is saved.
 * Existing IDs are preserved; legacy sections without IDs inherit the prior same-index
 * section ID when its type matches, otherwise a new random ID is assigned once.
 */
function cms_content_repository_ensure_section_ids(array $content, ?array $previousContent = null): array
{
    $sections = $content['sections'] ?? null;
    if (!is_array($sections) || !array_is_list($sections)) return $content;
    if (count($sections) > 50) throw new InvalidArgumentException('Content sections exceed the supported limit.');

    $previousSections = is_array($previousContent['sections'] ?? null)
        && array_is_list($previousContent['sections'])
        ? $previousContent['sections'] : [];
    $seen = [];
    foreach ($sections as $index => $section) {
        if (!is_array($section) || array_is_list($section)) continue;
        $sectionId = $section['section_id'] ?? '';
        if (!is_string($sectionId)) {
            throw new InvalidArgumentException('Content section identity must be a string.');
        }
        if ($sectionId !== '' && preg_match('/\\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}\\z/D', $sectionId) !== 1) {
            throw new InvalidArgumentException('Content section identity is invalid.');
        }
        if ($sectionId === '') {
            $previous = $previousSections[$index] ?? null;
            $previousId = is_array($previous) ? ($previous['section_id'] ?? '') : '';
            $sameType = is_array($previous)
                && is_string($previous['type'] ?? null)
                && is_string($section['type'] ?? null)
                && $previous['type'] === $section['type'];
            if ($sameType && is_string($previousId)
                && preg_match('/\\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}\\z/D', $previousId) === 1
                && !isset($seen[$previousId])) {
                $sectionId = $previousId;
            } else {
                $sectionId = 'sec-' . bin2hex(random_bytes(8));
            }
        }
        if (isset($seen[$sectionId])) {
            throw new InvalidArgumentException('Content section identities must be unique.');
        }
        $seen[$sectionId] = true;
        $section['section_id'] = $sectionId;
        $sections[$index] = $section;
    }
    $content['sections'] = $sections;
    return $content;
}

function cms_content_metadata_validate(array $input): array
{
    $allowedKeys = ['content_type', 'title', 'slug', 'excerpt', 'seo_keyword', 'seo_title', 'seo_description', 'robots', 'category_ids'];
    foreach (array_keys($input) as $key) {
        if (!is_string($key) || !in_array($key, $allowedKeys, true)) {
            throw new InvalidArgumentException('Content metadata contains an unsupported field.');
        }
    }
    $type = $input['content_type'] ?? null;
    $title = $input['title'] ?? null;
    $slug = $input['slug'] ?? null;
    $excerpt = $input['excerpt'] ?? null;
    $seoKeyword = $input['seo_keyword'] ?? null;
    $seoTitle = $input['seo_title'] ?? null;
    $seoDescription = $input['seo_description'] ?? null;
    $robots = $input['robots'] ?? null;
    $categoryIds = $input['category_ids'] ?? [];

    if (!is_string($type) || !cms_content_json_type_is_valid($type)
        || !is_string($title) || !is_string($slug)
        || ($excerpt !== null && !is_string($excerpt))
        || ($seoKeyword !== null && !is_string($seoKeyword))
        || ($seoTitle !== null && !is_string($seoTitle))
        || ($seoDescription !== null && !is_string($seoDescription))
        || ($robots !== null && !is_string($robots))
        || !is_array($categoryIds) || !array_is_list($categoryIds)) {
        throw new InvalidArgumentException('Content metadata fields have invalid types.');
    }

    $title = trim($title);
    $slug = trim($slug);
    if ($slug === '') {
        $slug = cms_content_slug_from_title($title);
    } else {
        $slug = strtolower($slug);
        $slug = preg_replace('/\\s+/u', '-', $slug) ?? $slug;
        $slug = preg_replace('/[^\\p{L}\\p{N}-]+/u', '-', $slug) ?? $slug;
        $slug = preg_replace('/-+/u', '-', $slug) ?? $slug;
        $slug = trim($slug, '-');
    }
    $excerpt = $excerpt === null ? null : trim($excerpt);
    $seoKeyword = $seoKeyword === null ? null : trim($seoKeyword);
    $seoTitle = $seoTitle === null ? null : trim($seoTitle);
    $seoDescription = $seoDescription === null ? null : trim($seoDescription);
    $robots = $robots === null ? null : trim($robots);
    if ($robots === '') $robots = null;

    $length = static function (string $value): int {
        if (preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException('Content metadata must be valid UTF-8.');
        }
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }
        $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($characters)) {
            throw new InvalidArgumentException('Content metadata length could not be checked.');
        }
        return count($characters);
    };

    if ($title === '' || $length($title) > 360
        || !cms_content_slug_is_valid($slug)
        || ($excerpt !== null && ($length($excerpt) > 65535 || strlen($excerpt) > 65535))
        || ($seoKeyword !== null && $length($seoKeyword) > 255)
        || ($seoTitle !== null && $length($seoTitle) > 360)
        || ($seoDescription !== null && $length($seoDescription) > 500)
        || ($robots !== null && !in_array($robots, ['index,follow', 'index,nofollow', 'noindex,follow', 'noindex,nofollow'], true))) {
        throw new InvalidArgumentException('Content title, slug, excerpt or SEO metadata is outside its allowed range.');
    }

    $normalizedCategoryIds = [];
    foreach ($categoryIds as $categoryId) {
        if ((!is_int($categoryId) && !(is_string($categoryId) && preg_match('/\\A[1-9][0-9]{0,18}\\z/D', $categoryId) === 1))
            || (int) $categoryId < 1 || (string) (int) $categoryId !== (string) $categoryId) {
            throw new InvalidArgumentException('Article categories contain an invalid identifier.');
        }
        $normalizedCategoryIds[] = (int) $categoryId;
    }
    if (count($normalizedCategoryIds) > 50
        || count(array_unique($normalizedCategoryIds)) !== count($normalizedCategoryIds)
        || ($type !== 'article' && $normalizedCategoryIds !== [])) {
        throw new InvalidArgumentException('Article categories are invalid for this content type.');
    }

    return [
        'content_type' => $type,
        'title' => $title,
        'slug' => $slug,
        'excerpt' => $excerpt === '' ? null : $excerpt,
        'seo_keyword' => $seoKeyword === '' ? null : $seoKeyword,
        'seo_title' => $seoTitle === '' ? null : $seoTitle,
        'seo_description' => $seoDescription === '' ? null : $seoDescription,
        'robots' => $robots,
        'category_ids' => $normalizedCategoryIds,
    ];
}


/** Return whether both tables from migration 018 are present in the active database. */
function cms_content_category_schema_ready(PDO $pdo): bool
{
    $statement = $pdo->query(
        "SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN ('content_categories', 'content_item_categories')"
    );
    return (int) $statement->fetchColumn() === 2;
}

/** Return the centrally managed categories in stable alphabetical order. */
function cms_content_category_list(PDO $pdo): array
{
    return $pdo->query(
        'SELECT id, name, slug, description, created_at, updated_at
         FROM content_categories ORDER BY name ASC, id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);
}

/** Ensure every selected category exists before any content source is written. */
function cms_content_category_validate_ids(PDO $pdo, string $contentType, array $categoryIds): array
{
    if ($contentType !== 'article' && $categoryIds !== []) {
        throw new InvalidArgumentException('Only articles can be assigned to categories.');
    }
    if ($categoryIds === []) return [];
    $placeholders = [];
    $parameters = [];
    foreach (array_values($categoryIds) as $index => $categoryId) {
        $key = 'category_' . $index;
        $placeholders[] = ':' . $key;
        $parameters[$key] = $categoryId;
    }
    $statement = $pdo->prepare(
        'SELECT id FROM content_categories WHERE id IN (' . implode(',', $placeholders) . ')'
    );
    $statement->execute($parameters);
    $found = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    sort($found);
    $expected = array_values(array_map('intval', $categoryIds));
    sort($expected);
    if ($found !== $expected) {
        throw new InvalidArgumentException('One or more selected article categories no longer exist.');
    }
    return $expected;
}

/** Replace the many-to-many category relation inside the caller's SQL transaction. */
function cms_content_category_sync(PDO $pdo, int $contentItemId, array $categoryIds): void
{
    $delete = $pdo->prepare('DELETE FROM content_item_categories WHERE content_item_id = :content_id');
    $delete->execute(['content_id' => $contentItemId]);
    if ($categoryIds === []) return;
    $insert = $pdo->prepare(
        'INSERT INTO content_item_categories (content_item_id, category_id) VALUES (:content_id, :category_id)'
    );
    foreach ($categoryIds as $categoryId) {
        $insert->execute(['content_id' => $contentItemId, 'category_id' => $categoryId]);
    }
}

/** Validate and persist one centrally managed article category. */
function cms_content_category_save(PDO $pdo, int $actorId, ?int $categoryId, mixed $name, mixed $slug, mixed $description): int
{
    if ($actorId < 1 || $pdo->inTransaction()
        || !is_string($name) || !is_string($slug)
        || ($description !== null && !is_string($description))) {
        throw new InvalidArgumentException('Category fields or actor are invalid.');
    }
    $name = trim($name);
    $slug = trim($slug);
    if ($slug === '') $slug = cms_content_slug_from_title($name);
    else $slug = strtolower($slug);
    $slug = preg_replace('/\\s+/u', '-', $slug) ?? $slug;
    $slug = preg_replace('/[^\\p{L}\\p{N}-]+/u', '-', $slug) ?? $slug;
    $slug = preg_replace('/-+/u', '-', $slug) ?? $slug;
    $slug = trim($slug, '-');
    $description = $description === null ? '' : trim($description);
    if ($name === '' || preg_match('//u', $name) !== 1
        || (function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name)) > 190
        || !cms_content_slug_is_valid($slug) || strlen($description) > 5000 || preg_match('//u', $description) !== 1
        || ($categoryId !== null && $categoryId < 1)) {
        throw new InvalidArgumentException('Category name, slug or description is outside its allowed range.');
    }
    $previousSlug = null;
    $lockSuffix = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $pdo->beginTransaction();
    try {
        if (!function_exists('cms_authorization_lock_permission')
            || !cms_authorization_lock_permission($pdo, $actorId, 'content.manage')) {
            throw new RuntimeException('Content-management permission was revoked.');
        }
        if ($categoryId === null) {
            $statement = $pdo->prepare(
                'INSERT INTO content_categories (name, slug, description) VALUES (:name, :slug, :description)'
            );
            $statement->execute(['name' => $name, 'slug' => $slug, 'description' => $description === '' ? null : $description]);
            $categoryId = (int) $pdo->lastInsertId();
        } else {
            $exists = $pdo->prepare('SELECT id FROM content_categories WHERE id = :id' . $lockSuffix);
            $exists->execute(['id' => $categoryId]);
            if (!$exists->fetchColumn()) throw new InvalidArgumentException('Category was not found.');
            $oldSlugQuery = $pdo->prepare('SELECT slug FROM content_categories WHERE id = :id LIMIT 1');
            $oldSlugQuery->execute(['id' => $categoryId]);
            $previousSlug = $oldSlugQuery->fetchColumn();
            $statement = $pdo->prepare(
                'UPDATE content_categories SET name = :name, slug = :slug, description = :description WHERE id = :id'
            );
            $statement->execute(['name' => $name, 'slug' => $slug, 'description' => $description === '' ? null : $description, 'id' => $categoryId]);
        }
        if (function_exists('cms_multilingual_queue_archive_rebuilds')) {
            cms_multilingual_queue_archive_rebuilds($pdo);
        }
        if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo, 'categories', $slug, 'active', $actorId);
        $pdo->commit();
        if (is_string($previousSlug) && $previousSlug !== $slug
            && function_exists('cms_redirect_record_category_slug_change')) {
            cms_redirect_record_category_slug_change($pdo, $categoryId, $previousSlug, $slug);
        }
        return $categoryId;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

/** Refuse category deletion while articles still reference it. */
function cms_content_category_delete(PDO $pdo, int $actorId, int $categoryId): void
{
    if ($actorId < 1 || $categoryId < 1 || $pdo->inTransaction()) {
        throw new InvalidArgumentException('Category deletion request is invalid.');
    }
    $lockSuffix = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $pdo->beginTransaction();
    try {
        if (!function_exists('cms_authorization_lock_permission')
            || !cms_authorization_lock_permission($pdo, $actorId, 'content.manage')) {
            throw new RuntimeException('Content-management permission was revoked.');
        }
        $categoryLock = $pdo->prepare('SELECT id,slug FROM content_categories WHERE id = :id' . $lockSuffix);
        $categoryLock->execute(['id' => $categoryId]);
        $categoryRow = $categoryLock->fetch(PDO::FETCH_ASSOC);
        if (!is_array($categoryRow)) throw new InvalidArgumentException('Category was not found.');
        $deletedCategorySlug = (string) $categoryRow['slug'];
        $defaultCategory = cms_content_default_article_category_id($pdo);
        if ($defaultCategory === $categoryId) {
            throw new RuntimeException('این دسته‌بندی به‌عنوان دسته پیش‌فرض مقالات انتخاب شده است؛ ابتدا دسته پیش‌فرض دیگری تعیین کنید.');
        }
        $usage = $pdo->prepare('SELECT COUNT(*) FROM content_item_categories WHERE category_id = :id');
        $usage->execute(['id' => $categoryId]);
        if ((int) $usage->fetchColumn() > 0) {
            throw new RuntimeException('دسته‌بندی به مقاله متصل است؛ ابتدا دسته را از مقاله‌ها بردارید.');
        }
        if (function_exists('cms_multilingual_queue_archive_rebuilds')) {
            $translatedCategory = $pdo->prepare(
                'SELECT id FROM mod_multilingual_categories WHERE source_category_id = :id LIMIT 1'
            );
            $translatedCategory->execute(['id' => $categoryId]);
            if ($translatedCategory->fetchColumn() !== false) {
                throw new RuntimeException('این دسته‌بندی ترجمهٔ متصل دارد؛ ابتدا ارتباط ترجمه را از بخش چندزبانه تعیین تکلیف کنید.');
            }
        }
        $delete = $pdo->prepare('DELETE FROM content_categories WHERE id = :id');
        $delete->execute(['id' => $categoryId]);
        if ($delete->rowCount() !== 1) throw new InvalidArgumentException('Category was not found.');
        if (function_exists('cms_multilingual_queue_archive_rebuilds')) {
            cms_multilingual_queue_archive_rebuilds($pdo);
        }
        if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo, 'categories', $deletedCategorySlug, 'deleted', $actorId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

/** Read the installation-wide default article category, if configured. */
function cms_content_default_article_category_id(PDO $pdo): ?int
{
    $value = $pdo->query('SELECT default_article_category_id FROM site_settings WHERE id = 1')->fetchColumn();
    return $value === false || $value === null || (int) $value < 1 ? null : (int) $value;
}

/** Save the one default article category; NULL clears the selection. */
function cms_content_default_article_category_set(PDO $pdo, int $actorId, ?int $categoryId): void
{
    if ($actorId < 1 || ($categoryId !== null && $categoryId < 1) || $pdo->inTransaction()) {
        throw new InvalidArgumentException('Default article category selection is invalid.');
    }
    $pdo->beginTransaction();
    try {
        if (!function_exists('cms_authorization_lock_permission')
            || !cms_authorization_lock_permission($pdo, $actorId, 'content.manage')) {
            throw new RuntimeException('Content-management permission was revoked.');
        }
        if ($categoryId !== null) {
            $check = $pdo->prepare('SELECT id FROM content_categories WHERE id = :id FOR UPDATE');
            $check->execute(['id' => $categoryId]);
            if ($check->fetchColumn() === false) throw new InvalidArgumentException('دسته‌بندی پیش‌فرض انتخاب‌شده وجود ندارد.');
        }
        $exists = $pdo->query('SELECT id FROM site_settings WHERE id = 1 FOR UPDATE')->fetchColumn();
        if ($exists === false) {
            throw new RuntimeException('تنظیمات سایت در دسترس نیست؛ ابتدا تنظیمات عمومی را ذخیره کنید.');
        }
        $statement = $pdo->prepare(
            'UPDATE site_settings SET default_article_category_id = :category_id, updated_by = :updated_by WHERE id = 1'
        );
        $statement->execute(['category_id' => $categoryId, 'updated_by' => $actorId]);
        if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo, 'site', 'settings', 'active', $actorId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

/** Return category IDs assigned to one content item. */
function cms_content_category_ids_for_item(PDO $pdo, int $contentItemId): array
{
    $statement = $pdo->prepare(
        'SELECT category_id FROM content_item_categories WHERE content_item_id = :content_id ORDER BY category_id'
    );
    $statement->execute(['content_id' => $contentItemId]);
    return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Create a draft and its private Persian source under one SQL transaction.
 * Publishing is intentionally not supported by this repository yet.
 */
/** Enforce slug uniqueness within a content type; pages and articles have separate URL namespaces. */
function cms_content_repository_assert_public_slug_available(PDO $pdo, string $contentType, string $slug, ?string $excludePublicId = null): void
{
    if (!in_array($contentType, ['page', 'article'], true) || !cms_content_slug_is_valid($slug)) {
        throw new InvalidArgumentException('A valid public content type and slug are required.');
    }
    $sql = 'SELECT public_id FROM content_items WHERE slug = :slug AND content_type = :content_type';
    $params = ['slug' => $slug, 'content_type' => $contentType];
    if ($excludePublicId !== null) {
        if (!cms_content_json_id_is_valid($excludePublicId)) throw new InvalidArgumentException('Invalid content identifier.');
        $sql .= ' AND public_id <> :public_id';
        $params['public_id'] = $excludePublicId;
    }
    $statement = $pdo->prepare($sql . ' LIMIT 1');
    $statement->execute($params);
    if ($statement->fetchColumn() !== false) {
        throw new DomainException('این نامک قبلاً برای همین نوع محتوا استفاده شده است.');
    }
}

/**
 * Keep the public locale mirrors and translation database in step with a
 * newly published or revised Persian page/article.
 */
function cms_content_repository_queue_multilingual_publication(PDO $pdo, string $publicId): void
{
    $root = realpath(dirname(__DIR__));
    if ($root === false) return;
    $marker = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . '.multilingual-active';
    if (is_link($marker)) throw new RuntimeException('نشانگر فعال‌بودن ماژول چندزبانه معتبر نیست.');
    if (!is_file($marker)) return;
    $service = $root . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'multilingual'
        . DIRECTORY_SEPARATOR . 'translation_service.php';
    if (!is_file($service) || is_link($service)) {
        throw new RuntimeException('سرویس انتشار چندزبانه در دسترس نیست.');
    }
    require_once $service;
    if (!function_exists('cms_multilingual_publish_source_translation_work')) {
        throw new RuntimeException('سرویس همگام‌سازی انتشار چندزبانه بارگذاری نشد.');
    }
    cms_multilingual_publish_source_translation_work($pdo, $publicId);
}

function cms_content_repository_create(PDO $pdo, int $authorId, array $metadata, array $content, string $targetStatus = 'draft', string $publishedAtUtc = ''): array
{
    // The repository owns the transaction boundary; nested transactions are rejected.
    if ($authorId < 1 || $pdo->inTransaction() || !in_array($targetStatus, ['draft', 'published'], true)) {
        throw new InvalidArgumentException('A valid author, target status and idle database connection are required.');
    }
    if ($targetStatus === 'draft') {
        $publishedAtValue = null;
    } else {
        if ($publishedAtUtc === '') $publishedAtUtc = gmdate('Y-m-d H:i:s');
        $publishedAt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $publishedAtUtc, new DateTimeZone('UTC'));
        $dateErrors = DateTimeImmutable::getLastErrors();
        if ($publishedAt === false
            || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
            || $publishedAt->format('Y-m-d H:i:s') !== $publishedAtUtc) {
            throw new InvalidArgumentException('A valid UTC content date and time are required.');
        }
        $publishedAtValue = $publishedAtUtc;
    }
    $metadata = cms_content_metadata_validate($metadata);
    $content = cms_content_repository_ensure_section_ids($content);
    $metadata['category_ids'] = cms_content_category_validate_ids($pdo, $metadata['content_type'], $metadata['category_ids']);
    $id = cms_content_json_new_id();
    $source = null;
    $commitAttempted = false;

    $pdo->beginTransaction();
    try {
        if (!function_exists('cms_authorization_lock_permission')
            || !cms_authorization_lock_permission($pdo, $authorId, 'content.manage')) {
            throw new RuntimeException('Content-management permission was revoked.');
        }
        cms_media_repository_lock_content_references($pdo, $content);
        if ($targetStatus === 'published') cms_content_repository_assert_public_slug_available($pdo, $metadata['content_type'], $metadata['slug']);
        $source = cms_content_json_save($metadata['content_type'], $id, $content);
        $statement = $pdo->prepare(
            "INSERT INTO content_items
                (public_id, content_type, slug, title, excerpt, status, published_at,
                 source_json_path, source_hash, seo_keyword, seo_title, seo_description, robots, author_id)
             VALUES
                (:public_id, :content_type, :slug, :title, :excerpt, :status, :published_at,
                 :source_json_path, :source_hash, :seo_keyword, :seo_title, :seo_description, :robots, :author_id)"
        );
        $statement->execute([
            'public_id' => $id,
            'content_type' => $metadata['content_type'],
            'slug' => $metadata['slug'],
            'title' => $metadata['title'],
            'excerpt' => $metadata['excerpt'],
            'status' => $targetStatus,
            'published_at' => $publishedAtValue,
            'source_json_path' => $source['relative_path'],
            'source_hash' => $source['hash'],
            'seo_keyword' => $metadata['seo_keyword'],
            'seo_title' => $metadata['seo_title'],
            'seo_description' => $metadata['seo_description'],
            'robots' => $metadata['robots'],
            'author_id' => $authorId,
        ]);
        $databaseId = (int) $pdo->lastInsertId();
        if ($metadata['content_type'] === 'article') {
            cms_content_category_sync($pdo, $databaseId, $metadata['category_ids']);
        }
        if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo, 'content', $id, 'active', $authorId);
        $commitAttempted = true;
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // A failed commit can have an ambiguous outcome. Never delete its source.
        if ($source !== null && !$commitAttempted) {
            try {
                cms_content_json_discard_created(
                    $metadata['content_type'],
                    $id,
                    $source['hash']
                );
            } catch (Throwable $cleanupException) {
                error_log('Content source compensation failed: ' . $cleanupException->getMessage());
            }
        }
        throw $exception;
    }

    try {
        require_once __DIR__ . '/order_chatgpt_automation.php';
        $publicationEvent = $targetStatus === 'published' ? 'publication:' . (string) $source['hash'] : null;
        cms_order_chatgpt_enqueue_content_event($pdo, $id, $publicationEvent);
    } catch (Throwable $automationError) {
        error_log('Draft content automation enqueue deferred for ' . $id . ': ' . get_class($automationError));
    }

    if ($targetStatus === 'published') {
        try {
            cms_content_repository_queue_multilingual_publication($pdo, $id);
        } catch (Throwable $multilingualError) {
            error_log('Multilingual publication queue deferred for ' . $id . ': ' . $multilingualError->getMessage());
        }
    }

    return [
        'id' => $databaseId,
        'public_id' => $id,
        'content_type' => $metadata['content_type'],
        'robots' => $metadata['robots'],
        'slug' => $metadata['slug'],
        'title' => $metadata['title'],
        'status' => $targetStatus,
        'source_hash' => $source['hash'],
        'revision' => $source['revision'],
    ];
}

/** Backwards-compatible draft creation entry point. */
function cms_content_repository_create_draft(PDO $pdo, int $authorId, array $metadata, array $content): array
{
    return cms_content_repository_create($pdo, $authorId, $metadata, $content, 'draft', '');
}

/** Return a bounded, newest-first metadata list; body JSON is never loaded here. */
function cms_content_repository_list(
    PDO $pdo,
    string $type,
    int $limit = 30,
    int $offset = 0,
    string $search = '',
    string $status = 'all',
    int $categoryId = 0
): array {
    if (!cms_content_json_type_is_valid($type) || $limit < 1 || $limit > 100
        || $offset < 0 || $offset > 1000000 || $categoryId < 0
        || ($categoryId > 0 && $type !== 'article')
        || !in_array($status, ['all', 'draft', 'published', 'archived'], true)
        || preg_match('//u', $search) !== 1
        || (function_exists('mb_strlen') ? mb_strlen($search, 'UTF-8') : strlen($search)) > 120) {
        throw new InvalidArgumentException('Content list filters are invalid.');
    }
    $search = trim($search);
    $sql = 'SELECT id, public_id, content_type, slug, title, excerpt, status,
                   source_hash, seo_keyword, seo_title, seo_description, robots, author_id,
                   created_at, updated_at, published_at
            FROM content_items WHERE content_type = :content_type';
    if ($status !== 'all') {
        $sql .= ' AND status = :status';
    }
    if ($search !== '') {
        // Article discovery is title-only by product requirement; page lists may also match the slug.
        $sql .= $type === 'article'
            ? ' AND INSTR(title, :title_search) > 0'
            : ' AND (INSTR(title, :title_search) > 0 OR INSTR(slug, :slug_search) > 0)';
    }
    if ($categoryId > 0) {
        $sql .= ' AND EXISTS (SELECT 1 FROM content_item_categories category_link WHERE category_link.content_item_id = content_items.id AND category_link.category_id = :category_id)';
    }
    $sql .= $status === 'published'
        ? ' ORDER BY published_at DESC, id DESC LIMIT :row_limit OFFSET :row_offset'
        : ' ORDER BY updated_at DESC, id DESC LIMIT :row_limit OFFSET :row_offset';
    $statement = $pdo->prepare($sql);
    $statement->bindValue(':content_type', $type, PDO::PARAM_STR);
    if ($status !== 'all') {
        $statement->bindValue(':status', $status, PDO::PARAM_STR);
    }
    if ($search !== '') {
        $statement->bindValue(':title_search', $search, PDO::PARAM_STR);
        if ($type !== 'article') {
            $statement->bindValue(':slug_search', $search, PDO::PARAM_STR);
        }
    }
    if ($categoryId > 0) $statement->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
    $statement->bindValue(':row_limit', $limit, PDO::PARAM_INT);
    $statement->bindValue(':row_offset', $offset, PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll();
}

/** Count matching metadata rows without loading private JSON source documents. */
function cms_content_repository_count(
    PDO $pdo,
    string $type,
    string $search = '',
    string $status = 'all',
    int $categoryId = 0
): int {
    if (!cms_content_json_type_is_valid($type) || $categoryId < 0
        || ($categoryId > 0 && $type !== 'article')
        || !in_array($status, ['all', 'draft', 'published', 'archived'], true)
        || !is_string($search)
        || preg_match('//u', $search) !== 1
        || (function_exists('mb_strlen') ? mb_strlen($search, 'UTF-8') : strlen($search)) > 120) {
        throw new InvalidArgumentException('Content count filters are invalid.');
    }
    $search = trim($search);
    $sql = 'SELECT COUNT(*) FROM content_items WHERE content_type = :content_type';
    if ($status !== 'all') {
        $sql .= ' AND status = :status';
    }
    if ($search !== '') {
        // Keep article count and list semantics identical: articles search by title only.
        $sql .= $type === 'article'
            ? ' AND INSTR(title, :title_search) > 0'
            : ' AND (INSTR(title, :title_search) > 0 OR INSTR(slug, :slug_search) > 0)';
    }
    if ($categoryId > 0) {
        $sql .= ' AND EXISTS (SELECT 1 FROM content_item_categories category_link WHERE category_link.content_item_id = content_items.id AND category_link.category_id = :category_id)';
    }
    $statement = $pdo->prepare($sql);
    $statement->bindValue(':content_type', $type, PDO::PARAM_STR);
    if ($status !== 'all') {
        $statement->bindValue(':status', $status, PDO::PARAM_STR);
    }
    if ($search !== '') {
        $statement->bindValue(':title_search', $search, PDO::PARAM_STR);
        if ($type !== 'article') {
            $statement->bindValue(':slug_search', $search, PDO::PARAM_STR);
        }
    }
    if ($categoryId > 0) $statement->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
    $statement->execute();
    return (int) $statement->fetchColumn();
}


/**
 * Load one row and verify its canonical private source path and hash.
 * This intentionally fails closed if SQL and file storage have diverged.
 */
function cms_content_repository_find(PDO $pdo, string $publicId): ?array
{
    if (!cms_content_json_id_is_valid($publicId)) {
        throw new InvalidArgumentException('Content identifier is invalid.');
    }
    $statement = $pdo->prepare(
        'SELECT id, public_id, content_type, slug, title, excerpt, status,
                source_json_path, source_hash, seo_keyword, seo_title, seo_description, robots,
                author_id, created_at, updated_at, published_at
         FROM content_items WHERE public_id = :public_id LIMIT 1'
    );
    $statement->execute(['public_id' => $publicId]);
    $row = $statement->fetch();
    if (!is_array($row)) {
        return null;
    }

    $expectedPath = ($row['content_type'] === 'page' ? 'pages/' : 'articles/')
        . $publicId . '.json';
    if (!hash_equals($expectedPath, (string) $row['source_json_path'])
        || preg_match('/\A[a-f0-9]{64}\z/D', (string) $row['source_hash']) !== 1) {
        throw new RuntimeException('Content metadata points to an invalid private source.');
    }
    $source = cms_content_json_load((string) $row['content_type'], $publicId);
    if (!hash_equals((string) $row['source_hash'], $source['hash'])
        || !hash_equals($expectedPath, $source['relative_path'])) {
        throw new RuntimeException('Content metadata and private source hash do not match.');
    }

    $row['source_document'] = $source['document'];
    return $row;
}


/**
 * Update content with optimistic file and SQL concurrency checks, optionally publishing it.
 * On a definite pre-commit SQL failure, restore the previous source tree as
 * a new immutable revision and synchronize its new hash back into SQL.
 */
function cms_content_repository_update(
    PDO $pdo,
    int $actorId,
    string $publicId,
    string $expectedHash,
    array $metadata,
    array $content,
    string $targetStatus = 'draft',
    string $publishedAtUtc = ''
): array {
    if ($actorId < 1 || !cms_content_json_id_is_valid($publicId)
        || preg_match('/\A[a-f0-9]{64}\z/D', $expectedHash) !== 1
        || !in_array($targetStatus, ['draft', 'published'], true)
        || $pdo->inTransaction()) {
        throw new InvalidArgumentException('A valid identifier, source hash, target status and idle database connection are required.');
    }

    $existing = cms_content_repository_find($pdo, $publicId);
    if ($existing === null) {
        throw new RuntimeException('Content was not found.');
    }
    if (!in_array($existing['status'], ['draft', 'published', 'archived'], true)) {
        throw new RuntimeException('This content status cannot be edited.');
    }
    if (!hash_equals((string) $existing['source_hash'], $expectedHash)) {
        throw new RuntimeException('Content metadata changed; reload before saving.');
    }

    if (isset($metadata['content_type']) && $metadata['content_type'] !== $existing['content_type']) {
        throw new InvalidArgumentException('Content type cannot be changed.');
    }
    $metadata['content_type'] = $existing['content_type'];
    $metadata = cms_content_metadata_validate($metadata);
    $content = cms_content_repository_ensure_section_ids($content, is_array($existing['source_document']['content'] ?? null) ? $existing['source_document']['content'] : null);
    $metadata['category_ids'] = cms_content_category_validate_ids($pdo, $metadata['content_type'], $metadata['category_ids']);

    // Drafts must never carry a publication timestamp. When an already-published
    // item is edited without an explicit date, preserve its original publish date.
    if ($targetStatus === 'draft') {
        $publishedAtUtc = '';
        $publishedAtValue = null;
    } else {
        if ($publishedAtUtc === '') {
            $publishedAtUtc = $existing['status'] === 'published'
                && is_string($existing['published_at'] ?? null)
                && $existing['published_at'] !== ''
                ? $existing['published_at']
                : gmdate('Y-m-d H:i:s');
        }
        $publishedAt = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $publishedAtUtc,
            new DateTimeZone('UTC')
        );
        $dateErrors = DateTimeImmutable::getLastErrors();
        if ($publishedAt === false
            || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
            || $publishedAt->format('Y-m-d H:i:s') !== $publishedAtUtc) {
            throw new InvalidArgumentException('A valid UTC content date and time are required.');
        }
        $publishedAtValue = $publishedAtUtc;
    }

    $source = null;
    $commitAttempted = false;
    $pdo->beginTransaction();
    try {
        if (!function_exists('cms_authorization_lock_permission')
            || !cms_authorization_lock_permission($pdo, $actorId, 'content.manage')) {
            throw new RuntimeException('Content-management permission was revoked.');
        }
        if ($targetStatus === 'published') cms_content_repository_assert_public_slug_available($pdo, $metadata['content_type'], $metadata['slug'], $publicId);
        cms_media_repository_lock_content_references($pdo, [
            'previous_source' => $existing['source_document'],
            'next_source' => $content,
        ]);
        $source = cms_content_json_save(
            $existing['content_type'],
            $publicId,
            $content,
            $expectedHash
        );
        $statement = $pdo->prepare(
            "UPDATE content_items
             SET slug = :slug, title = :title, excerpt = :excerpt,
                 seo_keyword = :seo_keyword, seo_title = :seo_title, seo_description = :seo_description,
                 robots = :robots, status = :target_status, published_at = :published_at, source_hash = :source_hash
             WHERE public_id = :public_id AND status = :expected_status AND source_hash = :expected_hash"
        );
        $statement->execute([
            'slug' => $metadata['slug'],
            'title' => $metadata['title'],
            'excerpt' => $metadata['excerpt'],
            'seo_keyword' => $metadata['seo_keyword'],
            'seo_title' => $metadata['seo_title'],
            'seo_description' => $metadata['seo_description'],
            'robots' => $metadata['robots'],
            'target_status' => $targetStatus,
            'published_at' => $publishedAtValue,
            'source_hash' => $source['hash'],
            'public_id' => $publicId,
            'expected_status' => $existing['status'],
            'expected_hash' => $expectedHash,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Draft metadata changed during the save; reload before retrying.');
        }
        if ($metadata['content_type'] === 'article') {
            cms_content_category_sync($pdo, (int) $existing['id'], $metadata['category_ids']);
        }
        if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo, 'content', $publicId, 'active', $actorId);
        $commitAttempted = true;
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        // Only a definite failure before commit is eligible for compensation.
        if ($source !== null && !$commitAttempted) {
            try {
                $restored = cms_content_json_save(
                    $existing['content_type'],
                    $publicId,
                    $existing['source_document']['content'],
                    $source['hash']
                );
                $pdo->beginTransaction();
                $repair = $pdo->prepare(
                    "UPDATE content_items SET source_hash = :source_hash
                     WHERE public_id = :public_id AND status = :expected_status AND source_hash = :expected_hash"
                );
                $repair->execute([
                    'source_hash' => $restored['hash'],
                    'public_id' => $publicId,
                    'expected_status' => $existing['status'],
                    'expected_hash' => $expectedHash,
                ]);
                if ($repair->rowCount() !== 1) {
                    throw new RuntimeException('Compensation metadata could not be synchronized.');
                }
                $pdo->commit();
            } catch (Throwable $compensationException) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Content draft compensation failed for ' . $publicId . ': ' . $compensationException->getMessage());
            }
        }
        throw $exception;
    }

    try {
        require_once __DIR__ . '/redirects.php';
        cms_redirect_record_content_slug_change($existing, $metadata, $targetStatus);
    } catch (Throwable $redirectError) {
        error_log('Automatic content redirect could not be recorded for ' . $publicId . ': ' . get_class($redirectError));
    }

    try {
        require_once __DIR__ . '/order_chatgpt_automation.php';
        $publicationEvent = $existing['status'] !== 'published' && $targetStatus === 'published'
            ? 'publication:' . (string) $source['hash']
            : null;
        cms_order_chatgpt_enqueue_content_event($pdo, $publicId, $publicationEvent);
    } catch (Throwable $automationError) {
        error_log('Saved content automation enqueue deferred for ' . $publicId . ': ' . get_class($automationError));
    }

    if ($targetStatus === 'published') {
        try {
            cms_content_repository_queue_multilingual_publication($pdo, $publicId);
        } catch (Throwable $multilingualError) {
            error_log('Multilingual publication queue deferred for ' . $publicId . ': ' . $multilingualError->getMessage());
        }
    }

    return [
        'public_id' => $publicId,
        'content_type' => $existing['content_type'],
        'robots' => $metadata['robots'],
        'slug' => $metadata['slug'],
        'title' => $metadata['title'],
        'status' => $targetStatus,
        'source_hash' => $source['hash'],
        'revision' => $source['revision'],
    ];
}


/**
 * Permanently delete one content item after verifying its private source hash.
 * The exclusive source lock remains held until SQL removal and file cleanup finish.
 */
function cms_content_repository_delete(
    PDO $pdo,
    int $actorId,
    string $publicId,
    string $contentType,
    string $expectedHash
): array {
    if ($actorId < 1 || !cms_content_json_id_is_valid($publicId)
        || !cms_content_json_type_is_valid($contentType)
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $expectedHash) !== 1
        || $pdo->inTransaction()) {
        throw new InvalidArgumentException('Content deletion parameters are invalid.');
    }

    $paths = cms_content_json_paths($contentType, $publicId);
    $lockHandle = cms_content_json_open_lock($paths['lock']);
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fclose($lockHandle);
        throw new RuntimeException('Content is being edited; deletion was refused.');
    }

    try {
        $current = cms_content_json_read_path($paths['current']);
        if (!hash_equals($expectedHash, $current['hash'])) {
            throw new RuntimeException('Content source changed; reload before deleting.');
        }
        $document = json_decode($current['bytes'], true, 32, JSON_THROW_ON_ERROR);
        cms_content_json_validate_document($document, $contentType, $publicId);

        $pdo->beginTransaction();
        try {
            if (!function_exists('cms_authorization_lock_permission')
                || !cms_authorization_lock_permission($pdo, $actorId, 'content.manage')) {
                throw new RuntimeException('Content-management permission was revoked.');
            }
            $selectSql = 'SELECT content_type, status, source_hash
                          FROM content_items
                          WHERE public_id = :public_id';
            if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $selectSql .= ' FOR UPDATE';
            }
            $select = $pdo->prepare($selectSql);
            $select->execute(['public_id' => $publicId]);
            $row = $select->fetch();
            if (!is_array($row) || $row['content_type'] !== $contentType
                || !hash_equals((string) $row['source_hash'], $expectedHash)) {
                throw new RuntimeException('Content metadata changed; reload before deleting.');
            }

            if (function_exists('cms_multilingual_queue_deleted_source')) {
                cms_multilingual_queue_deleted_source($pdo, $publicId);
            }

            $delete = $pdo->prepare(
                'DELETE FROM content_items
                 WHERE public_id = :public_id
                   AND content_type = :content_type
                   AND source_hash = :source_hash'
            );
            $delete->execute([
                'public_id' => $publicId,
                'content_type' => $contentType,
                'source_hash' => $expectedHash,
            ]);
            if ($delete->rowCount() !== 1) {
                throw new RuntimeException('Content could not be deleted because its version changed.');
            }
            if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo, 'content', $publicId, 'deleted', $actorId);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        try {
            cms_content_json_purge_locked($paths, $contentType, $publicId, $expectedHash);
        } catch (Throwable $cleanupException) {
            error_log('Deleted content private-file cleanup failed: ' . $cleanupException->getMessage());
        }

        return [
            'public_id' => $publicId,
            'content_type' => $contentType,
            'status' => (string) $row['status'],
            'deleted' => true,
        ];
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}


/**
 * Move a draft to the archive or restore an archived item to draft.
 * Published content is deliberately outside this transition API.
 */
function cms_content_repository_set_archive_state(
    PDO $pdo,
    int $actorId,
    string $publicId,
    string $contentType,
    string $expectedHash,
    string $expectedStatus,
    string $targetStatus
): array {
    if ($actorId < 1 || !cms_content_json_id_is_valid($publicId)
        || !cms_content_json_type_is_valid($contentType)
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $expectedHash) !== 1
        || !(($expectedStatus === 'draft' && $targetStatus === 'archived')
            || ($expectedStatus === 'archived' && $targetStatus === 'draft'))
        || $pdo->inTransaction()) {
        throw new InvalidArgumentException('Archive transition parameters are invalid.');
    }
    $pdo->beginTransaction();
    try {
        if (!function_exists('cms_authorization_lock_permission')
            || !cms_authorization_lock_permission($pdo, $actorId, 'content.manage')) {
            throw new RuntimeException('Content-management permission was revoked.');
        }
        $statement = $pdo->prepare(
        'UPDATE content_items SET status = :target_status
         WHERE public_id = :public_id AND content_type = :content_type
           AND status = :expected_status AND source_hash = :expected_hash'
    );
    $statement->execute([
        'target_status' => $targetStatus, 'public_id' => $publicId,
        'content_type' => $contentType, 'expected_status' => $expectedStatus,
        'expected_hash' => $expectedHash,
    ]);
    if ($statement->rowCount() !== 1) {
        throw new RuntimeException('Content status changed or the source version is stale.');
    }
        if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo, 'content', $publicId, 'active', $actorId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    return ['public_id' => $publicId, 'content_type' => $contentType,
        'status' => $targetStatus, 'source_hash' => $expectedHash];
}


/**
 * Publish a draft or withdraw published content using optimistic concurrency.
 * A withdrawal clears the publication timestamp without changing the source revision.
 */
function cms_content_repository_set_publish_state(
    PDO $pdo,
    int $actorId,
    string $publicId,
    string $contentType,
    string $expectedHash,
    string $expectedStatus,
    string $targetStatus
): array {
    if ($actorId < 1 || !cms_content_json_id_is_valid($publicId)
        || !cms_content_json_type_is_valid($contentType)
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $expectedHash) !== 1
        || !(($expectedStatus === 'draft' && $targetStatus === 'published') || ($expectedStatus === 'published' && $targetStatus === 'draft'))
        || $pdo->inTransaction()) {
        throw new InvalidArgumentException('Publish transition parameters are invalid.');
    }

    $pdo->beginTransaction();
    try {
        if (!function_exists('cms_authorization_lock_permission')
            || !cms_authorization_lock_permission($pdo, $actorId, 'content.manage')) {
            throw new RuntimeException('Content-management permission was revoked.');
        }
        $publicationTimestamp = $targetStatus === 'published'
            ? 'COALESCE(published_at, CURRENT_TIMESTAMP)'
            : 'NULL';
        $sql = "UPDATE content_items
            SET status = :target_status,
                published_at = {$publicationTimestamp}
            WHERE public_id = :public_id AND content_type = :content_type
              AND status = :expected_status AND source_hash = :expected_hash";
        $statement = $pdo->prepare($sql);
        $statement->execute([
            'public_id' => $publicId,
            'content_type' => $contentType,
            'target_status' => $targetStatus,
            'expected_status' => $expectedStatus,
            'expected_hash' => $expectedHash,
        ]);
    if ($statement->rowCount() !== 1) {
        throw new RuntimeException('Content status changed or the source version is stale.');
    }

        if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo, 'content', $publicId, 'active', $actorId);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    try {
        require_once __DIR__ . '/order_chatgpt_automation.php';
        $publicationRevision = $targetStatus === 'published' ? 'publication:' . $expectedHash : null;
        cms_order_chatgpt_enqueue_content_event($pdo, $publicId, $publicationRevision);
    } catch (Throwable $automationError) {
        error_log('Content publication-state automation enqueue deferred for ' . $publicId . ': ' . get_class($automationError));
    }

    if ($targetStatus === 'published') {
        try {
            cms_content_repository_queue_multilingual_publication($pdo, $publicId);
        } catch (Throwable $multilingualError) {
            error_log('Multilingual publication queue deferred for ' . $publicId . ': ' . $multilingualError->getMessage());
        }
    }

    return [
        'public_id' => $publicId,
        'content_type' => $contentType,
        'status' => $targetStatus,
        'source_hash' => $expectedHash,
    ];
}


/** Resolve one published public item by its canonical URL slug. */
function cms_content_repository_find_published_by_slug(PDO $pdo, string $type, string $slug): ?array
{
    if (!cms_content_json_type_is_valid($type)
        || !cms_content_slug_is_valid($slug)
        || strtolower($slug) !== $slug) {
        throw new InvalidArgumentException('Public content route is invalid.');
    }
    $statement = $pdo->prepare(
        "SELECT public_id FROM content_items
         WHERE content_type = :content_type AND slug = :slug AND status = 'published'
         LIMIT 1"
    );
    $statement->execute(['content_type' => $type, 'slug' => $slug]);
    $publicId = $statement->fetchColumn();
    if (!is_string($publicId)) {
        return null;
    }
    $item = cms_content_repository_find($pdo, $publicId);
    if (!is_array($item) || $item['status'] !== 'published'
        || $item['content_type'] !== $type || !hash_equals((string) $item['slug'], $slug)) {
        return null;
    }
    return $item;
}
