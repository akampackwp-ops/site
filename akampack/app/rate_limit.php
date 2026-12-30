<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    http_response_code(503);
    exit('سامانه نصب نشده است.');
}

const CMS_LOGIN_RATE_LIMIT_MAX = 5;
const CMS_LOGIN_IP_RATE_LIMIT_MAX = 20;
const CMS_LOGIN_RATE_LIMIT_WINDOW = 900;
const CMS_LOGIN_RATE_LIMIT_LOCKOUT = 900;
const CMS_LOGIN_RATE_LIMIT_RECORD_MAX_BYTES = 16384;

function cms_rate_limit_directory(): string
{
    $directory = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'security' . DIRECTORY_SEPARATOR . 'rate-limits';

    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('امکان ایجاد فضای محدودسازی ورود وجود ندارد.');
    }

    if (is_link($directory) || !is_writable($directory)) {
        throw new RuntimeException('فضای محدودسازی ورود امن یا قابل نوشتن نیست.');
    }
    @chmod($directory, 0700);
    clearstatcache(true, $directory);
    $directoryPathInfo = @lstat($directory);
    $directoryInfo = @stat($directory);
    if (!is_array($directoryPathInfo) || !is_array($directoryInfo)
        || (($directoryPathInfo['mode'] & 0170000) !== 0040000)
        || (($directoryInfo['mode'] & 0170000) !== 0040000)
        || $directoryPathInfo['dev'] !== $directoryInfo['dev']
        || $directoryPathInfo['ino'] !== $directoryInfo['ino']) {
        throw new RuntimeException('هویت پوشه محدودسازی ورود پس از تغییر مجوز معتبر نیست.');
    }
    if (PHP_OS_FAMILY !== 'Windows'
        && (($directoryInfo['mode'] & 0077) !== 0)) {
        throw new RuntimeException('مجوز پوشه محدودسازی ورود بیش از حد باز است.');
    }

    return $directory;
}

/**
 * Close a private security stream, optionally releasing its advisory lock.
 * Unlock and close are isolated so cleanup still attempts fclose after an
 * unlock warning or exception.
 *
 * @param resource $handle Open security stream.
 */
function cms_rate_limit_close_stream($handle, bool $unlock = false): bool
{
    $unlocked = true;
    if ($unlock) {
        $unlocked = false;
        try {
            $unlocked = flock($handle, LOCK_UN);
        } catch (Throwable) {
            $unlocked = false;
        }
    }

    $closed = false;
    try {
        $closed = fclose($handle);
    } catch (Throwable) {
        $closed = false;
    }

    return $unlocked && $closed;
}

/**
 * Keep stream-cleanup diagnostics from replacing the primary security error.
 */
function cms_rate_limit_log_stream_close_failure(): void
{
    try {
        @error_log('CMS rate-limit security stream cleanup failed.');
    } catch (Throwable) {
        // Cleanup diagnostics are best-effort.
    }
}

function cms_rate_limit_secret(): string
{
    static $secret = null;

    if (is_string($secret)) {
        return $secret;
    }

    $directory = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'security';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('امکان ایجاد فضای کلید امنیتی وجود ندارد.');
    }
    if (is_link($directory) || !is_writable($directory)) {
        throw new RuntimeException('مسیر کلید امنیتی معتبر یا امن نیست.');
    }
    @chmod($directory, 0700);
    clearstatcache(true, $directory);
    $securityDirectoryPathInfo = @lstat($directory);
    $securityDirectoryInfo = @stat($directory);
    if (!is_array($securityDirectoryPathInfo) || !is_array($securityDirectoryInfo)
        || (($securityDirectoryPathInfo['mode'] & 0170000) !== 0040000)
        || (($securityDirectoryInfo['mode'] & 0170000) !== 0040000)
        || $securityDirectoryPathInfo['dev'] !== $securityDirectoryInfo['dev']
        || $securityDirectoryPathInfo['ino'] !== $securityDirectoryInfo['ino']) {
        throw new RuntimeException('هویت پوشه کلید امنیتی پس از تغییر مجوز معتبر نیست.');
    }
    if (PHP_OS_FAMILY !== 'Windows'
        && (($securityDirectoryInfo['mode'] & 0077) !== 0)) {
        throw new RuntimeException('مجوز پوشه کلید امنیتی بیش از حد باز است.');
    }

    $file = $directory . DIRECTORY_SEPARATOR . 'rate-limit.key';
    $lockFile = $directory . DIRECTORY_SEPARATOR . 'rate-limit-key.lock';
    if (is_link($file) || is_link($lockFile)) {
        throw new RuntimeException('فایل کلید یا قفل محدودسازی نمی‌تواند symbolic link باشد.');
    }

    // Serialize first-run creation and reads: another PHP worker must never
    // observe a newly-created but only partially-written key file.
    $lock = @fopen($lockFile, 'c+b');
    if ($lock === false) {
        throw new RuntimeException('بازکردن قفل کلید محدودسازی ممکن نیست.');
    }
    try {
        $openedLock = fstat($lock);
        $pathLock = @lstat($lockFile);
        if (!is_array($openedLock) || !is_array($pathLock)
            || (($openedLock['mode'] & 0170000) !== 0100000)
            || (($pathLock['mode'] & 0170000) !== 0100000)
            || $openedLock['dev'] !== $pathLock['dev']
            || $openedLock['ino'] !== $pathLock['ino']) {
            throw new RuntimeException('فایل قفل کلید در مسیر امن قرار ندارد.');
        }
        @chmod($lockFile, 0600);
        clearstatcache(true, $lockFile);
        $postChmodLockHandle = fstat($lock);
        $postChmodLockPath = @lstat($lockFile);
        if (!is_array($postChmodLockHandle) || !is_array($postChmodLockPath)
            || (($postChmodLockHandle['mode'] & 0170000) !== 0100000)
            || (($postChmodLockPath['mode'] & 0170000) !== 0100000)
            || $postChmodLockHandle['dev'] !== $postChmodLockPath['dev']
            || $postChmodLockHandle['ino'] !== $postChmodLockPath['ino']) {
            throw new RuntimeException('هویت فایل قفل پس از تغییر مجوز معتبر نیست.');
        }
        $lockPathInfo = @stat($lockFile);
        if (!is_array($lockPathInfo)
            || (($lockPathInfo['mode'] & 0170000) !== 0100000)
            || $postChmodLockHandle['dev'] !== $lockPathInfo['dev']
            || $postChmodLockHandle['ino'] !== $lockPathInfo['ino']) {
            throw new RuntimeException('هویت مقصد resolveشده فایل قفل پس از تغییر مجوز معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows'
            && ((($lockPathInfo['mode'] & 0077) !== 0)
                || (($postChmodLockHandle['mode'] & 0077) !== 0))) {
            throw new RuntimeException('مجوز فایل قفل کلید محدودسازی بیش از حد باز است.');
        }
    } catch (Throwable $preflightFailure) {
        if (!cms_rate_limit_close_stream($lock)) {
            cms_rate_limit_log_stream_close_failure();
        }
        throw $preflightFailure;
    }

    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('قفل کلید محدودسازی در دسترس نیست.');
        }

        // Verify the locked handle itself, not only the pathname metadata.
        clearstatcache(true, $lockFile);
        $lockedHandleInfo = fstat($lock);
        $lockedPathInfo = @lstat($lockFile);
        if (!is_array($lockedHandleInfo) || !is_array($lockedPathInfo)
            || (($lockedHandleInfo['mode'] & 0170000) !== 0100000)
            || (($lockedPathInfo['mode'] & 0170000) !== 0100000)
            || $lockedHandleInfo['dev'] !== $lockedPathInfo['dev']
            || $lockedHandleInfo['ino'] !== $lockedPathInfo['ino']) {
            throw new RuntimeException('هویت فایل قفل پس از قفل‌گذاری تغییر کرده است.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && (($lockedHandleInfo['mode'] & 0077) !== 0)) {
            throw new RuntimeException('مجوز handle فایل قفل کلید بیش از حد باز است.');
        }

        if (!is_file($file)) {
            $handle = @fopen($file, 'x+b');
            if ($handle === false) {
                throw new RuntimeException('ساخت فایل کلید محدودسازی ناموفق بود.');
            }
            try {
                // Validate the newly-created handle before writing any secret.
                $createdHandleInfo = fstat($handle);
                clearstatcache(true, $file);
                $createdPathInfo = @lstat($file);
                if (!is_array($createdHandleInfo) || !is_array($createdPathInfo)
                    || (($createdHandleInfo['mode'] & 0170000) !== 0100000)
                    || (($createdPathInfo['mode'] & 0170000) !== 0100000)
                    || $createdHandleInfo['dev'] !== $createdPathInfo['dev']
                    || $createdHandleInfo['ino'] !== $createdPathInfo['ino']) {
                    throw new RuntimeException('هویت فایل تازه‌ساخته‌شده کلید محدودسازی معتبر نیست.');
                }

                @chmod($file, 0600);
                clearstatcache(true, $file);
                $createdHandleInfo = fstat($handle);
                $createdPathInfo = @lstat($file);
                if (!is_array($createdHandleInfo) || !is_array($createdPathInfo)
                    || (($createdHandleInfo['mode'] & 0170000) !== 0100000)
                    || (($createdPathInfo['mode'] & 0170000) !== 0100000)
                    || $createdHandleInfo['dev'] !== $createdPathInfo['dev']
                    || $createdHandleInfo['ino'] !== $createdPathInfo['ino']) {
                    throw new RuntimeException('هویت فایل کلید پس از تغییر مجوز معتبر نیست.');
                }
                if (PHP_OS_FAMILY !== 'Windows'
                    && ((($createdHandleInfo['mode'] & 0077) !== 0)
                        || (($createdPathInfo['mode'] & 0077) !== 0))) {
                    throw new RuntimeException('مجوز فایل تازه‌ساخته‌شده کلید محدودسازی بیش از حد باز است.');
                }

                $generated = random_bytes(32);
                $written = 0;
                while ($written < 32) {
                    $count = fwrite($handle, substr($generated, $written));
                    if ($count === false || $count === 0) {
                        throw new RuntimeException('ذخیره کامل کلید محدودسازی ناموفق بود.');
                    }
                    $written += $count;
                }
                if (!fflush($handle)) {
                    throw new RuntimeException('ثبت کلید محدودسازی روی دیسک ناموفق بود.');
                }
                if (!fsync($handle)) {
                    throw new RuntimeException('همگام‌سازی کلید محدودسازی ناموفق بود.');
                }
                clearstatcache(true, $file);
                $finalKeyInfo = fstat($handle);
                $finalKeyPathInfo = @lstat($file);
                $finalKeyResolvedInfo = @stat($file);
                if (!is_array($finalKeyInfo) || !is_array($finalKeyPathInfo)
                    || !is_array($finalKeyResolvedInfo)
                    || (($finalKeyInfo['mode'] & 0170000) !== 0100000)
                    || (($finalKeyPathInfo['mode'] & 0170000) !== 0100000)
                    || (($finalKeyResolvedInfo['mode'] & 0170000) !== 0100000)
                    || $finalKeyInfo['dev'] !== $finalKeyPathInfo['dev']
                    || $finalKeyInfo['ino'] !== $finalKeyPathInfo['ino']
                    || $finalKeyInfo['dev'] !== $finalKeyResolvedInfo['dev']
                    || $finalKeyInfo['ino'] !== $finalKeyResolvedInfo['ino']) {
                    throw new RuntimeException('هویت فایل کلید پس از ذخیره کامل معتبر نیست.');
                }
                if (!isset($finalKeyInfo['size']) || !is_int($finalKeyInfo['size'])
                    || $finalKeyInfo['size'] !== 32
                    || !isset($finalKeyPathInfo['size']) || $finalKeyPathInfo['size'] !== 32
                    || !isset($finalKeyResolvedInfo['size']) || $finalKeyResolvedInfo['size'] !== 32) {
                    throw new RuntimeException('اندازه نهایی کلید محدودسازی معتبر نیست.');
                }
                if (PHP_OS_FAMILY !== 'Windows'
                    && ((($finalKeyInfo['mode'] & 0077) !== 0)
                        || (($finalKeyPathInfo['mode'] & 0077) !== 0)
                        || (($finalKeyResolvedInfo['mode'] & 0077) !== 0))) {
                    throw new RuntimeException('مجوز فایل کلید پس از ذخیره کامل بیش از حد باز است.');
                }
            } finally {
                if (!cms_rate_limit_close_stream($handle)) {
                    cms_rate_limit_log_stream_close_failure();
                }
            }
        }

        if (is_link($file) || !is_file($file)) {
            throw new RuntimeException('فایل کلید خصوصی معتبر نیست.');
        }

        // Read through one validated handle rather than reopening the path.
        $keyHandle = @fopen($file, 'rb');
        if ($keyHandle === false) {
            throw new RuntimeException('بازکردن فایل کلید محدودسازی ناموفق بود.');
        }
        try {
            $openedKey = fstat($keyHandle);
            clearstatcache(true, $file);
            $pathKey = @lstat($file);
            $resolvedKey = @stat($file);
            if (!is_array($openedKey) || !is_array($pathKey) || !is_array($resolvedKey)
                || (($openedKey['mode'] & 0170000) !== 0100000)
                || (($pathKey['mode'] & 0170000) !== 0100000)
                || (($resolvedKey['mode'] & 0170000) !== 0100000)
                || $openedKey['dev'] !== $pathKey['dev']
                || $openedKey['ino'] !== $pathKey['ino']
                || $openedKey['dev'] !== $resolvedKey['dev']
                || $openedKey['ino'] !== $resolvedKey['ino']) {
                throw new RuntimeException('هویت فایل بازشده کلید محدودسازی معتبر نیست.');
            }
            if (!isset($openedKey['size']) || !is_int($openedKey['size'])
                || $openedKey['size'] !== 32
                || !isset($pathKey['size']) || $pathKey['size'] !== 32
                || !isset($resolvedKey['size']) || $resolvedKey['size'] !== 32) {
                throw new RuntimeException('اندازه فایل کلید محدودسازی معتبر نیست.');
            }
            if (PHP_OS_FAMILY !== 'Windows'
                && ((($openedKey['mode'] & 0077) !== 0)
                    || (($pathKey['mode'] & 0077) !== 0)
                    || (($resolvedKey['mode'] & 0077) !== 0))) {
                // Older deployments or restored backups may leave this file
                // at 0644. Restrict it while the exclusive key lock is held,
                // then re-check the opened handle and every path identity.
                if (!@chmod($file, 0600)) {
                    throw new RuntimeException('محدودکردن مجوز فایل کلید محدودسازی به 0600 ناموفق بود.');
                }
                clearstatcache(true, $file);
                $openedKey = fstat($keyHandle);
                $pathKey = @lstat($file);
                $resolvedKey = @stat($file);
                if (!is_array($openedKey) || !is_array($pathKey) || !is_array($resolvedKey)
                    || (($openedKey['mode'] & 0170000) !== 0100000)
                    || (($pathKey['mode'] & 0170000) !== 0100000)
                    || (($resolvedKey['mode'] & 0170000) !== 0100000)
                    || $openedKey['dev'] !== $pathKey['dev']
                    || $openedKey['ino'] !== $pathKey['ino']
                    || $openedKey['dev'] !== $resolvedKey['dev']
                    || $openedKey['ino'] !== $resolvedKey['ino']) {
                    throw new RuntimeException('هویت فایل کلید پس از محدودسازی مجوز معتبر نیست.');
                }
                error_log('CMS rate-limit key permissions were restricted to owner-only mode.');
            }
            if (PHP_OS_FAMILY !== 'Windows'
                && ((($openedKey['mode'] & 0077) !== 0)
                    || (($pathKey['mode'] & 0077) !== 0)
                    || (($resolvedKey['mode'] & 0077) !== 0))) {
                throw new RuntimeException('مجوز فایل کلید محدودسازی بیش از حد باز است.');
            }

            $loaded = stream_get_contents($keyHandle, 33);
            if (!is_string($loaded) || strlen($loaded) !== 32) {
                throw new RuntimeException('کلید خصوصی محدودسازی ورود معتبر نیست.');
            }
            $secret = $loaded;
        } finally {
            if (!cms_rate_limit_close_stream($keyHandle)) {
                cms_rate_limit_log_stream_close_failure();
            }
        }
    } finally {
        if (!cms_rate_limit_close_stream($lock, true)) {
            cms_rate_limit_log_stream_close_failure();
        }
    }

    return $secret;
}
function cms_rate_limit_key(string $scope, string $identity): string
{
    // Length-prefix each field so arbitrary input bytes cannot create
    // ambiguous scope/identity boundaries.
    $message = strlen($scope) . ':' . $scope . strlen($identity) . ':' . $identity;

    return hash_hmac('sha256', $message, cms_rate_limit_secret());
}

/**
 * Read and update one rate-limit record under an exclusive file lock.
 * The stored filename is a keyed digest; raw usernames and IP addresses are
 * never written to disk.
 */
/**
 * Keep rollback diagnostics best-effort so a logging failure cannot replace
 * the original storage exception returned to the caller.
 */
function cms_rate_limit_log_rollback_failure(): void
{
    try {
        @error_log('CMS rate-limit record rollback failed.');
    } catch (Throwable) {
        // Preserve the original rate-limit storage failure.
    }
}

/**
 * Record handle-release failures without masking the original operation result.
 */
function cms_rate_limit_log_handle_close_failure(): void
{
    try {
        @error_log('CMS rate-limit record handle release failed.');
    } catch (Throwable) {
        // Closing was attempted independently; diagnostics remain best-effort.
    }
}

/**
 * Attempt to restore the previous rate-limit record after a failed write.
 * Each stream operation is isolated so a warning promoted to an exception
 * cannot prevent the remaining best-effort recovery checks.
 *
 * @param resource $handle Locked rate-limit record handle.
 */
function cms_rate_limit_restore_record($handle, string $originalRaw, string $file): bool
{
    $originalSize = strlen($originalRaw);

    $truncated = false;
    try {
        $truncated = ftruncate($handle, 0);
    } catch (Throwable) {
        $truncated = false;
    }

    $rewound = false;
    try {
        $rewound = rewind($handle);
    } catch (Throwable) {
        $rewound = false;
    }

    $restoredBytes = 0;
    if ($truncated && $rewound) {
        try {
            while ($restoredBytes < $originalSize) {
                $count = fwrite($handle, substr($originalRaw, $restoredBytes));
                if ($count === false || $count === 0) {
                    break;
                }
                $restoredBytes += $count;
            }
        } catch (Throwable) {
            // Continue with flush, sync and metadata verification independently.
        }
    }

    $flushed = false;
    try {
        $flushed = fflush($handle);
    } catch (Throwable) {
        $flushed = false;
    }

    $synced = false;
    try {
        $synced = fsync($handle);
    } catch (Throwable) {
        $synced = false;
    }

    $contentMatches = false;
    try {
        if (fseek($handle, 0, SEEK_SET) === 0) {
            $restoredRaw = '';
            while (strlen($restoredRaw) < $originalSize) {
                $chunk = fread($handle, min(8192, $originalSize - strlen($restoredRaw)));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $restoredRaw .= $chunk;
            }
            $contentMatches = strlen($restoredRaw) === $originalSize
                && hash_equals($originalRaw, $restoredRaw);
        }
    } catch (Throwable) {
        $contentMatches = false;
    }

    $metadataMatches = false;
    try {
        clearstatcache(true, $file);
        $handleInfo = fstat($handle);
        $pathInfo = @lstat($file);
        $resolvedInfo = @stat($file);
        $metadataMatches = is_array($handleInfo)
            && is_array($pathInfo)
            && is_array($resolvedInfo)
            && (($handleInfo['mode'] & 0170000) === 0100000)
            && (($pathInfo['mode'] & 0170000) === 0100000)
            && (($resolvedInfo['mode'] & 0170000) === 0100000)
            && $handleInfo['dev'] === $pathInfo['dev']
            && $handleInfo['ino'] === $pathInfo['ino']
            && $handleInfo['dev'] === $resolvedInfo['dev']
            && $handleInfo['ino'] === $resolvedInfo['ino']
            && isset($handleInfo['size'], $pathInfo['size'], $resolvedInfo['size'])
            && is_int($handleInfo['size'])
            && $handleInfo['size'] === $originalSize
            && $pathInfo['size'] === $originalSize
            && $resolvedInfo['size'] === $originalSize;
        if ($metadataMatches && PHP_OS_FAMILY !== 'Windows') {
            $metadataMatches = (($handleInfo['mode'] & 0077) === 0)
                && (($pathInfo['mode'] & 0077) === 0)
                && (($resolvedInfo['mode'] & 0077) === 0);
        }
    } catch (Throwable) {
        $metadataMatches = false;
    }

    return $truncated
        && $rewound
        && $restoredBytes === $originalSize
        && $flushed
        && $synced
        && $contentMatches
        && $metadataMatches;
}

/**
 * Release a locked record handle without allowing a secondary stream warning
 * or exception to skip the close attempt or replace the primary operation error.
 *
 * @param resource $handle Locked rate-limit record handle.
 */
function cms_rate_limit_close_record_handle($handle): bool
{
    $unlocked = false;
    try {
        $unlocked = flock($handle, LOCK_UN);
    } catch (Throwable) {
        $unlocked = false;
    }

    $closed = false;
    try {
        $closed = fclose($handle);
    } catch (Throwable) {
        $closed = false;
    }

    return $unlocked && $closed;
}

function cms_rate_limit_update(string $key, int $maxAttempts, callable $update): mixed
{
    if ($maxAttempts < 1 || $maxAttempts > 20) {
        throw new InvalidArgumentException('آستانه محدودسازی ورود معتبر نیست.');
    }
    if (!preg_match('/^[a-f0-9]{64}$/D', $key)) {
        throw new InvalidArgumentException('شناسه محدودسازی ورود معتبر نیست.');
    }

    $directory = cms_rate_limit_directory();
    $file = $directory . DIRECTORY_SEPARATOR . $key . '.json';
    if (is_link($file)) {
        throw new RuntimeException('رکورد محدودسازی نمی‌تواند symbolic link باشد.');
    }

    $handle = @fopen($file, 'c+b');
    if ($handle === false) {
        throw new RuntimeException('خواندن وضعیت محدودسازی ورود ممکن نیست.');
    }
    try {
        $opened = fstat($handle);
        $pathInfo = @lstat($file);
        if (!is_array($opened) || !is_array($pathInfo)
            || (($opened['mode'] & 0170000) !== 0100000)
            || (($pathInfo['mode'] & 0170000) !== 0100000)
            || $opened['dev'] !== $pathInfo['dev']
            || $opened['ino'] !== $pathInfo['ino']) {
            throw new RuntimeException('فایل رکورد محدودسازی در مسیر امن قرار ندارد.');
        }
        @chmod($file, 0600);
        clearstatcache(true, $file);
        $postChmodHandleInfo = fstat($handle);
        $postChmodPathInfo = @lstat($file);
        $permissionInfo = @stat($file);
        if (!is_array($postChmodHandleInfo) || !is_array($postChmodPathInfo)
            || !is_array($permissionInfo)
            || (($postChmodHandleInfo['mode'] & 0170000) !== 0100000)
            || (($postChmodPathInfo['mode'] & 0170000) !== 0100000)
            || (($permissionInfo['mode'] & 0170000) !== 0100000)
            || $postChmodHandleInfo['dev'] !== $postChmodPathInfo['dev']
            || $postChmodHandleInfo['ino'] !== $postChmodPathInfo['ino']
            || $postChmodHandleInfo['dev'] !== $permissionInfo['dev']
            || $postChmodHandleInfo['ino'] !== $permissionInfo['ino']) {
            throw new RuntimeException('هویت فایل رکورد محدودسازی پس از تغییر مجوز معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows'
            && ((($postChmodHandleInfo['mode'] & 0077) !== 0)
                || (($postChmodPathInfo['mode'] & 0077) !== 0)
                || (($permissionInfo['mode'] & 0077) !== 0))) {
            throw new RuntimeException('مجوز فایل رکورد محدودسازی بیش از حد باز است.');
        }
    } catch (Throwable $preflightFailure) {
        if (!cms_rate_limit_close_stream($handle)) {
            cms_rate_limit_log_stream_close_failure();
        }
        throw $preflightFailure;
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('قفل‌گذاری وضعیت محدودسازی ورود ناموفق بود.');
        }

        // Revalidate the actual locked record handle and its pathname.
        clearstatcache(true, $file);
        $recordInfo = fstat($handle);
        $recordPathInfo = @lstat($file);
        $recordResolvedInfo = @stat($file);
        if (!is_array($recordInfo) || !is_array($recordPathInfo) || !is_array($recordResolvedInfo)
            || (($recordInfo['mode'] & 0170000) !== 0100000)
            || (($recordPathInfo['mode'] & 0170000) !== 0100000)
            || (($recordResolvedInfo['mode'] & 0170000) !== 0100000)
            || $recordInfo['dev'] !== $recordPathInfo['dev']
            || $recordInfo['ino'] !== $recordPathInfo['ino']
            || $recordInfo['dev'] !== $recordResolvedInfo['dev']
            || $recordInfo['ino'] !== $recordResolvedInfo['ino']) {
            throw new RuntimeException('هویت فایل رکورد محدودسازی پس از قفل‌گذاری تغییر کرده است.');
        }
        if (PHP_OS_FAMILY !== 'Windows'
            && ((($recordInfo['mode'] & 0077) !== 0)
                || (($recordPathInfo['mode'] & 0077) !== 0)
                || (($recordResolvedInfo['mode'] & 0077) !== 0))) {
            throw new RuntimeException('مجوز فایل رکورد محدودسازی پس از قفل‌گذاری بیش از حد باز است.');
        }

        if (!is_array($recordInfo)
            || !isset($recordInfo['size'])
            || !is_int($recordInfo['size'])
            || $recordInfo['size'] < 0
            || $recordInfo['size'] > CMS_LOGIN_RATE_LIMIT_RECORD_MAX_BYTES) {
            throw new RuntimeException('اندازه رکورد محدودسازی ورود غیرمجاز است.');
        }
        if (rewind($handle) !== true) {
            throw new RuntimeException('بازنشانی موقعیت خواندن رکورد محدودسازی ناموفق بود.');
        }
        $raw = stream_get_contents($handle, CMS_LOGIN_RATE_LIMIT_RECORD_MAX_BYTES + 1);
        if (!is_string($raw)
            || strlen($raw) > CMS_LOGIN_RATE_LIMIT_RECORD_MAX_BYTES
            || strlen($raw) !== $recordInfo['size']) {
            throw new RuntimeException('طول داده خوانده‌شده با اندازه فایل رکورد محدودسازی مطابقت ندارد.');
        }
        if ($raw === '') {
            $state = ['attempts' => []];
        } else {
            try {
                // Decode objects as stdClass so an empty JSON object cannot
                // be mistaken for an empty PHP list when associative=true.
                $decoded = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException('رکورد محدودسازی ورود خراب است؛ برای جلوگیری از بازنشانی ناامن، درخواست متوقف شد.', 0, $exception);
            }
            if (!$decoded instanceof stdClass) {
                throw new RuntimeException('ریشه رکورد محدودسازی باید یک JSON object باشد.');
            }
            $properties = get_object_vars($decoded);
            if (array_diff(array_keys($properties), ['blocked_until', 'attempts']) !== []
                || !property_exists($decoded, 'attempts')
                || !is_array($decoded->attempts)
                || count($decoded->attempts) > 20) {
                throw new RuntimeException('ساختار رکورد محدودسازی ورود معتبر نیست.');
            }
            $state = ['attempts' => $decoded->attempts];
            if (property_exists($decoded, 'blocked_until')) {
                if (!is_int($decoded->blocked_until) || $decoded->blocked_until <= 0) {
                    throw new RuntimeException('زمان پایان مسدودسازی رکورد محدودسازی معتبر نیست.');
                }
                $state['blocked_until'] = $decoded->blocked_until;
            }
            foreach ($state['attempts'] as $attemptTime) {
                if (!is_int($attemptTime) || $attemptTime < 0 || $attemptTime > time()) {
                    throw new RuntimeException('زمان تلاش در رکورد محدودسازی معتبر نیست.');
                }
            }
            $validationNow = time();
            if (isset($state['blocked_until'])
                && ($state['blocked_until'] > ($validationNow + CMS_LOGIN_RATE_LIMIT_LOCKOUT)
                    || count($state['attempts']) < $maxAttempts)) {
                throw new RuntimeException('زمان یا وضعیت مسدودسازی رکورد محدودسازی معتبر نیست.');
            }
            if (!isset($state['blocked_until']) && count($state['attempts']) >= $maxAttempts) {
                throw new RuntimeException('تعداد تلاش‌ها با وضعیت مسدودسازی رکورد سازگار نیست.');
            }
        }

        $now = time();
        $result = $update($state, $now);

        // Validate callback output too: malformed in-memory state must never
        // be persisted as the next trusted record.
        if (array_diff(array_keys($state), ['blocked_until', 'attempts']) !== []
            || !array_key_exists('attempts', $state)
            || !is_array($state['attempts'])
            || !array_is_list($state['attempts'])
            || count($state['attempts']) > 20) {
            throw new RuntimeException('وضعیت تولیدشده محدودسازی ورود ساختار معتبری ندارد.');
        }
        foreach ($state['attempts'] as $attemptTime) {
            if (!is_int($attemptTime) || $attemptTime < 0 || $attemptTime > $now) {
                throw new RuntimeException('وضعیت تولیدشده شامل زمان تلاش نامعتبر است.');
            }
        }
        if (array_key_exists('blocked_until', $state)) {
            if (!is_int($state['blocked_until'])
                || $state['blocked_until'] <= 0
                || $state['blocked_until'] > ($now + CMS_LOGIN_RATE_LIMIT_LOCKOUT)
                || count($state['attempts']) < $maxAttempts) {
                throw new RuntimeException('وضعیت تولیدشده قفل با آستانه محدودسازی سازگار نیست.');
            }
        } elseif (count($state['attempts']) >= $maxAttempts) {
            throw new RuntimeException('وضعیت تولیدشده به آستانه قفل رسیده اما قفل نشده است.');
        }

        // Serialize before modifying the file, and retain the prior bytes
        // so a failed update can attempt to restore the previous lockout state.
        $encoded = json_encode($state, JSON_THROW_ON_ERROR);
        $originalRaw = $raw;
        $originalSize = strlen($originalRaw);
        try {
            if (rewind($handle) !== true) {
                throw new RuntimeException('بازنشانی موقعیت نوشتن رکورد محدودسازی ناموفق بود.');
            }
            if (!ftruncate($handle, 0)) {
                throw new RuntimeException('به‌روزرسانی وضعیت محدودسازی ورود ناموفق بود.');
            }

            $written = 0;
            $length = strlen($encoded);
            while ($written < $length) {
                $count = fwrite($handle, substr($encoded, $written));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('ذخیره وضعیت محدودسازی ورود کامل نشد.');
                }
                $written += $count;
            }
            if (!fflush($handle)) {
                throw new RuntimeException('ثبت وضعیت محدودسازی ورود روی دیسک ناموفق بود.');
            }
            if (!fsync($handle)) {
                throw new RuntimeException('همگام‌سازی وضعیت محدودسازی ورود ناموفق بود.');
            }
            clearstatcache(true, $file);
            $finalRecordInfo = fstat($handle);
            $finalRecordPathInfo = @lstat($file);
            $finalRecordResolvedInfo = @stat($file);
            if (!is_array($finalRecordInfo) || !is_array($finalRecordPathInfo)
                || !is_array($finalRecordResolvedInfo)
                || (($finalRecordInfo['mode'] & 0170000) !== 0100000)
                || (($finalRecordPathInfo['mode'] & 0170000) !== 0100000)
                || (($finalRecordResolvedInfo['mode'] & 0170000) !== 0100000)
                || $finalRecordInfo['dev'] !== $finalRecordPathInfo['dev']
                || $finalRecordInfo['ino'] !== $finalRecordPathInfo['ino']
                || $finalRecordInfo['dev'] !== $finalRecordResolvedInfo['dev']
                || $finalRecordInfo['ino'] !== $finalRecordResolvedInfo['ino']) {
                throw new RuntimeException('هویت فایل رکورد محدودسازی پس از ذخیره معتبر نیست.');
            }
            if (!isset($finalRecordInfo['size']) || !is_int($finalRecordInfo['size'])
                || $finalRecordInfo['size'] !== $length
                || !isset($finalRecordPathInfo['size']) || $finalRecordPathInfo['size'] !== $length
                || !isset($finalRecordResolvedInfo['size']) || $finalRecordResolvedInfo['size'] !== $length) {
                throw new RuntimeException('اندازه نهایی رکورد محدودسازی با داده نوشته‌شده مطابقت ندارد.');
            }
            if (PHP_OS_FAMILY !== 'Windows'
                && ((($finalRecordInfo['mode'] & 0077) !== 0)
                    || (($finalRecordPathInfo['mode'] & 0077) !== 0)
                    || (($finalRecordResolvedInfo['mode'] & 0077) !== 0))) {
                throw new RuntimeException('مجوز فایل رکورد محدودسازی پس از ذخیره بیش از حد باز است.');
            }
        } catch (Throwable $writeFailure) {
            if (!cms_rate_limit_restore_record($handle, $originalRaw, $file)) {
                cms_rate_limit_log_rollback_failure();
            }
            throw $writeFailure;
        }

        return $result;
    } finally {
        if (!cms_rate_limit_close_record_handle($handle)) {
            cms_rate_limit_log_handle_close_failure();
        }
    }
}

function cms_login_rate_limit_status(string $username, string $ip): int
{
    $key = cms_rate_limit_key('login', strlen(strtolower(trim($username))) . ':' . strtolower(trim($username))
        . strlen($ip) . ':' . $ip);

    return cms_rate_limit_update($key, CMS_LOGIN_RATE_LIMIT_MAX, static function (array &$state, int $now): int {
        $blockedUntil = (int) ($state['blocked_until'] ?? 0);
        if ($blockedUntil > $now) {
            return $blockedUntil - $now;
        }

        if ($blockedUntil !== 0) {
            $state = ['attempts' => []];
        }

        $attempts = array_values(array_filter(
            (array) ($state['attempts'] ?? []),
            static fn ($time): bool => is_int($time) && $time > ($now - CMS_LOGIN_RATE_LIMIT_WINDOW)
        ));
        $state['attempts'] = $attempts;

        return 0;
    });
}

function cms_login_rate_limit_fail(string $username, string $ip): int
{
    $key = cms_rate_limit_key('login', strlen(strtolower(trim($username))) . ':' . strtolower(trim($username))
        . strlen($ip) . ':' . $ip);

    return cms_rate_limit_update($key, CMS_LOGIN_RATE_LIMIT_MAX, static function (array &$state, int $now): int {
        $attempts = array_values(array_filter(
            (array) ($state['attempts'] ?? []),
            static fn ($time): bool => is_int($time) && $time > ($now - CMS_LOGIN_RATE_LIMIT_WINDOW)
        ));
        $attempts[] = $now;
        $state['attempts'] = $attempts;

        if (count($attempts) >= CMS_LOGIN_RATE_LIMIT_MAX) {
            $state['blocked_until'] = $now + CMS_LOGIN_RATE_LIMIT_LOCKOUT;
            return CMS_LOGIN_RATE_LIMIT_LOCKOUT;
        }

        return 0;
    });
}

function cms_login_rate_limit_clear(string $username, string $ip): void
{
    $key = cms_rate_limit_key('login', strlen(strtolower(trim($username))) . ':' . strtolower(trim($username))
        . strlen($ip) . ':' . $ip);

    cms_rate_limit_update($key, CMS_LOGIN_RATE_LIMIT_MAX, static function (array &$state, int $now): void {
        $state = ['attempts' => []];
    });
}

/**
 * A second, IP-wide ceiling prevents bypassing the account-specific counter
 * by cycling through many guessed usernames. Successful login does not clear
 * this counter; old attempts expire naturally with the rolling window.
 */
function cms_login_ip_rate_limit_status(string $ip): int
{
    $key = cms_rate_limit_key('login-ip', $ip);

    return cms_rate_limit_update($key, CMS_LOGIN_IP_RATE_LIMIT_MAX, static function (array &$state, int $now): int {
        $blockedUntil = (int) ($state['blocked_until'] ?? 0);
        if ($blockedUntil > $now) {
            return $blockedUntil - $now;
        }
        if ($blockedUntil !== 0) {
            $state = ['attempts' => []];
        }

        $attempts = array_values(array_filter(
            (array) ($state['attempts'] ?? []),
            static fn ($time): bool => is_int($time) && $time > ($now - CMS_LOGIN_RATE_LIMIT_WINDOW)
        ));
        $state['attempts'] = $attempts;

        return 0;
    });
}

function cms_login_ip_rate_limit_fail(string $ip): int
{
    $key = cms_rate_limit_key('login-ip', $ip);

    return cms_rate_limit_update($key, CMS_LOGIN_IP_RATE_LIMIT_MAX, static function (array &$state, int $now): int {
        $attempts = array_values(array_filter(
            (array) ($state['attempts'] ?? []),
            static fn ($time): bool => is_int($time) && $time > ($now - CMS_LOGIN_RATE_LIMIT_WINDOW)
        ));
        $attempts[] = $now;
        $state['attempts'] = $attempts;

        if (count($attempts) >= CMS_LOGIN_IP_RATE_LIMIT_MAX) {
            $state['blocked_until'] = $now + CMS_LOGIN_RATE_LIMIT_LOCKOUT;
            return CMS_LOGIN_RATE_LIMIT_LOCKOUT;
        }

        return 0;
    });
}
