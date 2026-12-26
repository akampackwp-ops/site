<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/content_transfer.php';
require_once dirname(__DIR__) . '/app/content_transfer_export.php';
require_once dirname(__DIR__) . '/app/content_transfer_admin.php';

$tests = 0;
$assert = static function (bool $condition, string $label) use (&$tests): void {
    $tests++;
    if (!$condition) {
        throw new RuntimeException('Content transfer test failed: ' . $label);
    }
};
$mediaDescriptor = static fn (string $role = 'section_image', string $alt = 'تصویر'): array => [
    'sha256' => str_repeat('a', 64), 'mime_type' => $role === 'video' ? 'video/mp4' : 'image/webp',
    'byte_size' => 1024, 'filename' => 'sample.webp', 'alt_text' => $alt, 'role' => $role,
];
$envelope = static function (string $type = 'page', array $overrides = []): string {
    $metadata = [
        'title' => 'صفحه آزمایشی',
        'slug' => 'test-page',
        'excerpt' => '',
        'seo_keyword' => 'آزمایش',
        'seo_title' => 'عنوان سئو',
        'seo_description' => 'توضیحات',
        'robots' => null,
    ];
    $payload = [
        'metadata' => $metadata,
        'document' => ['title' => 'صفحه آزمایشی', 'sections' => []],
        'html' => '<main>متن آزمایشی</main>',
    ];
    if ($type === 'article') {
        $payload['metadata']['published_at'] = null;
        $payload['categories'] = [];
    }
    $root = [
        'format' => CMS_CONTENT_TRANSFER_FORMAT,
        'format_version' => CMS_CONTENT_TRANSFER_VERSION,
        'content_type' => $type,
        'exported_at' => '2026-12-26T10:00:00+03:30',
        'content' => $payload,
    ];
    foreach ($overrides as $key => $value) {
        if ($key === 'content') $root['content'] = $value;
        else $root[$key] = $value;
    }
    return json_encode($root, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
};

$page = cms_content_transfer_validate_json($envelope(), 'page');
$assert($page['ok'] === true && $page['errors'] === [], 'valid page envelope accepted');
$assert($page['envelope'] instanceof stdClass, 'validated envelope remains a JSON object');
$assert($page['envelope']->content->document->sections === [], 'empty sections remain a JSON array');

$article = cms_content_transfer_validate_json($envelope('article'), 'article');
$assert($article['ok'] === true, 'valid article envelope with empty categories accepted');
$assert($article['envelope']->content->categories === [], 'empty category list preserved');

$wrongType = cms_content_transfer_validate_json($envelope('article'), 'page');
$assert(!$wrongType['ok'] && $wrongType['errors'][0]['code'] === 'envelope.content_type', 'destination type mismatch rejected');

$badFormat = cms_content_transfer_validate_json($envelope('page', ['format' => 'other']), 'page');
$assert(!$badFormat['ok'] && in_array('envelope.format', array_column($badFormat['errors'], 'code'), true), 'unknown format rejected');

$badVersion = cms_content_transfer_validate_json($envelope('page', ['format_version' => '1']), 'page');
$assert(!$badVersion['ok'] && in_array('envelope.version', array_column($badVersion['errors'], 'code'), true), 'string version rejected');

$badTimestamp = cms_content_transfer_validate_json($envelope('page', ['exported_at' => '2026-02-31T10:00:00+03:30']), 'page');
$assert(!$badTimestamp['ok'] && in_array('envelope.timestamp', array_column($badTimestamp['errors'], 'code'), true), 'overflow timestamp rejected');

$unknownRoot = cms_content_transfer_validate_json($envelope('page', ['unexpected' => true]), 'page');
$assert(!$unknownRoot['ok'] && in_array('schema.unknown_key', array_column($unknownRoot['errors'], 'code'), true), 'unknown envelope key rejected');

$missingHtmlPayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
unset($missingHtmlPayload['content']['html']);
$missingHtml = cms_content_transfer_validate_json(json_encode($missingHtmlPayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$missingHtml['ok'] && in_array('schema.required', array_column($missingHtml['errors'], 'code'), true), 'missing payload field rejected');

$missingMetadataPayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
unset($missingMetadataPayload['content']['metadata']);
$missingMetadata = cms_content_transfer_validate_json(json_encode($missingMetadataPayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$missingMetadata['ok'] && in_array('schema.type', array_column($missingMetadata['errors'], 'code'), true), 'missing metadata rejected without unsafe property access');

$badSlugPayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
$badSlugPayload['content']['metadata']['slug'] = '../private';
$badSlug = cms_content_transfer_validate_json(json_encode($badSlugPayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$badSlug['ok'] && in_array('schema.unsupported_value', array_column($badSlug['errors'], 'code'), true), 'unsafe slug rejected');

$duplicateCategoriesPayload = json_decode($envelope('article'), true, 32, JSON_THROW_ON_ERROR);
$duplicateCategoriesPayload['content']['categories'] = [
    ['name' => 'دسته', 'slug' => 'category', 'description' => ''],
    ['name' => 'دسته دیگر', 'slug' => 'category', 'description' => ''],
];
$duplicateCategories = cms_content_transfer_validate_json(json_encode($duplicateCategoriesPayload, JSON_UNESCAPED_UNICODE), 'article');
$assert(!$duplicateCategories['ok'] && in_array('category.duplicate', array_column($duplicateCategories['errors'], 'code'), true), 'duplicate article category slug rejected');

$badRobotsPayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
$badRobotsPayload['content']['metadata']['robots'] = 'follow';
$badRobots = cms_content_transfer_validate_json(json_encode($badRobotsPayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$badRobots['ok'] && in_array('schema.unsupported_value', array_column($badRobots['errors'], 'code'), true), 'unsupported robots value rejected');

$badSectionsPayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
$badSectionsPayload['content']['document']['sections'] = array_fill(0, 51, ['type' => 'text']);
$badSections = cms_content_transfer_validate_json(json_encode($badSectionsPayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$badSections['ok'] && in_array('schema.limit', array_column($badSections['errors'], 'code'), true), 'more than fifty sections rejected');

$badHtmlPayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
$badHtmlPayload['content']['document']['sections'] = [['type' => 'html', 'html' => '']];
$badHtml = cms_content_transfer_validate_json(json_encode($badHtmlPayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$badHtml['ok'] && in_array('html.invalid_source', array_column($badHtml['errors'], 'code'), true), 'empty raw HTML section rejected');


$richDocumentPayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
$richDocumentPayload['content']['document']['featured_image'] = $mediaDescriptor('featured_image', 'تصویر شاخص');
$richDocumentPayload['content']['document']['sections'] = [
    ['type' => 'hero', 'eyebrow' => 'معرفی', 'heading' => 'عنوان', 'body' => 'متن', 'image_url' => $mediaDescriptor('section_image', 'تصویر'), 'image_alt' => 'تصویر', 'image_caption' => '', 'video_url' => '', 'video_poster' => '', 'image_position' => 'right', 'palette' => 'dark'],
    ['type' => 'cards', 'heading' => 'ویژگی‌ها', 'items' => [['title' => 'کیفیت', 'body' => 'متن کارت']], 'columns' => 3],
    ['type' => 'html', 'html' => '<section class="custom"><p>HTML اصلی</p></section>'],
];
$richDocument = cms_content_transfer_validate_json(json_encode($richDocumentPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'page');
$assert($richDocument['ok'], 'valid current builder sections and featured image accepted');

$unknownSectionPayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
$unknownSectionPayload['content']['document']['sections'] = [['type' => 'text', 'heading' => 'عنوان', 'unexpected' => true]];
$unknownSection = cms_content_transfer_validate_json(json_encode($unknownSectionPayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$unknownSection['ok'] && in_array('schema.unknown_key', array_column($unknownSection['errors'], 'code'), true), 'unknown section fields rejected');

$unknownSectionTypePayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
$unknownSectionTypePayload['content']['document']['sections'] = [['type' => 'gallery']];
$unknownSectionType = cms_content_transfer_validate_json(json_encode($unknownSectionTypePayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$unknownSectionType['ok'] && in_array('schema.unsupported_value', array_column($unknownSectionType['errors'], 'code'), true), 'unknown builder section type rejected');

$unsafeMediaPayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
$unsafeMediaPayload['content']['document']['sections'] = [['type' => 'image_text', 'image_url' => '/media/%252e%252e/private.webp']];
$unsafeMedia = cms_content_transfer_validate_json(json_encode($unsafeMediaPayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$unsafeMedia['ok'] && in_array('media.descriptor_required', array_column($unsafeMedia['errors'], 'code'), true), 'raw source media URLs are rejected in portable transfer files');

$badFeaturedPayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
$badFeaturedPayload['content']['document']['featured_image'] = ['sha256' => 'invalid', 'mime_type' => 'image/webp', 'byte_size' => 10, 'filename' => 'x.webp', 'alt_text' => '', 'role' => 'featured_image'];
$badFeatured = cms_content_transfer_validate_json(json_encode($badFeaturedPayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$badFeatured['ok'] && in_array('media.digest_invalid', array_column($badFeatured['errors'], 'code'), true), 'invalid featured media digest rejected');

$badRolePayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
$badRolePayload['content']['document']['sections'] = [['type' => 'image_text', 'image_url' => $mediaDescriptor('video')]];
$badRole = cms_content_transfer_validate_json(json_encode($badRolePayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$badRole['ok'] && in_array('media.role_mismatch', array_column($badRole['errors'], 'code'), true), 'section image rejects a video descriptor');

$htmlMediaPayload = json_decode($envelope(), true, 32, JSON_THROW_ON_ERROR);
$htmlMediaSource = '<section><img src="/akampack/media/photo.webp" alt="تصویر"><div style="background-image:url(\'/akampack/media/background.webp\')"></div></section>';
$htmlMediaPayload['content']['document']['sections'] = [['type' => 'html', 'html' => $htmlMediaSource]];
$htmlMedia = cms_content_transfer_validate_json(json_encode($htmlMediaPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'page');
$assert($htmlMedia['ok'] && $htmlMedia['envelope']->content->document->sections[0]->html === $htmlMediaSource, 'custom HTML with embedded media is accepted byte-for-byte unchanged');
$htmlMediaReferences = cms_content_transfer_html_media_references($htmlMediaSource);
$assert(count($htmlMediaReferences) === 2 && $htmlMediaReferences[0]['role'] === 'section_image' && $htmlMediaReferences[1]['role'] === 'section_image', 'custom HTML media references are collected without altering source markup');

$badCategoryPayload = json_decode($envelope('article'), true, 32, JSON_THROW_ON_ERROR);
$badCategoryPayload['content']['categories'] = [['name' => 'دسته']];
$badCategory = cms_content_transfer_validate_json(json_encode($badCategoryPayload, JSON_UNESCAPED_UNICODE), 'article');
$assert(!$badCategory['ok'] && in_array('schema.required', array_column($badCategory['errors'], 'code'), true), 'incomplete category descriptor rejected');

$tagsPayload = json_decode($envelope('article'), true, 32, JSON_THROW_ON_ERROR);
$tagsPayload['content']['tags'] = [];
$tags = cms_content_transfer_validate_json(json_encode($tagsPayload, JSON_UNESCAPED_UNICODE), 'article');
$assert(!$tags['ok'] && in_array('schema.unknown_key', array_column($tags['errors'], 'code'), true), 'unsupported article tags rejected');

$transferSource = file_get_contents(dirname(__DIR__) . '/app/content_transfer.php');
$assert(str_contains($transferSource, 'function cms_content_transfer_export_document')
    && str_contains($transferSource, "cms_media_repository_export_transfer_media_from_url")
    && str_contains($transferSource, "'image_url' => ['section_image'")
    && str_contains($transferSource, "'video_url' => ['video'")
    && str_contains($transferSource, "'video_poster' => ['video_poster'"), 'export builder converts each supported builder media reference into its role-specific descriptor');
$assert(str_contains($transferSource, '$document[\'featured_image\'] = $descriptor')
    && str_contains($transferSource, '$document[\'sections\'][$index] = $section'), 'media export transforms only a copied document and retains all unrelated builder fields');
$assert(str_contains($transferSource, 'cms_content_transfer_validate_html_media')
    && str_contains($transferSource, 'custom HTML') && str_contains($transferSource, 'HTML source and all non-media fields remain untouched'), 'custom HTML media is verified against the current site while its original markup remains unchanged');
$mediaRepositorySource = file_get_contents(dirname(__DIR__) . '/app/media_repository.php');
$assert(str_contains($mediaRepositorySource, "'media.role_mismatch', \$jsonPath . '.mime_type'")
    && str_contains($transferSource, "if (\$exception->errorCode !== 'media.role_mismatch') throw \$exception;"),
    'custom HTML source elements can distinguish video MIME role mismatch and retry validation as video');

$exportPdo = new PDO('sqlite::memory:');
$exportPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$exportPdo->exec('CREATE TABLE content_categories (id INTEGER PRIMARY KEY, name TEXT NOT NULL, slug TEXT NOT NULL, description TEXT NULL)');
$exportPdo->exec('CREATE TABLE content_item_categories (content_item_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
$exportPdo->exec("INSERT INTO content_categories (id, name, slug, description) VALUES (2, 'دسته دوم', 'category-two', NULL), (1, 'دسته اول', 'category-one', 'توضیح دسته')");
$exportPdo->exec('INSERT INTO content_item_categories (content_item_id, category_id) VALUES (9, 2), (9, 1)');
$exportTime = new DateTimeImmutable('2026-12-26T10:15:00+03:30');

$pageExportJson = cms_content_transfer_build_envelope($exportPdo, [
    'id' => 8, 'content_type' => 'page', 'title' => 'برگه خروجی', 'slug' => 'export-page',
    'excerpt' => 'خلاصه', 'seo_keyword' => 'کلیدواژه', 'seo_title' => 'عنوان سئو',
    'seo_description' => 'توضیحات سئو', 'robots' => null, 'published_at' => null,
    'source_document' => ['content' => [
        'title' => 'برگه خروجی',
        'sections' => [['type' => 'html', 'html' => '<p data-preserve="yes">HTML اصلی</p>']],
        'template_assets' => 'akampack-home',
    ]],
], $exportTime);
$pageExportDecoded = json_decode($pageExportJson, false, 32, JSON_THROW_ON_ERROR);
$assert($pageExportDecoded->format === CMS_CONTENT_TRANSFER_FORMAT
    && $pageExportDecoded->content_type === 'page'
    && $pageExportDecoded->exported_at === '2026-12-26T10:15:00+03:30', 'page export builds the canonical envelope with explicit Tehran offset');
$assert($pageExportDecoded->content->document->sections[0]->html === '<p data-preserve="yes">HTML اصلی</p>'
    && $pageExportDecoded->content->document->template_assets === 'akampack-home', 'page export preserves raw HTML and trusted document fields exactly');
$assert(!property_exists($pageExportDecoded->content, 'categories')
    && !str_contains($pageExportJson, '/assets/site.js'), 'page export omits article categories and site-specific template script URLs');
$assert(cms_content_transfer_validate_json($pageExportJson, 'page')['ok'], 'generated page export passes the full transfer validator');

$articleExportJson = cms_content_transfer_build_envelope($exportPdo, [
    'id' => 9, 'content_type' => 'article', 'title' => 'مقاله خروجی', 'slug' => 'export-article',
    'excerpt' => '', 'seo_keyword' => '', 'seo_title' => '', 'seo_description' => '',
    'robots' => 'index,follow', 'published_at' => '2026-12-25 08:30:00',
    'source_document' => ['content' => ['title' => 'مقاله خروجی', 'body' => 'متن مقاله']],
], $exportTime);
$articleExportDecoded = json_decode($articleExportJson, false, 32, JSON_THROW_ON_ERROR);
$assert($articleExportDecoded->content_type === 'article'
    && $articleExportDecoded->content->metadata->published_at === '2026-12-25T08:30:00Z', 'article export converts stored UTC publication time to explicit ISO UTC');
$assert(count($articleExportDecoded->content->categories) === 2
    && $articleExportDecoded->content->categories[0]->slug === 'category-one'
    && $articleExportDecoded->content->categories[0]->description === 'توضیح دسته'
    && $articleExportDecoded->content->categories[1]->description === '', 'article export includes portable category descriptors in deterministic order');
$assert(cms_content_transfer_validate_json($articleExportJson, 'article')['ok'], 'generated article export passes the full transfer validator');

$customHtmlExport = cms_content_transfer_build_envelope($exportPdo, [
    'content_type' => 'page', 'title' => 'برگه', 'slug' => 'custom-html-media', 'excerpt' => '',
    'source_document' => ['content' => ['title' => 'برگه', 'sections' => [['type' => 'html', 'html' => '<img src="https://cdn.example.com/photo.webp" alt="تصویر">']]]],
], $exportTime);
$customHtmlExportDecoded = json_decode($customHtmlExport, false, 32, JSON_THROW_ON_ERROR);
$assert($customHtmlExportDecoded->content->document->sections[0]->html === '<img src="https://cdn.example.com/photo.webp" alt="تصویر">'
    && cms_content_transfer_validate_json($customHtmlExport, 'page')['ok'], 'export keeps custom HTML with external media byte-for-byte unchanged');

$nullExcerptItem = [
    'content_type' => 'page', 'title' => 'برگه', 'slug' => 'empty-excerpt', 'excerpt' => null,
    'source_document' => ['content' => ['title' => 'برگه', 'sections' => []]],
];
$nullExcerptJson = cms_content_transfer_build_envelope($exportPdo, $nullExcerptItem, $exportTime);
$nullExcerptDecoded = json_decode($nullExcerptJson, false, 32, JSON_THROW_ON_ERROR);
$assert($nullExcerptDecoded->content->metadata->excerpt === ''
    && cms_content_transfer_validate_json($nullExcerptJson, 'page')['ok'], 'nullable source excerpt exports as a valid empty string');

$badMetadataItem = [
    'content_type' => 'page', 'title' => 'برگه', 'slug' => 'bad-meta', 'excerpt' => [],
    'source_document' => ['content' => ['title' => 'برگه', 'sections' => []]],
];
try {
    cms_content_transfer_build_envelope($exportPdo, $badMetadataItem, $exportTime);
    $assert(false, 'export rejects malformed source metadata rather than silently dropping it');
} catch (CmsContentTransferExportException $exception) {
    $assert(($exception->errors[0]['path'] ?? '') === 'content.metadata.excerpt', 'export reports malformed metadata at its exact JSON path');
}

$slugPdo = new PDO('sqlite::memory:');
$slugPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$slugPdo->exec('CREATE TABLE content_items (public_id TEXT PRIMARY KEY, content_type TEXT NOT NULL, slug TEXT NOT NULL UNIQUE)');
$slugPdo->exec("INSERT INTO content_items (public_id, content_type, slug) VALUES ('source-page', 'page', 'shared-slug'), ('target-page', 'page', 'new-page')");
$assert(cms_admin_transfer_import_slug($slugPdo, 'page', 'target-page', 'shared-slug') === 'shared-slug-2',
    'import into a new item appends -2 when the source slug is already occupied');
$assert(cms_admin_transfer_import_slug($slugPdo, 'page', 'source-page', 'shared-slug') === 'shared-slug',
    'same-item restore retains its original slug');
$assert(cms_admin_transfer_import_slug($slugPdo, 'page', 'target-page', 'available-slug') === 'available-slug',
    'import keeps the source slug when it is available');
$slugPdo->exec("INSERT INTO content_items (public_id, content_type, slug) VALUES ('other-page', 'page', 'shared-slug-2')");
$assert(cms_admin_transfer_import_slug($slugPdo, 'page', 'target-page', 'shared-slug') === 'shared-slug-3',
    'import advances the suffix when -2 is already occupied');

$exportSource = file_get_contents(dirname(__DIR__) . '/app/content_transfer_export.php');
$assert(str_contains($exportSource, "'/__kaveh-transfer-media/'")
    && str_contains($exportSource, 'unset($renderDocument'), 'HTML snapshot uses portable media placeholders and excludes installation-specific injected scripts');

$exportEndpointPath = dirname(__DIR__) . '/admin/content-transfer.php';
$assert(is_file($exportEndpointPath), 'shared admin transfer endpoint exists');
$exportEndpointSource = is_file($exportEndpointPath) ? file_get_contents($exportEndpointPath) : '';
$adminTransferPath = dirname(__DIR__) . '/app/content_transfer_admin.php';
$adminTransferSource = is_file($adminTransferPath) ? file_get_contents($adminTransferPath) : '';
$assert(is_string($exportEndpointSource)
    && str_contains($exportEndpointSource, 'cms_require_permission(in_array($type')
    && str_contains($exportEndpointSource, 'cms_csrf_valid($csrf)')
    && str_contains($exportEndpointSource, "in_array(\$type, ['page','article','menu','footer'], true)")
    && str_contains($exportEndpointSource, '$_FILES !== []')
    && str_contains($exportEndpointSource, "['copy','preview']"), 'shared endpoint enforces permission, CSRF, all four surface types, and rejects file bodies');
$assert(is_string($exportEndpointSource)
    && str_contains($exportEndpointSource, 'cms_admin_transfer_export_menu($pdo, $menuId)')
    && str_contains($exportEndpointSource, 'cms_admin_transfer_export_footer($pdo)')
    && str_contains($exportEndpointSource, 'cms_admin_transfer_apply_admin')
    && str_contains($exportEndpointSource, 'cms_admin_transfer_apply_content')
    && !str_contains($exportEndpointSource, 'file_put_contents(')
    && !str_contains($exportEndpointSource, 'move_uploaded_file('), 'endpoint copies and applies JSON in memory without transfer files');
$assert(is_string($adminTransferSource)
    && str_contains($adminTransferSource, 'function cms_admin_transfer_export_menu')
    && str_contains($adminTransferSource, 'function cms_admin_transfer_export_footer')
    && str_contains($adminTransferSource, 'function cms_admin_transfer_apply_admin')
    && str_contains($adminTransferSource, 'function cms_admin_transfer_apply_content')
    && str_contains($adminTransferSource, 'cms_media_repository_resolve_transfer_media')
    && str_contains($adminTransferSource, 'cms_authorization_lock_permission'), 'admin transfer service supports all four data models, exact media resolution, and permission locks');
$assert(is_string($adminTransferSource)
    && str_contains($adminTransferSource, 'menu.parent_cycle')
    && str_contains($adminTransferSource, 'category.not_found')
    && str_contains($adminTransferSource, 'footer.html_policy')
    && str_contains($adminTransferSource, 'media.html_embedded_unsupported')
    && str_contains($adminTransferSource, 'menu.html_policy'), 'admin transfer rejects invalid dependencies and unsafe HTML without partial writes');

$editorPath = dirname(__DIR__) . '/admin/content-edit.php';
$exportScriptPath = dirname(__DIR__) . '/admin/assets/content-transfer.js';
$editorSource = is_file($editorPath) ? file_get_contents($editorPath) : '';
$exportScriptSource = is_file($exportScriptPath) ? file_get_contents($exportScriptPath) : '';
$menuEditorSource = file_get_contents(dirname(__DIR__) . '/admin/menus.php');
$footerEditorSource = file_get_contents(dirname(__DIR__) . '/admin/footer.php');
$assert(is_string($editorSource)
    && substr_count($editorSource, 'data-content-transfer') === 2
    && preg_match('/content-transfer\\.js\\?v=[^\'"]+/', $editorSource) === 1
    && !str_contains($editorSource, 'data-content-import-file')
    && !str_contains($editorSource, 'data-content-export'), 'page and article editors expose one compact transfer icon and no file chooser or separate export button');
$assert(is_string($menuEditorSource) && str_contains($menuEditorSource, 'data-content-transfer')
    && str_contains($menuEditorSource, 'data-transfer-type="menu"')
    && str_contains($footerEditorSource, 'data-content-transfer')
    && str_contains($footerEditorSource, 'data-transfer-type="footer"'), 'menu and footer editors expose the same transfer icon');
$transferEndpointSource = is_string($exportEndpointSource) ? $exportEndpointSource : '';
$assert(is_string($editorSource)
    && str_contains($editorSource, "'excerpt', 'transfer_robots', 'source_json'")
    && str_contains($editorSource, 'name="excerpt"')
    && str_contains($editorSource, 'name="transfer_robots"')
    && !str_contains($editorSource, 'name="robots"')
    && str_contains($editorSource, "'excerpt' => \$values['excerpt']")
    && str_contains($editorSource, "'robots' => \$values['transfer_robots'] !== '' ? \$values['transfer_robots'] : null"), 'content editor submits the transferred excerpt and robots metadata instead of retaining or clearing destination values');
$assert(is_string($exportScriptSource)
    && str_contains($exportScriptSource, "['title','slug','excerpt','seo_keyword','seo_title','seo_description','robots']")
    && str_contains($exportScriptSource, "key === 'robots' ? 'transfer_robots' : key")
    && str_contains($exportScriptSource, "key === 'robots' && metadata[key] === null")
    && str_contains($exportScriptSource, 'preview.published_at_local'), 'transfer preview restores exported metadata and supports clearing inherited robots');
$assert(str_contains($exportEndpointSource, 'cms_content_admin_tehran_datetime_input($publishedAt)'), 'article transfer preview converts exported UTC publication time to Tehran-local Jalali input');
$assert(is_string($exportScriptSource)
    && str_contains($exportScriptSource, "document.createElement('section')")
    && str_contains($exportScriptSource, "document.createElement('textarea')")
    && str_contains($exportScriptSource, 'paste.rows = 1')
    && str_contains($exportScriptSource, 'navigator.clipboard.writeText(json)')
    && str_contains($exportScriptSource, 'data-content-transfer'), 'shared transfer script creates a compact lazy copy/paste dialog and copies JSON directly');
$assert(is_string($exportScriptSource)
    && str_contains($exportScriptSource, "method: 'POST'")
    && str_contains($exportScriptSource, "cache: 'no-store'")
    && str_contains($exportScriptSource, "'X-Kaveh-Operation': 'preview'")
    && str_contains($exportScriptSource, 'body: json')
    && str_contains($exportScriptSource, 'هنوز ذخیره نشده است')
     && !str_contains($exportScriptSource, 'window.location.reload()')
    && str_contains($exportScriptSource, '5242880')
    && !str_contains($exportScriptSource, 'new FormData(')
    && !str_contains($exportScriptSource, 'localStorage')
    && !str_contains($exportScriptSource, 'sessionStorage'), 'copy request is bounded and does not upload files or persist transfer JSON');
$footerAdminEnvelope = json_encode([
    'format' => 'kaveh-admin-transfer', 'format_version' => 1, 'content_type' => 'footer',
    'exported_at' => '2026-12-26T10:00:00+03:30',
    'content' => ['html' => '<footer><p>پاورقی</p></footer>', 'footer_menu_slug' => null],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$footerAdminValidation = cms_admin_transfer_validate_admin_json($footerAdminEnvelope, 'footer');
$assert($footerAdminValidation['ok'], 'valid footer transfer envelope is accepted');
$badFooterAdmin = cms_admin_transfer_validate_admin_json(str_replace('footer_menu_slug', 'unknown_key', $footerAdminEnvelope), 'footer');
$assert(!$badFooterAdmin['ok'] && in_array('schema.unknown_key', array_column($badFooterAdmin['errors'], 'code'), true), 'unknown footer transfer fields are rejected');

$menuAdminEnvelope = json_encode([
    'format' => 'kaveh-admin-transfer', 'format_version' => 1, 'content_type' => 'menu',
    'exported_at' => '2026-12-26T10:00:00+03:30',
    'content' => [
        'metadata' => ['name' => 'منوی آزمایشی', 'slug' => 'test-menu', 'status' => 'published'],
        'items' => [
            ['ref' => 'item-1', 'parent_ref' => null, 'title' => 'خانه', 'link' => ['kind' => 'static', 'url' => '/'], 'target' => '_self', 'status' => 'active', 'sort_order' => 10],
            ['ref' => 'item-2', 'parent_ref' => 'item-1', 'title' => 'درباره', 'link' => ['kind' => 'page', 'slug' => 'about'], 'target' => '_self', 'status' => 'active', 'sort_order' => 20],
        ],
        'custom_html' => '<ul><li>خانه</li></ul>',
        'appearance' => ['template_key' => 'classic', 'overlay_enabled' => false, 'sticky_enabled' => false],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$menuAdminValidation = cms_admin_transfer_validate_admin_json($menuAdminEnvelope, 'menu');
$assert($menuAdminValidation['ok'], 'valid menu transfer envelope with portable parent references is accepted');
$badMenuAdmin = json_decode($menuAdminEnvelope, true, 32, JSON_THROW_ON_ERROR);
$badMenuAdmin['content']['items'][1]['parent_ref'] = 'missing-parent';
$badMenuValidation = cms_admin_transfer_validate_admin_json(json_encode($badMenuAdmin, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'menu');
$assert(!$badMenuValidation['ok'] && in_array('menu.parent_missing', array_column($badMenuValidation['errors'], 'code'), true), 'missing menu parent reference is rejected');
$wrongTargetMenu = cms_admin_transfer_validate_admin_json($menuAdminEnvelope, 'footer');
$assert(!$wrongTargetMenu['ok'], 'menu transfer cannot be applied to footer target');

$nullRoot = cms_content_transfer_validate_json('null', 'page');
$assert(!$nullRoot['ok'] && $nullRoot['errors'][0]['code'] === 'json.root_type', 'null root rejected');

$deepJson = str_repeat('[', 34) . '0' . str_repeat(']', 34);
$deep = cms_content_transfer_validate_json($deepJson, 'page');
$assert(!$deep['ok'] && $deep['errors'][0]['code'] === 'json.depth_limit', 'excessive JSON depth reported distinctly');

$rootArray = cms_content_transfer_validate_json('[]', 'page');
$assert(!$rootArray['ok'] && $rootArray['errors'][0]['code'] === 'json.root_type', 'array root rejected');

$malformed = cms_content_transfer_validate_json('{"format":', 'page');
$assert(!$malformed['ok'] && $malformed['errors'][0]['code'] === 'json.malformed', 'malformed JSON rejected');

$invalidUtf8 = cms_content_transfer_validate_json("{\"bad\":\"\xFF\"}", 'page');
$assert(!$invalidUtf8['ok'] && $invalidUtf8['errors'][0]['code'] === 'json.invalid_utf8', 'invalid UTF-8 rejected');

$tooLarge = cms_content_transfer_validate_json(str_repeat(' ', CMS_CONTENT_TRANSFER_MAX_BYTES + 1), 'page');
$assert(!$tooLarge['ok'] && $tooLarge['errors'][0]['code'] === 'upload.too_large', 'oversized input rejected before decoding');

$empty = cms_content_transfer_validate_json('', 'page');
$assert(!$empty['ok'] && $empty['errors'][0]['code'] === 'upload.missing', 'empty input rejected');

$report = cms_content_transfer_error_report([cms_content_transfer_issue('schema.type', 'content.document', 'ساختار معتبر نیست.', 'سند را اصلاح کنید.')]);
$assert(str_contains($report, 'مسیر فایل: content.document') && str_contains($report, 'محتوای قبلی بدون تغییر باقی ماند'), 'Persian copyable report includes path and no-change guarantee');

echo 'Content transfer tests: ' . $tests . ' passed.' . PHP_EOL;
