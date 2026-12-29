<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
require_once dirname(__DIR__) . '/modules/multilingual/tests/fixtures/legacy-order-chatgpt.php';
require_once dirname(__DIR__) . '/app/content_renderer.php';

$sharedChromeSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/translation_service.php');
$sharedChromeStart = is_string($sharedChromeSource)
    ? strpos($sharedChromeSource, 'function cms_multilingual_build_shared_chrome(')
    : false;
$sharedChromeEnd = $sharedChromeStart === false
    ? false
    : strpos($sharedChromeSource, 'function cms_multilingual_shared_chrome_uses_builder(', $sharedChromeStart);
$sharedChromeBuilder = $sharedChromeStart !== false && $sharedChromeEnd !== false
    ? substr($sharedChromeSource, $sharedChromeStart, $sharedChromeEnd - $sharedChromeStart)
    : '';
$emptyMenuSwitcherFallback = str_contains($sharedChromeBuilder, '// Keep the page-specific language switcher inside the header even without a primary menu.')
    && str_contains($sharedChromeBuilder, '$header .= \'<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->\';');
if (!$emptyMenuSwitcherFallback) {
    throw new RuntimeException('The language switcher must retain a valid header injection slot when no primary menu is configured.');
}

$source = [
    'title' => 'عنوان فارسی',
    'actions' => [
        ['title' => 'متن پیوند', 'url' => '/مسیر/ثابت/'],
    ],
    'sections' => [
        [
            'type' => 'hero',
            'heading' => 'سرعنوان',
            'body' => 'متن اصلی',
            'palette' => 'dark',
        ],
        [
            'type' => 'image_text',
            'image_alt' => 'توضیح تصویر',
            'image_caption' => 'زیرنویس',
            'image_url' => '/media/example.webp',
        ],
    ],
];

$metadataSource = [
    'title' => 'عنوان فارسی',
    'slug' => 'persian-title',
    'excerpt' => 'خلاصه فارسی',
    'seo_title' => 'عنوان سئو',
    'seo_description' => 'توضیحات سئو',
    'seo_keyword' => 'کلیدواژه',
];
$requestedBundle = [
    'format' => 'kaveh-translation-bundle',
    'schema' => 2,
    'source_locale' => 'fa-IR',
    'content_packages' => [[
        'format' => 'kaveh-translation-package',
        'schema' => 2,
        'source' => ['content_id' => 'article-001', 'sha256' => str_repeat('a', 64), 'metadata_sha256' => str_repeat('b', 64)],
        'target' => ['locale' => 'en', 'title' => ''],
        'segments' => [],
    ]],
    'shared_packages' => [[
        'format' => 'kaveh-shared-translation-package',
        'schema' => 1,
        'source_locale' => 'fa-IR',
        'target_locale' => 'en',
        'segments' => [[
            'key' => 'site:footer:title',
            'id' => 'sh_' . substr(hash('sha256', 'site:footer:title'), 0, 20),
            'source' => 'عنوان',
            'source_hash' => hash('sha256', 'عنوان'),
            'translation' => '',
        ]],
    ]],
];
$completeDeliveryBundle = $requestedBundle;
$completeDeliveryBundle['content_packages'][0]['target']['title'] = 'Translated title';
$completeDeliveryBundle['shared_packages'][0]['segments'][0]['translation'] = 'Translated footer';
if (!cms_multilingual_delivery_matches_order_bundle($requestedBundle, $completeDeliveryBundle)) {
    throw new RuntimeException('A complete translation delivery must preserve every requested source identity.');
}
$omittedDelivery = $completeDeliveryBundle;
$omittedDelivery['content_packages'] = [];
if (cms_multilingual_delivery_matches_order_bundle($requestedBundle, $omittedDelivery)) {
    throw new RuntimeException('A delivery that omits a requested content package must be rejected.');
}
$downgradedSchemaDelivery = $completeDeliveryBundle;
$downgradedSchemaDelivery['content_packages'][0]['schema'] = 1;
if (cms_multilingual_delivery_matches_order_bundle($requestedBundle, $downgradedSchemaDelivery)) {
    throw new RuntimeException('A delivery that changes the requested content-package schema must be rejected.');
}
$alteredSourceDelivery = $completeDeliveryBundle;
$alteredSourceDelivery['content_packages'][0]['source']['sha256'] = str_repeat('c', 64);
if (cms_multilingual_delivery_matches_order_bundle($requestedBundle, $alteredSourceDelivery)) {
    throw new RuntimeException('A delivery that changes the requested source fingerprint must be rejected.');
}
$omittedSharedDelivery = $completeDeliveryBundle;
$omittedSharedDelivery['shared_packages'][0]['segments'] = [];
if (cms_multilingual_delivery_matches_order_bundle($requestedBundle, $omittedSharedDelivery)) {
    throw new RuntimeException('A delivery that omits a requested shared segment must be rejected.');
}

$isolatedRequest = [
    'format' => 'kaveh-translation-bundle',
    'schema' => 2,
    'source_locale' => 'fa-IR',
    'content_packages' => [[
        'format' => 'kaveh-translation-package',
        'schema' => 3,
        'segmenter_version' => 2,
        'source' => ['content_id' => 'page-locked-001', 'revision' => 7, 'sha256' => str_repeat('c', 64), 'metadata_sha256' => str_repeat('d', 64)],
        'target' => ['locale' => 'en', 'title' => ''],
        'segments' => [[
            'id' => 's_locked_body', 'path' => '/sections/0/body', 'source' => 'متن اصلی فارسی',
        ]],
        'metadata_segments' => [[
            'id' => 'meta_title', 'field' => 'title', 'source' => 'عنوان فارسی', 'source_hash' => hash('sha256', 'عنوان فارسی'),
        ]],
        'delta_segments_only' => true,
    ]],
    'shared_packages' => [[
        'format' => 'kaveh-shared-translation-package',
        'schema' => 1,
        'source_locale' => 'fa-IR',
        'target_locale' => 'en',
        'segments' => [[
            'key' => 'site:footer:label',
            'id' => 'sh_' . substr(hash('sha256', 'site:footer:label'), 0, 20),
            'source' => 'پیوند',
            'source_hash' => hash('sha256', 'پیوند'),
        ]],
    ]],
];
$isolatedHash = hash('sha256', json_encode($isolatedRequest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$isolatedResponse = [
    'format' => 'kaveh-translation-response',
    'schema' => 1,
    'source_bundle_sha256' => $isolatedHash,
    'content' => [[
        'content_id' => 'page-locked-001',
        'locale' => 'en',
        'translations' => [
            ['id' => 's_locked_body', 'text' => 'Translated body'],
            ['id' => 'meta_title', 'text' => 'Translated title'],
        ],
    ]],
    'shared' => [[
        'locale' => 'en',
        'translations' => [[
            'key' => 'site:footer:label',
            'id' => 'sh_' . substr(hash('sha256', 'site:footer:label'), 0, 20),
            'text' => 'Link',
        ]],
    ]],
];
$isolatedMerged = cms_multilingual_translation_response_to_bundle($isolatedRequest, $isolatedResponse, $isolatedHash);
if (($isolatedMerged['content_packages'][0]['source'] ?? null) !== $isolatedRequest['content_packages'][0]['source']
    || ($isolatedMerged['content_packages'][0]['segments'][0]['path'] ?? null) !== '/sections/0/body'
    || ($isolatedMerged['content_packages'][0]['segments'][0]['source'] ?? null) !== 'متن اصلی فارسی'
    || ($isolatedMerged['content_packages'][0]['segments'][0]['translation'] ?? null) !== 'Translated body'
    || ($isolatedMerged['content_packages'][0]['target']['title'] ?? null) !== 'Translated title'
    || ($isolatedMerged['shared_packages'][0]['segments'][0]['translation'] ?? null) !== 'Link'
    || !cms_multilingual_delivery_matches_order_bundle($isolatedRequest, $isolatedMerged)) {
    throw new RuntimeException('An isolated translation response must merge only by ID while every source field remains byte-for-byte unchanged.');
}
$assertResponseRejected = static function (callable $callback, string $message): void {
    try {
        $callback();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException($message);
};
$mutatedImmutableRequest = $isolatedRequest;
$mutatedImmutableRequest['content_packages'][0]['source']['revision'] = 8;
$assertResponseRejected(fn() => cms_multilingual_translation_response_to_bundle($mutatedImmutableRequest, $isolatedResponse, $isolatedHash),
    'isolated responses cannot be applied when the canonical source bundle has changed');
$badResponseHash = $isolatedResponse;
$badResponseHash['source_bundle_sha256'] = str_repeat('0', 64);
$assertResponseRejected(fn() => cms_multilingual_translation_response_to_bundle($isolatedRequest, $badResponseHash, $isolatedHash),
    'isolated translation responses are bound to the exact immutable source bundle hash');
$missingResponseSegment = $isolatedResponse;
array_pop($missingResponseSegment['content'][0]['translations']);
$assertResponseRejected(fn() => cms_multilingual_translation_response_to_bundle($isolatedRequest, $missingResponseSegment, $isolatedHash),
    'isolated translation responses cannot omit a requested body or metadata ID');
$duplicateResponseSegment = $isolatedResponse;
$duplicateResponseSegment['content'][0]['translations'][] = $duplicateResponseSegment['content'][0]['translations'][0];
$assertResponseRejected(fn() => cms_multilingual_translation_response_to_bundle($isolatedRequest, $duplicateResponseSegment, $isolatedHash),
    'isolated translation responses reject duplicate IDs');
$unknownResponseSegment = $isolatedResponse;
$unknownResponseSegment['content'][0]['translations'][0]['id'] = 's_forged';
$assertResponseRejected(fn() => cms_multilingual_translation_response_to_bundle($isolatedRequest, $unknownResponseSegment, $isolatedHash),
    'isolated translation responses reject IDs not present in the immutable request');


// Exercise the real redirect writer: successive slug changes must flatten old URLs to one hop.
$redirectTestRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-multilingual-redirect-' . bin2hex(random_bytes(6));
if (!mkdir($redirectTestRoot, 0700, true)) {
    throw new RuntimeException('Could not create multilingual redirect test directory.');
}
try {
    cms_multilingual_record_slug_redirect($redirectTestRoot, 'en', 'page', 'alpha', 'beta', 302);
    cms_multilingual_record_slug_redirect($redirectTestRoot, 'en', 'page', 'beta', 'gamma', 301);
    $redirectMapPath = $redirectTestRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . '_redirects.html';
    $redirectMap = json_decode((string) file_get_contents($redirectMapPath), true, 32, JSON_THROW_ON_ERROR);
    if (($redirectMap['page:alpha']['status'] ?? null) !== 302
        || ($redirectMap['page:alpha']['slug'] ?? null) !== 'gamma'
        || ($redirectMap['page:beta']['status'] ?? null) !== 301
        || ($redirectMap['page:beta']['slug'] ?? null) !== 'gamma') {
        throw new RuntimeException('Historical translated slugs must redirect directly to the latest slug and preserve their status.');
    }
    cms_multilingual_record_slug_redirect($redirectTestRoot, 'en', 'article', 'alpha', 'delta', 301);
    $redirectMap = json_decode((string) file_get_contents($redirectMapPath), true, 32, JSON_THROW_ON_ERROR);
    if (($redirectMap['page:alpha']['slug'] ?? null) !== 'gamma'
        || ($redirectMap['article:alpha']['slug'] ?? null) !== 'delta') {
        throw new RuntimeException('Page and article redirect namespaces must remain isolated.');
    }
    cms_multilingual_record_slug_redirect($redirectTestRoot, 'en', 'page', 'gamma', null, 410);
    $redirectMap = json_decode((string) file_get_contents($redirectMapPath), true, 32, JSON_THROW_ON_ERROR);
    if (($redirectMap['page:alpha']['status'] ?? null) !== 302
        || ($redirectMap['page:alpha']['slug'] ?? null) !== 'gamma'
        || ($redirectMap['page:beta']['status'] ?? null) !== 301
        || ($redirectMap['page:beta']['slug'] ?? null) !== 'gamma'
        || ($redirectMap['page:gamma']['status'] ?? null) !== 410) {
        throw new RuntimeException('Deleting a translated entry must preserve historical aliases while their current destination returns terminal 410.');
    }
} finally {
    $redirectMapPath = $redirectTestRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en' . DIRECTORY_SEPARATOR . '_redirects.html';
    if (is_file($redirectMapPath)) @unlink($redirectMapPath);
    $localeDir = dirname($redirectMapPath);
    if (is_dir($localeDir)) @rmdir($localeDir);
    $publishedDir = dirname($localeDir);
    if (is_dir($publishedDir)) @rmdir($publishedDir);
    if (is_dir($redirectTestRoot)) @rmdir($redirectTestRoot);
}

// Historical prefix ownership is immutable: a locale may retain its own alias, but never overwrite another locale's.
if (!cms_multilingual_prefix_history_owner_is_compatible(false, 'en')
    || !cms_multilingual_prefix_history_owner_is_compatible('en', 'en')
    || cms_multilingual_prefix_history_owner_is_compatible('ar', 'en')) {
    throw new RuntimeException('Historical prefix ownership must reject reassignment to a different locale.');
}

// Locale lifecycle contract: disabled/deleted prefixes are terminal, while a restored
// locale may reclaim only its own historical prefix through a direct redirect.
$activeLocalePrefixes = ['english' => 'en', 'ar' => 'ar'];
$deletedPrefixRows = [
    ['prefix' => 'en'],
    ['prefix' => 'english'],
    ['prefix' => 'admin'],
    ['prefix' => '../en'],
    ['prefix' => 'ar'],
];
$deletedUnavailable = cms_multilingual_unavailable_prefix_payload(['ar' => 'ar'], $deletedPrefixRows);
if ($deletedUnavailable !== ['en' => true, 'english' => true]) {
    throw new RuntimeException('Deleted locale prefixes must become terminal unavailable routes without exposing reserved, malformed or active prefixes.');
}
$disabledUnavailable = cms_multilingual_unavailable_prefix_payload(
    $activeLocalePrefixes,
    [['prefix' => 'en'], ['prefix' => 'old-en'], ['prefix' => 'english'], ['prefix' => 'ar']]
);
if ($disabledUnavailable !== ['en' => true, 'old-en' => true]) {
    throw new RuntimeException('Disabling a locale must hide its current and historical prefixes while preserving other active locale routes.');
}
$restoredRedirects = cms_multilingual_prefix_redirect_payload(
    $activeLocalePrefixes,
    [
        ['old_prefix' => 'en', 'current_prefix' => 'english', 'locale' => 'en'],
        ['old_prefix' => 'old-en', 'current_prefix' => 'english', 'locale' => 'en'],
        ['old_prefix' => 'ar', 'current_prefix' => 'english', 'locale' => 'en'],
        ['old_prefix' => 'admin', 'current_prefix' => 'english', 'locale' => 'en'],
        ['old_prefix' => 'old-en', 'current_prefix' => 'ar', 'locale' => 'en'],
    ]
);
if ($restoredRedirects !== ['en' => 'english', 'old-en' => 'english']) {
    throw new RuntimeException('Re-enabling a deleted locale must restore direct redirects from its own historical prefixes only.');
}
$reclaimedPrefixUnavailable = cms_multilingual_unavailable_prefix_payload(
    ['en' => 'en', 'english' => 'en'],
    [['prefix' => 'en'], ['prefix' => 'old-en'], ['prefix' => 'english']]
);
if ($reclaimedPrefixUnavailable !== ['old-en' => true]) {
    throw new RuntimeException('A prefix reclaimed by its original active locale must not remain a 410 route.');
}
$collisionRedirects = cms_multilingual_prefix_redirect_payload(
    ['en' => 'en', 'english' => 'en'],
    [['old_prefix' => 'en', 'current_prefix' => 'english', 'locale' => 'en']]
);
if ($collisionRedirects !== []) {
    throw new RuntimeException('A historical prefix that is currently active must never override a live locale route.');
}

$metadataHash = cms_multilingual_source_metadata_hash($metadataSource);
if (preg_match('/\\A[a-f0-9]{64}\\z/D', $metadataHash) !== 1) {
    throw new RuntimeException('Source metadata fingerprint must be a SHA-256 digest.');
}
foreach (array_keys($metadataSource) as $metadataField) {
    $changedMetadata = $metadataSource;
    $changedMetadata[$metadataField] .= '-changed';
    if (hash_equals($metadataHash, cms_multilingual_source_metadata_hash($changedMetadata))) {
        throw new RuntimeException('Changing ' . $metadataField . ' must invalidate translated content and SEO.');
    }
}
$emptyMetadata = $metadataSource;
$emptyMetadata['seo_keyword'] = null;
$emptyMetadataHash = cms_multilingual_source_metadata_hash($emptyMetadata);
$emptyMetadata['seo_keyword'] = '';
if (!hash_equals($emptyMetadataHash, cms_multilingual_source_metadata_hash($emptyMetadata))) {
    throw new RuntimeException('Null and empty source metadata must have the same normalized fingerprint.');
}

// Approved memory is not reusable merely because its source hash is current:
 // the target text must still satisfy the current locale script policy.
$memoryProbeDocument = ['title' => 'Packaging film'];
$memoryProbeSegments = cms_multilingual_collect_segments($memoryProbeDocument);
$memoryProbe = $memoryProbeSegments[0];
$invalidEnglishMemory = [[
    'segment_id' => $memoryProbe['id'],
    'path' => $memoryProbe['path'],
    'source_hash' => hash('sha256', $memoryProbe['source']),
    'source_text' => $memoryProbe['source'],
    'translation' => 'فيلم التغليف',
    'status' => 'approved',
]];
if (cms_multilingual_segment_delta($memoryProbeSegments, $invalidEnglishMemory, 'en') !== $memoryProbeSegments) {
    throw new RuntimeException('Arabic-script legacy memory must be re-requested for English instead of suppressing the translation delta.');
}
$memoryOverlay = cms_multilingual_apply_segment_memory($memoryProbeDocument, $memoryProbeSegments, $invalidEnglishMemory, 'en');
if ($memoryOverlay !== $memoryProbeDocument) {
    throw new RuntimeException('Arabic-script legacy memory must never be overlaid into an English target document.');
}
$invalidArabicMemory = $invalidEnglishMemory;
$invalidArabicMemory[0]['translation'] = 'پلاستیک التغليف';
if (cms_multilingual_segment_delta($memoryProbeSegments, $invalidArabicMemory, 'ar') !== $memoryProbeSegments
    || cms_multilingual_apply_segment_memory($memoryProbeDocument, $memoryProbeSegments, $invalidArabicMemory, 'ar') !== $memoryProbeDocument) {
    throw new RuntimeException('Persian-specific letters in legacy Arabic memory must be re-requested and excluded from publication.');
}

$segments = cms_multilingual_collect_segments($source);
if (count($segments) !== 6) {
    throw new RuntimeException('Expected six user-facing translation segments.');
}
$ids = array_column($segments, 'id');
if (count(array_unique($ids)) !== count($ids)) {
    throw new RuntimeException('Translation segment identifiers must be unique.');
}
foreach ($segments as $segment) {
    if (!str_starts_with($segment['path'], '/')) {
        throw new RuntimeException('Every translation segment must have a JSON Pointer path.');
    }
}

$translated = $source;
cms_multilingual_pointer_set($translated, '/sections/0/heading', 'Translated heading');
cms_multilingual_pointer_set($translated, '/sections/1/image_alt', 'Translated image description');
cms_multilingual_pointer_set($translated, '/actions/0/title', 'Link label');
if ($translated['actions'][0]['title'] !== 'Link label'
    || $translated['actions'][0]['url'] !== '/مسیر/ثابت/'
    || $translated['sections'][0]['heading'] !== 'Translated heading'
    || $translated['sections'][1]['image_alt'] !== 'Translated image description'
    || $translated['sections'][0]['palette'] !== 'dark'
    || $translated['sections'][1]['image_url'] !== '/media/example.webp') {
    throw new RuntimeException('Translation replacement changed structure or non-text fields.');
}

$rejected = false;
try {
    cms_multilingual_pointer_set($translated, '/sections/0/palette', 'light');
} catch (InvalidArgumentException) {
    $rejected = true;
}
if (!$rejected) {
    throw new RuntimeException('Non-translatable structural fields must not be replaceable.');
}

$keys = array_column($segments, 'path');
if (in_array('/sections/0/palette', $keys, true)
    || in_array('/sections/1/image_url', $keys, true)
    || in_array('/actions/0/url', $keys, true)) {
    throw new RuntimeException('Presentation and media URL fields must not be exported for translation.');
}

$tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-multilingual-test-' . bin2hex(random_bytes(6));
if (!mkdir($tempRoot, 0700)) {
    throw new RuntimeException('Could not create temporary multilingual test root.');
}
$file = '';
try {
    $directory = cms_multilingual_ensure_directory($tempRoot, ['translations', 'en', 'article']);
    $backupSource = $tempRoot . DIRECTORY_SEPARATOR . 'previous-output.html';
    $backupTarget = $tempRoot . DIRECTORY_SEPARATOR . 'previous-output.backup';
    file_put_contents($backupSource, '<article>previous</article>');
    cms_multilingual_copy_publish_backup($backupSource, $backupTarget);
    if (file_get_contents($backupTarget) !== '<article>previous</article>'
        || hash_file('sha256', $backupSource) !== hash_file('sha256', $backupTarget)) {
        throw new RuntimeException('Publication backup must be fully copied and hash-identical before swap.');
    }
    unlink($backupTarget);
    $backupLink = $tempRoot . DIRECTORY_SEPARATOR . 'backup-source-link';
    if (@symlink($backupSource, $backupLink)) {
        $backupSymlinkRejected = false;
        try {
            cms_multilingual_copy_publish_backup($backupLink, $backupTarget);
        } catch (RuntimeException) {
            $backupSymlinkRejected = true;
        }
        if (!$backupSymlinkRejected || file_get_contents($backupSource) !== '<article>previous</article>') {
            throw new RuntimeException('Publication backup must reject symlink sources.');
        }
        unlink($backupLink);
    }
    unlink($backupSource);
    @unlink($backupTarget);
    $journalPath = $tempRoot . DIRECTORY_SEPARATOR . 'publish-journal.json';
    $journalSample = [
        'version' => 1,
        'source_id' => 'article-001',
        'locale' => 'en',
        'entry_id' => 7,
        'output_relative' => 'published/en/article/example/index.html',
        'stage_name' => 'index-stage-0123456789abcdef.html',
        'backup_name' => 'index.html.backup.0123456789abcdef',
        'had_old' => true,
        'old_hash' => hash('sha256', 'old'),
        'new_hash' => hash('sha256', 'new'),
    ];
    cms_multilingual_write_publish_journal($journalPath, $journalSample);
    $journalRead = json_decode((string) file_get_contents($journalPath), true);
    if ($journalRead !== $journalSample) {
        throw new RuntimeException('Publication journal must round-trip without changing its recovery identity.');
    }
    unlink($journalPath);
    $oversizedJournalPath = $tempRoot . DIRECTORY_SEPARATOR . 'oversized-publish-journal.json';
    $oversizedJournalRejected = false;
    try {
        cms_multilingual_write_publish_journal($oversizedJournalPath, ['padding' => str_repeat('x', 17000)]);
    } catch (LengthException) {
        $oversizedJournalRejected = true;
    }
    if (!$oversizedJournalRejected || file_exists($oversizedJournalPath)) {
        throw new RuntimeException('Oversized publication journals must be rejected before creating a file.');
    }
    $file = cms_multilingual_write_html($directory, 'sample-123456789abc.html', '<article>Translated body</article>');
    $sitemap = cms_multilingual_write_html($directory, 'sitemap.xml', '<?xml version="1.0"?><urlset/>');
    $localeMap = cms_multilingual_write_html($directory, 'locale-map.html', '{"de":"de-DE"}');
    if (!is_file($file) || file_get_contents($file) !== '<article>Translated body</article>'
        || !is_file($sitemap) || file_get_contents($sitemap) !== '<?xml version="1.0"?><urlset/>'
        || !is_file($localeMap) || json_decode((string) file_get_contents($localeMap), true) !== ['de' => 'de-DE']
        || !cms_multilingual_path_within(realpath($file) ?: '', realpath($tempRoot) ?: '')) {
        throw new RuntimeException('Private HTML fragment storage failed.');
    }
    cms_multilingual_write_html($directory, 'sample-123456789abc.html', '<article>Replacement body</article>');
    if (file_get_contents($file) !== '<article>Replacement body</article>') {
        throw new RuntimeException('Atomic HTML replacement did not replace the previous content.');
    }
    if (cms_multilingual_path_within($tempRoot . '-sibling', $tempRoot)) {
        throw new RuntimeException('Path containment accepted a sibling directory.');
    }
    $purgeDirectory = cms_multilingual_ensure_directory($tempRoot, ['published', 'fa-IR', 'article', 'removed']);
    $purgeFile = cms_multilingual_write_html($purgeDirectory, 'index.html', '<article>Removed</article>');
    $purgeRoot = realpath($tempRoot);
    if (!is_string($purgeRoot)) throw new RuntimeException('Could not resolve temporary purge root.');
    $purgeRelative = 'published/fa-IR/article/removed/index.html';
    $purgePattern = '/\\Apublished\\/fa-IR\\/article\\/[a-z0-9-]+\\/index\\.html\\z/D';
    cms_multilingual_purge_generated_file($purgeRoot, $purgeRelative, $purgePattern);
    cms_multilingual_purge_generated_file($purgeRoot, $purgeRelative, $purgePattern);
    if (file_exists($purgeFile)) {
        throw new RuntimeException('Generated-file cleanup did not remove the file idempotently.');
    }
    $traversalRejected = false;
    try {
        cms_multilingual_purge_generated_file($purgeRoot, '../outside.html', $purgePattern);
    } catch (RuntimeException) {
        $traversalRejected = true;
    }
    if (!$traversalRejected) {
        throw new RuntimeException('Generated-file cleanup accepted a path traversal attempt.');
    }
    $outsideFile = $tempRoot . '-outside.html';
    $symlinkPath = $purgeDirectory . DIRECTORY_SEPARATOR . 'linked.html';
    file_put_contents($outsideFile, 'keep');
    if (@symlink($outsideFile, $symlinkPath)) {
        $symlinkRejected = false;
        try {
            cms_multilingual_purge_generated_file(
                $purgeRoot,
                'published/fa-IR/article/removed/linked.html',
                '/\\Apublished\\/fa-IR\\/article\\/[a-z0-9-]+\\/[a-z0-9-]+\\.html\\z/D'
            );
        } catch (RuntimeException) {
            $symlinkRejected = true;
        }
        if (!$symlinkRejected || file_get_contents($outsideFile) !== 'keep') {
            throw new RuntimeException('Generated-file cleanup followed or removed a symlink target.');
        }
        unlink($symlinkPath);
    }
    @unlink($outsideFile);
    cms_multilingual_record_slug_redirect($tempRoot, 'en', 'article', 'resurrected', null, 410);
    cms_multilingual_clear_slug_redirect($tempRoot, 'en', 'article', 'resurrected');
    cms_multilingual_record_slug_redirect($tempRoot, 'en', 'article', 'old-slug', 'new-slug', 301);
    cms_multilingual_record_slug_redirect($tempRoot, 'ar', 'page', 'صفحه-قدیمی', 'صفحه-جدید', 301);
    cms_multilingual_record_slug_redirect($tempRoot, 'ar', 'page', 'صفحة-قديمة', 'صفحة-جديدة', 302);
    $arabicRedirectFile = $tempRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'ar'
        . DIRECTORY_SEPARATOR . '_redirects.html';
    $arabicRedirects = json_decode((string) file_get_contents($arabicRedirectFile), true);
    if (($arabicRedirects['page:صفحه-قدیمی']['status'] ?? null) !== 301
        || ($arabicRedirects['page:صفحه-قدیمی']['slug'] ?? null) !== 'صفحه-جدید') {
        throw new RuntimeException('Unicode translated page slugs must retain their permanent redirect.');
    }
    if (($arabicRedirects['page:صفحة-قديمة']['status'] ?? null) !== 302
        || ($arabicRedirects['page:صفحة-قديمة']['slug'] ?? null) !== 'صفحة-جديدة') {
        throw new RuntimeException('Arabic translated page slugs must retain their temporary redirect.');
    }
    cms_multilingual_record_slug_redirect($tempRoot, 'en', 'article', 'new-slug', null, 410);
    cms_multilingual_clear_slug_redirect($tempRoot, 'en', 'article', 'new-slug');
    cms_multilingual_record_slug_redirect($tempRoot, 'en', 'article', 'still-unpublished', null, 410);
    $redirectFile = $tempRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en'
        . DIRECTORY_SEPARATOR . '_redirects.html';
    $redirects = json_decode((string) file_get_contents($redirectFile), true);
    if (($redirects['article:old-slug']['status'] ?? null) !== 301
        || ($redirects['article:old-slug']['slug'] ?? null) !== 'new-slug'
        || isset($redirects['article:new-slug'])
        || ($redirects['article:still-unpublished']['status'] ?? null) !== 410) {
        throw new RuntimeException('Republished slugs must clear stale 410 redirects without losing 301 history.');
    }
} finally {
    foreach (['previous-output.html', 'previous-output.backup', 'publish-journal.json'] as $temporaryName) {
        $temporaryPath = $tempRoot . DIRECTORY_SEPARATOR . $temporaryName;
        if (is_file($temporaryPath) && !is_link($temporaryPath)) @unlink($temporaryPath);
    }
    $file = $tempRoot . DIRECTORY_SEPARATOR . 'translations' . DIRECTORY_SEPARATOR . 'en'
        . DIRECTORY_SEPARATOR . 'article' . DIRECTORY_SEPARATOR . 'sample-123456789abc.html';
    if (is_file($file) && !is_link($file)) unlink($file);
    $sitemap = $tempRoot . DIRECTORY_SEPARATOR . 'translations' . DIRECTORY_SEPARATOR . 'en'
        . DIRECTORY_SEPARATOR . 'article' . DIRECTORY_SEPARATOR . 'sitemap.xml';
    if (is_file($sitemap) && !is_link($sitemap)) unlink($sitemap);
    $localeMap = $tempRoot . DIRECTORY_SEPARATOR . 'translations' . DIRECTORY_SEPARATOR . 'en'
        . DIRECTORY_SEPARATOR . 'article' . DIRECTORY_SEPARATOR . 'locale-map.html';
    if (is_file($localeMap) && !is_link($localeMap)) unlink($localeMap);
    $redirectFile = $tempRoot . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . 'en'
        . DIRECTORY_SEPARATOR . '_redirects.html';
    if (is_file($redirectFile) && !is_link($redirectFile)) unlink($redirectFile);
    $removeTemporaryTree = static function (string $directory) use (&$removeTemporaryTree): void {
        if (is_link($directory) || !is_dir($directory)) {
            if (is_file($directory) || is_link($directory)) @unlink($directory);
            return;
        }
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            $path = $entry->getPathname();
            if ($entry->isLink() || !$entry->isDir()) {
                @unlink($path);
            } else {
                $removeTemporaryTree($path);
            }
        }
        @rmdir($directory);
    };
    $removeTemporaryTree($tempRoot);
}

$serviceSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/translation_service.php');
$settingsSource = file_get_contents(dirname(__DIR__) . '/admin/settings.php');
if (is_string($serviceSource)) $serviceSource = str_replace("\r\n", "\n", $serviceSource);
$sharedChromeGateStart = strpos($serviceSource, 'function cms_multilingual_shared_chrome_uses_builder(PDO $pdo): bool');
$sharedChromeGateEnd = strpos($serviceSource, 'function cms_multilingual_build_document(', $sharedChromeGateStart === false ? 0 : $sharedChromeGateStart);
$sharedChromeGateCode = $sharedChromeGateStart !== false && $sharedChromeGateEnd !== false
    ? substr($serviceSource, $sharedChromeGateStart, $sharedChromeGateEnd - $sharedChromeGateStart)
    : '';
if (!str_contains($sharedChromeGateCode, "['footer_html']")
    || !str_contains($sharedChromeGateCode, "['primary_menu_slug', 'footer_menu_slug']")
    || !str_contains($sharedChromeGateCode, "['custom_html']")
    || !str_contains($sharedChromeGateCode, 'cms_content_render_html_has_builder_marker($candidate)')
    || !str_contains($sharedChromeGateCode, 'preg_match(')
    || !str_contains($sharedChromeGateCode, 'data-cms-builder')
    || str_contains($sharedChromeGateCode, 'new DOMDocument(')
    || str_contains($sharedChromeGateCode, "str_contains(\$candidate, 'data-cms-builder')")
    || !function_exists('cms_content_render_html_has_builder_marker')) {
    throw new RuntimeException('Translated shared chrome asset detection must inspect the selected menu HTML and footer HTML builder marker.');
}
if (strpos($serviceSource, 'function cms_multilingual_build_shared_chrome(')
    > strpos($serviceSource, 'function cms_multilingual_shared_chrome_uses_builder(')) {
    throw new RuntimeException('Shared chrome rendering must be defined before its builder asset-detection helper.');
}
$menuBuilderSource = file_get_contents(dirname(__DIR__) . '/admin/assets/menus.js');
$footerBuilderSource = file_get_contents(dirname(__DIR__) . '/admin/assets/builder.js');
if (!str_contains($menuBuilderSource, 'data-cms-builder="1"')
    || !str_contains($footerBuilderSource, 'data-cms-builder="1"')) {
    throw new RuntimeException('Menu and footer builder serializers must emit the shared chrome marker consumed by multilingual asset detection.');
}
$translatedAssetCode = $serviceSource;
if (!str_contains($translatedAssetCode, '$loadPageAssets = $contentType ===')
    || !str_contains($translatedAssetCode, '|| $sharedChromeUsesBuilder;')
    || !str_contains($translatedAssetCode, '$loadContentRendererCss = $loadPageAssets || str_contains($bodyHtml,')
    || !str_contains($translatedAssetCode, 'if ($loadPageAssets) $assetLinks .=')
    || !str_contains($translatedAssetCode, 'assets/page.css?v=page-sections-2')
    || !str_contains($translatedAssetCode, 'if ($loadPageAssets) $assetScripts .=')
    || !str_contains($translatedAssetCode, 'assets/page.js?v=page-interactions-1')
    || !str_contains($translatedAssetCode, 'assets/site.js')
    || !str_contains($translatedAssetCode, '$sharedChromeUsesBuilder && !str_contains($bodyHtml,')
    || !str_contains($translatedAssetCode, 'if ($loadContentRendererCss) $assetLinks .=')
    || !str_contains($translatedAssetCode, 'assets/content-renderer.css')) {
    throw new RuntimeException('Translated output must load builder navigation interactions and scope page/renderer assets correctly.');
}
if (strpos($translatedAssetCode, '$loadPageAssets =') > strpos($translatedAssetCode, '$assetLinks =')) {
    throw new RuntimeException('Translated output asset gates must be computed before emitting stylesheet and script links.');
}
$sharedSourcesOffset = strpos($serviceSource, 'function cms_multilingual_shared_sources(PDO $pdo): array');
$sharedSourcesEnd = strpos($serviceSource, 'function cms_multilingual_export_shared(', $sharedSourcesOffset === false ? 0 : $sharedSourcesOffset);
$sharedSourcesCode = $sharedSourcesOffset !== false && $sharedSourcesEnd !== false
    ? substr($serviceSource, $sharedSourcesOffset, $sharedSourcesEnd - $sharedSourcesOffset)
    : '';
if (!str_contains($sharedSourcesCode, "'primary_menu_slug', 'footer_menu_slug'")
    || !str_contains($sharedSourcesCode, 'WHERE m.slug IN (:primary_slug, :footer_slug)')
    || !str_contains($sharedSourcesCode, "'footer_slug' =>")
    || !str_contains($sharedSourcesCode, 'cms_content_render_sanitize_html($row[\'custom_html\'], true)')
    || !str_contains($sharedSourcesCode, 'if ($customMenuHtml !== \'\') {')
    || !str_contains($sharedSourcesCode, 'cms_multilingual_menu_html_key_prefix($menuSlug)')
    || !str_contains($sharedSourcesCode, 'continue;')
    || !str_contains($sharedSourcesCode, "'nav:menu_toggle' => 'فهرست سایت'")
    || str_contains($sharedSourcesCode, 'if ($key === \'nav:menu_toggle\' && $menuRows === [])')) {
    throw new RuntimeException('Shared translation export must follow sanitized custom-HTML fallback and always include the menu toggle label for custom menus without generated items.');
}
if (!str_contains($serviceSource, 'cms_content_render_sanitize_html($customMenuRawHtml, true)')
    || !str_contains($serviceSource, 'cms_content_render_sanitize_html($settings[\'footer_html\'], true)')
    || !str_contains($serviceSource, 'cms_content_render_sanitize_html($footerMenu[\'custom_html\'], true)')) {
    throw new RuntimeException('Translated header and footer preserve the same trusted builder wrapper as public output.');
}

$sharedFooterStart = strpos($serviceSource, 'function cms_multilingual_build_shared_chrome(');
$sharedFooterEnd = strpos($serviceSource, 'function cms_multilingual_shared_chrome_uses_builder(', $sharedFooterStart === false ? 0 : $sharedFooterStart);
$sharedFooterCode = $sharedFooterStart !== false && $sharedFooterEnd !== false
    ? substr($serviceSource, $sharedFooterStart, $sharedFooterEnd - $sharedFooterStart)
    : '';
if (!str_contains($sharedFooterCode, "cms_multilingual_custom_html_has_root_tag(\$customFooterHtml, 'footer')")
    || !str_contains($sharedFooterCode, '$customFooterOwnsSemanticRoot ? $customFooterHtml : \'<footer class="public-footer">\'')
    || !str_contains($sharedFooterCode, 'if (!$customFooterOwnsSemanticRoot)')) {
    throw new RuntimeException('A custom semantic footer must be emitted directly without an extra wrapper.');
}

$staticSource = file_get_contents(dirname(__DIR__) . '/static.php');
if (!is_string($staticSource)
    || !str_contains($staticSource, "strripos(\$sharedHeader, '</header>')")
    || !str_contains($staticSource, '$legacyHeaderClose !== false')
    || !str_contains($staticSource, "substr_replace(\$sharedHeader, \$languageSwitcher, \$legacyHeaderClose, 0)")) {
    throw new RuntimeException('Legacy published headers without a language-switcher slot must receive the per-page switcher before their closing header tag.');
}

$goneResponseHeaders = preg_match_all("/http_response_code\\(410\\);\\s*header\\('X-Robots-Tag: noindex, nofollow', true\\);/", $staticSource);
if ($goneResponseHeaders !== 4) {
    throw new RuntimeException('Every retired locale or content URL must return 410 with an explicit noindex response header.');
}

if (!str_contains($staticSource, "'blog_is_homepage'")
    || !str_contains($staticSource, "['blog_is_homepage']")
    || !str_contains($staticSource, "\$sameAsSiteHomepage = (\$homeMap['blog_is_homepage'] ?? false) === true;")) {
    throw new RuntimeException('A page selected as both home and blog must redirect the archive alias to the locale root.');
}

if (!str_contains($staticSource, "rawurlencode(\$landingSlug) . '/'")
    || str_contains($staticSource, "'page/' . rawurlencode(\$landingSlug)")
    || !str_contains($staticSource, '$appendRequestQuery($target)')) {
    throw new RuntimeException('Selected blog landing aliases must redirect directly to the locale-specific canonical page URL and preserve query parameters.');
}

if (!str_contains($staticSource, "'blog_locales'")
    || !str_contains($staticSource, "['locales'][\$locale]")
    || !str_contains($staticSource, "} elseif (\$type === 'archive' && \$archivePage === 1 && \$categorySlug === '')")
    || !str_contains($staticSource, "\$homeMapExists = is_file(\$homeMapFile);")
    || !str_contains($staticSource, '$resolvedSelectedHomepage = true;')
    || str_contains($staticSource, 'cms_db(')
    || !str_contains($staticSource, "? '/' . \$localePrefix . '/' . rawurlencode(\$slug)")
    || !str_contains($staticSource, '$canonicalRootPath')
    || !str_contains($staticSource, 'existingCanonicalPath')) {
    throw new RuntimeException('Locale roots must resolve the verified selected homepage translation and keep canonical page paths consistent.');
}
if (!str_contains($serviceSource, '$homeRootUrls = [];')
    || !str_contains($serviceSource, '$homeAlternateUrls = [];')
    || !str_contains($serviceSource, '$homepagePublicId')
    || !str_contains($serviceSource, "(\$type === 'page' && is_string(\$homepagePublicId)")) {
    throw new RuntimeException('Generated multilingual sitemap must list locale roots separately and only connect verified selected-homepage translations.');
}

if (!str_contains($serviceSource, '$isSelectedHomepage = false;')
    || !str_contains($serviceSource, 'A locale-root archive is not an equivalent homepage when a specific page is selected.')
    || !str_contains($serviceSource, 's.homepage_page_id')
    || !str_contains($serviceSource, 'equivalence_verified = 1')
    || !str_contains($serviceSource, "if (\$isSelectedHomepage) \$canonicalPath = \$urlPrefix !== '' ? \$urlPrefix . '/' : '';")
    || !str_contains($serviceSource, '? rtrim(cms_multilingual_site_origin(), \'/\') . rtrim($basePath, \'/\') . \'/\'')
    || !str_contains($serviceSource, '(string) $alternate[\'url_prefix\'] . \'/\'')) {
    throw new RuntimeException('Selected homepage translation documents must use locale-root canonical and reciprocal alternate links.');
}

if (!str_contains($staticSource, '$nestedFooterPattern')
    || !str_contains($staticSource, 'preg_match($nestedFooterPattern, $html) === 1')
    || !str_contains($staticSource, 'Collapse any legacy footer wrapper')) {
    throw new RuntimeException('Static delivery must normalize legacy nested footer wrappers.');
}

$rewriteSource = file_get_contents(dirname(__DIR__) . '/.htaccess');
$unicodeCategoryRewriteRules = [
    'RewriteRule ^blog/category/([^/]+)/page/',
    'RewriteRule ^blog/category/([^/]+)/',
    '/articles/category/([^/]+)/page/',
    '/articles/category/([^/]+)/',
];
if (!str_contains($staticSource, "preg_match('/\\\\A[\\\\p{L}\\\\p{N}]+(?:-[\\\\p{L}\\\\p{N}]+)*\\\\z/uD', \$categorySlug)")
    || count(array_filter($unicodeCategoryRewriteRules, static fn (string $rule): bool => str_contains($rewriteSource, $rule))) !== 4
    || substr_count($rewriteSource, 'category_slug=$') < 6
    || substr_count($rewriteSource, '[B,QSA,END]') < 6) {
    throw new RuntimeException('Persian, English and Arabic category archive routes must accept Unicode slugs and safely pass them through mod_rewrite.');
}
$repositorySource = file_get_contents(dirname(__DIR__) . '/app/content_repository.php');
$settingsRepoSource = file_get_contents(dirname(__DIR__) . '/app/settings_repository.php');
$moduleSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/module.php');
$moduleManifestSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/module.json');
$orderSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/tests/fixtures/legacy-order-chatgpt.php');
$legacyWorkerSource = file_get_contents(dirname(__DIR__) . '/bin/multilingual.php');
$canonicalWorkerSource = file_get_contents(dirname(__DIR__) . '/bin/multilingual-worker.php');
$publishWrapperOffset = is_string($serviceSource) ? strpos($serviceSource, 'function cms_multilingual_publish_entry(') : false;
$publishFunctionOffset = is_string($serviceSource) ? strpos($serviceSource, 'function cms_multilingual_publish_entry_unlocked(') : false;
$publishFunctionSource = $publishFunctionOffset !== false ? substr($serviceSource, $publishFunctionOffset) : '';
$redirectCleanupOffset = strpos($publishFunctionSource, 'cms_multilingual_clear_slug_redirect($publicRoot');
$publishCommitOffset = strpos($publishFunctionSource, '$pdo->commit();');
$journalSetupOffset = is_string($serviceSource) ? strpos($serviceSource, 'cms_multilingual_write_publish_journal($journalPath, $journal);') : false;
$backupHashOffset = is_string($serviceSource) && $publishFunctionOffset !== false
    ? strpos($serviceSource, '$backupHash = hash_file', $publishFunctionOffset)
    : false;
$journalLockOffset = is_string($serviceSource) ? strpos($serviceSource, 'flock($lock, LOCK_EX)') : false;
if ($publishWrapperOffset === false || $publishFunctionOffset === false
    || substr_count($serviceSource, 'function cms_multilingual_publish_entry(') !== 1
    || !str_contains($serviceSource, "\$stageName = 'index-stage-' . bin2hex(random_bytes(8)) . '.html';")
    || !str_contains($serviceSource, '$backupPath = $journalDirectory . DIRECTORY_SEPARATOR . $backupName;')
    || $journalSetupOffset === false || $backupHashOffset === false
    || $journalLockOffset === false || $journalLockOffset > $publishFunctionOffset
    || $backupHashOffset < $publishFunctionOffset || $journalSetupOffset < $publishFunctionOffset
    || !str_contains($serviceSource, 'function cms_multilingual_recover_all_publish_journals(PDO $pdo)')
    || !str_contains($serviceSource, 'cms_multilingual_recover_all_publish_journals($pdo)')
    || !str_contains($serviceSource, 'function cms_multilingual_write_publish_journal(')
    || !str_contains($serviceSource, 'strlen($json) > 16384')
    || !str_contains($serviceSource, '$journalSize = filesize($journalPath);')
    || !str_contains($serviceSource, 'function cms_multilingual_copy_publish_backup(')
    || !str_contains($serviceSource, 'source_content_id, locale, content_type, status, slug, pending_slug, html_path, html_hash FROM mod_multilingual_entries')
    || !str_contains($serviceSource, "\$parts[1] !== \$locale")
    || !str_contains($serviceSource, "\$parts[2] !== (string) \$row['content_type']")
    || !str_contains($serviceSource, "\$parts[3] !== \$expectedSlug")
    || !str_contains($serviceSource, 'slug, pending_slug, html_path, html_hash FROM mod_multilingual_entries')
    || !str_contains($serviceSource, "cms_multilingual_write_html(\$outputDirectory, 'index.html', \$stageHtml)")) {
    throw new RuntimeException('Publication recovery must be locked, journaled and Windows-safe.');
}
$processQueueWrapperOffset = strpos($serviceSource, 'function cms_multilingual_process_queue(PDO $pdo, int $limit = 10): array');
$processQueueUnlockedOffset = strpos($serviceSource, 'function cms_multilingual_process_queue_unlocked(PDO $pdo, int $limit = 10): array');
$processQueueWrapper = $processQueueWrapperOffset !== false && $processQueueUnlockedOffset !== false
    ? substr($serviceSource, $processQueueWrapperOffset, $processQueueUnlockedOffset - $processQueueWrapperOffset)
    : '';
if (!str_contains($serviceSource, 'function cms_multilingual_with_publish_lock(callable $callback): mixed')
    || !str_contains($processQueueWrapper, 'cms_multilingual_with_publish_lock(')
    || !str_contains($processQueueWrapper, 'cms_multilingual_recover_all_publish_journals($pdo);')
    || !str_contains($processQueueWrapper, 'cms_multilingual_process_queue_unlocked($pdo, $limit)')
    || strpos($processQueueWrapper, 'cms_multilingual_recover_all_publish_journals($pdo);')
        > strpos($processQueueWrapper, 'cms_multilingual_process_queue_unlocked($pdo, $limit)')) {
    throw new RuntimeException('Every bounded multilingual build batch must recover interrupted publication journals under the same lock used by translation publishing.');
}

$sharedReadinessStart = strpos($serviceSource, 'function cms_multilingual_shared_translations_complete(PDO $pdo, string $locale): bool');
$sharedReadinessEnd = strpos($serviceSource, 'function cms_multilingual_locale_queue_status(PDO $pdo): array', $sharedReadinessStart === false ? 0 : $sharedReadinessStart);
$sharedReadinessCode = $sharedReadinessStart !== false && $sharedReadinessEnd !== false
    ? substr($serviceSource, $sharedReadinessStart, $sharedReadinessEnd - $sharedReadinessStart)
    : '';
if ($sharedReadinessStart === false || $sharedReadinessEnd === false
    || !str_contains($sharedReadinessCode, 'cms_multilingual_shared_sources($pdo)')
    || !str_contains($sharedReadinessCode, '($row[\'status\'] ?? \'\') !== \'approved\'')
    || !str_contains($sharedReadinessCode, 'hash_equals(hash(\'sha256\', $value)')
    || !str_contains($sharedReadinessCode, 'cms_multilingual_translation_is_source_copy')
    || !str_contains($sharedReadinessCode, 'cms_multilingual_translation_preserves_protected_tokens')
    || !str_contains($serviceSource, 'if (!cms_multilingual_shared_translations_complete($pdo, $locale)) continue;')
    || !str_contains($serviceSource, 'function cms_multilingual_locale_queue_status(PDO $pdo): array')
    || !str_contains($serviceSource, 'is_enabled, is_public_ready')
    || !str_contains($settingsSource, 'cms_multilingual_locale_queue_status($pdo)')
    || !str_contains($settingsSource, 'language-option-status')) {
    throw new RuntimeException('Locale publication must wait for every current approved shared translation, and the settings panel must expose live per-language queue state.');
}

$homepageMapBuilderOffset = strpos($serviceSource, 'function cms_multilingual_build_homepage_map(PDO $pdo)');
$homepageMapPayloadOffset = strpos($serviceSource, 'function cms_multilingual_homepage_map_payload(');
$staticHomeStart = strpos($staticSource, '// Resolve the selected homepage from a generated map; static page requests stay database-free.');
$staticHomeBlock = $staticHomeStart !== false ? substr($staticSource, $staticHomeStart, 1800) : '';
if ($homepageMapBuilderOffset === false || $homepageMapPayloadOffset === false
    || !str_contains($serviceSource, "'locale-home-map.html'")
    || !str_contains($serviceSource, 'function cms_multilingual_invalidate_homepage_map()')
    || !str_contains($moduleSource, "'update' => static function (array \$context): void")
    || substr_count($moduleSource, "'update' => static function") !== 1
    || !str_contains($moduleSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($moduleManifestSource, '1.18.32')
    || !str_contains($serviceSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($settingsRepoSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($staticSource, 'locale-home-map.html')
    || !str_contains($serviceSource, "'locale-pending.html'")
    || !str_contains($staticSource, "'locale-pending.html'")
    || !str_contains($staticSource, 'http_response_code(503)')
    || !str_contains($staticSource, 'Retry-After: 60')
    || !str_contains($staticHomeBlock, "\$homeMap['locales'][\$locale]")
    || str_contains($staticHomeBlock, 'cms_db($config)')
    || !str_contains($staticSource, 'برای این زبان صفحه اصلی ترجمه‌شده و تأییدشده‌ای وجود ندارد')) {
    throw new RuntimeException('Locale homepage routing must use a generated DB-free map and must not fall back to another locale.');
}

$pendingRouteCheckOffset = strpos($staticSource, 'if (isset($localePendingPrefixes[$prefix]))');
$activeRouteCheckOffset = strpos($staticSource, 'elseif (is_string($localePrefixMap[$prefix] ?? null))');
$pendingMapWriteOffset = strpos($serviceSource, "'locale-pending.html'");
$activeMapWriteOffset = strpos($serviceSource, "'locale-map.html'");
if ($pendingRouteCheckOffset === false || $activeRouteCheckOffset === false
    || $pendingRouteCheckOffset > $activeRouteCheckOffset
    || $pendingMapWriteOffset === false || $activeMapWriteOffset === false
    || $pendingMapWriteOffset > $activeMapWriteOffset) {
    throw new RuntimeException('Pending locale prefixes must take precedence over active routes and their map must be written first to prevent transient 404 responses.');
}

if (!is_string($serviceSource) || !is_string($staticSource) || !is_string($moduleSource)
    || !is_string($rewriteSource) || !is_string($repositorySource) || !is_string($orderSource)
    || !is_string($legacyWorkerSource) || !is_string($canonicalWorkerSource)
    || !str_contains($serviceSource, "'categories' => \$sourceCategories")
    || !str_contains($serviceSource, "'source_category_id' => \$sourceCategoryId")
    || !str_contains($serviceSource, 'نامک دسته مقصد قبلاً به دسته اصلی دیگری متصل شده است.')
    || !str_contains($serviceSource, 'source_category_id = :source_category_id')
    || !str_contains($moduleSource, 'mod_multilingual_categories_source_fk')
    || !str_contains($orderSource, 'cms_multilingual_with_automation_order_lock')
    || !str_contains($orderSource, 'flock($handle, LOCK_EX)')
    || !str_contains($orderSource, 'cms_multilingual_create_auto_shared_chatgpt_orders_unlocked')
    || !str_contains($orderSource, 'cms_multilingual_create_auto_chatgpt_orders_for_content_unlocked')
    || !str_contains($legacyWorkerSource, "require __DIR__ . '/multilingual-worker.php';")
    || str_contains($legacyWorkerSource, 'multilingual.translation.process_queue')
    || !str_contains($canonicalWorkerSource, 'flock($lock, LOCK_EX | LOCK_NB)')
    || !str_contains($canonicalWorkerSource, 'PHP_VERSION_ID < 80500')
    || !str_contains($moduleSource, 'ADD COLUMN source_category_id BIGINT UNSIGNED NULL')
    || !str_contains($serviceSource, "['published', 'fa-IR', 'articles']")
    || !str_contains($staticSource, "if (\$type === 'archive')")
    || !str_contains($serviceSource, 'LIMIT :row_limit OFFSET :row_offset')
    || !str_contains($serviceSource, 'INNER JOIN content_item_categories r')
    || !str_contains($serviceSource, "'category'")
    || !str_contains($serviceSource, "'page'")
    || !str_contains($serviceSource, 'cms_multilingual_archive_prune_categories')
    || !str_contains($serviceSource, 'cms_multilingual_queue_archive_rebuilds')
    || !str_contains($serviceSource, 'function cms_multilingual_queue_deleted_source(')
    || !str_contains($serviceSource, "status = 'pending',\n             attempts = 0, updated_at = CURRENT_TIMESTAMP")
    || !str_contains($serviceSource, "'SELECT public_id FROM content_items WHERE public_id = :source_id FOR UPDATE'")
    || !str_contains($serviceSource, 'Hold the source row lock through artifact generation and queue completion.')
    || !str_contains($serviceSource, 'if ($entryTransaction) $pdo->commit();')
    || !str_contains($serviceSource, 'if ($pdo->inTransaction()) $pdo->rollBack();')
    || !str_contains($serviceSource, 'function cms_multilingual_recover_publish_journal(PDO $pdo, string $sourceId, string $locale): bool')
    || !str_contains($serviceSource, 'cms_multilingual_recover_publish_journal($pdo, $journal[\'source_id\'], $journal[\'locale\'])) {')
    || !str_contains($serviceSource, 'flock($lock, LOCK_EX)')
    || !str_contains($serviceSource, "'publish.lock'")
    || !str_contains($serviceSource, "'backup_name' => \$backupName")
    || !str_contains($serviceSource, '$backupPath = $journalDirectory . DIRECTORY_SEPARATOR . $backupName;')
    || !str_contains($serviceSource, 'cms_multilingual_write_publish_journal($journalPath, $journal);')
    || !str_contains($serviceSource, "'new_hash' => hash('sha256', \$document)")
    || $redirectCleanupOffset === false || $publishCommitOffset === false || $redirectCleanupOffset < $publishCommitOffset
    || !str_contains($serviceSource, 'function cms_multilingual_purge_deleted_source(')
    || !str_contains($serviceSource, 'cms_multilingual_purge_generated_file(')
    || !str_contains($serviceSource, 'Serialize translation import with source deletion/publication changes.')
    || !str_contains($serviceSource, 'SELECT source_hash, status, title, slug, excerpt, seo_title, seo_description, seo_keyword FROM content_items WHERE public_id = :id FOR UPDATE')
    || (!str_contains($repositorySource, 'SELECT content_type, status, source_hash')
        || !str_contains($repositorySource, 'cms_multilingual_queue_deleted_source($pdo, $publicId);')
        || strpos($repositorySource, 'SELECT content_type, status, source_hash') > strpos($repositorySource, 'cms_multilingual_queue_deleted_source($pdo, $publicId);'))
    || !str_contains($serviceSource, 'cms_multilingual_purge_deleted_source($pdo, $sourceId, \'fa-IR\')')
    || !str_contains($repositorySource, 'cms_multilingual_queue_archive_rebuilds($pdo)')
    || !str_contains($staticSource, "\$archivePageValue = \$_GET['archive_page'] ?? '1'")
    || !str_contains($staticSource, "\$categorySlug = \$_GET['category_slug'] ?? ''")
    || !str_contains($rewriteSource, 'blog/category/')
    || !str_contains($rewriteSource, 'blog/page/')
    || !str_contains($rewriteSource, '/articles/category/')
    || !str_contains($rewriteSource, '/articles/page/')
    || !str_contains($staticSource, "\$segments[] = 'articles';")) {
    throw new RuntimeException('Persian blog archive output must match the public /blog static route.');
}

$deletedSourceQueueOffset = strpos($serviceSource, 'function cms_multilingual_queue_deleted_source(');
$deletedSourceQueueEnd = $deletedSourceQueueOffset === false
    ? false : strpos($serviceSource, '/** Build the Persian source HTML', $deletedSourceQueueOffset);
$deletedSourceQueue = $deletedSourceQueueOffset !== false && $deletedSourceQueueEnd !== false
    ? substr($serviceSource, $deletedSourceQueueOffset, $deletedSourceQueueEnd - $deletedSourceQueueOffset)
    : '';
if (!str_contains($deletedSourceQueue, "SELECT 'entry', e.source_content_id, e.locale, 'source-deleted'")
    || str_contains($deletedSourceQueue, 'is_enabled = 1')) {
    throw new RuntimeException('Deleting source content must enqueue cleanup for every stored translation, including disabled locales.');
}

$registry = cms_multilingual_shared_registry();
if (array_keys($registry['components']) !== ['navigation', 'footer']
    || !cms_multilingual_shared_key_is_registered('menu:primary:item:12:title')
    || !cms_multilingual_shared_key_is_registered('site:footer:site_name')
    || cms_multilingual_shared_key_is_registered('page:body:private')) {
    throw new RuntimeException('Shared component registration must follow the module manifest.');
}


$selectedHomepageMap = cms_multilingual_homepage_map_payload(
    ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
    [
        ['locale' => 'en', 'slug' => 'english-home'],
        ['locale' => 'ar', 'slug' => 'الصفحة-الرئيسية'],
    ]
);
if (($selectedHomepageMap['schema'] ?? null) !== 1
    || ($selectedHomepageMap['selected'] ?? null) !== true
    || ($selectedHomepageMap['locales']['fa-IR'] ?? null) !== 'صفحه-اصلی'
    || ($selectedHomepageMap['locales']['en'] ?? null) !== 'english-home'
    || ($selectedHomepageMap['locales']['ar'] ?? null) !== 'الصفحة-الرئيسية') {
    throw new RuntimeException('The generated homepage map must use each verified locale-specific slug: ' . json_encode($selectedHomepageMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
$missingHomepageTranslationMap = cms_multilingual_homepage_map_payload(
    ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
    [['locale' => 'en', 'slug' => 'english-home']]
);
if (isset($missingHomepageTranslationMap['locales']['ar'])) {
    throw new RuntimeException('A locale without a verified homepage translation must not receive a fallback homepage slug.');
}
$noSelectedHomepageMap = cms_multilingual_homepage_map_payload(null, []);
if (($noSelectedHomepageMap['selected'] ?? null) !== false
    || ($noSelectedHomepageMap['locales'] ?? null) !== []) {
    throw new RuntimeException('No selected homepage must produce an explicit empty map.');
}
try {
    cms_multilingual_homepage_map_payload(
        ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
        [['locale' => 'en', 'slug' => '../unsafe']]
    );
    throw new RuntimeException('Invalid homepage translation slugs must be rejected.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() === 'Invalid homepage translation slugs must be rejected.') throw $exception;
}

$homeSource = [
    'template_assets' => 'akampack-home',
    'sections' => [[
        'type' => 'html',
        'html' => '<link rel="stylesheet" href="/akampack/assets/typography.css?v=0.1.0"><link rel="stylesheet" href="/akampack/assets/site.css?v=0.1.0"><link rel="stylesheet" href="/akampack/assets/rtl.css?v=0.1.0"><section><h1>صفحه اصلی</h1></section>',
    ]],
];
$homeSegments = cms_multilingual_collect_segments($homeSource);
if (count($homeSegments) !== 1
    || ($homeSegments[0]['source'] ?? null) !== 'صفحه اصلی'
    || ($homeSegments[0]['path'] ?? null) !== '/sections/0/html/@text/0'
    || $homeSource['template_assets'] !== 'akampack-home') {
    throw new RuntimeException('Trusted Home asset markup must stay structural while visible HTML text is exposed for translation.');
}
$homeTranslated = $homeSource;
cms_multilingual_pointer_set($homeTranslated, $homeSegments[0]['path'], 'Home');
$homeHtml = cms_content_render_document($homeTranslated);
if (!str_contains($homeHtml, '<h1>Home</h1>')) {
    throw new RuntimeException('Translated Home HTML text was not applied to the visible heading.');
}
foreach (['/akampack/assets/typography.css?v=0.1.0', '/akampack/assets/site.css?v=0.1.0', '/akampack/assets/rtl.css?v=0.1.0', '<script src="/assets/site.js" defer></script>'] as $requiredAsset) {
    if (!str_contains($homeHtml, $requiredAsset)) {
        throw new RuntimeException('Translated Home output lost a trusted theme stylesheet or interaction script: ' . $requiredAsset);
    }
}

$sharedImportStart = strpos($serviceSource, 'function cms_multilingual_import_shared(');
$sharedImportBegin = $sharedImportStart === false ? false : strpos($serviceSource, '$pdo->beginTransaction();', $sharedImportStart);
$sharedImportLock = $sharedImportBegin === false ? false : strpos(
    $serviceSource,
    "SELECT 1 FROM mod_multilingual_languages\n             WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 FOR UPDATE",
    $sharedImportBegin
);
$sharedImportWrite = $sharedImportBegin === false ? false : strpos($serviceSource, '$upsert = $pdo->prepare(', $sharedImportBegin);
if ($sharedImportStart === false || $sharedImportBegin === false
    || $sharedImportLock === false || $sharedImportWrite === false
    || $sharedImportBegin > $sharedImportLock || $sharedImportLock > $sharedImportWrite
    || !str_contains(substr($serviceSource, $sharedImportLock, $sharedImportWrite - $sharedImportLock), '$lockEnabledLocale->fetchColumn() === false')) {
    throw new RuntimeException('Shared translation import must lock and recheck the active target locale inside its write transaction before persisting translations.');
}

if (!str_contains($serviceSource, '$sourceArchiveTotal = (int) $sourceArchiveCount->fetchColumn();')
    || !str_contains($serviceSource, 'if ($archiveCategoryId > 0 && $sourceArchiveTotal < 1) $archiveSourceValid = false;')
    || !str_contains($serviceSource, '$targetCategoryTotal = (int) $targetCount->fetchColumn();')
    || !str_contains($serviceSource, '$targetCategoryTotal < 1')) {
    throw new RuntimeException('Category language switchers must not link to empty or ungenerated source/translated archives.');
}

$publicCss = file_get_contents(dirname(__DIR__) . '/assets/public.css');
if (!is_string($publicCss) || !str_contains($publicCss, '.public-language-switcher a[aria-current="page"]')) {
    throw new RuntimeException('The current language must have a visible active state in the public switcher.');
}

$switcherSource = $serviceSource;
if (substr_count($switcherSource, 'aria-current="page"') < 4
    || !str_contains($switcherSource, '$locale === \'fa-IR\' ? \' aria-current="page"\' : \'\'')
    || !str_contains($switcherSource, '$isCurrentLocale ? \' aria-current="page"\' : \'\'')
    || !str_contains($switcherSource, '(string) $alternate[\'locale\'] === $locale ? \' aria-current="page"\' : \'\'') ) {
    throw new RuntimeException('The active locale must be marked in page and archive language switchers.');
}

echo "Multilingual translation tests passed.\n";
$repositorySource = file_get_contents(dirname(__DIR__) . '/app/content_repository.php');
$settingsRepoSource = file_get_contents(dirname(__DIR__) . '/app/settings_repository.php');
$moduleSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/module.php');
$moduleManifestSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/module.json');
$orderSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/tests/fixtures/legacy-order-chatgpt.php');
$legacyWorkerSource = file_get_contents(dirname(__DIR__) . '/bin/multilingual.php');
$canonicalWorkerSource = file_get_contents(dirname(__DIR__) . '/bin/multilingual-worker.php');
$publishWrapperOffset = is_string($serviceSource) ? strpos($serviceSource, 'function cms_multilingual_publish_entry(') : false;
$publishFunctionOffset = is_string($serviceSource) ? strpos($serviceSource, 'function cms_multilingual_publish_entry_unlocked(') : false;
$publishFunctionSource = $publishFunctionOffset !== false ? substr($serviceSource, $publishFunctionOffset) : '';
$redirectCleanupOffset = strpos($publishFunctionSource, 'cms_multilingual_clear_slug_redirect($publicRoot');
$publishCommitOffset = strpos($publishFunctionSource, '$pdo->commit();');
$journalSetupOffset = is_string($serviceSource) ? strpos($serviceSource, 'cms_multilingual_write_publish_journal($journalPath, $journal);') : false;
$backupHashOffset = is_string($serviceSource) && $publishFunctionOffset !== false
    ? strpos($serviceSource, '$backupHash = hash_file', $publishFunctionOffset)
    : false;
$journalLockOffset = is_string($serviceSource) ? strpos($serviceSource, 'flock($lock, LOCK_EX)') : false;
if ($publishWrapperOffset === false || $publishFunctionOffset === false
    || substr_count($serviceSource, 'function cms_multilingual_publish_entry(') !== 1
    || !str_contains($serviceSource, "\$stageName = 'index-stage-' . bin2hex(random_bytes(8)) . '.html';")
    || !str_contains($serviceSource, '$backupPath = $journalDirectory . DIRECTORY_SEPARATOR . $backupName;')
    || $journalSetupOffset === false || $backupHashOffset === false
    || $journalLockOffset === false || $journalLockOffset > $publishFunctionOffset
    || $backupHashOffset < $publishFunctionOffset || $journalSetupOffset < $publishFunctionOffset
    || !str_contains($serviceSource, 'function cms_multilingual_recover_all_publish_journals(PDO $pdo)')
    || !str_contains($serviceSource, 'cms_multilingual_recover_all_publish_journals($pdo)')
    || !str_contains($serviceSource, 'function cms_multilingual_write_publish_journal(')
    || !str_contains($serviceSource, 'strlen($json) > 16384')
    || !str_contains($serviceSource, '$journalSize = filesize($journalPath);')
    || !str_contains($serviceSource, 'function cms_multilingual_copy_publish_backup(')
    || !str_contains($serviceSource, 'source_content_id, locale, content_type, status, slug, pending_slug, html_path, html_hash FROM mod_multilingual_entries')
    || !str_contains($serviceSource, "\$parts[1] !== \$locale")
    || !str_contains($serviceSource, "\$parts[2] !== (string) \$row['content_type']")
    || !str_contains($serviceSource, "\$parts[3] !== \$expectedSlug")
    || !str_contains($serviceSource, 'slug, pending_slug, html_path, html_hash FROM mod_multilingual_entries')
    || !str_contains($serviceSource, "cms_multilingual_write_html(\$outputDirectory, 'index.html', \$stageHtml)")) {
    throw new RuntimeException('Publication recovery must be locked, journaled and Windows-safe.');
}
$homepageMapBuilderOffset = strpos($serviceSource, 'function cms_multilingual_build_homepage_map(PDO $pdo)');
$homepageMapPayloadOffset = strpos($serviceSource, 'function cms_multilingual_homepage_map_payload(');
$staticHomeStart = strpos($staticSource, '// Resolve the selected homepage from a generated map; static page requests stay database-free.');
$staticHomeBlock = $staticHomeStart !== false ? substr($staticSource, $staticHomeStart, 1800) : '';
if ($homepageMapBuilderOffset === false || $homepageMapPayloadOffset === false
    || !str_contains($serviceSource, "'locale-home-map.html'")
    || !str_contains($serviceSource, 'function cms_multilingual_invalidate_homepage_map()')
    || !str_contains($moduleSource, "'update' => static function (array \$context): void")
    || substr_count($moduleSource, "'update' => static function") !== 1
    || !str_contains($moduleSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($moduleManifestSource, '1.18.32')
    || !str_contains($serviceSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($settingsRepoSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($staticSource, 'locale-home-map.html')
    || !str_contains($serviceSource, "'locale-pending.html'")
    || !str_contains($staticSource, "'locale-pending.html'")
    || !str_contains($staticSource, 'http_response_code(503)')
    || !str_contains($staticSource, 'Retry-After: 60')
    || !str_contains($staticHomeBlock, "\$homeMap['locales'][\$locale]")
    || str_contains($staticHomeBlock, 'cms_db($config)')
    || !str_contains($staticSource, 'برای این زبان صفحه اصلی ترجمه‌شده و تأییدشده‌ای وجود ندارد')) {
    throw new RuntimeException('Locale homepage routing must use a generated DB-free map and must not fall back to another locale.');
}

if (!is_string($serviceSource) || !is_string($staticSource) || !is_string($moduleSource)
    || !is_string($rewriteSource) || !is_string($repositorySource) || !is_string($orderSource)
    || !is_string($legacyWorkerSource) || !is_string($canonicalWorkerSource)
    || !str_contains($serviceSource, "'categories' => \$sourceCategories")
    || !str_contains($serviceSource, "'source_category_id' => \$sourceCategoryId")
    || !str_contains($serviceSource, 'نامک دسته مقصد قبلاً به دسته اصلی دیگری متصل شده است.')
    || !str_contains($serviceSource, 'source_category_id = :source_category_id')
    || !str_contains($moduleSource, 'mod_multilingual_categories_source_fk')
    || !str_contains($orderSource, 'cms_multilingual_with_automation_order_lock')
    || !str_contains($orderSource, 'flock($handle, LOCK_EX)')
    || !str_contains($orderSource, 'cms_multilingual_create_auto_shared_chatgpt_orders_unlocked')
    || !str_contains($orderSource, 'cms_multilingual_create_auto_chatgpt_orders_for_content_unlocked')
    || !str_contains($legacyWorkerSource, "require __DIR__ . '/multilingual-worker.php';")
    || str_contains($legacyWorkerSource, 'multilingual.translation.process_queue')
    || !str_contains($canonicalWorkerSource, 'flock($lock, LOCK_EX | LOCK_NB)')
    || !str_contains($canonicalWorkerSource, 'PHP_VERSION_ID < 80500')
    || !str_contains($moduleSource, 'ADD COLUMN source_category_id BIGINT UNSIGNED NULL')
    || !str_contains($serviceSource, "['published', 'fa-IR', 'articles']")
    || !str_contains($staticSource, "if (\$type === 'archive')")
    || !str_contains($serviceSource, 'LIMIT :row_limit OFFSET :row_offset')
    || !str_contains($serviceSource, 'INNER JOIN content_item_categories r')
    || !str_contains($serviceSource, "'category'")
    || !str_contains($serviceSource, "'page'")
    || !str_contains($serviceSource, 'cms_multilingual_archive_prune_categories')
    || !str_contains($serviceSource, 'cms_multilingual_queue_archive_rebuilds')
    || !str_contains($serviceSource, 'function cms_multilingual_queue_deleted_source(')
    || !str_contains($serviceSource, "status = 'pending',\n             attempts = 0, updated_at = CURRENT_TIMESTAMP")
    || !str_contains($serviceSource, "'SELECT public_id FROM content_items WHERE public_id = :source_id FOR UPDATE'")
    || !str_contains($serviceSource, 'Hold the source row lock through artifact generation and queue completion.')
    || !str_contains($serviceSource, 'if ($entryTransaction) $pdo->commit();')
    || !str_contains($serviceSource, 'if ($pdo->inTransaction()) $pdo->rollBack();')
    || !str_contains($serviceSource, 'function cms_multilingual_recover_publish_journal(PDO $pdo, string $sourceId, string $locale): bool')
    || !str_contains($serviceSource, 'cms_multilingual_recover_publish_journal($pdo, $journal[\'source_id\'], $journal[\'locale\'])) {')
    || !str_contains($serviceSource, 'flock($lock, LOCK_EX)')
    || !str_contains($serviceSource, "'publish.lock'")
    || !str_contains($serviceSource, "'backup_name' => \$backupName")
    || !str_contains($serviceSource, '$backupPath = $journalDirectory . DIRECTORY_SEPARATOR . $backupName;')
    || !str_contains($serviceSource, 'cms_multilingual_write_publish_journal($journalPath, $journal);')
    || !str_contains($serviceSource, "'new_hash' => hash('sha256', \$document)")
    || $redirectCleanupOffset === false || $publishCommitOffset === false || $redirectCleanupOffset < $publishCommitOffset
    || !str_contains($serviceSource, 'function cms_multilingual_purge_deleted_source(')
    || !str_contains($serviceSource, 'cms_multilingual_purge_generated_file(')
    || !str_contains($serviceSource, 'Serialize translation import with source deletion/publication changes.')
    || !str_contains($serviceSource, 'SELECT source_hash, status, title, slug, excerpt, seo_title, seo_description, seo_keyword FROM content_items WHERE public_id = :id FOR UPDATE')
    || (!str_contains($repositorySource, 'SELECT content_type, status, source_hash')
        || !str_contains($repositorySource, 'cms_multilingual_queue_deleted_source($pdo, $publicId);')
        || strpos($repositorySource, 'SELECT content_type, status, source_hash') > strpos($repositorySource, 'cms_multilingual_queue_deleted_source($pdo, $publicId);'))
    || !str_contains($serviceSource, 'cms_multilingual_purge_deleted_source($pdo, $sourceId, \'fa-IR\')')
    || !str_contains($repositorySource, 'cms_multilingual_queue_archive_rebuilds($pdo)')
    || !str_contains($staticSource, "\$archivePageValue = \$_GET['archive_page'] ?? '1'")
    || !str_contains($staticSource, "\$categorySlug = \$_GET['category_slug'] ?? ''")
    || !str_contains($rewriteSource, 'blog/category/')
    || !str_contains($rewriteSource, 'blog/page/')
    || !str_contains($rewriteSource, '/articles/category/')
    || !str_contains($rewriteSource, '/articles/page/')
    || !str_contains($staticSource, "\$segments[] = 'articles';")) {
    throw new RuntimeException('Persian blog archive output must match the public /blog static route.');
}

$registry = cms_multilingual_shared_registry();
if (array_keys($registry['components']) !== ['navigation', 'footer']
    || !cms_multilingual_shared_key_is_registered('menu:primary:item:12:title')
    || !cms_multilingual_shared_key_is_registered('site:footer:site_name')
    || cms_multilingual_shared_key_is_registered('page:body:private')) {
    throw new RuntimeException('Shared component registration must follow the module manifest.');
}


$selectedHomepageMap = cms_multilingual_homepage_map_payload(
    ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
    [
        ['locale' => 'en', 'slug' => 'english-home'],
        ['locale' => 'ar', 'slug' => 'الصفحة-الرئيسية'],
    ]
);
if (($selectedHomepageMap['schema'] ?? null) !== 1
    || ($selectedHomepageMap['selected'] ?? null) !== true
    || ($selectedHomepageMap['locales']['fa-IR'] ?? null) !== 'صفحه-اصلی'
    || ($selectedHomepageMap['locales']['en'] ?? null) !== 'english-home'
    || ($selectedHomepageMap['locales']['ar'] ?? null) !== 'الصفحة-الرئيسية') {
    throw new RuntimeException('The generated homepage map must use each verified locale-specific slug: ' . json_encode($selectedHomepageMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
$missingHomepageTranslationMap = cms_multilingual_homepage_map_payload(
    ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
    [['locale' => 'en', 'slug' => 'english-home']]
);
if (isset($missingHomepageTranslationMap['locales']['ar'])) {
    throw new RuntimeException('A locale without a verified homepage translation must not receive a fallback homepage slug.');
}
$noSelectedHomepageMap = cms_multilingual_homepage_map_payload(null, []);
if (($noSelectedHomepageMap['selected'] ?? null) !== false
    || ($noSelectedHomepageMap['locales'] ?? null) !== []) {
    throw new RuntimeException('No selected homepage must produce an explicit empty map.');
}
try {
    cms_multilingual_homepage_map_payload(
        ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
        [['locale' => 'en', 'slug' => '../unsafe']]
    );
    throw new RuntimeException('Invalid homepage translation slugs must be rejected.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() === 'Invalid homepage translation slugs must be rejected.') throw $exception;
}

$homeSource = [
    'template_assets' => 'akampack-home',
    'sections' => [[
        'type' => 'html',
        'html' => '<link rel="stylesheet" href="/akampack/assets/typography.css?v=0.1.0"><link rel="stylesheet" href="/akampack/assets/site.css?v=0.1.0"><link rel="stylesheet" href="/akampack/assets/rtl.css?v=0.1.0"><section><h1>صفحه اصلی</h1></section>',
    ]],
];
$homeSegments = cms_multilingual_collect_segments($homeSource);
if (count($homeSegments) !== 1
    || ($homeSegments[0]['source'] ?? null) !== 'صفحه اصلی'
    || ($homeSegments[0]['path'] ?? null) !== '/sections/0/html/@text/0'
    || $homeSource['template_assets'] !== 'akampack-home') {
    throw new RuntimeException('Trusted Home asset markup must stay structural while visible HTML text is exposed for translation.');
}
$homeTranslated = $homeSource;
cms_multilingual_pointer_set($homeTranslated, $homeSegments[0]['path'], 'Home');
$homeHtml = cms_content_render_document($homeTranslated);
if (!str_contains($homeHtml, '<h1>Home</h1>')) {
    throw new RuntimeException('Translated Home HTML text was not applied to the visible heading.');
}
foreach (['/akampack/assets/typography.css?v=0.1.0', '/akampack/assets/site.css?v=0.1.0', '/akampack/assets/rtl.css?v=0.1.0', '<script src="/assets/site.js" defer></script>'] as $requiredAsset) {
    if (!str_contains($homeHtml, $requiredAsset)) {
        throw new RuntimeException('Translated Home output lost a trusted theme stylesheet or interaction script: ' . $requiredAsset);
    }
}

$sharedImportStart = strpos($serviceSource, 'function cms_multilingual_import_shared(');
$sharedImportBegin = $sharedImportStart === false ? false : strpos($serviceSource, '$pdo->beginTransaction();', $sharedImportStart);
$sharedImportLock = $sharedImportBegin === false ? false : strpos(
    $serviceSource,
    "SELECT 1 FROM mod_multilingual_languages\n             WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 FOR UPDATE",
    $sharedImportBegin
);
$sharedImportWrite = $sharedImportBegin === false ? false : strpos($serviceSource, '$upsert = $pdo->prepare(', $sharedImportBegin);
if ($sharedImportStart === false || $sharedImportBegin === false
    || $sharedImportLock === false || $sharedImportWrite === false
    || $sharedImportBegin > $sharedImportLock || $sharedImportLock > $sharedImportWrite
    || !str_contains(substr($serviceSource, $sharedImportLock, $sharedImportWrite - $sharedImportLock), '$lockEnabledLocale->fetchColumn() === false')) {
    throw new RuntimeException('Shared translation import must lock and recheck the active target locale inside its write transaction before persisting translations.');
}

if (!str_contains($serviceSource, '$sourceArchiveTotal = (int) $sourceArchiveCount->fetchColumn();')
    || !str_contains($serviceSource, 'if ($archiveCategoryId > 0 && $sourceArchiveTotal < 1) $archiveSourceValid = false;')
    || !str_contains($serviceSource, '$targetCategoryTotal = (int) $targetCount->fetchColumn();')
    || !str_contains($serviceSource, '$targetCategoryTotal < 1')) {
    throw new RuntimeException('Category language switchers must not link to empty or ungenerated source/translated archives.');
}

$publicCss = file_get_contents(dirname(__DIR__) . '/assets/public.css');
if (!is_string($publicCss) || !str_contains($publicCss, '.public-language-switcher a[aria-current="page"]')) {
    throw new RuntimeException('The current language must have a visible active state in the public switcher.');
}

$switcherSource = $serviceSource;
if (substr_count($switcherSource, 'aria-current="page"') < 4
    || !str_contains($switcherSource, '$locale === \'fa-IR\' ? \' aria-current="page"\' : \'\'')
    || !str_contains($switcherSource, '$isCurrentLocale ? \' aria-current="page"\' : \'\'')
    || !str_contains($switcherSource, '(string) $alternate[\'locale\'] === $locale ? \' aria-current="page"\' : \'\'') ) {
    throw new RuntimeException('The active locale must be marked in page and archive language switchers.');
}

echo "Multilingual translation tests passed.\n";
$repositorySource = file_get_contents(dirname(__DIR__) . '/app/content_repository.php');
$settingsRepoSource = file_get_contents(dirname(__DIR__) . '/app/settings_repository.php');
$moduleSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/module.php');
$moduleManifestSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/module.json');
$orderSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/tests/fixtures/legacy-order-chatgpt.php');
$legacyWorkerSource = file_get_contents(dirname(__DIR__) . '/bin/multilingual.php');
$canonicalWorkerSource = file_get_contents(dirname(__DIR__) . '/bin/multilingual-worker.php');
$publishWrapperOffset = is_string($serviceSource) ? strpos($serviceSource, 'function cms_multilingual_publish_entry(') : false;
$publishFunctionOffset = is_string($serviceSource) ? strpos($serviceSource, 'function cms_multilingual_publish_entry_unlocked(') : false;
$publishFunctionSource = $publishFunctionOffset !== false ? substr($serviceSource, $publishFunctionOffset) : '';
$redirectCleanupOffset = strpos($publishFunctionSource, 'cms_multilingual_clear_slug_redirect($publicRoot');
$publishCommitOffset = strpos($publishFunctionSource, '$pdo->commit();');
$journalSetupOffset = is_string($serviceSource) ? strpos($serviceSource, 'cms_multilingual_write_publish_journal($journalPath, $journal);') : false;
$backupHashOffset = is_string($serviceSource) && $publishFunctionOffset !== false
    ? strpos($serviceSource, '$backupHash = hash_file', $publishFunctionOffset)
    : false;
$journalLockOffset = is_string($serviceSource) ? strpos($serviceSource, 'flock($lock, LOCK_EX)') : false;
if ($publishWrapperOffset === false || $publishFunctionOffset === false
    || substr_count($serviceSource, 'function cms_multilingual_publish_entry(') !== 1
    || !str_contains($serviceSource, "\$stageName = 'index-stage-' . bin2hex(random_bytes(8)) . '.html';")
    || !str_contains($serviceSource, '$backupPath = $journalDirectory . DIRECTORY_SEPARATOR . $backupName;')
    || $journalSetupOffset === false || $backupHashOffset === false
    || $journalLockOffset === false || $journalLockOffset > $publishFunctionOffset
    || $backupHashOffset < $publishFunctionOffset || $journalSetupOffset < $publishFunctionOffset
    || !str_contains($serviceSource, 'function cms_multilingual_recover_all_publish_journals(PDO $pdo)')
    || !str_contains($serviceSource, 'cms_multilingual_recover_all_publish_journals($pdo)')
    || !str_contains($serviceSource, 'function cms_multilingual_write_publish_journal(')
    || !str_contains($serviceSource, 'strlen($json) > 16384')
    || !str_contains($serviceSource, '$journalSize = filesize($journalPath);')
    || !str_contains($serviceSource, 'function cms_multilingual_copy_publish_backup(')
    || !str_contains($serviceSource, 'source_content_id, locale, content_type, status, slug, pending_slug, html_path, html_hash FROM mod_multilingual_entries')
    || !str_contains($serviceSource, "\$parts[1] !== \$locale")
    || !str_contains($serviceSource, "\$parts[2] !== (string) \$row['content_type']")
    || !str_contains($serviceSource, "\$parts[3] !== \$expectedSlug")
    || !str_contains($serviceSource, 'slug, pending_slug, html_path, html_hash FROM mod_multilingual_entries')
    || !str_contains($serviceSource, "cms_multilingual_write_html(\$outputDirectory, 'index.html', \$stageHtml)")) {
    throw new RuntimeException('Publication recovery must be locked, journaled and Windows-safe.');
}
$homepageMapBuilderOffset = strpos($serviceSource, 'function cms_multilingual_build_homepage_map(PDO $pdo)');
$homepageMapPayloadOffset = strpos($serviceSource, 'function cms_multilingual_homepage_map_payload(');
$staticHomeStart = strpos($staticSource, '// Resolve the selected homepage from a generated map; static page requests stay database-free.');
$staticHomeBlock = $staticHomeStart !== false ? substr($staticSource, $staticHomeStart, 1800) : '';
if ($homepageMapBuilderOffset === false || $homepageMapPayloadOffset === false
    || !str_contains($serviceSource, "'locale-home-map.html'")
    || !str_contains($serviceSource, 'function cms_multilingual_invalidate_homepage_map()')
    || !str_contains($moduleSource, "'update' => static function (array \$context): void")
    || substr_count($moduleSource, "'update' => static function") !== 1
    || !str_contains($moduleSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($moduleManifestSource, '1.18.32')
    || !str_contains($serviceSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($settingsRepoSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($staticSource, 'locale-home-map.html')
    || !str_contains($serviceSource, "'locale-pending.html'")
    || !str_contains($staticSource, "'locale-pending.html'")
    || !str_contains($staticSource, 'http_response_code(503)')
    || !str_contains($staticSource, 'Retry-After: 60')
    || !str_contains($staticHomeBlock, "\$homeMap['locales'][\$locale]")
    || str_contains($staticHomeBlock, 'cms_db($config)')
    || !str_contains($staticSource, 'برای این زبان صفحه اصلی ترجمه‌شده و تأییدشده‌ای وجود ندارد')) {
    throw new RuntimeException('Locale homepage routing must use a generated DB-free map and must not fall back to another locale.');
}

if (!is_string($serviceSource) || !is_string($staticSource) || !is_string($moduleSource)
    || !is_string($rewriteSource) || !is_string($repositorySource) || !is_string($orderSource)
    || !is_string($legacyWorkerSource) || !is_string($canonicalWorkerSource)
    || !str_contains($serviceSource, "'categories' => \$sourceCategories")
    || !str_contains($serviceSource, "'source_category_id' => \$sourceCategoryId")
    || !str_contains($serviceSource, 'نامک دسته مقصد قبلاً به دسته اصلی دیگری متصل شده است.')
    || !str_contains($serviceSource, 'source_category_id = :source_category_id')
    || !str_contains($moduleSource, 'mod_multilingual_categories_source_fk')
    || !str_contains($orderSource, 'cms_multilingual_with_automation_order_lock')
    || !str_contains($orderSource, 'flock($handle, LOCK_EX)')
    || !str_contains($orderSource, 'cms_multilingual_create_auto_shared_chatgpt_orders_unlocked')
    || !str_contains($orderSource, 'cms_multilingual_create_auto_chatgpt_orders_for_content_unlocked')
    || !str_contains($legacyWorkerSource, "require __DIR__ . '/multilingual-worker.php';")
    || str_contains($legacyWorkerSource, 'multilingual.translation.process_queue')
    || !str_contains($canonicalWorkerSource, 'flock($lock, LOCK_EX | LOCK_NB)')
    || !str_contains($canonicalWorkerSource, 'PHP_VERSION_ID < 80500')
    || !str_contains($moduleSource, 'ADD COLUMN source_category_id BIGINT UNSIGNED NULL')
    || !str_contains($serviceSource, "['published', 'fa-IR', 'articles']")
    || !str_contains($staticSource, "if (\$type === 'archive')")
    || !str_contains($serviceSource, 'LIMIT :row_limit OFFSET :row_offset')
    || !str_contains($serviceSource, 'INNER JOIN content_item_categories r')
    || !str_contains($serviceSource, "'category'")
    || !str_contains($serviceSource, "'page'")
    || !str_contains($serviceSource, 'cms_multilingual_archive_prune_categories')
    || !str_contains($serviceSource, 'cms_multilingual_queue_archive_rebuilds')
    || !str_contains($serviceSource, 'function cms_multilingual_queue_deleted_source(')
    || !str_contains($serviceSource, "status = 'pending',\n             attempts = 0, updated_at = CURRENT_TIMESTAMP")
    || !str_contains($serviceSource, "'SELECT public_id FROM content_items WHERE public_id = :source_id FOR UPDATE'")
    || !str_contains($serviceSource, 'Hold the source row lock through artifact generation and queue completion.')
    || !str_contains($serviceSource, 'if ($entryTransaction) $pdo->commit();')
    || !str_contains($serviceSource, 'if ($pdo->inTransaction()) $pdo->rollBack();')
    || !str_contains($serviceSource, 'function cms_multilingual_recover_publish_journal(PDO $pdo, string $sourceId, string $locale): bool')
    || !str_contains($serviceSource, 'cms_multilingual_recover_publish_journal($pdo, $journal[\'source_id\'], $journal[\'locale\'])) {')
    || !str_contains($serviceSource, 'flock($lock, LOCK_EX)')
    || !str_contains($serviceSource, "'publish.lock'")
    || !str_contains($serviceSource, "'backup_name' => \$backupName")
    || !str_contains($serviceSource, '$backupPath = $journalDirectory . DIRECTORY_SEPARATOR . $backupName;')
    || !str_contains($serviceSource, 'cms_multilingual_write_publish_journal($journalPath, $journal);')
    || !str_contains($serviceSource, "'new_hash' => hash('sha256', \$document)")
    || $redirectCleanupOffset === false || $publishCommitOffset === false || $redirectCleanupOffset < $publishCommitOffset
    || !str_contains($serviceSource, 'function cms_multilingual_purge_deleted_source(')
    || !str_contains($serviceSource, 'cms_multilingual_purge_generated_file(')
    || !str_contains($serviceSource, 'Serialize translation import with source deletion/publication changes.')
    || !str_contains($serviceSource, 'SELECT source_hash, status, title, slug, excerpt, seo_title, seo_description, seo_keyword FROM content_items WHERE public_id = :id FOR UPDATE')
    || (!str_contains($repositorySource, 'SELECT content_type, status, source_hash')
        || !str_contains($repositorySource, 'cms_multilingual_queue_deleted_source($pdo, $publicId);')
        || strpos($repositorySource, 'SELECT content_type, status, source_hash') > strpos($repositorySource, 'cms_multilingual_queue_deleted_source($pdo, $publicId);'))
    || !str_contains($serviceSource, 'cms_multilingual_purge_deleted_source($pdo, $sourceId, \'fa-IR\')')
    || !str_contains($repositorySource, 'cms_multilingual_queue_archive_rebuilds($pdo)')
    || !str_contains($staticSource, "\$archivePageValue = \$_GET['archive_page'] ?? '1'")
    || !str_contains($staticSource, "\$categorySlug = \$_GET['category_slug'] ?? ''")
    || !str_contains($rewriteSource, 'blog/category/')
    || !str_contains($rewriteSource, 'blog/page/')
    || !str_contains($rewriteSource, '/articles/category/')
    || !str_contains($rewriteSource, '/articles/page/')
    || !str_contains($staticSource, "\$segments[] = 'articles';")) {
    throw new RuntimeException('Persian blog archive output must match the public /blog static route.');
}

$registry = cms_multilingual_shared_registry();
if (array_keys($registry['components']) !== ['navigation', 'footer']
    || !cms_multilingual_shared_key_is_registered('menu:primary:item:12:title')
    || !cms_multilingual_shared_key_is_registered('site:footer:site_name')
    || cms_multilingual_shared_key_is_registered('page:body:private')) {
    throw new RuntimeException('Shared component registration must follow the module manifest.');
}


$selectedHomepageMap = cms_multilingual_homepage_map_payload(
    ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
    [
        ['locale' => 'en', 'slug' => 'english-home'],
        ['locale' => 'ar', 'slug' => 'الصفحة-الرئيسية'],
    ]
);
if (($selectedHomepageMap['schema'] ?? null) !== 1
    || ($selectedHomepageMap['selected'] ?? null) !== true
    || ($selectedHomepageMap['locales']['fa-IR'] ?? null) !== 'صفحه-اصلی'
    || ($selectedHomepageMap['locales']['en'] ?? null) !== 'english-home'
    || ($selectedHomepageMap['locales']['ar'] ?? null) !== 'الصفحة-الرئيسية') {
    throw new RuntimeException('The generated homepage map must use each verified locale-specific slug: ' . json_encode($selectedHomepageMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
$missingHomepageTranslationMap = cms_multilingual_homepage_map_payload(
    ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
    [['locale' => 'en', 'slug' => 'english-home']]
);
if (isset($missingHomepageTranslationMap['locales']['ar'])) {
    throw new RuntimeException('A locale without a verified homepage translation must not receive a fallback homepage slug.');
}
$noSelectedHomepageMap = cms_multilingual_homepage_map_payload(null, []);
if (($noSelectedHomepageMap['selected'] ?? null) !== false
    || ($noSelectedHomepageMap['locales'] ?? null) !== []) {
    throw new RuntimeException('No selected homepage must produce an explicit empty map.');
}
try {
    cms_multilingual_homepage_map_payload(
        ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
        [['locale' => 'en', 'slug' => '../unsafe']]
    );
    throw new RuntimeException('Invalid homepage translation slugs must be rejected.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() === 'Invalid homepage translation slugs must be rejected.') throw $exception;
}

$homeSource = [
    'template_assets' => 'akampack-home',
    'sections' => [[
        'type' => 'html',
        'html' => '<link rel="stylesheet" href="/akampack/assets/typography.css?v=0.1.0"><link rel="stylesheet" href="/akampack/assets/site.css?v=0.1.0"><link rel="stylesheet" href="/akampack/assets/rtl.css?v=0.1.0"><section><h1>صفحه اصلی</h1></section>',
    ]],
];
$homeSegments = cms_multilingual_collect_segments($homeSource);
if (count($homeSegments) !== 1
    || ($homeSegments[0]['source'] ?? null) !== 'صفحه اصلی'
    || ($homeSegments[0]['path'] ?? null) !== '/sections/0/html/@text/0'
    || $homeSource['template_assets'] !== 'akampack-home') {
    throw new RuntimeException('Trusted Home asset markup must stay structural while visible HTML text is exposed for translation.');
}
$homeTranslated = $homeSource;
cms_multilingual_pointer_set($homeTranslated, $homeSegments[0]['path'], 'Home');
$homeHtml = cms_content_render_document($homeTranslated);
if (!str_contains($homeHtml, '<h1>Home</h1>')) {
    throw new RuntimeException('Translated Home HTML text was not applied to the visible heading.');
}
foreach (['/akampack/assets/typography.css?v=0.1.0', '/akampack/assets/site.css?v=0.1.0', '/akampack/assets/rtl.css?v=0.1.0', '<script src="/assets/site.js" defer></script>'] as $requiredAsset) {
    if (!str_contains($homeHtml, $requiredAsset)) {
        throw new RuntimeException('Translated Home output lost a trusted theme stylesheet or interaction script: ' . $requiredAsset);
    }
}

$sharedImportStart = strpos($serviceSource, 'function cms_multilingual_import_shared(');
$sharedImportBegin = $sharedImportStart === false ? false : strpos($serviceSource, '$pdo->beginTransaction();', $sharedImportStart);
$sharedImportLock = $sharedImportBegin === false ? false : strpos(
    $serviceSource,
    "SELECT 1 FROM mod_multilingual_languages\n             WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 FOR UPDATE",
    $sharedImportBegin
);
$sharedImportWrite = $sharedImportBegin === false ? false : strpos($serviceSource, '$upsert = $pdo->prepare(', $sharedImportBegin);
if ($sharedImportStart === false || $sharedImportBegin === false
    || $sharedImportLock === false || $sharedImportWrite === false
    || $sharedImportBegin > $sharedImportLock || $sharedImportLock > $sharedImportWrite
    || !str_contains(substr($serviceSource, $sharedImportLock, $sharedImportWrite - $sharedImportLock), '$lockEnabledLocale->fetchColumn() === false')) {
    throw new RuntimeException('Shared translation import must lock and recheck the active target locale inside its write transaction before persisting translations.');
}

if (!str_contains($serviceSource, '$sourceArchiveTotal = (int) $sourceArchiveCount->fetchColumn();')
    || !str_contains($serviceSource, 'if ($archiveCategoryId > 0 && $sourceArchiveTotal < 1) $archiveSourceValid = false;')
    || !str_contains($serviceSource, '$targetCategoryTotal = (int) $targetCount->fetchColumn();')
    || !str_contains($serviceSource, '$targetCategoryTotal < 1')) {
    throw new RuntimeException('Category language switchers must not link to empty or ungenerated source/translated archives.');
}

$publicCss = file_get_contents(dirname(__DIR__) . '/assets/public.css');
if (!is_string($publicCss) || !str_contains($publicCss, '.public-language-switcher a[aria-current="page"]')) {
    throw new RuntimeException('The current language must have a visible active state in the public switcher.');
}

$switcherSource = $serviceSource;
if (substr_count($switcherSource, 'aria-current="page"') < 4
    || !str_contains($switcherSource, '$locale === \'fa-IR\' ? \' aria-current="page"\' : \'\'')
    || !str_contains($switcherSource, '$isCurrentLocale ? \' aria-current="page"\' : \'\'')
    || !str_contains($switcherSource, '(string) $alternate[\'locale\'] === $locale ? \' aria-current="page"\' : \'\'') ) {
    throw new RuntimeException('The active locale must be marked in page and archive language switchers.');
}

echo "Multilingual translation tests passed.\n";
$repositorySource = file_get_contents(dirname(__DIR__) . '/app/content_repository.php');
$settingsRepoSource = file_get_contents(dirname(__DIR__) . '/app/settings_repository.php');
$moduleSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/module.php');
$moduleManifestSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/module.json');
$orderSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/tests/fixtures/legacy-order-chatgpt.php');
$legacyWorkerSource = file_get_contents(dirname(__DIR__) . '/bin/multilingual.php');
$canonicalWorkerSource = file_get_contents(dirname(__DIR__) . '/bin/multilingual-worker.php');
$publishWrapperOffset = is_string($serviceSource) ? strpos($serviceSource, 'function cms_multilingual_publish_entry(') : false;
$publishFunctionOffset = is_string($serviceSource) ? strpos($serviceSource, 'function cms_multilingual_publish_entry_unlocked(') : false;
$publishFunctionSource = $publishFunctionOffset !== false ? substr($serviceSource, $publishFunctionOffset) : '';
$redirectCleanupOffset = strpos($publishFunctionSource, 'cms_multilingual_clear_slug_redirect($publicRoot');
$publishCommitOffset = strpos($publishFunctionSource, '$pdo->commit();');
$journalSetupOffset = is_string($serviceSource) ? strpos($serviceSource, 'cms_multilingual_write_publish_journal($journalPath, $journal);') : false;
$backupHashOffset = is_string($serviceSource) && $publishFunctionOffset !== false
    ? strpos($serviceSource, '$backupHash = hash_file', $publishFunctionOffset)
    : false;
$journalLockOffset = is_string($serviceSource) ? strpos($serviceSource, 'flock($lock, LOCK_EX)') : false;
if ($publishWrapperOffset === false || $publishFunctionOffset === false
    || substr_count($serviceSource, 'function cms_multilingual_publish_entry(') !== 1
    || !str_contains($serviceSource, "\$stageName = 'index-stage-' . bin2hex(random_bytes(8)) . '.html';")
    || !str_contains($serviceSource, '$backupPath = $journalDirectory . DIRECTORY_SEPARATOR . $backupName;')
    || $journalSetupOffset === false || $backupHashOffset === false
    || $journalLockOffset === false || $journalLockOffset > $publishFunctionOffset
    || $backupHashOffset < $publishFunctionOffset || $journalSetupOffset < $publishFunctionOffset
    || !str_contains($serviceSource, 'function cms_multilingual_recover_all_publish_journals(PDO $pdo)')
    || !str_contains($serviceSource, 'cms_multilingual_recover_all_publish_journals($pdo)')
    || !str_contains($serviceSource, 'function cms_multilingual_write_publish_journal(')
    || !str_contains($serviceSource, 'strlen($json) > 16384')
    || !str_contains($serviceSource, '$journalSize = filesize($journalPath);')
    || !str_contains($serviceSource, 'function cms_multilingual_copy_publish_backup(')
    || !str_contains($serviceSource, 'source_content_id, locale, content_type, status, slug, pending_slug, html_path, html_hash FROM mod_multilingual_entries')
    || !str_contains($serviceSource, "\$parts[1] !== \$locale")
    || !str_contains($serviceSource, "\$parts[2] !== (string) \$row['content_type']")
    || !str_contains($serviceSource, "\$parts[3] !== \$expectedSlug")
    || !str_contains($serviceSource, 'slug, pending_slug, html_path, html_hash FROM mod_multilingual_entries')
    || !str_contains($serviceSource, "cms_multilingual_write_html(\$outputDirectory, 'index.html', \$stageHtml)")) {
    throw new RuntimeException('Publication recovery must be locked, journaled and Windows-safe.');
}
$homepageMapBuilderOffset = strpos($serviceSource, 'function cms_multilingual_build_homepage_map(PDO $pdo)');
$homepageMapPayloadOffset = strpos($serviceSource, 'function cms_multilingual_homepage_map_payload(');
$staticHomeStart = strpos($staticSource, '// Resolve the selected homepage from a generated map; static page requests stay database-free.');
$staticHomeBlock = $staticHomeStart !== false ? substr($staticSource, $staticHomeStart, 1800) : '';
if ($homepageMapBuilderOffset === false || $homepageMapPayloadOffset === false
    || !str_contains($serviceSource, "'locale-home-map.html'")
    || !str_contains($serviceSource, 'function cms_multilingual_invalidate_homepage_map()')
    || !str_contains($moduleSource, "'update' => static function (array \$context): void")
    || substr_count($moduleSource, "'update' => static function") !== 1
    || !str_contains($moduleSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($moduleManifestSource, '1.18.32')
    || !str_contains($serviceSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($settingsRepoSource, 'cms_multilingual_build_homepage_map($pdo);')
    || !str_contains($staticSource, 'locale-home-map.html')
    || !str_contains($serviceSource, "'locale-pending.html'")
    || !str_contains($staticSource, "'locale-pending.html'")
    || !str_contains($staticSource, 'http_response_code(503)')
    || !str_contains($staticSource, 'Retry-After: 60')
    || !str_contains($staticHomeBlock, "\$homeMap['locales'][\$locale]")
    || str_contains($staticHomeBlock, 'cms_db($config)')
    || !str_contains($staticSource, 'برای این زبان صفحه اصلی ترجمه‌شده و تأییدشده‌ای وجود ندارد')) {
    throw new RuntimeException('Locale homepage routing must use a generated DB-free map and must not fall back to another locale.');
}

if (!is_string($serviceSource) || !is_string($staticSource) || !is_string($moduleSource)
    || !is_string($rewriteSource) || !is_string($repositorySource) || !is_string($orderSource)
    || !is_string($legacyWorkerSource) || !is_string($canonicalWorkerSource)
    || !str_contains($serviceSource, "'categories' => \$sourceCategories")
    || !str_contains($serviceSource, "'source_category_id' => \$sourceCategoryId")
    || !str_contains($serviceSource, 'نامک دسته مقصد قبلاً به دسته اصلی دیگری متصل شده است.')
    || !str_contains($serviceSource, 'source_category_id = :source_category_id')
    || !str_contains($moduleSource, 'mod_multilingual_categories_source_fk')
    || !str_contains($orderSource, 'cms_multilingual_with_automation_order_lock')
    || !str_contains($orderSource, 'flock($handle, LOCK_EX)')
    || !str_contains($orderSource, 'cms_multilingual_create_auto_shared_chatgpt_orders_unlocked')
    || !str_contains($orderSource, 'cms_multilingual_create_auto_chatgpt_orders_for_content_unlocked')
    || !str_contains($legacyWorkerSource, "require __DIR__ . '/multilingual-worker.php';")
    || str_contains($legacyWorkerSource, 'multilingual.translation.process_queue')
    || !str_contains($canonicalWorkerSource, 'flock($lock, LOCK_EX | LOCK_NB)')
    || !str_contains($canonicalWorkerSource, 'PHP_VERSION_ID < 80500')
    || !str_contains($moduleSource, 'ADD COLUMN source_category_id BIGINT UNSIGNED NULL')
    || !str_contains($serviceSource, "['published', 'fa-IR', 'articles']")
    || !str_contains($staticSource, "if (\$type === 'archive')")
    || !str_contains($serviceSource, 'LIMIT :row_limit OFFSET :row_offset')
    || !str_contains($serviceSource, 'INNER JOIN content_item_categories r')
    || !str_contains($serviceSource, "'category'")
    || !str_contains($serviceSource, "'page'")
    || !str_contains($serviceSource, 'cms_multilingual_archive_prune_categories')
    || !str_contains($serviceSource, 'cms_multilingual_queue_archive_rebuilds')
    || !str_contains($serviceSource, 'function cms_multilingual_queue_deleted_source(')
    || !str_contains($serviceSource, "status = 'pending',\n             attempts = 0, updated_at = CURRENT_TIMESTAMP")
    || !str_contains($serviceSource, "'SELECT public_id FROM content_items WHERE public_id = :source_id FOR UPDATE'")
    || !str_contains($serviceSource, 'Hold the source row lock through artifact generation and queue completion.')
    || !str_contains($serviceSource, 'if ($entryTransaction) $pdo->commit();')
    || !str_contains($serviceSource, 'if ($pdo->inTransaction()) $pdo->rollBack();')
    || !str_contains($serviceSource, 'function cms_multilingual_recover_publish_journal(PDO $pdo, string $sourceId, string $locale): bool')
    || !str_contains($serviceSource, 'cms_multilingual_recover_publish_journal($pdo, $journal[\'source_id\'], $journal[\'locale\'])) {')
    || !str_contains($serviceSource, 'flock($lock, LOCK_EX)')
    || !str_contains($serviceSource, "'publish.lock'")
    || !str_contains($serviceSource, "'backup_name' => \$backupName")
    || !str_contains($serviceSource, '$backupPath = $journalDirectory . DIRECTORY_SEPARATOR . $backupName;')
    || !str_contains($serviceSource, 'cms_multilingual_write_publish_journal($journalPath, $journal);')
    || !str_contains($serviceSource, "'new_hash' => hash('sha256', \$document)")
    || $redirectCleanupOffset === false || $publishCommitOffset === false || $redirectCleanupOffset < $publishCommitOffset
    || !str_contains($serviceSource, 'function cms_multilingual_purge_deleted_source(')
    || !str_contains($serviceSource, 'cms_multilingual_purge_generated_file(')
    || !str_contains($serviceSource, 'Serialize translation import with source deletion/publication changes.')
    || !str_contains($serviceSource, 'SELECT source_hash, status, title, slug, excerpt, seo_title, seo_description, seo_keyword FROM content_items WHERE public_id = :id FOR UPDATE')
    || (!str_contains($repositorySource, 'SELECT content_type, status, source_hash')
        || !str_contains($repositorySource, 'cms_multilingual_queue_deleted_source($pdo, $publicId);')
        || strpos($repositorySource, 'SELECT content_type, status, source_hash') > strpos($repositorySource, 'cms_multilingual_queue_deleted_source($pdo, $publicId);'))
    || !str_contains($serviceSource, 'cms_multilingual_purge_deleted_source($pdo, $sourceId, \'fa-IR\')')
    || !str_contains($repositorySource, 'cms_multilingual_queue_archive_rebuilds($pdo)')
    || !str_contains($staticSource, "\$archivePageValue = \$_GET['archive_page'] ?? '1'")
    || !str_contains($staticSource, "\$categorySlug = \$_GET['category_slug'] ?? ''")
    || !str_contains($rewriteSource, 'blog/category/')
    || !str_contains($rewriteSource, 'blog/page/')
    || !str_contains($rewriteSource, '/articles/category/')
    || !str_contains($rewriteSource, '/articles/page/')
    || !str_contains($staticSource, "\$segments[] = 'articles';")) {
    throw new RuntimeException('Persian blog archive output must match the public /blog static route.');
}

$registry = cms_multilingual_shared_registry();
if (array_keys($registry['components']) !== ['navigation', 'footer']
    || !cms_multilingual_shared_key_is_registered('menu:primary:item:12:title')
    || !cms_multilingual_shared_key_is_registered('site:footer:site_name')
    || cms_multilingual_shared_key_is_registered('page:body:private')) {
    throw new RuntimeException('Shared component registration must follow the module manifest.');
}


$selectedHomepageMap = cms_multilingual_homepage_map_payload(
    ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
    [
        ['locale' => 'en', 'slug' => 'english-home'],
        ['locale' => 'ar', 'slug' => 'الصفحة-الرئيسية'],
    ]
);
if (($selectedHomepageMap['schema'] ?? null) !== 1
    || ($selectedHomepageMap['selected'] ?? null) !== true
    || ($selectedHomepageMap['locales']['fa-IR'] ?? null) !== 'صفحه-اصلی'
    || ($selectedHomepageMap['locales']['en'] ?? null) !== 'english-home'
    || ($selectedHomepageMap['locales']['ar'] ?? null) !== 'الصفحة-الرئيسية') {
    throw new RuntimeException('The generated homepage map must use each verified locale-specific slug: ' . json_encode($selectedHomepageMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
$missingHomepageTranslationMap = cms_multilingual_homepage_map_payload(
    ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
    [['locale' => 'en', 'slug' => 'english-home']]
);
if (isset($missingHomepageTranslationMap['locales']['ar'])) {
    throw new RuntimeException('A locale without a verified homepage translation must not receive a fallback homepage slug.');
}
$noSelectedHomepageMap = cms_multilingual_homepage_map_payload(null, []);
if (($noSelectedHomepageMap['selected'] ?? null) !== false
    || ($noSelectedHomepageMap['locales'] ?? null) !== []) {
    throw new RuntimeException('No selected homepage must produce an explicit empty map.');
}
try {
    cms_multilingual_homepage_map_payload(
        ['public_id' => cms_content_json_new_id(1700000000000), 'slug' => 'صفحه-اصلی'],
        [['locale' => 'en', 'slug' => '../unsafe']]
    );
    throw new RuntimeException('Invalid homepage translation slugs must be rejected.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() === 'Invalid homepage translation slugs must be rejected.') throw $exception;
}

$homeSource = [
    'template_assets' => 'akampack-home',
    'sections' => [[
        'type' => 'html',
        'html' => '<link rel="stylesheet" href="/akampack/assets/typography.css?v=0.1.0"><link rel="stylesheet" href="/akampack/assets/site.css?v=0.1.0"><link rel="stylesheet" href="/akampack/assets/rtl.css?v=0.1.0"><section><h1>صفحه اصلی</h1></section>',
    ]],
];
$homeSegments = cms_multilingual_collect_segments($homeSource);
if (count($homeSegments) !== 1
    || ($homeSegments[0]['source'] ?? null) !== 'صفحه اصلی'
    || ($homeSegments[0]['path'] ?? null) !== '/sections/0/html/@text/0'
    || $homeSource['template_assets'] !== 'akampack-home') {
    throw new RuntimeException('Trusted Home asset markup must stay structural while visible HTML text is exposed for translation.');
}
$homeTranslated = $homeSource;
cms_multilingual_pointer_set($homeTranslated, $homeSegments[0]['path'], 'Home');
$homeHtml = cms_content_render_document($homeTranslated);
if (!str_contains($homeHtml, '<h1>Home</h1>')) {
    throw new RuntimeException('Translated Home HTML text was not applied to the visible heading.');
}
foreach (['/akampack/assets/typography.css?v=0.1.0', '/akampack/assets/site.css?v=0.1.0', '/akampack/assets/rtl.css?v=0.1.0', '<script src="/assets/site.js" defer></script>'] as $requiredAsset) {
    if (!str_contains($homeHtml, $requiredAsset)) {
        throw new RuntimeException('Translated Home output lost a trusted theme stylesheet or interaction script: ' . $requiredAsset);
    }
}

$sharedImportStart = strpos($serviceSource, 'function cms_multilingual_import_shared(');
$sharedImportBegin = $sharedImportStart === false ? false : strpos($serviceSource, '$pdo->beginTransaction();', $sharedImportStart);
$sharedImportLock = $sharedImportBegin === false ? false : strpos(
    $serviceSource,
    "SELECT 1 FROM mod_multilingual_languages\n             WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 FOR UPDATE",
    $sharedImportBegin
);
$sharedImportWrite = $sharedImportBegin === false ? false : strpos($serviceSource, '$upsert = $pdo->prepare(', $sharedImportBegin);
if ($sharedImportStart === false || $sharedImportBegin === false
    || $sharedImportLock === false || $sharedImportWrite === false
    || $sharedImportBegin > $sharedImportLock || $sharedImportLock > $sharedImportWrite
    || !str_contains(substr($serviceSource, $sharedImportLock, $sharedImportWrite - $sharedImportLock), '$lockEnabledLocale->fetchColumn() === false')) {
    throw new RuntimeException('Shared translation import must lock and recheck the active target locale inside its write transaction before persisting translations.');
}

if (!str_contains($serviceSource, '$sourceArchiveTotal = (int) $sourceArchiveCount->fetchColumn();')
    || !str_contains($serviceSource, 'if ($archiveCategoryId > 0 && $sourceArchiveTotal < 1) $archiveSourceValid = false;')
    || !str_contains($serviceSource, '$targetCategoryTotal = (int) $targetCount->fetchColumn();')
    || !str_contains($serviceSource, '$targetCategoryTotal < 1')) {
    throw new RuntimeException('Category language switchers must not link to empty or ungenerated source/translated archives.');
}

$publicCss = file_get_contents(dirname(__DIR__) . '/assets/public.css');
if (!is_string($publicCss) || !str_contains($publicCss, '.public-language-switcher a[aria-current="page"]')) {
    throw new RuntimeException('The current language must have a visible active state in the public switcher.');
}

$switcherSource = $serviceSource;
if (substr_count($switcherSource, 'aria-current="page"') < 4
    || !str_contains($switcherSource, '$locale === \'fa-IR\' ? \' aria-current="page"\' : \'\'')
    || !str_contains($switcherSource, '$isCurrentLocale ? \' aria-current="page"\' : \'\'')
    || !str_contains($switcherSource, '(string) $alternate[\'locale\'] === $locale ? \' aria-current="page"\' : \'\'') ) {
    throw new RuntimeException('The active locale must be marked in page and archive language switchers.');
}

$serviceSource = file_get_contents(dirname(__DIR__) . '/modules/multilingual/translation_service.php');
if (!is_string($serviceSource)
    || !str_contains($serviceSource, 'function cms_multilingual_queue_missing_source_html(PDO $pdo): int')
    || !str_contains($serviceSource, "LEFT JOIN mod_multilingual_source_outputs o")
    || !str_contains($serviceSource, "VALUES ('entry', :target_key, 'fa-IR', 'source-html-backfill', 'pending')")
    || !str_contains($serviceSource, "VALUES ('site', 'source-chrome', 'fa-IR', 'source-html-backfill', 'pending')")) {
    throw new RuntimeException('Persian HTML backfill must use a bounded source-only reconciliation and queue missing page and homepage artifacts.');
}
$publishedHtaccess = file_get_contents(dirname(__DIR__) . '/published/.htaccess');
if (!is_string($publishedHtaccess)
    || !str_contains($publishedHtaccess, 'env=!CMS_STATIC_FALLBACK')
    || !str_contains($publishedHtaccess, 'Header always set Cache-Control "no-store" env=CMS_STATIC_FALLBACK')
    || substr_count($publishedHtaccess, 'E=CMS_STATIC_FALLBACK:1') < 6) {
    throw new RuntimeException('Only existing published HTML may receive a positive browser cache lifetime; missing-file PHP fallbacks must be no-store.');
}
$workerSource = file_get_contents(dirname(__DIR__) . '/bin/multilingual-worker.php');
$publishedHtaccess = file_get_contents(dirname(__DIR__) . '/published/.htaccess');
if (!is_string($workerSource)
    || !str_contains($workerSource, 'cms_multilingual_queue_missing_source_html($pdo)')
    || strpos($workerSource, 'cms_multilingual_queue_missing_source_html($pdo)') > strpos($workerSource, '$buildResult = $buildService($pdo, $limit)')
    || !str_contains($workerSource, '$reconciledJobs')
    || !is_string($publishedHtaccess)
    || !str_contains($publishedHtaccess, 'Header always set Cache-Control "public, max-age=300, stale-while-revalidate=60"')
    || !str_contains($publishedHtaccess, 'RewriteCond %{REQUEST_FILENAME} !-f')
    || !str_contains($publishedHtaccess, '../static.php?locale=fa-IR&type=page&slug=$1')) {
    throw new RuntimeException('The multilingual worker must backfill missing Persian HTML before processing and published HTML must be cacheable with a guarded missing-file fallback.');
}

echo "Multilingual translation tests passed.\n";
