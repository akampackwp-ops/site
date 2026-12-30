<?php
declare(strict_types=1);

$contentPermissionAllowed = true;
$multilingualQueueShouldFail = false;
$multilingualDeletedSourceQueueCalls = [];

if (!function_exists('cms_multilingual_queue_source_change')) {
    function cms_multilingual_queue_source_change(PDO $pdo, string $sourceId, string $reason = 'source-changed'): void
    {
        global $multilingualQueueShouldFail;
        if ($multilingualQueueShouldFail) {
            throw new RuntimeException('Simulated multilingual queue failure.');
        }
    }
}

if (!function_exists('cms_multilingual_queue_archive_rebuilds')) {
    function cms_multilingual_queue_archive_rebuilds(PDO $pdo, string $reason = 'category-structure-changed'): int
    {
        return 1;
    }
}

if (!function_exists('cms_multilingual_queue_deleted_source')) {
    function cms_multilingual_queue_deleted_source(PDO $pdo, string $sourceId): int
    {
        global $multilingualQueueShouldFail, $multilingualDeletedSourceQueueCalls;
        if ($multilingualQueueShouldFail) {
            throw new RuntimeException('Simulated deleted-source queue failure.');
        }
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('Deleted-source cleanup must be queued inside the deletion transaction.');
        }
        $exists = $pdo->prepare('SELECT 1 FROM content_items WHERE public_id = :id LIMIT 1');
        $exists->execute(['id' => $sourceId]);
        if ($exists->fetchColumn() === false) {
            throw new RuntimeException('Deleted-source cleanup must be queued before removing source metadata.');
        }
        $multilingualDeletedSourceQueueCalls[] = $sourceId;
        return 1;
    }
}

if (!function_exists('cms_authorization_lock_permission')) {
    function cms_authorization_lock_permission(PDO $pdo, int $userId, string $permission): bool
    {
        global $contentPermissionAllowed;
        return $pdo->inTransaction() && $userId > 0 && $permission === 'content.manage' && $contentPermissionAllowed;
    }
}

require_once dirname(__DIR__) . '/app/content_repository.php';

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Content repository test failed: ' . $label);
    }
};
$throws = static function (callable $callback, string $label) use ($assert): void {
    try {
        $callback();
    } catch (Throwable) {
        return;
    }
    $assert(false, $label);
};

$repositorySource = file_get_contents(dirname(__DIR__) . '/app/content_repository.php');
if (!is_string($repositorySource)) {
    throw new RuntimeException('Could not read content repository source.');
}
$tests = 0;
$legacySections = [
    'sections' => [
        ['type' => 'hero', 'heading' => 'عنوان قدیمی'],
        ['type' => 'html', 'html' => '<section><h2>متن قدیمی</h2></section>'],
    ],
];
$identifiedSections = cms_content_repository_ensure_section_ids($legacySections);
$firstSectionId = $identifiedSections['sections'][0]['section_id'] ?? '';
$secondSectionId = $identifiedSections['sections'][1]['section_id'] ?? '';
$assert(preg_match('/\\Asec-[a-f0-9]{16}\\z/D', $firstSectionId) === 1
    && preg_match('/\\Asec-[a-f0-9]{16}\\z/D', $secondSectionId) === 1
    && $firstSectionId !== $secondSectionId,
    'legacy builder sections receive unique persistent identities when first saved');
$editedLegacySections = cms_content_repository_ensure_section_ids([
    'sections' => [
        ['type' => 'hero', 'heading' => 'عنوان تازه'],
        ['type' => 'html', 'html' => '<section><h2>متن تازه</h2></section>'],
    ],
], $identifiedSections);
$assert($editedLegacySections['sections'][0]['section_id'] === $firstSectionId
    && $editedLegacySections['sections'][1]['section_id'] === $secondSectionId,
    'same-position legacy sections retain their prior IDs when their Persian content changes');
$explicitSectionId = cms_content_repository_ensure_section_ids([
    'sections' => [['type' => 'text', 'section_id' => 'stable-custom-id', 'heading' => 'عنوان']],
]);
$assert($explicitSectionId['sections'][0]['section_id'] === 'stable-custom-id',
    'valid builder-provided section IDs are never replaced');
$throws(static fn () => cms_content_repository_ensure_section_ids([
    'sections' => [
        ['type' => 'text', 'section_id' => 'duplicate'],
        ['type' => 'html', 'section_id' => 'duplicate'],
    ],
]), 'duplicate section IDs are rejected before the source JSON is written');
$throws(static fn () => cms_content_repository_ensure_section_ids([
    'sections' => [['type' => 'text', 'section_id' => '../unsafe']],
]), 'unsafe section IDs are rejected before the source JSON is written');
$tests++;
$assert(str_contains($repositorySource, "ORDER BY published_at DESC, id DESC")
    && str_contains($repositorySource, "ORDER BY updated_at DESC, id DESC"),
    'published lists sort by publication date while other lists sort by last update');
$tests++;

$createStart = strpos($repositorySource, 'function cms_content_repository_create(');
$updateStart = strpos($repositorySource, 'function cms_content_repository_update(');
$deleteStart = strpos($repositorySource, 'function cms_content_repository_delete(');
$archiveStartForGuard = strpos($repositorySource, 'function cms_content_repository_set_archive_state(');
$createSource = is_int($createStart) && is_int($updateStart) ? substr($repositorySource, $createStart, $updateStart - $createStart) : '';
$updateSource = is_int($updateStart) && is_int($deleteStart) ? substr($repositorySource, $updateStart, $deleteStart - $updateStart) : '';
$deleteSource = is_int($deleteStart) && is_int($archiveStartForGuard) ? substr($repositorySource, $deleteStart, $archiveStartForGuard - $deleteStart) : '';
$statusSource = is_int($archiveStartForGuard) ? substr($repositorySource, $archiveStartForGuard) : '';
$assert(str_contains($createSource, 'cms_content_repository_ensure_section_ids($content)')
    && str_contains($updateSource, 'cms_content_repository_ensure_section_ids($content,')
    && $createSource !== '' && $updateSource !== '' && $deleteSource !== ''
    && strpos($createSource, '$pdo->beginTransaction();') < strpos($createSource, 'cms_authorization_lock_permission($pdo, $authorId, \'content.manage\')')
    && strpos($createSource, 'cms_authorization_lock_permission($pdo, $authorId, \'content.manage\')') < strpos($createSource, 'cms_content_json_save(')
    && strpos($updateSource, '$pdo->beginTransaction();') < strpos($updateSource, 'cms_authorization_lock_permission($pdo, $actorId, \'content.manage\')')
    && strpos($updateSource, 'cms_authorization_lock_permission($pdo, $actorId, \'content.manage\')') < strpos($updateSource, 'cms_content_json_save(')
    && strpos($deleteSource, '$pdo->beginTransaction();') < strpos($deleteSource, 'cms_authorization_lock_permission($pdo, $actorId, \'content.manage\')')
    && strpos($deleteSource, 'cms_authorization_lock_permission($pdo, $actorId, \'content.manage\')') < strpos($deleteSource, '$pdo->prepare(')
    && !str_contains($repositorySource, "require_once __DIR__ . '/authorization.php';")
    && substr_count($createSource . $updateSource . $deleteSource . $statusSource, "!function_exists('cms_authorization_lock_permission')") >= 5
    && str_contains($createSource, '$authorId < 1')
    && str_contains($updateSource, '$actorId < 1')
    && str_contains($deleteSource, '$actorId < 1')
    && substr_count($statusSource, '$actorId < 1') >= 2
    && str_contains($statusSource, 'function cms_content_repository_set_publish_state(')
    && str_contains($createSource, '$pdo->rollBack();')
    && str_contains($updateSource, '$pdo->rollBack();')
    && str_contains($deleteSource, '$pdo->rollBack();')
    && !str_contains($createSource, 'cms_redirect_record_content_slug_change')
    && str_contains($updateSource, 'cms_redirect_record_content_slug_change')
    && strpos($updateSource, 'cms_redirect_record_content_slug_change') > strpos($updateSource, '$pdo->commit();'),
    'create, update and delete revalidate content permission inside their mutation transactions before changing SQL or JSON; automatic slug redirects run only after successful updates');
$tests++;

$valid = cms_content_metadata_validate([
    'content_type' => 'page',
    'title' => 'صفحه نخست',
    'slug' => 'home-page',
    'excerpt' => 'توضیح کوتاه',
    'seo_keyword' => 'فیلم استرچ',
    'seo_title' => 'عنوان سئو',
    'seo_description' => 'توضیح سئو',
    'robots' => 'noindex,follow',
]);
$assert($valid['title'] === 'صفحه نخست', 'Persian title retained');
$assert($valid['slug'] === 'home-page', 'canonical slug retained');
$assert($valid['content_type'] === 'page', 'page type retained');
$assert($valid['seo_keyword'] === 'فیلم استرچ', 'SEO keyword retained');
$assert($valid['robots'] === 'noindex,follow', 'content robots override retained');
$normalized = cms_content_metadata_validate(['content_type' => 'page', 'title' => 'عنوان', 'slug' => 'HOME']);
$assert($normalized['slug'] === 'home', 'uppercase slug normalized to canonical lowercase');
$autoSlug = cms_content_metadata_validate(['content_type' => 'page', 'title' => 'فیلم شیرینگ', 'slug' => '']);
$assert($autoSlug['slug'] === 'فیلم-شیرینگ', 'an empty page slug is generated automatically from its Persian title');
$latinAutoSlug = cms_content_metadata_validate(['content_type' => 'page', 'title' => 'Stretch Film 2', 'slug' => '']);
$assert($latinAutoSlug['slug'] === 'stretch-film-2', 'an empty page slug is generated automatically from its Latin title');
$assert($valid['excerpt'] === 'توضیح کوتاه', 'excerpt retained');
$tests += 7;

$slugNormalizationCases = ['../x' => 'x', 'x/other' => 'x-other', '-leading' => 'leading', 'trailing-' => 'trailing', 'two--hyphens' => 'two-hyphens'];
foreach ($slugNormalizationCases as $inputSlug => $expectedSlug) {
    $normalized = cms_content_metadata_validate(['content_type' => 'page', 'title' => 'x', 'slug' => $inputSlug]);
    $assert(($normalized['slug'] ?? null) === $expectedSlug, 'unsafe slug characters are normalized before persistence');
    $tests++;
}

foreach ([
    ['content_type' => 'unknown', 'title' => 'x', 'slug' => 'x'],
    ['content_type' => 'page', 'title' => '', 'slug' => 'x'],
    ['content_type' => 'page', 'title' => 'x', 'slug' => 'x', 'seo_description' => str_repeat('a', 501)],
    ['content_type' => 'page', 'title' => 'x', 'slug' => 'x', 'robots' => 'noindex,index'],
    ['content_type' => 'page', 'title' => 'x', 'slug' => 'x', 'seo_title' => str_repeat('a', 361)],
    ['content_type' => 'page', 'title' => 'x', 'slug' => 'x', 'excerpt' => new stdClass()],
    ['content_type' => 'page', 'title' => 'x', 'slug' => 'x', 'excerpt' => str_repeat('سلام', 20000)],
    ['content_type' => 'page', 'title' => 'x', 'slug' => 'x', 'unexpected' => 'field'],
    ['content_type' => 'article', 'title' => 'x', 'slug' => 'x', 'category_ids' => ['invalid']],
    ['content_type' => 'article', 'title' => 'x', 'slug' => 'x', 'category_ids' => [1, 1]],
    ['content_type' => 'page', 'title' => 'x', 'slug' => 'x', 'category_ids' => [1]],
    ['content_type' => 'article', 'title' => 'x', 'slug' => 'x', 'category_ids' => ['unexpected' => 1]],
] as $invalid) {
    $throws(static fn () => cms_content_metadata_validate($invalid), 'invalid metadata rejected');
    $tests++;
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo 'Content repository validation passed (' . $tests . " assertions); SQLite integration skipped (driver unavailable).\n";
    exit(0);
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms-content-repository-' . bin2hex(random_bytes(8));
$jsonRoot = $root . DIRECTORY_SEPARATOR . 'json';
if (!mkdir($root, 0700) || !mkdir($jsonRoot, 0700)) {
    throw new RuntimeException('Could not create isolated repository test storage.');
}
define('CMS_PRIVATE_PATH', $root);
define('CMS_JSON_PATH', $jsonRoot);
require_once dirname(__DIR__) . '/app/redirects.php';

try {
    $pdo = new PDO('sqlite::memory:', options: [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec(
        'CREATE TABLE content_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            public_id CHAR(26) NOT NULL UNIQUE,
            content_type TEXT NOT NULL,
            slug VARCHAR(190) NOT NULL,
            title VARCHAR(360) NOT NULL,
            excerpt TEXT NULL,
            status TEXT NOT NULL DEFAULT "draft",
            source_json_path VARCHAR(255) NOT NULL,
            source_hash CHAR(64) NOT NULL,
            seo_keyword VARCHAR(255) NULL,
            seo_title VARCHAR(360) NULL,
            seo_description VARCHAR(500) NULL,
            robots VARCHAR(30) NULL DEFAULT NULL,
            author_id INTEGER NOT NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
            published_at TEXT NULL,
            UNIQUE(content_type, slug)
        )'
    );
    $pdo->exec('CREATE TABLE content_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE, description TEXT NULL)');
    $pdo->exec('CREATE TABLE content_item_categories (content_item_id INTEGER NOT NULL, category_id INTEGER NOT NULL, PRIMARY KEY (content_item_id, category_id))');
    $pdo->exec('CREATE TABLE mod_multilingual_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, source_category_id INTEGER NULL, locale TEXT NOT NULL, name TEXT NOT NULL, slug TEXT NOT NULL)');
    $pdo->exec("INSERT INTO content_categories (name, slug) VALUES ('راهنمای خرید', 'buying-guide')");
    $categoryId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO mod_multilingual_categories (source_category_id, locale, name, slug) VALUES (" . $categoryId . ", 'en', 'Buying guide', 'buying-guide-en')");
    $translatedCategoryId = (int) $pdo->lastInsertId();
    cms_content_category_save($pdo, 7, $categoryId, 'راهنمای خرید', 'راهنمای-خرید-جدید', null);
    $categoryRedirectRules = cms_redirect_rules_read();
    $categoryRedirect = array_values(array_filter(
        $categoryRedirectRules,
        static fn (array $rule): bool => $rule['source'] === '/blog/category/buying-guide'
    ))[0] ?? null;
    if (!is_array($categoryRedirect) || $categoryRedirect['target'] !== '/blog/category/راهنمای-خرید-جدید'
        || $categoryRedirect['status'] !== 301 || $categoryRedirect['automatic'] !== true) {
        throw new RuntimeException('Editing a category slug must preserve its old public archive URL with a permanent redirect.');
    }
    $mappingAfterSourceRename = $pdo->query('SELECT source_category_id FROM mod_multilingual_categories WHERE id = ' . $translatedCategoryId)->fetchColumn();
    $translatedSlugAfterSourceRename = $pdo->query('SELECT slug FROM mod_multilingual_categories WHERE id = ' . $translatedCategoryId)->fetchColumn();
    if ((int) $mappingAfterSourceRename !== $categoryId || $translatedSlugAfterSourceRename !== 'buying-guide-en') {
        throw new RuntimeException('Renaming the Persian source category must preserve its translated category ID mapping and translated slug.');
    }
    $tests += 2;
    $throws(static fn () => cms_content_category_delete($pdo, 7, $categoryId),
        'source category deletion is blocked while a translated category remains linked');
    $assert((int) $pdo->query('SELECT source_category_id FROM mod_multilingual_categories WHERE id = ' . $translatedCategoryId)->fetchColumn() === $categoryId,
        'blocked category deletion preserves the translated category source mapping');
    $tests += 2;

    $pdo->beginTransaction();
    $throws(static fn () => cms_content_repository_create_draft($pdo, 7, [
        'content_type' => 'page', 'title' => 'Nested', 'slug' => 'nested',
    ], ['title' => 'Nested']), 'nested transaction rejected');
    $pdo->rollBack();
    $tests++;

    $throws(static fn () => cms_content_repository_create_draft($pdo, 0, [
        'content_type' => 'page', 'title' => 'عامل نامعتبر', 'slug' => 'invalid-author',
    ], ['title' => 'نباید ذخیره شود']), 'draft creation rejects an invalid author ID');
    $tests++;

    $created = cms_content_repository_create_draft($pdo, 7, [
        'content_type' => 'page',
        'title' => 'صفحه نخست',
        'slug' => 'home',
    ], ['title' => 'محتوای فارسی']);
    $assert($created['status'] === 'draft', 'new content is always draft');
    $assert($created['revision'] === 1, 'new repository content starts at revision one');
    $assert($created['content_type'] === 'page', 'created type returned');
    $tests += 3;

    $publishedCreated = cms_content_repository_create($pdo, 7, [
        'content_type' => 'page',
        'title' => 'صفحه منتشرشده از ویرایشگر یکپارچه',
        'slug' => 'published-from-unified-editor',
    ], ['title' => 'محتوای منتشرشده'], 'published', '2026-12-20 12:30:00');
    $publishedRecord = cms_content_repository_find($pdo, $publishedCreated['public_id']);
    $assert($publishedCreated['status'] === 'published', 'new content can be created as published');
    $assert(is_array($publishedRecord)
        && $publishedRecord['status'] === 'published'
        && $publishedRecord['published_at'] === '2026-12-20 12:30:00',
        'published creation persists publication timestamp');
    $tests += 2;

    $throws(static fn () => cms_content_repository_create($pdo, 7, [
        'content_type' => 'page',
        'title' => 'تاریخ نامعتبر',
        'slug' => 'invalid-published-date',
    ], ['title' => 'محتوا'], 'published', 'invalid-date'), 'published creation rejects invalid timestamps');
    $tests++;

    $metadataCountBeforeDenied = (int) $pdo->query('SELECT COUNT(*) FROM content_items')->fetchColumn();
    $privateFileCountBeforeDenied = count(glob($jsonRoot . '/pages/*.json') ?: []);
    $contentPermissionAllowed = false;
    $throws(static fn () => cms_content_repository_create_draft($pdo, 7, [
        'content_type' => 'page', 'title' => 'غیرمجاز', 'slug' => 'denied-create',
    ], ['title' => 'نباید ذخیره شود']), 'draft creation rejects revoked content permission');
    $contentPermissionAllowed = true;
    $assert((int) $pdo->query('SELECT COUNT(*) FROM content_items')->fetchColumn() === $metadataCountBeforeDenied,
        'denied draft creation does not insert SQL metadata');
    $assert(count(glob($jsonRoot . '/pages/*.json') ?: []) === $privateFileCountBeforeDenied,
        'denied draft creation does not write private JSON');
    $tests += 3;

    $row = cms_content_repository_find($pdo, $created['public_id']);
    $assert(is_array($row), 'find returns row');
    $assert($row['source_document']['content']['title'] === 'محتوای فارسی', 'find loads private Persian source');
    $assert($row['source_hash'] === $created['source_hash'], 'SQL and file hashes match');
    $contentPermissionAllowed = false;
    $throws(static fn () => cms_content_repository_update($pdo, 7, $created['public_id'], $created['source_hash'], [
        'title' => 'ویرایش غیرمجاز', 'slug' => 'denied-update',
    ], ['title' => 'نباید ذخیره شود']), 'content update rejects revoked content permission');
    $contentPermissionAllowed = true;
    $unchangedAfterDeniedUpdate = cms_content_repository_find($pdo, $created['public_id']);
    $assert($unchangedAfterDeniedUpdate['source_hash'] === $created['source_hash'],
        'denied content update leaves SQL and JSON source hash unchanged');
    $tests += 2;
    $tamper = $pdo->prepare('UPDATE content_items SET source_hash = :hash WHERE public_id = :id');
    $tamper->execute(['hash' => str_repeat('0', 64), 'id' => $created['public_id']]);
    $throws(static fn () => cms_content_repository_find($pdo, $created['public_id']), 'SQL and JSON hash divergence rejected');
    $tamper->execute(['hash' => $created['source_hash'], 'id' => $created['public_id']]);
    $tests += 4;

    $throws(static fn () => cms_content_repository_update($pdo, 0, $created['public_id'], $created['source_hash'], [
        'title' => 'عامل نامعتبر', 'slug' => 'invalid-actor',
    ], ['title' => 'نباید ذخیره شود']), 'content update rejects an invalid actor ID');
    $tests++;

    $throws(static fn () => cms_content_repository_update($pdo, 7, $created['public_id'], $created['source_hash'], [
        'content_type' => 'article', 'title' => 'نوع نادرست', 'slug' => 'wrong-type',
    ], ['title' => 'نباید ذخیره شود']), 'content type mutation rejected');
    $tests++;

    $updated = cms_content_repository_update($pdo, 7, $created['public_id'], $created['source_hash'], [
        'title' => 'صفحه نخست ویرایش‌شده',
        'slug' => 'published-edit',
        'excerpt' => 'خلاصه جدید',
        'seo_title' => 'SEO جدید',
        'seo_description' => 'توضیح جدید',
        'robots' => 'noindex,nofollow',
    ], ['title' => 'محتوای ویرایش‌شده']);
    $assert($updated['revision'] === 2, 'draft update creates next JSON revision');
    $assert($updated['title'] === 'صفحه نخست ویرایش‌شده', 'draft update returns changed metadata');
    $assert($updated['source_hash'] !== $created['source_hash'], 'draft update changes source hash');
    $assert(($updated['robots'] ?? null) === 'noindex,nofollow', 'draft update persists and returns its page-specific robots override');
    $draftPublishedAt = $pdo->query('SELECT published_at FROM content_items WHERE public_id = ' . $pdo->quote($created['public_id']))->fetchColumn();
    $assert($draftPublishedAt === null, 'saving a draft does not assign a publication timestamp');
    $tests += 5;

    $throws(static fn () => cms_content_repository_update($pdo, 7, $created['public_id'], $created['source_hash'], [
        'title' => 'قدیمی', 'slug' => 'old',
    ], ['title' => 'نباید ذخیره شود']), 'stale draft hash rejected');
    $current = cms_content_repository_find($pdo, $created['public_id']);
    $assert($current['source_document']['content']['title'] === 'محتوای ویرایش‌شده', 'stale update does not overwrite current content');
    $tests += 2;

    $pdo->prepare("UPDATE content_items SET status = 'published', published_at = '2025-02-01 00:00:00' WHERE public_id = :id")->execute(['id' => $created['public_id']]);
    $publishedEdit = cms_content_repository_update($pdo, 7, $created['public_id'], $updated['source_hash'], [
        'title' => 'صفحه منتشرشده ویرایش‌شده', 'slug' => 'published-edit',
    ], ['title' => 'محتوای منتشرشده ویرایش‌شده'], 'published');
    $publishedDateAfterEdit = $pdo->query('SELECT published_at FROM content_items WHERE public_id = ' . $pdo->quote($created['public_id']))->fetchColumn();
    $assert($publishedEdit['status'] === 'published', 'published content can be edited while remaining published');
    $assert($publishedDateAfterEdit === '2025-02-01 00:00:00', 'published edit preserves the original publication timestamp');
cms_content_repository_assert_public_slug_available($pdo, 'article', 'published-edit');
$assert(true, 'an article may use the same slug as a published page because their public URL paths are distinct');
$throws(static fn () => cms_content_repository_assert_public_slug_available($pdo, 'page', 'published-edit'),
    'duplicate published slug within the same content type remains rejected');
    cms_order_chatgpt_publication_marker_store($created['public_id'], str_repeat('a', 64));
    $unpublished = cms_content_repository_set_publish_state(
        $pdo, 7, $created['public_id'], 'page', $publishedEdit['source_hash'], 'published', 'draft'
    );
    $unpublishedDate = $pdo->query('SELECT published_at FROM content_items WHERE public_id = ' . $pdo->quote($created['public_id']))->fetchColumn();
    $assert($unpublished['status'] === 'draft' && $unpublishedDate === null, 'published content can be withdrawn and its publication timestamp is cleared');
    $assert(!cms_order_chatgpt_publication_marker_exists($created['public_id']),
        'unpublishing through the status action revokes translation-order publication authorization');
    $tests += 3;

    $list = cms_content_repository_list($pdo, 'page', 10, 0);
    $assert(count($list) === 2, 'list returns both draft and published metadata rows');
    $assert(!array_key_exists('source_json_path', $list[0]), 'list does not expose private file path');
    $assert(!array_key_exists('source_document', $list[0]), 'list does not load source bodies');
    $tests += 3;
    $assert(cms_content_repository_count($pdo, 'page') === 2, 'count returns all page metadata rows');
    $assert(cms_content_repository_count($pdo, 'article') === 0, 'count isolates content types');
    $assert(cms_content_repository_count($pdo, 'page', '', 'draft') === 1, 'count applies status filter');
    $assert(cms_content_repository_count($pdo, 'page', 'ویرایش‌شده') === 1, 'count applies Persian title search');
    $assert(cms_content_repository_count($pdo, 'page', 'published-edit') === 1, 'page count search includes slug text');
    $throws(static fn () => cms_content_repository_count($pdo, 'page', str_repeat('x', 121)), 'count rejects oversized search');
    $throws(static fn () => cms_content_repository_count($pdo, 'page', '', 'unknown'), 'count rejects unknown status');
    $tests += 7;

    $searchTitle = cms_content_repository_list($pdo, 'page', 10, 0, 'ویرایش‌شده');
    $assert(count($searchTitle) === 1, 'search matches Persian title');
    $searchSlug = cms_content_repository_list($pdo, 'page', 10, 0, 'published-edit');
    $assert(count($searchSlug) === 1, 'search matches slug');
    $searchLiteral = cms_content_repository_list($pdo, 'page', 10, 0, '%');
    $assert(count($searchLiteral) === 0, 'search wildcard characters are treated literally');
    $draftOnly = cms_content_repository_list($pdo, 'page', 10, 0, '', 'draft');
    $assert(count($draftOnly) === 1, 'status filter returns only draft');
    $throws(static fn () => cms_content_repository_list($pdo, 'page', 10, 0, str_repeat('x', 121)), 'oversized search rejected');
    $throws(static fn () => cms_content_repository_list($pdo, 'page', 10, 0, '', 'unknown'), 'unknown status rejected');
    $tests += 6;

    $articleSearchFixture = cms_content_repository_create_draft($pdo, 7, [
        'content_type' => 'article',
        'title' => 'عنوان مستقل مقاله',
        'slug' => 'private-slug-token',
        'category_ids' => [$categoryId],
    ], ['title' => 'محتوای مقاله']);
    $assert(cms_content_category_ids_for_item($pdo, (int) $articleSearchFixture['id']) === [$categoryId],
        'article creation stores its many-to-many category relation');
    $throws(static fn () => cms_content_repository_create_draft($pdo, 7, [
        'content_type' => 'article', 'title' => 'مقاله با نامک تکراری', 'slug' => 'private-slug-token',
        'category_ids' => [$categoryId],
    ], ['title' => 'نباید به بانک افزوده شود']), 'duplicate article slug is rejected by the content-type slug unique key');
    $assert(cms_content_repository_count($pdo, 'article') === 1, 'duplicate article slug leaves exactly one SQL article record');
    $articleFilesAfterDuplicate = glob($jsonRoot . '/articles/*.json') ?: [];
    $assert(count($articleFilesAfterDuplicate) === 1, 'duplicate article slug compensates its uncommitted private JSON source');
    $tests += 3;
    $assert(cms_content_repository_count($pdo, 'article', '', 'all', $categoryId) === 1,
        'article count filters by central category');
    $assert(count(cms_content_repository_list($pdo, 'article', 10, 0, '', 'all', $categoryId)) === 1,
        'article list filters by central category');
    $throws(static fn () => cms_content_repository_create_draft($pdo, 7, [
        'content_type' => 'article', 'title' => 'دسته نامعتبر', 'slug' => 'invalid-category', 'category_ids' => [9999],
    ], ['title' => 'نباید ذخیره شود']), 'article creation rejects missing category IDs');
    $assert(cms_content_repository_list($pdo, 'article', 10, 0, 'private-slug-token') === [],
        'article search does not match slug text');
    $assert(cms_content_repository_count($pdo, 'article', 'private-slug-token') === 0,
        'article count search does not match slug text');
    $assert(cms_content_repository_count($pdo, 'article', 'عنوان مستقل') === 1,
        'article count search matches title text');
    $assert(count(cms_content_repository_list($pdo, 'article', 10, 0, 'عنوان مستقل')) === 1,
        'article search matches title text');
    $tests += 8;

    $second = cms_content_repository_create_draft($pdo, 7, [
        'content_type' => 'page', 'title' => 'درباره', 'slug' => 'about',
    ], ['title' => 'درباره ما']);
    $sameSlugDifferentType = cms_content_repository_create_draft($pdo, 7, [
        'content_type' => 'article', 'title' => 'مقاله با نامک برگه', 'slug' => 'about',
        'category_ids' => [$categoryId],
    ], ['title' => 'مقاله مستقل']);
    $assert($sameSlugDifferentType['content_type'] === 'article'
        && cms_content_repository_find($pdo, $second['public_id'])['content_type'] === 'page',
        'the same slug is permitted once per content type, keeping page and article namespaces distinct');
    $tests++;
    $contentPermissionAllowed = false;
    $throws(static fn () => cms_content_repository_set_archive_state($pdo, 7, $second['public_id'], 'page', $second['source_hash'], 'draft', 'archived'),
        'archive transition rejects revoked content permission');
    $contentPermissionAllowed = true;
    $assert(cms_content_repository_find($pdo, $second['public_id'])['status'] === 'draft',
        'denied archive transition leaves status unchanged');
    $tests += 2;
    $throws(static fn () => cms_content_repository_set_archive_state($pdo, 0, $second['public_id'], 'page', $second['source_hash'], 'draft', 'archived'),
        'archive transition rejects an invalid actor ID');
    $tests++;

    $throws(static fn () => cms_content_repository_delete($pdo, 0, $second['public_id'], 'page', $second['source_hash']),
        'content deletion rejects an invalid actor ID');
    $tests++;
    $contentPermissionAllowed = false;
    $throws(static fn () => cms_content_repository_delete($pdo, 7, $second['public_id'], 'page', $second['source_hash']),
        'content deletion rejects revoked content permission');
    $contentPermissionAllowed = true;
    $assert(cms_content_repository_find($pdo, $second['public_id']) !== null,
        'denied content deletion retains SQL metadata and private source');
    $tests += 2;
    $throws(static fn () => cms_content_repository_update($pdo, 7, $created['public_id'], $publishedEdit['source_hash'], [
        'title' => 'عنوان تکراری', 'slug' => 'about',
    ], ['title' => 'محتوای ناسازگار']), 'duplicate slug update rejected and compensated');
    $restored = cms_content_repository_find($pdo, $created['public_id']);
    $assert($restored['source_document']['content']['title'] === 'محتوای منتشرشده ویرایش‌شده', 'failed update restores the immediately previous JSON content');
    $assert($restored['source_hash'] !== $publishedEdit['source_hash'], 'compensation creates a new immutable revision hash');
    $assert($restored['source_hash'] === cms_content_json_load('page', $created['public_id'])['hash'], 'compensated SQL and JSON hashes match');
    $assert($second['status'] === 'draft', 'second draft remains isolated');
    $tests += 5;

    $archived = cms_content_repository_set_archive_state($pdo, 7, $second['public_id'], 'page', $second['source_hash'], 'draft', 'archived');
    $assert($archived['status'] === 'archived', 'draft can be archived');
    $throws(static fn () => cms_content_repository_set_archive_state($pdo, 7, $second['public_id'], 'page', $second['source_hash'], 'draft', 'archived'), 'stale archive transition rejected');
    $throws(static fn () => cms_content_repository_set_archive_state($pdo, 7, $second['public_id'], 'page', $second['source_hash'], 'archived', 'published'), 'archive API cannot publish content');
    $throws(static fn () => cms_content_repository_set_archive_state($pdo, 7, $second['public_id'], 'article', $second['source_hash'], 'archived', 'draft'), 'archive transition cannot cross content types');
    $restoredSecond = cms_content_repository_set_archive_state($pdo, 7, $second['public_id'], 'page', $second['source_hash'], 'archived', 'draft');
    $assert($restoredSecond['status'] === 'draft', 'archived content can be restored to draft');
    $tests += 5;

    $throws(static fn () => cms_content_repository_set_publish_state(
        $pdo,
        7,  7, $second['public_id'], 'page', $second['source_hash'], 'archived', 'published'
    ), 'archived content cannot be published directly');
    $throws(static fn () => cms_content_repository_set_publish_state(
        $pdo,
        7, $second['public_id'], 'article', $second['source_hash'], 'draft', 'published'
    ), 'publish transition cannot cross content types');
    $throws(static fn () => cms_content_repository_set_publish_state(
        $pdo,
        7, $second['public_id'], 'page', $second['source_hash'], 'draft', 'archived'
    ), 'publish API rejects unsupported target statuses');
    $throws(static fn () => cms_content_repository_set_publish_state(
        $pdo,
        7, $second['public_id'], 'page', $second['source_hash'], 'published', 'draft'
    ), 'draft content cannot be withdrawn as published');
    $tests += 4;

    $throws(static fn () => cms_content_repository_set_publish_state($pdo, 0, $created['public_id'], 'page', $restored['source_hash'], 'draft', 'published'),
        'publish transition rejects an invalid actor ID');
    $tests++;
    $contentPermissionAllowed = false;
    $throws(static fn () => cms_content_repository_set_publish_state($pdo, 7, $created['public_id'], 'page', $restored['source_hash'], 'draft', 'published'),
        'publish transition rejects revoked content permission');
    $contentPermissionAllowed = true;
    $assert(cms_content_repository_find($pdo, $created['public_id'])['status'] === 'draft',
        'denied publish transition leaves status unchanged');
    $tests += 2;

    $multilingualQueueShouldFail = true;
    $throws(static fn () => cms_content_repository_set_publish_state(
        $pdo, 7, $created['public_id'], 'page', $restored['source_hash'], 'draft', 'published'
    ), 'multilingual queue failure aborts publication');
    $multilingualQueueShouldFail = false;
    $statusAfterQueueFailure = $pdo->query('SELECT status FROM content_items WHERE public_id = ' . $pdo->quote($created['public_id']))->fetchColumn();
    $assert($statusAfterQueueFailure === 'draft', 'queue failure rolls back the publication status');
    $tests += 2;

    $published = cms_content_repository_set_publish_state(
        $pdo,
        7, $created['public_id'], 'page', $restored['source_hash'], 'draft', 'published'
    );
    $assert($published['status'] === 'published', 'draft can be published with its current source hash');
    $assert(cms_order_chatgpt_publication_marker_exists($created['public_id']),
        'the explicit publish action stores durable authorization for translation orders');
    $publicItem = cms_content_repository_find_published_by_slug($pdo, 'page', 'published-edit');
    $assert(is_array($publicItem) && $publicItem['public_id'] === $created['public_id'], 'public lookup returns only the published page with matching slug');
    $assert(cms_content_repository_find_published_by_slug($pdo, 'article', 'about') === null, 'public lookup does not cross content types');
    $assert(cms_content_repository_find_published_by_slug($pdo, 'page', 'missing-page') === null, 'unknown published slug returns no item');
    $throws(static fn () => cms_content_repository_find_published_by_slug($pdo, 'page', '../private'), 'public lookup rejects traversal-like slugs');
$throws(static fn () => cms_content_repository_find_published_by_slug($pdo, 'unknown', 'about'), 'public lookup rejects unsupported content types');
$throws(static fn () => cms_content_repository_find_published_by_slug($pdo, 'page', 'Uppercase') === null, 'public lookup requires canonical lowercase slugs');
$throws(static fn () => cms_content_repository_find_published_by_slug($pdo, 'page', str_repeat('a', 191)), 'public lookup rejects slugs beyond the database limit');
    $publishedAt = $pdo->query('SELECT published_at FROM content_items WHERE public_id = ' . $pdo->quote($created['public_id']))->fetchColumn();
    $assert($publishedAt !== false && $publishedAt !== null, 'publishing records the first publication timestamp');
    $pdo->prepare("UPDATE content_items SET published_at = '2025-01-01 00:00:00', updated_at = '2026-01-01 00:00:00' WHERE public_id = :id")->execute(['id' => $created['public_id']]);
    $pdo->prepare("UPDATE content_items SET status = 'published', published_at = '2025-02-01 00:00:00', updated_at = '2024-01-01 00:00:00' WHERE public_id = :id")->execute(['id' => $second['public_id']]);
    $publishedList = cms_content_repository_list($pdo, 'page', 10, 0, '', 'published');
    $publishedIds = array_column($publishedList, 'public_id');
    $secondPosition = array_search($second['public_id'], $publishedIds, true);
    $createdPosition = array_search($created['public_id'], $publishedIds, true);
    $assert(is_int($secondPosition) && is_int($createdPosition)
        && $secondPosition < $createdPosition,
        'published list sorts by publication timestamp instead of last update');
    $pdo->prepare("UPDATE content_items SET status = 'draft', published_at = NULL WHERE public_id = :id")->execute(['id' => $second['public_id']]);
    $tests += 10;

    $throws(static fn () => cms_content_repository_set_publish_state(
        $pdo,
        7, $created['public_id'], 'page', $restored['source_hash'], 'draft', 'published'
    ), 'stale publish transition rejected');
    $unpublished = cms_content_repository_set_publish_state(
        $pdo,
        7, $created['public_id'], 'page', $restored['source_hash'], 'published', 'draft'
    );
    $assert($unpublished['status'] === 'draft', 'published content can be withdrawn to draft');
    $unpublishedAt = $pdo->query('SELECT published_at FROM content_items WHERE public_id = ' . $pdo->quote($created['public_id']))->fetchColumn();
    $assert($unpublishedAt === null, 'withdrawing content clears its publication timestamp');
    $tests += 3;

    $throws(static fn () => cms_content_repository_find($pdo, '../invalid'), 'invalid public ID rejected');
    $tests++;

    $contentCountBeforeDuplicate = (int) $pdo->query('SELECT COUNT(*) FROM content_items')->fetchColumn();
    $pageFilesBeforeDuplicate = count(glob($jsonRoot . '/pages/*.json') ?: []);
    $throws(static fn () => cms_content_repository_create_draft($pdo, 7, [
        'content_type' => 'page',
        'title' => 'تکراری',
        'slug' => 'about',
    ], ['title' => 'این فایل باید پاک شود']), 'duplicate slug transaction rejected');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM content_items')->fetchColumn() === $contentCountBeforeDuplicate, 'failed insert rolled back');
    $pageFiles = glob($jsonRoot . '/pages/*.json') ?: [];
    $assert(count($pageFiles) === $pageFilesBeforeDuplicate, 'failed transaction source compensated');
    $tests += 3;

    $archiveStart = strpos($repositorySource, 'function cms_content_repository_set_archive_state(');
    $publishStart = strpos($repositorySource, 'function cms_content_repository_set_publish_state(');
    $publicLookupStart = strpos($repositorySource, 'function cms_content_repository_find_published_by_slug(');
    $archiveSource = is_int($archiveStart) && is_int($publishStart) ? substr($repositorySource, $archiveStart, $publishStart - $archiveStart) : '';
    $publishSource = is_int($publishStart) && is_int($publicLookupStart) ? substr($repositorySource, $publishStart, $publicLookupStart - $publishStart) : '';
    $assert($archiveSource !== '' && $publishSource !== ''
        && strpos($archiveSource, '$pdo->beginTransaction();') < strpos($archiveSource, "cms_authorization_lock_permission(\$pdo, \$actorId, 'content.manage')")
        && strpos($publishSource, '$pdo->beginTransaction();') < strpos($publishSource, "cms_authorization_lock_permission(\$pdo, \$actorId, 'content.manage')")
        && str_contains($archiveSource, '$pdo->rollBack();')
        && str_contains($publishSource, '$pdo->rollBack();')
        && strpos($updateSource, 'cms_multilingual_queue_source_change') < strpos($updateSource, '$pdo->commit();')
        && strpos($publishSource, 'cms_multilingual_queue_source_change') < strpos($publishSource, '$pdo->commit();')
        && !str_contains($updateSource, 'Multilingual source edit queue failed')
        && !str_contains($publishSource, 'Multilingual publication queue failed'),
        'publish, update and archive queue work is atomic with the content transaction');
    $tests++;

    $throws(static fn () => cms_content_repository_list($pdo, 'page', 101, 0), 'oversized page size rejected');
    $throws(static fn () => cms_content_repository_list($pdo, 'article', 10, -1), 'negative offset rejected');
    $tests += 2;

    $multilingualQueueShouldFail = true;
    $throws(static fn () => cms_content_repository_delete($pdo, 7, $second['public_id'], 'page', $second['source_hash']),
        'deletion is rejected when generated-output cleanup cannot be queued');
    $multilingualQueueShouldFail = false;
    $assert(cms_content_repository_find($pdo, $second['public_id']) !== null,
        'failed cleanup queue rolls back SQL deletion and preserves the source JSON');
    $deletedSecond = cms_content_repository_delete($pdo, 7, $second['public_id'], 'page', $second['source_hash']);
    $assert(end($multilingualDeletedSourceQueueCalls) === $second['public_id'],
        'deleted-source output cleanup is queued before the source SQL row is removed');
    $assert($deletedSecond['deleted'] === true && cms_content_repository_find($pdo, $second['public_id']) === null,
        'authorized deletion removes content metadata after a previously denied attempt');
    $secondPaths = cms_content_json_paths('page', $second['public_id']);
    $assert(!file_exists($secondPaths['current']), 'authorized deletion purges private source after releasing the denied-attempt lock');
    $tests += 5;

    echo 'Content repository tests passed (' . $tests . " assertions).\n";
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($root);
}
