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
$assert($normalizedFilters === ['search' => 'landscape', 'mime_type' => 'image/webp'], 'media filters are trimmed and normalized');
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

echo 'Media storage tests passed (' . $assertions . " assertions).\n";
