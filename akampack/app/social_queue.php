<?php
declare(strict_types=1);

require_once __DIR__ . '/social.php';

/** Destination-owned queue for scheduled social publishing. */
function cms_social_queue_directory(): string
{
    cms_social_storage_bootstrap();
    $directory = cms_social_storage_root() . DIRECTORY_SEPARATOR . 'queue';
    if (is_link($directory)) throw new RuntimeException('مسیر صف شبکه‌های اجتماعی معتبر نیست.');
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) throw new RuntimeException('ساخت صف شبکه‌های اجتماعی ممکن نشد.');
    if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($directory, 0700) || ((@fileperms($directory) & 0777) !== 0700))) throw new RuntimeException('مجوز صف شبکه‌های اجتماعی معتبر نیست.');
    return $directory;
}

function cms_social_queue_file_valid(string $file): bool
{
    return preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}-[0-9]{3}-social\\.json\\z/D', $file) === 1;
}

function cms_social_queue_read(string $file): array
{
    if (!cms_social_queue_file_valid($file)) throw new InvalidArgumentException('شناسه صف اجتماعی معتبر نیست.');
    return cms_social_json_read(cms_social_queue_directory() . DIRECTORY_SEPARATOR . $file);
}

function cms_social_queue_write(string $file, array $item): void
{
    if (!cms_social_queue_file_valid($file)) throw new InvalidArgumentException('شناسه صف اجتماعی معتبر نیست.');
    if (($item['schema_version'] ?? null) !== 1 || ($item['queue_type'] ?? null) !== 'social'
        || !is_string($item['schedule_at'] ?? null) || !is_string($item['status'] ?? null)) {
        throw new InvalidArgumentException('ساختار ورودی صف اجتماعی معتبر نیست.');
    }
    cms_social_json_write(cms_social_queue_directory() . DIRECTORY_SEPARATOR . $file, $item);
}

function cms_social_queue_migrate_legacy(): int
{
    $legacy = rtrim((string)CMS_PRIVATE_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'content_studio' . DIRECTORY_SEPARATOR . 'queue';
    if (is_link($legacy) || !is_dir($legacy)) return 0;
    $directory = cms_social_queue_directory();
    $markerPath = $directory . DIRECTORY_SEPARATOR . '.legacy-migration.json';
    $marker = cms_social_json_read($markerPath, ['schema' => 1, 'files' => []]);
    if (($marker['schema'] ?? null) !== 1 || !is_array($marker['files'] ?? null)) throw new RuntimeException('نشانگر مهاجرت صف قدیمی معتبر نیست.');
    $paths = glob($legacy . DIRECTORY_SEPARATOR . '*-social.json');
    if (!is_array($paths)) throw new RuntimeException('فهرست صف اجتماعی قدیمی قابل خواندن نیست.');
    $migrated = 0;
    $changed = false;
    foreach ($paths as $source) {
        $file = basename($source);
        if (!cms_social_queue_file_valid($file) || is_link($source) || !is_file($source)) continue;
        $size = @filesize($source);
        if (!is_int($size) || $size < 2 || $size > 8388608) throw new RuntimeException('اندازه یکی از فایل‌های صف قدیمی معتبر نیست.');
        $raw = @file_get_contents($source);
        if (!is_string($raw) || strlen($raw) !== $size) throw new RuntimeException('خواندن یکی از صف‌های قدیمی کامل نشد.');
        $decoded = json_decode($raw, true, 64);
        if (!is_array($decoded) || array_is_list($decoded) || ($decoded['queue_type'] ?? null) !== 'social'
            || ($decoded['schema_version'] ?? null) !== 1) throw new RuntimeException('ساختار یکی از صف‌های قدیمی معتبر نیست.');
        $sourceHash = hash('sha256', $raw);
        $target = $directory . DIRECTORY_SEPARATOR . $file;
        if (is_link($target)) throw new RuntimeException('مسیر صف مقصد معتبر نیست.');
        if (isset($marker['files'][$file])) {
            if (!is_string($marker['files'][$file]) || !hash_equals($marker['files'][$file], $sourceHash)) throw new RuntimeException('فایل صف قدیمی پس از مهاجرت تغییر کرده است؛ بررسی دستی لازم است.');
            continue;
        }
        if (is_file($target)) {
            $targetHash = @hash_file('sha256', $target);
            if (!is_string($targetHash) || !hash_equals($sourceHash, $targetHash)) throw new RuntimeException('تعارض میان صف اجتماعی قدیمی و جدید؛ هیچ‌کدام بازنویسی نشدند.');
        } else {
            cms_social_write_raw($target, $raw);
            $targetHash = @hash_file('sha256', $target);
            if (!is_string($targetHash) || !hash_equals($sourceHash, $targetHash)) throw new RuntimeException('تأیید کپی صف قدیمی ناموفق بود.');
            $migrated++;
        }
        $marker['files'][$file] = $sourceHash;
        $changed = true;
    }
    if ($changed) {
        $marker['updated_at'] = gmdate(DATE_ATOM);
        cms_social_json_write($markerPath, $marker);
    }
    return $migrated;
}

function cms_social_queue_items(): array
{
    cms_social_queue_migrate_legacy();
    $directory = cms_social_queue_directory();
    $paths = glob($directory . DIRECTORY_SEPARATOR . '*-social.json');
    if (!is_array($paths)) throw new RuntimeException('فهرست صف شبکه‌های اجتماعی قابل خواندن نیست.');
    $items = [];
    foreach ($paths as $path) {
        $file = basename($path);
        if (!cms_social_queue_file_valid($file) || is_link($path) || !is_file($path)) throw new RuntimeException('یکی از ورودی‌های صف اجتماعی معتبر نیست.');
        $item = cms_social_json_read($path);
        if (($item['schema_version'] ?? null) !== 1 || ($item['queue_type'] ?? null) !== 'social'
            || !is_string($item['schedule_at'] ?? null) || !is_string($item['status'] ?? null)
            || !in_array($item['status'], ['queued','processing','sent','failed','partial_failed','needs_review','cancelled'], true)) {
            throw new RuntimeException('ساختار یا وضعیت یکی از صف‌های اجتماعی معتبر نیست.');
        }
        $item['_file'] = $file;
        $item['_path'] = $path;
        $items[] = $item;
    }
    usort($items, static function(array $a, array $b): int {
        $time = (new DateTimeImmutable((string)$a['schedule_at']))->getTimestamp()
            <=> (new DateTimeImmutable((string)$b['schedule_at']))->getTimestamp();
        return $time !== 0 ? $time : strcmp((string)$a['_file'], (string)$b['_file']);
    });
    return $items;
}

function cms_social_queue_lock()
{
    $path = cms_social_queue_directory() . DIRECTORY_SEPARATOR . '.worker.lock';
    if (is_link($path)) throw new RuntimeException('فایل قفل صف اجتماعی معتبر نیست.');
    $handle = @fopen($path, 'c+b');
    if (!is_resource($handle)) throw new RuntimeException('قفل صف اجتماعی ایجاد نشد.');
    try {
        $opened = @fstat($handle);
        $current = @lstat($path);
        if (!is_array($opened) || !is_array($current) || (($opened['mode'] & 0170000) !== 0100000)
            || ($opened['dev'] ?? null) !== ($current['dev'] ?? null) || ($opened['ino'] ?? null) !== ($current['ino'] ?? null)) {
            throw new RuntimeException('هویت قفل صف اجتماعی قابل تأیید نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($path, 0600) || ((@fileperms($path) & 0777) !== 0600))) throw new RuntimeException('مجوز قفل صف اجتماعی معتبر نیست.');
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        return $handle;
    } catch (Throwable $e) {
        fclose($handle);
        throw $e;
    }
}

function cms_social_queue_unlock(mixed $lock): void
{
    if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
}

/** Cancel a not-yet-started destination queue item without Content Studio. */
function cms_social_queue_cancel(string $file): array
{
    if (!cms_social_queue_file_valid($file)) throw new InvalidArgumentException('شناسه صف اجتماعی معتبر نیست.');
    $lock = cms_social_queue_lock();
    if ($lock === false) throw new RuntimeException('صف شبکه‌های اجتماعی در حال پردازش است؛ دوباره تلاش کنید.');
    try {
        $item = cms_social_queue_read($file);
        if (($item['status'] ?? '') !== 'queued') throw new InvalidArgumentException('فقط پست‌هایی که هنوز پردازش نشده‌اند قابل لغو هستند.');
        $item['status'] = 'cancelled';
        $item['cancelled_at'] = gmdate(DATE_ATOM);
        $item['updated_at'] = $item['cancelled_at'];
        cms_social_queue_write($file, $item);
        return ['file' => $file, 'title' => (string)($item['title'] ?? ''), 'cancelled' => true];
    } finally {
        cms_social_queue_unlock($lock);
    }
}

/** Retry only definitively failed channels; uncertain provider outcomes are never resent automatically. */
function cms_social_queue_retry(string $file): array
{
    if (!cms_social_queue_file_valid($file)) throw new InvalidArgumentException('شناسه صف اجتماعی معتبر نیست.');
    $lock = cms_social_queue_lock();
    if ($lock === false) throw new RuntimeException('صف شبکه‌های اجتماعی در حال پردازش است؛ دوباره تلاش کنید.');
    try {
        $item = cms_social_queue_read($file);
        if (!in_array(($item['status'] ?? ''), ['failed', 'partial_failed'], true)) throw new InvalidArgumentException('فقط ارسال ناموفق یا ناقص قابل تلاش مجدد است.');
        $queueFile = $file;
        $expectedArticleFile = substr($queueFile, 0, -strlen('-social.json')) . '.json';
        $articleFile = $item['article_file'] ?? null;
        if (!is_string($articleFile) || $articleFile !== $expectedArticleFile) throw new InvalidArgumentException('شناسه مقاله صف اجتماعی با نام فایل صف مطابقت ندارد.');
        $retryCount = $item['retry_count'] ?? 0;
        if (!is_int($retryCount) || $retryCount < 0 || $retryCount >= 3) throw new RuntimeException('حداکثر سه تلاش مجدد برای این پست مجاز است.');
        $all = $item['all_channels'] ?? $item['channels'] ?? null;
        $results = $item['results'] ?? null;
        if (!is_array($all) || !array_is_list($all) || $all === [] || !is_array($results)) throw new RuntimeException('سوابق شبکه‌های صف برای تلاش مجدد کامل نیست.');
        $seenChannels = [];
        foreach ($all as $channel) {
            if (!is_string($channel) || !isset(cms_social_platforms()[$channel])) {
                throw new RuntimeException('فهرست شبکه‌های صف معتبر نیست؛ تلاش مجدد خودکار مجاز نیست.');
            }
            if (isset($seenChannels[$channel])) {
                throw new RuntimeException('فهرست شبکه‌های صف تکراری است؛ تلاش مجدد خودکار مجاز نیست.');
            }
            $seenChannels[$channel] = true;
            if (!isset($results[$channel]) || !is_array($results[$channel])
                || !is_bool($results[$channel]['ok'] ?? null) || !empty($results[$channel]['uncertain'])) {
                throw new RuntimeException('نتیجه یک یا چند شبکه ناقص یا نامطمئن است؛ تلاش مجدد خودکار مجاز نیست.');
            }
        }
        $failed = [];
        foreach ($all as $channel) if ($results[$channel]['ok'] === false) $failed[] = $channel;
        if ($failed === []) throw new RuntimeException('شبکه ناموفقی برای ارسال مجدد باقی نمانده است.');
        $history = is_array($item['retry_history'] ?? null) ? $item['retry_history'] : [];
        $history[] = ['at' => gmdate(DATE_ATOM), 'status' => (string)$item['status'], 'results' => $results];
        $item['retry_history'] = array_slice($history, -5);
        $item['all_channels'] = $all;
        $item['channels'] = $failed;
        $item['previous_results'] = $results;
        $item['retry_count'] = $retryCount + 1;
        $item['status'] = 'queued';
        $settings = ($item['schedule_policy'] ?? '') === 'daily_content'
            ? ['enabled' => false, 'timezone' => 'Asia/Tehran']
            : cms_social_schedule_read();
        $retryTimezone = ($item['schedule_policy'] ?? '') === 'daily_content'
            ? 'Asia/Tehran'
            : (string) ($settings['timezone'] ?? 'UTC');
        $retryZone = new DateTimeZone($retryTimezone);
        if (($item['schedule_policy'] ?? '') !== 'daily_content' && !empty($settings['enabled'])) {
            $nextSlot = cms_social_schedule_next_slot();
            $retryAt = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $nextSlot, $retryZone);
            if (!$retryAt) throw new RuntimeException('زمان نوبت بعدی تلاش مجدد معتبر نیست.');
        } else {
            $retryAt = (new DateTimeImmutable('now', $retryZone))->modify('+2 minutes');
        }
        $item['timezone'] = $retryTimezone;
        $item['schedule_at'] = $retryAt->format(DATE_ATOM);
        $item['manual_retry_at'] = gmdate(DATE_ATOM);
        unset($item['started_at'], $item['completed_at'], $item['last_error'], $item['review_required_at']);
        cms_social_queue_write($file, $item);
        return ['file' => $file, 'channels' => $failed, 'retry_count' => $item['retry_count'], 'schedule_at' => $item['schedule_at']];
    } finally {
        cms_social_queue_unlock($lock);
    }
}

