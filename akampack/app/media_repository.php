<?php
declare(strict_types=1);

require_once __DIR__ . '/media_storage.php';
require_once __DIR__ . '/content_json.php';

function cms_media_new_public_id(): string
{
    $milliseconds = (int) floor(microtime(true) * 1000);
    $bytes = pack('Nn', ($milliseconds >> 16) & 0xffffffff, $milliseconds & 0xffff) . random_bytes(10);
    $bits = '00';
    for ($i = 0; $i < strlen($bytes); $i++) {
        $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
    }
    $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $id = '';
    for ($i = 0; $i < 26; $i++) {
        $id .= $alphabet[bindec(substr($bits, $i * 5, 5))];
    }
    return $id;
}

function cms_media_public_id_is_valid(string $id): bool
{
    return preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $id) === 1;
}

const CMS_MEDIA_ALT_MAX_BYTES = 500;

/** Validate accessible alternative text before storing it. */
function cms_media_alt_text_validate(mixed $value): string
{
    if (!is_string($value) || preg_match('//u', $value) !== 1
        || strlen($value) > CMS_MEDIA_ALT_MAX_BYTES
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
        throw new InvalidArgumentException('متن جایگزین تصویر معتبر نیست.');
    }
    return trim($value);
}

/** Store a verified upload and its metadata; compensate the file if SQL insert fails. */
function cms_media_repository_create(PDO $pdo, int $authorId, array $upload, string $altText = ''): array
{
    if ($authorId < 1 || $pdo->inTransaction()) {
        throw new InvalidArgumentException('شناسه کاربر یا وضعیت تراکنش معتبر نیست.');
    }
    $altText = cms_media_alt_text_validate($altText);
    $stored = cms_media_store_upload($upload);
    $commitAttempted = false;

    try {
        // Generate the public identifier inside the compensation scope: entropy failures
        // must not leave a stored file without a corresponding database row.
        $publicId = cms_media_new_public_id();
        $pdo->beginTransaction();
        if (!function_exists('cms_authorization_lock_permission')
            || !cms_authorization_lock_permission($pdo, $authorId, 'media.manage')) {
            throw new RuntimeException('Media-management permission was revoked.');
        }
        $statement = $pdo->prepare(
            'INSERT INTO media_items
                (public_id, stored_name, content_sha256, original_name, mime_type, file_size, width, height, alt_text, created_by)
             VALUES
                (:public_id, :stored_name, :content_sha256, :original_name, :mime_type, :file_size, :width, :height, :alt_text, :created_by)'
        );
        $statement->execute([
            'public_id' => $publicId,
            'stored_name' => $stored['stored_name'],
            'content_sha256' => $stored['content_sha256'],
            'original_name' => $stored['original_name'],
            'mime_type' => $stored['mime_type'],
            'file_size' => $stored['file_size'],
            'width' => $stored['width'],
            'height' => $stored['height'],
            'alt_text' => $altText,
            'created_by' => $authorId,
        ]);
        $databaseId = (int) $pdo->lastInsertId();
        if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo,'media',$publicId,'active',$authorId);
        $commitAttempted = true;
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // A failed commit may have reached the server; preserve the file for reconciliation.
        if (!$commitAttempted) {
            try {
                cms_media_delete_stored_file($stored['stored_name']);
            } catch (Throwable $cleanupException) {
                error_log('Media upload compensation failed: ' . $cleanupException->getMessage());
            }
        }
        throw $exception;
    }

    return [
        'id' => $databaseId,
        'public_id' => $publicId,
        'original_name' => $stored['original_name'],
        'mime_type' => $stored['mime_type'],
        'file_size' => $stored['file_size'],
        'width' => $stored['width'],
        'height' => $stored['height'],
        'alt_text' => $altText,
        'created_by' => $authorId,
    ];
}

/**
 * Import a bounded batch of images from the private import directory.
 * Source files are never moved or deleted. SHA-256 is used as the stored name,
 * making repeated scans idempotent without changing the existing media schema.
 */
function cms_media_repository_import_directory(PDO $pdo, int $actorId, int $limit = 20, string $cursor = ''): array
{
    if ($actorId < 1 || $pdo->inTransaction() || $limit < 1 || $limit > 20
        || ($cursor !== '' && (strlen($cursor) > 342 || preg_match('/\\A[A-Za-z0-9_-]{1,342}\\z/D', $cursor) !== 1))) {
        throw new InvalidArgumentException('پارامترهای اسکن پوشه رسانه معتبر نیستند.');
    }
    $after = null;
    if ($cursor !== '') {
        $padding = str_repeat('=', (4 - strlen($cursor) % 4) % 4);
        $decodedCursor = base64_decode(strtr($cursor, '-_', '+/') . $padding, true);
        if (!is_string($decodedCursor) || strlen($decodedCursor) > 255
            || $decodedCursor === '' || $decodedCursor === '.' || $decodedCursor === '..'
            || str_contains($decodedCursor, '/') || str_contains($decodedCursor, '\\')) {
            throw new InvalidArgumentException('نشانگر ادامه اسکن معتبر نیست.');
        }
        $after = $decodedCursor;
    }

    $directories = cms_media_storage_directories();
    $importRoot = realpath($directories['import']);
    if ($importRoot === false || is_link($directories['import'])
        || !is_dir($importRoot) || !is_readable($importRoot)) {
        throw new RuntimeException('پوشه خصوصی ورود تصاویر در دسترس نیست.');
    }

    $entries = @scandir($importRoot);
    if (!is_array($entries)) {
        throw new RuntimeException('خواندن پوشه ورود تصاویر ممکن نیست.');
    }
    usort($entries, 'strcmp');

    $result = ['scanned' => 0, 'imported' => 0, 'duplicates' => 0, 'failed' => 0, 'remaining' => 0];
    $processed = 0;
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
            continue;
        }
        $source = $importRoot . DIRECTORY_SEPARATOR . $entry;
        clearstatcache(true, $source);
        $sourceInfo = @lstat($source);
        if (!is_array($sourceInfo) || (($sourceInfo['mode'] & 0170000) !== 0100000)
            || is_link($source) || realpath(dirname($source)) !== $importRoot) {
            continue;
        }
        if ($after !== null && strcmp($entry, $after) <= 0) {
            continue;
        }
        if ($processed >= $limit) {
            $result['remaining']++;
            continue;
        }
        $processed++;
        $result['scanned']++;
        $result['next_cursor'] = rtrim(strtr(base64_encode($entry), '+/', '-_'), '=');

        try {
            $originalName = cms_media_original_name($entry);
            $extension = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
            if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                throw new InvalidArgumentException('پسوند فایل پشتیبانی نمی‌شود.');
            }
            $size = (int) $sourceInfo['size'];
            if ($size < 1 || $size > CMS_MEDIA_MAX_BYTES || $size !== (int) filesize($source)) {
                throw new InvalidArgumentException('حجم تصویر معتبر نیست یا از ۱۰ مگابایت بیشتر است.');
            }
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($source);
            $allowed = ['image/jpeg', 'image/png', 'image/webp'];
            if (!is_string($mime) || !in_array($mime, $allowed, true)) {
                throw new InvalidArgumentException('محتوای فایل JPEG، PNG یا WebP معتبر نیست.');
            }
            $image = @getimagesize($source);
            if (!is_array($image) || !isset($image[0], $image[1], $image['mime'])
                || !is_int($image[0]) || !is_int($image[1])
                || $image[0] < 1 || $image[1] < 1
                || $image[0] > CMS_MEDIA_MAX_DIMENSION || $image[1] > CMS_MEDIA_MAX_DIMENSION
                || ($image[0] * $image[1]) > CMS_MEDIA_MAX_PIXELS
                || $image['mime'] !== $mime) {
                throw new InvalidArgumentException('ساختار یا ابعاد تصویر معتبر نیست.');
            }
            $hash = hash_file('sha256', $source);
            if (!is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1) {
                throw new RuntimeException('محاسبه شناسه محتوای تصویر ناموفق بود.');
            }

            $lookup = $pdo->prepare('SELECT public_id FROM media_items WHERE stored_name = :stored_name LIMIT 1');
            $lookup->execute(['stored_name' => $hash]);
            if ($lookup->fetchColumn() !== false) {
                $result['duplicates']++;
                continue;
            }

            $destination = $directories['files'] . DIRECTORY_SEPARATOR . $hash;
            if (is_link($destination)) {
                throw new RuntimeException('مسیر مقصد تصویر معتبر نیست.');
            }
            if (is_file($destination)) {
                if ((int) filesize($destination) !== $size || hash_file('sha256', $destination) !== $hash
                    || realpath(dirname($destination)) !== realpath($directories['files'])) {
                    throw new RuntimeException('فایل هم‌نام موجود با محتوای مورد انتظار تطبیق ندارد.');
                }
            } else {
                $staging = $directories['temporary'] . DIRECTORY_SEPARATOR . bin2hex(random_bytes(32)) . '.import';
                if (file_exists($staging) || is_link($staging)) {
                    throw new RuntimeException('مسیر موقت تصویر از قبل وجود دارد.');
                }
                if (!@copy($source, $staging)) {
                    if (is_file($staging) && !is_link($staging)) {
                        @unlink($staging);
                    }
                    throw new RuntimeException('کپی امن تصویر به فضای خصوصی انجام نشد.');
                }
                try {
                    if (PHP_OS_FAMILY !== 'Windows' && !@chmod($staging, 0600)) {
                        throw new RuntimeException('تنظیم مجوز خصوصی تصویر ممکن نیست.');
                    }
                    clearstatcache(true, $staging);
                    $stagedInfo = @lstat($staging);
                    if (!is_array($stagedInfo) || (($stagedInfo['mode'] & 0170000) !== 0100000)
                        || is_link($staging) || (int) $stagedInfo['size'] !== $size
                        || hash_file('sha256', $staging) !== $hash
                        || (new finfo(FILEINFO_MIME_TYPE))->file($staging) !== $mime) {
                        throw new RuntimeException('بررسی فایل کپی‌شده ناموفق بود.');
                    }
                    if (!@rename($staging, $destination) && !is_file($destination)) {
                        throw new RuntimeException('ثبت اتمیک تصویر در کتابخانه انجام نشد.');
                    }
                    clearstatcache(true, $destination);
                    $destinationInfo = @lstat($destination);
                    if (!is_array($destinationInfo) || (($destinationInfo['mode'] & 0170000) !== 0100000)
                        || is_link($destination) || (int) $destinationInfo['size'] !== $size
                        || realpath(dirname($destination)) !== realpath($directories['files'])
                        || hash_file('sha256', $destination) !== $hash
                        || (new finfo(FILEINFO_MIME_TYPE))->file($destination) !== $mime) {
                        throw new RuntimeException('بررسی نهایی تصویر واردشده ناموفق بود.');
                    }
                } finally {
                    if (is_file($staging) && !is_link($staging)) {
                        @unlink($staging);
                    }
                }
            }

            $commitAttempted = false;
            try {
                $pdo->beginTransaction();
                if (!function_exists('cms_authorization_lock_permission')
                    || !cms_authorization_lock_permission($pdo, $actorId, 'media.manage')) {
                    throw new RuntimeException('مجوز مدیریت رسانه لغو شده است.');
                }
                $lookup->execute(['stored_name' => $hash]);
                if ($lookup->fetchColumn() !== false) {
                    $pdo->rollBack();
                    $result['duplicates']++;
                    continue;
                }
                $publicId = cms_media_new_public_id();
                $insert = $pdo->prepare(
                    'INSERT INTO media_items
                        (public_id, stored_name, content_sha256, original_name, mime_type, file_size, width, height, alt_text, created_by)
                     VALUES
                        (:public_id, :stored_name, :content_sha256, :original_name, :mime_type, :file_size, :width, :height, :alt_text, :created_by)'
                );
                $insert->execute([
                    'public_id' => $publicId,
                    'stored_name' => $hash,
                    'content_sha256' => $hash,
                    'original_name' => $originalName,
                    'mime_type' => $mime,
                    'file_size' => $size,
                    'width' => $width,
                    'height' => $height,
                    'alt_text' => '',
                    'created_by' => $actorId,
                ]);
                if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo,'media',$publicId,'active',$actorId);
                $commitAttempted = true;
                $pdo->commit();
                $result['imported']++;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if (!$commitAttempted) {
                    $lookup->execute(['stored_name' => $hash]);
                    if ($lookup->fetchColumn() !== false) {
                        $result['duplicates']++;
                        continue;
                    }
                }
                throw $exception;
            }
        } catch (Throwable $exception) {
            $result['failed']++;
            error_log('CMS media directory import failed: ' . $exception->getMessage());
        }
    }

    if ($result['remaining'] === 0) {
        $result['next_cursor'] = null;
    }
    return $result;
}

/**
 * Register verified image and video files already placed in the public media directory.
 * Files are never moved, renamed, overwritten, or deleted by this scan.
 */
function cms_media_repository_import_public_directory(PDO $pdo, int $actorId, int $limit = 20, string $cursor = ''): array
{
    if ($actorId < 1 || $pdo->inTransaction() || $limit < 1 || $limit > 20
        || ($cursor !== '' && (strlen($cursor) > 342 || preg_match('/\\A[A-Za-z0-9_-]{1,342}\\z/D', $cursor) !== 1))) {
        throw new InvalidArgumentException('پارامترهای اسکن پوشه رسانه معتبر نیستند.');
    }
    $after = null;
    if ($cursor !== '') {
        $padding = str_repeat('=', (4 - strlen($cursor) % 4) % 4);
        $decodedCursor = base64_decode(strtr($cursor, '-_', '+/') . $padding, true);
        if (!is_string($decodedCursor) || strlen($decodedCursor) > 255
            || $decodedCursor === '' || $decodedCursor === '.' || $decodedCursor === '..'
            || str_contains($decodedCursor, '/') || str_contains($decodedCursor, '\\')) {
            throw new InvalidArgumentException('نشانگر ادامه اسکن معتبر نیست.');
        }
        $after = $decodedCursor;
    }

    $directories = cms_media_storage_directories(false);
    $publicRoot = realpath($directories['public_files']);
    if ($publicRoot === false || is_link($directories['public_files'])
        || !is_dir($publicRoot) || !is_readable($publicRoot)) {
        throw new RuntimeException('پوشه عمومی رسانه در دسترس نیست.');
    }
    // Keep only the first $limit + 1 eligible names after the cursor. This
    // preserves deterministic pagination without loading an unbounded directory
    // listing into memory (scandir() scales with every entry in the folder).
    $directory = @opendir($publicRoot);
    if ($directory === false) {
        throw new RuntimeException('خواندن پوشه عمومی رسانه ممکن نیست.');
    }
    $entries = [];
    try {
        while (($entry = readdir($directory)) !== false) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')
                || ($after !== null && strcmp($entry, $after) <= 0)) {
                continue;
            }
            $source = $publicRoot . DIRECTORY_SEPARATOR . $entry;
            clearstatcache(true, $source);
            $sourceInfo = @lstat($source);
            if (!is_array($sourceInfo) || (($sourceInfo['mode'] & 0170000) !== 0100000)
                || is_link($source) || realpath(dirname($source)) !== $publicRoot) {
                continue;
            }
            $entries[] = ['name' => $entry, 'info' => $sourceInfo];
            usort($entries, static fn(array $left, array $right): int => strcmp($left['name'], $right['name']));
            if (count($entries) > $limit + 1) {
                array_pop($entries);
            }
        }
    } finally {
        closedir($directory);
    }

    $hasMore = count($entries) > $limit;
    if ($hasMore) {
        array_pop($entries);
    }
    $result = ['scanned' => 0, 'imported' => 0, 'duplicates' => 0, 'failed' => 0, 'remaining' => $hasMore ? 1 : 0];
    $lookup = $pdo->prepare('SELECT public_id FROM media_items WHERE stored_name = :stored_name OR content_sha256 = :content_sha256 LIMIT 1');

    foreach ($entries as $candidate) {
        $entry = $candidate['name'];
        $source = $publicRoot . DIRECTORY_SEPARATOR . $entry;
        clearstatcache(true, $source);
        $sourceInfo = $candidate['info'];
        $result['scanned']++;
        $result['next_cursor'] = rtrim(strtr(base64_encode($entry), '+/', '-_'), '=');

        try {
            $originalName = cms_media_original_name($entry);
            if ($originalName !== $entry) {
                throw new InvalidArgumentException('نام فایل رسانه معتبر نیست.');
            }
            $extension = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
            if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'mp4', 'webm'], true)) {
                // The public folder may contain unrelated files. Ignore them without
                // treating every non-media asset (for example PDF or SVG) as a failed import.
                continue;
            }
            $size = (int) $sourceInfo['size'];
            if ($size < 1 || $size !== (int) filesize($source)) {
                throw new InvalidArgumentException('اندازه فایل رسانه معتبر نیست.');
            }
            $sourceHash = hash_file('sha256', $source);
            if (!is_string($sourceHash) || preg_match('/\\A[a-f0-9]{64}\\z/D', $sourceHash) !== 1) {
                throw new RuntimeException('محاسبه اثرانگشت فایل رسانه ناموفق بود.');
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($source);
            $width = null;
            $height = null;

            if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                if ($size > CMS_MEDIA_MAX_BYTES
                    || !is_string($mime) || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    throw new InvalidArgumentException('محتوای تصویر معتبر نیست یا از ۱۰ مگابایت بیشتر است.');
                }
                $image = @getimagesize($source);
                if (!is_array($image) || !isset($image[0], $image[1], $image['mime'])
                    || !is_int($image[0]) || !is_int($image[1])
                    || $image[0] < 1 || $image[1] < 1
                    || $image[0] > CMS_MEDIA_MAX_DIMENSION || $image[1] > CMS_MEDIA_MAX_DIMENSION
                    || ($image[0] * $image[1]) > CMS_MEDIA_MAX_PIXELS
                    || $image['mime'] !== $mime) {
                    throw new InvalidArgumentException('ساختار یا ابعاد تصویر معتبر نیست.');
                }
                $width = $image[0];
                $height = $image[1];
            } else {
                $expectedMime = $extension === 'mp4' ? 'video/mp4' : 'video/webm';
                if ($size > CMS_MEDIA_MAX_VIDEO_BYTES || $mime !== $expectedMime) {
                    throw new InvalidArgumentException('محتوای ویدئو معتبر نیست یا از ۱۰۰ مگابایت بیشتر است.');
                }
                $handle = @fopen($source, 'rb');
                if ($handle === false) {
                    throw new InvalidArgumentException('خواندن محتوای ویدئو ممکن نیست.');
                }
                try {
                    $signature = fread($handle, 12);
                } finally {
                    fclose($handle);
                }
                $validMp4 = $extension === 'mp4' && is_string($signature)
                    && strlen($signature) >= 8 && substr($signature, 4, 4) === 'ftyp';
                $validWebm = $extension === 'webm' && is_string($signature)
                    && str_starts_with($signature, "\x1A\x45\xDF\xA3");
                if (!$validMp4 && !$validWebm) {
                    throw new InvalidArgumentException('امضای محتوای ویدئو معتبر نیست.');
                }
            }

            // Refuse to register a file that was replaced or modified while it
            // was being inspected. The scan never changes the source file.
            clearstatcache(true, $source);
            $finalInfo = @lstat($source);
            $finalHash = hash_file('sha256', $source);
            if (!is_array($finalInfo) || (($finalInfo['mode'] & 0170000) !== 0100000)
                || is_link($source)
                || (int) ($finalInfo['dev'] ?? -1) !== (int) ($sourceInfo['dev'] ?? -2)
                || (int) ($finalInfo['ino'] ?? -1) !== (int) ($sourceInfo['ino'] ?? -2)
                || (int) $finalInfo['size'] !== $size
                || !is_string($finalHash) || !hash_equals($sourceHash, $finalHash)) {
                throw new RuntimeException('فایل رسانه هنگام اسکن تغییر کرده است.');
            }

            $lookup->execute(['stored_name' => $entry, 'content_sha256' => $finalHash]);
            if ($lookup->fetchColumn() !== false) {
                $result['duplicates']++;
                continue;
            }

            $pdo->beginTransaction();
            $commitAttempted = false;
            try {
                if (!function_exists('cms_authorization_lock_permission')
                    || !cms_authorization_lock_permission($pdo, $actorId, 'media.manage')) {
                    throw new RuntimeException('مجوز مدیریت رسانه لغو شده است.');
                }
                $lookup->execute(['stored_name' => $entry, 'content_sha256' => $finalHash]);
                if ($lookup->fetchColumn() !== false) {
                    $pdo->rollBack();
                    $result['duplicates']++;
                    continue;
                }
                $insert = $pdo->prepare(
                    'INSERT INTO media_items
                        (public_id, stored_name, content_sha256, original_name, mime_type, file_size, width, height, alt_text, created_by)
                     VALUES
                        (:public_id, :stored_name, :content_sha256, :original_name, :mime_type, :file_size, :width, :height, :alt_text, :created_by)'
                );
                $publicId = cms_media_new_public_id();
                $insert->execute([
                    'public_id' => $publicId,
                    'stored_name' => $entry,
                    'content_sha256' => $finalHash,
                    'original_name' => $originalName,
                    'mime_type' => $mime,
                    'file_size' => $size,
                    'width' => $width,
                    'height' => $height,
                    'alt_text' => '',
                    'created_by' => $actorId,
                ]);
                if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo,'media',$publicId,'active',$actorId);
                $commitAttempted = true;
                $pdo->commit();
                $result['imported']++;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if (!$commitAttempted) {
                    $lookup->execute(['stored_name' => $entry, 'content_sha256' => $finalHash]);
                    if ($lookup->fetchColumn() !== false) {
                        $result['duplicates']++;
                        continue;
                    }
                }
                throw $exception;
            }
        } catch (Throwable $exception) {
            $result['failed']++;
            error_log('CMS public media directory import failed: ' . $exception->getMessage());
        }
    }

    if ($result['remaining'] === 0) {
        $result['next_cursor'] = null;
    }
    return $result;
}

/** Move legacy private hash-named media into the public, original-filename media directory. */
function cms_media_repository_publicize_item(PDO $pdo, array $item): array
{
    $storedName = (string) ($item['stored_name'] ?? '');
    if (preg_match('/\\A[a-f0-9]{64}\\z/D', $storedName) !== 1) return $item;

    $source = cms_media_resolve_stored_file($storedName);
    $directories = cms_media_storage_directories();
    $extension = match ((string) ($item['mime_type'] ?? '')) {
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'video/mp4' => 'mp4', 'video/webm' => 'webm', default => null,
    };
    if ($extension === null) throw new RuntimeException('نوع رسانه قدیمی پشتیبانی نمی‌شود.');
    $original = cms_media_original_name((string) ($item['original_name'] ?? ''));
    $clientExtension = strtolower((string) pathinfo($original, PATHINFO_EXTENSION));
    $mimeExtensions = match ((string) ($item['mime_type'] ?? '')) {
        'image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp'],
        'video/mp4' => ['mp4'], 'video/webm' => ['webm'], default => [],
    };
    if (in_array($clientExtension, $mimeExtensions, true)) $extension = $clientExtension;
    $base = pathinfo($original, PATHINFO_FILENAME);
    if ($base === '' || $base === '.' || $base === '..') $base = 'media';
    while (strlen($base) > 220) {
        $base = substr($base, 0, -1);
        while ($base !== '' && preg_match('//u', $base) !== 1) $base = substr($base, 0, -1);
    }

    $lock = @fopen($directories['temporary'] . DIRECTORY_SEPARATOR . 'public-name.lock', 'c+b');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        if (is_resource($lock)) fclose($lock);
        throw new RuntimeException('قفل نام‌گذاری رسانه در دسترس نیست.');
    }
    $destination = '';
    $publicStaging = '';
    $commitAttempted = false;
    $staging = $directories['temporary'] . DIRECTORY_SEPARATOR . bin2hex(random_bytes(24)) . '.migrate';
    try {
        $candidate = $base . '.' . $extension;
        $suffix = 1;
        while (file_exists($directories['public_files'] . DIRECTORY_SEPARATOR . $candidate)
            || is_link($directories['public_files'] . DIRECTORY_SEPARATOR . $candidate)) {
            $suffix++;
            $candidate = $base . '-' . $suffix . '.' . $extension;
            if ($suffix > 100000) throw new RuntimeException('تعداد نام‌های تکراری فایل بیش از حد مجاز است.');
        }
        $destination = $directories['public_files'] . DIRECTORY_SEPARATOR . $candidate;
        if (!@copy($source, $staging)) throw new RuntimeException('کپی رسانه قدیمی ناموفق بود.');
        if ((int) filesize($staging) !== (int) $item['file_size']
            || (new finfo(FILEINFO_MIME_TYPE))->file($staging) !== $item['mime_type']) {
            throw new RuntimeException('بررسی نسخه موقت رسانه قدیمی ناموفق بود.');
        }
        $publicStaging = $directories['public_files'] . DIRECTORY_SEPARATOR . '.' . bin2hex(random_bytes(24)) . '.migrate';
        if (file_exists($publicStaging) || is_link($publicStaging) || !@copy($staging, $publicStaging)) {
            throw new RuntimeException('کپی رسانه قدیمی به پوشه عمومی ناموفق بود.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($publicStaging, 0644)) throw new RuntimeException('تنظیم مجوز رسانه ناموفق بود.');
        if ((int) filesize($publicStaging) !== (int) $item['file_size']
            || (new finfo(FILEINFO_MIME_TYPE))->file($publicStaging) !== $item['mime_type']
            || file_exists($destination) || is_link($destination)
            || !@rename($publicStaging, $destination)) {
            throw new RuntimeException('بررسی یا انتقال رسانه قدیمی ناموفق بود.');
        }
        $publicStaging = '';
        $pdo->beginTransaction();
        $update = $pdo->prepare('UPDATE media_items SET stored_name = :stored_name WHERE public_id = :public_id AND stored_name = :old_name');
        $update->execute(['stored_name' => $candidate, 'public_id' => $item['public_id'], 'old_name' => $storedName]);
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();
            throw new RuntimeException('به‌روزرسانی مسیر رسانه قدیمی انجام نشد.');
        }
        $commitAttempted = true;
        $pdo->commit();
        @unlink($source);
        $item['stored_name'] = $candidate;
        return $item;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!$commitAttempted && $destination !== '' && is_file($destination) && !is_link($destination)) @unlink($destination);
        throw $exception;
    } finally {
        if (is_file($staging) && !is_link($staging)) @unlink($staging);
        if ($publicStaging !== '' && is_file($publicStaging) && !is_link($publicStaging)) @unlink($publicStaging);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Backfill missing media SHA-256 values in a bounded, resumable batch.
 * Files are hashed before the short SQL transaction; conditional updates prevent stale metadata writes.
 *
 * @return array{scanned:int,updated:int,failed:int,next_cursor:int,remaining:bool}
 */
function cms_media_repository_backfill_content_sha256(PDO $pdo, int $actorId, int $limit = 20, int $afterId = 0): array
{
    if ($actorId < 1 || $pdo->inTransaction() || $limit < 1 || $limit > 20 || $afterId < 0) {
        throw new InvalidArgumentException('پارامترهای تکمیل هش رسانه معتبر نیستند.');
    }
    $query = $pdo->prepare(
        'SELECT id, stored_name, mime_type, file_size
         FROM media_items
         WHERE content_sha256 IS NULL AND id > :after_id
         ORDER BY id ASC LIMIT :limit'
    );
    $query->bindValue(':after_id', $afterId, PDO::PARAM_INT);
    $query->bindValue(':limit', $limit + 1, PDO::PARAM_INT);
    $query->execute();
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    $hasMore = count($rows) > $limit;
    if ($hasMore) array_pop($rows);

    $result = ['scanned' => 0, 'updated' => 0, 'failed' => 0, 'next_cursor' => $afterId, 'remaining' => $hasMore];
    $bytes = 0;
    $budgetStopped = false;
    $byteBudget = 52_428_800;
    $digests = [];
    foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        $size = (int) ($row['file_size'] ?? 0);
        if ($id < 1 || $size < 1 || $size > CMS_MEDIA_MAX_VIDEO_BYTES) {
            $result['failed']++;
            if ($id > 0) $result['next_cursor'] = $id;
            continue;
        }
        if ($bytes > 0 && $bytes + $size > $byteBudget) {
            $budgetStopped = true;
            break;
        }
        $result['scanned']++;
        $result['next_cursor'] = $id;
        $bytes += $size;
        try {
            $storedName = (string) ($row['stored_name'] ?? '');
            $mime = (string) ($row['mime_type'] ?? '');
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'], true)) {
                throw new RuntimeException('نوع رسانه پشتیبانی نمی‌شود.');
            }
            $path = cms_media_resolve_stored_file($storedName);
            clearstatcache(true, $path);
            $info = @lstat($path);
            if (!is_array($info) || (($info['mode'] & 0170000) !== 0100000)
                || is_link($path) || (int) $info['size'] !== $size
                || (new finfo(FILEINFO_MIME_TYPE))->file($path) !== $mime) {
                throw new RuntimeException('فایل واقعی با مشخصات ثبت‌شده رسانه مطابقت ندارد.');
            }
            $digest = hash_file('sha256', $path);
            if (!is_string($digest) || preg_match('/\\A[a-f0-9]{64}\\z/D', $digest) !== 1) {
                throw new RuntimeException('محاسبه SHA-256 رسانه ناموفق بود.');
            }
            $digests[] = ['id' => $id, 'stored_name' => $storedName, 'mime_type' => $mime, 'file_size' => $size, 'digest' => $digest];
        } catch (Throwable $exception) {
            $result['failed']++;
            error_log('Media SHA-256 backfill failed for media id ' . $id . ': ' . $exception->getMessage());
        }
    }

    if ($digests !== []) {
        $pdo->beginTransaction();
        try {
            if (!function_exists('cms_authorization_lock_permission')
                || !cms_authorization_lock_permission($pdo, $actorId, 'media.manage')) {
                throw new RuntimeException('مجوز مدیریت رسانه برای تکمیل هش لغو شده است.');
            }
            $update = $pdo->prepare(
                'UPDATE media_items SET content_sha256 = :digest
                 WHERE id = :id AND stored_name = :stored_name AND mime_type = :mime_type
                   AND file_size = :file_size AND content_sha256 IS NULL'
            );
            foreach ($digests as $item) {
                $update->execute([
                    'digest' => $item['digest'], 'id' => $item['id'],
                    'stored_name' => $item['stored_name'], 'mime_type' => $item['mime_type'],
                    'file_size' => $item['file_size'],
                ]);
                if ($update->rowCount() === 1) $result['updated']++;
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        }
    }
    if ($hasMore || $budgetStopped) $result['remaining'] = true;
    return $result;
}

/** Return a direct, readable URL for public media, retaining the legacy route until migrated. */
/**
 * Return the canonical browser favicon link from the saved site setting.
 * The selected image remains owned by the media library; this only resolves its public URL.
 */
function cms_media_repository_favicon_link(PDO $pdo): string
{
    require_once __DIR__ . '/settings_repository.php';
    $settings = cms_settings_repository_get($pdo);
    $publicId = $settings['favicon_media_public_id'] ?? null;
    if (!is_string($publicId) || preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $publicId) !== 1) return '';
    // Read only the public metadata here. Do not trigger legacy-media migration
    // while a multilingual worker may already hold a transaction.
    $lookup = $pdo->prepare(
        "SELECT public_id, stored_name, mime_type FROM media_items
         WHERE public_id = :public_id LIMIT 1"
    );
    $lookup->execute(['public_id' => $publicId]);
    $item = $lookup->fetch(PDO::FETCH_ASSOC);
    if (!is_array($item)
        || !in_array((string) ($item['mime_type'] ?? ''), ['image/png', 'image/jpeg', 'image/webp'], true)) return '';
    $url = cms_media_public_url($item);
    if ($url === '' || !str_starts_with($url, '/') || str_starts_with($url, '//')) return '';
    return '<link rel="icon" href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '" type="' . htmlspecialchars((string) $item['mime_type'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
}

/**
 * Publish the favicon link separately so database-free static delivery can apply
 * the current setting to every existing language/page without rewriting translations.
 */
function cms_media_repository_sync_favicon_manifest(PDO $pdo): void
{
    $root = dirname(__DIR__);
    $published = $root . DIRECTORY_SEPARATOR . 'published';
    if (is_link($published)) throw new RuntimeException('پوشه خروجی عمومی برای فایکون معتبر نیست.');
    if (!is_dir($published) && !@mkdir($published, 0755, true) && !is_dir($published)) {
        throw new RuntimeException('پوشه خروجی عمومی برای فایکون ساخته نشد.');
    }
    $target = $published . DIRECTORY_SEPARATOR . 'site-favicon.html';
    if (is_link($target)) throw new RuntimeException('فایل تنظیم فایکون عمومی معتبر نیست.');
    $fragment = cms_media_repository_favicon_link($pdo);
    if ($fragment === '') {
        if (is_file($target) && !@unlink($target)) throw new RuntimeException('فایکون قبلی از خروجی عمومی حذف نشد.');
        return;
    }
    $temporary = $published . DIRECTORY_SEPARATOR . '.site-favicon-' . bin2hex(random_bytes(12)) . '.tmp';
    try {
        if (file_put_contents($temporary, $fragment, LOCK_EX) !== strlen($fragment)) {
            throw new RuntimeException('فایل موقت فایکون کامل نوشته نشد.');
        }
        if (is_link($target)) throw new RuntimeException('فایل تنظیم فایکون عمومی معتبر نیست.');
        // POSIX rename atomically replaces an existing regular file. Some
        // Windows filesystems do not; use a recoverable backup only as fallback.
        if (!@rename($temporary, $target)) {
            if (!is_file($target) || is_link($target)) {
                throw new RuntimeException('فایل تنظیم فایکون عمومی منتشر نشد.');
            }
            $backup = $published . DIRECTORY_SEPARATOR . '.site-favicon-' . bin2hex(random_bytes(12)) . '.bak';
            if (!@rename($target, $backup)) {
                throw new RuntimeException('فایل فایکون قبلی برای جایگزینی امن پشتیبان‌گیری نشد.');
            }
            if (!@rename($temporary, $target)) {
                @rename($backup, $target);
                throw new RuntimeException('فایل تنظیم فایکون عمومی منتشر نشد؛ نسخه قبلی بازیابی شد.');
            }
            if (is_file($backup) && !is_link($backup)) @unlink($backup);
        }
    } finally {
        if (is_file($temporary) && !is_link($temporary)) @unlink($temporary);
    }
}

function cms_media_public_url(array $item): string
{
    $storedName = (string) ($item['stored_name'] ?? '');
    if (preg_match('/\\A[A-Za-z0-9_\\p{L}\\p{N}][A-Za-z0-9._ \\p{L}\\p{N}-]{0,254}\\.(?:jpg|jpeg|png|webp|mp4|webm)\\z/uD', $storedName) === 1
        && !str_contains($storedName, '..')) {
        return rtrim((string) CMS_BASE_PATH, '/') . '/media/' . rawurlencode($storedName);
    }
    return rtrim((string) CMS_BASE_PATH, '/') . '/media.php?id=' . rawurlencode((string) ($item['public_id'] ?? ''));
}

/** A portable media resolution failure with a stable transfer error code and JSON path. */
final class CmsMediaTransferResolutionException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly string $jsonPath,
        string $message
    ) {
        parent::__construct($message);
    }
}

/**
 * Resolve a transfer descriptor to an existing destination media item.
 * Uses the digest index, checks at most two deterministic candidates, and never mutates media or files.
 *
 * @return array{id:int,public_id:string,url:string,sha256:string,mime_type:string,byte_size:int,filename:string,alt_text:string,role:string}
 */
function cms_media_repository_resolve_transfer_media(PDO $pdo, stdClass $descriptor, string $jsonPath): array
{
    $allowedKeys = ['sha256', 'mime_type', 'byte_size', 'filename', 'alt_text', 'role'];
    $keys = array_keys(get_object_vars($descriptor));
    sort($keys);
    $expectedKeys = $allowedKeys;
    sort($expectedKeys);
    if ($keys !== $expectedKeys) {
        throw new CmsMediaTransferResolutionException('schema.invalid_descriptor', $jsonPath, 'ساختار شناسه قابل‌حمل رسانه معتبر نیست.');
    }

    $sha256 = $descriptor->sha256;
    $mime = $descriptor->mime_type;
    $size = $descriptor->byte_size;
    $filename = $descriptor->filename;
    $altText = $descriptor->alt_text;
    $role = $descriptor->role;
    $mimeLimits = [
        'image/jpeg' => CMS_MEDIA_MAX_BYTES,
        'image/png' => CMS_MEDIA_MAX_BYTES,
        'image/webp' => CMS_MEDIA_MAX_BYTES,
        'video/mp4' => CMS_MEDIA_MAX_VIDEO_BYTES,
        'video/webm' => CMS_MEDIA_MAX_VIDEO_BYTES,
    ];
    if (!is_string($sha256) || preg_match('/\\A[a-f0-9]{64}\\z/D', $sha256) !== 1) {
        throw new CmsMediaTransferResolutionException('media.digest_invalid', $jsonPath . '.sha256', 'هش SHA-256 رسانه معتبر نیست.');
    }
    if (!is_string($mime) || !isset($mimeLimits[$mime])) {
        throw new CmsMediaTransferResolutionException('media.mime_invalid', $jsonPath . '.mime_type', 'نوع MIME رسانه پشتیبانی نمی‌شود.');
    }
    if (!is_int($size) || $size < 1 || $size > $mimeLimits[$mime]) {
        throw new CmsMediaTransferResolutionException('media.size_invalid', $jsonPath . '.byte_size', 'اندازه رسانه با محدودیت نوع فایل سازگار نیست.');
    }
    if (!is_string($filename) || $filename === '' || strlen($filename) > 255
        || preg_match('//u', $filename) !== 1 || preg_match('/[\\x00-\\x1f\\x7f\\\\\/]/u', $filename) === 1
        || $filename === '.' || $filename === '..') {
        throw new CmsMediaTransferResolutionException('media.filename_invalid', $jsonPath . '.filename', 'نام نمایشی رسانه معتبر نیست.');
    }
    if (!is_string($altText) || strlen($altText) > 500 || preg_match('//u', $altText) !== 1) {
        throw new CmsMediaTransferResolutionException('media.alt_invalid', $jsonPath . '.alt_text', 'متن جایگزین رسانه معتبر نیست.');
    }
    if (!is_string($role) || !in_array($role, ['featured_image', 'section_image', 'video', 'video_poster'], true)) {
        throw new CmsMediaTransferResolutionException('media.role_invalid', $jsonPath . '.role', 'نقش رسانه پشتیبانی نمی‌شود.');
    }
    $isImageRole = in_array($role, ['featured_image', 'section_image', 'video_poster'], true);
    if (($isImageRole && !str_starts_with($mime, 'image/'))
        || ($role === 'video' && !str_starts_with($mime, 'video/'))) {
        throw new CmsMediaTransferResolutionException('media.role_mismatch', $jsonPath . '.mime_type', 'نقش رسانه با نوع فایل انتخاب‌شده سازگار نیست.');
    }

    if (cms_media_repository_transfer_has_digest_column($pdo)) {
        $query = $pdo->prepare(
            'SELECT id, public_id, stored_name, mime_type, file_size
             FROM media_items
             WHERE content_sha256 = :sha256 AND mime_type = :mime_type AND file_size = :file_size
             ORDER BY id ASC LIMIT 2'
        );
        $query->execute(['sha256' => $sha256, 'mime_type' => $mime, 'file_size' => $size]);
        $candidates = $query->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($candidates) || $candidates === []) {
            $digestQuery = $pdo->prepare(
                'SELECT mime_type, file_size FROM media_items WHERE content_sha256 = :sha256 ORDER BY id ASC LIMIT 1'
            );
            $digestQuery->execute(['sha256' => $sha256]);
            $metadata = $digestQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($metadata)) {
                throw new CmsMediaTransferResolutionException('media.not_found', $jsonPath, 'رسانه‌ای با این شناسه محتوایی در کتابخانه مقصد پیدا نشد.');
            }
            if ((string) $metadata['mime_type'] !== $mime) {
                throw new CmsMediaTransferResolutionException('media.mime_mismatch', $jsonPath . '.mime_type', 'نوع MIME رسانه مقصد با فایل انتقالی یکسان نیست.');
            }
            throw new CmsMediaTransferResolutionException('media.size_mismatch', $jsonPath . '.byte_size', 'اندازه رسانه مقصد با فایل انتقالی یکسان نیست.');
        }
    } else {
        // Pre-migration-022 installations have no digest index. Find a bounded
        // set by MIME and size, then verify each physical file's SHA-256 below.
        // Never trust stored_name or metadata alone as proof of file identity.
        $query = $pdo->prepare(
            'SELECT id, public_id, stored_name, mime_type, file_size
             FROM media_items
             WHERE mime_type = :mime_type AND file_size = :file_size
             ORDER BY id ASC LIMIT 1000'
        );
        $query->execute(['mime_type' => $mime, 'file_size' => $size]);
        $candidates = $query->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($candidates) || $candidates === []) {
            $mimeQuery = $pdo->prepare(
                'SELECT file_size FROM media_items WHERE mime_type = :mime_type ORDER BY id ASC LIMIT 1'
            );
            $mimeQuery->execute(['mime_type' => $mime]);
            $knownSize = $mimeQuery->fetchColumn();
            if ($knownSize === false) {
                throw new CmsMediaTransferResolutionException('media.not_found', $jsonPath, 'رسانه‌ای با این نوع و اندازه در کتابخانه مقصد پیدا نشد.');
            }
            throw new CmsMediaTransferResolutionException('media.size_mismatch', $jsonPath . '.byte_size', 'اندازه رسانه مقصد با فایل انتقالی یکسان نیست.');
        }
    }

    $selected = null;
    foreach ($candidates as $candidate) {
        try {
            $storedName = (string) ($candidate['stored_name'] ?? '');
            $path = cms_media_resolve_stored_file($storedName);
            clearstatcache(true, $path);
            $before = @lstat($path);
            if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000) || is_link($path)
                || (int) $before['size'] !== $size || (new finfo(FILEINFO_MIME_TYPE))->file($path) !== $mime) {
                continue;
            }
            $handle = @fopen($path, 'rb');
            if ($handle === false) continue;
            try {
                $opened = fstat($handle);
                if (!is_array($opened) || (($opened['mode'] & 0170000) !== 0100000)
                    || (int) $opened['size'] !== $size
                    || (int) $opened['ino'] !== (int) $before['ino']
                    || (int) $opened['dev'] !== (int) $before['dev']) continue;
                $context = hash_init('sha256');
                $readBytes = hash_update_stream($context, $handle);
                $actualDigest = hash_final($context);
                if ($readBytes !== $size || !hash_equals($sha256, $actualDigest)) continue;
                $after = fstat($handle);
                if (!is_array($after) || (int) $after['ino'] !== (int) $opened['ino']
                    || (int) $after['dev'] !== (int) $opened['dev'] || (int) $after['size'] !== $size) continue;
            } finally {
                fclose($handle);
            }
            $selected = $candidate;
            break;
        } catch (Throwable $exception) {
            // A stale or unreadable candidate is not a match; the next bounded duplicate may still be valid.
            continue;
        }
    }
    if (!is_array($selected)) {
        throw new CmsMediaTransferResolutionException('media.digest_mismatch', $jsonPath . '.sha256', 'فایل فیزیکی رسانه مقصد با هش، نوع یا اندازه ثبت‌شده مطابقت ندارد.');
    }

    $item = [
        'public_id' => (string) $selected['public_id'],
        'stored_name' => (string) $selected['stored_name'],
    ];
    return [
        'id' => (int) $selected['id'],
        'public_id' => $item['public_id'],
        'url' => cms_media_public_url($item),
        'sha256' => $sha256,
        'mime_type' => $mime,
        'byte_size' => $size,
        'filename' => $filename,
        'alt_text' => $altText,
        'role' => $role,
    ];
}

/**
 * Detect the optional SHA-256 column without making portable export depend on migration 022.
 * The file is always hashed during export; this column is only an additional integrity check.
 */
function cms_media_repository_transfer_has_digest_column(PDO $pdo): bool
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $columns = $pdo->query('PRAGMA table_info(media_items)')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($columns as $column) {
            if (($column['name'] ?? null) === 'content_sha256') return true;
        }
        return false;
    }
    if ($driver === 'mysql') {
        $statement = $pdo->prepare(
            "SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'media_items'
               AND COLUMN_NAME = 'content_sha256'
             LIMIT 1"
        );
        $statement->execute();
        return $statement->fetchColumn() !== false;
    }
    return false;
}

/**
 * Verify a source media row without invoking publicize_item (which may migrate legacy files).
 * Export is strictly read-only: it never changes the media row or physical file.
 */
function cms_media_repository_export_transfer_media_row(
    PDO $pdo,
    array $item,
    string $altText,
    string $role,
    string $jsonPath
): array {
    $id = (string) ($item['public_id'] ?? '');
    $storedName = (string) ($item['stored_name'] ?? '');
    $mime = (string) ($item['mime_type'] ?? '');
    $size = (int) ($item['file_size'] ?? 0);
    $filename = (string) ($item['original_name'] ?? '');
    $limits = [
        'image/jpeg' => CMS_MEDIA_MAX_BYTES, 'image/png' => CMS_MEDIA_MAX_BYTES,
        'image/webp' => CMS_MEDIA_MAX_BYTES, 'video/mp4' => CMS_MEDIA_MAX_VIDEO_BYTES,
        'video/webm' => CMS_MEDIA_MAX_VIDEO_BYTES,
    ];
    if (!cms_media_public_id_is_valid($id) || !isset($limits[$mime]) || $size < 1 || $size > $limits[$mime]
        || !in_array($role, ['featured_image', 'section_image', 'video', 'video_poster'], true)) {
        throw new CmsMediaTransferResolutionException('media.source_metadata_invalid', $jsonPath, 'مشخصات ثبت‌شده رسانه مبدأ برای انتقال معتبر نیست.');
    }
    $imageRole = in_array($role, ['featured_image', 'section_image', 'video_poster'], true);
    if (($imageRole && !str_starts_with($mime, 'image/'))
        || ($role === 'video' && !str_starts_with($mime, 'video/'))) {
        throw new CmsMediaTransferResolutionException('media.role_mismatch', $jsonPath . '.mime_type', 'نوع فایل رسانه با محل استفاده آن سازگار نیست.');
    }
    if (!is_string($altText) || strlen($altText) > 500 || preg_match('//u', $altText) !== 1) {
        throw new CmsMediaTransferResolutionException('media.alt_invalid', $jsonPath . '.alt_text', 'متن جایگزین رسانه معتبر نیست.');
    }
    try {
        $filename = cms_media_original_name($filename);
        if ($filename === '' || strlen($filename) > 255 || preg_match('//u', $filename) !== 1
            || preg_match('/[\\x00-\\x1f\\x7f\\\\\\/]/u', $filename) === 1) {
            throw new InvalidArgumentException('Invalid display filename.');
        }
        $path = cms_media_resolve_stored_file($storedName);
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000) || is_link($path)
            || (int) $before['size'] !== $size || (new finfo(FILEINFO_MIME_TYPE))->file($path) !== $mime) {
            throw new RuntimeException('Source media file does not match its database metadata.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) throw new RuntimeException('Source media file cannot be opened.');
        try {
            $opened = fstat($handle);
            if (!is_array($opened) || (($opened['mode'] & 0170000) !== 0100000)
                || (int) $opened['size'] !== $size
                || (int) $opened['ino'] !== (int) $before['ino']
                || (int) $opened['dev'] !== (int) $before['dev']) {
                throw new RuntimeException('Source media file changed while opening.');
            }
            $context = hash_init('sha256');
            $readBytes = hash_update_stream($context, $handle);
            $digest = hash_final($context);
            $after = fstat($handle);
            if ($readBytes !== $size || !is_array($after)
                || (int) $after['ino'] !== (int) $opened['ino']
                || (int) $after['dev'] !== (int) $opened['dev']
                || (int) $after['size'] !== $size) {
                throw new RuntimeException('Source media file changed while hashing.');
            }
        } finally {
            fclose($handle);
        }
        $recordedDigest = $item['content_sha256'] ?? null;
        if ($recordedDigest !== null && (!is_string($recordedDigest)
            || preg_match('/\\A[a-f0-9]{64}\\z/D', $recordedDigest) !== 1
            || !hash_equals($recordedDigest, $digest))) {
            throw new RuntimeException('Source media digest does not match the stored digest.');
        }
    } catch (Throwable $exception) {
        throw new CmsMediaTransferResolutionException('media.source_unreadable', $jsonPath, 'رسانه مبدأ خراب، مفقود یا ناسازگار است و امکان خروجی‌گیری امن ندارد.');
    }
    return [
        'sha256' => $digest, 'mime_type' => $mime, 'byte_size' => $size,
        'filename' => $filename, 'alt_text' => $altText, 'role' => $role,
    ];
}

/** Export media referenced by its source-local public identifier, without publicizing legacy files. */
function cms_media_repository_export_transfer_media(
    PDO $pdo,
    string $publicId,
    string $altText,
    string $role,
    string $jsonPath
): array {
    if (!cms_media_public_id_is_valid($publicId)) {
        throw new CmsMediaTransferResolutionException('media.source_id_invalid', $jsonPath, 'شناسه رسانه مبدأ معتبر نیست.');
    }
    $columns = 'id, public_id, stored_name, original_name, mime_type, file_size';
    if (cms_media_repository_transfer_has_digest_column($pdo)) $columns .= ', content_sha256';
    $query = $pdo->prepare(
        'SELECT ' . $columns . ' FROM media_items WHERE public_id = :public_id LIMIT 1'
    );
    $query->execute(['public_id' => $publicId]);
    $item = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($item)) {
        throw new CmsMediaTransferResolutionException('media.source_not_found', $jsonPath, 'رسانه ارجاع‌شده در کتابخانه مبدأ پیدا نشد.');
    }
    return cms_media_repository_export_transfer_media_row($pdo, $item, $altText, $role, $jsonPath);
}

/** Resolve only first-party CMS media URLs to their existing source media row. */
function cms_media_repository_export_transfer_media_from_url(
    PDO $pdo,
    string $url,
    string $altText,
    string $role,
    string $jsonPath
): array {
    if ($url === '' || strlen($url) > 2048) {
        throw new CmsMediaTransferResolutionException('media.source_url_invalid', $jsonPath, 'نشانی رسانه مبدأ معتبر نیست.');
    }
    try { $parts = parse_url($url); } catch (ValueError) { $parts = false; }
    if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user'])
        || isset($parts['pass']) || isset($parts['fragment'])) {
        throw new CmsMediaTransferResolutionException('media.external_not_portable', $jsonPath, 'رسانه خارجی یا نشانی غیرمحلی بدون دریافت فایل قابل انتقال نیست.');
    }
    $base = rtrim((string) CMS_BASE_PATH, '/');
    $mediaPhpPath = $base . '/media.php';
    $path = (string) ($parts['path'] ?? '');
    if ($path === $mediaPhpPath) {
        $queryString = (string) ($parts['query'] ?? '');
        if (preg_match('/\\Aid=([0-9A-HJKMNP-TV-Z]{26})\\z/D', $queryString, $match) !== 1) {
            throw new CmsMediaTransferResolutionException('media.source_url_invalid', $jsonPath, 'شناسه مسیر رسانه مبدأ معتبر نیست.');
        }
        return cms_media_repository_export_transfer_media($pdo, $match[1], $altText, $role, $jsonPath);
    }
    $prefix = $base . '/media/';
    if (!str_starts_with($path, $prefix) || isset($parts['query'])) {
        throw new CmsMediaTransferResolutionException('media.source_url_invalid', $jsonPath, 'نشانی رسانه به کتابخانه محلی این نصب تعلق ندارد.');
    }
    $encodedName = substr($path, strlen($prefix));
    if ($encodedName === '' || str_contains($encodedName, '/') || preg_match('/%(?![0-9a-f]{2})/i', $encodedName) === 1) {
        throw new CmsMediaTransferResolutionException('media.source_url_invalid', $jsonPath, 'مسیر فایل رسانه مبدأ معتبر نیست.');
    }
    $storedName = rawurldecode($encodedName);
    if (rawurlencode($storedName) !== $encodedName) {
        throw new CmsMediaTransferResolutionException('media.source_url_invalid', $jsonPath, 'کدگذاری نام فایل رسانه مبدأ استاندارد نیست.');
    }
    $columns = 'id, public_id, stored_name, original_name, mime_type, file_size';
    if (cms_media_repository_transfer_has_digest_column($pdo)) $columns .= ', content_sha256';
    $query = $pdo->prepare(
        'SELECT ' . $columns . ' FROM media_items WHERE stored_name = :stored_name LIMIT 1'
    );
    $query->execute(['stored_name' => $storedName]);
    $item = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($item)) {
        throw new CmsMediaTransferResolutionException('media.source_not_found', $jsonPath, 'فایل ارجاع‌شده در کتابخانه رسانه مبدأ ثبت نشده است.');
    }
    return cms_media_repository_export_transfer_media_row($pdo, $item, $altText, $role, $jsonPath);
}

/** Fetch one media record using its public identifier. */
/** Build a strong media ETag from the persisted content digest and immutable file metadata. */
function cms_media_http_etag(array $item, array $stat): string
{
    $contentHash = (string) ($item['content_sha256'] ?? '');
    $size = filter_var($item['file_size'] ?? null, FILTER_VALIDATE_INT);
    $mtime = filter_var($stat['mtime'] ?? null, FILTER_VALIDATE_INT);
    $ctime = filter_var($stat['ctime'] ?? null, FILTER_VALIDATE_INT);
    $inode = filter_var($stat['ino'] ?? null, FILTER_VALIDATE_INT);
    $device = filter_var($stat['dev'] ?? null, FILTER_VALIDATE_INT);
    if (preg_match('/\\A[a-f0-9]{64}\\z/D', $contentHash) !== 1
        || $size === false || $size < 1
        || $mtime === false || $mtime < 0
        || $ctime === false || $ctime < 0
        || $inode === false || $inode < 0
        || $device === false || $device < 0) {
        throw new InvalidArgumentException('اطلاعات ETag رسانه معتبر نیست.');
    }
    return '"' . hash('sha256', implode(':', [
        $contentHash,
        (string) $size,
        (string) $mtime,
        (string) $ctime,
        (string) $device,
        (string) $inode,
    ])) . '"';
}

function cms_media_repository_find(PDO $pdo, string $publicId): ?array
{
    if (!cms_media_public_id_is_valid($publicId)) {
        return null;
    }
    $statement = $pdo->prepare(
        'SELECT id, public_id, stored_name, content_sha256, original_name, mime_type, file_size,
                width, height, alt_text, created_by, created_at
         FROM media_items WHERE public_id = :public_id LIMIT 1'
    );
    $statement->execute(['public_id' => $publicId]);
    $item = $statement->fetch();
    return is_array($item) ? cms_media_repository_publicize_item($pdo, $item) : null;
}

/** Validate bounded library filters before building a parameterized query. */
function cms_media_repository_filters(mixed $search, mixed $mimeType): array
{
    if (!is_string($search) || !is_string($mimeType)
        || preg_match('//u', $search) !== 1
        || preg_match('/[\\x00-\\x1F\\x7F]/', $search) === 1
        || strlen($search) > 200
        || !in_array($mimeType, ['', 'supported', 'image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm', 'video', 'image'], true)) {
        throw new InvalidArgumentException('فیلترهای کتابخانه رسانه معتبر نیستند.');
    }
    return ['search' => trim($search), 'mime_type' => $mimeType];
}

/** Build only fixed, allow-listed WHERE clauses for media search and MIME filtering. */
function cms_media_repository_where(array $filters): array
{
    $filters = cms_media_repository_filters($filters['search'] ?? '', $filters['mime_type'] ?? '');
    $conditions = [];
    $parameters = [];
    if ($filters['search'] !== '') {
        // INSTR treats %, _ and backslashes as literal search characters.
        $conditions[] = '(INSTR(original_name, :search_name) > 0 OR INSTR(alt_text, :search_alt) > 0)';
        $parameters['search_name'] = $filters['search'];
        $parameters['search_alt'] = $filters['search'];
    }
    if ($filters['mime_type'] === 'supported') {
        $conditions[] = "mime_type IN ('image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm')";
    } elseif ($filters['mime_type'] === 'video') {
        $conditions[] = "mime_type LIKE 'video/%'";
    } elseif ($filters['mime_type'] === 'image') {
        $conditions[] = "mime_type LIKE 'image/%'";
    } elseif ($filters['mime_type'] !== '') {
        $conditions[] = 'mime_type = :mime_type';
        $parameters['mime_type'] = $filters['mime_type'];
    }
    return [
        'sql' => $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions),
        'parameters' => $parameters,
        'filters' => $filters,
    ];
}

/** Count matching media records for accurate bounded pagination. */
function cms_media_repository_count(PDO $pdo, array $filters = []): int
{
    $where = cms_media_repository_where($filters);
    $statement = $pdo->prepare('SELECT COUNT(*) FROM media_items' . $where['sql']);
    $statement->execute($where['parameters']);
    return (int) $statement->fetchColumn();
}

/** List media newest first with bounded pagination and parameterized filters. */
function cms_media_repository_list(PDO $pdo, int $page = 1, int $perPage = 48, array $filters = []): array
{
    if ($page < 1 || $page > 100000 || $perPage < 1 || $perPage > 100) {
        throw new InvalidArgumentException('صفحه‌بندی کتابخانه رسانه معتبر نیست.');
    }
    $where = cms_media_repository_where($filters);
    $offset = ($page - 1) * $perPage;
    $statement = $pdo->prepare(
        'SELECT public_id, stored_name, original_name, mime_type, file_size, width, height, alt_text, created_at
         FROM media_items' . $where['sql'] . ' ORDER BY id DESC LIMIT :limit OFFSET :offset'
    );
    foreach ($where['parameters'] as $name => $value) {
        $statement->bindValue(':' . $name, $value, PDO::PARAM_STR);
    }
    $statement->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
    $statement->execute();
    $items = $statement->fetchAll();
    foreach ($items as $index => $item) {
        try {
            $items[$index] = cms_media_repository_publicize_item($pdo, $item);
        } catch (Throwable $exception) {
            error_log('Legacy media public migration deferred for ' . (string) ($item['public_id'] ?? '') . ': ' . get_class($exception) . ': ' . $exception->getMessage());
        }
    }
    return $items;
}

/** Update only the accessible text field; the stored file identity is immutable. */
function cms_media_repository_update_alt(PDO $pdo, string $publicId, string $altText): bool
{
    if (!cms_media_public_id_is_valid($publicId)) {
        throw new InvalidArgumentException('شناسه رسانه معتبر نیست.');
    }
    $altText = cms_media_alt_text_validate($altText);
    $statement = $pdo->prepare(
        'UPDATE media_items SET alt_text = :alt_text WHERE public_id = :public_id'
    );
    $statement->execute(['alt_text' => $altText, 'public_id' => $publicId]);
    $found = $statement->rowCount() === 1 || cms_media_repository_find($pdo, $publicId) !== null;
    if ($found && function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo,'media',$publicId,'active');
    return $found;
}

/**
 * Lock one media row for the duration of a content write or media deletion.
 * MySQL uses row-level FOR UPDATE; SQLite takes its write lock with a no-op update.
 */
function cms_media_repository_lock_item(PDO $pdo, string $publicId): ?array
{
    if (!$pdo->inTransaction() || !cms_media_public_id_is_valid($publicId)) {
        throw new InvalidArgumentException('A media row lock requires an active transaction and valid identifier.');
    }
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        $statement = $pdo->prepare(
            'SELECT id, public_id, stored_name, mime_type FROM media_items WHERE public_id = :public_id LIMIT 1 FOR UPDATE'
        );
    } elseif ($driver === 'sqlite') {
        $writeLock = $pdo->prepare('UPDATE media_items SET alt_text = alt_text WHERE public_id = :public_id');
        $writeLock->execute(['public_id' => $publicId]);
        $statement = $pdo->prepare(
            'SELECT id, public_id, stored_name, mime_type FROM media_items WHERE public_id = :public_id LIMIT 1'
        );
    } else {
        throw new RuntimeException('The active database driver cannot guarantee media row locking.');
    }
    if ($driver === 'mysql') $statement->execute(['public_id' => $publicId]);
    else $statement->execute(['public_id' => $publicId]);
    $item = $statement->fetch(PDO::FETCH_ASSOC);
    return is_array($item) ? $item : null;
}

/**
 * Lock every registered media row referenced by a new/current source before
 * writing its JSON. This shares the same media-row lock order as deletion.
 */
/** Normalize HTML-embedded references before matching local media routes or filenames. */
function cms_media_repository_normalize_reference_value(string $value): string
{
    $normalized = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    for ($pass = 0; $pass < 3; $pass++) {
        $decoded = rawurldecode($normalized);
        if ($decoded === $normalized) {
            break;
        }
        $normalized = $decoded;
    }
    return $normalized;
}

function cms_media_repository_lock_content_references(PDO $pdo, array $content): void
{
    if (!$pdo->inTransaction()) {
        throw new InvalidArgumentException('Content media references must be locked inside the content transaction.');
    }
    $requiredIds = [];
    $idPaths = [];
    $fileNames = [];
    $fileNamePaths = [];
    $hasNextSource = array_key_exists('next_source', $content);
    $hasPreviousSource = array_key_exists('previous_source', $content);
    $walk = static function (mixed $value, string $key = '', string $path = '$') use (&$walk, &$requiredIds, &$idPaths, &$fileNames, &$fileNamePaths): void {
        if (is_array($value)) {
            if ($key === 'featured_image' && is_string($value['id'] ?? null)) {
                $id = $value['id'];
                $requiredIds[] = $id;
                $idPaths[$id][] = $path . '.id';
            }
            foreach ($value as $childKey => $child) {
                $segment = is_int($childKey) ? '[' . $childKey . ']' : '.' . $childKey;
                $walk($child, is_string($childKey) ? $childKey : '', $path . $segment);
            }
            return;
        }
        if (!is_string($value)) return;
        // Match the same decoded representation that deletion scans.
        $normalized = cms_media_repository_normalize_reference_value($value);
        $isLocalMediaRoute = preg_match('~(?:^|[\\s\\x22\\x27(=])/(?:[^/?#\\x22\\x27\\s<>]+/)*media\\.php\\?~', $normalized) === 1;
        $requestHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if (!$isLocalMediaRoute && $requestHost !== '') {
            $hostPattern = preg_quote($requestHost, '~');
            $isLocalMediaRoute = preg_match('~(?:https?:)?//'.$hostPattern.'/(?:[^/?#\\x22\\x27\\s<>]+/)*media\\.php\\?~i', $normalized) === 1;
        }
        if ($isLocalMediaRoute) {
            preg_match_all('~[?&]id=([0-9A-HJKMNP-TV-Z]{26})(?:[&#\\x22\\x27\\s<>]|$)~', $normalized, $matches);
            foreach ($matches[1] ?? [] as $id) {
                $requiredIds[] = $id;
                $idPaths[$id][] = $path;
            }
        }
        if (str_contains($normalized, '/media/')) {
            preg_match_all('~/(?:[^/?#\\x22\\x27\\s<>]+/)*media/([^/?#\\x22\\x27\\s<>]+)~u', $normalized, $matches);
            foreach ($matches[1] ?? [] as $encodedName) {
                $name = rawurldecode($encodedName);
                if ($name !== '' && !str_contains($name, '/') && !str_contains($name, '\\')) {
                    $fileNames[] = $name;
                    $fileNamePaths[$name][] = $path;
                }
            }
        }
    };
    $walk($content);

    foreach (array_unique($fileNames) as $fileName) {
        $lookup = $pdo->prepare('SELECT public_id FROM media_items WHERE stored_name = :stored_name ORDER BY id ASC LIMIT 2');
        $lookup->execute(['stored_name' => $fileName]);
        $matches = $lookup->fetchAll(PDO::FETCH_COLUMN);
        if (count($matches) > 1) {
            throw new RuntimeException('A public media filename maps to multiple media records.');
        }
        if (count($matches) === 1) {
            $id = (string) $matches[0];
            $requiredIds[] = $id;
            foreach ($fileNamePaths[$fileName] ?? [] as $path) $idPaths[$id][] = $path;
        }
    }

    $requiredIds = array_values(array_unique($requiredIds));
    sort($requiredIds, SORT_STRING);
    foreach ($requiredIds as $publicId) {
        $paths = array_values(array_unique($idPaths[$publicId] ?? ['$']));
        $referencedByNextSource = $hasNextSource
            ? count(array_filter($paths, static fn (string $path): bool => str_starts_with($path, '$.next_source'))) > 0
            : !$hasPreviousSource;
        $mediaItem = cms_media_public_id_is_valid($publicId)
            ? cms_media_repository_lock_item($pdo, $publicId)
            : null;
        if ($mediaItem === null) {
            // A stale reference in the old source must not prevent an editor
            // from replacing it. Only references retained by the next source
            // (or any reference during content creation) are mandatory.
            if (!$referencedByNextSource) continue;
            throw new InvalidArgumentException(
                'محتوا به رسانه‌ای ارجاع می‌دهد که دیگر در کتابخانه موجود نیست؛ شناسه رسانه: '
                . $publicId . '؛ مسیر داده: ' . implode(', ', $paths) . '؛ رسانه را جایگزین کنید.'
            );
        }
    }
}

/**
 * Hold shared locks on all current content sources while checking current JSON
 * and retained revisions. Callers must release the returned handles only after
 * the media row and physical file have been removed or the operation aborted.
 */
function cms_media_repository_release_content_locks(array $locks): void
{
    foreach ($locks as $lock) {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/** Fail closed if a current source or retained revision still references media. */
function cms_media_repository_lock_references(PDO $pdo, array $item): array
{
    $publicId = (string) ($item['public_id'] ?? '');
    $storedName = (string) ($item['stored_name'] ?? '');
    if (!cms_media_public_id_is_valid($publicId) || $storedName === '') {
        throw new RuntimeException('Media identity could not be verified before deletion.');
    }
    $publicPath = preg_match('/\A[A-Za-z0-9_\p{L}\p{N}][A-Za-z0-9._ \p{L}\p{N}-]{0,254}\.(?:jpg|jpeg|png|webp|mp4|webm)\z/uD', $storedName) === 1
        && !str_contains($storedName, '..') ? '/media/' . $storedName : null;
    $containsReference = static function (mixed $value) use (&$containsReference, $publicId, $publicPath): bool {
        if (is_string($value)) {
            // Content can contain HTML entities, percent-encoded filenames, and
            // media.php URLs with additional query parameters. Normalize those
            // representations before deciding that a file is unreferenced.
            $normalized = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            for ($pass = 0; $pass < 3; $pass++) {
                $decoded = rawurldecode($normalized);
                if ($decoded === $normalized) break;
                $normalized = $decoded;
            }
            if ($publicPath !== null && str_contains($normalized, $publicPath)) return true;
            if (preg_match_all('~/(?:[^/?#\s"\x27<>]+/)*media\.php\?([^#\s"\x27<>)]*)~', $normalized, $matches)) {
                foreach ($matches[1] as $queryString) {
                    $parameters = [];
                    parse_str($queryString, $parameters);
                    if (is_string($parameters['id'] ?? null) && hash_equals($publicId, $parameters['id'])) {
                        return true;
                    }
                }
            }
            return false;
        }
        if (!is_array($value)) return false;
        $featured = $value['featured_image'] ?? null;
        if (is_array($featured) && ($featured['id'] ?? null) === $publicId) return true;
        foreach ($value as $child) {
            if ($containsReference($child)) return true;
        }
        return false;
    };

    $locks = [];
    try {
        // Custom menu/footer HTML is stored in SQL rather than content JSON.
        // Lock these rows in the deletion transaction so a concurrent editor
        // cannot add a reference after the scan and before the media row is removed.
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('The active database driver cannot guarantee custom chrome media-reference locking.');
        }
        $menuSql = 'SELECT custom_html FROM site_menus ORDER BY id ASC';
        $footerSql = 'SELECT footer_html FROM site_settings WHERE id = 1';
        if ($driver === 'mysql') {
            $menuSql .= ' FOR UPDATE';
            $footerSql .= ' FOR UPDATE';
        }
        // SQLite already owns its database write lock because lock_item() performed
        // a no-op UPDATE earlier in this same transaction; FOR UPDATE is unsupported.
        $menuHtmlRows = $pdo->query($menuSql)->fetchAll(PDO::FETCH_COLUMN);
        if (!is_array($menuHtmlRows)) {
            throw new RuntimeException('Custom menu media references could not be enumerated safely.');
        }
        foreach ($menuHtmlRows as $menuHtml) {
            if ($containsReference($menuHtml)) {
                throw new InvalidArgumentException('این رسانه در HTML سفارشی یکی از منوها استفاده شده است؛ ابتدا تصویر یا ویدئو را از منوی مربوط حذف یا جایگزین کنید.');
            }
        }
        $footerHtmlRows = $pdo->query($footerSql)->fetchAll(PDO::FETCH_COLUMN);
        if (!is_array($footerHtmlRows)) {
            throw new RuntimeException('Custom footer media references could not be enumerated safely.');
        }
        foreach ($footerHtmlRows as $footerHtml) {
            if ($containsReference($footerHtml)) {
                throw new InvalidArgumentException('این رسانه در HTML سفارشی فوتر استفاده شده است؛ ابتدا تصویر یا ویدئو را از فوتر حذف یا جایگزین کنید.');
            }
        }

        $rows = $pdo->query(
            'SELECT public_id, content_type, source_json_path, source_hash FROM content_items ORDER BY id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        if (!is_array($rows) || count($rows) > 10000) {
            throw new RuntimeException('Content references could not be enumerated safely.');
        }
        foreach ($rows as $row) {
            $type = (string) ($row['content_type'] ?? '');
            $contentId = (string) ($row['public_id'] ?? '');
            if (!cms_content_json_type_is_valid($type) || !cms_content_json_id_is_valid($contentId)) {
                throw new RuntimeException('A content record has an invalid source identity; media deletion was refused.');
            }
            $expectedPath = ($type === 'page' ? 'pages/' : 'articles/') . $contentId . '.json';
            if (!hash_equals($expectedPath, (string) ($row['source_json_path'] ?? ''))) {
                throw new RuntimeException('A content record points outside its canonical JSON source path.');
            }
            $paths = cms_content_json_paths($type, $contentId);
            $lock = cms_content_json_open_lock($paths['lock']);
            if (!flock($lock, LOCK_SH | LOCK_NB)) {
                fclose($lock);
                throw new RuntimeException('A content source is being edited; retry media deletion later.');
            }
            $locks[] = $lock;
            $current = cms_content_json_read_path($paths['current']);
            if (!hash_equals((string) ($row['source_hash'] ?? ''), $current['hash'])) {
                throw new RuntimeException('A content source changed or differs from its database hash.');
            }
            $document = json_decode($current['bytes'], true, 32, JSON_THROW_ON_ERROR);
            cms_content_json_validate_document($document, $type, $contentId);
            if ($containsReference($document)) {
                return ['referenced' => true, 'locks' => $locks];
            }

            $revisionDirectory = $paths['revisions'];
            if (is_link($revisionDirectory) || !is_dir($revisionDirectory)) {
                throw new RuntimeException('A content revision directory is missing or unsafe.');
            }
            $entries = scandir($revisionDirectory);
            if (!is_array($entries) || count($entries) > 1002) {
                throw new RuntimeException('Content revision history could not be checked safely.');
            }
            $currentRevisionMatches = 0;
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                if (preg_match('/\A([0-9]{10})-([a-f0-9]{64})\.json\z/D', $entry, $matches) !== 1) {
                    throw new RuntimeException('An unknown content revision entry blocks media deletion.');
                }
                $revision = cms_content_json_read_path($revisionDirectory . DIRECTORY_SEPARATOR . $entry);
                if (!hash_equals($matches[2], $revision['hash'])) {
                    throw new RuntimeException('A content revision hash could not be verified.');
                }
                $revisionDocument = json_decode($revision['bytes'], true, 32, JSON_THROW_ON_ERROR);
                cms_content_json_validate_document($revisionDocument, $type, $contentId);
                if ($revisionDocument['revision'] !== (int) $matches[1]) {
                    throw new RuntimeException('A content revision number could not be verified.');
                }
                if (hash_equals($current['hash'], $revision['hash'])) {
                    if ($revisionDocument['revision'] !== $document['revision']) {
                        throw new RuntimeException('The current content revision metadata is inconsistent.');
                    }
                    $currentRevisionMatches++;
                }
                if ($containsReference($revisionDocument)) {
                    return ['referenced' => true, 'locks' => $locks];
                }
            }
            if ($currentRevisionMatches !== 1) {
                throw new RuntimeException('The current immutable content revision cannot be verified; media deletion was refused.');
            }
        }
        return ['referenced' => false, 'locks' => $locks];
    } catch (Throwable $exception) {
        cms_media_repository_release_content_locks($locks);
        throw $exception;
    }
}

/** Remove metadata first; a failed physical unlink is logged for later cleanup. */
function cms_media_repository_delete(PDO $pdo, int $actorId, string $publicId): bool
{
    if ($actorId < 1 || $pdo->inTransaction() || !cms_media_public_id_is_valid($publicId)) {
        throw new InvalidArgumentException('شناسه کاربر، رسانه یا وضعیت تراکنش معتبر نیست.');
    }
    // Deletion must not depend on successful legacy-file migration/publication.
    // Read the stored identity directly so an unavailable preview cannot block removal.
    $lookup = $pdo->prepare(
        'SELECT id, stored_name FROM media_items WHERE public_id = :public_id LIMIT 1'
    );
    $lookup->execute(['public_id' => $publicId]);
    $item = $lookup->fetch(PDO::FETCH_ASSOC);
    if (!is_array($item)) {
        return false;
    }
    $contentLocks = [];
    try {
        $pdo->beginTransaction();
        try {
            if (!function_exists('cms_authorization_lock_permission')
                || !cms_authorization_lock_permission($pdo, $actorId, 'media.manage')) {
                throw new RuntimeException('Media-management permission was revoked.');
            }
            $lockedItem = cms_media_repository_lock_item($pdo, $publicId);
            if ($lockedItem === null) {
                $pdo->rollBack();
                return false;
            }
            $item = $lockedItem;
            $referenceCheck = cms_media_repository_lock_references($pdo, $item);
            $contentLocks = $referenceCheck['locks'];
            if ($referenceCheck['referenced']) {
                throw new InvalidArgumentException('این رسانه در محتوای فعلی یا نسخه‌های قبلی استفاده شده است؛ ابتدا تصویر یا ویدئو را از همه محتواها جایگزین کنید.');
            }
            $statement = $pdo->prepare('DELETE FROM media_items WHERE public_id = :public_id');
            $statement->execute(['public_id' => $publicId]);
            if ($statement->rowCount() !== 1) {
                $pdo->rollBack();
                return false;
            }
            if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo,'media',$publicId,'deleted',$actorId);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        try {
            if (!cms_media_delete_stored_file((string) $item['stored_name'])) {
                error_log('Media file cleanup failed for record ' . (int) $item['id']);
            }
        } catch (Throwable $exception) {
            error_log('Media file cleanup failed for record ' . (int) $item['id']);
        }
        return true;
    } finally {
        cms_media_repository_release_content_locks($contentLocks);
    }
}
