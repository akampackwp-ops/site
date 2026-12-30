<?php
declare(strict_types=1);

const CMS_MEDIA_MAX_BYTES = 10_485_760;
const CMS_MEDIA_MAX_VIDEO_BYTES = 104_857_600;
const CMS_MEDIA_MAX_BATCH_BYTES = 524_288_000;
const CMS_MEDIA_MAX_PIXELS = 40_000_000;
const CMS_MEDIA_MAX_DIMENSION = 10_000;

/** Convert PHP INI byte-size values such as 8M or 1G without assuming a unit. */
function cms_media_ini_size_bytes(mixed $value): int
{
    if (is_int($value)) $value = (string) $value;
    if (!is_string($value) || trim($value) === '' || trim($value) === '0' || trim($value) === '-1') {
        return PHP_INT_MAX;
    }
    if (preg_match('/\\A([0-9]+)\\s*([KMG])?B?\\z/iD', trim($value), $matches) !== 1) {
        return PHP_INT_MAX;
    }
    $amount = (int) $matches[1];
    $factor = match (strtoupper($matches[2] ?? '')) {
        'K' => 1024,
        'M' => 1_048_576,
        'G' => 1_073_741_824,
        default => 1,
    };
    return $amount > intdiv(PHP_INT_MAX, $factor) ? PHP_INT_MAX : $amount * $factor;
}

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
function cms_media_storage_directories(bool $requirePublicWrite = true): array
{
    if (!defined('CMS_PRIVATE_PATH')) {
        throw new RuntimeException('فضای ذخیره‌سازی خصوصی پیکربندی نشده است.');
    }
    $private = realpath(CMS_PRIVATE_PATH);
    if ($private === false || is_link(CMS_PRIVATE_PATH)
        || !is_dir($private) || !cms_installation_directory_permissions_safe($private)) {
        throw new RuntimeException('ریشه فضای ذخیره‌سازی خصوصی معتبر نیست.');
    }
    $privateMedia = $private . DIRECTORY_SEPARATOR . 'media';
    $files = $privateMedia . DIRECTORY_SEPARATOR . 'files';
    $temporary = $privateMedia . DIRECTORY_SEPARATOR . 'tmp';
    $import = $privateMedia . DIRECTORY_SEPARATOR . 'import';
    foreach ([$privateMedia, $files, $temporary, $import] as $directory) {
        if (is_link($directory)) {
            throw new RuntimeException('پوشه خصوصی رسانه نمی‌تواند symlink باشد.');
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
            throw new RuntimeException('امنیت مسیر یا مجوزهای پوشه خصوصی رسانه معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($directory, 0700)) {
            throw new RuntimeException('محدودکردن مجوز پوشه خصوصی رسانه ممکن نیست.');
        }
    }

    $public = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'media';
    if (is_link($public)) {
        throw new RuntimeException('پوشه عمومی رسانه نمی‌تواند symlink باشد.');
    }
    if (!is_dir($public) && !@mkdir($public, 0755, true) && !is_dir($public)) {
        throw new RuntimeException('ساخت پوشه عمومی رسانه ممکن نیست.');
    }
    $publicReal = realpath($public);
    $appRoot = realpath(dirname(__DIR__));
    $publicInfo = @lstat($public);
    $publicParent = $publicReal !== false ? dirname($publicReal) : false;
    $normalizePath = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/');
    $sameAppRoot = is_string($publicParent) && is_string($appRoot)
        && (PHP_OS_FAMILY === 'Windows'
            ? strcasecmp($normalizePath($publicParent), $normalizePath($appRoot)) === 0
            : $normalizePath($publicParent) === $normalizePath($appRoot));
    if (!is_array($publicInfo) || $publicReal === false || !is_dir($publicReal)
        || $appRoot === false || !$sameAppRoot
        || is_link($public) || !is_readable($public)
        || ($requirePublicWrite && !is_writable($public))) {
        throw new RuntimeException('مسیر عمومی رسانه معتبر نیست.');
    }
    $protection = $publicReal . DIRECTORY_SEPARATOR . '.htaccess';
    $rules = "Options -Indexes\n<FilesMatch \"^\\.\">\n  Require all denied\n</FilesMatch>\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar .cgi .pl\n<FilesMatch \"(?i)\.(php[0-9]?|phtml|phar|cgi|pl|shtml|htaccess)$\">\n  Require all denied\n</FilesMatch>\n<IfModule mod_mime.c>\n  AddType image/jpeg .jpg .jpeg\n  AddType image/png .png\n  AddType image/webp .webp\n  AddType video/mp4 .mp4\n  AddType video/webm .webm\n</IfModule>\n<IfModule mod_headers.c>\n  Header set Cache-Control \"public, max-age=0, must-revalidate\"\n  Header set X-Content-Type-Options \"nosniff\"\n  Header set Cross-Origin-Resource-Policy \"same-site\"\n</IfModule>\n";
    if (is_link($protection)) {
        throw new RuntimeException('فایل حفاظت پوشه رسانه معتبر نیست.');
    }
    if (!is_file($protection)) {
        $handle = @fopen($protection, 'xb');
        if ($handle === false) {
            throw new RuntimeException('ایجاد حفاظت پوشه عمومی رسانه ممکن نیست.');
        }
        try {
            if (fwrite($handle, $rules) !== strlen($rules) || !fflush($handle)) {
                throw new RuntimeException('نوشتن قوانین حفاظت رسانه ناموفق بود.');
            }
        } finally {
            fclose($handle);
        }
    } else {
        $existingRules = @file_get_contents($protection);
        if (!is_string($existingRules)) {
            throw new RuntimeException('خواندن قوانین حفاظت پوشه رسانه ممکن نیست.');
        }
        // Windows editors commonly save CRLF while the expected rules use LF.
        // Normalize line endings and an optional UTF-8 BOM before comparison.
        $existingRules = preg_replace('/^\\xEF\\xBB\\xBF/', '', $existingRules);
        $existingRules = str_replace(["\r\n", "\r"], "\n", $existingRules);
        // Comments and blank lines are documentation only. Compare the active
        // directives so the checked-in, documented protection file is accepted
        // without weakening any executable rule.
        $canonicalRules = static function (string $value): string {
            $lines = [];
            foreach (explode("\n", $value) as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) continue;
                $lines[] = preg_replace('/\\s+/', ' ', $line);
            }
            return implode("\n", $lines);
        };
        if ($canonicalRules($existingRules) !== $canonicalRules($rules)) {
            // Migrate only the exact previous rules generated by Kaveh. Never
            // replace an unknown/custom .htaccess file automatically.
            $legacyRules = "Options -Indexes\nRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar .cgi .pl\n<FilesMatch \"(?i)\\.(php[0-9]?|phtml|phar|cgi|pl|shtml|htaccess)$\">\n  Require all denied\n</FilesMatch>\n<IfModule mod_mime.c>\n  AddType image/jpeg .jpg .jpeg\n  AddType image/png .png\n  AddType image/webp .webp\n  AddType video/mp4 .mp4\n  AddType video/webm .webm\n</IfModule>\n";
            if ($canonicalRules($existingRules) !== $canonicalRules($legacyRules)) {
                throw new RuntimeException('قوانین حفاظت پوشه رسانه با نسخه مورد انتظار مطابقت ندارند.');
            }
            $temporaryProtection = $publicReal . DIRECTORY_SEPARATOR . '.htaccess.' . bin2hex(random_bytes(12)) . '.tmp';
            $backupProtection = $publicReal . DIRECTORY_SEPARATOR . '.htaccess.' . bin2hex(random_bytes(12)) . '.bak';
            $handle = @fopen($temporaryProtection, 'xb');
            if ($handle === false) {
                throw new RuntimeException('ساخت فایل موقت به‌روزرسانی حفاظت رسانه ممکن نیست.');
            }
            $written = false;
            try {
                $written = fwrite($handle, $rules) === strlen($rules) && fflush($handle);
            } finally {
                fclose($handle);
            }
            if (!$written || !@rename($protection, $backupProtection)) {
                @unlink($temporaryProtection);
                throw new RuntimeException('آماده‌سازی به‌روزرسانی امن قوانین حفاظت رسانه ناموفق بود.');
            }
            if (!@rename($temporaryProtection, $protection)) {
                @rename($backupProtection, $protection);
                @unlink($temporaryProtection);
                throw new RuntimeException('جایگزینی امن قوانین حفاظت رسانه ناموفق بود.');
            }
            @unlink($backupProtection);
        }
    }
    return ['root' => $privateMedia, 'files' => $files, 'temporary' => $temporary, 'import' => $import, 'public_files' => $publicReal];
}

/** Move a verified upload into the public media directory with its original filename. */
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

    $original = (string) $validated['original_name'];
    $base = pathinfo($original, PATHINFO_FILENAME);
    $base = trim($base);
    if ($base === '' || $base === '.' || $base === '..') {
        throw new InvalidArgumentException('نام فایل برای ذخیره‌سازی معتبر نیست.');
    }
    $extension = (string) $validated['extension'];
    $clientExtension = strtolower((string) pathinfo($original, PATHINFO_EXTENSION));
    $mimeExtensions = match ((string) $validated['mime_type']) {
        'image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp'],
        'video/mp4' => ['mp4'], 'video/webm' => ['webm'], default => [],
    };
    if (in_array($clientExtension, $mimeExtensions, true)) $extension = $clientExtension;
    $baseBytes = strlen($base);
    while ($baseBytes > 220) {
        $base = substr($base, 0, -1);
        while ($base !== '' && preg_match('//u', $base) !== 1) $base = substr($base, 0, -1);
        $baseBytes = strlen($base);
    }
    if ($base === '') throw new InvalidArgumentException('نام فایل خالی است.');

    $lockPath = $directories['temporary'] . DIRECTORY_SEPARATOR . 'public-name.lock';
    $lock = @fopen($lockPath, 'c+b');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        if (is_resource($lock)) fclose($lock);
        throw new RuntimeException('قفل نام‌گذاری رسانه در دسترس نیست.');
    }
    $staging = $directories['temporary'] . DIRECTORY_SEPARATOR . bin2hex(random_bytes(24)) . '.upload';
    $publicStaging = '';
    $destination = '';
    try {
        $candidate = $base . '.' . $extension;
        $suffix = 1;
        while (file_exists($directories['public_files'] . DIRECTORY_SEPARATOR . $candidate)
            || is_link($directories['public_files'] . DIRECTORY_SEPARATOR . $candidate)) {
            $suffix++;
            $candidate = $base . '-' . $suffix . '.' . $extension;
            if ($suffix > 100000) throw new RuntimeException('تعداد نام‌های تکراری فایل بیش از حد مجاز است.');
        }
        $storedName = $candidate;
        $destination = $directories['public_files'] . DIRECTORY_SEPARATOR . $storedName;
        if (!move_uploaded_file($temporaryPath, $staging)) {
            throw new RuntimeException('انتقال فایل به فضای موقت رسانه انجام نشد.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($staging, 0600)) {
            throw new RuntimeException('تنظیم مجوز فایل موقت رسانه ممکن نیست.');
        }
        clearstatcache(true, $staging);
        $info = @lstat($staging);
        if (!is_array($info) || (($info['mode'] & 0170000) !== 0100000)
            || is_link($staging) || realpath(dirname($staging)) !== realpath($directories['temporary'])
            || (int) $info['size'] !== (int) $validated['file_size']
            || (new finfo(FILEINFO_MIME_TYPE))->file($staging) !== $validated['mime_type']) {
            throw new RuntimeException('بررسی فایل بارگذاری‌شده ناموفق بود.');
        }
        $publicStaging = $directories['public_files'] . DIRECTORY_SEPARATOR . '.' . bin2hex(random_bytes(24)) . '.upload';
        if (file_exists($publicStaging) || is_link($publicStaging) || !@copy($staging, $publicStaging)) {
            throw new RuntimeException('کپی امن فایل به پوشه عمومی رسانه ناموفق بود.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($publicStaging, 0644)) {
            throw new RuntimeException('تنظیم مجوز فایل عمومی رسانه ناموفق بود.');
        }
        if ((int) filesize($publicStaging) !== (int) $validated['file_size']
            || (new finfo(FILEINFO_MIME_TYPE))->file($publicStaging) !== $validated['mime_type']
            || file_exists($destination) || is_link($destination) || !@rename($publicStaging, $destination)) {
            throw new RuntimeException('ثبت امن فایل در پوشه عمومی رسانه ناموفق بود.');
        }
        $publicStaging = '';
        clearstatcache(true, $destination);
        $final = @lstat($destination);
        if (!is_array($final) || (($final['mode'] & 0170000) !== 0100000)
            || is_link($destination) || (int) $final['size'] !== (int) $validated['file_size']
            || realpath(dirname($destination)) !== realpath($directories['public_files'])
            || (new finfo(FILEINFO_MIME_TYPE))->file($destination) !== $validated['mime_type']) {
            throw new RuntimeException('بررسی نهایی فایل رسانه ناموفق بود.');
        }
    } catch (Throwable $exception) {
        if (is_file($staging) && !is_link($staging)) @unlink($staging);
        if ($publicStaging !== '' && is_file($publicStaging) && !is_link($publicStaging)) @unlink($publicStaging);
        if ($destination !== '' && is_file($destination) && !is_link($destination)) @unlink($destination);
        throw $exception;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    $contentSha256 = hash_file('sha256', $destination);
    if (!is_string($contentSha256) || preg_match('/\\A[a-f0-9]{64}\\z/D', $contentSha256) !== 1
        || (int) filesize($destination) !== (int) $validated['file_size']) {
        @unlink($destination);
        throw new RuntimeException('محاسبه یا بررسی SHA-256 رسانه بارگذاری‌شده ناموفق بود.');
    }

    if (is_file($staging) && !is_link($staging)) @unlink($staging);

    return [
        'stored_name' => $storedName,
        'content_sha256' => $contentSha256,
        'original_name' => $original,
        'mime_type' => (string) $validated['mime_type'],
        'file_size' => (int) $validated['file_size'],
        'width' => $validated['width'] === null ? null : (int) $validated['width'],
        'height' => $validated['height'] === null ? null : (int) $validated['height'],
    ];
}

/** Resolve a stored media name to an existing regular file under the private files root. */
function cms_media_resolve_stored_file(string $storedName): string
{
    $directories = cms_media_storage_directories();
    if (preg_match('/\\A[a-f0-9]{64}\\z/D', $storedName) === 1) {
        // Older installations used both private/media and private/media/files.
        // Check both exact, allow-listed locations before declaring a legacy file missing.
        $roots = [$directories['files'], $directories['root']];
    } elseif (preg_match('/\\A[A-Za-z0-9_\\p{L}\\p{N}][A-Za-z0-9._ \\p{L}\\p{N}-]{0,254}\\.(?:jpg|jpeg|png|webp|mp4|webm)\\z/uD', $storedName) === 1
        && !str_contains($storedName, '..')) {
        $roots = [$directories['public_files']];
    } else {
        throw new InvalidArgumentException('نام فایل رسانه معتبر نیست.');
    }
    foreach ($roots as $root) {
        $path = $root . DIRECTORY_SEPARATOR . $storedName;
        clearstatcache(true, $path);
        $info = @lstat($path);
        $resolved = realpath($path);
        if (is_array($info) && (($info['mode'] & 0170000) === 0100000)
            && !is_link($path) && $resolved !== false
            && dirname($resolved) === realpath($root) && is_readable($resolved)) {
            return $resolved;
        }
    }
    throw new RuntimeException('فایل رسانه در مسیرهای ذخیره‌سازی قدیمی و جدید پیدا نشد.');
}

/** Delete only a verified regular file whose name belongs to the storage namespace. */
function cms_media_delete_stored_file(string $storedName): bool
{
    $path = cms_media_resolve_stored_file($storedName);
    return @unlink($path);
}
