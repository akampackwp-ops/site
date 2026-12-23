<?php
declare(strict_types=1);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/social_queue.php';
require_once dirname(__DIR__) . '/app/media_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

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

if (!in_array(strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0])), ['application/json'], true)) {
    cms_social_ingest_response(415, ['ok' => false, 'message' => 'Content-Type must be application/json.']);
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

$raw = file_get_contents('php://input', false, null, 0, 16777217);
if (!is_string($raw) || $raw === '' || strlen($raw) > 16777216) cms_social_ingest_response(413, ['ok' => false, 'message' => 'حجم بسته ارسال معتبر نیست.']);
try {
    $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    cms_social_ingest_response(400, ['ok' => false, 'message' => 'ساختار JSON بسته ارسال معتبر نیست.']);
}
if (!is_array($payload) || array_is_list($payload) || ($payload['schema_version'] ?? null) !== 1) {
    cms_social_ingest_response(422, ['ok' => false, 'message' => 'نسخه یا ساختار بسته ارسال معتبر نیست.']);
}

$sourceId = $payload['source_id'] ?? null;
$sourceHash = $payload['source_hash'] ?? null;
$title = $payload['title'] ?? null;
$scheduleAt = $payload['schedule_at'] ?? null;
$channels = $payload['channels'] ?? null;
$socialContent = $payload['social_content'] ?? null;
$image = $payload['image'] ?? null;
if (!is_string($sourceId) || preg_match('/\\A[a-zA-Z0-9._:-]{1,128}\\z/D', $sourceId) !== 1
    || !is_string($sourceHash) || preg_match('/\\A[a-f0-9]{64}\\z/D', $sourceHash) !== 1
    || !is_string($title) || trim($title) === '' || strlen($title) > 500
    || !is_string($scheduleAt) || !is_array($channels) || !array_is_list($channels)
    || $channels === [] || count($channels) > 5 || !is_array($socialContent) || array_is_list($socialContent)
    || !is_array($image) || array_is_list($image)) {
    cms_social_ingest_response(422, ['ok' => false, 'message' => 'فیلدهای اصلی بسته ارسال معتبر نیستند.']);
}
try {
    $scheduled = new DateTimeImmutable($scheduleAt);
    if ($scheduled->getTimestamp() < time() - 300 || $scheduled->getTimestamp() > time() + 31536000) throw new InvalidArgumentException('زمان انتشار باید از اکنون تا یک سال آینده باشد.');
    $platforms = cms_social_platforms();
    $summary = cms_social_connections_summary();
    $seen = [];
    foreach ($channels as $channel) {
        if (!is_string($channel) || !isset($platforms[$channel]) || isset($seen[$channel])) throw new InvalidArgumentException('فهرست شبکه‌های مقصد معتبر نیست.');
        $seen[$channel] = true;
        if (empty($summary[$channel]['enabled']) || empty($summary[$channel]['configured'])) throw new InvalidArgumentException('یکی از شبکه‌های مقصد فعال یا متصل نیست: ' . $platforms[$channel]['label']);
        cms_social_caption($socialContent, $channel);
    }
    $filename = $image['filename'] ?? null;
    $mime = $image['mime_type'] ?? null;
    $altText = $image['alt_text'] ?? '';
    $encoded = $image['data_base64'] ?? null;
    if (!is_string($filename) || $filename === '' || strlen($filename) > 180 || preg_match('/[\\x00-\\x1F\\x7F\\/\\\\]/', $filename) === 1
        || !is_string($mime) || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
        || !is_string($altText) || !is_string($encoded) || strlen($encoded) > 14680064) {
        throw new InvalidArgumentException('اطلاعات تصویر بسته ارسال معتبر نیست.');
    }
    $imageBytes = base64_decode($encoded, true);
    if (!is_string($imageBytes) || $imageBytes === '' || strlen($imageBytes) > 11000000) throw new InvalidArgumentException('داده تصویر معتبر نیست یا از سقف حجم بیشتر است.');
    $lock = cms_social_queue_lock();
    if ($lock === false) cms_social_ingest_response(409, ['ok' => false, 'message' => 'صف مقصد در حال پردازش است؛ کمی بعد دوباره ارسال کن.']);
    try {
        foreach (cms_social_queue_items() as $existing) {
            if ((int)($existing['producer_id'] ?? 0) !== (int)$producer['owner_user_id']
                || ($existing['producer_source_id'] ?? '') !== $sourceId) continue;
            if (!is_string($existing['producer_source_hash'] ?? null) || !hash_equals($existing['producer_source_hash'], $sourceHash)) {
                cms_social_ingest_response(409, ['ok' => false, 'message' => 'شناسه منبع قبلاً با محتوای متفاوت ثبت شده است.']);
            }
            cms_social_ingest_response(200, ['ok' => true, 'duplicate' => true, 'queue_file' => (string)$existing['_file'], 'status' => (string)$existing['status']]);
        }

        $temporary = tempnam(sys_get_temp_dir(), 'kaveh-social-');
        if (!is_string($temporary) || $temporary === '') throw new RuntimeException('فایل موقت تصویر ساخته نشد.');
        try {
            if (file_put_contents($temporary, $imageBytes, LOCK_EX) !== strlen($imageBytes)) throw new RuntimeException('ذخیره موقت تصویر کامل نشد.');
            if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) throw new RuntimeException('مجوز فایل موقت تصویر معتبر نیست.');
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detectedMime = $finfo->file($temporary);
            if (!is_string($detectedMime) || $detectedMime !== $mime) throw new InvalidArgumentException('نوع واقعی فایل تصویر با نوع اعلام‌شده مطابقت ندارد.');
            $pdo = cms_auth_db();
            $media = cms_media_repository_create($pdo, (int)$producer['owner_user_id'], [
                'name' => $filename, 'type' => $mime, 'tmp_name' => $temporary,
                'error' => UPLOAD_ERR_OK, 'size' => strlen($imageBytes),
            ], cms_media_alt_text_validate($altText));
        } finally {
            if (is_file($temporary) && !is_link($temporary)) @unlink($temporary);
        }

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
            'article_file' => 'remote-' . substr(hash('sha256', $sourceId), 0, 24) . '.json',
            'producer_id' => (int)$producer['owner_user_id'],
            'producer_source_id' => $sourceId,
            'producer_source_hash' => $sourceHash,
            'created_at' => gmdate(DATE_ATOM),
            'schedule_at' => $scheduled->format(DATE_ATOM),
            'schedule_policy' => 'absolute',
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
        cms_social_ingest_response(201, ['ok' => true, 'duplicate' => false, 'queue_file' => $queueFile, 'status' => 'queued', 'media_public_id' => $media['public_id']]);
    } finally {
        cms_social_queue_unlock($lock);
    }
} catch (InvalidArgumentException $exception) {
    cms_social_ingest_response(422, ['ok' => false, 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('Social queue ingest failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
    cms_social_ingest_response(500, ['ok' => false, 'message' => 'ثبت پست در صف مقصد انجام نشد.']);
}
