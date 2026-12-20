<?php
declare(strict_types=1);

/**
 * Shared order and delivery contract for all Kaveh modules.
 * Remote files live in akampack/order-chatgpt; local state stays outside
 * the document root in CMS_PRIVATE_PATH/order-chatgpt.
 */
require_once __DIR__ . '/github.php';

const CMS_ORDER_CHATGPT_SCHEMA = 1;
const CMS_ORDER_CHATGPT_MAX_BYTES = 12582912;

function cms_order_chatgpt_remote_root(): string
{
    return 'akampack/order-chatgpt';
}

function cms_order_chatgpt_private_root(): string
{
    if (!defined('CMS_PRIVATE_PATH')) {
        throw new RuntimeException('فضای خصوصی سفارش‌ها در دسترس نیست.');
    }
    return CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'order-chatgpt';
}

function cms_order_chatgpt_storage_bootstrap(): void
{
    $private = (string) CMS_PRIVATE_PATH;
    if (is_link($private) || !is_dir($private) || realpath($private) === false) {
        throw new RuntimeException('مسیر فضای خصوصی سفارش‌ها معتبر نیست.');
    }
    $root = cms_order_chatgpt_private_root();
    foreach ([$root, $root . '/orders', $root . '/deliveries', $root . '/artifacts', $root . '/logs', $root . '/outbox', $root . '/events', $root . '/events/content', $root . '/locks'] as $directory) {
        if (is_link($directory)) {
            throw new RuntimeException('مسیر ذخیره سفارش‌ها امن نیست.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('ساخت فضای خصوصی سفارش‌ها ممکن نشد.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($directory, 0700)) {
            throw new RuntimeException('محدودکردن دسترسی فضای سفارش‌ها ممکن نشد.');
        }
    }
    $rootReal = realpath($root);
    $privateReal = realpath($private);
    if ($rootReal === false || $privateReal === false || !str_starts_with($rootReal, rtrim($privateReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('فضای خصوصی سفارش‌ها خارج از مسیر مجاز قرار دارد.');
    }
    $documentRootRaw = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
    $documentRoot = $documentRootRaw !== '' ? realpath($documentRootRaw) : false;
    if ($documentRoot !== false && ($rootReal === $documentRoot || str_starts_with($rootReal, rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
        throw new RuntimeException('اطلاعات سفارش باید خارج از DocumentRoot ذخیره شوند.');
    }
}

/**
 * Open a private per-order lock. The caller must hold it across the complete
 * local/remote submission and reconciliation sequence.
 */
function cms_order_chatgpt_open_submit_lock(string $path)
{
    $directory = dirname($path);
    if (is_link($directory) || !is_dir($directory) || is_link($path)) {
        throw new RuntimeException('مسیر قفل سفارش معتبر نیست.');
    }
    clearstatcache(true, $path);
    $before = @lstat($path);
    if ($before === false) {
        $handle = @fopen($path, 'x+b');
        if (!is_resource($handle)) {
            clearstatcache(true, $path);
            $before = @lstat($path);
            if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000) || is_link($path)) {
                throw new RuntimeException('ساخت قفل سفارش ممکن نشد.');
            }
            $handle = @fopen($path, 'r+b');
        }
    } else {
        if (($before['mode'] & 0170000) !== 0100000) {
            throw new RuntimeException('فایل قفل سفارش باید فایل عادی باشد.');
        }
        $handle = @fopen($path, 'r+b');
    }
    if (!is_resource($handle)) {
        throw new RuntimeException('بازکردن قفل سفارش ممکن نشد.');
    }
    try {
        $opened = @fstat($handle);
        $after = @lstat($path);
        if (!is_array($opened) || !is_array($after)
            || (($opened['mode'] & 0170000) !== 0100000)
            || (($after['mode'] & 0170000) !== 0100000)
            || (int) $opened['dev'] !== (int) $after['dev']
            || (int) $opened['ino'] !== (int) $after['ino']
            || is_link($path)) {
            throw new RuntimeException('هویت فایل قفل سفارش معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            if (!@chmod($path, 0600)) {
                throw new RuntimeException('مجوز قفل سفارش تنظیم نشد.');
            }
            $verified = @fstat($handle);
            $entry = @lstat($path);
            if (!is_array($verified) || !is_array($entry)
                || (($verified['mode'] & 0777) !== 0600)
                || (int) $verified['dev'] !== (int) $entry['dev']
                || (int) $verified['ino'] !== (int) $entry['ino']) {
                throw new RuntimeException('مجوز یا هویت قفل سفارش تأیید نشد.');
            }
        }
        return $handle;
    } catch (Throwable $exception) {
        fclose($handle);
        throw $exception;
    }
}

function cms_order_chatgpt_module_valid(string $module): bool
{
    return preg_match('/\\A[a-z][a-z0-9_]{1,47}\\z/D', $module) === 1;
}

function cms_order_chatgpt_id_valid(string $id): bool
{
    return preg_match('/\\A[a-zA-Z0-9][a-zA-Z0-9-]{5,95}\\z/D', $id) === 1;
}

function cms_order_chatgpt_remote_directory(string $module, string $kind): string
{
    if (!cms_order_chatgpt_module_valid($module) || !in_array($kind, ['orders', 'status', 'deliveries', 'shared'], true)) {
        throw new InvalidArgumentException('مسیر سفارش ChatGPT معتبر نیست.');
    }
    return cms_order_chatgpt_remote_root() . '/' . $module . '/' . $kind;
}

function cms_order_chatgpt_local_path(string $kind, string $module, string $id): string
{
    if (!in_array($kind, ['orders', 'deliveries'], true) || !cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($id)) {
        throw new InvalidArgumentException('شناسه یا مسیر سفارش معتبر نیست.');
    }
    return cms_order_chatgpt_private_root() . '/' . $kind . '/' . $module . '/' . $id . '.json';
}

function cms_order_chatgpt_json_write(string $path, array $data): void
{
    $directory = dirname($path);
    if (is_link($directory) || is_link($path)) {
        throw new RuntimeException('مسیر فایل سفارش معتبر نیست.');
    }
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت پوشه فایل سفارش ممکن نشد.');
    }
    if (PHP_OS_FAMILY !== 'Windows') @chmod($directory, 0700);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    if (strlen($json) > CMS_ORDER_CHATGPT_MAX_BYTES) {
        throw new RuntimeException('حجم فایل سفارش از حد مجاز بیشتر است.');
    }
    $temporary = $path . '.tmp.' . bin2hex(random_bytes(12));
    $handle = @fopen($temporary, 'x+b');
    if (!is_resource($handle)) {
        throw new RuntimeException('فایل موقت سفارش ساخته نشد.');
    }
    try {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) {
            throw new RuntimeException('مجوز فایل موقت سفارش تنظیم نشد.');
        }
        $length = strlen($json);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($handle, substr($json, $offset));
            if (!is_int($written) || $written < 1) throw new RuntimeException('نوشتن فایل سفارش کامل نشد.');
            $offset += $written;
        }
        if (!fflush($handle) || (function_exists('fsync') && !@fsync($handle))) {
            throw new RuntimeException('همگام‌سازی فایل سفارش ناموفق بود.');
        }
    } catch (Throwable $exception) {
        fclose($handle);
        @unlink($temporary);
        throw $exception;
    }
    fclose($handle);
    if (!@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('ثبت نهایی فایل سفارش ناموفق بود.');
    }
    if (PHP_OS_FAMILY !== 'Windows') @chmod($path, 0600);
}

function cms_order_chatgpt_json_read(string $path): array
{
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new RuntimeException('فایل سفارش پیدا نشد یا قابل خواندن نیست.');
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) throw new RuntimeException('بازکردن فایل سفارش ممکن نشد.');
    try {
        $opened = @fstat($handle);
        $entry = @lstat($path);
        if (!is_array($opened) || !is_array($entry)
            || (($opened['mode'] & 0170000) !== 0100000)
            || (int) $opened['size'] < 2 || (int) $opened['size'] > CMS_ORDER_CHATGPT_MAX_BYTES
            || (int) $opened['dev'] !== (int) $entry['dev']
            || (int) $opened['ino'] !== (int) $entry['ino']
            || is_link($path)) {
            throw new RuntimeException('ساختار یا اندازه فایل سفارش معتبر نیست.');
        }
        $raw = stream_get_contents($handle, CMS_ORDER_CHATGPT_MAX_BYTES + 1);
        $after = @fstat($handle);
        $entryAfter = @lstat($path);
        if (!is_string($raw) || strlen($raw) !== (int) $opened['size']
            || !is_array($after) || !is_array($entryAfter)
            || (int) $after['ino'] !== (int) $opened['ino']
            || (int) $entryAfter['ino'] !== (int) $opened['ino']
            || (int) $after['size'] !== (int) $opened['size']
            || is_link($path)) {
            throw new RuntimeException('فایل سفارش هنگام خواندن تغییر کرده است.');
        }
    } finally {
        fclose($handle);
    }
    $data = json_decode($raw, true, 64);
    if (!is_array($data) || array_is_list($data)) {
        throw new RuntimeException('ساختار فایل سفارش معتبر نیست.');
    }
    return $data;
}

function cms_order_chatgpt_github_write(string $path, array $data, string $message): array
{
    $existing = cms_github_workspace_request('GET', $path);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    if (strlen($json) > CMS_ORDER_CHATGPT_MAX_BYTES) {
        throw new RuntimeException('حجم سفارش از حد مجاز GitHub بیشتر است.');
    }
    $payload = ['message' => $message, 'content' => base64_encode($json)];
    if (isset($existing['sha']) && is_string($existing['sha'])) {
        $payload['sha'] = $existing['sha'];
    }
    return cms_github_workspace_request('PUT', $path, $payload);
}

function cms_order_chatgpt_github_read_if_exists(string $path): ?array
{
    $response = cms_github_workspace_request('GET', $path);
    if ($response === []) return null;
    if (!isset($response['content']) || !is_string($response['content'])) {
        throw new RuntimeException('فایل سفارش در GitHub قابل خواندن نیست.');
    }
    $raw = base64_decode(str_replace("\n", '', $response['content']), true);
    if (!is_string($raw) || strlen($raw) > CMS_ORDER_CHATGPT_MAX_BYTES) {
        throw new RuntimeException('محتوای فایل GitHub معتبر نیست.');
    }
    $data = json_decode($raw, true, 64);
    if (!is_array($data) || array_is_list($data)) {
        throw new RuntimeException('ساختار فایل GitHub معتبر نیست.');
    }
    return $data;
}

function cms_order_chatgpt_github_read(string $path): array
{
    $data = cms_order_chatgpt_github_read_if_exists($path);
    if (!is_array($data)) throw new RuntimeException('فایل سفارش در GitHub پیدا نشد.');
    return $data;
}

function cms_order_chatgpt_submit(string $module, string $orderId, array $package, array $task = []): array
{
    cms_order_chatgpt_storage_bootstrap();
    if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) {
        throw new InvalidArgumentException('شناسه ماژول یا سفارش معتبر نیست.');
    }
    $lockPath = cms_order_chatgpt_private_root() . '/locks/' . $module . '-' . $orderId . '.lock';
    $lock = cms_order_chatgpt_open_submit_lock($lockPath);
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('این سفارش هم‌اکنون در حال ارسال یا بازیابی است؛ کمی بعد دوباره تلاش کنید.');
        }
        return cms_order_chatgpt_submit_unlocked($module, $orderId, $package, $task);
    } finally {
        if (is_resource($lock)) {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function cms_order_chatgpt_submit_unlocked(string $module, string $orderId, array $package, array $task = []): array
{
    cms_order_chatgpt_storage_bootstrap();
    if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) {
        throw new InvalidArgumentException('شناسه ماژول یا سفارش معتبر نیست.');
    }
    $packageModule = (string) ($package['module'] ?? '');
    $packageId = (string) ($package['order_id'] ?? $package['request_id'] ?? '');
    if ($packageModule !== $module || $packageId !== $orderId) {
        throw new InvalidArgumentException('شناسه سفارش با بسته ورودی مطابقت ندارد.');
    }
    $remotePath = cms_order_chatgpt_remote_directory($module, 'orders') . '/' . $orderId . '.json';
    $localPath = cms_order_chatgpt_local_path('orders', $module, $orderId);
    if (is_file($localPath) || is_link($localPath)) {
        $existingLocal = cms_order_chatgpt_json_read($localPath);
        if (($existingLocal['module'] ?? '') !== $module || ($existingLocal['order_id'] ?? '') !== $orderId) {
            throw new RuntimeException('شناسه سفارش محلی از قبل برای سفارش دیگری استفاده شده است.');
        }
        $existingStatus = (string) ($existingLocal['status'] ?? '');
        if (!in_array($existingStatus, ['sending', 'send_failed'], true)) {
            // An accepted order must never be reset to pending by a duplicate submit.
            return $existingLocal;
        }
        $existingRemote = cms_order_chatgpt_github_read_if_exists($remotePath);
        if (is_array($existingRemote)) {
            if (($existingRemote['module'] ?? '') !== $module
                || (string) ($existingRemote['order_id'] ?? '') !== $orderId
                || ($existingRemote['order_system'] ?? '') !== 'kaveh-order-chatgpt') {
                throw new RuntimeException('سفارش موجود در GitHub با شناسه و مالکیت مورد انتظار مطابقت ندارد.');
            }
            // GitHub already accepted this exact order ID; reconcile local state without rewriting the remote queue.
            $remoteQueueStatus = (string) ($existingRemote['queue_status'] ?? 'pending');
            if (!in_array($remoteQueueStatus, ['pending', 'processing', 'completed'], true)) {
                throw new RuntimeException('وضعیت صف سفارش موجود در GitHub معتبر نیست.');
            }
            $existingLocal['status'] = $remoteQueueStatus;
            $existingLocal['updated_at'] = gmdate(DATE_ATOM);
            cms_order_chatgpt_json_write($localPath, $existingLocal);
            return $existingLocal;
        }
    }
    $package['schema_version'] = (int) ($package['schema_version'] ?? CMS_ORDER_CHATGPT_SCHEMA);
    $package['order_system'] = 'kaveh-order-chatgpt';
    $package['order_id'] = $orderId;
    if (!is_string($package['status'] ?? null) || trim((string) $package['status']) === '') $package['status'] = 'pending';
    $package['queue_status'] = 'pending';
    $package['task'] = [
        'title' => is_string($task['title'] ?? null) ? $task['title'] : ('سفارش ' . $module),
        'instructions' => is_string($task['instructions'] ?? null) ? $task['instructions'] : '',
    ];
    $package['expected_delivery_path'] = cms_order_chatgpt_remote_directory($module, 'deliveries') . '/' . $orderId . '.json';
    $package['status_path'] = cms_order_chatgpt_remote_directory($module, 'status') . '/' . $orderId . '.json';
    $package['order_path'] = $remotePath;
    $local = [
        'schema_version' => CMS_ORDER_CHATGPT_SCHEMA,
        'module' => $module,
        'order_id' => $orderId,
        'status' => 'sending',
        'created_at' => (string) ($package['created_at'] ?? gmdate(DATE_ATOM)),
        'updated_at' => gmdate(DATE_ATOM),
        'order_path' => $remotePath,
        'delivery_path' => $package['expected_delivery_path'],
        'task_title' => $package['task']['title'],
        'source_package_type' => (string) ($package['package_type'] ?? ''),
        'quantity' => max(1, (int) ($package['quantity'] ?? 1)),
    ];
    cms_order_chatgpt_json_write($localPath, $local);
    try {
        $remote = cms_order_chatgpt_github_write($remotePath, $package, 'Create Kaveh ChatGPT order ' . $module . ' ' . $orderId);
        $local['status'] = 'pending';
        $local['updated_at'] = gmdate(DATE_ATOM);
        $local['github_commit'] = (string) ($remote['commit']['sha'] ?? '');
        cms_order_chatgpt_json_write($localPath, $local);
        return $local;
    } catch (Throwable $exception) {
        $local['status'] = 'send_failed';
        $local['error'] = substr($exception->getMessage(), 0, 2000);
        $local['failed_at'] = gmdate(DATE_ATOM);
        try {
            cms_order_chatgpt_json_write($localPath, $local);
        } catch (Throwable $writeError) {
            error_log('ChatGPT order local failure state could not be saved: ' . get_class($writeError));
        }
        throw $exception;
    }
}

/**
 * Save a ChatGPT order to the private local outbox without contacting GitHub.
 * The central CLI worker publishes it asynchronously.
 */
function cms_order_chatgpt_queue_local(string $module, string $orderId, array $package, array $task = []): array
{
    cms_order_chatgpt_storage_bootstrap();
    if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) {
        throw new InvalidArgumentException('شناسه ماژول یا سفارش معتبر نیست.');
    }
    $lock = cms_order_chatgpt_open_submit_lock(cms_order_chatgpt_private_root() . '/locks/' . $module . '-' . $orderId . '.lock');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('این سفارش هم‌اکنون در حال ثبت یا ارسال است؛ کمی بعد دوباره تلاش کنید.');
        }
        return cms_order_chatgpt_queue_local_unlocked($module, $orderId, $package, $task);
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_order_chatgpt_queue_local_unlocked(string $module, string $orderId, array $package, array $task = []): array
{
    cms_order_chatgpt_storage_bootstrap();
    if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) {
        throw new InvalidArgumentException('شناسه ماژول یا سفارش معتبر نیست.');
    }
    if (($package['module'] ?? null) !== $module
        || (string) ($package['order_id'] ?? $package['request_id'] ?? '') !== $orderId) {
        throw new InvalidArgumentException('شناسه سفارش با بسته ورودی مطابقت ندارد.');
    }
    $remotePath = cms_order_chatgpt_remote_directory($module, 'orders') . '/' . $orderId . '.json';
    $package['schema_version'] = (int) ($package['schema_version'] ?? CMS_ORDER_CHATGPT_SCHEMA);
    $package['order_system'] = 'kaveh-order-chatgpt';
    $package['order_id'] = $orderId;
    if (!is_string($package['status'] ?? null) || trim((string) $package['status']) === '') $package['status'] = 'pending';
    $package['queue_status'] = 'pending';
    $package['task'] = [
        'title' => is_string($task['title'] ?? null) ? $task['title'] : ('سفارش ' . $module),
        'instructions' => is_string($task['instructions'] ?? null) ? $task['instructions'] : '',
    ];
    $package['expected_delivery_path'] = cms_order_chatgpt_remote_directory($module, 'deliveries') . '/' . $orderId . '.json';
    $package['status_path'] = cms_order_chatgpt_remote_directory($module, 'status') . '/' . $orderId . '.json';
    $package['order_path'] = $remotePath;
    $localPath = cms_order_chatgpt_local_path('orders', $module, $orderId);
    if (is_file($localPath)) {
        $existing = cms_order_chatgpt_json_read($localPath);
        if (($existing['module'] ?? '') === $module && ($existing['order_id'] ?? '') === $orderId) return $existing;
        throw new RuntimeException('شناسه سفارش محلی از قبل استفاده شده است.');
    }
    $outboxDirectory = cms_order_chatgpt_private_root() . '/outbox/' . $module;
    if (is_link(dirname($outboxDirectory)) || is_link($outboxDirectory)) {
        throw new RuntimeException('مسیر صف ارسال سفارش امن نیست.');
    }
    if (!is_dir($outboxDirectory) && !@mkdir($outboxDirectory, 0700, true) && !is_dir($outboxDirectory)) {
        throw new RuntimeException('ساخت صف ارسال سفارش ممکن نشد.');
    }
    $outboxPath = $outboxDirectory . DIRECTORY_SEPARATOR . $orderId . '.json';
    cms_order_chatgpt_json_write($outboxPath, $package);
    $local = [
        'schema_version' => CMS_ORDER_CHATGPT_SCHEMA,
        'module' => $module,
        'order_id' => $orderId,
        'status' => 'queued',
        'created_at' => (string) ($package['created_at'] ?? gmdate(DATE_ATOM)),
        'updated_at' => gmdate(DATE_ATOM),
        'order_path' => $remotePath,
        'delivery_path' => $package['expected_delivery_path'],
        'task_title' => $package['task']['title'],
        'source_package_type' => (string) ($package['package_type'] ?? ''),
        'quantity' => max(1, (int) ($package['quantity'] ?? 1)),
        'local_outbox' => true,
        'send_attempts' => 0,
    ];
    cms_order_chatgpt_json_write($localPath, $local);
    return $local;
}

/** Publish a bounded batch of locally queued orders from the central worker. */
function cms_order_chatgpt_publish_queued(int $limit = 50, ?array $onlyOrderKeys = null): array
{
    if ($limit < 1 || $limit > 200) throw new InvalidArgumentException('محدوده ارسال صف سفارش معتبر نیست.');
    $published = [];
    $failed = [];
    $failedKeys = [];
    foreach (cms_order_chatgpt_local_orders() as $local) {
        if (count($published) + count($failed) >= $limit) break;
        if (($local['status'] ?? '') !== 'queued' || empty($local['local_outbox'])) continue;
        $sendAttempts = max(0, (int) ($local['send_attempts'] ?? 0));
        if ($sendAttempts > 0) {
            $lastAttempt = strtotime((string) ($local['updated_at'] ?? ''));
            $delay = min(1800, 120 * (2 ** min(4, $sendAttempts - 1)));
            if ($lastAttempt !== false && time() < $lastAttempt + $delay) continue;
        }
        $module = (string) ($local['module'] ?? '');
        $orderId = (string) ($local['order_id'] ?? '');
        if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) continue;
        $orderKey = $module . '/' . $orderId;
        if ($onlyOrderKeys !== null && !in_array($orderKey, $onlyOrderKeys, true)) continue;
        $outboxPath = cms_order_chatgpt_private_root() . '/outbox/' . $module . '/' . $orderId . '.json';
        $publishLock = null;
        $publishLockHeld = false;
        try {
            $publishLock = cms_order_chatgpt_open_submit_lock(cms_order_chatgpt_private_root() . '/locks/' . $module . '-' . $orderId . '.lock');
            if (!flock($publishLock, LOCK_EX | LOCK_NB)) {
                fclose($publishLock);
                $publishLock = null;
                continue;
            }
<?php
declare(strict_types=1);

/**
 * Shared order and delivery contract for all Kaveh modules.
 * Remote files live in akampack/order-chatgpt; local state stays outside
 * the document root in CMS_PRIVATE_PATH/order-chatgpt.
 */
require_once __DIR__ . '/github.php';

const CMS_ORDER_CHATGPT_SCHEMA = 1;
const CMS_ORDER_CHATGPT_MAX_BYTES = 12582912;

function cms_order_chatgpt_remote_root(): string
{
    return 'akampack/order-chatgpt';
}

function cms_order_chatgpt_private_root(): string
{
    if (!defined('CMS_PRIVATE_PATH')) {
        throw new RuntimeException('فضای خصوصی سفارش‌ها در دسترس نیست.');
    }
    return CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'order-chatgpt';
}

function cms_order_chatgpt_storage_bootstrap(): void
{
    $private = (string) CMS_PRIVATE_PATH;
    if (is_link($private) || !is_dir($private) || realpath($private) === false) {
        throw new RuntimeException('مسیر فضای خصوصی سفارش‌ها معتبر نیست.');
    }
    $root = cms_order_chatgpt_private_root();
    foreach ([$root, $root . '/orders', $root . '/deliveries', $root . '/artifacts', $root . '/logs', $root . '/outbox', $root . '/events', $root . '/events/content', $root . '/locks'] as $directory) {
        if (is_link($directory)) {
            throw new RuntimeException('مسیر ذخیره سفارش‌ها امن نیست.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('ساخت فضای خصوصی سفارش‌ها ممکن نشد.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($directory, 0700)) {
            throw new RuntimeException('محدودکردن دسترسی فضای سفارش‌ها ممکن نشد.');
        }
    }
    $rootReal = realpath($root);
    $privateReal = realpath($private);
    if ($rootReal === false || $privateReal === false || !str_starts_with($rootReal, rtrim($privateReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('فضای خصوصی سفارش‌ها خارج از مسیر مجاز قرار دارد.');
    }
    $documentRootRaw = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
    $documentRoot = $documentRootRaw !== '' ? realpath($documentRootRaw) : false;
    if ($documentRoot !== false && ($rootReal === $documentRoot || str_starts_with($rootReal, rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
        throw new RuntimeException('اطلاعات سفارش باید خارج از DocumentRoot ذخیره شوند.');
    }
}

/**
 * Open a private per-order lock. The caller must hold it across the complete
 * local/remote submission and reconciliation sequence.
 */
function cms_order_chatgpt_open_submit_lock(string $path)
{
    $directory = dirname($path);
    if (is_link($directory) || !is_dir($directory) || is_link($path)) {
        throw new RuntimeException('مسیر قفل سفارش معتبر نیست.');
    }
    clearstatcache(true, $path);
    $before = @lstat($path);
    if ($before === false) {
        $handle = @fopen($path, 'x+b');
        if (!is_resource($handle)) {
            clearstatcache(true, $path);
            $before = @lstat($path);
            if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000) || is_link($path)) {
                throw new RuntimeException('ساخت قفل سفارش ممکن نشد.');
            }
            $handle = @fopen($path, 'r+b');
        }
    } else {
        if (($before['mode'] & 0170000) !== 0100000) {
            throw new RuntimeException('فایل قفل سفارش باید فایل عادی باشد.');
        }
        $handle = @fopen($path, 'r+b');
    }
    if (!is_resource($handle)) {
        throw new RuntimeException('بازکردن قفل سفارش ممکن نشد.');
    }
    try {
        $opened = @fstat($handle);
        $after = @lstat($path);
        if (!is_array($opened) || !is_array($after)
            || (($opened['mode'] & 0170000) !== 0100000)
            || (($after['mode'] & 0170000) !== 0100000)
            || (int) $opened['dev'] !== (int) $after['dev']
            || (int) $opened['ino'] !== (int) $after['ino']
            || is_link($path)) {
            throw new RuntimeException('هویت فایل قفل سفارش معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            if (!@chmod($path, 0600)) {
                throw new RuntimeException('مجوز قفل سفارش تنظیم نشد.');
            }
            $verified = @fstat($handle);
            $entry = @lstat($path);
            if (!is_array($verified) || !is_array($entry)
                || (($verified['mode'] & 0777) !== 0600)
                || (int) $verified['dev'] !== (int) $entry['dev']
                || (int) $verified['ino'] !== (int) $entry['ino']) {
                throw new RuntimeException('مجوز یا هویت قفل سفارش تأیید نشد.');
            }
        }
        return $handle;
    } catch (Throwable $exception) {
        fclose($handle);
        throw $exception;
    }
}

function cms_order_chatgpt_module_valid(string $module): bool
{
    return preg_match('/\\A[a-z][a-z0-9_]{1,47}\\z/D', $module) === 1;
}

function cms_order_chatgpt_id_valid(string $id): bool
{
    return preg_match('/\\A[a-zA-Z0-9][a-zA-Z0-9-]{5,95}\\z/D', $id) === 1;
}

function cms_order_chatgpt_remote_directory(string $module, string $kind): string
{
    if (!cms_order_chatgpt_module_valid($module) || !in_array($kind, ['orders', 'status', 'deliveries', 'shared'], true)) {
        throw new InvalidArgumentException('مسیر سفارش ChatGPT معتبر نیست.');
    }
    return cms_order_chatgpt_remote_root() . '/' . $module . '/' . $kind;
}

function cms_order_chatgpt_local_path(string $kind, string $module, string $id): string
{
    if (!in_array($kind, ['orders', 'deliveries'], true) || !cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($id)) {
        throw new InvalidArgumentException('شناسه یا مسیر سفارش معتبر نیست.');
    }
    return cms_order_chatgpt_private_root() . '/' . $kind . '/' . $module . '/' . $id . '.json';
}

function cms_order_chatgpt_json_write(string $path, array $data): void
{
    $directory = dirname($path);
    if (is_link($directory) || is_link($path)) {
        throw new RuntimeException('مسیر فایل سفارش معتبر نیست.');
    }
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت پوشه فایل سفارش ممکن نشد.');
    }
    if (PHP_OS_FAMILY !== 'Windows') @chmod($directory, 0700);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    if (strlen($json) > CMS_ORDER_CHATGPT_MAX_BYTES) {
        throw new RuntimeException('حجم فایل سفارش از حد مجاز بیشتر است.');
    }
    $temporary = $path . '.tmp.' . bin2hex(random_bytes(12));
    $handle = @fopen($temporary, 'x+b');
    if (!is_resource($handle)) {
        throw new RuntimeException('فایل موقت سفارش ساخته نشد.');
    }
    try {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) {
            throw new RuntimeException('مجوز فایل موقت سفارش تنظیم نشد.');
        }
        $length = strlen($json);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($handle, substr($json, $offset));
            if (!is_int($written) || $written < 1) throw new RuntimeException('نوشتن فایل سفارش کامل نشد.');
            $offset += $written;
        }
        if (!fflush($handle) || (function_exists('fsync') && !@fsync($handle))) {
            throw new RuntimeException('همگام‌سازی فایل سفارش ناموفق بود.');
        }
    } catch (Throwable $exception) {
        fclose($handle);
        @unlink($temporary);
        throw $exception;
    }
    fclose($handle);
    if (!@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('ثبت نهایی فایل سفارش ناموفق بود.');
    }
    if (PHP_OS_FAMILY !== 'Windows') @chmod($path, 0600);
}

function cms_order_chatgpt_json_read(string $path): array
{
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new RuntimeException('فایل سفارش پیدا نشد یا قابل خواندن نیست.');
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) throw new RuntimeException('بازکردن فایل سفارش ممکن نشد.');
    try {
        $opened = @fstat($handle);
        $entry = @lstat($path);
        if (!is_array($opened) || !is_array($entry)
            || (($opened['mode'] & 0170000) !== 0100000)
            || (int) $opened['size'] < 2 || (int) $opened['size'] > CMS_ORDER_CHATGPT_MAX_BYTES
            || (int) $opened['dev'] !== (int) $entry['dev']
            || (int) $opened['ino'] !== (int) $entry['ino']
            || is_link($path)) {
            throw new RuntimeException('ساختار یا اندازه فایل سفارش معتبر نیست.');
        }
        $raw = stream_get_contents($handle, CMS_ORDER_CHATGPT_MAX_BYTES + 1);
        $after = @fstat($handle);
        $entryAfter = @lstat($path);
        if (!is_string($raw) || strlen($raw) !== (int) $opened['size']
            || !is_array($after) || !is_array($entryAfter)
            || (int) $after['ino'] !== (int) $opened['ino']
            || (int) $entryAfter['ino'] !== (int) $opened['ino']
            || (int) $after['size'] !== (int) $opened['size']
            || is_link($path)) {
            throw new RuntimeException('فایل سفارش هنگام خواندن تغییر کرده است.');
        }
    } finally {
        fclose($handle);
    }
    $data = json_decode($raw, true, 64);
    if (!is_array($data) || array_is_list($data)) {
        throw new RuntimeException('ساختار فایل سفارش معتبر نیست.');
    }
    return $data;
}

function cms_order_chatgpt_github_write(string $path, array $data, string $message): array
{
    $existing = cms_github_workspace_request('GET', $path);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    if (strlen($json) > CMS_ORDER_CHATGPT_MAX_BYTES) {
        throw new RuntimeException('حجم سفارش از حد مجاز GitHub بیشتر است.');
    }
    $payload = ['message' => $message, 'content' => base64_encode($json)];
    if (isset($existing['sha']) && is_string($existing['sha'])) {
        $payload['sha'] = $existing['sha'];
    }
    return cms_github_workspace_request('PUT', $path, $payload);
}

function cms_order_chatgpt_github_read_if_exists(string $path): ?array
{
    $response = cms_github_workspace_request('GET', $path);
    if ($response === []) return null;
    if (!isset($response['content']) || !is_string($response['content'])) {
        throw new RuntimeException('فایل سفارش در GitHub قابل خواندن نیست.');
    }
    $raw = base64_decode(str_replace("\n", '', $response['content']), true);
    if (!is_string($raw) || strlen($raw) > CMS_ORDER_CHATGPT_MAX_BYTES) {
        throw new RuntimeException('محتوای فایل GitHub معتبر نیست.');
    }
    $data = json_decode($raw, true, 64);
    if (!is_array($data) || array_is_list($data)) {
        throw new RuntimeException('ساختار فایل GitHub معتبر نیست.');
    }
    return $data;
}

function cms_order_chatgpt_github_read(string $path): array
{
    $data = cms_order_chatgpt_github_read_if_exists($path);
    if (!is_array($data)) throw new RuntimeException('فایل سفارش در GitHub پیدا نشد.');
    return $data;
}

function cms_order_chatgpt_submit(string $module, string $orderId, array $package, array $task = []): array
{
    cms_order_chatgpt_storage_bootstrap();
    if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) {
        throw new InvalidArgumentException('شناسه ماژول یا سفارش معتبر نیست.');
    }
    $lockPath = cms_order_chatgpt_private_root() . '/locks/' . $module . '-' . $orderId . '.lock';
    $lock = cms_order_chatgpt_open_submit_lock($lockPath);
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('این سفارش هم‌اکنون در حال ارسال یا بازیابی است؛ کمی بعد دوباره تلاش کنید.');
        }
        return cms_order_chatgpt_submit_unlocked($module, $orderId, $package, $task);
    } finally {
        if (is_resource($lock)) {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function cms_order_chatgpt_submit_unlocked(string $module, string $orderId, array $package, array $task = []): array
{
    cms_order_chatgpt_storage_bootstrap();
    if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) {
        throw new InvalidArgumentException('شناسه ماژول یا سفارش معتبر نیست.');
    }
    $packageModule = (string) ($package['module'] ?? '');
    $packageId = (string) ($package['order_id'] ?? $package['request_id'] ?? '');
    if ($packageModule !== $module || $packageId !== $orderId) {
        throw new InvalidArgumentException('شناسه سفارش با بسته ورودی مطابقت ندارد.');
    }
    $remotePath = cms_order_chatgpt_remote_directory($module, 'orders') . '/' . $orderId . '.json';
    $localPath = cms_order_chatgpt_local_path('orders', $module, $orderId);
    if (is_file($localPath) || is_link($localPath)) {
        $existingLocal = cms_order_chatgpt_json_read($localPath);
        if (($existingLocal['module'] ?? '') !== $module || ($existingLocal['order_id'] ?? '') !== $orderId) {
            throw new RuntimeException('شناسه سفارش محلی از قبل برای سفارش دیگری استفاده شده است.');
        }
        $existingStatus = (string) ($existingLocal['status'] ?? '');
        if (!in_array($existingStatus, ['sending', 'send_failed'], true)) {
            // An accepted order must never be reset to pending by a duplicate submit.
            return $existingLocal;
        }
        $existingRemote = cms_order_chatgpt_github_read_if_exists($remotePath);
        if (is_array($existingRemote)) {
            if (($existingRemote['module'] ?? '') !== $module
                || (string) ($existingRemote['order_id'] ?? '') !== $orderId
                || ($existingRemote['order_system'] ?? '') !== 'kaveh-order-chatgpt') {
                throw new RuntimeException('سفارش موجود در GitHub با شناسه و مالکیت مورد انتظار مطابقت ندارد.');
            }
            // GitHub already accepted this exact order ID; reconcile local state without rewriting the remote queue.
            $remoteQueueStatus = (string) ($existingRemote['queue_status'] ?? 'pending');
            if (!in_array($remoteQueueStatus, ['pending', 'processing', 'completed'], true)) {
                throw new RuntimeException('وضعیت صف سفارش موجود در GitHub معتبر نیست.');
            }
            $existingLocal['status'] = $remoteQueueStatus;
            $existingLocal['updated_at'] = gmdate(DATE_ATOM);
            cms_order_chatgpt_json_write($localPath, $existingLocal);
            return $existingLocal;
        }
    }
    $package['schema_version'] = (int) ($package['schema_version'] ?? CMS_ORDER_CHATGPT_SCHEMA);
    $package['order_system'] = 'kaveh-order-chatgpt';
    $package['order_id'] = $orderId;
    if (!is_string($package['status'] ?? null) || trim((string) $package['status']) === '') $package['status'] = 'pending';
    $package['queue_status'] = 'pending';
    $package['task'] = [
        'title' => is_string($task['title'] ?? null) ? $task['title'] : ('سفارش ' . $module),
        'instructions' => is_string($task['instructions'] ?? null) ? $task['instructions'] : '',
    ];
    $package['expected_delivery_path'] = cms_order_chatgpt_remote_directory($module, 'deliveries') . '/' . $orderId . '.json';
    $package['status_path'] = cms_order_chatgpt_remote_directory($module, 'status') . '/' . $orderId . '.json';
    $package['order_path'] = $remotePath;
    $local = [
        'schema_version' => CMS_ORDER_CHATGPT_SCHEMA,
        'module' => $module,
        'order_id' => $orderId,
        'status' => 'sending',
        'created_at' => (string) ($package['created_at'] ?? gmdate(DATE_ATOM)),
        'updated_at' => gmdate(DATE_ATOM),
        'order_path' => $remotePath,
        'delivery_path' => $package['expected_delivery_path'],
        'task_title' => $package['task']['title'],
        'source_package_type' => (string) ($package['package_type'] ?? ''),
        'quantity' => max(1, (int) ($package['quantity'] ?? 1)),
    ];
    cms_order_chatgpt_json_write($localPath, $local);
    try {
        $remote = cms_order_chatgpt_github_write($remotePath, $package, 'Create Kaveh ChatGPT order ' . $module . ' ' . $orderId);
        $local['status'] = 'pending';
        $local['updated_at'] = gmdate(DATE_ATOM);
        $local['github_commit'] = (string) ($remote['commit']['sha'] ?? '');
        cms_order_chatgpt_json_write($localPath, $local);
        return $local;
    } catch (Throwable $exception) {
        $local['status'] = 'send_failed';
        $local['error'] = substr($exception->getMessage(), 0, 2000);
        $local['failed_at'] = gmdate(DATE_ATOM);
        try {
            cms_order_chatgpt_json_write($localPath, $local);
        } catch (Throwable $writeError) {
            error_log('ChatGPT order local failure state could not be saved: ' . get_class($writeError));
        }
        throw $exception;
    }
}

/**
 * Save a ChatGPT order to the private local outbox without contacting GitHub.
 * The central CLI worker publishes it asynchronously.
 */
function cms_order_chatgpt_queue_local(string $module, string $orderId, array $package, array $task = []): array
{
    cms_order_chatgpt_storage_bootstrap();
    if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) {
        throw new InvalidArgumentException('شناسه ماژول یا سفارش معتبر نیست.');
    }
    $lock = cms_order_chatgpt_open_submit_lock(cms_order_chatgpt_private_root() . '/locks/' . $module . '-' . $orderId . '.lock');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('این سفارش هم‌اکنون در حال ثبت یا ارسال است؛ کمی بعد دوباره تلاش کنید.');
        }
        return cms_order_chatgpt_queue_local_unlocked($module, $orderId, $package, $task);
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_order_chatgpt_queue_local_unlocked(string $module, string $orderId, array $package, array $task = []): array
{
    cms_order_chatgpt_storage_bootstrap();
    if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) {
        throw new InvalidArgumentException('شناسه ماژول یا سفارش معتبر نیست.');
    }
    if (($package['module'] ?? null) !== $module
        || (string) ($package['order_id'] ?? $package['request_id'] ?? '') !== $orderId) {
        throw new InvalidArgumentException('شناسه سفارش با بسته ورودی مطابقت ندارد.');
    }
    $remotePath = cms_order_chatgpt_remote_directory($module, 'orders') . '/' . $orderId . '.json';
    $package['schema_version'] = (int) ($package['schema_version'] ?? CMS_ORDER_CHATGPT_SCHEMA);
    $package['order_system'] = 'kaveh-order-chatgpt';
    $package['order_id'] = $orderId;
    if (!is_string($package['status'] ?? null) || trim((string) $package['status']) === '') $package['status'] = 'pending';
    $package['queue_status'] = 'pending';
    $package['task'] = [
        'title' => is_string($task['title'] ?? null) ? $task['title'] : ('سفارش ' . $module),
        'instructions' => is_string($task['instructions'] ?? null) ? $task['instructions'] : '',
    ];
    $package['expected_delivery_path'] = cms_order_chatgpt_remote_directory($module, 'deliveries') . '/' . $orderId . '.json';
    $package['status_path'] = cms_order_chatgpt_remote_directory($module, 'status') . '/' . $orderId . '.json';
    $package['order_path'] = $remotePath;
    $localPath = cms_order_chatgpt_local_path('orders', $module, $orderId);
    if (is_file($localPath)) {
        $existing = cms_order_chatgpt_json_read($localPath);
        if (($existing['module'] ?? '') === $module && ($existing['order_id'] ?? '') === $orderId) return $existing;
        throw new RuntimeException('شناسه سفارش محلی از قبل استفاده شده است.');
    }
    $outboxDirectory = cms_order_chatgpt_private_root() . '/outbox/' . $module;
    if (is_link(dirname($outboxDirectory)) || is_link($outboxDirectory)) {
        throw new RuntimeException('مسیر صف ارسال سفارش امن نیست.');
    }
    if (!is_dir($outboxDirectory) && !@mkdir($outboxDirectory, 0700, true) && !is_dir($outboxDirectory)) {
        throw new RuntimeException('ساخت صف ارسال سفارش ممکن نشد.');
    }
    $outboxPath = $outboxDirectory . DIRECTORY_SEPARATOR . $orderId . '.json';
    cms_order_chatgpt_json_write($outboxPath, $package);
    $local = [
        'schema_version' => CMS_ORDER_CHATGPT_SCHEMA,
        'module' => $module,
        'order_id' => $orderId,
        'status' => 'queued',
        'created_at' => (string) ($package['created_at'] ?? gmdate(DATE_ATOM)),
        'updated_at' => gmdate(DATE_ATOM),
        'order_path' => $remotePath,
        'delivery_path' => $package['expected_delivery_path'],
        'task_title' => $package['task']['title'],
        'source_package_type' => (string) ($package['package_type'] ?? ''),
        'quantity' => max(1, (int) ($package['quantity'] ?? 1)),
        'local_outbox' => true,
        'send_attempts' => 0,
    ];
    cms_order_chatgpt_json_write($localPath, $local);
    return $local;
}

/** Publish a bounded batch of locally queued orders from the central worker. */
function cms_order_chatgpt_publish_queued(int $limit = 50, ?array $onlyOrderKeys = null): array
{
    if ($limit < 1 || $limit > 200) throw new InvalidArgumentException('محدوده ارسال صف سفارش معتبر نیست.');
    $published = [];
    $failed = [];
    $failedKeys = [];
    foreach (cms_order_chatgpt_local_orders() as $local) {
        if (count($published) + count($failed) >= $limit) break;
        if (($local['status'] ?? '') !== 'queued' || empty($local['local_outbox'])) continue;
        $sendAttempts = max(0, (int) ($local['send_attempts'] ?? 0));
        if ($sendAttempts > 0) {
            $lastAttempt = strtotime((string) ($local['updated_at'] ?? ''));
            $delay = min(1800, 120 * (2 ** min(4, $sendAttempts - 1)));
            if ($lastAttempt !== false && time() < $lastAttempt + $delay) continue;
        }
        $module = (string) ($local['module'] ?? '');
        $orderId = (string) ($local['order_id'] ?? '');
        if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) continue;
        $orderKey = $module . '/' . $orderId;
        if ($onlyOrderKeys !== null && !in_array($orderKey, $onlyOrderKeys, true)) continue;
        $outboxPath = cms_order_chatgpt_private_root() . '/outbox/' . $module . '/' . $orderId . '.json';
        $publishLock = null;
        $publishLockHeld = false;
        try {
            $publishLock = cms_order_chatgpt_open_submit_lock(cms_order_chatgpt_private_root() . '/locks/' . $module . '-' . $orderId . '.lock');
            if (!flock($publishLock, LOCK_EX | LOCK_NB)) {
                fclose($publishLock);
                $publishLock = null;
                continue;
            }
            $publishLockHeld = true;
            $localPath = cms_order_chatgpt_local_path('orders', $module, $orderId);
            // Re-read immediately before publishing: slot reconciliation may have
            // superseded this order after the worker built its initial queue snapshot.
            $current = cms_order_chatgpt_json_read($localPath);
            if (($current['status'] ?? '') !== 'queued' || empty($current['local_outbox'])) {
                continue;
            }
            $package = cms_order_chatgpt_json_read($outboxPath);
            if (($package['module'] ?? '') !== $module || ($package['order_id'] ?? '') !== $orderId
                || ($package['order_path'] ?? '') !== cms_order_chatgpt_remote_directory($module, 'orders') . '/' . $orderId . '.json') {
                throw new RuntimeException('بسته صف محلی با شناسه سفارش مطابقت ندارد.');
            }
            $remote = cms_order_chatgpt_github_write(
                (string) $package['order_path'],
                $package,
                'Create Kaveh ChatGPT order ' . $module . ' ' . $orderId
            );
            $fresh = cms_order_chatgpt_json_read($localPath);
            // Never resurrect an order that was superseded while the GitHub request
            // was in flight. Its remote copy, if already created, is left for audit.
            if (($fresh['status'] ?? '') === 'superseded') {
                if (is_file($outboxPath) && !is_link($outboxPath)) @unlink($outboxPath);
                continue;
            }
            $fresh['status'] = 'pending';
            $fresh['quantity'] = max(1, (int) ($package['quantity'] ?? $fresh['quantity'] ?? 1));
            $fresh['updated_at'] = gmdate(DATE_ATOM);
            $fresh['github_commit'] = (string) ($remote['commit']['sha'] ?? '');
            unset($fresh['send_error'], $fresh['local_outbox']);
            cms_order_chatgpt_json_write($localPath, $fresh);
            if (is_file($outboxPath) && !is_link($outboxPath)) @unlink($outboxPath);
            $published[] = $orderId;
        } catch (Throwable $exception) {
            $localPath = cms_order_chatgpt_local_path('orders', $module, $orderId);
            try {
                $fresh = cms_order_chatgpt_json_read($localPath);
                if (($fresh['status'] ?? '') !== 'superseded') {
                    $fresh['send_attempts'] = min(255, (int) ($fresh['send_attempts'] ?? 0) + 1);
                    $fresh['send_error'] = substr($exception->getMessage(), 0, 1500);
                    $fresh['updated_at'] = gmdate(DATE_ATOM);
                    if ($fresh['send_attempts'] >= 10) $fresh['status'] = 'send_failed';
                    if ($publishLockHeld) {
                        cms_order_chatgpt_update_local_order_unlocked($module, $orderId, [
                            'status' => ($fresh['status'] ?? '') === 'superseded' ? 'superseded' : (($fresh['send_attempts'] ?? 0) >= 10 ? 'send_failed' : 'queued'),
                            'send_attempts' => $fresh['send_attempts'] ?? 0,
                            'send_error' => $fresh['send_error'] ?? '',
                        ]);
                    } else {
                        cms_order_chatgpt_update_local_order($module, $orderId, [
                            'status' => ($fresh['status'] ?? '') === 'superseded' ? 'superseded' : (($fresh['send_attempts'] ?? 0) >= 10 ? 'send_failed' : 'queued'),
                            'send_attempts' => $fresh['send_attempts'] ?? 0,
                            'send_error' => $fresh['send_error'] ?? '',
                        ]);
                    }
                }
            } catch (Throwable $writeError) {
                error_log('Queued ChatGPT order failure state could not be saved: ' . get_class($writeError));
            }
            $failed[] = $orderId;
            $failedKeys[] = $orderKey;
        } finally {
            if (is_resource($publishLock)) {
                @flock($publishLock, LOCK_UN);
                fclose($publishLock);
            }
        }
    }
    return ['published' => $published, 'failed' => $failed, 'failed_keys' => $failedKeys];
}

/**
 * Retry every locally queued order that previously exhausted its GitHub send attempts.
 * Only these transport failures are retried; ChatGPT task failures remain untouched.
 */
function cms_order_chatgpt_retry_failed_sends(int $limit = 200): array
{
    if ($limit < 1 || $limit > 200) throw new InvalidArgumentException('محدوده تلاش مجدد معتبر نیست.');
    $eligible = [];
    foreach (cms_order_chatgpt_local_orders() as $local) {
        if (count($eligible) >= $limit) break;
        if (($local['status'] ?? '') !== 'send_failed' || empty($local['local_outbox'])) continue;
        $module = (string) ($local['module'] ?? '');
        $orderId = (string) ($local['order_id'] ?? '');
        if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) continue;
        cms_order_chatgpt_update_local_order($module, $orderId, [
            'status' => 'queued',
            'send_attempts' => 0,
            'send_error' => '',
        ]);
        $eligible[] = $module . '/' . $orderId;
    }

    if ($eligible === []) return ['eligible' => [], 'published' => [], 'failed' => []];

    $result = cms_order_chatgpt_publish_queued(count($eligible), $eligible);
    foreach (($result['failed_keys'] ?? []) as $failedKey) {
        if (!is_string($failedKey) || !str_contains($failedKey, '/')) continue;
        [$module, $orderId] = explode('/', $failedKey, 2);
        if (cms_order_chatgpt_module_valid($module) && cms_order_chatgpt_id_valid($orderId)) {
            cms_order_chatgpt_update_local_order($module, $orderId, ['status' => 'send_failed']);
        }
    }

    return [
        'eligible' => $eligible,
        'published' => $result['published'] ?? [],
        'failed' => $result['failed'] ?? [],
    ];
}

function cms_order_chatgpt_local_orders(?string $module = null): array
{
    cms_order_chatgpt_storage_bootstrap();
    if ($module !== null && !cms_order_chatgpt_module_valid($module)) {
        throw new InvalidArgumentException('شناسه ماژول معتبر نیست.');
    }
    $base = cms_order_chatgpt_private_root() . '/orders';
    $modules = $module !== null ? [$base . DIRECTORY_SEPARATOR . $module] : (glob($base . '/*', GLOB_ONLYDIR) ?: []);
    $items = [];
    foreach ($modules as $directory) {
        $moduleName = $module ?? basename($directory);
        if ($moduleName === 'content_studio') {
            $directoryStat = @lstat($directory);
            if ($directoryStat === false) continue;
            if (!is_array($directoryStat) || (($directoryStat['mode'] ?? 0) & 0170000) !== 0040000 || is_link($directory)) {
                throw new RuntimeException('پوشه سفارش‌های استودیو محتوا معتبر نیست؛ محاسبه ظرفیت متوقف شد.');
            }
        } elseif (!cms_order_chatgpt_module_valid($moduleName) || is_link($directory) || !is_dir($directory)) {
            continue;
        }
        $paths = glob($directory . '/*.json');
        if (!is_array($paths)) {
            if ($moduleName === 'content_studio') throw new RuntimeException('فهرست سفارش‌های استودیو محتوا قابل خواندن نیست؛ محاسبه ظرفیت متوقف شد.');
            continue;
        }
        foreach ($paths as $path) {
            if ($moduleName !== 'content_studio') {
                if (is_link($path) || !is_file($path)) continue;
                try {
                    $item = cms_order_chatgpt_json_read($path);
                    if (($item['module'] ?? '') === $moduleName && cms_order_chatgpt_id_valid($item['order_id'] ?? null)) $items[] = $item;
                } catch (Throwable $exception) {
                    error_log('ChatGPT order index entry skipped: ' . get_class($exception));
                }
                continue;
            }
            $stat = @lstat($path);$file = basename($path);$orderId = substr($file, 0, -5);
            if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000 || is_link($path)
                || !str_ends_with($file, '.json') || !cms_order_chatgpt_id_valid($orderId)) {
                throw new RuntimeException('یکی از فایل‌های سفارش استودیو محتوا فایل عادی با شناسه معتبر نیست؛ محاسبه ظرفیت متوقف شد.');
            }
            $item = cms_order_chatgpt_json_read($path);
            if (!is_array($item) || array_is_list($item) || ($item['module'] ?? null) !== $moduleName
                || ($item['order_id'] ?? null) !== $orderId || !is_string($item['status'] ?? null) || trim($item['status']) === '') {
                throw new RuntimeException('محتوای یکی از سفارش‌های استودیو محتوا با نام فایل یا ساختار سفارش سازگار نیست؛ محاسبه ظرفیت متوقف شد.');
            }
            if (!isset($item['quantity'])) {
                $outbox = cms_order_chatgpt_private_root() . '/outbox/' . $moduleName . '/' . $orderId . '.json';
                $outboxStat = @lstat($outbox);
                if ($outboxStat !== false) {
                    if (!is_array($outboxStat) || (($outboxStat['mode'] ?? 0) & 0170000) !== 0100000 || is_link($outbox)) {
                        throw new RuntimeException('فایل بسته سفارش برای بازیابی تعداد مقاله معتبر نیست.');
                    }
                    $package = cms_order_chatgpt_json_read($outbox);
                    $quantity = $package['quantity'] ?? null;
                    if (!is_int($quantity) || $quantity < 1 || $quantity > 100) throw new RuntimeException('تعداد مقاله در بسته سفارش معتبر نیست.');
                    $item['quantity'] = $quantity;
                } else {
                    $item['quantity'] = 1;
                }
            }
            if (!is_int($item['quantity']) || $item['quantity'] < 1 || $item['quantity'] > 100) {
                throw new RuntimeException('تعداد مقاله در سفارش استودیو محتوا معتبر نیست؛ محاسبه ظرفیت متوقف شد.');
            }
            $items[] = $item;
        }
    }
    usort($items, static fn(array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
    return $items;
}
function cms_order_chatgpt_update_local_order(string $module, string $orderId, array $changes): array
{
    cms_order_chatgpt_storage_bootstrap();
    if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)) {
        throw new InvalidArgumentException('شناسه سفارش برای به‌روزرسانی معتبر نیست.');
    }
    $lock = cms_order_chatgpt_open_submit_lock(cms_order_chatgpt_private_root() . '/locks/' . $module . '-' . $orderId . '.lock');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('سفارش هم‌اکنون در حال تغییر است؛ کمی بعد دوباره تلاش کنید.');
        }
        return cms_order_chatgpt_update_local_order_unlocked($module, $orderId, $changes);
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_order_chatgpt_update_local_order_unlocked(string $module, string $orderId, array $changes): array
{
    $path = cms_order_chatgpt_local_path('orders', $module, $orderId);
    $order = cms_order_chatgpt_json_read($path);
    foreach (['schema_version', 'module', 'order_id', 'order_path', 'delivery_path', 'created_at'] as $locked) {
        unset($changes[$locked]);
    }
    $order = array_merge($order, $changes);
    $order['updated_at'] = gmdate(DATE_ATOM);
    cms_order_chatgpt_json_write($path, $order);
    return $order;
}

function cms_order_chatgpt_local_delivery(string $module, string $orderId): array
{
    return cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('deliveries', $module, $orderId));
}

function cms_order_chatgpt_save_artifacts(string $module, string $orderId, array $delivery): array
{
    $artifacts = $delivery['artifacts'] ?? [];
    if (!is_array($artifacts) || !array_is_list($artifacts) || count($artifacts) > 4) {
        throw new RuntimeException('فهرست فایل‌های پیوست تحویل معتبر نیست.');
    }
    $prepared = [];
    $totalBytes = 0;
    $allowed = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];
    foreach ($artifacts as $artifact) {
        if (!is_array($artifact)) throw new RuntimeException('ساختار فایل پیوست معتبر نیست.');
        $name = $artifact['name'] ?? null;
        $mime = $artifact['mime_type'] ?? null;
        $encoded = $artifact['content_base64'] ?? null;
        if (!is_string($name) || preg_match('/\\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}\\.(png|jpg|jpeg|webp)\\z/iD', $name) !== 1
            || !is_string($mime) || !isset($allowed[$mime])
            || !is_string($encoded) || strlen($encoded) > 180000) {
            throw new RuntimeException('نام، نوع یا محتوای فایل پیوست مجاز نیست.');
        }
        $bytes = base64_decode($encoded, true);
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 131072) {
            throw new RuntimeException('حجم یا کدگذاری فایل پیوست معتبر نیست.');
        }
        $totalBytes += strlen($bytes);
        if ($totalBytes > 393216) throw new RuntimeException('حجم مجموع فایل‌های پیوست بیش از حد مجاز است.');
        $image = @getimagesizefromstring($bytes);
        if (!is_array($image) || ($image['mime'] ?? '') !== $mime) {
            throw new RuntimeException('محتوای فایل با نوع تصویر اعلام‌شده مطابقت ندارد.');
        }
        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if (($allowed[$mime] ?? '') !== $extension && !($mime === 'image/jpeg' && $extension === 'jpeg')) {
            throw new RuntimeException('پسوند فایل با نوع تصویر مطابقت ندارد.');
        }
        $prepared[] = ['name' => $name, 'mime_type' => $mime, 'bytes' => $bytes];
    }

    $directory = cms_order_chatgpt_private_root() . '/artifacts/' . $module . '/' . $orderId;
    if (is_link(dirname($directory)) || is_link($directory)) throw new RuntimeException('مسیر ذخیره فایل‌های پیوست امن نیست.');
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت پوشه فایل‌های پیوست ممکن نشد.');
    }
    if (PHP_OS_FAMILY !== 'Windows') @chmod($directory, 0700);
    $saved = [];
    foreach ($prepared as $artifact) {
        $path = $directory . DIRECTORY_SEPARATOR . $artifact['name'];
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('مسیر فایل پیوست معتبر نیست.');
        }
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(10));
        $handle = @fopen($temporary, 'x+b');
        if (!is_resource($handle)) throw new RuntimeException('فایل موقت پیوست ساخته نشد.');
        try {
            if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) {
                throw new RuntimeException('مجوز فایل موقت پیوست تنظیم نشد.');
            }
            $length = strlen($artifact['bytes']);
            $offset = 0;
            while ($offset < $length) {
                $written = fwrite($handle, substr($artifact['bytes'], $offset));
                if (!is_int($written) || $written < 1) throw new RuntimeException('ذخیره فایل پیوست کامل نشد.');
                $offset += $written;
            }
            if (!fflush($handle) || (function_exists('fsync') && !@fsync($handle))) {
                throw new RuntimeException('همگام‌سازی فایل پیوست ناموفق بود.');
            }
        } catch (Throwable $exception) {
            fclose($handle);
            @unlink($temporary);
            throw $exception;
        }
        fclose($handle);
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('ثبت نهایی فایل پیوست ناموفق بود.');
        }
        if (PHP_OS_FAMILY !== 'Windows') @chmod($path, 0600);
        $saved[] = [
            'name' => $artifact['name'],
            'mime_type' => $artifact['mime_type'],
            'size' => $length,
        ];
    }
    return $saved;
}

function cms_order_chatgpt_artifact_path(string $module, string $orderId, string $name): string
{
    if (!cms_order_chatgpt_module_valid($module) || !cms_order_chatgpt_id_valid($orderId)
        || preg_match('/\\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}\\.(png|jpg|jpeg|webp)\\z/iD', $name) !== 1) {
        throw new InvalidArgumentException('مسیر فایل خروجی معتبر نیست.');
    }
    return cms_order_chatgpt_private_root() . '/artifacts/' . $module . '/' . $orderId . '/' . $name;
}

function cms_order_chatgpt_sync_module(string $module): array
{
    cms_order_chatgpt_storage_bootstrap();
    if (!cms_order_chatgpt_module_valid($module)) throw new InvalidArgumentException('شناسه ماژول معتبر نیست.');
    $result = ['statuses' => [], 'deliveries' => [], 'ignored' => []];
    $statusDir = cms_order_chatgpt_remote_directory($module, 'status');
    $deliveryDir = cms_order_chatgpt_remote_directory($module, 'deliveries');
    foreach (['status' => $statusDir, 'deliveries' => $deliveryDir] as $kind => $directory) {
        $entries = cms_github_workspace_request('GET', $directory);
        if (!is_array($entries) || !array_is_list($entries)) continue;
        foreach ($entries as $entry) {
            if (!is_array($entry) || ($entry['type'] ?? '') !== 'file') continue;
            $name = (string) ($entry['name'] ?? '');
            if (preg_match('/\\A[a-zA-Z0-9][a-zA-Z0-9-]{5,95}\\.json\\z/D', $name) !== 1
                || ($entry['path'] ?? '') !== $directory . '/' . $name) {
                $result['ignored'][] = $name;
                continue;
            }
            $id = substr($name, 0, -5);
            try {
                $remote = cms_order_chatgpt_github_read($directory . '/' . $name);
                $remoteModule = (string) ($remote['module'] ?? '');
                $remoteId = (string) ($remote['order_id'] ?? $remote['request_id'] ?? '');
                if ($remoteModule !== $module || $remoteId !== $id) {
                    $result['ignored'][] = $name;
                    continue;
                }
                $orderPath = cms_order_chatgpt_local_path('orders', $module, $id);
                if (!is_file($orderPath) || is_link($orderPath)) {
                    $result['ignored'][] = $name;
                    continue;
                }
                $currentOrder = cms_order_chatgpt_json_read($orderPath);
                // Superseded Content Studio orders are terminal locally. Ignore any
                // late status or delivery files so synchronization cannot revive them.
                if (($currentOrder['status'] ?? '') === 'superseded') {
                    $result['ignored'][] = $name;
                    continue;
                }
                if ($kind === 'deliveries' && ($remote['status'] ?? '') === 'duplicate_rejected') {
                    cms_order_chatgpt_update_local_order($module, $id, [
                        'status' => 'needs_revision',
                        'status_note' => 'تحویل به دلیل محتوای تکراری رد شده و نیازمند اصلاح است.',
                    ]);
                    $result['ignored'][] = $name;
                    continue;
                }
                if ($kind === 'status') {
                    $status = (string) ($remote['status'] ?? '');
                    if (!in_array($status, ['processing', 'needs_revision', 'failed'], true)) {
                        $result['ignored'][] = $name;
                        continue;
                    }
                    if (($currentOrder['status'] ?? '') !== 'completed') {
                        cms_order_chatgpt_update_local_order($module, $id, [
                            'status' => $status,
                            'status_updated_at' => (string) ($remote['updated_at'] ?? gmdate(DATE_ATOM)),
                            'status_note' => is_string($remote['note'] ?? null) ? substr($remote['note'], 0, 2000) : '',
                        ]);
                    }
                    $result['statuses'][] = $id;
                } else {
                    $packageType = $remote['package_type'] ?? null;
                    if ($packageType !== null && !in_array($packageType, ['analysis_delivery', 'delivery'], true)) {
                        $result['ignored'][] = $name;
                        continue;
                    }
                    try {
                        $artifactMetadata = cms_order_chatgpt_save_artifacts($module, $id, $remote);
                    } catch (Throwable $artifactError) {
                        $revisionNote = 'فایل‌های تصویری تحویل معتبر نیستند: ' . substr($artifactError->getMessage(), 0, 1000);
                        cms_order_chatgpt_update_local_order($module, $id, ['status' => 'needs_revision', 'status_note' => $revisionNote]);
                        try {
                            cms_order_chatgpt_github_write(
                                cms_order_chatgpt_remote_directory($module, 'status') . '/' . $id . '.json',
                                ['schema_version' => CMS_ORDER_CHATGPT_SCHEMA, 'module' => $module, 'order_id' => $id, 'status' => 'needs_revision', 'updated_at' => gmdate(DATE_ATOM), 'note' => $revisionNote],
                                'Request valid image artifacts for order ' . $id
                            );
                        } catch (Throwable $statusError) {
                            error_log('ChatGPT artifact revision status could not be published: ' . get_class($statusError));
                        }
                        throw $artifactError;
                    }
                    $deliveryPath = cms_order_chatgpt_local_path('deliveries', $module, $id);
                    cms_order_chatgpt_json_write($deliveryPath, $remote);
                    $currentOrder = cms_order_chatgpt_json_read($orderPath);
                    $deliveryChanges = [
                        'delivery_received_at' => (string) ($remote['created_at'] ?? gmdate(DATE_ATOM)),
                        'remote_delivery_path' => $directory . '/' . $name,
                        'artifacts' => $artifactMetadata,
                    ];
                    if (($currentOrder['status'] ?? '') !== 'completed') $deliveryChanges['status'] = 'delivery_received';
                    cms_order_chatgpt_update_local_order($module, $id, $deliveryChanges);
                    $result['deliveries'][] = $id;
                }
            } catch (Throwable $exception) {
                $result['ignored'][] = $name;
                error_log('ChatGPT order synchronization skipped ' . $module . '/' . $name . ': ' . get_class($exception));
            }
        }
    }
    return $result;
}

function cms_order_chatgpt_mark_completed(string $module, string $orderId, array $metadata = []): array
{
    $completedAt = gmdate(DATE_ATOM);
    $changes = ['status' => 'completed', 'completed_at' => $completedAt];
    if ($metadata !== []) $changes['completion'] = $metadata;
    $local = cms_order_chatgpt_update_local_order($module, $orderId, $changes);
    try {
        $remotePath = cms_order_chatgpt_remote_directory($module, 'orders') . '/' . $orderId . '.json';
        $remoteOrder = cms_order_chatgpt_github_read($remotePath);
        $remoteOrder['queue_status'] = 'completed';
        $remoteOrder['completed_at'] = $completedAt;
        cms_order_chatgpt_github_write($remotePath, $remoteOrder, 'Complete Kaveh ChatGPT order ' . $module . ' ' . $orderId);
    } catch (Throwable $remoteError) {
        error_log('ChatGPT order remote completion marker deferred for ' . $module . '/' . $orderId . ': ' . get_class($remoteError));
    }
    return $local;
}

function cms_order_chatgpt_mark_failed(string $module, string $orderId, string $message): array
{
    return cms_order_chatgpt_update_local_order($module, $orderId, [
        'status' => 'failed',
        'error' => substr($message, 0, 2000),
        'failed_at' => gmdate(DATE_ATOM),
    ]);
}
