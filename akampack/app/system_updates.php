<?php
declare(strict_types=1);

const CMS_UPDATE_PACKAGE_SCHEMA = 1;
const CMS_UPDATE_PACKAGE_MAX_FILES = 5000;
const CMS_UPDATE_PACKAGE_MAX_FILE_BYTES = 10485760;
const CMS_UPDATE_PACKAGE_MAX_TOTAL_BYTES = 157286400;

/** Enforce the same expanded and compressed size limits for locally-created and imported packages. */
function cms_update_package_sizes_validate(array $fileSizes, ?int $compressedBytes = null): int
{
    $total = 0;
    foreach ($fileSizes as $size) {
        if (!is_int($size) || $size < 0 || $size > CMS_UPDATE_PACKAGE_MAX_FILE_BYTES) {
            throw new InvalidArgumentException('حجم یکی از فایل‌های بسته نسخه مجاز نیست.');
        }
        $total += $size;
        if ($total > CMS_UPDATE_PACKAGE_MAX_TOTAL_BYTES) {
            throw new InvalidArgumentException('حجم بازشده بسته بیش از حد مجاز است.');
        }
    }
    if ($compressedBytes !== null && ($compressedBytes < 0 || $compressedBytes > 52428800)) {
        throw new InvalidArgumentException('حجم ZIP نسخه از سقف ۵۰ مگابایت بیشتر است.');
    }
    return $total;
}

/** Resolve the private update workspace without ever placing releases under the public root. */
function cms_update_workspace(?string $privateRoot = null): array
{
    $privateInput = $privateRoot ?? (defined('CMS_PRIVATE_PATH') ? (string) CMS_PRIVATE_PATH : '');
    if ($privateInput === '' || is_link($privateInput)) {
        throw new RuntimeException('فضای خصوصی برای بروزرسانی سامانه معتبر نیست.');
    }
    $private = realpath($privateInput);
    if ($private === false || !is_dir($private) || !is_readable($private) || !is_writable($private)) {
        throw new RuntimeException('فضای خصوصی سامانه قابل‌دسترسی نیست.');
    }
    $updates = $private . DIRECTORY_SEPARATOR . 'updates';
    if (is_link($updates)) throw new RuntimeException('مسیر بروزرسانی نمی‌تواند symlink باشد.');
    if (!is_dir($updates) && !@mkdir($updates, 0700)) {
        throw new RuntimeException('فضای خصوصی بروزرسانی ساخته نشد.');
    }
    $resolved = realpath($updates);
    if ($resolved === false || dirname($resolved) !== $private || !is_writable($resolved)) {
        throw new RuntimeException('مسیر خصوصی بروزرسانی معتبر نیست.');
    }
    if (PHP_OS_FAMILY !== 'Windows') @chmod($resolved, 0700);
    $releases = $resolved . DIRECTORY_SEPARATOR . 'releases';
    $rollback = $resolved . DIRECTORY_SEPARATOR . 'rollback';
    foreach ([$releases, $rollback] as $directory) {
        if (is_link($directory)) throw new RuntimeException('پوشه بسته‌های بروزرسانی نمی‌تواند symlink باشد.');
        if (!is_dir($directory) && !@mkdir($directory, 0700)) {
            throw new RuntimeException('پوشه خصوصی بسته‌های بروزرسانی ساخته نشد.');
        }
        $real = realpath($directory);
        if ($real === false || dirname($real) !== $resolved || !is_writable($real)) {
            throw new RuntimeException('پوشه خصوصی بسته‌های بروزرسانی معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows') @chmod($real, 0700);
    }
    return [
        'private' => $private,
        'root' => $resolved,
        'releases' => realpath($releases),
        'rollback' => realpath($rollback),
        'state' => $resolved . DIRECTORY_SEPARATOR . 'current.json',
        'baseline' => $resolved . DIRECTORY_SEPARATOR . 'last-release.json',
        'recovery' => $resolved . DIRECTORY_SEPARATOR . '.import-recovery.json',
    ];
}

/** Only runtime code and package metadata are transferable. Site data is never in this allowlist. */
function cms_update_path_is_managed(string $relative): bool
{
    if ($relative === '' || strlen($relative) > 1024 || str_contains($relative, "\0")
        || str_contains($relative, '\\') || str_starts_with($relative, '/')
        || preg_match('/\A[A-Za-z]:/', $relative) === 1) return false;
    $parts = explode('/', $relative);
    if (preg_match('//u', $relative) !== 1) return false;
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..' || str_starts_with($part, '.git')
            || preg_match('/[<>:"|?*\\x00-\\x1F]/u', $part) === 1
            || preg_match('/[. ]\\z/u', $part) === 1
            || preg_match('/\\A(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\\.|\\z)/iu', $part) === 1) return false;
    }
    $rootFiles = ['.htaccess', 'index.php', 'media.php', 'robots.php', 'search.php', 'sitemap.php', 'static.php', 'config.example.php'];
    $root = $parts[0];
    $allowedRoots = ['admin', 'api', 'app', 'assets', 'bin', 'cloudflare', 'database', 'install', 'modules', 'seo', 'themes'];
    if (count($parts) === 1) {
        if (!in_array($relative, $rootFiles, true)) return false;
    } elseif (!in_array($root, $allowedRoots, true)) {
        return false;
    }
    if ($root === 'modules' && isset($parts[1]) && str_starts_with($parts[1], 'test_fixture_')) return false;
    $blockedSegments = ['tests', 'test', 'storage', 'data', 'private', 'media', 'uploads', 'cache', 'logs', 'backups', 'published', 'generated', 'archive', 'archives', 'queue', 'queues', 'output', 'exports', 'sessions', 'knowledge'];
    foreach (array_slice($parts, 1, -1) as $segment) {
        if (in_array(strtolower($segment), $blockedSegments, true)) return false;
    }
    $base = end($parts);
    $extension = strtolower(pathinfo($base, PATHINFO_EXTENSION));
    if ($base === '.htaccess') return true;
    if ($base === '.user.ini') return false;
    if (in_array($base, ['module.json', 'theme.json'], true) || str_ends_with($base, '.schema.json')) return true;
    if ($extension === 'txt' && in_array('prompts', $parts, true)) return true;
    return in_array($extension, ['php', 'css', 'js', 'mjs', 'cjs', 'html', 'htm', 'sql'], true);
}

/** Reject case-insensitive and file/directory path collisions on Windows and other portable targets. */
function cms_update_package_paths_validate(array $filePaths, array $deletedPaths = []): void
{
    $seen = [];
    foreach (array_merge($filePaths, $deletedPaths) as $relative) {
        if (!is_string($relative) || !cms_update_path_is_managed($relative)) {
            throw new InvalidArgumentException('مسیر فایل‌های بسته برای سیستم‌عامل مقصد معتبر نیست.');
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($relative, 'UTF-8') : strtolower($relative);
        if (isset($seen[$key])) {
            throw new InvalidArgumentException('بسته شامل دو مسیر متعارض است: ' . $relative);
        }
        $seen[$key] = $relative;
    }
    foreach (array_keys($seen) as $key) {
        $segments = explode('/', $key);
        array_pop($segments);
        $prefix = '';
        foreach ($segments as $segment) {
            $prefix = $prefix === '' ? $segment : $prefix . '/' . $segment;
            if (isset($seen[$prefix])) {
                throw new InvalidArgumentException('بسته شامل تعارض فایل و پوشه است: ' . $seen[$prefix]);
            }
        }
    }
}

/** Return a sorted inventory of approved code files and their SHA-256 digests. */
function cms_update_inventory(?string $applicationRoot = null): array
{
    $input = $applicationRoot ?? dirname(__DIR__);
    if (is_link($input)) throw new RuntimeException('ریشه سامانه نمی‌تواند symlink باشد.');
    $root = realpath($input);
    if ($root === false || !is_dir($root)) throw new RuntimeException('ریشه کد سامانه پیدا نشد.');
    $files = [];
    $rootFiles = ['.htaccess', 'index.php', 'media.php', 'robots.php', 'search.php', 'sitemap.php', 'static.php', 'config.example.php'];
    foreach ($rootFiles as $name) {
        $path = $root . DIRECTORY_SEPARATOR . $name;
        if (is_link($path)) throw new RuntimeException('فایل ریشه دارای symlink است: ' . $name);
        if (is_file($path) && cms_update_path_is_managed($name)) {
            $files[$name] = ['sha256' => hash_file('sha256', $path), 'size' => (int) filesize($path)];
        }
    }
    $roots = ['admin', 'api', 'app', 'assets', 'bin', 'cloudflare', 'database', 'install', 'modules', 'seo', 'themes'];
    foreach ($roots as $directoryName) {
        $directory = $root . DIRECTORY_SEPARATOR . $directoryName;
        if (!file_exists($directory)) continue;
        if (is_link($directory) || !is_dir($directory)) throw new RuntimeException('مسیر کد سامانه معتبر نیست: ' . $directoryName);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                static function (SplFileInfo $item) use ($root): bool {
                    $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($item->getPathname(), strlen($root) + 1));
                    if ($item->isLink()) throw new RuntimeException('وجود symlink در کد سامانه؛ ساخت بسته متوقف شد: ' . $path);
                    if ($item->isDir()) {
                        $parts = explode('/', $path);
                        $blocked = ['tests', 'test', 'storage', 'data', 'private', 'media', 'uploads', 'cache', 'logs', 'backups', 'published', 'generated', 'archive', 'archives', 'queue', 'queues', 'output', 'exports', 'sessions'];
                        foreach (array_slice($parts, 1) as $segment) if (in_array(strtolower($segment), $blocked, true)) return false;
                        return true;
                    }
                    return cms_update_path_is_managed($path);
                }
            )
        );
        foreach ($iterator as $item) {
            if (!$item->isFile()) continue;
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($item->getPathname(), strlen($root) + 1));
            if (!cms_update_path_is_managed($relative)) continue;
            $size = $item->getSize();
            if ($size < 0 || $size > CMS_UPDATE_PACKAGE_MAX_FILE_BYTES) {
                throw new RuntimeException('حجم یکی از فایل‌های کد برای بسته نسخه مجاز نیست: ' . $relative);
            }
            $files[$relative] = ['sha256' => hash_file('sha256', $item->getPathname()), 'size' => $size];
        }
    }
    ksort($files, SORT_STRING);
    cms_update_package_paths_validate(array_keys($files));
    cms_update_package_sizes_validate(array_map(static fn (array $file): int => (int) $file['size'], $files));
    if ($files === [] || count($files) > CMS_UPDATE_PACKAGE_MAX_FILES) {
        throw new RuntimeException('تعداد فایل‌های کد برای ساخت بسته نسخه معتبر نیست.');
    }
    return $files;
}

function cms_update_json_read(string $path): array
{
    if (is_link($path) || !is_file($path) || !is_readable($path)) return [];
    $raw = file_get_contents($path);
    if (!is_string($raw) || strlen($raw) > 4_194_304) return [];
    try { $value = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
    catch (Throwable) { return []; }
    return is_array($value) && !array_is_list($value) ? $value : [];
}

function cms_update_json_write(string $path, array $value): void
{
    $directory = dirname($path);
    if (is_link($directory) || !is_dir($directory) || !is_writable($directory) || is_link($path)) {
        throw new RuntimeException('مسیر ثبت نسخه سامانه امن یا قابل‌نوشتن نیست.');
    }
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $temporary = $path . '.tmp.' . bin2hex(random_bytes(8));
    $handle = @fopen($temporary, 'x+b');
    if (!is_resource($handle)) throw new RuntimeException('فایل موقت ثبت نسخه ساخته نشد.');
    try {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) throw new RuntimeException('مجوز فایل نسخه تنظیم نشد.');
        $written = fwrite($handle, $json);
        if ($written !== strlen($json) || !fflush($handle)) throw new RuntimeException('ثبت نسخه سامانه کامل نشد.');
    } catch (Throwable $exception) {
        fclose($handle);
        @unlink($temporary);
        throw $exception;
    }
    fclose($handle);
    $previous = null;
    if (is_file($path)) {
        $previous = $path . '.previous.' . bin2hex(random_bytes(4));
        if (!@rename($path, $previous)) { @unlink($temporary); throw new RuntimeException('نسخه قبلی اطلاعات نسخه قابل نگهداری نبود.'); }
    }
    if (!@rename($temporary, $path)) {
        if ($previous !== null) @rename($previous, $path);
        @unlink($temporary);
        throw new RuntimeException('ثبت اتمیک نسخه سامانه ناموفق بود.');
    }
    if ($previous !== null) @unlink($previous);
    if (PHP_OS_FAMILY !== 'Windows') @chmod($path, 0600);
}

/** Snapshot updater metadata before a transaction so failed code or state writes cannot advance the release baseline. */
function cms_update_metadata_snapshot(array $paths): array
{
    $snapshots = [];
    foreach ($paths as $path) {
        if (is_link($path)) throw new RuntimeException('فایل وضعیت بروزرسانی نمی‌تواند symlink باشد.');
        if (file_exists($path) && !is_file($path)) throw new RuntimeException('مسیر وضعیت بروزرسانی باید فایل عادی باشد.');
        if (!is_file($path)) {
            $snapshots[$path] = null;
            continue;
        }
        if (!is_readable($path) || filesize($path) > 4_194_304) {
            throw new RuntimeException('خواندن نسخه قبلی وضعیت بروزرسانی ممکن نیست.');
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) throw new RuntimeException('خواندن اطلاعات قبلی بروزرسانی ناموفق بود.');
        $snapshots[$path] = $contents;
    }
    return $snapshots;
}

/** Restore the exact previous updater metadata after a failed transaction. */
function cms_update_metadata_restore(array $snapshots): void
{
    foreach ($snapshots as $path => $contents) {
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('مسیر بازگردانی وضعیت بروزرسانی امن نیست.');
        }
        if ($contents === null) {
            if (is_file($path) && !@unlink($path)) throw new RuntimeException('پاک‌سازی وضعیت ناقص بروزرسانی ناموفق بود.');
            continue;
        }
        $temporary = $path . '.restore.' . bin2hex(random_bytes(8));
        if (file_put_contents($temporary, $contents, LOCK_EX) !== strlen($contents)) {
            @unlink($temporary);
            throw new RuntimeException('ساخت فایل بازگردانی وضعیت بروزرسانی ناموفق بود.');
        }
        if (PHP_OS_FAMILY !== 'Windows') @chmod($temporary, 0600);
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('بازگردانی اتمیک وضعیت بروزرسانی ناموفق بود.');
        }
        if (PHP_OS_FAMILY !== 'Windows') @chmod($path, 0600);
    }
}

/** Resolve a backup file while rejecting symlinks in every parent segment. */
function cms_update_recovery_backup_file(string $backupRoot, string $relative): string
{
    if (!cms_update_path_is_managed($relative)) {
        throw new RuntimeException('مسیر فایل پشتیبان برای بازیابی معتبر نیست.');
    }
    $base = realpath($backupRoot);
    if ($base === false || is_link($backupRoot)) {
        throw new RuntimeException('ریشه نسخه پشتیبان برای بازیابی معتبر نیست.');
    }
    $parts = explode('/', $relative);
    $current = $base;
    foreach ($parts as $index => $part) {
        $current .= DIRECTORY_SEPARATOR . $part;
        if (is_link($current)) {
            throw new RuntimeException('مسیر نسخه پشتیبان شامل symlink است.');
        }
        if ($index < count($parts) - 1) {
            $resolved = realpath($current);
            if ($resolved === false || !is_dir($resolved)
                || !str_starts_with($resolved, $base . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('مسیر پوشه پشتیبان از محدوده مجاز خارج شده است.');
            }
        }
    }
    $resolvedFile = realpath($current);
    if ($resolvedFile === false || !is_file($resolvedFile)
        || !str_starts_with($resolvedFile, $base . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('فایل پشتیبان خارج از محدوده مجاز قرار دارد.');
    }
    return $resolvedFile;
}

/** Recover an interrupted import before another update is allowed to run. */
function cms_update_recover_interrupted_import(string $root, array $workspace): bool
{
    $journal = (string) ($workspace['recovery'] ?? '');
    if ($journal === '' || is_link($journal)) {
        throw new RuntimeException('پرونده بازیابی بروزرسانی معتبر نیست.');
    }
    if (!file_exists($journal)) return false;
    if (!is_file($journal) || !is_readable($journal) || filesize($journal) > 4_194_304) {
        throw new RuntimeException('پرونده بازیابی بروزرسانی قابل‌خواندن نیست.');
    }
    $raw = file_get_contents($journal);
    if (!is_string($raw)) throw new RuntimeException('خواندن پرونده بازیابی بروزرسانی ناموفق بود.');
    try {
        $record = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        throw new RuntimeException('پرونده بازیابی بروزرسانی خراب است؛ عملیات جدید متوقف شد.', 0, $exception);
    }
    $base = realpath($root);
    $backupName = is_array($record) ? ($record['backup_directory'] ?? null) : null;
    $inventory = is_array($record) ? ($record['old_inventory'] ?? null) : null;
    $snapshots = is_array($record) ? ($record['metadata_snapshots'] ?? null) : null;
    if (!is_array($record) || ($record['schema'] ?? null) !== 1
        || !is_string($record['application_root'] ?? null) || $base === false
        || !hash_equals($base, $record['application_root'])
        || !is_string($backupName)
        || preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[a-f0-9]{6}\\z/D', $backupName) !== 1
        || !is_array($inventory) || array_is_list($inventory)
        || !is_array($snapshots)
        || array_diff(array_keys($snapshots), [$workspace['baseline'], $workspace['state']]) !== []
        || !array_key_exists($workspace['baseline'], $snapshots)
        || !array_key_exists($workspace['state'], $snapshots)) {
        throw new RuntimeException('ساختار پرونده بازیابی بروزرسانی معتبر نیست؛ عملیات جدید متوقف شد.');
    }
    foreach ($snapshots as $snapshot) {
        if ($snapshot !== null && !is_string($snapshot)) {
            throw new RuntimeException('اطلاعات وضعیت قبلی در پرونده بازیابی معتبر نیست.');
        }
    }
    cms_update_package_paths_validate(array_keys($inventory));
    foreach ($inventory as $relative => $metadata) {
        if (!is_array($metadata) || !is_string($metadata['sha256'] ?? null)
            || preg_match('/\\A[a-f0-9]{64}\\z/D', $metadata['sha256']) !== 1
            || !is_int($metadata['size'] ?? null) || $metadata['size'] < 0
            || $metadata['size'] > CMS_UPDATE_PACKAGE_MAX_FILE_BYTES) {
            throw new RuntimeException('فهرست فایل‌های نسخه قبلی در پرونده بازیابی معتبر نیست.');
        }
    }
    $backup = $workspace['rollback'] . DIRECTORY_SEPARATOR . $backupName;
    $resolvedBackup = realpath($backup);
    if (is_link($backup) || $resolvedBackup === false || dirname($resolvedBackup) !== $workspace['rollback']) {
        throw new RuntimeException('نسخه پشتیبان لازم برای بازیابی پیدا نشد.');
    }
    foreach ($inventory as $relative => $metadata) {
        $source = cms_update_recovery_backup_file($resolvedBackup, (string) $relative);
        if (filesize($source) !== $metadata['size']
            || !hash_equals($metadata['sha256'], (string) hash_file('sha256', $source))) {
            throw new RuntimeException('سلامت فایل پشتیبان هنگام بازیابی تأیید نشد: ' . $relative);
        }
    }
    $current = cms_update_inventory($base);
    foreach ($current as $relative => $_metadata) cms_update_remove_managed_file($base, (string) $relative);
    foreach ($inventory as $relative => $_metadata) {
        $source = cms_update_recovery_backup_file($resolvedBackup, (string) $relative);
        $target = cms_update_safe_target($base, (string) $relative, true);
        cms_update_copy_atomic($source, $target);
    }
    cms_update_metadata_restore($snapshots);
    clearstatcache(true);
    if (function_exists('opcache_reset')) @opcache_reset();
    if (!@unlink($journal)) {
        throw new RuntimeException('کد بازیابی شد، اما پاک‌سازی پرونده بازیابی ناموفق بود؛ عملیات جدید متوقف شد.');
    }
    return true;
}

/** Current version is installation-local and stored only outside the public web root. */
function cms_update_current_version(?string $privateRoot = null): array
{
    try {
        $workspace = cms_update_workspace($privateRoot);
        $state = cms_update_json_read($workspace['state']);
        if (is_string($state['version_id'] ?? null) && preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/D', $state['version_id']) === 1
            && is_string($state['version_name'] ?? null) && trim($state['version_name']) !== '') {
            return [
                'version' => $state['version_id'],
                'name' => $state['version_name'],
                'created_at' => (string) ($state['created_at'] ?? ''),
            ];
        }
    } catch (Throwable) {
        // An installation without update metadata keeps the built-in core version.
    }
    return ['version' => defined('CMS_VERSION') ? CMS_VERSION : '1.0.0', 'name' => 'نسخه پایه Kaveh', 'created_at' => ''];
}

/** Resolve the destination version strictly for imports; malformed existing state must never fall back. */
function cms_update_installed_version_for_import(array $workspace): string
{
    $path = (string) ($workspace['state'] ?? '');
    if ($path === '' || is_link($path)) {
        throw new RuntimeException('وضعیت نسخه نصب‌شده معتبر نیست؛ بروزرسانی متوقف شد.');
    }
    if (!file_exists($path)) return defined('CMS_VERSION') ? CMS_VERSION : '1.0.0';
    if (!is_file($path) || !is_readable($path) || filesize($path) > 4_194_304) {
        throw new RuntimeException('فایل وضعیت نسخه نصب‌شده قابل‌خواندن نیست؛ بروزرسانی متوقف شد.');
    }
    $raw = file_get_contents($path);
    if (!is_string($raw)) throw new RuntimeException('خواندن نسخه نصب‌شده ناموفق بود.');
    try {
        $state = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        throw new RuntimeException('اطلاعات نسخه نصب‌شده خراب است؛ ابتدا وضعیت سامانه را بازیابی کنید.', 0, $exception);
    }
    if (!is_array($state) || array_is_list($state)
        || !is_string($state['version_id'] ?? null)
        || preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\z/D', $state['version_id']) !== 1
        || !is_string($state['version_name'] ?? null) || trim($state['version_name']) === '') {
        throw new RuntimeException('ساختار نسخه نصب‌شده معتبر نیست؛ بروزرسانی متوقف شد.');
    }
    return $state['version_id'];
}

function cms_update_lock(string $directory)
{
    $path = $directory . DIRECTORY_SEPARATOR . '.update.lock';
    if (is_link($path)) throw new RuntimeException('قفل بروزرسانی معتبر نیست.');
    $handle = @fopen($path, 'c+b');
    if (!is_resource($handle) || !flock($handle, LOCK_EX | LOCK_NB)) {
        if (is_resource($handle)) fclose($handle);
        throw new RuntimeException('یک عملیات بروزرسانی دیگر در حال اجراست.');
    }
    return $handle;
}

function cms_update_release_create(string $versionName, ?string $applicationRoot = null, ?string $privateRoot = null): array
{
    $versionName = trim($versionName);
    if ($versionName === '' || strlen($versionName) > 160 || preg_match('/[\x00-\x1F\x7F]/', $versionName) === 1) {
        throw new InvalidArgumentException('نام نسخه باید بین ۱ تا ۱۶۰ نویسه معتبر باشد.');
    }
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('افزونه ZIP در PHP فعال نیست.');
    $workspace = cms_update_workspace($privateRoot);
    $lock = cms_update_lock($workspace['root']);
    $temporary = $workspace['releases'] . DIRECTORY_SEPARATOR . '.building-' . bin2hex(random_bytes(12)) . '.zip';
    $zipOpen = false;
    $finalPath = null;
    $metadataSnapshots = [];
    try {
        $metadataSnapshots = cms_update_metadata_snapshot([$workspace['baseline'], $workspace['state']]);
        $files = cms_update_inventory($applicationRoot);
        $baseline = cms_update_json_read($workspace['baseline']);
        $previousFiles = is_array($baseline['files'] ?? null) ? array_keys($baseline['files']) : [];
        $deleted = array_values(array_diff($previousFiles, array_keys($files)));
        sort($deleted, SORT_STRING);
        $versionId = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $baseVersion = (string) (cms_update_current_version($privateRoot)['version'] ?? '1.0.0');
        $manifest = [
            'schema' => CMS_UPDATE_PACKAGE_SCHEMA,
            'product' => 'kaveh-cms',
            'version_id' => $versionId,
            'version_name' => $versionName,
            'created_at' => gmdate(DATE_ATOM),
            'base_version' => $baseVersion,
            'files' => array_map(static fn (array $file): string => $file['sha256'], $files),
            'deleted_files' => $deleted,
            'migration_policy' => 'included_code_only_no_automatic_database_or_site_data_migration',
        ];
        $zip = new ZipArchive();
        if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::EXCL) !== true) throw new RuntimeException('ساخت فایل ZIP نسخه جدید ممکن نشد.');
        $zipOpen = true;
        $root = realpath($applicationRoot ?? dirname(__DIR__));
        if ($root === false) throw new RuntimeException('ریشه کد سامانه معتبر نیست.');
        foreach ($files as $relative => $metadata) {
            $source = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if (is_link($source) || !is_file($source) || !hash_equals($metadata['sha256'], (string) hash_file('sha256', $source))) {
                throw new RuntimeException('فایل کد هنگام ساخت بسته تغییر کرده یا معتبر نیست: ' . $relative);
            }
            if (!$zip->addFile($source, 'files/' . $relative)) throw new RuntimeException('افزودن فایل به بسته نسخه ناموفق بود: ' . $relative);
        }
        if (!$zip->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('ثبت manifest بسته نسخه ناموفق بود.');
        }
        $closed = $zip->close();
        $zipOpen = false;
        if (!$closed || !is_file($temporary) || filesize($temporary) < 128) throw new RuntimeException('بسته ZIP نسخه جدید کامل نشد.');
        cms_update_package_sizes_validate(array_map(static fn (array $file): int => (int) $file['size'], $files), (int) filesize($temporary));
        $verify = new ZipArchive();
        if ($verify->open($temporary, ZipArchive::CHECKCONS) !== true) throw new RuntimeException('اعتبار فایل ZIP نسخه جدید تأیید نشد.');
        $valid = $verify->locateName('manifest.json') !== false && $verify->numFiles === count($files) + 1;
        $verify->close();
        if (!$valid) throw new RuntimeException('ساختار بسته ZIP نسخه جدید معتبر نیست.');
        $finalName = 'update-' . $versionId . '.zip';
        $finalPath = $workspace['releases'] . DIRECTORY_SEPARATOR . $finalName;
        if (!@rename($temporary, $finalPath)) throw new RuntimeException('ذخیره نهایی بسته نسخه ناموفق بود.');
        if (PHP_OS_FAMILY !== 'Windows') @chmod($finalPath, 0600);
        $state = ['version_id' => $versionId, 'version_name' => $versionName, 'created_at' => $manifest['created_at'], 'managed_files' => array_keys($files)];
        cms_update_json_write($workspace['baseline'], ['version_id' => $versionId, 'files' => $manifest['files']]);
        cms_update_json_write($workspace['state'], $state);
        return ['version_id' => $versionId, 'version_name' => $versionName, 'file_name' => $finalName, 'size' => (int) filesize($finalPath), 'deleted_files' => count($deleted)];
    } catch (Throwable $exception) {
        if ($zipOpen && isset($zip) && $zip instanceof ZipArchive) $zip->close();
        @unlink($temporary);
        if (is_string($finalPath) && is_file($finalPath)) @unlink($finalPath);
        try {
            cms_update_metadata_restore($metadataSnapshots);
        } catch (Throwable $metadataException) {
            error_log('Kaveh release metadata restore failed: ' . $metadataException->getMessage());
            throw new RuntimeException('ساخت نسخه ناموفق بود و بازگردانی اطلاعات نسخه قبلی کامل نشد.', 0, $exception);
        }
        throw $exception;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_update_safe_target(string $root, string $relative, bool $createDirectories = false): string
{
    if (!cms_update_path_is_managed($relative)) throw new RuntimeException('مسیر فایل خارج از فهرست مجاز بروزرسانی است.');
    $base = realpath($root);
    if ($base === false || is_link($root)) throw new RuntimeException('ریشه نصب مقصد معتبر نیست.');
    $parts = explode('/', $relative);
    array_pop($parts);
    $current = $base;
    foreach ($parts as $part) {
        $current .= DIRECTORY_SEPARATOR . $part;
        if (is_link($current)) throw new RuntimeException('مسیر مقصد شامل symlink است؛ بروزرسانی متوقف شد.');
        if (!file_exists($current)) {
            if (!$createDirectories || !@mkdir($current, 0755)) {
                if (!$createDirectories || !is_dir($current)) throw new RuntimeException('پوشه مقصد فایل ایجاد نشد.');
            }
        }
        if (!is_dir($current) || realpath($current) === false || !str_starts_with(realpath($current), $base . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('مسیر مقصد از ریشه نصب خارج شده است.');
        }
    }
    $target = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    if (is_link($target) || (file_exists($target) && !is_file($target))) throw new RuntimeException('فایل مقصد معتبر نیست.');
    return $target;
}

function cms_update_copy_atomic(string $source, string $target): void
{
    $temporary = $target . '.update-' . bin2hex(random_bytes(6));
    if (!@copy($source, $temporary)) throw new RuntimeException('کپی فایل بروزرسانی ناموفق بود.');
    if (PHP_OS_FAMILY !== 'Windows') @chmod($temporary, 0644);
    $previous = null;
    if (is_file($target)) {
        $previous = $target . '.previous-' . bin2hex(random_bytes(4));
        if (!@rename($target, $previous)) { @unlink($temporary); throw new RuntimeException('نگهداری فایل قبلی پیش از جایگزینی ناموفق بود.'); }
    }
    if (!@rename($temporary, $target)) {
        if ($previous !== null) @rename($previous, $target);
        @unlink($temporary);
        throw new RuntimeException('جایگزینی فایل کد ناموفق بود.');
    }
    if ($previous !== null) @unlink($previous);
}

function cms_update_remove_managed_file(string $root, string $relative): void
{
    if (!cms_update_path_is_managed($relative)) throw new RuntimeException('مسیر حذف خارج از فهرست مجاز است.');
    $base = realpath($root);
    if ($base === false || is_link($root)) throw new RuntimeException('ریشه نصب مقصد معتبر نیست.');
    $parts = explode('/', $relative);
    $filename = array_pop($parts);
    $current = $base;
    foreach ($parts as $part) {
        $current .= DIRECTORY_SEPARATOR . $part;
        if (!file_exists($current)) return;
        if (is_link($current) || !is_dir($current)) throw new RuntimeException('مسیر حذف شامل ورودی غیرمجاز است.');
    }
    $target = $current . DIRECTORY_SEPARATOR . $filename;
    if (!file_exists($target)) return;
    if (is_link($target) || !is_file($target) || !@unlink($target)) {
        throw new RuntimeException('حذف فایل قدیمی کد ناموفق بود: ' . $relative);
    }
}

function cms_update_copy_inventory_to_directory(string $root, array $inventory, string $destination): void
{
    foreach ($inventory as $relative => $metadata) {
        $source = cms_update_safe_target($root, (string) $relative, false);
        $target = $destination . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $relative);
        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0700, true)) throw new RuntimeException('ساخت مسیر پشتیبان بروزرسانی ناموفق بود.');
        if (is_link($parent) || !@copy($source, $target)) throw new RuntimeException('پشتیبان فایل کد ساخته نشد: ' . $relative);
    }
}

/** Validate, stage, back up and apply a code-only package. Site data and secrets are outside the managed path set. */
function cms_update_package_import(string $packagePath, ?string $applicationRoot = null, ?string $privateRoot = null): array
{
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('افزونه ZIP در PHP فعال نیست.');
    if (is_link($packagePath) || !is_file($packagePath) || !is_readable($packagePath) || filesize($packagePath) > 52428800) {
        throw new InvalidArgumentException('فایل ZIP معتبر نیست یا حجم آن بیشتر از ۵۰ مگابایت است.');
    }
    $workspace = cms_update_workspace($privateRoot);
    $lock = cms_update_lock($workspace['root']);
    $stage = $workspace['root'] . DIRECTORY_SEPARATOR . 'stage-' . bin2hex(random_bytes(12));
    $zip = new ZipArchive();
    $opened = false;
    $backup = null;
    $root = realpath($applicationRoot ?? dirname(__DIR__));
    if ($root === false || is_link($applicationRoot ?? dirname(__DIR__))) {
        flock($lock, LOCK_UN); fclose($lock);
        throw new RuntimeException('ریشه نصب مقصد معتبر نیست.');
    }
    $oldInventory = [];
    $newFiles = [];
    $applied = false;
    $metadataSnapshots = [];
    try {
        cms_update_recover_interrupted_import($root, $workspace);
        $metadataSnapshots = cms_update_metadata_snapshot([$workspace['baseline'], $workspace['state']]);
        if ($zip->open($packagePath, ZipArchive::CHECKCONS) !== true) throw new InvalidArgumentException('ساختار فایل ZIP سالم نیست.');
        $opened = true;
        $manifestRaw = $zip->getFromName('manifest.json');
        if (!is_string($manifestRaw) || strlen($manifestRaw) > 2_097_152) throw new InvalidArgumentException('manifest بسته نسخه پیدا نشد یا بیش از حد بزرگ است.');
        $manifest = json_decode($manifestRaw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['schema'] ?? null) !== CMS_UPDATE_PACKAGE_SCHEMA
            || ($manifest['product'] ?? null) !== 'kaveh-cms'
            || !is_string($manifest['version_id'] ?? null)
            || preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/D', $manifest['version_id']) !== 1
            || !is_string($manifest['version_name'] ?? null) || trim($manifest['version_name']) === ''
            || strlen($manifest['version_name']) > 160
            || !is_string($manifest['base_version'] ?? null) || trim($manifest['base_version']) === ''
            || strlen($manifest['base_version']) > 80 || preg_match('/[\\x00-\\x1F\\x7F]/', $manifest['base_version']) === 1
            || !is_array($manifest['files'] ?? null) || $manifest['files'] === []
            || array_is_list($manifest['files'])
            || !is_array($manifest['deleted_files'] ?? null) || !array_is_list($manifest['deleted_files'])
            || count($manifest['files']) > CMS_UPDATE_PACKAGE_MAX_FILES
            || count($manifest['deleted_files']) > CMS_UPDATE_PACKAGE_MAX_FILES) {
            throw new InvalidArgumentException('اطلاعات نسخه داخل manifest معتبر نیست.');
        }
        $installedVersion = cms_update_installed_version_for_import($workspace);
        if (!hash_equals($installedVersion, $manifest['base_version'])) {
            throw new InvalidArgumentException('این بسته برای نسخه پایه نصب‌شده ساخته نشده است؛ ابتدا نسخه پایه سازگار را نصب کنید.');
        }
        $expectedEntries = ['manifest.json' => true];
        $totalBytes = 0;
        foreach ($manifest['files'] as $relative => $hash) {
            if (!is_string($relative) || !cms_update_path_is_managed($relative)
                || !is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1) {
                throw new InvalidArgumentException('فهرست فایل‌های کد داخل بسته معتبر نیست.');
            }
            $entryName = 'files/' . $relative;
            $index = $zip->locateName($entryName);
            if ($index === false) throw new InvalidArgumentException('یکی از فایل‌های بسته وجود ندارد: ' . $relative);
            $stat = $zip->statIndex($index);
            $size = (int) ($stat['size'] ?? -1);
            if ($size < 0 || $size > CMS_UPDATE_PACKAGE_MAX_FILE_BYTES) throw new InvalidArgumentException('حجم یکی از فایل‌های بسته مجاز نیست.');
            $totalBytes += $size;
            if ($totalBytes > CMS_UPDATE_PACKAGE_MAX_TOTAL_BYTES) throw new InvalidArgumentException('حجم بازشده بسته بیش از حد مجاز است.');
            $expectedEntries[$entryName] = true;
        }
        $deletedSeen = [];
        foreach ($manifest['deleted_files'] as $relative) {
            if (!is_string($relative) || !cms_update_path_is_managed($relative)
                || isset($manifest['files'][$relative]) || isset($deletedSeen[$relative])) {
                throw new InvalidArgumentException('فهرست فایل‌های حذف‌شده معتبر نیست.');
            }
            $deletedSeen[$relative] = true;
        }
        cms_update_package_paths_validate(array_keys($manifest['files']), $manifest['deleted_files']);
        if ($zip->numFiles !== count($expectedEntries)) throw new InvalidArgumentException('بسته شامل فایل ناشناخته یا خارج از قرارداد است.');
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || !isset($expectedEntries[$name])) throw new InvalidArgumentException('بسته شامل مسیر غیرمجاز است.');
        }
        if (!@mkdir($stage, 0700)) throw new RuntimeException('فضای موقت درون‌ریزی ساخته نشد.');
        foreach ($manifest['files'] as $relative => $hash) {
            $contents = $zip->getFromName('files/' . $relative);
            if (!is_string($contents) || !hash_equals($hash, hash('sha256', $contents))) {
                throw new InvalidArgumentException('صحت فایل داخل بسته تأیید نشد: ' . $relative);
            }
            $target = $stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $parent = dirname($target);
            if (!is_dir($parent) && !@mkdir($parent, 0700, true)) throw new RuntimeException('ساخت فضای موقت فایل ناموفق بود.');
            if (file_put_contents($target, $contents, LOCK_EX) !== strlen($contents)) throw new RuntimeException('ذخیره فایل موقت بسته ناموفق بود.');
            $newFiles[] = $relative;
        }
        $zip->close();
        $opened = false;
        $oldInventory = cms_update_inventory($root);
        $backup = $workspace['rollback'] . DIRECTORY_SEPARATOR . $manifest['version_id'] . '-' . bin2hex(random_bytes(3));
        if (!@mkdir($backup, 0700)) throw new RuntimeException('پوشه بازگشت نسخه قبلی ساخته نشد.');
        cms_update_copy_inventory_to_directory($root, $oldInventory, $backup);
        cms_update_json_write($workspace['recovery'], [
            'schema' => 1,
            'application_root' => $root,
            'backup_directory' => basename($backup),
            'old_inventory' => $oldInventory,
            'metadata_snapshots' => $metadataSnapshots,
        ]);
        $applied = true;
        foreach ($manifest['files'] as $relative => $_hash) {
            $target = cms_update_safe_target($root, $relative, true);
            $source = $stage . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            cms_update_copy_atomic($source, $target);
        }
        foreach ($manifest['deleted_files'] as $relative) cms_update_remove_managed_file($root, $relative);
        cms_update_json_write($workspace['baseline'], ['version_id' => $manifest['version_id'], 'files' => $manifest['files']]);
        cms_update_json_write($workspace['state'], [
            'version_id' => $manifest['version_id'],
            'version_name' => $manifest['version_name'],
            'created_at' => (string) ($manifest['created_at'] ?? gmdate(DATE_ATOM)),
            'managed_files' => array_keys($manifest['files']),
            'imported_at' => gmdate(DATE_ATOM),
            'rollback_directory' => basename($backup),
        ]);
        clearstatcache(true);
        if (function_exists('opcache_reset')) @opcache_reset();
        if (is_file($workspace['recovery']) && !@unlink($workspace['recovery'])) {
            throw new RuntimeException('نسخه نصب شد، اما پاک‌سازی پرونده تراکنش بروزرسانی ناموفق بود.');
        }
        return ['version_id' => $manifest['version_id'], 'version_name' => $manifest['version_name'], 'files_updated' => count($manifest['files']), 'files_deleted' => count($manifest['deleted_files'])];
    } catch (Throwable $exception) {
        $metadataRestoreFailed = false;
        try {
            cms_update_metadata_restore($metadataSnapshots);
        } catch (Throwable $metadataException) {
            $metadataRestoreFailed = true;
            error_log('Kaveh updater metadata restore failed: ' . $metadataException->getMessage());
        }
        if ($applied && $backup !== null && is_dir($backup)) {
            try {
                $current = cms_update_inventory($root);
                foreach ($current as $relative => $_metadata) cms_update_remove_managed_file($root, (string) $relative);
                foreach ($oldInventory as $relative => $_metadata) {
                    $source = $backup . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $relative);
                    $target = cms_update_safe_target($root, (string) $relative, true);
                    if (!is_file($source)) throw new RuntimeException('فایل پشتیبان برای بازگشت وجود ندارد.');
                    cms_update_copy_atomic($source, $target);
                }
                if (is_file($workspace['recovery']) && !@unlink($workspace['recovery'])) {
                    throw new RuntimeException('پاک‌سازی پرونده بازیابی پس از بازگشت ناموفق بود.');
                }
            } catch (Throwable $rollbackException) {
                error_log('Kaveh updater rollback failed: ' . $rollbackException->getMessage());
                throw new RuntimeException('درون‌ریزی ناموفق بود و بازگشت خودکار کامل نشد؛ نسخه پشتیبان در فضای خصوصی نگهداری شده است.');
            }
        }
        if ($metadataRestoreFailed) {
            throw new RuntimeException('درون‌ریزی ناموفق بود و بازگردانی وضعیت نسخه کامل نشد؛ نسخه پشتیبان در فضای خصوصی نگهداری شده است.', 0, $exception);
        }
        throw $exception;
    } finally {
        if ($opened) $zip->close();
        if (is_dir($stage)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            @rmdir($stage);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_update_release_download_path(string $versionId, ?string $privateRoot = null): ?string
{
    if (preg_match('/\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/D', $versionId) !== 1) return null;
    try {
        $workspace = cms_update_workspace($privateRoot);
        $path = $workspace['releases'] . DIRECTORY_SEPARATOR . 'update-' . $versionId . '.zip';
        if (is_link($path) || !is_file($path) || realpath($path) === false || dirname(realpath($path)) !== $workspace['releases']) return null;
        return $path;
    } catch (Throwable) { return null; }
}

function cms_update_release_list(?string $privateRoot = null): array
{
    try { $workspace = cms_update_workspace($privateRoot); }
    catch (Throwable) { return []; }
    $items = [];
    foreach (new DirectoryIterator($workspace['releases']) as $entry) {
        if (!$entry->isFile() || $entry->isLink()
            || preg_match('/\Aupdate-([0-9]{8}-[0-9]{6}-[a-f0-9]{8})\.zip\z/D', $entry->getFilename(), $match) !== 1) continue;
        $versionName = '';
        if (class_exists(ZipArchive::class)) {
            $archive = new ZipArchive();
            if ($archive->open($entry->getPathname(), ZipArchive::CHECKCONS) === true) {
                $rawManifest = $archive->getFromName('manifest.json');
                if (is_string($rawManifest)) {
                    try {
                        $releaseManifest = json_decode($rawManifest, true, 32, JSON_THROW_ON_ERROR);
                        if (is_array($releaseManifest) && is_string($releaseManifest['version_name'] ?? null)) {
                            $versionName = $releaseManifest['version_name'];
                        }
                    } catch (Throwable) {}
                }
                $archive->close();
            }
        }
        $items[] = ['version_id' => $match[1], 'version_name' => $versionName, 'size' => $entry->getSize(), 'modified' => gmdate(DATE_ATOM, $entry->getMTime())];
    }
    usort($items, static fn (array $a, array $b): int => strcmp($b['version_id'], $a['version_id']));
    return array_slice($items, 0, 20);
}
