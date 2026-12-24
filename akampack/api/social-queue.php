<?php
declare(strict_types=1);

$requestMethod = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? ''));
if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/social_queue.php';
require_once dirname(__DIR__) . '/app/social_publisher.php';
require_once dirname(__DIR__) . '/app/media_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/integrations.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function cms_social_ingest_response(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) cms_social_ingest_response(503, ['ok' => false, 'message' => 'CMS is not installed.']);

try {
    cms_modules_sync();
} catch (Throwable $exception) {
    error_log('Social ingest module-state check failed: ' . get_class($exception));
    cms_social_ingest_response(503, ['ok' => false, 'message' => 'وضعیت ماژول‌های مقصد قابل تأیید نیست.']);
}
if (cms_integration_module_package_present('content_studio')) {
    cms_social_ingest_response(404, ['ok' => false, 'message' => 'درگاه دریافت صف فقط روی سایت آنلاین مقصد فعال است.']);
}

if ($requestMethod === 'POST') {
    $contentType = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($contentType !== 'multipart/form-data') cms_social_ingest_response(415, ['ok' => false, 'message' => 'Content-Type must be multipart/form-data.']);
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > 16777216) cms_social_ingest_response(413, ['ok' => false, 'message' => 'حجم بسته ارسال معتبر نیست.']);
}

$authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if ($authorization === '' && function_exists('getallheaders')) {
    $headers = getallheaders();
    foreach ($headers as $name => $value) if (strtolower((string)$name) === 'authorization' && is_string($value)) { $authorization = $value; break; }
}
if (preg_match('/\\ABearer ([a-f0-9]{64})\\z/D', trim($authorization), $authMatch) !== 1) {
    cms_social_ingest_response(401, ['ok' => false, 'message' => 'اعتبارنامه ارسال مقصد معتبر نیست.']);
}
try {
    $producer = cms_social_producer_token_verify($authMatch[1]);
} catch (Throwable $exception) {
    error_log('Social ingest token verification failed: ' . get_class($exception));
    cms_social_ingest_response(500, ['ok' => false, 'message' => 'بررسی اعتبارنامه مقصد ناموفق بود.']);
}
if (!is_array($producer)) cms_social_ingest_response(401, ['ok' => false, 'message' => 'اعتبارنامه ارسال مقصد معتبر نیست.']);

if ($requestMethod === 'GET') {
    try {
        $summary = cms_social_connections_summary();
        $available = [];
        foreach ($summary as $platform => $status) if (!empty($status['enabled']) && !empty($status['configured'])) $available[] = (string)$platform;
        cms_social_ingest_response(200, ['ok' => true, 'available_channels' => $available, 'checked_at' => gmdate(DATE_ATOM)]);
    } catch (Throwable $exception) {
        error_log('Social destination connection test failed: ' . get_class($exception));
        cms_social_ingest_response(500, ['ok' => false, 'message' => 'خواندن اتصال‌های شبکه اجتماعی مقصد ناموفق بود.']);
    }
}

$raw = $_POST['payload'] ?? null;
if (!is_string($raw) || $raw === '' || strlen($raw) > 65536) cms_social_ingest_response(413, ['ok' => false, 'message' => 'اطلاعات متنی بسته ارسال معتبر نیست.']);
try {
    $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    cms_social_ingest_response(400, ['ok' => false, 'message' => 'ساختار JSON بسته ارسال معتبر نیست.']);
}
if (!is_array($payload) || array_is_list($payload) || ($payload['schema_version'] ?? null) !== 1) {
    cms_social_ingest_response(422, ['ok' => false, 'message' => 'نسخه یا ساختار بسته ارسال معتبر نیست.']);
}

$sourceId = $payload['source_id'] ?? null;
$sourceArticle = $payload['source_article'] ?? null;
$sourceHash = $payload['source_hash'] ?? null;
$title = $payload['title'] ?? null;
$socialTitle = $payload['social_title'] ?? null;
$articleUrl = $payload['article_url'] ?? null;
$articleUrlParts = is_string($articleUrl) ? parse_url($articleUrl) : false;
$scheduleAt = $payload['schedule_at'] ?? null;
$channels = $payload['channels'] ?? null;
$socialContent = $payload['social_content'] ?? null;
$image = $payload['image'] ?? null;
if (!is_string($sourceId) || preg_match('/\\A[a-zA-Z0-9._:-]{1,128}\\z/D', $sourceId) !== 1
    || !is_string($sourceArticle) || preg_match('/\\A[a-zA-Z0-9._-]{1,120}\\.json\\z/D', $sourceArticle) !== 1
    || !is_string($sourceHash) || preg_match('/\\A[a-f0-9]{64}\\z/D', $sourceHash) !== 1
    || !is_string($title) || trim($title) === '' || strlen($title) > 500
    || !is_string($socialTitle) || trim($socialTitle) === '' || strlen($socialTitle) > 720
    || !is_string($articleUrl) || strlen($articleUrl) > 2048 || preg_match('/[\\x00-\\x20\\x7f]/', $articleUrl) === 1
    || !is_array($articleUrlParts) || strtolower((string)($articleUrlParts['scheme'] ?? '')) !== 'https'
    || !is_string($articleUrlParts['host'] ?? null) || $articleUrlParts['host'] === ''
    || isset($articleUrlParts['user']) || isset($articleUrlParts['pass']) || isset($articleUrlParts['query']) || isset($articleUrlParts['fragment'])
    || preg_match('~(?:^|/)article/[^/]+/?$~D', (string)($articleUrlParts['path'] ?? '')) !== 1
    || !is_string($scheduleAt) || !is_array($channels) || !array_is_list($channels)
    || $channels === [] || count($channels) > 5 || !is_array($socialContent) || array_is_list($socialContent)
    || !is_array($image) || array_is_list($image)) {
    cms_social_ingest_response(422, ['ok' => false, 'message' => 'فیلدهای اصلی بسته ارسال معتبر نیستند.']);
}
try {
    $destinationSchedule = cms_social_schedule_read();
    $destinationScheduleEnabled = !empty($destinationSchedule['enabled']);
    $producerScheduled = null;
    if (!$destinationScheduleEnabled) {
        $producerScheduled = new DateTimeImmutable($scheduleAt);
        if ($producerScheduled->getTimestamp() < time() - 300 || $producerScheduled->getTimestamp() > time() + 31536000) throw new InvalidArgumentException('زمان انتشار باید از اکنون تا یک سال آینده باشد.');
    }
    $platforms = cms_social_platforms();
    $summary = cms_social_connections_summary();
    $seen = [];
    foreach ($channels as $channel) {
        if (!is_string($channel) || !isset($platforms[$channel]) || isset($seen[$channel])) throw new InvalidArgumentException('فهرست شبکه‌های مقصد معتبر نیست.');
        $seen[$channel] = true;
        if (empty($summary[$channel]['enabled']) || empty($summary[$channel]['configured'])) throw new InvalidArgumentException('یکی از شبکه‌های مقصد فعال یا متصل نیست: ' . $platforms[$channel]['label']);
        cms_social_caption($socialContent, $channel, $articleUrl, $socialTitle);
    }
    $upload = $_FILES['image'] ?? null;
    $filename = is_array($upload) ? ($upload['name'] ?? null) : null;
    $mime = $image['mime_type'] ?? null;
    $altText = $image['alt_text'] ?? '';
    if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !is_string($filename) || $filename === '' || strlen($filename) > 180 || preg_match('/[\\x00-\\x1F\\x7F\\/\\\\]/', $filename) === 1
        || !is_string($mime) || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
        || !is_string($altText) || !is_string($image['sha256'] ?? null) || preg_match('/\\A[a-f0-9]{64}\\z/D', $image['sha256']) !== 1 || !is_int($upload['size'] ?? null) || $upload['size'] < 1 || $upload['size'] > 11000000) {
        throw new InvalidArgumentException('اطلاعات تصویر بسته ارسال معتبر نیست.');
    }
    $temporaryPath = $upload['tmp_name'] ?? null;
    if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)
        || (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath) !== $mime
        || !is_string(hash_file('sha256', $temporaryPath)) || !hash_equals($image['sha256'], (string)hash_file('sha256', $temporaryPath))) {
        throw new InvalidArgumentException('فایل بارگذاری‌شده تصویر معتبر نیست.');
    }
    $lock = cms_social_queue_lock();
    if ($lock === false) cms_social_ingest_response(409, ['ok' => false, 'message' => 'صف مقصد در حال پردازش است؛ کمی بعد دوباره ارسال کن.']);
    try {
        $ratePath = cms_social_storage_root() . DIRECTORY_SEPARATOR . 'ingest-rate.json';
        $rate = cms_social_json_read($ratePath, ['schema' => 1, 'windows' => []]);
        if (($rate['schema'] ?? null) !== 1 || !is_array($rate['windows'] ?? null)) throw new RuntimeException('ساختار محدودیت نرخ دریافت معتبر نیست.');
        $minute = gmdate('YmdHi');
        $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: 'unknown';
        $rateKey = $minute . ':' . hash('sha256', (string)$producer['producer_id'] . ':' . $ip);
        $count = (int)($rate['windows'][$rateKey] ?? 0);
        if ($count >= 30) cms_social_ingest_response(429, ['ok' => false, 'message' => 'تعداد درخواست‌های مرکز عملیات در این دقیقه بیش از حد مجاز است.']);
        $rate['windows'] = array_filter($rate['windows'], static fn($value, $key): bool => str_starts_with((string)$key, $minute . ':'), ARRAY_FILTER_USE_BOTH);
        $rate['windows'][$rateKey] = $count + 1;
        if (count($rate['windows']) > 120) $rate['windows'] = array_slice($rate['windows'], -120, null, true);
        cms_social_json_write($ratePath, $rate);
        $queueItems = cms_social_queue_items();
        $resolveSchedule = static function () use ($destinationScheduleEnabled, $destinationSchedule, $producerScheduled): DateTimeImmutable {
            if ($destinationScheduleEnabled) {
                $destinationTimezone = new DateTimeZone((string)($destinationSchedule['timezone'] ?? 'Asia/Tehran'));
                return new DateTimeImmutable(cms_social_schedule_next_slot(), $destinationTimezone);
            }
            if (!$producerScheduled instanceof DateTimeImmutable) throw new RuntimeException('زمان انتشار مرکز عملیات معتبر نیست.');
            return $producerScheduled;
        };
        foreach ($queueItems as $existing) {
            if ((string)($existing['producer_id'] ?? '') !== (string)$producer['producer_id']
                || ($existing['producer_source_id'] ?? '') !== $sourceId) continue;
            if (!is_string($existing['producer_source_hash'] ?? null) || !hash_equals($existing['producer_source_hash'], $sourceHash)) {
                cms_social_ingest_response(409, ['ok' => false, 'message' => 'شناسه منبع قبلاً با محتوای متفاوت ثبت شده است.']);
            }
            $existingFile = (string)$existing['_file'];
            if (($existing['status'] ?? '') === 'cancelled') {
                $scheduled = $resolveSchedule();
                unset($existing['_file'], $existing['_path']);
                $existing['status'] = 'queued';
                $existing['schedule_at'] = $scheduled->format(DATE_ATOM);
                $existing['attempts'] = 0;
                $existing['retry_count'] = 0;
                $existing['results'] = [];
                $existing['last_error'] = '';
                $existing['updated_at'] = gmdate(DATE_ATOM);
                unset($existing['started_at'], $existing['finished_at']);
                cms_social_queue_write($existingFile, $existing);
                cms_social_ingest_response(200, ['ok' => true, 'duplicate' => false, 'reactivated' => true, 'queue_file' => $existingFile, 'status' => 'queued', 'schedule_at' => $existing['schedule_at'], 'media_public_id' => (string)($existing['image']['public_id'] ?? '')]);
            }
            cms_social_ingest_response(200, ['ok' => true, 'duplicate' => true, 'queue_file' => $existingFile, 'status' => (string)$existing['status'], 'schedule_at' => (string)$existing['schedule_at'], 'media_public_id' => (string)($existing['image']['public_id'] ?? '')]);
        }
        foreach ($queueItems as $existing) {
            if ((string)($existing['producer_id'] ?? '') !== (string)$producer['producer_id']
                || ($existing['producer_article_file'] ?? '') !== $sourceArticle
                || ($existing['producer_source_id'] ?? '') === $sourceId
                || ($existing['status'] ?? '') !== 'queued') continue;
            $existingFile = (string)$existing['_file'];
            unset($existing['_file'], $existing['_path']);
            $existing['status'] = 'cancelled';
            $existing['last_error'] = 'با نسخه جدیدتر مقاله از مرکز عملیات جایگزین شد.';
            $existing['updated_at'] = gmdate(DATE_ATOM);
            cms_social_queue_write($existingFile, $existing);
        }
        $scheduled = $resolveSchedule();
        $pdo = cms_auth_db();
        $media = cms_media_repository_create($pdo, (int)$producer['owner_user_id'], $upload, cms_media_alt_text_validate($altText));

        $stamp = gmdate('Ymd-His');
        $hash = substr(hash('sha256', (string)$producer['owner_user_id'] . ':' . $sourceId), 0, 8);
        $queueFile = '';
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $sequence = str_pad((string)random_int(1, 999), 3, '0', STR_PAD_LEFT);
            $candidate = $stamp . '-' . $hash . '-' . $sequence . '-social.json';
            if (!is_file(cms_social_queue_directory() . DIRECTORY_SEPARATOR . $candidate) && !is_link(cms_social_queue_directory() . DIRECTORY_SEPARATOR . $candidate)) { $queueFile = $candidate; break; }
        }
        if ($queueFile === '') throw new RuntimeException('شناسه یکتای صف مقصد ساخته نشد.');
        $queueItem = [
            'schema_version' => 1,
            'queue_type' => 'social',
            'title' => trim($title),
            'social_title' => trim($socialTitle),
            'article_url' => $articleUrl,
            'article_file' => 'remote-' . substr(hash('sha256', $sourceId), 0, 24) . '.json',
            'producer_id' => (string)$producer['producer_id'],
            'producer_source_id' => $sourceId,
            'producer_article_file' => $sourceArticle,
            'producer_source_hash' => $sourceHash,
            'created_at' => gmdate(DATE_ATOM),
            'schedule_at' => $scheduled->format(DATE_ATOM),
            'schedule_policy' => $destinationScheduleEnabled ? 'destination_schedule' : 'absolute',
            'timezone' => $scheduled->getTimezone()->getName(),
            'channels' => array_values($channels),
            'all_channels' => array_values($channels),
            'social_content' => $socialContent,
            'image' => ['public_id' => (string)$media['public_id'], 'alt_text' => (string)$media['alt_text']],
            'status' => 'queued',
            'attempts' => 0,
            'retry_count' => 0,
        ];
        cms_social_queue_write($queueFile, $queueItem);
        cms_security_audit_log('social_queue_received', 'producer-' . (int)$producer['owner_user_id'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        cms_social_ingest_response(201, ['ok' => true, 'duplicate' => false, 'queue_file' => $queueFile, 'status' => 'queued', 'schedule_at' => $queueItem['schedule_at'], 'media_public_id' => $media['public_id']]);
    } finally {
        cms_social_queue_unlock($lock);
    }
} catch (InvalidArgumentException $exception) {
    cms_social_ingest_response(422, ['ok' => false, 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('Social queue ingest failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
    cms_social_ingest_response(500, ['ok' => false, 'message' => 'ثبت پست در صف مقصد انجام نشد.']);
}
