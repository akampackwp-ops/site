<?php
declare(strict_types=1);

if (!class_exists('CmsGitHubNotFoundException', false)) {
    class CmsGitHubNotFoundException extends RuntimeException {}
}

/**
 * Core-owned GitHub connection shared by all installed modules.
 * Credentials are encrypted in private storage; modules only provide a
 * the fixed central repository and a validated Kaveh workspace path.
 */

function cms_github_storage_directory(): string
{
    if (!defined('CMS_PRIVATE_PATH')) {
        throw new RuntimeException('فضای خصوصی سامانه در دسترس نیست.');
    }
    $private = CMS_PRIVATE_PATH;
    if (is_link($private) || !is_dir($private) || realpath($private) === false) {
        throw new RuntimeException('مسیر فضای خصوصی سامانه معتبر نیست.');
    }
    $directory = $private . DIRECTORY_SEPARATOR . 'integrations';
    if (is_link($directory)) {
        throw new RuntimeException('مسیر اتصالات سامانه امن نیست.');
    }
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت فضای خصوصی اتصالات ممکن نشد.');
    }
    clearstatcache(true, $directory);
    $directoryBefore = @lstat($directory);
    $real = realpath($directory);
    if (!is_array($directoryBefore) || (($directoryBefore['mode'] & 0170000) !== 0040000)
        || is_link($directory) || $real === false || !is_dir($real)
        || !is_readable($real) || !is_writable($real)) {
        throw new RuntimeException('فضای خصوصی اتصالات قابل دسترسی نیست.');
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        if (!@chmod($directory, 0700)) {
            throw new RuntimeException('محدودکردن دسترسی فضای خصوصی اتصالات ممکن نشد.');
        }
        clearstatcache(true, $directory);
        $directoryAfter = @lstat($directory);
        if (!is_array($directoryAfter) || (($directoryAfter['mode'] & 0170000) !== 0040000)
            || is_link($directory)
            || (int) $directoryAfter['dev'] !== (int) $directoryBefore['dev']
            || (int) $directoryAfter['ino'] !== (int) $directoryBefore['ino']
            || ((@fileperms($directory) ?: 0) & 0777) !== 0700) {
            throw new RuntimeException('مجوز یا هویت فضای خصوصی اتصالات تأیید نشد.');
        }
    }
    $documentRootRaw = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
    $documentRoot = $documentRootRaw !== '' ? realpath($documentRootRaw) : false;
    if ($documentRoot !== false) {
        $base = rtrim(str_replace('\\\\', '/', $documentRoot), '/');
        $path = str_replace('\\\\', '/', $real);
        if (PHP_OS_FAMILY === 'Windows') {
            $base = strtolower($base);
            $path = strtolower($path);
        }
        if ($path === $base || str_starts_with($path, $base . '/')) {
            throw new RuntimeException('اطلاعات اتصال باید خارج از DocumentRoot ذخیره شوند.');
        }
    }
    return $real;
}

function cms_github_key(): string
{
    $directory = cms_github_storage_directory();
    $path = $directory . DIRECTORY_SEPARATOR . 'github.key';
    $lockPath = $directory . DIRECTORY_SEPARATOR . 'github-key.lock';
    if (is_link($lockPath) || is_link($path)) {
        throw new RuntimeException('کلید یا قفل رمزنگاری اتصال GitHub معتبر نیست.');
    }
    $lock = @fopen($lockPath, 'c+b');
    if (!is_resource($lock)) {
        throw new RuntimeException('قفل کلید رمزنگاری GitHub ساخته نشد.');
    }
    try {
        $lockOpened = @fstat($lock);
        $lockEntry = @lstat($lockPath);
        if (!is_array($lockOpened) || !is_array($lockEntry)
            || (($lockOpened['mode'] & 0170000) !== 0100000)
            || (($lockEntry['mode'] & 0170000) !== 0100000)
            || (int) $lockOpened['dev'] !== (int) $lockEntry['dev']
            || (int) $lockOpened['ino'] !== (int) $lockEntry['ino']) {
            throw new RuntimeException('هویت قفل کلید GitHub معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            if (!@chmod($lockPath, 0600) || ((@fileperms($lockPath) ?: 0) & 0777) !== 0600) {
                throw new RuntimeException('مجوز قفل کلید GitHub تأیید نشد.');
            }
            clearstatcache(true, $lockPath);
            $afterPermission = @lstat($lockPath);
            $handleAfterPermission = @fstat($lock);
            if (!is_array($afterPermission) || !is_array($handleAfterPermission)
                || (($afterPermission['mode'] & 0170000) !== 0100000)
                || is_link($lockPath)
                || (int) $afterPermission['dev'] !== (int) $lockOpened['dev']
                || (int) $afterPermission['ino'] !== (int) $lockOpened['ino']
                || (int) $handleAfterPermission['dev'] !== (int) $lockOpened['dev']
                || (int) $handleAfterPermission['ino'] !== (int) $lockOpened['ino']
                || ((@fileperms($lockPath) ?: 0) & 0777) !== 0600) {
                throw new RuntimeException('هویت یا مجوز نهایی قفل کلید GitHub تأیید نشد.');
            }
        }
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('قفل کلید GitHub دریافت نشد.');
        }

        clearstatcache(true, $path);
        $before = @lstat($path);
        if ($before === false) {
            clearstatcache(true, $path);
            if (file_exists($path) || is_link($path)) {
                throw new RuntimeException('مسیر کلید GitHub قابل بررسی نیست.');
            }
            $handle = @fopen($path, 'x+b');
            if (!is_resource($handle)) {
                throw new RuntimeException('ساخت کلید رمزنگاری GitHub ناموفق بود.');
            }
            $identity = null;
            try {
                $identity = @fstat($handle);
                $entry = @lstat($path);
                if (!is_array($identity) || !is_array($entry)
                    || (($identity['mode'] & 0170000) !== 0100000)
                    || (int) $identity['dev'] !== (int) $entry['dev']
                    || (int) $identity['ino'] !== (int) $entry['ino']) {
                    throw new RuntimeException('هویت فایل کلید GitHub معتبر نیست.');
                }
                if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($path, 0600) || ((@fileperms($path) ?: 0) & 0777) !== 0600)) {
                    throw new RuntimeException('مجوز کلید GitHub تنظیم نشد.');
                }
                $key = random_bytes(32);
                $offset = 0;
                while ($offset < 32) {
                    $written = fwrite($handle, substr($key, $offset));
                    if (!is_int($written) || $written < 1) {
                        throw new RuntimeException('ذخیره کلید GitHub ناموفق بود.');
                    }
                    $offset += $written;
                }
                if (!fflush($handle) || (function_exists('fsync') && !@fsync($handle))) {
                    throw new RuntimeException('همگام‌سازی کلید GitHub ناموفق بود.');
                }
                $afterWrite = @fstat($handle);
                $pathAfter = @lstat($path);
                if (!is_array($afterWrite) || !is_array($pathAfter)
                    || (int) $afterWrite['dev'] !== (int) $identity['dev']
                    || (int) $afterWrite['ino'] !== (int) $identity['ino']
                    || (int) $afterWrite['size'] !== 32
                    || (int) $pathAfter['dev'] !== (int) $identity['dev']
                    || (int) $pathAfter['ino'] !== (int) $identity['ino']
                    || (int) $pathAfter['size'] !== 32
                    || (PHP_OS_FAMILY !== 'Windows' && ((@fileperms($path) ?: 0) & 0777) !== 0600)) {
                    throw new RuntimeException('تأیید کلید تازه‌ساخته‌شده GitHub ناموفق بود.');
                }
                return $key;
            } catch (Throwable $exception) {
                fclose($handle);
                $entry = @lstat($path);
                if (is_array($identity) && is_array($entry)
                    && (int) $entry['dev'] === (int) $identity['dev']
                    && (int) $entry['ino'] === (int) $identity['ino']) {
                    @unlink($path);
                }
                throw $exception;
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        }

        if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000)
            || !is_int($before['size']) || $before['size'] !== 32 || is_link($path)) {
            throw new RuntimeException('ساختار کلید رمزنگاری GitHub معتبر نیست.');
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('خواندن کلید GitHub ناموفق بود.');
        }
        try {
            $opened = @fstat($handle);
            $entry = @lstat($path);
            if (!is_array($opened) || !is_array($entry)
                || (($opened['mode'] & 0170000) !== 0100000)
                || (int) $opened['dev'] !== (int) $before['dev']
                || (int) $opened['ino'] !== (int) $before['ino']
                || (int) $opened['size'] !== 32
                || (int) $entry['dev'] !== (int) $opened['dev']
                || (int) $entry['ino'] !== (int) $opened['ino']) {
                throw new RuntimeException('هویت فایل کلید GitHub هنگام بازکردن تغییر کرده است.');
            }
            $key = stream_get_contents($handle, 33);
            $after = @fstat($handle);
            $entryAfter = @lstat($path);
            if (!is_string($key) || strlen($key) !== 32
                || !is_array($after) || !is_array($entryAfter)
                || (int) $after['dev'] !== (int) $opened['dev']
                || (int) $after['ino'] !== (int) $opened['ino']
                || (int) $after['size'] !== 32
                || (int) $after['mtime'] !== (int) $opened['mtime']
                || (int) $after['ctime'] !== (int) $opened['ctime']
                || (int) $entryAfter['dev'] !== (int) $opened['dev']
                || (int) $entryAfter['ino'] !== (int) $opened['ino']
                || (int) $entryAfter['size'] !== 32
                || is_link($path)) {
                throw new RuntimeException('کلید GitHub هنگام خواندن تغییر کرده است.');
            }
            if (PHP_OS_FAMILY !== 'Windows') {
                if (!@chmod($path, 0600) || ((@fileperms($path) ?: 0) & 0777) !== 0600) {
                    throw new RuntimeException('مجوز کلید GitHub معتبر نیست.');
                }
                clearstatcache(true, $path);
                $permissionEntry = @lstat($path);
                if (!is_array($permissionEntry) || (($permissionEntry['mode'] & 0170000) !== 0100000)
                    || is_link($path)
                    || (int) $permissionEntry['dev'] !== (int) $opened['dev']
                    || (int) $permissionEntry['ino'] !== (int) $opened['ino']
                    || (int) $permissionEntry['size'] !== 32
                    || ((@fileperms($path) ?: 0) & 0777) !== 0600) {
                    throw new RuntimeException('هویت یا مجوز نهایی کلید GitHub تأیید نشد.');
                }
            }
            return $key;
        } finally {
            fclose($handle);
        }
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_github_encrypt_token(string $token): array
{
    if ($token === '') {
        return [];
    }
    if (strlen($token) < 20 || strlen($token) > 4096
        || preg_match('/[\\x00-\\x20\\x7f]/', $token) === 1) {
        throw new InvalidArgumentException('طول یا قالب توکن GitHub معتبر نیست.');
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($token, 'aes-256-gcm', cms_github_key(), OPENSSL_RAW_DATA, $iv, $tag, 'kaveh-github-v1', 16);
    if (!is_string($cipher)) {
        throw new RuntimeException('رمزنگاری توکن GitHub ناموفق بود.');
    }
    return ['iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'value' => base64_encode($cipher)];
}

function cms_github_decrypt_token(array $box): string
{
    if ($box === []) {
        return '';
    }
    if (array_diff(array_keys($box), ['iv', 'tag', 'value']) !== []
        || !isset($box['iv'], $box['tag'], $box['value'])
        || !is_string($box['iv']) || !is_string($box['tag']) || !is_string($box['value'])
        || $box['iv'] === '' || $box['tag'] === '' || $box['value'] === ''
        || strlen($box['iv']) > 32 || strlen($box['tag']) > 32 || strlen($box['value']) > 8192) {
        throw new RuntimeException('ساختار اطلاعات رمزنگاری‌شده GitHub معتبر نیست.');
    }
    $iv = base64_decode($box['iv'], true);
    $tag = base64_decode($box['tag'], true);
    $cipher = base64_decode($box['value'], true);
    if (!is_string($iv) || strlen($iv) !== 12 || base64_encode($iv) !== $box['iv']
        || !is_string($tag) || strlen($tag) !== 16 || base64_encode($tag) !== $box['tag']
        || !is_string($cipher) || strlen($cipher) < 20 || strlen($cipher) > 4096
        || base64_encode($cipher) !== $box['value']) {
        throw new RuntimeException('اطلاعات رمزنگاری‌شده GitHub معتبر نیست.');
    }
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', cms_github_key(), OPENSSL_RAW_DATA, $iv, $tag, 'kaveh-github-v1');
    if (!is_string($plain) || strlen($plain) < 20 || strlen($plain) > 4096
        || preg_match('/[\\x00-\\x20\\x7f]/', $plain) === 1) {
        throw new RuntimeException('رمزگشایی توکن GitHub ناموفق بود.');
    }
    return $plain;
}

function cms_github_config_path(): string
{
    return cms_github_storage_directory() . DIRECTORY_SEPARATOR . 'github.json';
}

function cms_github_config_read(): array
{
    $path = cms_github_config_path();
    $before = @lstat($path);
    if ($before === false) {
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('مسیر تنظیمات GitHub قابل بررسی نیست.');
        }
        return ['schema' => 1, 'token' => [], 'account' => '', 'updated_at' => null, 'repository' => '', 'branch' => 'main'];
    }
    if (($before['mode'] & 0170000) !== 0100000 || is_link($path)
        || !is_int($before['size']) || $before['size'] < 2 || $before['size'] > 16384) {
        throw new RuntimeException('حجم یا نوع فایل تنظیمات GitHub معتبر نیست.');
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) {
        throw new RuntimeException('فایل تنظیمات GitHub باز نشد.');
    }
    try {
        $opened = @fstat($handle);
        if (!is_array($opened) || (($opened['mode'] & 0170000) !== 0100000)
            || (int) $opened['dev'] !== (int) $before['dev']
            || (int) $opened['ino'] !== (int) $before['ino']
            || (int) $opened['size'] !== (int) $before['size']) {
            throw new RuntimeException('هویت فایل تنظیمات GitHub هنگام بازکردن تغییر کرده است.');
        }
        $raw = stream_get_contents($handle, 16385);
        $after = @fstat($handle);
        $pathAfter = @lstat($path);
        if (!is_string($raw) || strlen($raw) > 16384 || !is_array($after) || !is_array($pathAfter)
            || (($pathAfter['mode'] & 0170000) !== 0100000)
            || (int) $after['dev'] !== (int) $opened['dev']
            || (int) $after['ino'] !== (int) $opened['ino']
            || (int) $after['size'] !== (int) $opened['size']
            || (int) $after['mtime'] !== (int) $opened['mtime']
            || (int) $after['ctime'] !== (int) $opened['ctime']
            || (int) $pathAfter['dev'] !== (int) $opened['dev']
            || (int) $pathAfter['ino'] !== (int) $opened['ino']
            || (int) $pathAfter['size'] !== (int) $opened['size']
            || is_link($path)) {
            throw new RuntimeException('خواندن پایدار تنظیمات GitHub تأیید نشد.');
        }
    } finally {
        fclose($handle);
    }
    if (str_ends_with($raw, '\\n')) {
        // Accept the exact legacy two-character suffix written by older builds.
        $raw = substr($raw, 0, -2);
    }
    $config = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($config) || array_is_list($config) || ($config['schema'] ?? null) !== 1) {
        throw new RuntimeException('ساختار تنظیمات GitHub معتبر نیست.');
    }
    $config += ['token' => [], 'account' => '', 'updated_at' => null, 'repository' => '', 'branch' => 'main'];
    if (!is_array($config['token']) || !is_string($config['account'])
        || strlen($config['account']) > 39
        || ($config['account'] !== '' && preg_match('/\\A[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\\z/D', $config['account']) !== 1)) {
        throw new RuntimeException('فیلدهای اتصال GitHub در تنظیمات معتبر نیستند.');
    }
    return $config;
}

function cms_github_config_write(array $config): void
{
    if (($config['schema'] ?? null) !== 1 || !isset($config['token'], $config['account'])
        || !is_array($config['token']) || !is_string($config['account'])
        || strlen($config['account']) > 39
        || ($config['account'] !== '' && preg_match('/\\A[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\\z/D', $config['account']) !== 1)) {
        throw new RuntimeException('ساختار تنظیمات اتصال GitHub برای ذخیره معتبر نیست.');
    }
    if ($config['token'] !== []) {
        cms_github_decrypt_token($config['token']);
    }
    $path = cms_github_config_path();
    $directory = dirname($path);
    if (is_link($directory) || !is_dir($directory)) {
        throw new RuntimeException('مسیر ذخیره اتصال GitHub معتبر نیست.');
    }
    $target = @lstat($path);
    if ($target !== false && (($target['mode'] & 0170000) !== 0100000 || is_link($path))) {
        throw new RuntimeException('فایل مقصد تنظیمات GitHub معتبر نیست.');
    }
    $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    $length = strlen($json);
    if ($length > 16384) {
        throw new RuntimeException('تنظیمات GitHub بیش از حد مجاز است.');
    }
    $temporary = $directory . DIRECTORY_SEPARATOR . '.github-config-' . bin2hex(random_bytes(12)) . '.tmp';
    $handle = @fopen($temporary, 'x+b');
    if (!is_resource($handle)) {
        throw new RuntimeException('فایل موقت تنظیمات GitHub ساخته نشد.');
    }
    $identity = null;
    try {
        $identity = @fstat($handle);
        $entry = @lstat($temporary);
        if (!is_array($identity) || !is_array($entry)
            || (($identity['mode'] & 0170000) !== 0100000)
            || (int) $identity['dev'] !== (int) $entry['dev']
            || (int) $identity['ino'] !== (int) $entry['ino']) {
            throw new RuntimeException('هویت فایل موقت تنظیمات GitHub معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($temporary, 0600) || ((@fileperms($temporary) ?: 0) & 0777) !== 0600)) {
            throw new RuntimeException('مجوز فایل موقت GitHub تأیید نشد.');
        }
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($handle, substr($json, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('نوشتن تنظیمات GitHub کامل نشد.');
            }
            $offset += $written;
        }
        if (!fflush($handle) || (function_exists('fsync') && !@fsync($handle))) {
            throw new RuntimeException('همگام‌سازی تنظیمات GitHub ناموفق بود.');
        }
        $afterWrite = @fstat($handle);
        $pathWrite = @lstat($temporary);
        if (!is_array($afterWrite) || !is_array($pathWrite)
            || (int) $afterWrite['dev'] !== (int) $identity['dev']
            || (int) $afterWrite['ino'] !== (int) $identity['ino']
            || (int) $afterWrite['size'] !== $length
            || (int) $pathWrite['dev'] !== (int) $identity['dev']
            || (int) $pathWrite['ino'] !== (int) $identity['ino']
            || (int) $pathWrite['size'] !== $length
            || (PHP_OS_FAMILY !== 'Windows' && ((@fileperms($temporary) ?: 0) & 0777) !== 0600)) {
            throw new RuntimeException('تأیید فایل موقت تنظیمات GitHub ناموفق بود.');
        }
    } catch (Throwable $exception) {
        fclose($handle);
        $entry = @lstat($temporary);
        if (is_array($identity) && is_array($entry)
            && (int) $entry['dev'] === (int) $identity['dev'] && (int) $entry['ino'] === (int) $identity['ino']) {
            @unlink($temporary);
        }
        throw $exception;
    }
    fclose($handle);
    $current = @lstat($path);
    if (($target === false && $current !== false)
        || ($target !== false && (!is_array($current)
            || (int) $current['dev'] !== (int) $target['dev']
            || (int) $current['ino'] !== (int) $target['ino']))) {
        $entry = @lstat($temporary);
        if (is_array($entry) && is_array($identity)
            && (int) $entry['dev'] === (int) $identity['dev'] && (int) $entry['ino'] === (int) $identity['ino']) {
            @unlink($temporary);
        }
        throw new RuntimeException('فایل مقصد تنظیمات GitHub هنگام ذخیره تغییر کرده است.');
    }
    if (!@rename($temporary, $path)) {
        $entry = @lstat($temporary);
        if (is_array($entry) && is_array($identity)
            && (int) $entry['dev'] === (int) $identity['dev'] && (int) $entry['ino'] === (int) $identity['ino']) {
            @unlink($temporary);
        }
        throw new RuntimeException('انتشار اتمیک تنظیمات GitHub ناموفق بود.');
    }
    $final = @lstat($path);
    if (!is_array($final) || (($final['mode'] & 0170000) !== 0100000)
        || !is_array($identity) || (int) $final['dev'] !== (int) $identity['dev']
        || (int) $final['ino'] !== (int) $identity['ino'] || (int) $final['size'] !== $length
        || is_link($path)) {
        throw new RuntimeException('هویت فایل نهایی تنظیمات GitHub تأیید نشد.');
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        if (!@chmod($path, 0600) || ((@fileperms($path) ?: 0) & 0777) !== 0600) {
            throw new RuntimeException('مجوز فایل نهایی تنظیمات GitHub تأیید نشد.');
        }
        clearstatcache(true, $path);
        $permissionFinal = @lstat($path);
        if (!is_array($permissionFinal) || (($permissionFinal['mode'] & 0170000) !== 0100000)
            || is_link($path)
            || (int) $permissionFinal['dev'] !== (int) $identity['dev']
            || (int) $permissionFinal['ino'] !== (int) $identity['ino']
            || (int) $permissionFinal['size'] !== $length
            || ((@fileperms($path) ?: 0) & 0777) !== 0600) {
            throw new RuntimeException('هویت یا مجوز نهایی فایل تنظیمات GitHub تأیید نشد.');
        }
    }
}

function cms_github_config_update(callable $mutator): array
{
    $directory = dirname(cms_github_config_path());
    if (is_link($directory) || !is_dir($directory)) {
        throw new RuntimeException('مسیر تنظیمات GitHub برای قفل‌گذاری معتبر نیست.');
    }
    $lockPath = $directory . DIRECTORY_SEPARATOR . 'github-config.lock';
    if (is_link($lockPath)) {
        throw new RuntimeException('قفل تنظیمات GitHub معتبر نیست.');
    }
    $lock = @fopen($lockPath, 'c+b');
    if (!is_resource($lock)) {
        throw new RuntimeException('قفل تنظیمات GitHub ساخته نشد.');
    }
    try {
        $opened = @fstat($lock);
        $entry = @lstat($lockPath);
        if (!is_array($opened) || !is_array($entry)
            || (($opened['mode'] & 0170000) !== 0100000)
            || (($entry['mode'] & 0170000) !== 0100000)
            || (int) $opened['dev'] !== (int) $entry['dev']
            || (int) $opened['ino'] !== (int) $entry['ino']) {
            throw new RuntimeException('هویت قفل تنظیمات GitHub معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            if (!@chmod($lockPath, 0600) || ((@fileperms($lockPath) ?: 0) & 0777) !== 0600) {
                throw new RuntimeException('مجوز قفل تنظیمات GitHub تأیید نشد.');
            }
            clearstatcache(true, $lockPath);
            $afterPermission = @lstat($lockPath);
            $handleAfterPermission = @fstat($lock);
            if (!is_array($afterPermission) || !is_array($handleAfterPermission)
                || (($afterPermission['mode'] & 0170000) !== 0100000)
                || is_link($lockPath)
                || (int) $afterPermission['dev'] !== (int) $opened['dev']
                || (int) $afterPermission['ino'] !== (int) $opened['ino']
                || (int) $handleAfterPermission['dev'] !== (int) $opened['dev']
                || (int) $handleAfterPermission['ino'] !== (int) $opened['ino']
                || ((@fileperms($lockPath) ?: 0) & 0777) !== 0600) {
                throw new RuntimeException('هویت یا مجوز نهایی قفل تنظیمات GitHub تأیید نشد.');
            }
        }
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('قفل تنظیمات GitHub دریافت نشد.');
        }
        $config = cms_github_config_read();
        $next = $mutator($config);
        if (!is_array($next)) {
            throw new RuntimeException('تغییر تنظیمات GitHub معتبر نیست.');
        }
        cms_github_config_write($next);
        return $next;
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_github_token(): string
{
    $config = cms_github_config_read();
    return cms_github_decrypt_token(is_array($config['token'] ?? null) ? $config['token'] : []);
}

function cms_github_connection_status(): array
{
    $config = cms_github_config_read();
    $token = cms_github_decrypt_token(is_array($config['token'] ?? null) ? $config['token'] : []);
    $backoff = cms_github_api_backoff_update(static fn(array $state): array => $state, false);
    $repositorySettings = cms_github_repository_settings();
    return [
        'connected' => $token !== '',
        'account' => is_string($config['account'] ?? null) ? (string) $config['account'] : '',
        'repository' => $repositorySettings['repository'],
        'branch' => $repositorySettings['branch'],
        'repository_verified_at' => is_string($config['repository_verified_at'] ?? null) ? (string) $config['repository_verified_at'] : '',
        'updated_at' => is_string($config['updated_at'] ?? null) ? (string) $config['updated_at'] : '',
        'last_checked_at' => is_string($config['last_checked_at'] ?? null) ? (string) $config['last_checked_at'] : '',
        'api_retry_after' => max(0, (int) ($backoff['retry_after'] ?? 0)),
        'api_last_failure_at' => is_string($backoff['last_failure_at'] ?? null) ? (string) $backoff['last_failure_at'] : '',
        'api_last_failure_reason' => is_string($backoff['last_failure_reason'] ?? null) ? (string) $backoff['last_failure_reason'] : '',
    ];
}

function cms_github_api_backoff_timestamp_valid(mixed $value): bool
{
    if (!is_string($value)
        || preg_match('/\\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[+-][0-9]{2}:[0-9]{2}\\z/D', $value) !== 1) {
        return false;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $parsed instanceof DateTimeImmutable
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $parsed->format('Y-m-d\\TH:i:sP') === $value;
}

function cms_github_api_backoff_retry_after_valid(mixed $value, ?int $now = null): bool
{
    $now = $now ?? time();
    return is_int($value) && $value >= 0 && $value <= $now + 86400;
}

function cms_github_api_backoff_update(callable $mutator, bool $write = true): array
{
    $directory = cms_github_storage_directory();
    $lockPath = $directory . DIRECTORY_SEPARATOR . 'github-api-backoff.lock';
    $statePath = $directory . DIRECTORY_SEPARATOR . 'github-api-backoff.json';
    if (is_link($lockPath) || is_link($statePath)) {
        throw new RuntimeException('فایل وضعیت محدودیت GitHub معتبر نیست.');
    }
    $lock = @fopen($lockPath, 'c+b');
    if (!is_resource($lock)) {
        throw new RuntimeException('قفل وضعیت محدودیت GitHub ساخته نشد.');
    }
    try {
        $opened = @fstat($lock);
        $entry = @lstat($lockPath);
        if (!is_array($opened) || !is_array($entry)
            || (($opened['mode'] & 0170000) !== 0100000)
            || (($entry['mode'] & 0170000) !== 0100000)
            || (int) $opened['dev'] !== (int) $entry['dev']
            || (int) $opened['ino'] !== (int) $entry['ino']) {
            throw new RuntimeException('هویت قفل وضعیت محدودیت GitHub معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            if (!@chmod($lockPath, 0600) || ((@fileperms($lockPath) ?: 0) & 0777) !== 0600) {
                throw new RuntimeException('مجوز قفل وضعیت محدودیت GitHub تأیید نشد.');
            }
            clearstatcache(true, $lockPath);
            $afterPermission = @lstat($lockPath);
            $handleAfterPermission = @fstat($lock);
            if (!is_array($afterPermission) || !is_array($handleAfterPermission)
                || (($afterPermission['mode'] & 0170000) !== 0100000)
                || is_link($lockPath)
                || (int) $afterPermission['dev'] !== (int) $opened['dev']
                || (int) $afterPermission['ino'] !== (int) $opened['ino']
                || (int) $handleAfterPermission['dev'] !== (int) $opened['dev']
                || (int) $handleAfterPermission['ino'] !== (int) $opened['ino']
                || ((@fileperms($lockPath) ?: 0) & 0777) !== 0600) {
                throw new RuntimeException('هویت یا مجوز نهایی قفل وضعیت محدودیت GitHub تأیید نشد.');
            }
        }
        $lockMode = $write ? LOCK_EX : LOCK_SH;
        if (!flock($lock, $lockMode)) {
            throw new RuntimeException('قفل وضعیت محدودیت GitHub دریافت نشد.');
        }
        $state = ['failure_count' => 0, 'last_failure_at' => null, 'last_failure_reason' => '', 'retry_after' => 0];
        if (file_exists($statePath)) {
            $before = @lstat($statePath);
            if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000)
                || !is_int($before['size']) || $before['size'] < 2 || $before['size'] > 4096) {
                throw new RuntimeException('فایل وضعیت محدودیت GitHub معتبر نیست.');
            }
            $handle = @fopen($statePath, 'rb');
            if (!is_resource($handle)) {
                throw new RuntimeException('بازکردن وضعیت محدودیت GitHub ناموفق بود.');
            }
            try {
                $opened = @fstat($handle);
                $raw = stream_get_contents($handle, 4097);
                $after = @lstat($statePath);
                if (!is_array($opened) || (($opened['mode'] & 0170000) !== 0100000)
                    || (int) $opened['dev'] !== (int) $before['dev']
                    || (int) $opened['ino'] !== (int) $before['ino']
                    || (int) $opened['size'] !== (int) $before['size']
                    || !is_string($raw) || strlen($raw) !== (int) $before['size']
                    || !is_array($after) || (int) $before['dev'] !== (int) $after['dev']
                    || (int) $before['ino'] !== (int) $after['ino']
                    || (int) $before['size'] !== (int) $after['size']
                    || is_link($statePath)) {
                    throw new RuntimeException('خواندن پایدار وضعیت محدودیت GitHub ناموفق بود.');
                }
                $openedAfter = @fstat($handle);
                if (!is_array($openedAfter) || (int) $opened['dev'] !== (int) $openedAfter['dev']
                    || (int) $opened['ino'] !== (int) $openedAfter['ino']
                    || (int) $opened['size'] !== (int) $openedAfter['size']
                    || (int) $opened['mtime'] !== (int) $openedAfter['mtime']
                    || (int) $opened['ctime'] !== (int) $openedAfter['ctime']) {
                    throw new RuntimeException('وضعیت محدودیت GitHub هنگام خواندن تغییر کرده است.');
                }
            } finally {
                fclose($handle);
            }
            $decoded = json_decode($raw, true, 8);
            if (!is_array($decoded) || array_is_list($decoded)
                || array_diff(array_keys($decoded), ['failure_count', 'last_failure_at', 'last_failure_reason', 'retry_after']) !== []) {
                throw new RuntimeException('ساختار وضعیت محدودیت GitHub معتبر نیست.');
            }
            $candidate = $decoded + $state;
            if (!is_int($candidate['failure_count']) || $candidate['failure_count'] < 0 || $candidate['failure_count'] > 8
                || !($candidate['last_failure_at'] === null || cms_github_api_backoff_timestamp_valid($candidate['last_failure_at']))
                || !is_string($candidate['last_failure_reason']) || strlen($candidate['last_failure_reason']) > 80
                || preg_match('/\\A[a-z0-9_-]*\\z/iD', $candidate['last_failure_reason']) !== 1
                || !cms_github_api_backoff_retry_after_valid($candidate['retry_after'])
                || ($candidate['failure_count'] === 0
                    ? ($candidate['last_failure_at'] !== null || $candidate['last_failure_reason'] !== '' || $candidate['retry_after'] !== 0)
                    : ($candidate['last_failure_at'] === null || $candidate['last_failure_reason'] === '' || $candidate['retry_after'] === 0))) {
                throw new RuntimeException('مقادیر وضعیت محدودیت GitHub معتبر نیستند.');
            }
            $state = $candidate;
        }
        $next = $mutator($state);
        if (!is_array($next) || array_is_list($next)
            || array_diff(array_keys($next), ['failure_count', 'last_failure_at', 'last_failure_reason', 'retry_after']) !== []
            || !isset($next['failure_count'], $next['last_failure_reason'], $next['retry_after'])
            || !is_int($next['failure_count']) || $next['failure_count'] < 0 || $next['failure_count'] > 8
            || !(($next['last_failure_at'] ?? null) === null || cms_github_api_backoff_timestamp_valid($next['last_failure_at']))
            || !is_string($next['last_failure_reason']) || strlen($next['last_failure_reason']) > 80
            || preg_match('/\\A[a-z0-9_-]*\\z/iD', $next['last_failure_reason']) !== 1
            || !cms_github_api_backoff_retry_after_valid($next['retry_after'])
            || ($next['failure_count'] === 0
                ? (($next['last_failure_at'] ?? null) !== null || $next['last_failure_reason'] !== '' || $next['retry_after'] !== 0)
                : (($next['last_failure_at'] ?? null) === null || $next['last_failure_reason'] === '' || $next['retry_after'] === 0))) {
            throw new RuntimeException('خروجی به‌روزرسانی وضعیت محدودیت GitHub معتبر نیست.');
        }
        if (!$write) {
            return $next;
        }
        $json = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($json) > 4096) {
            throw new RuntimeException('وضعیت محدودیت GitHub بیش از حد مجاز است.');
        }
        $temporary = $statePath . '.tmp.' . bin2hex(random_bytes(8));
        $handle = @fopen($temporary, 'x+b');
        if (!is_resource($handle)) {
            throw new RuntimeException('فایل موقت وضعیت محدودیت GitHub ساخته نشد.');
        }
        $temporaryIdentity = null;
        try {
            $openedTemp = @fstat($handle);
            $tempEntry = @lstat($temporary);
            if (!is_array($openedTemp) || !is_array($tempEntry)
                || (($openedTemp['mode'] & 0170000) !== 0100000)
                || (int) $openedTemp['dev'] !== (int) $tempEntry['dev']
                || (int) $openedTemp['ino'] !== (int) $tempEntry['ino']) {
                throw new RuntimeException('هویت فایل موقت وضعیت محدودیت GitHub معتبر نیست.');
            }
            $temporaryIdentity = ['dev' => (int) $openedTemp['dev'], 'ino' => (int) $openedTemp['ino']];
            if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($temporary, 0600) || ((@fileperms($temporary) ?: 0) & 0777) !== 0600)) {
                throw new RuntimeException('مجوز فایل موقت وضعیت محدودیت GitHub تأیید نشد.');
            }
            $offset = 0;
            while ($offset < strlen($json)) {
                $written = fwrite($handle, substr($json, $offset));
                if (!is_int($written) || $written < 1) {
                    throw new RuntimeException('نوشتن وضعیت محدودیت GitHub کامل نشد.');
                }
                $offset += $written;
            }
            if (!fflush($handle) || (function_exists('fsync') && !@fsync($handle))) {
                throw new RuntimeException('همگام‌سازی وضعیت محدودیت GitHub ناموفق بود.');
            }
            $afterWrite = @fstat($handle);
            $tempAfterWrite = @lstat($temporary);
            if (!is_array($afterWrite) || !is_array($tempAfterWrite)
                || (int) $afterWrite['dev'] !== $temporaryIdentity['dev']
                || (int) $afterWrite['ino'] !== $temporaryIdentity['ino']
                || (int) $afterWrite['size'] !== strlen($json)
                || (int) $tempAfterWrite['dev'] !== $temporaryIdentity['dev']
                || (int) $tempAfterWrite['ino'] !== $temporaryIdentity['ino']
                || (int) $tempAfterWrite['size'] !== strlen($json)
                || is_link($temporary)) {
                throw new RuntimeException('هویت یا اندازه فایل موقت وضعیت محدودیت GitHub پس از نوشتن تغییر کرده است.');
            }
        } catch (Throwable $exception) {
            fclose($handle);
            $currentTemp = @lstat($temporary);
            if (is_array($currentTemp) && is_array($temporaryIdentity)
                && (int) $currentTemp['dev'] === $temporaryIdentity['dev']
                && (int) $currentTemp['ino'] === $temporaryIdentity['ino']) {
                @unlink($temporary);
            }
            throw $exception;
        }
        fclose($handle);
        $tempBeforeRename = @lstat($temporary);
        if (!is_array($tempBeforeRename) || !is_array($temporaryIdentity)
            || (int) $tempBeforeRename['dev'] !== $temporaryIdentity['dev']
            || (int) $tempBeforeRename['ino'] !== $temporaryIdentity['ino']
            || (int) $tempBeforeRename['size'] !== strlen($json)
            || is_link($temporary)
            || !@rename($temporary, $statePath)) {
            $currentTemp = @lstat($temporary);
            if (is_array($currentTemp) && is_array($temporaryIdentity)
                && (int) $currentTemp['dev'] === $temporaryIdentity['dev']
                && (int) $currentTemp['ino'] === $temporaryIdentity['ino']) {
                @unlink($temporary);
            }
            throw new RuntimeException('ثبت اتمیک وضعیت محدودیت GitHub ناموفق بود.');
        }
        $finalState = @lstat($statePath);
        if (!is_array($finalState) || (($finalState['mode'] & 0170000) !== 0100000)
            || (int) $finalState['dev'] !== $temporaryIdentity['dev']
            || (int) $finalState['ino'] !== $temporaryIdentity['ino']
            || (int) $finalState['size'] !== strlen($json)
            || is_link($statePath)) {
            throw new RuntimeException('هویت فایل نهایی وضعیت محدودیت GitHub تأیید نشد.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            if (!@chmod($statePath, 0600) || ((@fileperms($statePath) ?: 0) & 0777) !== 0600) {
                throw new RuntimeException('مجوز فایل وضعیت محدودیت GitHub تأیید نشد.');
            }
            clearstatcache(true, $statePath);
            $permissionEntry = @lstat($statePath);
            if (!is_array($permissionEntry) || (($permissionEntry['mode'] & 0170000) !== 0100000)
                || is_link($statePath)
                || (int) $permissionEntry['dev'] !== $temporaryIdentity['dev']
                || (int) $permissionEntry['ino'] !== $temporaryIdentity['ino']
                || (int) $permissionEntry['size'] !== strlen($json)
                || ((@fileperms($statePath) ?: 0) & 0777) !== 0600) {
                throw new RuntimeException('هویت یا مجوز نهایی فایل وضعیت محدودیت GitHub تأیید نشد.');
            }
        }
        return $next;
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_github_api_backoff_assert(bool $bypass = false): void
{
    if ($bypass) return;
    $state = cms_github_api_backoff_update(static fn(array $current): array => $current, false);
    $retryAt = max(0, (int) ($state['retry_after'] ?? 0));
    $remaining = $retryAt - time();
    if ($remaining > 0) {
        throw new RuntimeException('ارتباط GitHub موقتاً متوقف شده است؛ برای جلوگیری از کندی پنل، تلاش بعدی پس از پایان زمان انتظار انجام می‌شود (' . max(1, (int) ceil($remaining / 60)) . ' دقیقه).');
    }
}

function cms_github_retry_after_timestamp(array $headers, ?int $now = null): ?int
{
    $now = $now ?? time();
    $candidates = [];
    $retryAfter = $headers['retry-after'] ?? null;
    if (is_string($retryAfter) && $retryAfter !== '') {
        if (preg_match('/\\A[0-9]{1,8}\\z/D', $retryAfter) === 1) {
            $seconds = (int) $retryAfter;
            if ($seconds > 0 && $seconds <= 86400) {
                $candidates[] = $now + $seconds;
            }
        } else {
            $date = null;
            if (preg_match('/\\A(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), [0-9]{2} (?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT\\z/D', $retryAfter) === 1) {
                $parsed = DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \\G\\M\\T', $retryAfter, new DateTimeZone('GMT'));
                $errors = DateTimeImmutable::getLastErrors();
                if ($parsed instanceof DateTimeImmutable
                    && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                    && $parsed->format('D, d M Y H:i:s \\G\\M\\T') === $retryAfter) {
                    $date = $parsed->getTimestamp();
                }
            }
            if (is_int($date) && $date > $now && $date <= $now + 86400) {
                $candidates[] = $date;
            }
        }
    }
    $reset = $headers['x-ratelimit-reset'] ?? null;
    if (is_string($reset) && preg_match('/\\A[0-9]{1,12}\\z/D', $reset) === 1) {
        $timestamp = (int) $reset;
        if ($timestamp > $now && $timestamp <= $now + 86400) {
            $candidates[] = $timestamp;
        }
    }
    return $candidates === [] ? null : max($candidates);
}

function cms_github_api_backoff_failure(string $reason, int $status = 0, ?int $retryAt = null): void
{
    try {
        cms_github_api_backoff_update(static function (array $state) use ($reason, $status, $retryAt): array {
            $attempt = min(8, max(0, (int) ($state['failure_count'] ?? 0)) + 1);
            $delay = ($status === 401 || $status === 403)
                ? 3600
                : min(1800, 60 * (2 ** min(5, $attempt - 1)));
            $state['failure_count'] = $attempt;
            $state['last_failure_at'] = gmdate(DATE_ATOM);
            $state['last_failure_reason'] = preg_replace('/[^a-z0-9_-]/i', '', $reason) ?: 'request_failed';
            $now = time();
            $state['retry_after'] = $retryAt !== null && $retryAt > $now
                ? max($now + $delay, min($retryAt, $now + 86400))
                : $now + $delay;
            return $state;
        });
    } catch (Throwable $stateError) {
        error_log('GitHub API backoff state could not be saved: ' . get_class($stateError));
    }
}

function cms_github_api_backoff_clear(): void
{
    try {
        cms_github_api_backoff_update(static function (array $state): array {
            $cleared = [
                'failure_count' => 0,
                'last_failure_at' => null,
                'last_failure_reason' => '',
                'retry_after' => 0,
            ];
            if ($state === $cleared) {
                return $state;
            }
            return $cleared;
        }, true);
    } catch (Throwable $stateError) {
        error_log('GitHub API backoff state could not be cleared: ' . get_class($stateError));
    }
}

function cms_github_http_request(string $method, string $url, string $token, array $payload = [], int $maxBytes = 12582912, bool $bypassBackoff = false): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('برای اتصال امن GitHub افزونه cURL در PHP باید فعال باشد.');
    }
    if (strlen($token) < 20 || strlen($token) > 4096
        || preg_match('/[\\x00-\\x20\\x7f]/', $token) === 1
        || !in_array($method, ['GET', 'PUT', 'DELETE'], true)
        || ($method === 'GET' && $payload !== [])
        || ($method === 'PUT' && ($payload === [] || array_is_list($payload)))
        || ($method === 'DELETE' && (!is_string($payload['message'] ?? null) || !is_string($payload['sha'] ?? null) || preg_match('/\\A[a-f0-9]{40}\\z/iD', $payload['sha']) !== 1))
        || $maxBytes < 1 || $maxBytes > 20971520) {
        throw new InvalidArgumentException('درخواست GitHub معتبر نیست.');
    }
    if (PHP_SAPI !== 'cli' && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        throw new RuntimeException('درخواست شبکه‌ای GitHub از زمان بارگذاری صفحه مجاز نیست؛ این عملیات باید در Worker یا با اقدام صریح مدیر انجام شود.');
    }
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || strtolower((string) ($parts['host'] ?? '')) !== 'api.github.com'
        || (int) ($parts['port'] ?? 443) !== 443
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
        throw new InvalidArgumentException('نشانی درخواست GitHub معتبر نیست.');
    }
    cms_github_api_backoff_assert($bypassBackoff);

    $headers = [
        'Accept: application/vnd.github+json',
        'Authorization: Bearer ' . $token,
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: Kaveh-CMS',
    ];
    $raw = '';
    $responseHeaders = [];
    $invalidResponseHeaders = [];
    $tooLarge = false;
    $options = [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        // This runs only during an explicit admin POST. GitHub Contents writes can
        // take longer on slower routes; allow a bounded retry window without moving
        // network work into public page requests or background workers.
        // The admin publish action has a 90-second total request budget.
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_LOW_SPEED_LIMIT => 1,
        CURLOPT_LOW_SPEED_TIME => 20,
        CURLOPT_NOSIGNAL => 1,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$raw, &$tooLarge, $maxBytes): int {
            $length = strlen($chunk);
            if (strlen($raw) + $length > $maxBytes) {
                $tooLarge = true;
                return 0;
            }
            $raw .= $chunk;
            return $length;
        },
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders, &$invalidResponseHeaders): int {
            $length = strlen($line);
            if (str_starts_with($line, 'HTTP/')) {
                // A new HTTP response block (e.g. proxy/informational response) starts here.
                // Discard retry headers from any preceding block; only the final response counts.
                $responseHeaders = [];
                $invalidResponseHeaders = [];
                return $length;
            }
            $separator = strpos($line, ':');
            if ($separator !== false) {
                $name = strtolower(trim(substr($line, 0, $separator)));
                $value = trim(substr($line, $separator + 1));
                if (in_array($name, ['retry-after', 'x-ratelimit-reset'], true) && $value !== '') {
                    if (isset($responseHeaders[$name]) || isset($invalidResponseHeaders[$name])) {
                        // Conflicting duplicate retry headers are ambiguous; ignore that header.
                        unset($responseHeaders[$name]);
                        $invalidResponseHeaders[$name] = true;
                    } else {
                        $responseHeaders[$name] = $value;
                    }
                }
            }
            return $length;
        },
    ];
    if ($payload !== []) {
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER] = $headers;
        $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('ساخت درخواست GitHub ناموفق بود.');
    }
    if (!curl_setopt_array($handle, $options)) {
        curl_close($handle);
        throw new RuntimeException('تنظیمات درخواست امن GitHub اعمال نشد.');
    }
    $ok = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($handle);
    curl_close($handle);
    if ($tooLarge || $ok !== true) {
        cms_github_api_backoff_failure($tooLarge ? 'response_too_large' : 'network');
        throw new RuntimeException($tooLarge ? 'پاسخ GitHub از حد حجم مجاز بیشتر است.' : 'ارتباط امن با GitHub برقرار نشد: ' . substr($curlError, 0, 160));
    }
    $decodedObject = $raw === '' ? null : json_decode($raw);
    $decoded = $raw === '' ? null : json_decode($raw, true);
    // GitHub Contents API returns a JSON array when listing a directory,
    // while single-file and mutation endpoints return JSON objects.
    // Accept arrays for GET requests without weakening validation for writes.
    $validJsonResponse = is_array($decoded)
        && (is_object($decodedObject) || ($method === 'GET' && is_array($decodedObject)));
    if ($status < 200 || $status >= 300 || !$validJsonResponse) {
        $message = is_array($decoded) ? (string) ($decoded['message'] ?? '') : '';
        if ($status === 401 || $status === 403) {
            cms_github_api_backoff_failure('authentication_or_permission', $status, cms_github_retry_after_timestamp($responseHeaders));
            throw new RuntimeException('دسترسی GitHub رد شد؛ اعتبار توکن و مجوز مخزن را بررسی کنید. تلاش خودکار برای مدتی متوقف شد تا پنل کند نشود.');
        }
        if ($status === 429 || $status >= 500) {
            cms_github_api_backoff_failure($status === 429 ? 'rate_limited' : 'server_error', $status, cms_github_retry_after_timestamp($responseHeaders));
        }
        if ($status === 404) {
            throw new CmsGitHubNotFoundException('منبع در GitHub پیدا نشد.');
        }
        if ($status >= 200 && $status < 300) {
            cms_github_api_backoff_failure('invalid_response');
        }
        throw new RuntimeException('درخواست GitHub ناموفق بود (HTTP ' . $status . '). ' . substr($message, 0, 160));
    }
    cms_github_api_backoff_clear();
    return $decoded;
}

function cms_github_connection_test_token(string $token, bool $bypassBackoff = false): array
{
    $user = cms_github_http_request('GET', 'https://api.github.com/user', $token, [], 65536, $bypassBackoff);
    $login = $user['login'] ?? null;
    if (!is_string($login) || preg_match('/\\A[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\\z/D', $login) !== 1) {
        throw new RuntimeException('پاسخ حساب GitHub معتبر نیست.');
    }
    return ['login' => $login];
}

function cms_github_connection_save(string $token): array
{
    $token = trim($token);
    if (strlen($token) < 20 || strlen($token) > 4096 || preg_match('/[\\x00-\\x20\\x7f]/', $token)) {
        throw new InvalidArgumentException('توکن GitHub معتبر نیست.');
    }
    // Saving a replacement token is an explicit user action and must recover from a previous cooldown.
    $account = cms_github_connection_test_token($token, true);
    cms_github_config_update(static function (array $config) use ($token, $account): array {
        $config['schema'] = 1;
        $config['token'] = cms_github_encrypt_token($token);
        $config['account'] = $account['login'];
        $config['updated_at'] = gmdate(DATE_ATOM);
        unset($config['api_failure_count'], $config['api_last_failure_at'], $config['api_last_failure_reason'], $config['api_retry_after'], $config['repository_verified_at']);
        return $config;
    });
    return ['connected' => true, 'account' => $account['login']];
}

function cms_github_connection_test(): array
{
    $token = cms_github_token();
    if ($token === '') {
        throw new RuntimeException('ابتدا اتصال GitHub را در صفحه گیت‌هاب برقرار کنید.');
    }
    $account = cms_github_connection_test_token($token, true);
    $settings = cms_github_repository_settings();
    cms_github_repository_settings_save($settings['repository'], $settings['branch'], true, true);
    cms_github_config_update(static function (array $config) use ($account, $token): array {
        $currentToken = cms_github_decrypt_token(is_array($config['token'] ?? null) ? $config['token'] : []);
        if (!hash_equals($token, $currentToken)) {
            throw new RuntimeException('توکن GitHub هنگام بررسی اتصال تغییر کرده است؛ بررسی را دوباره اجرا کنید.');
        }
        $config['account'] = $account['login'];
        $config['last_checked_at'] = gmdate(DATE_ATOM);
        return $config;
    });
    return $account;
}

function cms_github_connection_disconnect(): void
{
    cms_github_config_update(static function (array $config): array {
        $config['schema'] = 1;
        $config['token'] = [];
        $config['account'] = '';
        $config['updated_at'] = gmdate(DATE_ATOM);
        unset($config['last_checked_at']);
        return $config;
    });
}

function cms_github_import_legacy_token(string $token): bool
{
    $token = trim($token);
    if ($token === '' || strlen($token) < 20 || strlen($token) > 4096 || preg_match('/[\\x00-\\x20\\x7f]/', $token)) {
        return false;
    }
    $imported = false;
    cms_github_config_update(static function (array $config) use ($token, &$imported): array {
        if (cms_github_decrypt_token(is_array($config['token'] ?? null) ? $config['token'] : []) !== '') {
            return $config;
        }
        $config['schema'] = 1;
        $config['token'] = cms_github_encrypt_token($token);
        $config['account'] = '';
        $config['updated_at'] = gmdate(DATE_ATOM);
        $imported = true;
        return $config;
    });
    return $imported;
}

function cms_github_repository_settings(): array
{
    $config = cms_github_config_read();
    $repository = trim((string) ($config['repository'] ?? ''));
    $branch = trim((string) ($config['branch'] ?? ''));
    if ($repository === '') $repository = 'akampackwp-ops/site';
    if ($branch === '') $branch = 'main';
    return ['repository' => $repository, 'branch' => $branch];
}

function cms_github_repository_settings_save(string $repository, string $branch, bool $verify = true, bool $bypassBackoff = false): array
{
    $repository = trim($repository);
    $branch = trim($branch);
    if (preg_match('/\\A[A-Za-z0-9_.-]{1,100}\\/[A-Za-z0-9_.-]{1,100}\\z/D', $repository) !== 1
        || array_intersect(explode('/', $repository), ['.', '..'])
        || $branch === '' || strlen($branch) > 120
        || preg_match('/[\\x00-\\x20~^:?*\\\\]/', $branch) === 1
        || str_starts_with($branch, '/') || str_ends_with($branch, '/')
        || str_contains($branch, '..') || str_contains($branch, '@{') || str_contains($branch, '//')) {
        throw new InvalidArgumentException('نام مخزن یا شاخه GitHub معتبر نیست.');
    }
    $token = cms_github_token();
    if ($token === '') {
        throw new RuntimeException('ابتدا اتصال GitHub را برقرار کنید.');
    }
    if ($verify) {
        $parts = explode('/', $repository, 2);
        $repoData = cms_github_http_request('GET', 'https://api.github.com/repos/' . rawurlencode($parts[0]) . '/' . rawurlencode($parts[1]), $token, [], 262144, $bypassBackoff);
        if (!is_array($repoData) || ($repoData['full_name'] ?? '') !== $repository) {
            throw new RuntimeException('مخزن انتخاب‌شده در GitHub قابل تأیید نیست.');
        }
        if (($repoData['private'] ?? false) !== true) {
            throw new RuntimeException('برای حفاظت از آمار، سفارش‌ها و محتوای منتشرنشده، مخزن مقصد باید Private باشد.');
        }
        if (isset($repoData['permissions']['push']) && $repoData['permissions']['push'] !== true) {
            throw new RuntimeException('اتصال GitHub برای نوشتن سفارش‌ها در این مخزن مجوز ندارد.');
        }
        if (($repoData['archived'] ?? false) === true) {
            throw new RuntimeException('مخزن آرشیوشده قابل استفاده برای سفارش‌ها نیست.');
        }
        $branchData = cms_github_http_request(
            'GET',
            'https://api.github.com/repos/' . rawurlencode($parts[0]) . '/' . rawurlencode($parts[1]) . '/branches/' . rawurlencode($branch),
            $token,
            [],
            131072,
            $bypassBackoff
        );
        if (!is_array($branchData) || ($branchData['name'] ?? '') !== $branch) {
            throw new RuntimeException('شاخه انتخاب‌شده در مخزن GitHub پیدا نشد.');
        }
        $siteFolderName = basename(dirname(__DIR__));
        if (preg_match('/\\A[A-Za-z0-9_.-]+\\z/D', $siteFolderName) !== 1
            || in_array($siteFolderName, ['.', '..'], true)) {
            throw new RuntimeException('نام پوشه ریشه سایت برای بررسی مخزن معتبر نیست.');
        }
        $siteRootFile = cms_github_http_request(
            'GET',
            'https://api.github.com/repos/' . rawurlencode($parts[0]) . '/' . rawurlencode($parts[1])
                . '/contents/' . rawurlencode($siteFolderName) . '/app/github.php?ref=' . rawurlencode($branch),
            $token,
            [],
            262144,
            $bypassBackoff
        );
        if (!is_array($siteRootFile)
            || ($siteRootFile['type'] ?? '') !== 'file'
            || ($siteRootFile['path'] ?? '') !== $siteFolderName . '/app/github.php') {
            throw new RuntimeException('پوشه ریشه سایت و فایل app/github.php با مسیر محلی در مخزن انتخاب‌شده تطابق ندارند.');
        }
    }
    cms_github_config_update(static function (array $config) use ($repository, $branch, $verify, $token): array {
        $currentToken = cms_github_decrypt_token(is_array($config['token'] ?? null) ? $config['token'] : []);
        if (!hash_equals($token, $currentToken)) {
            throw new RuntimeException('توکن GitHub هنگام بررسی مخزن تغییر کرده است؛ بررسی را دوباره اجرا کنید.');
        }
        $config['repository'] = $repository;
        $config['branch'] = $branch;
        $config['repository_updated_at'] = gmdate(DATE_ATOM);
        if ($verify) {
            $config['repository_verified_at'] = gmdate(DATE_ATOM);
        } else {
            unset($config['repository_verified_at']);
        }
        return $config;
    });
    return ['repository' => $repository, 'branch' => $branch];
}

function cms_github_git_blob_read(string $sha, string $sourcePath): array
{
    if (preg_match('/\\A[a-f0-9]{40}\\z/iD', $sha) !== 1) {
        throw new InvalidArgumentException('شناسه blob در GitHub معتبر نیست.');
    }
    if (!defined('CMS_SITE_ID') || !is_string(CMS_SITE_ID)
        || preg_match('/\\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\\z/D', CMS_SITE_ID) !== 1
        || preg_match('#\\Asites/' . preg_quote(CMS_SITE_ID, '#') . '/order-chatgpt/[a-z][a-z0-9_]{1,47}/(?:orders|status|deliveries|shared)/[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}\\.json\\z#D', $sourcePath) !== 1) {
        throw new InvalidArgumentException('خواندن blob فقط برای فایل متعلق به سایت جاری مجاز است.');
    }
    $settings = cms_github_repository_settings();
    $config = cms_github_config_read();
    if ($settings['repository'] === '' || $settings['branch'] === ''
        || ($config['repository'] ?? '') !== $settings['repository']
        || ($config['branch'] ?? '') !== $settings['branch']
        || empty($config['repository_verified_at'])) {
        throw new RuntimeException('مخزن و شاخه GitHub این سایت تأیید نشده‌اند.');
    }
    $token = cms_github_token();
    if ($token === '') {
        throw new RuntimeException('اتصال GitHub این سایت در دسترس نیست.');
    }
    $parts = explode('/', $settings['repository'], 2);
    if (count($parts) !== 2) throw new InvalidArgumentException('نام مخزن GitHub معتبر نیست.');
    $url = 'https://api.github.com/repos/' . rawurlencode($parts[0]) . '/' . rawurlencode($parts[1])
        . '/git/blobs/' . rawurlencode($sha);
    return cms_github_http_request('GET', $url, $token, [], 20 * 1024 * 1024);
}

function cms_github_workspace_request(string $method, string $path, array $payload = []): array
{
    $settings = cms_github_repository_settings();
    if ($settings['repository'] === '') {
        throw new RuntimeException('تنظیم مخزن و شاخه GitHub این سایت کامل نیست.');
    }
    return cms_github_api_request($settings['repository'], $settings['branch'], $method, $path, $payload);
}

function cms_github_api_request(string $repository, string $branch, string $method, string $path, array $payload = []): array
{
    $repository = trim($repository);
    $branch = trim($branch);
    $method = strtoupper($method);
    if (preg_match('/\\A[A-Za-z0-9_.-]{1,100}\\/[A-Za-z0-9_.-]{1,100}\\z/D', $repository) !== 1
        || array_intersect(explode('/', $repository), ['.', '..'])) {
        throw new InvalidArgumentException('نام مخزن GitHub معتبر نیست.');
    }
    if ($branch === '' || strlen($branch) > 120
        || preg_match('/[\\x00-\\x20~^:?*\\\\]/', $branch) === 1
        || str_starts_with($branch, '/') || str_ends_with($branch, '/')
        || str_contains($branch, '..') || str_contains($branch, '@{') || str_contains($branch, '//')) {
        throw new InvalidArgumentException('مخزن یا شاخه GitHub معتبر نیست.');
    }
    $siteFolderName = basename(dirname(__DIR__));
    $siteFolderValid = preg_match('/\\A[A-Za-z0-9_.-]+\\z/D', $siteFolderName) === 1
        && !in_array($siteFolderName, ['.', '..'], true);
    $allowedOrderPath = preg_match(
        '#\\Asites/[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}/(?:order-chatgpt/[a-z][a-z0-9_]{1,47}/(?:orders|status|deliveries|shared)(?:/[a-zA-Z0-9][a-zA-Z0-9_.-]*)*|seo/reports/current\\.json|translation-notices(?:/(?:[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?/[0-9A-HJKMNP-TV-Z]{26}(?:-[a-f0-9]{64})?\\.txt|multilingual-(?:join-)?[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?(?:-[0-9]{1,8})?\\.txt|shared-translations/multilingual-[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\.json))?)\\z#uD',
        $path
    ) === 1;
    $publishedPathPattern = $siteFolderValid
        ? '#\\A' . preg_quote($siteFolderName, '#')
            . '/published/[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?/(?:_redirects\\.html|(?:(?:page|article)/)?[\\p{L}\\p{M}\\p{N}\\x{200C}-]{1,190}(?:/index\\.html|\\.html))\\z#uD'
        : '';
    $allowedPublishedPath = $publishedPathPattern !== '' && preg_match($publishedPathPattern, $path) === 1;
    $translationNoticeIndexPath = preg_match(
        '#\\Asites/[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}/translation-notices\\z#D',
        $path
    ) === 1;
    if (!in_array($method, ['GET', 'PUT', 'DELETE'], true)
        || (!$allowedOrderPath && !$allowedPublishedPath)
        || ($translationNoticeIndexPath && $method !== 'GET')) {
        throw new InvalidArgumentException('مسیر یا روش درخواست GitHub مجاز نیست.');
    }
    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            throw new InvalidArgumentException('بخش مسیر GitHub معتبر نیست.');
        }
    }
    if (str_starts_with($path, 'sites/')) {
        if (!defined('CMS_SITE_ID') || !is_string(CMS_SITE_ID)
            || preg_match('/\\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\\z/D', CMS_SITE_ID) !== 1) {
            throw new RuntimeException('هویت سایت برای دسترسی به فضای سفارش‌های GitHub معتبر نیست.');
        }
        $ownedRemoteRoot = 'sites/' . CMS_SITE_ID . '/order-chatgpt/';
        $ownedTranslationNoticeRoot = 'sites/' . CMS_SITE_ID . '/translation-notices/';
        $ownedSeoReportPath = 'sites/' . CMS_SITE_ID . '/seo/reports/current.json';
        if (!str_starts_with($path, $ownedRemoteRoot)
            && !str_starts_with($path, $ownedTranslationNoticeRoot)
            && $path !== $ownedSeoReportPath) {
            throw new InvalidArgumentException('دسترسی به فضای سفارش‌های سایت دیگر مجاز نیست.');
        }
    }
    if (PHP_SAPI === 'cli' && defined('CMS_GITHUB_TEST_TRANSPORT') && CMS_GITHUB_TEST_TRANSPORT === true) {
        $transport = $GLOBALS['cms_github_test_transport'] ?? null;
        if (!is_callable($transport)) {
            throw new RuntimeException('GitHub test transport is not configured.');
        }
        return $transport($method, $path, $payload);
    }
    $token = cms_github_token();
    if ($token === '') {
        throw new RuntimeException('ابتدا اتصال GitHub را در تنظیمات اتصال همین سایت ذخیره کنید.');
    }
    $githubConfig = cms_github_config_read();
    if (($githubConfig['repository'] ?? '') !== $repository || ($githubConfig['branch'] ?? 'main') !== $branch || empty($githubConfig['repository_verified_at'])) {
        $parts = explode('/', $repository, 2);
        $repoData = cms_github_http_request('GET', 'https://api.github.com/repos/' . rawurlencode($parts[0]) . '/' . rawurlencode($parts[1]), $token, [], 262144);
        if (!is_array($repoData) || ($repoData['full_name'] ?? '') !== $repository || ($repoData['private'] ?? false) !== true) {
            throw new RuntimeException('مخزن سفارش‌ها باید Private باشد و دسترسی GitHub آن قابل تأیید باشد.');
        }
        if (isset($repoData['permissions']['push']) && $repoData['permissions']['push'] !== true) {
            throw new RuntimeException('توکن GitHub برای نوشتن سفارش‌ها در این مخزن مجوز ندارد.');
        }
        $branchData = cms_github_http_request(
            'GET',
            'https://api.github.com/repos/' . rawurlencode($parts[0]) . '/' . rawurlencode($parts[1]) . '/branches/' . rawurlencode($branch),
            $token,
            [],
            131072
        );
        if (!is_array($branchData) || ($branchData['name'] ?? '') !== $branch) {
            throw new RuntimeException('شاخه تنظیم‌شده سفارش‌ها در GitHub پیدا نشد.');
        }
        cms_github_config_update(static function (array $current) use ($repository, $branch, $token): array {
            $currentToken = cms_github_decrypt_token(is_array($current['token'] ?? null) ? $current['token'] : []);
            if (!hash_equals($token, $currentToken)
                || ($current['repository'] ?? '') !== $repository
                || ($current['branch'] ?? 'main') !== $branch) {
                throw new RuntimeException('تنظیمات اتصال GitHub هنگام تأیید مخزن تغییر کرده است؛ عملیات را دوباره اجرا کنید.');
            }
            $current['repository_verified_at'] = gmdate(DATE_ATOM);
            return $current;
        });
    }
    $url = 'https://api.github.com/repos/' . $repository . '/contents/'
        . implode('/', array_map('rawurlencode', explode('/', $path)));
    if ($method === 'GET') {
        $url .= '?ref=' . rawurlencode($branch);
    } else {
        if (isset($payload['branch']) && (!is_string($payload['branch']) || $payload['branch'] !== $branch)) {
            throw new InvalidArgumentException('شاخه داخل داده درخواست GitHub با شاخه مجاز یکسان نیست.');
        }
        $payload['branch'] = $branch;
    }
    try {
        return cms_github_http_request($method, $url, $token, $payload);
    } catch (RuntimeException $exception) {
        if ($method === 'GET' && $exception instanceof CmsGitHubNotFoundException) {
            return [];
        }
        throw $exception;
    }
}
