<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/installation_preflight.php';
require_once dirname(__DIR__) . '/app/media_repository.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Media storage test failed: ' . $message);
    }
};
$throws = static function (callable $callback): bool {
    try {
        $callback();
        return false;
    } catch (InvalidArgumentException) {
        return true;
    }
};

$assert(cms_media_ini_size_bytes('8M') === 8 * 1024 * 1024, 'PHP INI megabyte upload limits are converted exactly');
$assert(cms_media_ini_size_bytes('128M') === 128 * 1024 * 1024, 'larger PHP INI megabyte limits are converted exactly');
$assert(cms_media_ini_size_bytes('1G') === 1024 * 1024 * 1024, 'gigabyte PHP INI limits are not misread as megabytes');
$assert(cms_media_ini_size_bytes('4096') === 4096, 'byte-valued PHP INI limits remain byte-valued');
$assert(cms_media_ini_size_bytes('0') === PHP_INT_MAX && cms_media_ini_size_bytes('-1') === PHP_INT_MAX, 'unlimited PHP INI upload limits remain unlimited');
$assert(cms_media_original_name('folder\\photo.png') === 'photo.png', 'Windows path components are removed from display names');
$assert(cms_media_original_name('../photo.png') === 'photo.png', 'Unix path components are removed from display names');
$assert($throws(static fn () => cms_media_original_name('')), 'empty client filenames are rejected');
$assert($throws(static fn () => cms_media_original_name("bad\0name.png")), 'NUL characters are rejected in client filenames');
$assert($throws(static fn () => cms_media_original_name("bad\nname.png")), 'control characters are rejected in client filenames');
$assert(cms_media_public_id_is_valid('01J8Z8G4H2Q7M5R6S9T0V1W2X3'), '26-character Crockford ULIDs are accepted');
$assert(!cms_media_public_id_is_valid('../file'), 'path strings are rejected as media identifiers');
$mediaStat = ['mtime' => 1000, 'ctime' => 1001, 'ino' => 12345, 'dev' => 99];
$mediaItem = ['content_sha256' => str_repeat('a', 64), 'file_size' => 4096];
$mediaEtag = cms_media_http_etag($mediaItem, $mediaStat);
$assert(preg_match('/\\A"[a-f0-9]{64}"\\z/D', $mediaEtag) === 1,
    'media ETag is a strong SHA-256 validator');
$assert(cms_media_http_etag(['content_sha256' => str_repeat('b', 64), 'file_size' => 4096], $mediaStat) !== $mediaEtag,
    'media content digest changes the HTTP validator even when filename and size stay the same');
$assert(cms_media_http_etag($mediaItem, ['mtime' => 1002, 'ctime' => 1001, 'ino' => 12345, 'dev' => 99]) !== $mediaEtag,
    'filesystem replacement metadata also invalidates the media validator');
$assert($throws(static fn () => cms_media_http_etag(['content_sha256' => 'bad', 'file_size' => 4096], $mediaStat)),
    'invalid stored media digests cannot produce cache validators');
$assert(strlen(cms_media_new_public_id()) === 26, 'media identifier generator returns 26 characters');
$assert(preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', cms_media_new_public_id()) === 1, 'generated identifier uses the canonical alphabet');

$transferSchemaPdo = new PDO('sqlite::memory:');
$transferSchemaPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$transferSchemaPdo->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, public_id TEXT, stored_name TEXT, original_name TEXT, mime_type TEXT, file_size INTEGER)');
$assert(cms_media_repository_transfer_has_digest_column($transferSchemaPdo) === false, 'portable media export detects installations before migration 022 without querying the missing digest column');
$transferSchemaPdo->exec('ALTER TABLE media_items ADD COLUMN content_sha256 CHAR(64) NULL DEFAULT NULL');
$assert(cms_media_repository_transfer_has_digest_column($transferSchemaPdo) === true, 'portable media export detects the optional digest column after migration 022');

$assert(cms_media_alt_text_validate('  توضیح تصویر  ') === 'توضیح تصویر', 'alternative text is trimmed');
$assert(cms_media_alt_text_validate(str_repeat('x', 500)) === str_repeat('x', 500), '500-byte alternative text is accepted');
$assert($throws(static fn () => cms_media_alt_text_validate(str_repeat('x', 501))), 'alternative text above 500 bytes is rejected');
$assert($throws(static fn () => cms_media_alt_text_validate("bad\0text")), 'control characters are rejected from alternative text');

$root = dirname(__DIR__);
$storage = file_get_contents($root . '/app/media_storage.php');
$repository = file_get_contents($root . '/app/media_repository.php');
$contentRepository = file_get_contents($root . '/app/content_repository.php');
$page = file_get_contents($root . '/admin/media.php');
$mediaIntegrityPage = file_get_contents($root . '/admin/media-integrity.php');
$dashboard = file_get_contents($root . '/admin/index.php');
$adminLayout = file_get_contents($root . '/admin/layout-start.php');
$publicRoute = file_get_contents($root . '/media.php');
$pickerRoute = file_get_contents($root . '/admin/media-picker.php');
$iconPickerRoute = file_get_contents($root . '/admin/icon-picker.php');
$builder = file_get_contents($root . '/admin/assets/builder.js');
$builderPage = file_get_contents($root . '/admin/content-edit.php');
$builderCss = file_get_contents($root . '/admin/assets/builder.css');
$mediaCss = file_get_contents($root . '/admin/assets/media.css');
$mediaJs = file_get_contents($root . '/admin/assets/media.js');
$renderer = file_get_contents($root . '/app/content_renderer.php');
$audit = file_get_contents($root . '/app/security_audit.php');
foreach (['storage', 'repository', 'contentRepository', 'page', 'dashboard', 'adminLayout', 'publicRoute', 'pickerRoute', 'iconPickerRoute', 'builder', 'builderPage', 'builderCss', 'mediaCss', 'mediaJs', 'renderer', 'audit'] as $sourceName) {
    if (is_string($$sourceName)) $$sourceName = str_replace("\r\n", "\n", $$sourceName);
}
$dropMigration = file_get_contents($root . '/database/migrations/014_remove_media_visibility.sql');

$assert(is_string($mediaIntegrityPage)
    && str_contains($mediaIntegrityPage, "SELECT public_id, stored_name, content_sha256, mime_type, file_size")
    && str_contains($mediaIntegrityPage, "hash_file('sha256', \$file)")
    && str_contains($mediaIntegrityPage, "cms_require_permission('settings.manage')")
    && str_contains($mediaIntegrityPage, "Cache-Control: no-store")
    && !str_contains($mediaIntegrityPage, "UPDATE media_items")
    && str_contains($mediaIntegrityPage, '$byteBudget = 536870912')
    && str_contains($mediaIntegrityPage, '$actualSize > ($byteBudget - $report[\'bytes_processed\'])')
    && str_contains($mediaIntegrityPage, "'skipped' => 0")
    && !str_contains($mediaIntegrityPage, "file_put_contents("),
    'admin media integrity report is permission-protected, read-only, and compares stored SHA-256 with actual media bytes');
$assert(is_string($storage) && str_contains($storage, 'is_uploaded_file($file[\'tmp_name\'])'), 'upload validation requires an actual HTTP upload');
$assert(str_contains($storage, '$validated = cms_media_validate_upload($upload)'), 'storage revalidates the original HTTP upload');
$assert(str_contains($storage, 'new finfo(FILEINFO_MIME_TYPE)'), 'server-side MIME detection is used');
$assert(str_contains($storage, "'image/jpeg' => 'jpg'") && str_contains($storage, "'image/png' => 'png'") && str_contains($storage, "'image/webp' => 'webp'") && str_contains($storage, "'video/mp4' => 'mp4'") && str_contains($storage, "'video/webm' => 'webm'"), 'only JPEG PNG WebP MP4 and WebM media are accepted');
$assert(str_contains($storage, 'CMS_MEDIA_MAX_VIDEO_BYTES = 104_857_600'), 'video uploads are capped at one hundred MiB');
$assert(str_contains($storage, 'CMS_MEDIA_MAX_BATCH_BYTES = 524_288_000'), 'mixed media upload batches are capped at 500 MiB');
$assert(str_contains($storage, "substr(\$signature, 4, 4) === 'ftyp'") && str_contains($storage, 'str_starts_with($signature'), 'video containers are checked using their binary signatures');
$assert(str_contains($storage, 'CMS_MEDIA_MAX_BYTES = 10_485_760') && str_contains($storage, 'width = null') && str_contains($storage, 'height = null'), 'video records retain nullable image dimensions and a separate image size cap');
$assert(str_contains($storage, "'width' => \$validated['width'] === null ? null") && str_contains($storage, "'height' => \$validated['height'] === null ? null"), 'stored video metadata preserves nullable image dimensions');
$assert(str_contains($storage, 'CMS_MEDIA_MAX_BYTES = 10_485_760'), 'upload size is capped at ten MiB');
$assert(str_contains($storage, "hash_file('sha256', \$destination)") && str_contains($storage, "'content_sha256' => \$contentSha256"), 'new media upload calculates and returns SHA-256 from the verified stored file');
$assert(str_contains($storage, "if (is_file(\$staging) && !is_link(\$staging)) @unlink(\$staging)"), 'successful media upload removes its private staging copy');
$assert(str_contains($repository, '(public_id, stored_name, content_sha256, original_name') && str_contains($repository, "'content_sha256' => \$stored['content_sha256']"), 'new media database records persist the verified digest');
$assert(substr_count($repository, "'content_sha256' => \$hash") === 1 && str_contains($repository, "'content_sha256' => \$finalHash"), 'both legacy media import paths persist hashes calculated from verified source files');

$assert(str_contains($storage, 'CMS_MEDIA_MAX_PIXELS = 40_000_000'), 'image pixel count is bounded');
$assert(str_contains($storage, '$storedName = $candidate') && str_contains($storage, '$candidate = $base . \'-\' . $suffix . \'.\' . $extension'), 'public stored filenames preserve the original basename and add numeric suffixes only on collision');
$assert(str_contains($storage, '@chmod($publicStaging, 0644)'), 'public media files use readable static-file permissions');
$assert(str_contains($storage, '@chmod($directory, 0700)'), 'media storage directory retains owner-only filesystem permissions');
$assert(str_contains($storage, "'temporary' => \$temporary"), 'uploads use a protected staging directory');
$assert(str_contains($repository, 'A failed commit may have reached the server'), 'ambiguous database commits preserve the uploaded file');
$assert(str_contains($repository, 'cms_media_delete_stored_file'), 'failed inserts compensate by removing the staged media file');
$createStart = strpos($repository, 'function cms_media_repository_create');
$createEnd = strpos($repository, '/** Fetch one media record', $createStart === false ? 0 : $createStart);
$createSource = $createStart !== false && $createEnd !== false ? substr($repository, $createStart, $createEnd - $createStart) : '';
$assert($createSource !== '' && strpos($createSource, 'try {') < strpos($createSource, '$publicId = cms_media_new_public_id();') && strpos($createSource, '$publicId = cms_media_new_public_id();') < strpos($createSource, 'catch (Throwable $exception)'), 'public ID generation is covered by file compensation on entropy failure');
$assert(str_contains($repository, 'function cms_media_repository_create') && !str_contains($repository, 'visibility'), 'media records no longer store or query access visibility');
$assert(str_contains($repository, 'function cms_media_repository_backfill_content_sha256') && str_contains($repository, 'LIMIT :limit') && str_contains($repository, '$byteBudget = 52_428_800'), 'legacy media digest backfill is resumable and bounded by row count and total bytes');
$assert(str_contains($repository, 'content_sha256 IS NULL') && str_contains($repository, 'AND content_sha256 IS NULL') && str_contains($repository, 'cms_media_resolve_stored_file($storedName)'), 'legacy digest backfill hashes only unresolved verified media and uses conditional updates');
$assert(str_contains($repository, 'function cms_media_repository_filters(mixed $search, mixed $mimeType)') && str_contains($repository, "'video/mp4'") && str_contains($repository, "'video/webm'"), 'media filters accept image and video MIME types');
$assert(str_contains($repository, "mime_type LIKE 'video/%'") && str_contains($repository, "mime_type LIKE 'image/%'"), 'media library supports image-only and video-only category filters');
$assert(!str_contains($repository, 'cms_media_repository_update_visibility'), 'media visibility mutation function is removed');
$assert(str_contains($page, "cms_require_permission('media.manage')") && str_contains($page, 'cms_csrf_valid')
    && str_contains($page, 'cms_current_user()')
    && str_contains($page, 'نشست مدیریت منقضی شده است')
    && str_contains($page, "cms_user_has_permission((int) \$actor['id'], 'media.manage')"),
    'media management remains authenticated and CSRF protected while AJAX requests receive JSON for expired sessions and denied permissions');
$createBegin = strpos($repository, 'function cms_media_repository_create(');
$createTransaction = strpos($repository, '$pdo->beginTransaction();', $createBegin);
$createGuard = strpos($repository, "cms_authorization_lock_permission(\$pdo, \$authorId, 'media.manage')", $createBegin);
$createInsert = strpos($repository, 'INSERT INTO media_items', $createBegin);
$assert(is_int($createBegin) && is_int($createTransaction) && is_int($createGuard) && is_int($createInsert)
    && $createBegin < $createTransaction && $createTransaction < $createGuard && $createGuard < $createInsert,
    'media uploads lock and revalidate the uploader permission after opening the SQL transaction and before insert');
$deleteBegin = strpos($repository, 'function cms_media_repository_delete(');
$deleteTransaction = strpos($repository, '$pdo->beginTransaction();', $deleteBegin);
$deleteGuard = strpos($repository, "cms_authorization_lock_permission(\$pdo, \$actorId, 'media.manage')", $deleteBegin);
$deleteWrite = strpos($repository, 'DELETE FROM media_items', $deleteBegin);
$assert(str_contains($repository, 'function cms_media_repository_delete(PDO $pdo, int $actorId, string $publicId)')
    && is_int($deleteBegin) && is_int($deleteTransaction) && is_int($deleteGuard) && is_int($deleteWrite)
    && $deleteBegin < $deleteTransaction && $deleteTransaction < $deleteGuard && $deleteGuard < $deleteWrite,
    'media deletion requires the actor id and revalidates permission inside its own transaction before delete');
$referenceLockBegin = strpos($repository, 'function cms_media_repository_lock_references(');
$referenceLockEnd = strpos($repository, "\nfunction ", $referenceLockBegin === false ? 0 : $referenceLockBegin + 10);
$referenceLockSource = $referenceLockBegin !== false && $referenceLockEnd !== false
    ? substr($repository, $referenceLockBegin, $referenceLockEnd - $referenceLockBegin) : '';
$assert($referenceLockSource !== ''
    && str_contains($referenceLockSource, "if (\$driver === 'mysql')")
    && str_contains($referenceLockSource, "\$menuSql .= ' FOR UPDATE'")
    && str_contains($referenceLockSource, "\$footerSql .= ' FOR UPDATE'")
    && str_contains($referenceLockSource, "in_array(\$driver, ['mysql', 'sqlite'], true)")
    && str_contains($referenceLockSource, 'SELECT custom_html FROM site_menus ORDER BY id ASC')
    && str_contains($referenceLockSource, 'SELECT footer_html FROM site_settings WHERE id = 1')
    && str_contains($referenceLockSource, '$containsReference($menuHtml)')
    && str_contains($referenceLockSource, '$containsReference($footerHtml)')
    && str_contains($referenceLockSource, 'این رسانه در HTML سفارشی یکی از منوها استفاده شده است')
    && str_contains($referenceLockSource, 'این رسانه در HTML سفارشی فوتر استفاده شده است'),
    'media deletion locks and identifies custom menu and footer HTML references before removing a media record');
$assert(str_contains($page, 'cms_media_repository_delete($pdo, (int) $actor[\'id\'], $id)'),
    'media delete route passes the authenticated actor id to the repository');


$altBegin = strpos($page, "if (\$action === 'update_alt')");
$altTransaction = strpos($page, '$pdo->beginTransaction();', $altBegin);
$altGuard = strpos($page, "cms_authorization_lock_permission(\$pdo, (int) \$actor['id'], 'media.manage')", $altBegin);
$altWrite = strpos($page, 'cms_media_repository_update_alt(', $altBegin);
$altCommit = strpos($page, '$pdo->commit();', $altBegin);
$assert(is_int($altBegin) && is_int($altTransaction) && is_int($altGuard) && is_int($altWrite) && is_int($altCommit)
    && $altBegin < $altTransaction && $altTransaction < $altGuard && $altGuard < $altWrite && $altWrite < $altCommit,
    'media alternative-text updates revalidate permission inside a transaction before writing');
$assert(str_contains($page, "throw new RuntimeException('Media-management permission was revoked.')"),
    'media alternative-text updates abort after permission revocation');
$assert(substr_count($page, '$pdo->rollBack();') >= 2,
    'media management rolls back open transactions on both validation and unexpected failures');

$assert(str_contains($page, 'name="media_files[]"') && str_contains($page, 'multiple') && str_contains($page, 'video/mp4') && str_contains($page, 'video/webm'), 'media form supports batch image and video upload');
$assert(str_contains($page, '<video src=') && str_contains($page, "str_starts_with((string) \$item['mime_type'], 'video/')"), 'media library previews uploaded videos with native playback controls');
$assert(str_contains($page, 'placeholder="نام تصویر (متن جایگزین)"') && str_contains($page, 'name="alt_text"'), 'each image has an editable alternative text field');
$assert(!str_contains($page, 'visibility') && str_contains($page, "pathinfo((string) \$item['original_name'], PATHINFO_FILENAME)"), 'gallery has no public/private controls and uses original names only to seed editable ALT text');
$assert(str_contains($page, 'cms_media_public_url($item)'), 'gallery images use direct readable public media URLs');
$assert(is_string($dashboard) && is_string($adminLayout) && str_contains($adminLayout, "'/admin/media.php'"), 'shared admin navigation keeps the media route connected');
$assert(str_contains($audit, "'media_upload_success'"), 'media upload audit event remains available');

$normalizedFilters = cms_media_repository_filters('  landscape  ', 'image/webp');
$assert($normalizedFilters === ['search' => 'landscape', 'mime_type' => 'image/webp'], 'media filters are trimmed and normalized');
$assert($throws(static fn () => cms_media_repository_filters(str_repeat('x', 201), '')), 'search text above 200 bytes is rejected');
$assert($throws(static fn () => cms_media_repository_filters('bad' . chr(0) . 'query', '')), 'invalid UTF-8/control search input is rejected');
$assert($throws(static fn () => cms_media_repository_filters('', 'application/pdf')), 'unsupported media MIME filters are rejected');
$searchWhere = cms_media_repository_where(['search' => 'a%_b', 'mime_type' => 'image/png']);
$assert(str_contains($searchWhere['sql'], 'INSTR(original_name, :search_name) > 0 OR INSTR(alt_text, :search_alt) > 0'), 'search matches stored names and alternative text using bound parameters');
$assert(str_contains($searchWhere['sql'], 'mime_type = :mime_type') && $searchWhere['parameters']['mime_type'] === 'image/png', 'MIME filtering uses an allow-listed bound parameter');
$assert($searchWhere['parameters']['search_name'] === 'a%_b' && $searchWhere['parameters']['search_alt'] === 'a%_b' && !str_contains($searchWhere['sql'], 'a%_b'), 'user search text never enters SQL syntax');
$assert(str_contains($repository, 'function cms_media_repository_count') && str_contains($repository, 'LIMIT :limit OFFSET :offset'), 'filtered results have bounded pagination');
$assert(str_contains($repository, 'function cms_media_repository_lock_references') && str_contains($repository, 'cms_content_json_load') === false && str_contains($repository, 'cms_content_json_read_path') && str_contains($repository, 'cms_content_json_validate_document'), 'media deletion must verify current content JSON and every retained revision before unlinking');
$lockContentBegin = strpos($repository, 'function cms_media_repository_lock_content_references(');
$lockContentEnd = strpos($repository, "\nfunction ", $lockContentBegin === false ? 0 : $lockContentBegin + 10);
$lockContentSource = $lockContentBegin !== false && $lockContentEnd !== false
    ? substr($repository, $lockContentBegin, $lockContentEnd - $lockContentBegin) : '';
$normalizerBegin = strpos($repository, 'function cms_media_repository_normalize_reference_value(');
$normalizerEnd = strpos($repository, "\nfunction ", $normalizerBegin === false ? 0 : $normalizerBegin + 10);
$normalizerSource = $normalizerBegin !== false && $normalizerEnd !== false
    ? substr($repository, $normalizerBegin, $normalizerEnd - $normalizerBegin) : '';
$lockNormalizePosition = strpos($lockContentSource, 'cms_media_repository_normalize_reference_value($value)');
$lockRoutePosition = strpos($lockContentSource, '$isLocalMediaRoute = preg_match(');
$lockIdMatchPosition = strpos($lockContentSource, '$normalized, $matches');
$assert($normalizerSource !== ''
    && str_contains($normalizerSource, 'html_entity_decode($value')
    && str_contains($normalizerSource, 'rawurldecode($normalized)')
    && str_contains($normalizerSource, '$pass < 3')
    && is_int($lockNormalizePosition) && is_int($lockRoutePosition) && is_int($lockIdMatchPosition)
    && $lockNormalizePosition < $lockRoutePosition && $lockRoutePosition < $lockIdMatchPosition
    && str_contains($lockContentSource, "preg_match_all('~[?&]id=")
    && str_contains($lockContentSource, "str_contains(\$normalized, '/media/')"),
    'content writes call the shared HTML and percent-decoding normalizer before matching media references');
$testMediaId = '01J8Z8G4H2Q7M5R6S9T0V1W2X3';
$assert(cms_media_repository_normalize_reference_value('/media.php?id=' . $testMediaId . '&amp;download=1')
    === '/media.php?id=' . $testMediaId . '&download=1', 'HTML-encoded query separators normalize before media ID extraction');
$assert(cms_media_repository_normalize_reference_value('%252Fmedia.php%253Fid%253D' . $testMediaId)
    === '/media.php?id=' . $testMediaId, 'double-encoded media.php routes and query parameters normalize');
$assert(cms_media_repository_normalize_reference_value('%25252Fmedia%25252Fphoto.webp')
    === '/media/photo.webp', 'deeply encoded public media paths normalize within the three-pass decoding limit');
$assert(str_contains($repository, 'function cms_media_repository_lock_item') && str_contains($repository, 'function cms_media_repository_lock_content_references') && str_contains($repository, 'FOR UPDATE') && str_contains($repository, 'UPDATE media_items SET alt_text = alt_text'), 'content writes and media deletion must serialize through the same MySQL or SQLite media-row lock');
$assert(str_contains($repository, "\$_SERVER['HTTP_HOST']") && str_contains($repository, 'preg_quote($requestHost'), 'same-origin absolute media.php URLs must be included in row locking while unrelated external media.php URLs remain external');

$assert(str_contains($repository, 'html_entity_decode($value') && str_contains($repository, 'rawurldecode($normalized)')
    && str_contains($repository, 'parse_str($queryString, $parameters)'), 'media deletion detects percent-encoded public paths and media.php IDs in any query parameter order');$assert(str_contains($contentRepository, 'cms_media_repository_lock_content_references($pdo, $content)') && str_contains($contentRepository, 'previous_source') && str_contains($contentRepository, 'next_source'), 'content create and update must lock media referenced by new content and the previous revision before writing JSON');
$assert(str_contains($repository, 'cms_media_repository_release_content_locks($contentLocks)') && str_contains($repository, 'cms_media_delete_stored_file((string) $item[\'stored_name\'])'), 'media deletion must retain shared content locks until after the physical media file is removed');
$assert(str_contains($repository, 'A content source is being edited; retry media deletion later.') && str_contains($repository, 'این رسانه در محتوای فعلی یا نسخه‌های قبلی استفاده شده است'), 'media deletion must fail closed on active content edits and block files still referenced by content');
$assert(str_contains($repository, '$currentRevisionMatches !== 1') && str_contains($repository, 'The current immutable content revision cannot be verified'), 'media deletion must refuse to proceed when the current immutable revision cannot be matched to the live source');
$assert(str_contains($page, 'class="media-filters"') && str_contains($page, 'name="q"') && str_contains($page, 'name="type"') && str_contains($page, 'cms_media_repository_filters($searchInput, $mimeTypeInput)'), 'media gallery exposes validated filename/alt search and image/video filters');
$assert(str_contains($page, 'cms_media_repository_list($pdo, $page, 48, $filters)') && str_contains($page, 'class="pagination"') && str_contains($page, '$pageUrl') && str_contains($page, '$query[\'q\']') && str_contains($page, '$query[\'type\']'), 'media gallery applies active filters to results and preserves them across pagination');
$assert(str_contains($page, 'post_max_size') && str_contains($page, "cms_media_ini_size_bytes(ini_get('post_max_size'))") && str_contains($page, 'UPLOAD_ERR_INI_SIZE') && str_contains($page, 'UPLOAD_ERR_NO_TMP_DIR'), 'upload page parses the exact PHP request-size unit and explains individual upload errors');
$assert(str_contains($page, '$effectiveFileCount > 0') && str_contains($page, 'بارگذاری فایل در PHP روی این هاست غیرفعال است.')
    && str_contains($page, '$publicMediaExists') && str_contains($page, 'is_writable(dirname($publicMediaDirectory))'), 'media upload UI reflects the host file count and distinguishes an absent-but-creatable public folder from a blocked folder');
$assert(str_contains($mediaJs, 'extensionTypes[extension]'), 'client upload validation accepts known file extensions when the browser omits MIME type');
$assert(substr_count($mediaJs, "replace(/\\s+/g") === 3 && !str_contains($mediaJs, 'replace(/\\\\s+/g'), 'media save diagnostics normalize actual whitespace rather than literal backslash-s text');
$assert(str_contains($page, '$totalPages') && str_contains($page, '$pageUrl') && str_contains($page, '$totalItems = cms_media_repository_count($pdo, $filters)'), 'media gallery page count is calculated from filtered results');
$assert(str_contains($page, 'number_format($totalItems)'), 'media library displays the matching result count');

$assert(str_contains($publicRoute, 'cms_media_repository_find') && str_contains($publicRoute, "'Content-Type: ' . \$item['mime_type']") && str_contains($publicRoute, "'video/mp4'") && str_contains($publicRoute, "'video/webm'"), 'public media route serves validated database images and videos');
$assert(str_contains($publicRoute, 'Accept-Ranges: bytes') && str_contains($publicRoute, 'HTTP_RANGE') && str_contains($publicRoute, 'Content-Range:'), 'video streaming supports bounded HTTP byte ranges');
$assert(str_contains($publicRoute, '$end = $size - 1') && str_contains($publicRoute, '$length = $size > 0 ? $end - $start + 1 : 0'), 'empty media files advertise a zero-byte response for GET and HEAD instead of an incorrect one-byte content length');
$assert(str_contains($publicRoute, "['GET', 'HEAD']") && strpos($publicRoute, "=== 'HEAD'") < strpos($publicRoute, "fopen(\$path, 'rb')"), 'public media route supports HEAD without opening or streaming the file body');
$assert(str_contains($publicRoute, 'HTTP_IF_NONE_MATCH') && str_contains($publicRoute, "http_response_code(304)") && str_contains($publicRoute, "'ETag: ' . \$etag"), 'public media route supports conditional requests with entity tags and 304 responses');
$assert(str_contains($publicRoute, 'HTTP_IF_RANGE') && str_contains($publicRoute, 'hash_equals($etag, $ifRange)'), 'byte ranges are honored only when If-Range matches the current entity tag');
$assert(str_contains($publicRoute, "str_contains(\$range, ',')") && str_contains($publicRoute, "http_response_code(416)") && str_contains($publicRoute, "'Content-Range: bytes */' . \$size"), 'malformed, multiple, empty and unsatisfiable byte ranges return 416 with the resource size');
$assert(str_contains($publicRoute, "\$matches[1] === ''") && str_contains($publicRoute, "\$matches[2] === ''") && str_contains($publicRoute, "\$start >= \$size"), 'suffix and open-ended ranges are bounded and checked against the actual file size');
$assert(str_contains($publicRoute, 'while ($remaining > 0 && !feof($handle))') && str_contains($publicRoute, 'min(1024 * 1024, $remaining)') && str_contains($publicRoute, 'connection_aborted()'), 'public media streaming uses bounded chunks and stops after client disconnect');
$assert(str_contains($publicRoute, "if (!is_array(\$info)") && str_contains($publicRoute, "!== 0100000") && str_contains($publicRoute, "http_response_code(404)"), 'missing, non-regular or size-mismatched media files fail closed with 404');

$assert(!str_contains($publicRoute, 'visibility'), 'public media route does not check visibility state');
$assert(str_contains($publicRoute, 'X-Content-Type-Options: nosniff'), 'public image response disables MIME sniffing');
$assert(str_contains($pickerRoute, "cms_user_has_permission((int) \$pickerActor['id'], 'content.manage')")
    && str_contains($pickerRoute, "cms_user_has_permission((int) \$pickerActor['id'], 'media.manage')"), 'media picker is available to content managers and media managers without granting either role the other permission');
$assert(str_contains($pickerRoute, "array_diff(\$queryKeys, ['page', 'mime_type', 'search'])") && str_contains($pickerRoute, "preg_match('//u', \$searchInput) !== 1"), 'media picker rejects unknown query parameters and malformed UTF-8 search input');
$assert(str_contains($pickerRoute, "!is_string(\$mimeTypeInput)") && str_contains($pickerRoute, "['', 'image', 'video']"), 'media picker accepts only scalar empty, image or video MIME filters');
$assert(str_contains($pickerRoute, "!is_string(\$searchInput)") && str_contains($pickerRoute, "!is_string(\$pageInput) && !is_int(\$pageInput)"), 'media picker rejects array-shaped search and page parameters');
$assert(str_contains($pickerRoute, "\$filters = ['search' => \$searchInput, 'mime_type' => \$mimeTypeInput !== '' ? \$mimeTypeInput : 'supported']"), 'unfiltered media picker requests are explicitly constrained to supported media types');

$assert(str_contains($pickerRoute, "preg_match('/[\\\\x00-\\\\x1F\\\\x7F]/', \$searchInput) === 1") && str_contains($pickerRoute, 'strlen($searchInput) > 200'), 'media picker rejects control characters and search values above the 200-byte limit');
$assert(str_contains($pickerRoute, '$searchInput = trim($searchInput)') && str_contains($pickerRoute, "'search' => \$searchInput") && str_contains($pickerRoute, "'mime_type' => \$mimeTypeInput !== '' ? \$mimeTypeInput : 'supported'"), 'media picker trims search text and passes normalized search and MIME filters to the repository');
$assert(str_contains($pickerRoute, "preg_match('/\\\\A[1-9][0-9]{0,5}\\\\z/D', (string) \$pageInput)") && str_contains($pickerRoute, '$page = min((int) $pageInput, 100000)'), 'media picker validates positive bounded page numbers before querying');

$assert(str_contains($pickerRoute, "header('Allow: GET')") && str_contains($pickerRoute, "!== 'GET'"), 'media picker is read-only');
$assert(strpos($pickerRoute, 'cms_admin_security_headers();') < strpos($pickerRoute, "header('Content-Type: application/json; charset=utf-8')") && strpos($pickerRoute, "header('Content-Type: application/json; charset=utf-8')") < strpos($pickerRoute, "if ((\$_SERVER['REQUEST_METHOD']"), 'picker security and JSON response headers are set before method and input validation');
$assert(str_contains($pickerRoute, "\$page = min(\$page, \$totalPages)") && str_contains($pickerRoute, "'page' => \$page") && str_contains($pickerRoute, "'total_pages' => \$totalPages"), 'picker clamps requested pages to the current filtered result set and reports consistent pagination metadata');
$assert(str_contains($pickerRoute, "http_response_code(500)") && str_contains($pickerRoute, "دریافت کتابخانه رسانه انجام نشد.") && str_contains($pickerRoute, 'JSON_THROW_ON_ERROR'), 'picker returns a generic JSON server error without exposing exception details');
$assert(str_contains($pickerRoute, "'type' => get_class($"."exception)") && str_contains($pickerRoute, "'message' => $"."exception->getMessage()") && str_contains($pickerRoute, "'file' => $"."exception->getFile()") && str_contains($pickerRoute, "'trace' => $"."exception->getTraceAsString()") && str_contains($pickerRoute, 'JSON_INVALID_UTF8_SUBSTITUTE'), 'media picker logs one structured diagnostic record with exception context and UTF-8-safe JSON encoding');

$assert(str_contains($pickerRoute, "header('Cache-Control: no-store, private')") && str_contains($pickerRoute, "header('Vary: Cookie')"), 'authenticated picker responses are not shared or cached');
 $assert(str_contains($pickerRoute, "'url' => cms_media_public_url(\$item)") && str_contains($pickerRoute, "'mime_type' => (string) \$item['mime_type']") && str_contains($repository, 'mp4|webm'), 'picker returns direct public URLs and preserves image/video media types');
$assert(str_contains($pickerRoute, "pathinfo((string) \$item['original_name'], PATHINFO_FILENAME)") && str_contains($pickerRoute, "trim((string) \$item['alt_text']) !== ''"), 'picker uses the registered filename as default image ALT while preserving a custom ALT');
$assert(str_contains($page, 'placeholder="نام تصویر (متن جایگزین)"') && str_contains($page, "pathinfo((string) \$item['original_name'], PATHINFO_FILENAME)"), 'media gallery displays an editable image name field with the original filename as its initial value');
$assert(str_contains($page, "\$hasImportStatus = isset(\$_GET['imported']) || isset(\$_GET['duplicates']) || isset(\$_GET['import_failed']) || isset(\$_GET['more'])") && str_contains($page, "isset(\$_GET['cursor']) && !\$hasImportStatus") && str_contains($page, 'نشانگر اسکن بدون وضعیت ادامه معتبر نیست.'), 'media page rejects an orphaned scan cursor unless an import status establishes a continuation context');
$assert(str_contains($pickerRoute, "'width' => \$item['width'] === null ? null") && str_contains($pickerRoute, "'height' => \$item['height'] === null ? null"), 'picker preserves nullable dimensions for video records');
$assert(!str_contains($pickerRoute, 'visibility') && !str_contains($pickerRoute, "'publish'"), 'picker has no visibility or publish operation');
$assert(str_contains($builderPage, 'data-media-picker-url='), 'content editor supplies the picker endpoint');
$assert(str_contains($builder, 'builder-media-dialog') && str_contains($builder, "credentials:'same-origin'"), 'builder opens an authenticated same-origin media dialog');
$assert(str_contains($iconPickerRoute, "cms_require_permission('content.manage')") && str_contains($iconPickerRoute, "glob($"."realDirectory . DIRECTORY_SEPARATOR . '*.svg'"), 'icon catalog is authenticated and reads only SVG files from the trusted icon directory');
$assert(str_contains($builderPage, 'data-icon-picker-url=') && str_contains($builder, 'builder-icon-dialog') && str_contains($builder, "target.closest('svg,i[class]") && str_contains($builder, 'iconPicker(vector,activeDoc,save)'), 'clicking an inline vector opens the dedicated Lucide icon picker');
$assert(str_contains($builder, 'activeTarget.replaceWith(replacement)') && str_contains($builder, 'iconPicker(vector,activeDoc,save)'), 'choosing an icon replaces only the clicked SVG in the active document and saves the section');
$assert(str_contains($builderCss, '.builder-icon-dialog') && str_contains($builderCss, '.builder-icon-list'), 'icon picker has a responsive searchable icon grid');
$assert(str_contains($builder, 'item.url') && str_contains($builder, 'item.alt_text'), 'selecting media fills its URL and alternative text');
$assert(str_contains($builder, 'انتخاب از کتابخانه رسانه') && str_contains($builder, 'URLSearchParams'), 'builder media picker loads paginated media records');
$assert(str_contains($builder, 'builder-media-search') && str_contains($builder, "params.set('search',activeSearch)") && str_contains($pickerRoute, "\$_GET['search']") && str_contains($pickerRoute, "\$_GET['mime_type']"), 'builder media picker supports server-side search and image/video MIME filters');
$assert(!str_contains($builder, 'item.visibility') && !str_contains($builder, 'privatePath') && !str_contains($builder, 'mediaCsrf'), 'builder has no media visibility or publish handling');
$assert(str_contains($builderCss, '.builder-media-dialog') && str_contains($builderCss, '.builder-media-list'), 'media picker dialog and grid retain responsive styles');
$assert(str_contains($builder, 'انتخاب چند تصویر') && str_contains($builder, 'تأیید انتخاب‌ها'), 'media picker supports explicit multi-image selection');
$assert(str_contains($builder, "mimeType:'video'") && str_contains($builder, "mimeType:'image'") && str_contains($builder, 'builder-media-preview'), 'builder can select video and image media independently');
$assert(!str_contains($builder, 'videoTools') && str_contains($builder, 'chooseVideoForSection') && str_contains($builder, 'chooseVideoPosterForSection') && str_contains($builder, "background.classList?.contains('cms-video-background')") && str_contains($builder, 'while(background&&background!==activeDoc.body)'), 'structured video/poster controls remain attached to their section and background clicks open the media picker');
$assert(str_contains($builder, 'convertBackgroundToVideo') && str_contains($builder, "mimeType:(isSlider||isInlineImage&&!allowVideo)?'image':''") && str_contains($builder, "element.matches('img,svg')") && str_contains($builder, 'isVideoElement'), 'inline images and SVG stay image-only unless video is explicitly allowed, while background media supports video conversion');
$assert(!str_contains($builder, 'convertImageToVideo') && str_contains($builder, "if(!['hero','image_text'].includes(section.type))return;") && str_contains($builder, "if(item.mime_type?.startsWith('video/'))") && str_contains($builder, "else if(item.mime_type?.startsWith('image/'))"), 'video selection is limited to supported structured section types and enforces video MIME');
$assert(str_contains($builder, "'video_url'") && str_contains($builder, "'video_poster'") && str_contains($renderer, "'video_poster'") && str_contains($renderer, ' poster="'), 'structured sections preserve separate video and poster fields through public rendering');
$assert(str_contains($builder, 'event.shiftKey') && str_contains($builder, 'selectedItems'), 'media picker supports shift-range and persistent multi-selection');
$assert(str_contains($builder, 'sliderSelector') && str_contains($builder, 'sliderImages'), 'HTML slider images are detected and can be replaced as a set');
$assert(str_contains($builder, 'scrollSnapshot') && str_contains($builder, 'preventScroll:true') && str_contains($builder, 'window.scrollTo'), 'media dialog restores the editor scroll position and focus');
$assert(str_contains($builderCss, '.builder-media-item.is-selected') && str_contains($builderCss, '.builder-media-confirm'), 'multi-selection state and confirmation are visibly styled');

$assert(str_contains($mediaCss, '.media-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));') && str_contains($mediaCss, '.media-preview{position:relative;width:100%;aspect-ratio:4/3;') && str_contains($mediaCss, '@media(max-width:760px){.media-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}'), 'media library uses its responsive four-column desktop and two-column mobile grid with consistent 4:3 previews');
$assert(str_contains($mediaCss, 'border:2px dashed'), 'upload target keeps its dashed outline');
$assert(str_contains($mediaJs, "readLimit('maxImageBytes'") && str_contains($mediaJs, "readLimit('maxBatchBytes'") && str_contains($page, 'data-max-image-bytes=') && str_contains($page, 'data-max-batch-bytes='), 'client upload validation uses actual PHP host limits instead of assuming local defaults');
$assert(str_contains($mediaJs, 'navigateAfterUpload(result)') && str_contains($mediaJs, "url.searchParams.set('uploaded'") && str_contains($page, 'media.js?v=media-upload-20261230-2'), 'successful uploads automatically reload the current media library with a fresh first-page view and scan script cache is versioned');
$assert(str_contains($mediaJs, 'do {') && str_contains($mediaJs, 'batches < 50') && str_contains($mediaJs, "url.searchParams.set('imported'") && str_contains($mediaJs, "url.searchParams.set('cursor'"), 'media scan automatically processes successive bounded batches and preserves a safe continuation cursor');
$assert(str_contains($mediaJs, "let cursorField = scanForm.querySelector('input[name=\"cursor\"]')") && str_contains($mediaJs, 'cursorField = document.createElement(\'input\')'), 'automatic media scan updates one cursor field across every batch without accumulating duplicate form inputs');
$assert(str_contains($page, '[0-9]{0,5}') && str_contains($page, '> 100000'), 'media scan summary accepts aggregate counts across automatic batches');
$assert(str_contains($mediaJs, 'dropzone.addEventListener(\'drop\''), 'gallery supports drag and drop');
$assert(str_contains($mediaJs, '10485760') && str_contains($mediaJs, '104857600') && !str_contains($mediaJs, 'URL.createObjectURL'), 'client checks file sizes without browser blob-image decoding; server validates image dimensions');
$assert(str_contains($iconPickerRoute, '$assetRoot . $iconRelativePath') && str_contains($iconPickerRoute, "'/assets' . \$iconRelativePath") && str_contains($iconPickerRoute, "\$themeRoot . \$iconRelativePath"), 'icon picker prefers the CMS assets fonts directory and falls back to the shared theme icon pack');
$assert(str_contains($renderer, "'video_url'") && str_contains($renderer, "'video_poster'") && str_contains($renderer, '<video src='), 'public content renderer outputs structured videos with independent posters');

$assert(!file_exists($root . '/admin/media-file.php'), 'obsolete private media delivery route is deleted');
$assert(!str_contains($audit, 'media_visibility_updated'), 'obsolete media visibility audit event is deleted');
$assert(str_contains($dropMigration, 'DROP COLUMN visibility'), 'database migration removes the obsolete visibility column');


$assert(str_contains($storage, "\$import = \$privateMedia . DIRECTORY_SEPARATOR . 'import'") && str_contains($storage, "'import' => \$import") && str_contains($storage, "'public_files' => \$publicReal"), 'private import and public media directories are kept separate');
$resolveStart = strpos($storage, 'function cms_media_resolve_stored_file');
$resolveEnd = strpos($storage, '/** Delete only a verified regular file', $resolveStart === false ? 0 : $resolveStart);
$resolveSource = $resolveStart !== false && $resolveEnd !== false ? substr($storage, $resolveStart, $resolveEnd - $resolveStart) : '';
$assert($resolveSource !== '' && str_contains($resolveSource, "lstat(\$path)") && str_contains($resolveSource, "=== 0100000") && str_contains($resolveSource, '!is_link($path)') && str_contains($resolveSource, 'dirname($resolved) === realpath($root)'), 'stored media resolution rejects symlinks, non-regular files and paths escaping their exact storage root');
$assert(str_contains($storage, 'foreach ([$privateMedia, $files, $temporary, $import] as $directory)') && str_contains($storage, 'if (is_link($directory))') && str_contains($storage, '$info = @lstat($directory)') && str_contains($storage, '$resolved = realpath($directory)'), 'private media directory setup refuses symlinked storage directories');
$assert(str_contains($storage, "is_link(\$public)") && str_contains($storage, '$sameAppRoot') && str_contains($storage, "PHP_OS_FAMILY === 'Windows'") && str_contains($storage, "is_link(\$protection)"), 'public media directory containment is case-insensitive on Windows and neither directory nor protection file may be symlinked');
$assert(str_contains($storage, 'Options -Indexes') && str_contains($storage, 'RemoveHandler .php .phtml') && str_contains($storage, 'Require all denied') && str_contains($storage, 'AddType video/mp4 .mp4'), 'public media directory disables listing, blocks executable handlers and defines safe image/video MIME types');
$assert(str_contains($storage, '$canonicalRules = static function (string $value): string')
    && str_contains($storage, "str_replace([\"\\r\\n\", \"\\r\"], \"\\n\", \$existingRules)")
    && str_contains($storage, "str_starts_with(\$line, '#')")
    && str_contains($storage, 'if ($canonicalRules($existingRules) !== $canonicalRules($rules))')
    && str_contains($storage, '$legacyRules = "Options -Indexes')
    && str_contains($storage, 'if ($canonicalRules($existingRules) !== $canonicalRules($legacyRules))')
    && str_contains($storage, 'rename($protection, $backupProtection)')
    && str_contains($storage, 'rename($temporaryProtection, $protection)'),
    'media storage canonicalizes comments, blank lines and whitespace, migrates only exact legacy directives, and preserves unknown custom rules');

$assert(str_contains($repository, 'function cms_media_repository_import_public_directory') && str_contains($repository, '$limit > 20'), 'public directory scan is bounded to batches of at most twenty');
$assert(str_contains($repository, "['jpg', 'jpeg', 'png', 'webp', 'mp4', 'webm']") && str_contains($repository, "video/webm"), 'public directory scan accepts only the supported image and video formats');
$assert(str_contains($repository, "hash_file('sha256', \$source)") && str_contains($repository, "'stored_name' => \$entry"), 'public directory scan verifies file integrity and retains the actual public filename');
$assert(str_contains($repository, "cms_authorization_lock_permission(\$pdo, \$actorId, 'media.manage')") && str_contains($repository, '$pdo->beginTransaction()'), 'public directory scan rechecks media permission inside a database transaction');
$importStart = strpos($repository, 'function cms_media_repository_import_public_directory');
$importEnd = strpos($repository, '/** Move legacy private hash-named media', $importStart === false ? 0 : $importStart);
$importSource = $importStart !== false && $importEnd !== false ? substr($repository, $importStart, $importEnd - $importStart) : '';
$assert(str_contains($importSource, 'SELECT public_id FROM media_items WHERE stored_name = :stored_name')
    && str_contains($importSource, 'INSERT INTO media_items')
    && !str_contains($importSource, 'unlink($source)')
    && !str_contains($importSource, 'rename($source'), 'public directory scan is idempotent and never moves or deletes source files');
$assert(str_contains($mediaJs, 'response.redirected') && str_contains($mediaJs, 'await response.text()')
    && str_contains($mediaJs, 'JSON.parse(responseText)') && str_contains($mediaJs, 'HTTP '),
    'media AJAX reports redirects and a bounded response excerpt instead of hiding invalid JSON diagnostics');
$assert(str_contains($page, "['upload', 'scan_import', 'update_alt', 'delete']") && str_contains($page, "cms_media_repository_import_public_directory(\$pdo"), 'authenticated media page exposes the public media directory scanner');
$assert(str_contains($page, 'akampack/media') && str_contains($page, 'اسکن پوشه مدیا'), 'media page identifies the public media folder and provides a scan action');
$assert(str_contains($page, 'نوشتن قوانین حفاظت رسانه ناموفق بود.')
    && str_contains($page, 'کپی امن فایل به پوشه عمومی رسانه ناموفق بود.')
    && str_contains($page, 'تنظیم مجوز فایل عمومی رسانه ناممکن است.')
    && str_contains($page, 'تنظیم مجوز فایل عمومی رسانه ناموفق است.')
    && str_contains($page, 'نوشتن قوانین حفاظت رسانه ناموفق بود.')
    && str_contains($page, 'ثبت امن فایل در پوشه عمومی رسانه ناموفق بود.')
    && str_contains($page, 'بارگذاری دستی به پوشه عمومی akampack/media دسترسی نوشتن ندارد.'), 'manual upload reports actionable public directory, copy, chmod and protection-file write failures');
$assert(str_contains($audit, "'media_directory_import'"), 'directory imports are recorded in the security audit allow-list');
$assert(str_contains($page, '$target = (int) $_GET[$key]') && str_contains($page, '$hasImportMore') && str_contains($page, 'name="cursor"') && str_contains($page, "cms_media_repository_import_public_directory(\$pdo, (int) \$actor['id'], 20, \$scanCursor)"), 'media import result and continuation cursor are wired through the authenticated form');
$publicImportStart = strpos($repository, 'function cms_media_repository_import_public_directory');
$publicImportEnd = strpos($repository, '/** Update only the accessible text field', $publicImportStart === false ? 0 : $publicImportStart);
$publicImportSource = $publicImportStart !== false && $publicImportEnd !== false ? substr($repository, $publicImportStart, $publicImportEnd - $publicImportStart) : '';

$assert(str_contains($repository, "string \$cursor = ''") && str_contains($repository, "strcmp(\$left['name'], \$right['name'])") && str_contains($repository, "strcmp(\$entry, \$after) <= 0") && str_contains($repository, "'next_cursor'") && str_contains($repository, "\$result['remaining'] === 0"), 'media directory scan resumes after the last processed filename and ends cleanly');
$assert(str_contains($publicImportSource, "\$limit < 1 || \$limit > 20") && str_contains($publicImportSource, "strlen(\$cursor) > 342") && str_contains($publicImportSource, "preg_match('/\\\\A[A-Za-z0-9_-]{1,342}\\\\z/D', \$cursor)"), 'media scan rejects zero, oversized batches and malformed or oversized cursor tokens');
$assert(str_contains($publicImportSource, "base64_decode(strtr(\$cursor, '-_', '+/') . \$padding, true)") && str_contains($publicImportSource, "strlen(\$decodedCursor) > 255") && str_contains($publicImportSource, "\$decodedCursor === '.' || \$decodedCursor === '..'") && str_contains($publicImportSource, "str_contains(\$decodedCursor, '/')") && str_contains($publicImportSource, "str_contains(\$decodedCursor, '\\\\')"), 'media scan strictly decodes cursor names and rejects traversal or path separators');
$assert(str_contains($publicImportSource, "\$result['next_cursor'] = rtrim(strtr(base64_encode(\$entry), '+/', '-_'), '=')") && strpos($publicImportSource, "\$result['next_cursor']") < strpos($publicImportSource, "cms_media_original_name(\$entry)") && str_contains($publicImportSource, "\$hasMore = count(\$entries) > \$limit"), 'scan advances its cursor for every selected regular entry, including unrelated or invalid files, and exposes continuation only when an extra entry exists');
$assert(str_contains($publicImportSource, "'remaining' => \$hasMore ? 1 : 0") && str_contains($publicImportSource, "if (\$result['remaining'] === 0)") && str_contains($publicImportSource, "\$result['next_cursor'] = null"), 'scan exposes continuation only when later eligible regular entries remain and clears the cursor at completion');
$assert(str_contains($publicImportSource, "opendir(\$publicRoot)") && str_contains($publicImportSource, "readdir(\$directory)") && !str_contains($publicImportSource, "scandir(\$publicRoot)") && str_contains($publicImportSource, "count(\$entries) > \$limit + 1") && str_contains($publicImportSource, "array_pop(\$entries)"), 'public media scan keeps a bounded sorted window instead of loading the full directory listing into memory');
$assert(str_contains($publicImportSource, "(\$after !== null && strcmp(\$entry, \$after) <= 0)") && str_contains($publicImportSource, "strcmp(\$left['name'], \$right['name'])") && str_contains($publicImportSource, "closedir(\$directory)"), 'bounded media scan preserves deterministic cursor ordering and always closes the directory handle');
$assert(str_contains($publicImportSource, "if (\$lookup->fetchColumn() !== false)") && substr_count($publicImportSource, "SELECT public_id FROM media_items WHERE stored_name = :stored_name OR content_sha256 = :content_sha256 LIMIT 1") === 1 && substr_count($publicImportSource, "\$lookup->execute(['stored_name' => \$entry, 'content_sha256' => \$finalHash])") === 3 && str_contains($publicImportSource, "\$pdo->beginTransaction()") && str_contains($publicImportSource, "\$pdo->rollBack()"), 'scan recognizes duplicates by public filename or verified SHA-256 digest before and inside the insert transaction');

$assert(str_contains($publicImportSource, "realpath(\$directories['public_files'])") && str_contains($publicImportSource, "lstat(\$source)") && str_contains($publicImportSource, "is_link(\$source)"), 'public directory scan rejects symlinks and non-regular files');
$assert(str_contains($publicImportSource, "strcmp(\$left['name'], \$right['name'])") && str_contains($publicImportSource, "strcmp(\$entry, \$after) <= 0") && str_contains($publicImportSource, "'next_cursor'"), 'public directory scan uses stable sorted cursor pagination');
$assert(str_contains($publicImportSource, "\$entries[] = ['name' => \$entry, 'info' => \$sourceInfo]") && str_contains($publicImportSource, "\$sourceInfo = \$candidate['info']") && str_contains($publicImportSource, "strcmp(\$left['name'], \$right['name'])"), 'each scanned filename retains its own lstat metadata through sorted pagination and import validation');
$assert(str_contains($publicImportSource, "\$entry = \$candidate['name']")
    && str_contains($publicImportSource, "\$source = \$publicRoot . DIRECTORY_SEPARATOR . \$entry")
    && strpos($publicImportSource, "\$source = \$publicRoot . DIRECTORY_SEPARATOR . \$entry") < strpos($publicImportSource, "\$sourceInfo = \$candidate['info']"), 'each selected media candidate resolves its own path before inspecting file size, MIME and content');
$assert(str_contains($publicImportSource, 'str_starts_with($signature, "\\x1A\\x45\\xDF\\xA3")')
    && str_contains($publicImportSource, "substr(\$signature, 4, 4) === 'ftyp'"), 'directory import validates MP4 and WebM binary signatures');
$assert(str_contains($publicImportSource, "if (!in_array(\$extension, ['jpg', 'jpeg', 'png', 'webp', 'mp4', 'webm'], true))")
    && str_contains($publicImportSource, 'continue;'), 'directory import quietly skips unrelated file extensions');
$assert(str_contains($publicImportSource, "hash_file('sha256', \$source)")
    && str_contains($publicImportSource, "\$finalInfo = @lstat(\$source)")
    && str_contains($publicImportSource, 'hash_equals($sourceHash, $finalHash)'), 'directory import refuses files replaced or modified during inspection');


$assert(str_contains($repository, "\$hasNextSource = array_key_exists('next_source', \$content)")
    && str_contains($repository, "str_starts_with(\$path, '$.next_source')")
    && str_contains($repository, 'if (!$referencedByNextSource) continue;'), 'stale references from the previous source can be replaced while retained references remain mandatory');
$assert(str_contains($repository, "\$idPaths[\$id][] = \$path . '.id'")
    && str_contains($repository, 'مسیر داده:'), 'missing media validation reports the exact content field path');


$sourceMediaExportStart = strpos($repository, 'function cms_media_repository_export_transfer_media_row');
$sourceMediaExportEnd = strpos($repository, '/** Export media referenced by its source-local public identifier', $sourceMediaExportStart === false ? 0 : $sourceMediaExportStart);
$sourceMediaExportSource = $sourceMediaExportStart !== false && $sourceMediaExportEnd !== false
    ? substr($repository, $sourceMediaExportStart, $sourceMediaExportEnd - $sourceMediaExportStart) : '';
$assert($sourceMediaExportSource !== '' && str_contains($sourceMediaExportSource, 'cms_media_resolve_stored_file($storedName)')
    && str_contains($sourceMediaExportSource, 'hash_update_stream($context, $handle)')
    && str_contains($sourceMediaExportSource, 'finfo(FILEINFO_MIME_TYPE)')
    && str_contains($sourceMediaExportSource, 'content_sha256'), 'source export verifies the actual media bytes, MIME, size and any stored digest');
$assert(!str_contains($sourceMediaExportSource, 'UPDATE media_items')
    && !str_contains($sourceMediaExportSource, 'copy(')
    && !str_contains($sourceMediaExportSource, 'rename(')
    && !str_contains($sourceMediaExportSource, 'unlink(')
    && !str_contains($sourceMediaExportSource, 'cms_media_repository_publicize_item'), 'source media export is read-only and does not migrate legacy media files');
$sourceUrlExportStart = strpos($repository, 'function cms_media_repository_export_transfer_media_from_url');
$sourceUrlExportEnd = strpos($repository, '/** Fetch one media record', $sourceUrlExportStart === false ? 0 : $sourceUrlExportStart);
$sourceUrlExportSource = $sourceUrlExportStart !== false && $sourceUrlExportEnd !== false
    ? substr($repository, $sourceUrlExportStart, $sourceUrlExportEnd - $sourceUrlExportStart) : '';
$assert($sourceUrlExportSource !== '' && str_contains($sourceUrlExportSource, 'media.external_not_portable')
    && str_contains($sourceUrlExportSource, 'WHERE stored_name = :stored_name')
    && str_contains($sourceUrlExportSource, 'cms_media_repository_export_transfer_media($pdo, $match[1]'), 'source media URL resolver accepts only local registered media and rejects external URLs');

$transferResolverStart = strpos($repository, 'function cms_media_repository_resolve_transfer_media');
$transferResolverEnd = strpos($repository, '/** Fetch one media record', $transferResolverStart === false ? 0 : $transferResolverStart);
$transferResolverSource = $transferResolverStart !== false && $transferResolverEnd !== false
    ? substr($repository, $transferResolverStart, $transferResolverEnd - $transferResolverStart) : '';
$assert($transferResolverSource !== '' && str_contains($transferResolverSource, 'WHERE content_sha256 = :sha256 AND mime_type = :mime_type AND file_size = :file_size')
    && str_contains($transferResolverSource, 'ORDER BY id ASC LIMIT 2')
    && str_contains($transferResolverSource, 'cms_media_repository_transfer_has_digest_column($pdo)')
    && str_contains($transferResolverSource, 'WHERE mime_type = :mime_type AND file_size = :file_size')
    && str_contains($transferResolverSource, 'ORDER BY id ASC LIMIT 1000'), 'portable media resolver uses the digest index when available and a bounded legacy-schema fallback otherwise');
$assert(str_contains($transferResolverSource, 'cms_media_resolve_stored_file($storedName)')
    && str_contains($transferResolverSource, 'lstat($path)')
    && str_contains($transferResolverSource, 'is_link($path)')
    && str_contains($transferResolverSource, 'finfo(FILEINFO_MIME_TYPE)')
    && str_contains($transferResolverSource, 'hash_update_stream($context, $handle)')
    && str_contains($transferResolverSource, 'hash_equals($sha256, $actualDigest)'), 'resolver revalidates the actual regular file, MIME, size, inode and SHA-256 before accepting a match');
$assert(str_contains($transferResolverSource, "'media.not_found'")
    && str_contains($transferResolverSource, "'media.mime_mismatch'")
    && str_contains($transferResolverSource, "'media.size_mismatch'")
    && str_contains($transferResolverSource, "'media.digest_mismatch'"), 'resolver returns stable errors for missing, MIME-mismatched, size-mismatched and corrupt media');
$assert(str_contains($transferResolverSource, "'alt_text' => \$altText")
    && str_contains($transferResolverSource, "'url' => cms_media_public_url(\$item)")
    && str_contains($transferResolverSource, "'public_id' => \$item['public_id']"), 'resolver returns destination identifiers and URL while preserving transfer alt text separately');
$assert(!str_contains($transferResolverSource, 'cms_media_repository_create')
    && !str_contains($transferResolverSource, 'copy(')
    && !str_contains($transferResolverSource, 'rename(')
    && !str_contains($transferResolverSource, 'unlink(')
    && !str_contains($transferResolverSource, 'UPDATE media_items'), 'media resolution never creates, copies, moves, deletes or updates destination media');
$assert(str_contains($transferResolverSource, "['featured_image', 'section_image', 'video', 'video_poster']")
    && str_contains($transferResolverSource, "'media.role_mismatch'")
    && str_contains($transferResolverSource, "str_starts_with(\$mime, 'image/')")
    && str_contains($transferResolverSource, "'byte_size'")
    && str_contains($transferResolverSource, "'sha256'"), 'resolver validates the complete portable descriptor and its declared media role');

echo 'Media storage tests passed (' . $assertions . " assertions).\n";

$bootstrap = file_get_contents($root . '/app/bootstrap.php');
$githubClient = file_get_contents($root . '/app/github.php');
$assert(str_contains($storage, 'function cms_media_storage_directories(bool $requirePublicWrite = true)')
    && str_contains($storage, '($requirePublicWrite && !is_writable($public))'), 'read-only public media scans do not require write permission on the source directory');
$assert(str_contains($page, 'بارگذاری دستی به پوشه عمومی akampack/media دسترسی نوشتن ندارد.')
    && str_contains($page, 'مسیر عمومی رسانه معتبر نیست.'), 'manual media upload reports a clear public-directory write permission error through its validation exception path');
$assert(str_contains($repository, "cms_media_storage_directories(false)")
    && str_contains($repository, 'function cms_media_repository_import_public_directory'), 'public media import uses read-only access to the source directory');
$assert(str_contains($bootstrap, "strtoupper((string) (\$_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET'")
    && str_contains($bootstrap, 'preg_match(\'~(?:^|/)admin(?:/|$)~i\', $requestPath) === 1'), 'network-backed multilingual automation runs only after public GET page views and never after admin requests');
// GitHub synchronization is an explicit admin action with a bounded request budget.
$assert(str_contains($githubClient, 'CURLOPT_CONNECTTIMEOUT => 10') && str_contains($githubClient, 'CURLOPT_TIMEOUT => 30')
    && str_contains($githubClient, 'The admin publish action has a 90-second total request budget'), 'explicit GitHub admin requests use bounded connection and response timeouts within the publish request budget');
