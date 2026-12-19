<?php
declare(strict_types=1);

const CMS_MEDIA_MAX_BYTES = 10_485_760;
const CMS_MEDIA_MAX_VIDEO_BYTES = 104_857_600;
const CMS_MEDIA_MAX_BATCH_BYTES = 524_288_000;
const CMS_MEDIA_MAX_PIXELS = 40_000_000;
const CMS_MEDIA_MAX_DIMENSION = 10_000;

/** Normalize a client filename for display only; never use it as a storage path. */
function cms_media_original_name(mixed $name): string
{
    if (!is_string($name) || $name === '' || strlen($name) > 1024
        || preg_match('//u', $name) !== 1
        || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
        throw new InvalidArgumentException('نام فایل معتبر نیست.');
    }
    $name = str_replace('\\', '/', $name);
    $name = basename($name);
    $name = trim($name);
    if ($name === '' || $name === '.' || $name === '..') {
        throw new InvalidArgumentException('نام فایل معتبر نیست.');
    }
    if (function_exists('mb_strlen')) {
        if (mb_strlen($name, 'UTF-8') > 255) {
            $name = mb_substr($name, 0, 255, 'UTF-8');
        }
    } else {
        while (strlen($name) > 255) {
            $name = substr($name, 0, -1);
            while ($name !== '' && preg_match('//u', $name) !== 1) {
                $name = substr($name, 0, -1);
            }
        }
    }
    return $name;
}

/** Validate an actual PHP upload, not a client-supplied MIME type or extension. */
function cms_media_validate_upload(array $file): array
{
    $required = ['name', 'tmp_name', 'error', 'size'];
    foreach ($required as $key) {
        if (!array_key_exists($key, $file)) {
            throw new InvalidArgumentException('ساختار بارگذاری فایل معتبر نیست.');
        }
    }
    if (!is_string($file['tmp_name']) || !is_int($file['error'])
        || !is_int($file['size']) || $file['error'] !== UPLOAD_ERR_OK
        || $file['size'] < 1 || $file['size'] > CMS_MEDIA_MAX_VIDEO_BYTES
        || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('بارگذاری فایل ناموفق است یا حجم آن مجاز نیست.');
    }

    $name = cms_media_original_name($file['name']);
    if (!class_exists(finfo::class)) {
        throw new RuntimeException('سرویس تشخیص امن نوع فایل در دسترس نیست.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $images = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $videos = ['video/mp4' => 'mp4', 'video/webm' => 'webm'];
    if (!is_string($mime) || (!isset($images[$mime]) && !isset($videos[$mime]))) {
        throw new InvalidArgumentException('فقط تصویرهای JPEG، PNG، WebP و ویدئوهای MP4 یا WebM پذیرفته می‌شوند.');
    }
    if (isset($images[$mime])) {
        if ((int) $file['size'] > CMS_MEDIA_MAX_BYTES) {
            throw new InvalidArgumentException('حجم هر تصویر نباید از ۱۰ مگابایت بیشتر باشد.');
        }
        if (!function_exists('getimagesize')) {
            throw new RuntimeException('سرویس بررسی تصویر در دسترس نیست.');
        }
        $image = @getimagesize($file['tmp_name']);
        if (!is_array($image) || !isset($image[0], $image[1], $image['mime'])
            || !is_int($image[0]) || !is_int($image[1])
            || $image[0] < 1 || $image[1] < 1
            || $image[0] > CMS_MEDIA_MAX_DIMENSION || $image[1] > CMS_MEDIA_MAX_DIMENSION
            || ($image[0] * $image[1]) > CMS_MEDIA_MAX_PIXELS
            || $image['mime'] !== $mime
            || (int) $file['size'] !== (int) filesize($file['tmp_name'])) {
            throw new InvalidArgumentException('محتوای تصویر معتبر نیست یا ابعاد آن بیش از حد مجاز است.');
        }
        $width = $image[0];
        $height = $image[1];
        $extension = $images[$mime];
    } else {
        if ((int) $file['size'] > CMS_MEDIA_MAX_VIDEO_BYTES) {
            throw new InvalidArgumentException('حجم ویدئو نباید از ۱۰۰ مگابایت بیشتر باشد.');
        }
        $handle = @fopen($file['tmp_name'], 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException('خواندن محتوای ویدئو ممکن نیست.');
        }
        $signature = fread($handle, 12);
        fclose($handle);
        $validMp4 = $mime === 'video/mp4' && is_string($signature) && strlen($signature) >= 8
            && substr($signature, 4, 4) === 'ftyp';
        $validWebm = $mime === 'video/webm' && is_string($signature)
            && str_starts_with($signature, "\x1A\x45\xDF\xA3");
        if (!$validMp4 && !$validWebm) {
            throw new InvalidArgumentException('امضای محتوای ویدئو معتبر نیست.');
        }
        $width = null;
        $height = null;
        $extension = $videos[$mime];
    }

    return [
        'temporary_path' => $file['tmp_name'],
        'original_name' => $name,
        'mime_type' => $mime,
        'extension' => $extension,
        'file_size' => (int) $file['size'],
        'width' => $width,
        'height' => $height,
    ];
}

/** Create and verify private media folders without following symlinks. */
function cms_media_storage_directories(): array
{
    if (!defined('CMS_PRIVATE_PATH')) {
        throw new RuntimeException('فضای ذخیره‌سازی خصوصی پیکربندی نشده است.');
    }
    $private = realpath(CMS_PRIVATE_PATH);
    if ($private === false || is_link(CMS_PRIVATE_PATH)
        || !is_dir($private) || !cms_installation_directory_permissions_safe($private)) {
        throw new RuntimeException('ریشه فضای ذخیره‌سازی خصوصی معتبر نیست.');
    }
    $media = $private . DIRECTORY_SEPARATOR . 'media';
    $files = $media . DIRECTORY_SEPARATOR . 'files';
    $temporary = $media . DIRECTORY_SEPARATOR . 'tmp';
    $import = $media . DIRECTORY_SEPARATOR . 'import';
    foreach ([$media, $files, $temporary, $import] as $directory) {
        if (is_link($directory)) {
            throw new RuntimeException('پوشه رسانه نمی‌تواند symlink باشد.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('ساخت پوشه خصوصی رسانه ممکن نیست.');
        }
        clearstatcache(true, $directory);
        $info = @lstat($directory);
        $resolved = realpath($directory);
        if (!is_array($info) || (($info['mode'] & 0170000) !== 0040000)
            || $resolved === false || dirname($resolved) !== realpath(dirname($directory))
            || is_link($directory) || !is_readable($directory) || !is_writable($directory)
            || !cms_installation_directory_permissions_safe($directory)) {
            throw new RuntimeException('امنیت مسیر یا مجوزهای پوشه رسانه معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($directory, 0700)) {
            throw new RuntimeException('محدودکردن مجوز پوشه رسانه ممکن نیست.');
        }
    }
    return ['root' => $media, 'files' => $files, 'temporary' => $temporary, 'import' => $import];
}

/** Move a verified PHP upload to a random, extension-free private filename. */
function cms_media_store_upload(array $upload): array
{
    $validated = cms_media_validate_upload($upload);
    $directories = cms_media_storage_directories();
    $temporaryPath = $validated['temporary_path'] ?? null;
    if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)
        || !isset($validated['mime_type'], $validated['file_size'], $validated['extension'])
        || !in_array($validated['mime_type'], ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'], true)
        || !in_array($validated['extension'], ['jpg', 'png', 'webp', 'mp4', 'webm'], true)) {
        throw new InvalidArgumentException('اطلاعات فایل برای ذخیره‌سازی معتبر نیست.');
    }

    $storedName = bin2hex(random_bytes(32));
    $staging = $directories['temporary'] . DIRECTORY_SEPARATOR . $storedName . '.upload';
    $destination = $directories['files'] . DIRECTORY_SEPARATOR . $storedName;
    if (file_exists($staging) || is_link($staging) || file_exists($destination) || is_link($destination)) {
        throw new RuntimeException('تداخل نام تصادفی فایل؛ دوباره تلاش کنید.');
    }
    if (!move_uploaded_file($temporaryPath, $staging)) {
        throw new RuntimeException('انتقال فایل به فضای خصوصی انجام نشد.');
    }

    try {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($staging, 0600)) {
            throw new RuntimeException('تنظیم مجوز خصوصی فایل ممکن نیست.');
        }
        clearstatcache(true, $staging);
        $info = @lstat($staging);
        $resolvedParent = realpath(dirname($staging));
        if (!is_array($info) || (($info['mode'] & 0170000) !== 0100000)
            || is_link($staging) || $resolvedParent !== realpath($directories['temporary'])
            || (int) $info['size'] !== (int) $validated['file_size']) {
            throw new RuntimeException('هویت یا اندازه فایل ذخیره‌شده معتبر نیست.');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        if ($finfo->file($staging) !== $validated['mime_type']) {
            throw new RuntimeException('نوع محتوای فایل پس از انتقال تغییر کرده است.');
        }
        if (!@rename($staging, $destination)) {
            throw new RuntimeException('انتقال اتمیک فایل به کتابخانه انجام نشد.');
        }
        clearstatcache(true, $destination);
        $final = @lstat($destination);
        if (!is_array($final) || (($final['mode'] & 0170000) !== 0100000)
            || is_link($destination) || (int) $final['size'] !== (int) $validated['file_size']
            || realpath(dirname($destination)) !== realpath($directories['files'])) {
            throw new RuntimeException('بررسی نهایی فایل ذخیره‌شده ناموفق بود.');
        }
    } catch (Throwable $exception) {
        if (is_file($staging) && !is_link($staging)) {
            @unlink($staging);
        }
        if (is_file($destination) && !is_link($destination)) {
            @unlink($destination);
        }
        throw $exception;
    }

    return [
        'stored_name' => $storedName,
        'original_name' => (string) $validated['original_name'],
        'mime_type' => (string) $validated['mime_type'],
        'file_size' => (int) $validated['file_size'],
        'width' => $validated['width'] === null ? null : (int) $validated['width'],
        'height' => $validated['height'] === null ? null : (int) $validated['height'],
    ];
}

/** Resolve a stored media name to an existing regular file under the private files root. */
function cms_media_resolve_stored_file(string $storedName): string
{
    if (preg_match('/\A[a-f0-9]{64}\z/D', $storedName) !== 1) {
        throw new InvalidArgumentException('شناسه فایل معتبر نیست.');
    }
    $directories = cms_media_storage_directories();
    $path = $directories['files'] . DIRECTORY_SEPARATOR . $storedName;
    clearstatcache(true, $path);
    $info = @lstat($path);
    $resolved = realpath($path);
    if (!is_array($info) || (($info['mode'] & 0170000) !== 0100000)
        || is_link($path) || $resolved === false
        || dirname($resolved) !== realpath($directories['files'])
        || !is_readable($resolved)) {
        throw new RuntimeException('فایل رسانه پیدا نشد یا امن نیست.');
    }
    return $resolved;
}

/** Delete only a verified regular file whose name belongs to the storage namespace. */
function cms_media_delete_stored_file(string $storedName): bool
{
    $path = cms_media_resolve_stored_file($storedName);
    return @unlink($path);
}
