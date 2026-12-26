<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/content_transfer.php';
require_once dirname(__DIR__) . '/app/content_transfer_export.php';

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
$htmlMediaPayload['content']['document']['sections'] = [['type' => 'html', 'html' => '<img src="/media/photo.webp">']];
$htmlMedia = cms_content_transfer_validate_json(json_encode($htmlMediaPayload, JSON_UNESCAPED_UNICODE), 'page');
$assert(!$htmlMedia['ok'] && in_array('media.html_embedded_unsupported', array_column($htmlMedia['errors'], 'code'), true), 'HTML media is rejected without rewriting the original HTML');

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
$assert(str_contains($transferSource, 'media.html_embedded_unsupported')
    && str_contains($transferSource, '$section->html'), 'custom HTML remains byte-preserved and embedded media is rejected instead of rewritten');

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

$badExportItem = [
    'content_type' => 'page', 'title' => 'برگه', 'slug' => 'bad-page', 'excerpt' => '',
    'source_document' => ['content' => ['title' => 'برگه', 'sections' => [['type' => 'html', 'html' => '<img src="/media/private.webp">']]]],
];
try {
    cms_content_transfer_build_envelope($exportPdo, $badExportItem, $exportTime);
    $assert(false, 'export rejects custom HTML with embedded media instead of leaking a source URL');
} catch (CmsContentTransferExportException $exception) {
    $assert(($exception->errors[0]['code'] ?? '') === 'media.html_embedded_unsupported'
        && ($exception->errors[0]['path'] ?? '') === 'content.document.sections[0].html', 'export reports the exact custom HTML media path');
}

$badMetadataItem = [
    'content_type' => 'page', 'title' => 'برگه', 'slug' => 'bad-meta', 'excerpt' => null,
    'source_document' => ['content' => ['title' => 'برگه', 'sections' => []]],
];
try {
    cms_content_transfer_build_envelope($exportPdo, $badMetadataItem, $exportTime);
    $assert(false, 'export rejects malformed source metadata rather than silently dropping it');
} catch (CmsContentTransferExportException $exception) {
    $assert(($exception->errors[0]['path'] ?? '') === 'content.metadata.excerpt', 'export reports malformed metadata at its exact JSON path');
}

$exportSource = file_get_contents(dirname(__DIR__) . '/app/content_transfer_export.php');
$assert(str_contains($exportSource, "'/__kaveh-transfer-media/'")
    && str_contains($exportSource, 'unset($renderDocument'), 'HTML snapshot uses portable media placeholders and excludes installation-specific injected scripts');

$exportEndpointPath = dirname(__DIR__) . '/admin/content-transfer.php';
$assert(is_file($exportEndpointPath), 'dedicated admin export endpoint exists');
$exportEndpointSource = is_file($exportEndpointPath) ? file_get_contents($exportEndpointPath) : '';
$assert(is_string($exportEndpointSource)
    && str_contains($exportEndpointSource, "cms_require_permission('content.manage')")
    && str_contains($exportEndpointSource, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)')
    && str_contains($exportEndpointSource, 'cms_content_repository_find($pdo, $publicId)')
    && str_contains($exportEndpointSource, 'application/x-www-form-urlencoded')
    && str_contains($exportEndpointSource, '$_FILES !== []'), 'export endpoint enforces permission, CSRF, repository integrity, and rejects file bodies');
$assert(is_string($exportEndpointSource)
    && str_contains($exportEndpointSource, "header('Content-Disposition: attachment;")
    && str_contains($exportEndpointSource, "header('Cache-Control: no-store")
    && str_contains($exportEndpointSource, 'cms_content_transfer_build_envelope($pdo, $item)')
    && !str_contains($exportEndpointSource, 'move_uploaded_file(')
    && !str_contains($exportEndpointSource, 'file_put_contents('), 'export endpoint streams the validated JSON without writing transfer files');

$editorPath = dirname(__DIR__) . '/admin/content-edit.php';
$exportScriptPath = dirname(__DIR__) . '/admin/assets/content-transfer.js';
$editorSource = is_file($editorPath) ? file_get_contents($editorPath) : '';
$exportScriptSource = is_file($exportScriptPath) ? file_get_contents($exportScriptPath) : '';
$assert(is_string($editorSource)
    && substr_count($editorSource, 'data-content-export') === 2
    && str_contains($editorSource, "content-transfer.js?v=export-download-1-20261226"), 'page and article editors expose the shared icon-only export control and script');
$assert(is_string($exportScriptSource)
    && str_contains($exportScriptSource, "new URLSearchParams(")
    && str_contains($exportScriptSource, "method: 'POST'")
    && str_contains($exportScriptSource, 'response.blob()')
    && str_contains($exportScriptSource, 'URL.createObjectURL(file)')
    && str_contains($exportScriptSource, 'showError(errorText'), 'browser export script posts securely and downloads the returned JSON blob');
$assert(is_string($exportScriptSource)
    && str_contains($exportScriptSource, "document.addEventListener('cms:content-saved'")
    && str_contains($exportScriptSource, 'navigator.clipboard.writeText')
    && str_contains($exportScriptSource, 'dialog.showModal()'), 'export control follows saved content IDs and exposes a copyable error report');

$assert(is_string($editorSource)
    && substr_count($editorSource, 'data-content-import') === 8
    && str_contains($editorSource, 'accept=".json,application/json"'), 'page and article editors expose an icon-only JSON file selector');
$assert(is_string($exportScriptSource)
    && str_contains($exportScriptSource, 'file.size > 5242880')
    && str_contains($exportScriptSource, "const raw = await file.text()")
    && str_contains($exportScriptSource, 'parsed = JSON.parse(raw)')
    && str_contains($exportScriptSource, 'kaveh-content-transfer')
    && str_contains($exportScriptSource, 'parsed.content_type !== typeField.value'), 'browser preflight checks size, JSON envelope, format, and editor content type');
$assert(is_string($exportScriptSource)
    && str_contains($exportScriptSource, 'selectedImportFile = file')
    && str_contains($exportScriptSource, 'هیچ داده‌ای ارسال یا ذخیره نشده')
    && !str_contains($exportScriptSource, 'new FormData('), 'preflight keeps the selected File in memory and performs no upload or persistence');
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
