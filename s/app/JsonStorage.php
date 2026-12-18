<?php
declare(strict_types=1);

/**
 * Central storage for application JSON documents.
 * User-owned JSON: storage/json/user_{id}/
 * System-wide JSON: storage/json/global/
 */
final class JsonStorage
{
    private static function root(): string
    {
        return APP_ROOT . '/storage/json';
    }

    private static function readSmallRegularFile(string $path, int $maxBytes): ?string
    {
        if ($maxBytes < 0 || is_link($path) || !is_file($path)) return null;
        $handle = @fopen($path, 'rb');
        if (!$handle) return null;
        try {
            $pathStat = @lstat($path);
            $handleStat = @fstat($handle);
            if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
                || (($pathStat['mode'] & 0170000) !== 0100000)
                || (int)$pathStat['dev'] !== (int)$handleStat['dev']
                || (int)$pathStat['ino'] !== (int)$handleStat['ino']
                || (int)$handleStat['size'] > $maxBytes) return null;
            $bytes = stream_get_contents($handle, $maxBytes + 1);
            $afterStat = @fstat($handle);
            $pathAfter = @lstat($path);
            if (!is_string($bytes) || strlen($bytes) !== (int)$handleStat['size'] || strlen($bytes) > $maxBytes
                || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
                || is_link($path) || !is_array($pathAfter)
                || (int)$pathAfter['dev'] !== (int)$handleStat['dev']
                || (int)$pathAfter['ino'] !== (int)$handleStat['ino']) return null;
            return $bytes;
        } finally {
            fclose($handle);
        }
    }

    private static function ensureProtectedDirectory(string $directory): void
    {
        if (is_link(APP_ROOT . '/storage') || is_link(self::root()) || is_link($directory)) {
            throw new RuntimeException('مسیر ذخیره‌سازی JSON شامل پیوند نمادین است.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('ساخت پوشه مرکزی JSON ناموفق بود.');
        }
        if (!@chmod(self::root(), 0700) || !@chmod($directory, 0700)) {
            throw new RuntimeException('تنظیم مجوز خصوصی پوشه‌های JSON ناموفق بود.');
        }

        $deny = self::root() . '/.htaccess';
        if (is_link($deny)) throw new RuntimeException('فایل محافظ پوشه مرکزی JSON نمی‌تواند پیوند نمادین باشد.');
        if (!is_file($deny)) {
            $rules = "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
            $handle = @fopen($deny, 'x');
            if ($handle) {
                try {
                    $offset = 0;
                    while ($offset < strlen($rules)) {
                        $written = fwrite($handle, substr($rules, $offset));
                        if ($written === false || $written === 0) throw new RuntimeException('نوشتن فایل محافظ پوشه JSON ناقص ماند.');
                        $offset += $written;
                    }
                    if (!fflush($handle)) throw new RuntimeException('ثبت فایل محافظ پوشه JSON ناموفق بود.');
                    if (!@chmod($deny, 0600)) throw new RuntimeException('تنظیم مجوز فایل محافظ JSON ناموفق بود.');
                } catch (Throwable $e) {
                    fclose($handle);
                    @unlink($deny);
                    throw $e;
                }
                fclose($handle);
            } elseif (!is_file($deny)) {
                throw new RuntimeException('محافظت از پوشه مرکزی JSON ناموفق بود.');
            }
        }
        if (is_link($deny) || !is_file($deny)) throw new RuntimeException('فایل محافظ پوشه مرکزی JSON معتبر نیست.');
        $denyRules = self::readSmallRegularFile($deny, 4096);
        if (!is_string($denyRules) || !str_contains($denyRules, 'Require all denied') || !str_contains($denyRules, 'Deny from all')) {
            throw new RuntimeException('قوانین محافظت از پوشه مرکزی JSON معتبر نیستند.');
        }
        $index = self::root() . '/index.html';
        if (is_link($index)) throw new RuntimeException('فایل index پوشه JSON نمی‌تواند پیوند نمادین باشد.');
        if (!is_file($index)) {
            $handle = @fopen($index, 'x');
            if ($handle) {
                if (!@chmod($index, 0600)) throw new RuntimeException('تنظیم مجوز فایل index JSON ناموفق بود.');
                fclose($handle);
            } elseif (!is_file($index)) {
                throw new RuntimeException('ساخت فایل محافظ پوشه JSON ناموفق بود.');
            }
        }
        if (is_link($index) || !is_file($index)) throw new RuntimeException('فایل index پوشه JSON معتبر نیست.');
        if (!@chmod($index, 0600)) throw new RuntimeException('تنظیم مجوز فایل index JSON ناموفق بود.');
    }

    private static function relativePath(string $relativePath): string
    {
        $relativePath = str_replace('\\', '/', trim($relativePath));
        if ($relativePath === '' || str_starts_with($relativePath, '/') || preg_match('/^[A-Za-z]:/', $relativePath)) {
            throw new InvalidArgumentException('مسیر نسبی JSON معتبر نیست.');
        }
        $parts = explode('/', $relativePath);
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || str_contains($part, "\0")) {
                throw new InvalidArgumentException('مسیر JSON شامل بخش غیرمجاز است.');
            }
        }
        if (strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)) !== 'json') {
            throw new InvalidArgumentException('فقط فایل‌های JSON در این مسیر مجاز هستند.');
        }
        return implode('/', $parts);
    }

    private static function path(string $base, string $relativePath, bool $createDirectory): string
    {
        $relativePath = self::relativePath($relativePath);
        self::ensureProtectedDirectory($base);
        $parts = explode('/', $relativePath);
        $filename = array_pop($parts);
        $directory = $base;
        foreach ($parts as $part) {
            $directory .= DIRECTORY_SEPARATOR . $part;
            if (is_link($directory)) {
                throw new RuntimeException('مسیر JSON شامل پیوند نمادین است.');
            }
            if (!is_dir($directory)) {
                if (!$createDirectory) break;
                if (!mkdir($directory, 0700) && !is_dir($directory)) {
                    throw new RuntimeException('ساخت زیرپوشه JSON ناموفق بود.');
                }
                @chmod($directory, 0700);
            }
        }
        $target = $directory . DIRECTORY_SEPARATOR . $filename;
        $baseReal = realpath($base);
        $parentReal = realpath(dirname($target));
        if (!$baseReal || !$parentReal || ($parentReal !== $baseReal && strpos($parentReal, $baseReal . DIRECTORY_SEPARATOR) !== 0)) {
            throw new RuntimeException('مسیر نهایی JSON خارج از پوشه مجاز است.');
        }
        if (is_link($target)) throw new RuntimeException('فایل JSON مقصد نمی‌تواند پیوند نمادین باشد.');
        return $target;
    }

    public static function userDirectory(int $userId): string
    {
        if ($userId < 1) throw new InvalidArgumentException('شناسه کاربر معتبر نیست.');
        $base = self::root() . '/user_' . $userId;
        self::ensureProtectedDirectory($base);
        return $base;
    }

    public static function userPath(int $userId, string $relativePath, bool $createDirectory = true): string
    {
        return self::path(self::userDirectory($userId), $relativePath, $createDirectory);
    }

    public static function globalPath(string $relativePath, bool $createDirectory = true): string
    {
        $base = self::root() . '/global';
        self::ensureProtectedDirectory($base);
        return self::path($base, $relativePath, $createDirectory);
    }

    /**
     * Resolve a known legacy JSON path to its central location.
     * Existing source files are copied atomically and verified; legacy sources are retained.
     * If both copies exist but differ, migration stops rather than overwriting either.
     * Source cleanup is reserved for verified maintenance because pathname unlink is race-prone.
     */
    public static function fromLegacy(string $legacyPath, ?int $expectedUserId = null): string
    {
        $root = rtrim(str_replace('\\', '/', APP_ROOT), '/') . '/';
        $legacy = str_replace('\\', '/', $legacyPath);
        if (!str_starts_with($legacy, $root)) {
            throw new InvalidArgumentException('مسیر قدیمی JSON خارج از ریشه برنامه است.');
        }
        // Inspect the caller-supplied lexical path before realpath can erase
        // evidence that one of its parent components was a symlink.
        $originalRelative = substr($legacy, strlen($root));
        $originalCursor = rtrim(APP_ROOT, '/\\');
        foreach (explode('/', $originalRelative) as $originalPart) {
            if ($originalPart === '' || $originalPart === '.' || $originalPart === '..') {
                throw new InvalidArgumentException('مسیر قدیمی JSON شامل بخش غیرمجاز است.');
            }
            $originalCursor .= DIRECTORY_SEPARATOR . $originalPart;
            if (is_link($originalCursor)) {
                throw new RuntimeException('مسیر قدیمی JSON شامل پیوند نمادین است؛ انتقال متوقف شد.');
            }
        }
        if (is_link($legacyPath)) throw new RuntimeException('فایل JSON قدیمی پیوند نمادین است؛ انتقال متوقف شد.');
        $sourceReal = realpath($legacyPath);
        $appRootReal = realpath(APP_ROOT);
        if ($sourceReal !== false) {
            if (!$appRootReal || ($sourceReal !== $appRootReal && strpos($sourceReal, $appRootReal . DIRECTORY_SEPARATOR) !== 0)) {
                throw new InvalidArgumentException('فایل JSON قدیمی خارج از ریشه واقعی برنامه قرار دارد.');
            }
            $legacyPath = $sourceReal;
            $legacy = str_replace(DIRECTORY_SEPARATOR, '/', $legacyPath);
        }
        $relative = substr($legacy, strlen($root));
        $legacyCursor = rtrim(APP_ROOT, '/\\');
        foreach (explode('/', $relative) as $legacyPart) {
            if ($legacyPart === '' || $legacyPart === '.' || $legacyPart === '..') {
                throw new InvalidArgumentException('مسیر قدیمی JSON شامل بخش غیرمجاز است.');
            }
            $legacyCursor .= DIRECTORY_SEPARATOR . $legacyPart;
            if (is_link($legacyCursor)) {
                throw new RuntimeException('مسیر قدیمی JSON شامل پیوند نمادین است؛ انتقال متوقف شد.');
            }
        }
        $userId = null;
        $destination = '';
        $isGlobal = false;

        if (preg_match('~^user_uploads/user_(\d+)/(.+\.json)$~i', $relative, $m)) {
            $userId = (int)$m[1];
            $destination = 'uploads/' . $m[2];
        } elseif (preg_match('~^storage/private/user_(\d+)/(.+\.json)$~i', $relative, $m)) {
            $userId = (int)$m[1];
            $destination = 'settings/' . $m[2];
        } elseif (preg_match('~^storage/knowledge/user_(\d+)/(.+\.json)$~i', $relative, $m)) {
            $userId = (int)$m[1];
            $destination = 'knowledge-processing/' . $m[2];
        } elseif (preg_match('~^storage/knowledge-images/user_(\d+)/(.+\.json)$~i', $relative, $m)) {
            $userId = (int)$m[1];
            $destination = 'knowledge-images/' . $m[2];
        } elseif (preg_match('~^storage/private/chirpie-settings\.json$~i', $relative)) {
            $isGlobal = true;
            $destination = 'legacy/chirpie-settings.json';
        } elseif (preg_match('~^storage/private/system-secrets\.json$~i', $relative)) {
            $isGlobal = true;
            $destination = 'system-secrets.json';
        } elseif (preg_match('~^storage/private/(image-style-library|text-knowledge)/(.+\.json)$~i', $relative, $m)) {
            $isGlobal = true;
            $destination = strtolower($m[1]) . '/' . $m[2];
        } else {
            throw new InvalidArgumentException('برای این فایل JSON مسیر مرکزی تعریف نشده است: ' . $relative);
        }

        if ($isGlobal) {
            if ($expectedUserId !== null) throw new InvalidArgumentException('فایل سراسری نمی‌تواند شناسه مالک کاربر داشته باشد.');
            $target = self::globalPath($destination);
        } else {
            if ($userId < 1 || ($expectedUserId !== null && $expectedUserId !== $userId)) {
                throw new InvalidArgumentException('شناسه مالک JSON با مسیر فایل مطابقت ندارد.');
            }
            $target = self::userPath($userId, $destination);
        }
        $migrationLockPath = $target . '.migration.lock';
        if (is_link($migrationLockPath)) throw new RuntimeException('فایل قفل انتقال JSON نمی‌تواند پیوند نمادین باشد.');
        $migrationLock = @fopen($migrationLockPath, 'c');
        if (!$migrationLock) throw new RuntimeException('قفل انتقال فایل JSON در دسترس نیست؛ فایل اصلی حفظ شد.');
        $lockPathStat = @lstat($migrationLockPath);
        $lockHandleStat = @fstat($migrationLock);
        if (is_link($migrationLockPath)
            || !is_array($lockPathStat)
            || !is_array($lockHandleStat)
            || (($lockPathStat['mode'] & 0170000) !== 0100000)
            || (int)$lockPathStat['dev'] !== (int)$lockHandleStat['dev']
            || (int)$lockPathStat['ino'] !== (int)$lockHandleStat['ino']) {
            fclose($migrationLock);
            throw new RuntimeException('فایل قفل انتقال JSON معتبر نیست؛ فایل اصلی حفظ شد.');
        }
        if (!@chmod($migrationLockPath, 0600)) {
            fclose($migrationLock);
            throw new RuntimeException('تنظیم مجوز فایل قفل انتقال JSON ناموفق بود؛ فایل اصلی حفظ شد.');
        }
        if (!flock($migrationLock, LOCK_EX)) {
            fclose($migrationLock);
            throw new RuntimeException('قفل انتقال فایل JSON در دسترس نیست؛ فایل اصلی حفظ شد.');
        }
        $lockPathStat = @lstat($migrationLockPath);
        $lockHandleStat = @fstat($migrationLock);
        if (is_link($migrationLockPath) || !is_array($lockPathStat) || !is_array($lockHandleStat)
            || (($lockPathStat['mode'] & 0170000) !== 0100000)
            || (int)$lockPathStat['dev'] !== (int)$lockHandleStat['dev']
            || (int)$lockPathStat['ino'] !== (int)$lockHandleStat['ino']) {
            flock($migrationLock, LOCK_UN);
            fclose($migrationLock);
            throw new RuntimeException('فایل قفل انتقال JSON پس از قفل‌گذاری تغییر کرده است؛ فایل اصلی حفظ شد.');
        }
        try {
            if (!is_file($legacyPath)) return $target;

            if (is_file($target)) {
            $sourceHash = hash_file('sha256', $legacyPath);
            $targetHash = hash_file('sha256', $target);
            if (!is_string($sourceHash) || !is_string($targetHash) || !hash_equals($sourceHash, $targetHash)) {
                throw new RuntimeException('دو نسخه متفاوت از یک JSON پیدا شد؛ برای جلوگیری از بازنویسی، انتقال متوقف شد.');
            }
            // Retain the legacy copy: path-based unlink cannot be made inode-conditional in PHP.
            error_log('[JSON storage] Identical legacy duplicate retained for manual cleanup: ' . $legacyPath);
            return $target;
        }

        $maxLegacyBytes = 20 * 1024 * 1024;
        $sourceHandle = @fopen($legacyPath, 'rb');
        if (!$sourceHandle) throw new RuntimeException('خواندن فایل JSON قدیمی ناموفق بود.');
        try {
            $sourcePathStat = @lstat($legacyPath);
            $sourceHandleStat = @fstat($sourceHandle);
            if (is_link($legacyPath) || !is_array($sourcePathStat) || !is_array($sourceHandleStat)
                || (($sourcePathStat['mode'] & 0170000) !== 0100000)
                || (int)$sourcePathStat['dev'] !== (int)$sourceHandleStat['dev']
                || (int)$sourcePathStat['ino'] !== (int)$sourceHandleStat['ino']) {
                throw new RuntimeException('فایل JSON قدیمی هنگام بازکردن تغییر کرده یا فایل عادی نیست.');
            }
            $sourceSize = (int)$sourceHandleStat['size'];
            if ($sourceSize < 1 || $sourceSize > $maxLegacyBytes) {
                throw new RuntimeException('فایل JSON قدیمی از سقف ۲۰ مگابایت بیشتر است یا خالی است.');
            }
            $raw = stream_get_contents($sourceHandle, $maxLegacyBytes + 1);
            $afterReadStat = @fstat($sourceHandle);
            $pathAfterReadStat = @lstat($legacyPath);
            if (!is_string($raw) || strlen($raw) !== $sourceSize || strlen($raw) > $maxLegacyBytes
                || !is_array($afterReadStat) || (int)$afterReadStat['size'] !== $sourceSize
                || is_link($legacyPath) || !is_array($pathAfterReadStat)
                || (int)$pathAfterReadStat['dev'] !== (int)$sourceHandleStat['dev']
                || (int)$pathAfterReadStat['ino'] !== (int)$sourceHandleStat['ino']) {
                throw new RuntimeException('فایل JSON قدیمی هنگام خواندن تغییر کرد؛ فایل اصلی حفظ شد.');
            }
        } finally {
            fclose($sourceHandle);
        }
        try {
            json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('JSON قدیمی خراب است؛ فایل اصلی دست‌نخورده باقی ماند.', 0, $e);
        }

        $temporary = $target . '.migration-' . bin2hex(random_bytes(16)) . '.tmp';
        if (is_link($temporary)) throw new RuntimeException('فایل موقت انتقال JSON نمی‌تواند پیوند نمادین باشد.');
        $temporaryHandle = @fopen($temporary, 'x+b');
        if (!$temporaryHandle) throw new RuntimeException('ساخت فایل موقت انتقال JSON ناموفق بود؛ فایل اصلی حفظ شد.');
        try {
            $offset = 0;
            $rawLength = strlen($raw);
            while ($offset < $rawLength) {
                $written = fwrite($temporaryHandle, substr($raw, $offset));
                if ($written === false || $written === 0) throw new RuntimeException('کپی موقت JSON کامل نشد؛ فایل اصلی حفظ شد.');
                $offset += $written;
            }
            if (!fflush($temporaryHandle)) throw new RuntimeException('ثبت فایل موقت JSON ناموفق بود؛ فایل اصلی حفظ شد.');
            if (!@chmod($temporary, 0600)) throw new RuntimeException('تنظیم مجوز فایل موقت JSON ناموفق بود؛ فایل اصلی حفظ شد.');
        } catch (Throwable $e) {
            fclose($temporaryHandle);
            if (!is_link($temporary) && is_file($temporary)) @unlink($temporary);
            throw $e;
        }
        fclose($temporaryHandle);
        $sourceHash = hash('sha256', $raw);
        $temporaryHash = hash_file('sha256', $temporary);
        if (!is_string($temporaryHash) || !hash_equals($sourceHash, $temporaryHash)) {
            if (!is_link($temporary) && is_file($temporary)) @unlink($temporary);
            throw new RuntimeException('تأیید فایل موقت JSON ناموفق بود؛ فایل اصلی حفظ شد.');
        }
        if (!@link($temporary, $target)) {
            if (!is_link($target) && is_file($target)) {
                $existingTargetHash = hash_file('sha256', $target);
                if (is_string($existingTargetHash) && hash_equals($sourceHash, $existingTargetHash)) {
                    @unlink($temporary);
                    // Keep the source; a later manual cleanup can verify ownership and identity.
                    error_log('[JSON storage] Legacy source retained after concurrent migration: ' . $legacyPath);
                    return $target;
                }
            }
            if (!is_link($temporary) && is_file($temporary)) @unlink($temporary);
            throw new RuntimeException('ثبت انحصاری JSON مرکزی ناموفق بود؛ فایل اصلی حفظ شد.');
        }
        if (!is_link($temporary) && is_file($temporary)) @unlink($temporary);
        if (!@chmod($target, 0600)) throw new RuntimeException('تنظیم مجوز فایل JSON مرکزی ناموفق بود؛ فایل اصلی حفظ شد.');
        $targetHash = hash_file('sha256', $target);
        if (!is_string($targetHash) || !hash_equals($sourceHash, $targetHash)) {
            throw new RuntimeException('تأیید JSON مرکزی پس از ثبت ناموفق بود؛ فایل اصلی حفظ شد.');
        }
        // Do not unlink by pathname: a concurrent replacement between hash and unlink could delete another file.
        error_log('[JSON storage] Migrated legacy source retained; remove it only during verified maintenance: ' . $legacyPath);
            return $target;
        } finally {
            flock($migrationLock, LOCK_UN);
            fclose($migrationLock);
        }
    }
}

function app_user_json_dir(int $userId): string
{
    return JsonStorage::userDirectory($userId);
}

function app_user_json_path(int $userId, string $relativePath, bool $createDirectory = true): string
{
    return JsonStorage::userPath($userId, $relativePath, $createDirectory);
}

function app_global_json_path(string $relativePath, bool $createDirectory = true): string
{
    return JsonStorage::globalPath($relativePath, $createDirectory);
}

function app_json_path_from_legacy(string $legacyPath, ?int $expectedUserId = null): string
{
    return JsonStorage::fromLegacy($legacyPath, $expectedUserId);
}
