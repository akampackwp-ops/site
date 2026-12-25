<?php
declare(strict_types=1);

/**
 * Kaveh module runtime.
 *
 * A valid package directory and manifest are the activation switch. The private
 * state file tracks lifecycle/version migrations only. Public requests may load
 * only a separate, manifest-declared public entrypoint.
 */
const CMS_MODULE_API_VERSION = 1;

function cms_module_slug_valid(string $slug): bool
{
    return preg_match('/\\A[a-z][a-z0-9_]{1,47}\\z/D', $slug) === 1;
}

function cms_module_root(): string
{
    if (defined('CMS_MODULES_ROOT')) {
        $testRoot = constant('CMS_MODULES_ROOT');
        if (is_string($testRoot) && $testRoot !== '') {
            return $testRoot;
        }
    }
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'modules';
}

function cms_module_state_path(): string
{
    return CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'security' . DIRECTORY_SEPARATOR . 'modules.json';
}

function cms_module_manifest(string $slug): array
{
    if (!cms_module_slug_valid($slug)) {
        throw new RuntimeException('شناسه ماژول معتبر نیست.');
    }
    $root = cms_module_root();
    $directory = $root . DIRECTORY_SEPARATOR . $slug;
    $manifestPath = $directory . DIRECTORY_SEPARATOR . 'module.json';
    if (is_link($root) || is_link($directory) || is_link($manifestPath)
        || !is_dir($directory) || !is_file($manifestPath) || !is_readable($manifestPath)
        || realpath(dirname($manifestPath)) !== realpath($directory)) {
        throw new RuntimeException('ساختار ماژول معتبر یا امن نیست.');
    }
    $raw = file_get_contents($manifestPath);
    $manifest = is_string($raw) ? json_decode($raw, true, 32, JSON_THROW_ON_ERROR) : null;
    if (!is_array($manifest) || array_is_list($manifest)
        || ($manifest['slug'] ?? null) !== $slug
        || !is_string($manifest['name'] ?? null) || trim($manifest['name']) === ''
        || !is_string($manifest['version'] ?? null)
        || preg_match('/\\A[0-9]+\\.[0-9]+\\.[0-9]+(?:[-+][a-zA-Z0-9.-]+)?\\z/D', $manifest['version']) !== 1
        || ($manifest['api'] ?? null) !== CMS_MODULE_API_VERSION
        || !is_string($manifest['entry'] ?? null) || $manifest['entry'] !== 'module.php') {
        throw new RuntimeException('قرارداد یا نسخه API ماژول معتبر نیست.');
    }
    foreach (['routes', 'services', 'permissions', 'tables'] as $key) {
        if (!isset($manifest[$key])) $manifest[$key] = [];
        if (!is_array($manifest[$key]) || !array_is_list($manifest[$key])) {
            throw new RuntimeException('فهرست ثبت‌های ماژول معتبر نیست: ' . $key);
        }
    }
    if (isset($manifest['admin_permission'])
        && (!is_string($manifest['admin_permission'])
            || preg_match('/\\A[a-z][a-z0-9_.-]{1,99}\\z/D', $manifest['admin_permission']) !== 1)) {
        throw new RuntimeException('مجوز ورود مدیریتی ماژول معتبر نیست.');
    }
    foreach ($manifest['permissions'] as $permission) {
        if (!is_string($permission) || preg_match('/\\A[a-z][a-z0-9_.-]{1,99}\\z/D', $permission) !== 1) {
            throw new RuntimeException('مجوز تعریف‌شده در ماژول معتبر نیست.');
        }
    }
    foreach ($manifest['tables'] as $table) {
        if (!is_string($table) || strlen($table) > 64 || preg_match('/\\Amod_' . preg_quote($slug, '/') . '_[a-z][a-z0-9_]{0,47}\\z/D', $table) !== 1) {
            throw new RuntimeException('نام جدول تعریف‌شده در ماژول معتبر نیست.');
        }
    }
    foreach (['routes', 'services'] as $key) {
        foreach ($manifest[$key] as $name) {
            if (!is_string($name) || preg_match('/\\A[a-z][a-z0-9_.-]{1,99}\\z/D', $name) !== 1) {
                throw new RuntimeException('شناسه route/service ماژول معتبر نیست.');
            }
        }
    }
    if (isset($manifest['public_entry'])
        && (!is_string($manifest['public_entry'])
            || preg_match('/\\A[a-z][a-z0-9_-]{0,47}\\.php\\z/D', $manifest['public_entry']) !== 1)) {
        throw new RuntimeException('نقطه ورود عمومی ماژول معتبر نیست.');
    }
    return $manifest;
}

/** Load only explicitly declared public entrypoints; never boot module runtime PHP on public requests. */
function cms_modules_public_boot(): bool
{
    if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) return false;
    try { cms_modules_sync(); }
    catch (Throwable $exception) { error_log('CMS module synchronization failed before public boot: ' . get_class($exception)); return false; }
    try { $activeModules = cms_module_state_read(); }
    catch (Throwable $exception) { error_log('CMS public module state could not be read: ' . get_class($exception)); return false; }
    $loaded = false;
    $root = cms_module_root();
    if (!is_dir($root) || is_link($root)) return false;
    foreach (new DirectoryIterator($root) as $entry) {
        if ($entry->isDot() || !$entry->isDir() || $entry->isLink()) continue;
        $slug = $entry->getFilename();
        $manifestPath = $entry->getPathname() . DIRECTORY_SEPARATOR . 'module.json';
        if (!cms_module_slug_valid($slug) || is_link($manifestPath) || !is_file($manifestPath)
            || (($activeModules[$slug]['status'] ?? null) !== 'active')
            || isset($GLOBALS['cms_module_boot_errors'][$slug])) continue;
        try {
            $manifest = cms_module_manifest($slug);
            $entryName = $manifest['public_entry'] ?? null;
            if (!is_string($entryName)) continue;
            $directory = $root . DIRECTORY_SEPARATOR . $slug;
            $publicEntry = $directory . DIRECTORY_SEPARATOR . $entryName;
            if (is_link($publicEntry) || !is_file($publicEntry) || !is_readable($publicEntry)
                || realpath(dirname($publicEntry)) !== realpath($directory)) {
                throw new RuntimeException('فایل نقطه ورود عمومی ماژول امن یا قابل‌خواندن نیست.');
            }
            require_once $publicEntry;
            $loaded = true;
        } catch (Throwable $exception) {
            error_log('CMS public module entry failed (' . $slug . '): ' . get_class($exception));
        }
    }
    return $loaded;
}

function cms_module_state_read(): array
{
    $path = cms_module_state_path();
    if (is_link($path)) throw new RuntimeException('فایل وضعیت ماژول‌ها نمی‌تواند symlink باشد.');
    if (!file_exists($path)) return [];
    if (!is_file($path) || !is_readable($path)) throw new RuntimeException('فایل وضعیت ماژول‌ها قابل‌خواندن نیست.');
    $raw = file_get_contents($path);
    $state = is_string($raw) ? json_decode($raw, true, 32, JSON_THROW_ON_ERROR) : null;
    if (!is_array($state) || array_is_list($state)
        || ($state['schema'] ?? null) !== 1
        || !is_array($state['modules'] ?? null)
        || ($state['modules'] !== [] && array_is_list($state['modules']))) {
        throw new RuntimeException('ساختار وضعیت ذخیره‌شده ماژول‌ها معتبر نیست.');
    }
    foreach ($state['modules'] as $slug => $record) {
        if (!is_string($slug) || !cms_module_slug_valid($slug) || !is_array($record)
            || array_is_list($record)
            || array_diff(array_keys($record), ['version', 'status', 'installed_at', 'updated_at']) !== []
            || count($record) !== 4
            || !is_string($record['version'] ?? null)
            || preg_match('/\\A[0-9]+\\.[0-9]+\\.[0-9]+(?:[-+][a-zA-Z0-9.-]+)?\\z/D', $record['version']) !== 1
            || !in_array($record['status'] ?? null, ['active', 'inactive'], true)) {
            throw new RuntimeException('رکورد وضعیت یکی از ماژول‌ها معتبر نیست.');
        }
        foreach (['installed_at', 'updated_at'] as $timestamp) {
            $value = $record[$timestamp] ?? null;
            if (!is_string($value) || strlen($value) > 40 || strtotime($value) === false) {
                throw new RuntimeException('زمان ثبت‌شده برای وضعیت ماژول معتبر نیست.');
            }
        }
    }
    return $state['modules'];
}

function cms_module_state_write(array $modules): void
{
    $path = cms_module_state_path();
    $directory = dirname($path);
    if (is_link($directory) || !is_dir($directory) || !is_writable($directory) || is_link($path)) {
        throw new RuntimeException('مسیر ذخیره وضعیت ماژول‌ها امن یا قابل‌نوشتن نیست.');
    }
    $json = json_encode(['schema' => 1, 'modules' => $modules], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $temporary = $path . '.tmp.' . bin2hex(random_bytes(8));
    $handle = @fopen($temporary, 'x+b');
    if (!is_resource($handle)) throw new RuntimeException('فایل موقت وضعیت ماژول ساخته نشد.');
    try {
        if (!@chmod($temporary, 0600)) throw new RuntimeException('مجوز فایل وضعیت ماژول تنظیم نشد.');
        $written = fwrite($handle, $json);
        if ($written !== strlen($json) || !fflush($handle)) throw new RuntimeException('ذخیره وضعیت ماژول کامل نشد.');
    } catch (Throwable $exception) {
        // A failed or short write must not leave private temporary state files
        // behind. The destination is never touched until the atomic rename.
        if (is_file($temporary) && !is_link($temporary)) {
            @unlink($temporary);
        }
        throw $exception;
    } finally {
        fclose($handle);
    }
    if (is_link($path) || (file_exists($path) && !is_file($path))) {
        @unlink($temporary);
        throw new RuntimeException('مقصد وضعیت ماژول تغییر کرده است.');
    }
    if (!@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('انتشار اتمیک وضعیت ماژول ناموفق بود.');
    }
    @chmod($path, 0600);
}

/** Load executable code only after state and manifest both confirm active status. */
function cms_module_code(string $slug): array
{
    $manifest = cms_module_manifest($slug);
    $entry = cms_module_root() . DIRECTORY_SEPARATOR . $slug . DIRECTORY_SEPARATOR . 'module.php';
    if (is_link($entry) || !is_file($entry) || !is_readable($entry)
        || realpath($entry) === false || dirname(realpath($entry)) !== realpath(dirname($entry))) {
        throw new RuntimeException('فایل اجرایی ماژول معتبر نیست.');
    }
    $definition = require $entry;
    if (!is_array($definition)) throw new RuntimeException('فایل اجرایی ماژول باید آرایه قرارداد را برگرداند.');
    $lifecycle = $definition['lifecycle'] ?? [];
    if (!is_array($lifecycle)) throw new RuntimeException('بخش lifecycle ماژول معتبر نیست.');
    foreach ($lifecycle as $event => $callback) {
        if (!in_array($event, ['install', 'activate', 'deactivate', 'update'], true) || !is_callable($callback)) {
            throw new RuntimeException('callback چرخه عمر ماژول معتبر نیست.');
        }
    }
    foreach (['routes', 'services'] as $key) {
        $callbacks = $definition[$key] ?? [];
        if (!is_array($callbacks)) throw new RuntimeException('ثبت‌های اجرایی ماژول معتبر نیستند: ' . $key);
        foreach ($manifest[$key] as $name) {
            if (!array_key_exists($name, $callbacks) || !is_callable($callbacks[$name])) {
                throw new RuntimeException('callback ثبت‌شده در manifest موجود یا قابل‌اجرا نیست: ' . $key . '.' . $name);
            }
        }
    }
    return [$manifest, $definition];
}

function cms_module_lifecycle(string $slug, string $event, ?string $fromVersion = null): void
{
    [$manifest, $definition] = cms_module_code($slug);
    $allowed = ['install', 'activate', 'deactivate', 'update'];
    if (!in_array($event, $allowed, true)) throw new InvalidArgumentException('رویداد چرخه عمر نامعتبر است.');
    $callback = $definition['lifecycle'][$event] ?? null;
    if ($callback !== null && !is_callable($callback)) throw new RuntimeException('تابع چرخه عمر ماژول معتبر نیست.');
    if (is_callable($callback)) {
        $callback([
            'slug' => $slug,
            'manifest' => $manifest,
            'from_version' => $fromVersion,
            'database' => static fn (): PDO => cms_db(require dirname(__DIR__) . '/config.php'),
        ]);
    }
}

function cms_module_register_permissions(array $manifest): void
{
    if ($manifest['permissions'] === []) return;
    $config = require dirname(__DIR__) . '/config.php';
    $pdo = cms_db($config);
    $statement = $pdo->prepare(
        'INSERT INTO permissions (name, slug, description)
         VALUES (:name, :slug, :description)
         ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description)'
    );
    foreach ($manifest['permissions'] as $permission) {
        $fullSlug = $manifest['slug'] . '.' . $permission;
        $statement->execute([
            'name' => $manifest['name'] . ' — ' . $permission,
            'slug' => $fullSlug,
            'description' => 'مجوز ماژول ' . $manifest['name'],
        ]);
    }
}

/**
 * Serialize module lifecycle operations so concurrent administrators cannot
 * overwrite each other's installed-module state.
 */
function cms_module_with_state_lock(callable $operation, bool $wait = false): mixed
{
    $statePath = cms_module_state_path();
    $directory = dirname($statePath);
    $lockPath = $statePath . '.lock';
    if (is_link($directory) || !is_dir($directory) || is_link($lockPath)) {
        throw new RuntimeException('مسیر قفل وضعیت ماژول‌ها معتبر نیست.');
    }
    $handle = @fopen($lockPath, 'c+b');
    if (!is_resource($handle)) {
        throw new RuntimeException('قفل عملیات ماژول‌ها ساخته نشد.');
    }
    try {
        $opened = @fstat($handle);
        $onDisk = @lstat($lockPath);
        if (!is_array($opened) || !is_array($onDisk)
            || (($opened['mode'] & 0170000) !== 0100000)
            || (int) $opened['dev'] !== (int) $onDisk['dev']
            || (int) $opened['ino'] !== (int) $onDisk['ino']
            || is_link($lockPath)) {
            throw new RuntimeException('فایل قفل وضعیت ماژول‌ها معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($lockPath, 0600)) {
            throw new RuntimeException('مجوز فایل قفل وضعیت ماژول‌ها تنظیم نشد.');
        }
        if (!flock($handle, LOCK_EX | ($wait ? 0 : LOCK_NB))) {
            throw new RuntimeException('عملیات دیگری روی وضعیت ماژول‌ها در حال اجراست؛ کمی بعد دوباره تلاش کنید.');
        }
        $afterLock = @lstat($lockPath);
        if (!is_array($afterLock)
            || (int) $afterLock['dev'] !== (int) $opened['dev']
            || (int) $afterLock['ino'] !== (int) $opened['ino']
            || is_link($lockPath)) {
            throw new RuntimeException('فایل قفل وضعیت ماژول‌ها هنگام اجرا تغییر کرد.');
        }
        try {
            return $operation();
        } finally {
            flock($handle, LOCK_UN);
        }
    } finally {
        fclose($handle);
    }
}

function cms_module_install(string $slug): void
{
    cms_module_with_state_lock(static function () use ($slug): void {
        $manifest = cms_module_manifest($slug);
        $state = cms_module_state_read();
        if (isset($state[$slug])) throw new RuntimeException('ماژول قبلاً نصب شده است.');
        cms_module_lifecycle($slug, 'install');
        cms_module_register_permissions($manifest);
        cms_module_lifecycle($slug, 'activate');
        $now = gmdate('c');
        $state[$slug] = ['version' => $manifest['version'], 'status' => 'active', 'installed_at' => $now, 'updated_at' => $now];
        cms_module_state_write($state);
    });
}

function cms_module_activate(string $slug): void
{
    cms_module_with_state_lock(static function () use ($slug): void {
        $manifest = cms_module_manifest($slug);
        $state = cms_module_state_read();
        if (!isset($state[$slug])) throw new RuntimeException('ابتدا ماژول را نصب کنید.');
        if ($state[$slug]['status'] === 'active') return;
        cms_module_lifecycle($slug, 'activate');
        $state[$slug]['version'] = $manifest['version'];
        $state[$slug]['status'] = 'active';
        $state[$slug]['updated_at'] = gmdate('c');
        cms_module_state_write($state);
    });
}

function cms_module_deactivate(string $slug): void
{
    cms_module_with_state_lock(static function () use ($slug): void {
        $state = cms_module_state_read();
        if (!isset($state[$slug])) throw new RuntimeException('ماژول نصب نشده است.');
        if ($state[$slug]['status'] !== 'active') return;
        cms_module_lifecycle($slug, 'deactivate');
        $state[$slug]['status'] = 'inactive';
        $state[$slug]['updated_at'] = gmdate('c');
        cms_module_state_write($state);
    });
}

/**
 * Disable a broken installed package without executing its unavailable or
 * invalid lifecycle code. This is an emergency recovery action, not uninstall.
 */
function cms_module_force_deactivate(string $slug): void
{
    if (!cms_module_slug_valid($slug)) {
        throw new InvalidArgumentException('شناسه ماژول معتبر نیست.');
    }
    cms_module_with_state_lock(static function () use ($slug): void {
        $packageBroken = false;
        try {
            cms_module_manifest($slug);
        } catch (Throwable) {
            $packageBroken = true;
        }
        $bootErrors = $GLOBALS['cms_module_boot_errors'] ?? [];
        $hasBootError = is_array($bootErrors) && isset($bootErrors[$slug]);
        if (!$packageBroken && !$hasBootError) {
            throw new RuntimeException('غیرفعال‌سازی اضطراری فقط برای ماژول خراب یا دارای خطای راه‌اندازی مجاز است.');
        }
        $state = cms_module_state_read();
        if (!isset($state[$slug]) || !is_array($state[$slug])) {
            throw new RuntimeException('ماژول در وضعیت نصب‌شده ثبت نشده است.');
        }
        if (($state[$slug]['status'] ?? null) === 'inactive') return;
        $state[$slug]['status'] = 'inactive';
        $state[$slug]['updated_at'] = gmdate('c');
        error_log('Broken module was emergency-deactivated without lifecycle code: ' . $slug);
        cms_module_state_write($state);
    });
}

function cms_module_update(string $slug, bool $force = false): void
{
    cms_module_with_state_lock(static function () use ($slug, $force): void {
        $manifest = cms_module_manifest($slug);
        $state = cms_module_state_read();
        if (!isset($state[$slug])) throw new RuntimeException('ماژول نصب نشده است.');
        $old = (string) $state[$slug]['version'];
        if ($old === $manifest['version'] && !$force) return;
        cms_module_lifecycle($slug, 'update', $old);
        cms_module_register_permissions($manifest);
        $state[$slug]['version'] = $manifest['version'];
        $state[$slug]['updated_at'] = gmdate('c');
        cms_module_state_write($state);
    });
}


/** Remove one module-owned filesystem path without following links or leaving its owner root. */
function cms_module_remove_owned_path(string $path, string $allowedRoot): int
{
    if (is_link($allowedRoot)) throw new RuntimeException('ریشه فایل‌های ماژول symlink است.');
    if (!is_dir($allowedRoot)) return 0;
    $rootReal = realpath($allowedRoot);
    if ($rootReal === false) throw new RuntimeException('ریشه فایل‌های ماژول قابل بررسی نیست.');
    clearstatcache(true, $path);
    if (is_link($path)) throw new RuntimeException('مسیر داده ماژول شامل symlink است و برای امنیت حذف نشد.');
    if (!file_exists($path)) return 0;
    $pathReal = realpath($path);
    $prefix = rtrim($rootReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if ($pathReal === false || $pathReal === $rootReal || !str_starts_with($pathReal, $prefix)) {
        throw new RuntimeException('مسیر حذف داده ماژول خارج از محدوده مجاز است.');
    }
    $stat = @lstat($pathReal);
    if (!is_array($stat)) throw new RuntimeException('هویت فایل داده ماژول قابل بررسی نیست.');
    $type = $stat['mode'] & 0170000;
    if ($type === 0100000) {
        if (!@unlink($pathReal)) throw new RuntimeException('حذف یکی از فایل‌های داده ماژول ناموفق بود.');
        return 1;
    }
    if ($type !== 0040000) throw new RuntimeException('نوع یکی از مسیرهای داده ماژول پشتیبانی نمی‌شود.');
    $deleted = 0;
    foreach (new DirectoryIterator($pathReal) as $entry) {
        if ($entry->isDot()) continue;
        $child = $pathReal . DIRECTORY_SEPARATOR . $entry->getFilename();
        if ($entry->isLink()) throw new RuntimeException('پوشه داده ماژول شامل symlink است و حذف متوقف شد.');
        $deleted += cms_module_remove_owned_path($child, $rootReal);
    }
    if (!@rmdir($pathReal)) throw new RuntimeException('حذف پوشه داده ماژول ناموفق بود.');
    return $deleted;
}


/** Remove only this module's entries from the shared OpenAI usage journal. */
function cms_module_clear_openai_usage(string $slug): int
{
    if (!defined('CMS_PRIVATE_PATH')) return 0;
    $directory = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'integrations';
    if (is_link($directory) || !is_dir($directory)) return 0;
    $path = $directory . DIRECTORY_SEPARATOR . 'openai-usage.jsonl';
    if (!is_file($path)) return 0;
    $lockPath = $directory . DIRECTORY_SEPARATOR . 'openai-usage.lock';
    if (is_link($path) || is_link($lockPath)) throw new RuntimeException('گزارش یا قفل مصرف OpenAI امن نیست.');
    $lock = @fopen($lockPath, 'c+b');
    if (!is_resource($lock)) throw new RuntimeException('قفل گزارش مصرف OpenAI در دسترس نیست.');
    try {
        if (PHP_OS_FAMILY !== 'Windows') @chmod($lockPath, 0600);
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('قفل گزارش مصرف OpenAI دریافت نشد.');
        if (is_link($path)) throw new RuntimeException('فایل گزارش مصرف OpenAI هنگام پاک‌سازی تغییر کرد.');
        if (!is_file($path)) return 0;
        $raw = file_get_contents($path);
        if (!is_string($raw)) throw new RuntimeException('خواندن گزارش مصرف OpenAI ممکن نیست.');
        $kept = [];
        $removed = 0;
        foreach (preg_split('/\r\n|\n|\r/', $raw) ?: [] as $line) {
            if ($line === '') continue;
            $entry = json_decode($line, true);
            if (is_array($entry) && ($entry['module'] ?? null) === $slug) {
                $removed++;
                continue;
            }
            $kept[] = $line;
        }
        if ($removed === 0) return 0;
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(8));
        $handle = @fopen($temporary, 'x+b');
        if (!is_resource($handle)) throw new RuntimeException('فایل موقت گزارش مصرف OpenAI ساخته نشد.');
        try {
            if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) {
                throw new RuntimeException('مجوز فایل موقت گزارش مصرف OpenAI تنظیم نشد.');
            }
            $output = $kept === [] ? '' : implode("\n", $kept) . "\n";
            $offset = 0;
            while ($offset < strlen($output)) {
                $written = fwrite($handle, substr($output, $offset));
                if (!is_int($written) || $written < 1) throw new RuntimeException('بازنویسی گزارش مصرف OpenAI کامل نشد.');
                $offset += $written;
            }
            if (!fflush($handle)) throw new RuntimeException('بازنویسی گزارش مصرف OpenAI کامل نشد.');
            if (function_exists('fsync') && !@fsync($handle)) throw new RuntimeException('پایدارسازی گزارش مصرف OpenAI ناموفق بود.');
        } catch (Throwable $exception) {
            fclose($handle);
            @unlink($temporary);
            throw $exception;
        }
        fclose($handle);
        if (is_link($path) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('جایگزینی امن گزارش مصرف OpenAI ناموفق بود.');
        }
        if (PHP_OS_FAMILY !== 'Windows') @chmod($path, 0600);
        return $removed;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Erase site-owned data while preserving the active portable module package.
 * Declared tables are emptied in place so the current module stays usable.
 */
function cms_module_purge_data(PDO $pdo, string $slug): array
{
    if (!cms_module_slug_valid($slug)) throw new InvalidArgumentException('شناسه ماژول معتبر نیست.');
    if (!defined('CMS_PRIVATE_PATH')) throw new RuntimeException('فضای خصوصی سایت در دسترس نیست.');

    return cms_module_with_state_lock(static function () use ($pdo, $slug): array {
        $manifest = cms_module_manifest($slug);
        $privateRoot = realpath(CMS_PRIVATE_PATH);
        $publicRoot = realpath(dirname(__DIR__));
        if ($privateRoot === false || $publicRoot === false || is_link(CMS_PRIVATE_PATH)) {
            throw new RuntimeException('ریشه فایل‌های سایت برای پاک‌سازی معتبر نیست.');
        }

        $privateModulesRoot = $privateRoot . DIRECTORY_SEPARATOR . 'modules';
        if (is_link($privateModulesRoot)) throw new RuntimeException('ریشه داده‌های خصوصی ماژول‌ها symlink است.');
        if ($slug === 'content_studio') {
            // Preserve destination-owned Social credentials, schedule and queue
            // before the producer module's private data is explicitly purged.
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'social_queue.php';
            cms_social_storage_bootstrap();
            $socialQueueLock = cms_social_queue_lock();
            if ($socialQueueLock === false) throw new RuntimeException('صف شبکه‌های اجتماعی در حال پردازش است؛ پاک‌سازی Content Studio را بعداً تکرار کنید.');
            try { cms_social_queue_migrate_legacy(); }
            finally { cms_social_queue_unlock($socialQueueLock); }
        }
        $privateModulePath = $privateModulesRoot . DIRECTORY_SEPARATOR . $slug;
        $filesDeleted = cms_module_remove_owned_path($privateModulePath, $privateModulesRoot);

        $orderService = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'order_chatgpt.php';
        if (is_link($orderService) || !is_file($orderService)) {
            throw new RuntimeException('سرویس سفارش‌های محلی برای پاک‌سازی داده ماژول معتبر نیست.');
        }
        require_once $orderService;
        if (function_exists('cms_order_chatgpt_private_root')) {
            $orderRoot = cms_order_chatgpt_private_root();
            if (is_link($orderRoot)) throw new RuntimeException('ریشه سفارش‌های خصوصی symlink است.');
            if (is_dir($orderRoot)) {
                $orderRootReal = realpath($orderRoot);
                $privatePrefix = rtrim($privateRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                if ($orderRootReal === false || !str_starts_with($orderRootReal, $privatePrefix)) {
                    throw new RuntimeException('ریشه سفارش‌های محلی خارج از فضای خصوصی سایت است.');
                }
                foreach (['orders', 'deliveries', 'artifacts', 'outbox'] as $kind) {
                    $kindRoot = $orderRoot . DIRECTORY_SEPARATOR . $kind;
                    $filesDeleted += cms_module_remove_owned_path(
                        $kindRoot . DIRECTORY_SEPARATOR . $slug,
                        $kindRoot
                    );
                }
            }
        }

        if ($slug === 'multilingual') {
            $filesDeleted += cms_module_remove_owned_path(
                $privateRoot . DIRECTORY_SEPARATOR . 'translations',
                $privateRoot
            );

            $tableName = 'mod_multilingual_languages';
            $exists = $pdo->prepare(
                'SELECT 1 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1'
            );
            $exists->execute(['table' => $tableName]);
            $publishedRoot = $publicRoot . DIRECTORY_SEPARATOR . 'published';
            if (is_link($publishedRoot)) throw new RuntimeException('ریشه خروجی عمومی زبان‌ها symlink است.');
            if ($exists->fetchColumn()) {
                $locales = $pdo->query('SELECT locale FROM ' . chr(96) . $tableName . chr(96))->fetchAll(PDO::FETCH_COLUMN);
                foreach ($locales as $locale) {
                    if (!is_string($locale)
                        || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1) {
                        throw new RuntimeException('کد یکی از زبان‌های ثبت‌شده معتبر نیست؛ پاک‌سازی خروجی عمومی متوقف شد.');
                    }
                    $filesDeleted += cms_module_remove_owned_path(
                        $publishedRoot . DIRECTORY_SEPARATOR . $locale,
                        $publishedRoot
                    );
                }
            }
            foreach (['locale-map.html', 'locale-redirects.html'] as $generatedFile) {
                $filesDeleted += cms_module_remove_owned_path(
                    $publishedRoot . DIRECTORY_SEPARATOR . $generatedFile,
                    $publishedRoot
                );
            }
        }

        $tableExists = static function (string $table) use ($pdo): bool {
            $statement = $pdo->prepare(
                'SELECT 1 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND TABLE_TYPE = :type LIMIT 1'
            );
            $statement->execute(['table' => $table, 'type' => 'BASE TABLE']);
            return (bool) $statement->fetchColumn();
        };

        $tablesCleared = 0;
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (array_reverse($manifest['tables']) as $table) {
                if (!$tableExists($table)) continue;
                $pdo->exec('TRUNCATE TABLE ' . chr(96) . $table . chr(96));
                $tablesCleared++;
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        $usageRecordsDeleted = cms_module_clear_openai_usage($slug);
        if ($slug === 'multilingual') {
            try {
                $translationService = cms_module_root() . DIRECTORY_SEPARATOR . 'multilingual' . DIRECTORY_SEPARATOR . 'translation_service.php';
                if (is_link($translationService) || !is_file($translationService)) {
                    throw new RuntimeException('سرویس بازسازی sitemap ماژول چندزبانه معتبر نیست.');
                }
                require_once $translationService;
                if (!function_exists('cms_multilingual_build_sitemap')) {
                    throw new RuntimeException('تابع بازسازی sitemap ماژول چندزبانه در دسترس نیست.');
                }
                cms_multilingual_build_sitemap($pdo, false);
            } catch (Throwable $exception) {
                $filesDeleted += cms_module_remove_owned_path(
                    $publicRoot . DIRECTORY_SEPARATOR . 'sitemap.xml',
                    $publicRoot
                );
                error_log('Multilingual sitemap reset failed during module data purge: ' . get_class($exception));
            }
        }

        return [
            'module' => (string) $manifest['name'],
            'slug' => $slug,
            'tables_cleared' => $tablesCleared,
            'files_deleted' => $filesDeleted,
            'usage_records_deleted' => $usageRecordsDeleted,
        ];
    }, true);
}

/** Discover JSON manifests without executing any module PHP. */
/** Folder presence activates a package; the private state is only a version ledger. */
function cms_modules_sync(): void
{
    $root = cms_module_root();
    if (!is_dir($root) || is_link($root)) return;
    cms_module_with_state_lock(static function () use ($root): void {
        $state = cms_module_state_read();
        $directories = [];
        foreach (new DirectoryIterator($root) as $entry) {
            if ($entry->isDot() || !$entry->isDir() || $entry->isLink()) continue;
            $slug = $entry->getFilename();
            $manifestPath = $entry->getPathname() . DIRECTORY_SEPARATOR . 'module.json';
            if (cms_module_slug_valid($slug) && !is_link($manifestPath) && is_file($manifestPath)) {
                $directories[$slug] = $entry->getPathname();
            }
        }
        $changed = false;
        foreach ($state as $slug => &$record) {
            if (isset($directories[$slug])) continue;
            if (($record['status'] ?? '') === 'active') {
                // No lifecycle code is executed when a package is absent.
                $record['status'] = 'inactive';
                $record['updated_at'] = gmdate('c');
                $changed = true;
            }
        }
        unset($record);
        if ($changed) cms_module_state_write($state);

        foreach ($directories as $slug => $directory) {
            try {
                $manifest = cms_module_manifest($slug);
                $record = $state[$slug] ?? null;
                $recordChanged = false;
                if (!is_array($record)) {
                    cms_module_lifecycle($slug, 'install');
                    cms_module_register_permissions($manifest);
                    $now = gmdate('c');
                    $record = ['version' => $manifest['version'], 'status' => 'inactive', 'installed_at' => $now, 'updated_at' => $now];
                    $state[$slug] = $record;
                    cms_module_state_write($state);
                } elseif ((string) $record['version'] !== $manifest['version']) {
                    $oldVersion = (string) $record['version'];
                    cms_module_lifecycle($slug, 'update', $oldVersion);
                    cms_module_register_permissions($manifest);
                    $record['version'] = $manifest['version'];
                    $record['updated_at'] = gmdate('c');
                    $recordChanged = true;
                }

                // Package presence is the activation switch. Migrate legacy inactive
                // records automatically and run the activation lifecycle exactly once.
                if (($record['status'] ?? '') !== 'active') {
                    cms_module_lifecycle($slug, 'activate');
                    $record['status'] = 'active';
                    $record['updated_at'] = gmdate('c');
                    $recordChanged = true;
                }
                if ($recordChanged) {
                    $state[$slug] = $record;
                    cms_module_state_write($state);
                }
            } catch (Throwable $exception) {
                $GLOBALS['cms_module_boot_errors'][$slug] = get_class($exception);
                error_log('CMS module synchronization failed (' . $slug . '): ' . get_class($exception));
            }
        }
    }, true);
}

function cms_modules_catalog(): array
{
    $root = cms_module_root();
    if (!is_dir($root) || is_link($root)) return [];
    $state = cms_module_state_read();
    $items = [];
    $discovered = [];
    foreach (new DirectoryIterator($root) as $entry) {
        if ($entry->isDot() || !$entry->isDir() || $entry->isLink()) continue;
        $slug = $entry->getFilename();
        // Only directories carrying a module manifest are module packages.
        // Service-only folders such as modules/seo are ignored, not reported as invalid modules.
        $manifestPath = $entry->getPathname() . DIRECTORY_SEPARATOR . 'module.json';
        if (is_link($manifestPath) || !is_file($manifestPath)) continue;
        $discovered[$slug] = true;
        try {
            $manifest = cms_module_manifest($slug);
            $record = $state[$slug] ?? null;
            $bootErrors = $GLOBALS['cms_module_boot_errors'] ?? [];
            $items[] = [
                'manifest' => $manifest,
                'installed' => is_array($record),
                'status' => is_array($record) ? ($record['status'] ?? 'invalid') : 'not_installed',
                'installed_status' => is_array($record) ? ($record['status'] ?? '') : '',
                'installed_version' => is_array($record) ? ($record['version'] ?? '') : '',
                'boot_error' => is_array($bootErrors) && is_string($bootErrors[$slug] ?? null) ? $bootErrors[$slug] : null,
            ];
        } catch (Throwable $exception) {
            $record = $state[$slug] ?? null;
            $items[] = [
                'manifest' => ['slug' => $slug, 'name' => $slug, 'version' => '—'],
                'installed' => is_array($record),
                'installed_status' => is_array($record) ? ($record['status'] ?? '') : '',
                'status' => 'invalid',
                'error' => $exception->getMessage(),
            ];
        }
    }
    // A package removed from disk while still recorded as installed is a
    // genuine broken installation and should remain visible to administrators.
    foreach ($state as $slug => $record) {
        if (isset($discovered[$slug])) continue;
        $items[] = [
            'manifest' => ['slug' => $slug, 'name' => $slug, 'version' => '—'],
            'installed' => true,
            'installed_status' => is_array($record) ? ($record['status'] ?? '') : '',
            'status' => 'invalid',
            'error' => 'فایل‌های ماژول نصب‌شده پیدا نشدند.',
        ];
    }
    return $items;
}

/** Runtime registries contain metadata only; inactive modules are never included. */
function cms_modules_boot(): void
{
    $GLOBALS['cms_module_routes'] = [];
    $GLOBALS['cms_module_services'] = [];
    $GLOBALS['cms_module_permissions'] = [];
    $GLOBALS['cms_module_tables'] = [];
    $GLOBALS['cms_module_boot_errors'] = [];
    $GLOBALS['cms_module_state_error'] = null;
    try { cms_modules_sync(); }
    catch (Throwable $exception) {
        $GLOBALS['cms_module_state_error'] = get_class($exception);
        error_log('CMS module synchronization could not be completed: ' . get_class($exception));
        return;
    }
    try { $activeModules = cms_module_state_read(); }
    catch (Throwable $exception) { $GLOBALS['cms_module_state_error'] = get_class($exception); return; }
    $root = cms_module_root();
    if (!is_dir($root) || is_link($root)) return;
    foreach (new DirectoryIterator($root) as $entry) {
        if ($entry->isDot() || !$entry->isDir() || $entry->isLink()) continue;
        $slug = $entry->getFilename();
        $manifestPath = $entry->getPathname() . DIRECTORY_SEPARATOR . 'module.json';
        if (!cms_module_slug_valid($slug) || is_link($manifestPath) || !is_file($manifestPath)
            || (($activeModules[$slug]['status'] ?? null) !== 'active')
            || isset($GLOBALS['cms_module_boot_errors'][$slug])) continue;
        try {
            [$manifest, $definition] = cms_module_code($slug);
            $GLOBALS['cms_module_tables'][$slug] = $manifest['tables'];
            $pending = ['cms_module_routes' => [], 'cms_module_services' => [], 'cms_module_permissions' => []];
            foreach (['routes' => 'cms_module_routes', 'services' => 'cms_module_services', 'permissions' => 'cms_module_permissions'] as $key => $target) {
                foreach ($manifest[$key] as $item) {
                    $registryKey = $slug . '.' . $item;
                    if (array_key_exists($registryKey, $GLOBALS[$target]) || array_key_exists($registryKey, $pending[$target])) {
                        throw new RuntimeException('ثبت تکراری در registry ماژول‌ها.');
                    }
                    $pending[$target][$registryKey] = $key === 'permissions'
                        ? ['slug' => $registryKey, 'module' => $slug]
                        : ($definition[$key][$item] ?? null);
                }
            }
            foreach ($pending as $target => $registrations) $GLOBALS[$target] += $registrations;
        } catch (Throwable $exception) {
            unset($GLOBALS['cms_module_tables'][$slug]);
            $GLOBALS['cms_module_boot_errors'][$slug] = get_class($exception);
            error_log('CMS module boot failed (' . $slug . '): ' . get_class($exception));
        }
    }
}
