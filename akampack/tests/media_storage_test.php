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

$assert(cms_media_original_name('folder\\photo.png') === 'photo.png', 'Windows path components are removed from display names');
$assert(cms_media_original_name('../photo.png') === 'photo.png', 'Unix path components are removed from display names');
$assert($throws(static fn () => cms_media_original_name('')), 'empty client filenames are rejected');
$assert($throws(static fn () => cms_media_original_name("bad\0name.png")), 'NUL characters are rejected in client filenames');
$assert($throws(static fn () => cms_media_original_name("bad\nname.png")), 'control characters are rejected in client filenames');
$assert(cms_media_public_id_is_valid('01J8Z8G4H2Q7M5R6S9T0V1W2X3'), '26-character Crockford ULIDs are accepted');
$assert(!cms_media_public_id_is_valid('../file'), 'path strings are rejected as public media identifiers');
$assert(strlen(cms_media_new_public_id()) === 26, 'media public identifier generator returns 26 characters');
$assert(preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', cms_media_new_public_id()) === 1, 'generated public identifier uses the canonical alphabet');
$assert(cms_media_alt_text_validate('  توضیح تصویر  ') === 'توضیح تصویر', 'alternative text is trimmed');
$assert(cms_media_alt_text_validate(str_repeat('x', 500)) === str_repeat('x', 500), '500-byte alternative text is accepted');
$assert($throws(static fn () => cms_media_alt_text_validate(str_repeat('x', 501))), 'alternative text above 500 bytes is rejected');
$assert($throws(static fn () => cms_media_alt_text_validate("bad\0text")), 'control characters are rejected from alternative text');

$root = dirname(__DIR__);
$storage = file_get_contents($root . '/app/media_storage.php');
$repository = file_get_contents($root . '/app/media_repository.php');
$page = file_get_contents($root . '/admin/media.php');
$fileRoute = file_get_contents($root . '/admin/media-file.php');
$dashboard = file_get_contents($root . '/admin/index.php');
$publicRoute = file_get_contents($root . '/media.php');
$pickerRoute = file_get_contents($root . '/admin/media-picker.php');
$builder = file_get_contents($root . '/admin/assets/builder.js');
$builderPage = file_get_contents($root . '/admin/content-edit.php');
$builderCss = file_get_contents($root . '/admin/assets/builder.css');

$audit = file_get_contents($root . '/app/security_audit.php');
$assert(is_string($storage) && str_contains($storage, 'is_uploaded_file($file[\'tmp_name\'])'), 'upload validation requires an actual HTTP upload');
$assert(str_contains($storage, '$validated = cms_media_validate_upload($upload)'), 'storage revalidates the original HTTP upload before moving it');
$assert(str_contains($storage, 'new finfo(FILEINFO_MIME_TYPE)'), 'server-side MIME detection is used');
$assert(str_contains($storage, "'image/jpeg' => 'jpg'") && str_contains($storage, "'image/png' => 'png'") && str_contains($storage, "'image/webp' => 'webp'"), 'only JPEG PNG and WebP are accepted');
$assert(str_contains($storage, 'CMS_MEDIA_MAX_BYTES = 10_485_760'), 'upload size is capped at ten MiB');
$assert(str_contains($storage, 'CMS_MEDIA_MAX_PIXELS = 40_000_000'), 'image pixel count is bounded');
$assert(str_contains($storage, 'bin2hex(random_bytes(32))'), 'stored filenames are random and independent of client names');
$assert(str_contains($storage, '@chmod($staging, 0600)'), 'private files receive owner-only permissions');
$assert(str_contains($storage, '@chmod($directory, 0700)'), 'private media directories receive owner-only permissions');
$assert(str_contains($storage, "'temporary' => $temporary"), 'uploads use a private staging directory');
$assert(str_contains($repository, 'A failed commit may have reached the server'), 'ambiguous database commits preserve the uploaded file');
$assert(str_contains($repository, 'cms_media_delete_stored_file'), 'failed inserts compensate by removing the staged media file');
$assert(str_contains($page, "cms_require_permission('media.manage')") && str_contains($page, 'cms_csrf_valid'), 'media management requires permission and CSRF validation');
$assert(str_contains($page, 'enctype="multipart/form-data"') && str_contains($page, 'accept="image/jpeg,image/png,image/webp"'), 'media form submits multipart images only');
$assert(str_contains($fileRoute, "cms_require_permission('media.manage')") && str_contains($fileRoute, "'Content-Type: ' . $item['mime_type']"), 'private media delivery requires permission and database MIME');
$assert(str_contains($fileRoute, "'X-Content-Type-Options: nosniff'"), 'private media delivery disables MIME sniffing');
$assert(str_contains($dashboard, "'/admin/media.php'") && str_contains($audit, "'media_upload_success'"), 'dashboard route and media audit events are connected');


$normalizedFilters = cms_media_repository_filters('  landscape  ', 'image/webp');
$assert($normalizedFilters === ['search' => 'landscape', 'mime_type' => 'image/webp', 'visibility' => ''], 'media filters are trimmed and normalized');
$assert($throws(static fn () => cms_media_repository_filters(str_repeat('x', 201), '')), 'search text above 200 bytes is rejected');
$assert($throws(static fn () => cms_media_repository_filters('bad' . chr(0) . 'query', '')), 'invalid UTF-8/control search input is rejected');
$assert($throws(static fn () => cms_media_repository_filters('', 'application/pdf')), 'unsupported media MIME filters are rejected');
$searchWhere = cms_media_repository_where(['search' => 'a%_b', 'mime_type' => 'image/png']);
$assert(str_contains($searchWhere['sql'], 'original_name LIKE :search_name OR alt_text LIKE :search_alt'), 'search matches original names and alternative text through bound parameters');
$assert(str_contains($searchWhere['sql'], 'mime_type = :mime_type') && $searchWhere['parameters']['mime_type'] === 'image/png', 'MIME filtering uses an allow-listed bound parameter');
$assert($searchWhere['parameters']['search_name'] === '%a%_b%' && !str_contains($searchWhere['sql'], 'a%_b'), 'user search text never enters SQL syntax');
$assert(str_contains($repository, 'function cms_media_repository_count') && str_contains($repository, 'LIMIT :limit OFFSET :offset'), 'filtered results have a count and bounded pagination');
$assert(str_contains($page, 'name="q"') && str_contains($page, 'name="type"'), 'media page exposes search and MIME filters');
$assert(str_contains($page, '$totalPages') && str_contains($page, '$filterQuery'), 'pagination preserves active filters and shows total pages');
$assert(str_contains($page, 'number_format($totalItems)'), 'media library displays the matching result count');
$assert(str_contains(file_get_contents($root . '/admin/assets/media.css'), '.media-filters'), 'search and MIME controls use the shared media stylesheet');


$assert(str_contains($publicRoute, "visibility'] ?? 'private') !== 'public'"), 'public image route refuses private records');
$assert(str_contains($pickerRoute, "'public')"), 'page builder media picker returns public media only');
$assert(str_contains($pickerRoute, "cms_require_permission('content.manage')"), 'media picker requires content management permission');
$assert(str_contains($pickerRoute, '($_SERVER[\'REQUEST_METHOD\'] ?? \'\') !== \'GET\'') && str_contains($pickerRoute, "header('Allow: GET')"), 'media picker rejects non-GET methods');
$assert(str_contains($pickerRoute, "header('Cache-Control: no-store, private')") && str_contains($pickerRoute, "header('Vary: Cookie')"), 'authenticated media picker responses are not shared or cached');
$assert(str_contains($pickerRoute, "header('Content-Type: application/json; charset=utf-8')"), 'media picker explicitly returns JSON');
$assert(str_contains($builderPage, "data-media-picker-url="), 'content editor supplies the picker endpoint to the builder');
$assert(str_contains($builder, "builder-media-dialog") && str_contains($builder, "credentials:'same-origin'"), 'builder opens an authenticated same-origin media dialog');
$assert(str_contains($builder, "item.url") && str_contains($builder, "item.alt_text"), 'selecting a media item fills its URL and alternative text');
$assert(str_contains($builder, 'انتخاب از کتابخانه رسانه') && str_contains($builder, 'URLSearchParams'), 'builder offers searchable media selection');
$assert(str_contains($builderCss, '.builder-media-dialog') && str_contains($builderCss, '.builder-media-list'), 'media picker dialog and grid have dedicated responsive styles');


$mediaPage = file_get_contents($root . '/admin/media.php');
$mediaCss = file_get_contents($root . '/admin/assets/media.css');
$mediaJs = file_get_contents($root . '/admin/assets/media.js');
$assert(str_contains($mediaPage, '<details class="media-details">') && str_contains($mediaPage, 'جزئیات فایل'), 'media cards expose an expandable details panel');
$assert(str_contains($mediaPage, "$item['mime_type']") && str_contains($mediaPage, "$item['created_at']"), 'details show the stored MIME type and creation timestamp');
$assert(str_contains($mediaPage, "$item['public_id']") && str_contains($mediaPage, 'media.php?id='), 'details expose the public identifier and stable public URL');
$assert(str_contains($mediaPage, 'readonly value="<?= cms_escape($mediaPublicUrl) ?>"'), 'public media URL is escaped and read-only');
$assert(str_contains($mediaPage, 'target="_blank" rel="noopener"'), 'public and private previews open in protected new tabs');
$assert(str_contains($mediaPage, 'پیش‌نمایش خصوصی تصویر') && str_contains($mediaPage, 'نشانی عمومی آن تا زمان انتشار فعال نیست'), 'private images do not expose a working public URL before explicit publication');
$assert(str_contains($mediaCss, '.media-details') && str_contains($mediaCss, '.media-details dl'), 'media detail controls have dedicated compact styling');
$assert(str_contains($mediaCss, '.media-copy:focus-visible') && str_contains($mediaCss, '.media-open:focus-visible'), 'copy and preview controls have visible keyboard focus');
$assert(str_contains($mediaJs, 'navigator.clipboard.writeText') && str_contains($mediaJs, "document.execCommand('copy')"), 'copy URL supports modern clipboard and a fallback');


$assert(str_contains($mediaJs, "input[name=\"media_file\"]") && str_contains($mediaJs, '10485760'), 'upload preflight checks the file size before sending');
$assert(str_contains($mediaJs, "['image/jpeg', 'image/png', 'image/webp']"), 'upload preflight accepts only supported image MIME types');
$assert(str_contains($mediaJs, 'dimensions.width > 10000') && str_contains($mediaJs, 'dimensions.width * dimensions.height > 40000000'), 'upload preflight enforces dimension and pixel limits');
$assert(str_contains($mediaJs, 'URL.revokeObjectURL(objectUrl)') && str_contains($mediaJs, "setAttribute('aria-live', 'polite')"), 'upload preflight releases temporary URLs and announces validation accessibly');
$assert(str_contains($mediaCss, '.media-upload-status') && str_contains($mediaCss, '.media-private-note'), 'upload and private visibility feedback have compact status styles');


$publicFilters = cms_media_repository_filters('scene', '', 'public');
$assert($publicFilters['visibility'] === 'public', 'public visibility filter is accepted');
$assert($throws(static fn () => cms_media_repository_filters('', '', 'unknown')), 'unsupported visibility filters are rejected');
$visibilityWhere = cms_media_repository_where(['visibility' => 'private']);
$assert(str_contains($visibilityWhere['sql'], 'visibility = :visibility') && $visibilityWhere['parameters']['visibility'] === 'private', 'visibility filter is parameterized');
$assert(str_contains($repository, 'function cms_media_repository_update_visibility') && str_contains($repository, "['private', 'public']"), 'visibility changes are restricted to explicit private/public states');
$assert(str_contains($publicRoute, "visibility'] ?? 'private') !== 'public'"), 'public image route refuses private records');
$assert(str_contains($pickerRoute, "'public')"), 'page builder media picker returns public media only');
$assert(str_contains($page, 'پس از بارگذاری خصوصی می‌مانند') && str_contains($page, 'update_visibility') && str_contains($page, 'انتشار عمومی تصویر'), 'media manager requires an explicit action to publish an image');
$assert(str_contains($page, 'خصوصی‌کردن تصویر') && str_contains($page, 'visibility_updated'), 'media manager can revoke public access and confirms the change');
$assert(str_contains($audit, 'media_visibility_updated'), 'media visibility changes are recorded in the security audit allowlist');

$assert(str_contains($publicRoute, 'Cache-Control: public, max-age=0, must-revalidate'), 'revoked public media cannot remain fresh in browser caches');

echo 'Media storage tests passed (' . $assertions . " assertions).\n";
