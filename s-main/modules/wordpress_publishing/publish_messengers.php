<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';
require_once dirname(__DIR__, 2) . '/app/secret_store.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

function messenger_publish_json(int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function messenger_public_ip_is_safe(string $ip): bool {
    $packed = @inet_pton($ip);
    if ($packed === false) return false;
    // IPv4-mapped IPv6 can bypass assumptions made by IPv4-only range checks.
    if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") return false;
    $flags = strlen($packed) === 16 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;
    return filter_var($ip, FILTER_VALIDATE_IP, $flags | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}
function messenger_public_url_resolve(string $url): array {
    if (!filter_var($url, FILTER_VALIDATE_URL)) throw new RuntimeException('آدرس مقصد معتبر نیست.');
    $parts = parse_url($url);
    if (!is_array($parts)) throw new RuntimeException('آدرس مقصد معتبر نیست.');
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
    if ($host !== rtrim($host, '.')) throw new RuntimeException('نام دامنه مقصد با نقطه پایانی مجاز نیست.');
    $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['fragment']) || ($scheme === 'https' && $port !== 443) || ($scheme === 'http' && $port !== 80)
        || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
        throw new RuntimeException('آدرس مقصد یا پورت آن مجاز نیست.');
    }
    $resolve = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (!messenger_public_ip_is_safe($host)) {
            throw new RuntimeException('آدرس مقصد به IP خصوصی یا رزروشده اشاره می‌کند.');
        }
    } else {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (!is_array($records) || !$records) throw new RuntimeException('IP عمومی مقصد قابل تأیید نیست.');
        foreach ($records as $record) {
            $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
            if ($ip === '') continue;
            if (!messenger_public_ip_is_safe($ip)) {
                throw new RuntimeException('دامنه مقصد به IP خصوصی یا رزروشده متصل است.');
            }
            $resolve[] = $host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip);
        }
        $resolve = array_values(array_unique($resolve));
        if (!$resolve) throw new RuntimeException('IP عمومی مقصد قابل تأیید نیست.');
    }
    return $resolve;
}
function messenger_publish_curl(string $url, array $options): array {
    $parts = parse_url($url);
    $scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
    $protocols = (int)($options[CURLOPT_PROTOCOLS] ?? CURLPROTO_HTTPS);
    if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true)
        || ($scheme === 'https' && !($protocols & CURLPROTO_HTTPS))
        || ($scheme === 'http' && !($protocols & CURLPROTO_HTTP))) {
        return ['raw' => '', 'error' => 'پروتکل مقصد درخواست مجاز نیست.', 'status' => 0];
    }
    // Resolve and pin every outbound request, including fixed provider API hosts.
    $validatedResolve = messenger_public_url_resolve($url);
    if ($validatedResolve !== []) $options[CURLOPT_RESOLVE] = $validatedResolve;
    $maxResponseBytes = max(1, min((int)($options[CURLOPT_MAXFILESIZE] ?? 1048576), 16 * 1024 * 1024));
    $timeout = max(5, min((int)($options[CURLOPT_TIMEOUT] ?? 45), 90));
    $raw = '';
    $tooLarge = false;
    $ch = curl_init($url);
    $safeOptions = [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => $protocols,
        CURLOPT_MAXFILESIZE => $maxResponseBytes,
        CURLOPT_WRITEFUNCTION => static function ($curl, $chunk) use (&$raw, &$tooLarge, $maxResponseBytes) {
            $length = strlen($chunk);
            if (strlen($raw) + $length > $maxResponseBytes) {
                $tooLarge = true;
                return 0;
            }
            $raw .= $chunk;
            return $length;
        },
    ];
    curl_setopt_array($ch, array_replace($options, $safeOptions));
    $ok = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($tooLarge || stripos($error, 'file size') !== false) $error = 'پاسخ سرویس از سقف حجم مجاز بیشتر بود.';
    elseif ($ok !== true && $error === '') $error = 'دریافت پاسخ از سرویس ناموفق بود.';
    return ['raw' => $raw, 'error' => $error, 'status' => $status];
}
function messenger_publish_api_ok(array $response, string $platform): bool {
    if ($response['error'] !== '' || $response['status'] < 200 || $response['status'] >= 300) return false;
    $data = json_decode($response['raw'], true);
    if (!is_array($data)) return false;
    return $platform === 'rubika'
        ? strtoupper((string)($data['status'] ?? '')) === 'OK'
        : !empty($data['ok']);
}
function messenger_publish_send(string $platform, string $token, string $channelId, string $imagePath, string $caption): array {
    $file = new CURLFile($imagePath, 'image/jpeg', 'article.jpg');
    if (in_array($platform, ['telegram', 'bale'], true)) {
        if ($platform === 'telegram') {
            if (($GLOBALS['messenger_personal_bot'] ?? false) === true) {
                $base = 'https://api.telegram.org/bot';
                $requestHeaders = [];
            } else {
                $gatewayKey = trim(app_secret_get('telegram_gateway_key'));
                if ($gatewayKey === '') return ['ok' => false, 'message' => 'Gateway تلگرام در تنظیمات مدیر پیکربندی نشده است.'];
                $base = 'https://kavehai.lexounwp.workers.dev/bot';
                $requestHeaders = ['X-Gateway-Key: ' . $gatewayKey];
            }
        } else {
            $base = 'https://tapi.bale.ai/bot';
            $requestHeaders = [];
        }
        $requestOptions = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['chat_id' => $channelId, 'caption' => $caption, 'photo' => $file],
        ];
        if ($requestHeaders) $requestOptions[CURLOPT_HTTPHEADER] = $requestHeaders;
        $response = messenger_publish_curl($base . rawurlencode($token) . '/sendPhoto', $requestOptions);
        if (messenger_publish_api_ok($response, $platform)) return ['ok' => true, 'message' => 'تصویر و متن ارسال شد.'];
        $data = json_decode($response['raw'], true);
        $detail = is_array($data) ? (string)($data['description'] ?? $data['message'] ?? '') : '';
        return ['ok' => false, 'message' => $response['error'] !== '' ? $response['error'] : ($detail ?: 'خطای API (HTTP ' . $response['status'] . ').')];
    }
    if ($platform === 'eitaa') {
        $response = messenger_publish_curl('https://eitaayar.ir/api/' . rawurlencode($token) . '/sendFile', [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['chat_id' => $channelId, 'caption' => $caption, 'file' => $file],
        ]);
        if (messenger_publish_api_ok($response, $platform)) return ['ok' => true, 'message' => 'تصویر و متن ارسال شد.'];
        $data = json_decode($response['raw'], true);
        $detail = is_array($data) ? (string)($data['description'] ?? $data['message'] ?? $data['error'] ?? '') : '';
        return ['ok' => false, 'message' => $response['error'] !== '' ? $response['error'] : ($detail ?: 'خطای API (HTTP ' . $response['status'] . ').')];
    }
    if ($platform === 'rubika') {
        $base = 'https://botapi.rubika.ir/v3/' . rawurlencode($token) . '/';
        $request = messenger_publish_curl($base . 'requestSendFile', [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['type' => 'Image'], JSON_UNESCAPED_UNICODE),
        ]);
        $requestData = json_decode($request['raw'], true);
        $uploadUrl = is_array($requestData) ? (string)($requestData['data']['upload_url'] ?? $requestData['upload_url'] ?? '') : '';
        if ($request['error'] !== '' || $request['status'] < 200 || $request['status'] >= 300 || $uploadUrl === '') {
            $detail = is_array($requestData) ? (string)($requestData['status_det'] ?? $requestData['message'] ?? '') : '';
            return ['ok' => false, 'message' => $request['error'] ?: ($detail ?: 'روبیکا لینک آپلود تصویر را نداد.')];
        }
        $uploadResolve = messenger_public_url_resolve($uploadUrl);
        $upload = messenger_publish_curl($uploadUrl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['file' => $file],
            CURLOPT_TIMEOUT => 60,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_MAXFILESIZE => 16777216,
            CURLOPT_RESOLVE => $uploadResolve,
        ]);
        $uploadData = json_decode($upload['raw'], true);
        $fileId = is_array($uploadData) ? (string)($uploadData['data']['file_id'] ?? $uploadData['file_id'] ?? '') : '';
        if ($upload['error'] !== '' || $upload['status'] < 200 || $upload['status'] >= 300 || $fileId === '') {
            return ['ok' => false, 'message' => $upload['error'] ?: 'آپلود تصویر در روبیکا ناموفق بود.'];
        }
        $send = messenger_publish_curl($base . 'sendFile', [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['chat_id' => $channelId, 'file_id' => $fileId, 'text' => $caption], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        if (messenger_publish_api_ok($send, $platform)) return ['ok' => true, 'message' => 'تصویر و متن ارسال شد.'];
        $sendData = json_decode($send['raw'], true);
        $detail = is_array($sendData) ? (string)($sendData['status_det'] ?? $sendData['message'] ?? '') : '';
        return ['ok' => false, 'message' => $send['error'] ?: ($detail ?: 'خطای API روبیکا (HTTP ' . $send['status'] . ').')];
    }
    return ['ok' => false, 'message' => 'پیام‌رسان ناشناخته است.'];
}

if (!$pdo instanceof PDO) messenger_publish_json(500, ['success' => false, 'message' => 'دیتابیس در دسترس نیست.']);
auth_ensure_schema($pdo);
$currentUser = auth_current_user($pdo);
if (!$currentUser || ($currentUser['role'] ?? '') === 'admin') messenger_publish_json(403, ['success' => false, 'message' => 'دسترسی مجاز نیست.']);
$userId = (int)$currentUser['id'];
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') messenger_publish_json(405, ['success' => false, 'message' => 'درخواست نامعتبر است.']);
if (!csrf_is_valid($_POST['csrf_token'] ?? null)) messenger_publish_json(403, ['success' => false, 'message' => 'نشست فرم منقضی شده؛ صفحه را تازه‌سازی کنید.']);
tenant_settings_ensure_schema($pdo);

$tmp = '';
try {
    $titleInput = $_POST['article_title'] ?? null;
    $articleUrlInput = $_POST['article_url'] ?? null;
    $imageUrlInput = $_POST['image_url'] ?? null;
    if (!is_string($titleInput) || !is_string($articleUrlInput) || !is_string($imageUrlInput)) {
        throw new RuntimeException('ساختار اطلاعات مقاله معتبر نیست.');
    }
    $title = trim($titleInput);
    $articleUrl = trim($articleUrlInput);
    $imageUrl = trim($imageUrlInput);
    if ($title === '' || mb_strlen($title, 'UTF-8') > 500 || strlen($articleUrl) > 2048 || strlen($imageUrl) > 2048
        || !filter_var($articleUrl, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($articleUrl, PHP_URL_SCHEME)), ['http', 'https'], true)) {
        throw new RuntimeException('عنوان یا لینک مقاله معتبر نیست.');
    }
    if (!filter_var($imageUrl, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($imageUrl, PHP_URL_SCHEME)), ['http', 'https'], true)) {
        throw new RuntimeException('تصویر اصلی مقاله معتبر نیست.');
    }

    tenant_settings_ensure_schema($pdo);
    $settings = tenant_messenger_get_all($pdo, $userId);

    $tmp = tempnam(sys_get_temp_dir(), 'smai_article_');
    if ($tmp === false) throw new RuntimeException('ساخت فایل موقت تصویر ناموفق بود.');
    $imageResolve = messenger_public_url_resolve($imageUrl);
    $download = messenger_publish_curl($imageUrl, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 45, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_MAXFILESIZE => 15728640, CURLOPT_RESOLVE => $imageResolve]);
    if ($download['error'] !== '' || $download['status'] < 200 || $download['status'] >= 300 || strlen($download['raw']) < 100) {
        throw new RuntimeException('دریافت تصویر مقاله ناموفق بود: ' . ($download['error'] ?: 'HTTP ' . $download['status']));
    }
    if (strlen($download['raw']) > 15 * 1024 * 1024) throw new RuntimeException('حجم تصویر مقاله بیشتر از ۱۵ مگابایت است.');
    $imageInfo = @getimagesizefromstring($download['raw']);
    if (!is_array($imageInfo) || !in_array((string)($imageInfo['mime'] ?? ''), ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) throw new RuntimeException('آدرس واردشده فایل تصویر معتبر برنگرداند.');
    $imageWidth = (int)($imageInfo[0] ?? 0);
    $imageHeight = (int)($imageInfo[1] ?? 0);
    if ($imageWidth < 1 || $imageHeight < 1 || $imageWidth > 6000 || $imageHeight > 6000 || $imageWidth * $imageHeight > 25000000) {
        throw new RuntimeException('ابعاد تصویر مقاله از محدوده مجاز بیشتر است.');
    }
    $writtenBytes = file_put_contents($tmp, $download['raw'], LOCK_EX);
    if ($writtenBytes !== strlen($download['raw']) || !@chmod($tmp, 0600)) {
        throw new RuntimeException('ذخیره امن تصویر موقت ناموفق بود.');
    }

    $caption = $title . "\n\n" . $articleUrl;
    $labels = ['telegram' => 'تلگرام', 'eitaa' => 'ایتا', 'bale' => 'بله', 'rubika' => 'روبیکا'];
    $results = [];
    foreach ($labels as $platform => $label) {
        $connection = $settings[$platform] ?? null;
        if (!is_array($connection) || trim((string)($connection['personal_credential'] ?? $connection['credential'] ?? '')) === '' || trim((string)($connection['channel_id'] ?? '')) === '') {
            $results[$platform] = ['label' => $label, 'ok' => false, 'message' => 'اتصال تنظیم نشده است.'];
            continue;
        }
        try {
            $GLOBALS['messenger_personal_bot'] = (($connection['personal_bot'] ?? '0') === '1');
            if ($GLOBALS['messenger_personal_bot'] && trim((string)($connection['credential'] ?? '')) === '') {
                $results[$platform] = ['label' => $label, 'ok' => false, 'message' => 'توکن ربات شخصی ذخیره نشده است.'];
            } else {
                $sendCredential = $GLOBALS['messenger_personal_bot'] ? (string)($connection['personal_credential'] ?? $connection['credential'] ?? '') : (string)($connection['credential'] ?? '');
                $results[$platform] = ['label' => $label] + messenger_publish_send($platform, $sendCredential, (string)$connection['channel_id'], $tmp, $caption);
            }
            $GLOBALS['messenger_personal_bot'] = false;
        } catch (Throwable $sendError) {
            $results[$platform] = ['label' => $label, 'ok' => false, 'message' => $sendError->getMessage()];
        }
    }
    $successCount = count(array_filter($results, static fn($r) => !empty($r['ok'])));
    if ($tmp !== '' && is_file($tmp)) { @unlink($tmp); $tmp = ''; }
    messenger_publish_json(200, ['success' => $successCount === count($labels), 'results' => $results, 'success_count' => $successCount]);
} catch (Throwable $e) {
    if ($tmp !== '' && is_file($tmp)) { @unlink($tmp); $tmp = ''; }
    messenger_publish_json(500, ['success' => false, 'message' => $e->getMessage()]);
} finally {
    if ($tmp !== '' && is_file($tmp)) @unlink($tmp);
}
