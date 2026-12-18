<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

function ig_image_json(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ig_image_find_public_url($value): string
{
    if (!is_array($value)) return '';
    foreach (['public_url', 'image_url', 'file_url', 'download_url', 'url', 'src'] as $key) {
        $candidate = $value[$key] ?? null;
        if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)
            && strtolower((string)parse_url($candidate, PHP_URL_SCHEME)) === 'https') return $candidate;
    }
    foreach ($value as $child) {
        if (is_array($child)) {
            $found = ig_image_find_public_url($child);
            if ($found !== '') return $found;
        }
    }
    return '';
}

function ig_image_safe_public_ip(string $ip): bool {
    $packed = @inet_pton($ip);
    if ($packed === false || (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff")) return false;
    return filter_var($ip, FILTER_VALIDATE_IP, (strlen($packed) === 16 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4) | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}
function ig_image_public_host_resolution(string $host): array
{
    $host = strtolower($host);
    if ($host !== rtrim($host, '.')) throw new RuntimeException('نام دامنه تصویر با نقطه پایانی مجاز نیست.');
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
        throw new RuntimeException('دامنه تصویر برای دریافت امن معتبر نیست.');
    }

    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (ig_image_safe_public_ip($host)) {
            return [];
        }
        throw new RuntimeException('آدرس شبکه خصوصی یا IP غیرمجاز است.');
    }

    if (preg_match('/[^a-z0-9.-]/', $host) || strpos($host, '.') === false) {
        throw new RuntimeException('نام دامنه تصویر معتبر نیست.');
    }

    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    $ips = [];
    foreach (is_array($records) ? $records : [] as $record) {
        $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
        if ($ip === '') continue;
        if (!ig_image_safe_public_ip($ip)) {
            throw new RuntimeException('دامنه تصویر به نشانی شبکه خصوصی یا غیرمجاز متصل است.');
        }
        $ips[] = $ip;
    }
    $ips = array_values(array_unique($ips));
    if (!$ips) throw new RuntimeException('نشانی عمومی دامنه تصویر قابل تأیید نیست.');

    $resolve = [];
    foreach ($ips as $ip) {
        $resolve[] = strpos($ip, ':') !== false ? $host . ':443:[' . $ip . ']' : $host . ':443:' . $ip;
    }
    return $resolve;
}

function ig_image_curl(string $url, array $headers, $body = null, string $method = 'GET', int $timeout = 90, array $resolve = []): array
{
    if (!function_exists('curl_init')) throw new RuntimeException('افزونه cURL در PHP فعال نیست.');
    $ch = curl_init($url);
    $responseBody = '';
    $maxResponseBytes = 10 * 1024 * 1024;
    $opts = [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_MAXFILESIZE => $maxResponseBytes,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, $maxResponseBytes): int {
            if (strlen($responseBody) + strlen($chunk) > $maxResponseBytes) return 0;
            $responseBody .= $chunk;
            return strlen($chunk);
        }
    ];
    if ($resolve) {
        $opts[CURLOPT_RESOLVE] = $resolve;
    }
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = $body;
    curl_setopt_array($ch, $opts);
    $ok = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($ok !== true) throw new RuntimeException('ارتباط با سرویس برقرار نشد یا پاسخ از سقف ۱۰ مگابایت بیشتر بود: ' . $err);
    return ['status' => $status, 'body' => $responseBody];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    ig_image_json(405, ['success' => false, 'message' => 'درخواست نامعتبر است.']);
}
$csrfToken = $_POST['_csrf_token'] ?? null;
if (!is_string($csrfToken) || !csrf_is_valid($csrfToken)) {
    ig_image_json(403, ['success' => false, 'message' => 'نشست فرم منقضی شده؛ صفحه را تازه‌سازی کن.']);
}
if (!$pdo instanceof PDO) ig_image_json(500, ['success' => false, 'message' => 'دیتابیس در دسترس نیست.']);
auth_ensure_schema($pdo);
$currentUser = auth_current_user($pdo);
if (!$currentUser) { ig_image_json(401, ['success' => false, 'message' => 'برای دسترسی وارد حساب کاربری شوید.']); }
if (($currentUser['role'] ?? '') === 'admin') { ig_image_json(403, ['success' => false, 'message' => 'این بخش فقط برای کاربران عادی در دسترس است.']); }

$temp = '';
try {
    $siteUrl = rtrim(trim(tenant_setting_get($pdo, (int)$currentUser['id'], 'wp_site_url')), '/');
    $siteHost = strtolower((string)parse_url($siteUrl, PHP_URL_HOST));
    if ($siteHost !== rtrim($siteHost, '.')) throw new RuntimeException('نام دامنه وردپرس با نقطه پایانی مجاز نیست.');
    if ($siteHost === '') throw new RuntimeException('آدرس وردپرس معتبر نیست.');

    $sourceUrlInput = $_POST['source_image_url'] ?? null;
    if (!is_string($sourceUrlInput) || strlen($sourceUrlInput) > 2048) throw new RuntimeException('آدرس تصویر اصلی معتبر نیست.');
    $sourceUrl = trim($sourceUrlInput);
    if (!filter_var($sourceUrl, FILTER_VALIDATE_URL)) throw new RuntimeException('آدرس تصویر اصلی دریافت نشد.');
    $sourceScheme = strtolower((string)parse_url($sourceUrl, PHP_URL_SCHEME));
    $sourceHost = strtolower((string)parse_url($sourceUrl, PHP_URL_HOST));
    $sourcePort = (int)(parse_url($sourceUrl, PHP_URL_PORT) ?: 443);
    if ($sourceScheme !== 'https' || $sourceHost !== $siteHost || $sourcePort !== 443
        || parse_url($sourceUrl, PHP_URL_USER) !== null || parse_url($sourceUrl, PHP_URL_PASS) !== null) {
        throw new RuntimeException('برای امنیت، فقط تصویر HTTPS روی دامنه متصل وردپرس و پورت استاندارد پذیرفته می‌شود.');
    }

    // Resolve once, reject private/reserved destinations, and pin cURL to the
    // validated public IPs so DNS changes cannot redirect this request internally.
    $sourceResolve = ig_image_public_host_resolution($sourceHost);
    $sourceResponse = ig_image_curl($sourceUrl, ['Accept: image/jpeg,image/png,image/webp'], null, 'GET', 90, $sourceResolve);
    if ($sourceResponse['status'] < 200 || $sourceResponse['status'] >= 300 || strlen($sourceResponse['body']) < 1000) {
        throw new RuntimeException('دریافت تصویر اصلی از وردپرس ناموفق بود (HTTP ' . $sourceResponse['status'] . ').');
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg') || !function_exists('imagecopyresampled')) {
        throw new RuntimeException('افزونه GD در PHP فعال نیست؛ برای آماده‌سازی تصویر اینستاگرام، GD را فعال کن.');
    }

    $imageInfo = @getimagesizefromstring($sourceResponse['body']);
    if (!is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1])) {
        throw new RuntimeException('ابعاد تصویر اصلی قابل تشخیص نیست.');
    }
    $allowedImageTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG];
    if (defined('IMAGETYPE_WEBP')) $allowedImageTypes[] = IMAGETYPE_WEBP;
    if (!in_array((int)($imageInfo[2] ?? 0), $allowedImageTypes, true)
        || !in_array(strtolower((string)($imageInfo['mime'] ?? '')), ['image/jpeg', 'image/png', 'image/webp'], true)) {
        throw new RuntimeException('فرمت تصویر اصلی باید JPEG، PNG یا WebP باشد.');
    }
    $sourceWidth = (int)$imageInfo[0];
    $sourceHeight = (int)$imageInfo[1];
    if ($sourceWidth > 12000 || $sourceHeight > 12000 || ($sourceWidth * $sourceHeight) > 12000000) {
        throw new RuntimeException('ابعاد تصویر اصلی از سقف مجاز پردازش بیشتر است.');
    }
    $src = imagecreatefromstring($sourceResponse['body']);
    if (!$src) throw new RuntimeException('فایل تصویر اصلی قابل خواندن نیست.');
    $sw = imagesx($src);
    $sh = imagesy($src);
    $targetRatio = 4 / 5;
    $sourceRatio = $sw / max(1, $sh);
    if ($sourceRatio > $targetRatio) {
        $cropW = (int)round($sh * $targetRatio);
        $cropH = $sh;
        $cropX = (int)(($sw - $cropW) / 2);
        $cropY = 0;
    } else {
        $cropW = $sw;
        $cropH = (int)round($sw / $targetRatio);
        $cropX = 0;
        $cropY = (int)(($sh - $cropH) / 2);
    }
    $crop = imagecrop($src, ['x' => $cropX, 'y' => $cropY, 'width' => $cropW, 'height' => $cropH]);
    imagedestroy($src);
    if (!$crop) throw new RuntimeException('آماده‌سازی برش ۴:۵ تصویر ناموفق بود.');

    $dest = imagecreatetruecolor(1080, 1350);
    imagecopyresampled($dest, $crop, 0, 0, 0, 0, 1080, 1350, imagesx($crop), imagesy($crop));
    imagedestroy($crop);

    $temp = tempnam(sys_get_temp_dir(), 'ig-shared-image-');
    if (!$temp || !@chmod($temp, 0600) || !imagejpeg($dest, $temp, 91)) {
        imagedestroy($dest);
        throw new RuntimeException('ساخت فایل JPEG اینستاگرام ناموفق بود.');
    }
    imagedestroy($dest);
    $maxUploadBytes = 4 * 1024 * 1024;
    $tempSize = @filesize($temp);
    if (!is_int($tempSize) || $tempSize < 1000 || $tempSize > $maxUploadBytes) {
        throw new RuntimeException('حجم تصویر بیشتر از سقف ۴ مگابایت Chirpie است یا فایل نهایی معتبر نیست.');
    }
    $tempHandle = @fopen($temp, 'rb');
    if (!$tempHandle) throw new RuntimeException('خواندن فایل JPEG نهایی ناموفق بود.');
    try {
        $tempStat = @fstat($tempHandle);
        if (!is_array($tempStat) || (($tempStat['mode'] & 0170000) !== 0100000)) {
            throw new RuntimeException('فایل JPEG نهایی معتبر نیست.');
        }
        $bytes = stream_get_contents($tempHandle, $maxUploadBytes + 1);
    } finally {
        fclose($tempHandle);
    }
    if (!is_string($bytes) || strlen($bytes) < 1000 || strlen($bytes) > $maxUploadBytes) {
        throw new RuntimeException('فایل JPEG نهایی از سقف مجاز عبور کرده یا معتبر نیست.');
    }

    $chirpieKey = trim(tenant_setting_get($pdo, (int)$currentUser['id'], 'chirpie_api_key'));
    if ($chirpieKey === '') throw new RuntimeException('کلید Chirpie را در بخش اتصال اینستاگرام ذخیره کن.');
    $filename = 'instagram-shared-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.jpg';
    $chirpieResolve = ig_image_public_host_resolution('chirpie.ai');
    $upload = ig_image_curl(
        'https://chirpie.ai/api/v1/media',
        ['Authorization: Bearer ' . $chirpieKey, 'Accept: application/json'],
        ['file' => new CURLFile($temp, 'image/jpeg', $filename)],
        'POST',
        90,
        $chirpieResolve
    );
    $media = json_decode($upload['body'], true);
    $mediaData = is_array($media) ? ($media['data'] ?? []) : [];
    if ($upload['status'] < 200 || $upload['status'] >= 300 || empty($mediaData['id'])) {
        throw new RuntimeException('آپلود نسخه اینستاگرام به Chirpie ناموفق بود (HTTP ' . $upload['status'] . '). ' . (string)($media['error']['message'] ?? ''));
    }

    ig_image_json(200, [
        'success' => true,
        'media_id' => (string)$mediaData['id'],
        'media_url' => ig_image_find_public_url(is_array($mediaData) ? $mediaData : []),
        'width' => 1080,
        'height' => 1350,
        'format' => 'image/jpeg',
        'reused_source_image' => true
    ]);
} catch (Throwable $e) {
    error_log('[Instagram shared image preparation] ' . $e->getMessage());
    ig_image_json(422, ['success' => false, 'message' => $e->getMessage()]);
} finally {
    if (is_string($temp) && $temp !== '' && is_file($temp)) @unlink($temp);
}
