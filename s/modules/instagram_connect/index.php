<?php
declare(strict_types=1);

require_once APP_ROOT . '/app/helpers.php';
require_once APP_ROOT . '/app/auth.php';
require_once APP_ROOT . '/app/tenant_settings.php';
require_once APP_ROOT . '/app/secret_store.php';
require_once dirname(APP_ROOT) . '/akampack/cloudflare/services/telegram/gateway.php';
auth_ensure_schema($pdo);
$currentUser = auth_current_user($pdo);
if (!$currentUser || ($currentUser['role'] ?? '') === 'admin') { http_response_code(403); echo '<section class="panel"><p class="notice">دسترسی مجاز نیست.</p></section>'; return; }
$userId = (int)$currentUser['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    foreach ($_POST as $postKey => $postValue) {
        if (!is_string($postKey) || !is_string($postValue)) {
            http_response_code(400);
            echo '<section class="panel"><p class="notice">ساختار اطلاعات ارسالی معتبر نیست.</p></section>';
            return;
        }
    }
}

$telegramGatewayKey = trim(app_secret_get('telegram_gateway_key'));
$telegramConnectPayload = '';
if ($telegramGatewayKey !== '') {
    $telegramConnectPayload = 'u' . $userId . '_' . substr(hash_hmac('sha256', (string)$userId, $telegramGatewayKey), 0, 32);
}
$telegramConnectUrl = $telegramConnectPayload !== ''
    ? 'https://t.me/kavehAliaiBot?start=' . rawurlencode($telegramConnectPayload)
    : '';

tenant_settings_ensure_schema($pdo);

function ig_connect_resolve_public_host(string $host, int $port = 443): array
{
    $rawHost = strtolower($host);
    $host = strtolower(rtrim($rawHost, '.'));
    if ($host === '' || $rawHost !== $host || $port !== 443 || filter_var($host, FILTER_VALIDATE_IP)) {
        throw new RuntimeException('نام میزبان سرویس خارجی معتبر نیست.');
    }
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    $addresses = [];
    foreach (is_array($records) ? $records : [] as $record) {
        $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
        if ($ip === '') continue;
        $packed = @inet_pton($ip);
        if ($packed === false || (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff")) {
            throw new RuntimeException('نشانی IP سرویس خارجی معتبر نیست.');
        }
        $ipFlags = (strlen($packed) === 16 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)
            | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (!filter_var($ip, FILTER_VALIDATE_IP, $ipFlags)) {
            throw new RuntimeException('دامنه سرویس خارجی به IP خصوصی یا رزروشده متصل است.');
        }
        $addresses[] = $ip;
    }
    $addresses = array_values(array_unique($addresses));
    if ($addresses === []) throw new RuntimeException('IP عمومی سرویس خارجی قابل تأیید نیست.');
    return array_map(static function (string $ip) use ($host, $port): string {
        $resolved = strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip;
        return $host . ':' . $port . ':' . $resolved;
    }, $addresses);
}

function ig_connect_json_request(string $url, array $options = [], int $timeout = 20, int $maxResponseBytes = 1048576): array
{
    if (!function_exists('curl_init')) return ['ok' => false, 'status' => 0, 'error' => 'افزونه cURL در PHP فعال نیست.', 'raw' => '', 'too_large' => false];
    $parts = parse_url($url);
    $allowedHosts = ['tapi.bale.ai', 'botapi.rubika.ir', 'api.telegram.org', 'chirpie.ai'];
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || !in_array(strtolower((string)($parts['host'] ?? '')), $allowedHosts, true)
        || (int)($parts['port'] ?? 443) !== 443 || isset($parts['user']) || isset($parts['pass'])) {
        return ['ok' => false, 'status' => 0, 'error' => 'مقصد درخواست خارجی معتبر نیست.', 'raw' => '', 'too_large' => false];
    }
    try {
        $resolve = ig_connect_resolve_public_host(strtolower((string)$parts['host']), 443);
    } catch (Throwable $e) {
        return ['ok' => false, 'status' => 0, 'error' => 'IP مقصد سرویس خارجی قابل تأیید نیست.', 'raw' => '', 'too_large' => false];
    }
    $raw = '';
    $tooLarge = false;
    $ch = curl_init($url);
    $safeOptions = [
        CURLOPT_RESOLVE => $resolve,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => max(4, min($timeout, 30)),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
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
    return ['ok' => $ok === true && !$tooLarge, 'status' => $status, 'error' => $error, 'raw' => $raw, 'too_large' => $tooLarge];
}


// META-MIGRATION: Keep provider settings behind this module boundary.
// Replace the Chirpie adapter with Meta OAuth/token storage when the Meta app is approved.
// TODO-META: Add OAuth callback, per-user token storage, permission handling and token refresh.
// TODO-MULTITENANT: This prototype stores one local development key; do not expose it to customers before authentication/authorization exists.

$settingsDir = APP_ROOT . '/storage/private/user_' . $userId;
$legacySettingsFile = $settingsDir . '/chirpie-settings.json';
$settingsFile = app_user_json_path($userId, 'settings/chirpie-settings.json');
if (is_file($legacySettingsFile)) $settingsFile = app_json_path_from_legacy($legacySettingsFile, $userId);
$keyFile = '';
try {
    $keyFile = tenant_settings_key($userId);
} catch (Throwable $e) {
    error_log('[Instagram tenant key] ' . $e->getMessage());
}
$message = '';
$messageType = 'notice';
$hasSavedKey = false;


if (is_file($settingsFile) && is_file($keyFile)) {
    $hasSavedKey = true;
}

try {
    $storedChirpieKey = tenant_setting_get($pdo, $userId, 'chirpie_api_key');
    if ($storedChirpieKey === '' && is_file($settingsFile) && is_file($keyFile)) {
        $legacyChirpieKey = ig_chirpie_decrypt_key($settingsFile, $keyFile);
        if (is_string($legacyChirpieKey) && $legacyChirpieKey !== '') {
            tenant_setting_set($pdo, $userId, 'chirpie_api_key', $legacyChirpieKey);
            $storedChirpieKey = $legacyChirpieKey;
        }
    }
    if ($storedChirpieKey !== '' && is_file($settingsFile)) @unlink($settingsFile);
    $hasSavedKey = $storedChirpieKey !== '';
} catch (Throwable $e) {
    error_log('[Chirpie migration] ' . $e->getMessage());
    $hasSavedKey = false;
}


if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'save_messenger' && ($_POST['platform'] ?? '') === 'wordpress') {
    if (!csrf_is_valid($_POST['_csrf_token'] ?? null)) {
        $message = 'درخواست معتبر نیست. صفحه را تازه‌سازی کن و دوباره تلاش کن.';
    } else {
        $wpUrl = rtrim(trim((string) ($_POST['channel_id'] ?? '')), '/');
        $wpUser = trim((string) ($_POST['username'] ?? ''));
        $wpPassword = trim((string) ($_POST['credential'] ?? ''));
        $urlParts = parse_url($wpUrl);
        $validUrl = is_array($urlParts) && in_array(strtolower((string) ($urlParts['scheme'] ?? '')), ['http', 'https'], true)
            && !empty($urlParts['host']) && !isset($urlParts['user'], $urlParts['pass']) && !preg_match('/\\s/', $wpUrl);
        try {
            $savedPassword = tenant_setting_get($pdo, $userId, 'wp_application_password');
            if ($wpPassword === '' && is_string($savedPassword)) $wpPassword = $savedPassword;
            if (!$validUrl) {
                $message = 'آدرس سایت وردپرس معتبر نیست.';
            } elseif ($wpUser === '' || $wpPassword === '') {
                $message = 'نام کاربری و رمز برنامه وردپرس را وارد کن.';
            } elseif (strlen($wpUrl) > 500 || strlen($wpUser) > 191 || strlen($wpPassword) > 500) {
                $message = 'طول اطلاعات واردشده بیش از حد مجاز است.';
            } else {
                tenant_setting_set($pdo, $userId, 'wp_site_url', $wpUrl);
                tenant_setting_set($pdo, $userId, 'wp_username', $wpUser);
                tenant_setting_set($pdo, $userId, 'wp_application_password', $wpPassword);
                $messageType = 'success';
                $message = 'اطلاعات وردپرس در همان تنظیمات اصلی اتصال ذخیره شد.';
            }
        } catch (Throwable $e) {
            error_log('[WordPress connection card] ' . $e->getMessage());
            $message = 'ذخیره تنظیمات وردپرس ناموفق بود؛ اتصال دیتابیس را بررسی کن.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_messenger' && ($_POST['platform'] ?? '') !== 'wordpress') {
    if (!csrf_is_valid($_POST['_csrf_token'] ?? null)) {
        $message = 'درخواست معتبر نیست. صفحه را تازه‌سازی کن و دوباره تلاش کن.';
    } else {
        $platform = (string) ($_POST['platform'] ?? '');
        $allowedPlatforms = ['telegram', 'eitaa', 'bale', 'rubika', 'wordpress'];
        $labels = ['telegram' => 'تلگرام', 'eitaa' => 'ایتا', 'bale' => 'بله', 'rubika' => 'روبیکا', 'wordpress' => 'وردپرس'];
        $credential = trim((string) ($_POST['credential'] ?? ''));
        $channelId = trim((string) ($_POST['channel_id'] ?? ''));
        $channelId2 = in_array($platform, ['telegram', 'bale', 'rubika'], true) ? trim((string) ($_POST['channel_id_2'] ?? '')) : '';
        $username = trim((string) ($_POST['username'] ?? ''));
        $personalBot = in_array($platform, ['telegram', 'bale', 'rubika'], true) && ($_POST['personal_bot'] ?? '') === '1';

        if (!in_array($platform, $allowedPlatforms, true)) {
            $message = 'پیام‌رسان انتخاب‌شده معتبر نیست.';
        } elseif ($channelId === '' || ($platform === 'wordpress' && $username === '')) {
            $message = $platform === 'wordpress' ? 'آدرس سایت و نام کاربری وردپرس را وارد کن.' : 'شناسه یا آیدی کانال را وارد کن.';
        } elseif (strlen($credential) > 4096 || strlen($channelId) > 512 || strlen($channelId2) > 512 || strlen($username) > 255) {
            $message = 'مقدار واردشده بیش از حد مجاز است.';
        } elseif (!function_exists('openssl_encrypt')) {
            $message = 'افزونه OpenSSL در PHP فعال نیست؛ ذخیره امن امکان‌پذیر نیست.';
        } else {
            $allSettings = tenant_messenger_get_all($pdo, $userId);
            if ($message === '' && $personalBot && $credential === '' && trim((string)($allSettings[$platform]['credential'] ?? '')) === '') {
                $message = 'توکن ربات شخصی را وارد کن.';
            }
            if ($message === '' && !in_array($platform, ['telegram', 'bale', 'rubika'], true) && $credential === '' && !isset($allSettings[$platform]['credential'])) {
                $message = 'برای اتصال جدید، توکن یا کلید API را وارد کن.';
            }
            if ($message === '') {
                if ($credential === '' && !in_array($platform, ['telegram', 'bale', 'rubika'], true)) $credential = (string)($allSettings[$platform]['credential'] ?? '');
                $previous = $allSettings[$platform] ?? [];
                if ($credential === '') $credential = (string)($previous['personal_credential'] ?? $previous['credential'] ?? '');
                $personalCredential = in_array($platform, ['telegram', 'bale', 'rubika'], true) ? $credential : '';
                $values = [
                    'credential' => in_array($platform, ['telegram', 'bale', 'rubika'], true) ? '' : $credential,
                    'personal_credential' => $personalCredential,
                    'personal_bot' => $personalBot ? '1' : '0',
                    'channel_id' => $channelId,
                    'channel_id_2' => $channelId2,
                    'username' => $username !== '' ? $username : (string)($previous['username'] ?? '')
                ];
                tenant_messenger_set($pdo, $userId, $platform, $values);
                $messageType = 'success';
                $message = 'اطلاعات اتصال ' . $labels[$platform] . ' به‌صورت رمزنگاری‌شده ذخیره شد.';
            }
        }
    }
}


if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'test_bale') {
    if (!csrf_is_valid($_POST['_csrf_token'] ?? null)) {
        $message = 'نشست فرم منقضی شده؛ صفحه را تازه‌سازی کن.';
    } else {
        try {
            $chatIds = array_values(array_unique(array_filter([
                trim((string)($_POST['channel_id'] ?? '')),
                trim((string)($_POST['channel_id_2'] ?? ''))
            ], static fn(string $id): bool => $id !== '')));
            $personalBot = ($_POST['personal_bot'] ?? '') === '1';
            $baleToken = $personalBot ? trim((string)($_POST['credential'] ?? '')) : trim(app_secret_get('bale_bot_token'));
            if ($chatIds === []) throw new RuntimeException('حداقل یک آیدی کانال بله وارد کن.');
            foreach ($chatIds as $chatId) {
                if (strlen($chatId) > 200) throw new RuntimeException('آیدی کانال بله معتبر نیست.');
            }
            if ($baleToken === '' || strlen($baleToken) > 4096) throw new RuntimeException($personalBot ? 'توکن ربات شخصی بله معتبر نیست.' : 'توکن مرکزی بله در داشبورد مدیر ثبت نشده است.');
            if (!function_exists('curl_init')) throw new RuntimeException('افزونه cURL در PHP فعال نیست.');

            $results = [];
            foreach ($chatIds as $index => $chatId) {
                $request = ig_connect_json_request('https://tapi.bale.ai/bot' . rawurlencode($baleToken) . '/sendMessage', [
                    CURLOPT_POST => true,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_POSTFIELDS => json_encode([
                        'chat_id' => $chatId,
                        'text' => '✅ تست اتصال کانال بله از Kaveh AI با موفقیت انجام شد.'
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
                $raw = $request['raw'];
                $curlError = $request['error'];
                $httpStatus = $request['status'];
                $responseData = is_string($raw) ? json_decode($raw, true) : null;
                $apiStatus = is_array($responseData) ? strtoupper((string)($responseData['status'] ?? '')) : '';
                $hasMessageId = is_array($responseData) && (isset($responseData['data']['message_id']) || isset($responseData['message_id']));
                $ok = $curlError === '' && $httpStatus >= 200 && $httpStatus < 300 && is_array($responseData) && ($apiStatus === 'OK' || $hasMessageId);
                $detail = $ok ? 'پیام با موفقیت ارسال شد.' : ($curlError !== '' ? $curlError : (is_array($responseData) ? (string)($responseData['error'] ?? $responseData['message'] ?? $responseData['status'] ?? 'پاسخ نامعتبر از API روبیکا') : 'HTTP ' . $httpStatus));
                $results[] = 'کانال ' . ($index + 1) . ' (' . $chatId . '): ' . ($ok ? '✅ ' : '❌ ') . $detail;
            }
            $successCount = count(array_filter($results, static fn(string $line): bool => strpos($line, '✅') !== false));
            $messageType = $successCount === count($results) ? 'success' : 'notice';
            $message = implode("\n", $results);
            if ($successCount > 0 && $successCount < count($results)) $message = "ارسال به بعضی کانال‌ها موفق بود:\n" . $message;
            if ($successCount === 0) $message = "ارسال به هیچ‌کدام از کانال‌ها موفق نبود:\n" . $message;
        } catch (Throwable $e) {
            $errorId = bin2hex(random_bytes(8));
            error_log('[Bale connection test][' . $errorId . '] ' . $e->getMessage());
            $message = 'تست بله ناموفق بود. شناسه پیگیری: ' . $errorId;
        }
    }
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        http_response_code($messageType === 'success' ? 200 : 400);
        echo json_encode(['success' => $messageType === 'success', 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'test_rubika') {
    if (!csrf_is_valid($_POST['_csrf_token'] ?? null)) {
        $message = 'نشست فرم منقضی شده؛ صفحه را تازه‌سازی کن.';
    } else {
        try {
            $chatIds = array_values(array_unique(array_filter([
                trim((string)($_POST['channel_id'] ?? '')),
                trim((string)($_POST['channel_id_2'] ?? ''))
            ], static fn(string $id): bool => $id !== '')));
            $personalBot = ($_POST['personal_bot'] ?? '') === '1';
            $rubikaToken = $personalBot ? trim((string)($_POST['credential'] ?? '')) : trim(app_secret_get('rubika_bot_token'));
            if ($chatIds === []) throw new RuntimeException('حداقل یک آیدی کانال روبیکا وارد کن.');
            foreach ($chatIds as $chatId) {
                if (strlen($chatId) > 200) throw new RuntimeException('آیدی کانال روبیکا معتبر نیست.');
            }
            if ($rubikaToken === '' || strlen($rubikaToken) > 4096) throw new RuntimeException($personalBot ? 'توکن ربات شخصی روبیکا معتبر نیست.' : 'توکن مرکزی روبیکا در داشبورد مدیر ثبت نشده است.');
            if (!function_exists('curl_init')) throw new RuntimeException('افزونه cURL در PHP فعال نیست.');

            $results = [];
            foreach ($chatIds as $index => $chatId) {
                $request = ig_connect_json_request('https://botapi.rubika.ir/v3/' . rawurlencode($rubikaToken) . '/sendMessage', [
                    CURLOPT_POST => true,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_POSTFIELDS => json_encode([
                        'chat_id' => $chatId,
                        'text' => '✅ تست اتصال کانال روبیکا از Kaveh AI با موفقیت انجام شد.'
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
                $raw = $request['raw'];
                $curlError = $request['error'];
                $httpStatus = $request['status'];
                $responseData = is_string($raw) ? json_decode($raw, true) : null;
                $messageId = is_array($responseData)
                    ? (string)($responseData['message_id'] ?? $responseData['data']['message_id'] ?? '')
                    : '';
                $apiStatus = is_array($responseData) ? strtoupper((string)($responseData['status'] ?? '')) : '';
                $ok = $curlError === '' && $httpStatus >= 200 && $httpStatus < 300
                    && is_array($responseData)
                    && ($messageId !== '' || $apiStatus === 'OK' || !empty($responseData['ok']));
                if ($ok) {
                    $detail = 'پیام با موفقیت ارسال شد.';
                } elseif ($curlError !== '') {
                    $detail = 'خطای ارتباط cURL: ' . $curlError;
                } elseif (is_array($responseData)) {
                    $apiError = $responseData['description'] ?? $responseData['error'] ?? $responseData['message'] ?? $responseData['status'] ?? '';
                    $detail = is_scalar($apiError) && (string)$apiError !== ''
                        ? (string)$apiError
                        : 'پاسخ API: ' . substr(json_encode($responseData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'JSON نامعتبر', 0, 700);
                } else {
                    $detail = 'HTTP ' . $httpStatus . '؛ پاسخ خام: ' . substr(trim((string)$raw), 0, 500);
                }
                $results[] = 'کانال ' . ($index + 1) . ' (' . $chatId . '): ' . ($ok ? '✅ ' : '❌ ') . $detail;
            }
            $successCount = count(array_filter($results, static fn(string $line): bool => strpos($line, '✅') !== false));
            $messageType = $successCount === count($results) ? 'success' : 'notice';
            $message = implode("\n", $results);
            if ($successCount > 0 && $successCount < count($results)) $message = "ارسال به بعضی کانال‌ها موفق بود:\n" . $message;
            if ($successCount === 0) $message = "ارسال به هیچ‌کدام از کانال‌ها موفق نبود:\n" . $message;
        } catch (Throwable $e) {
            $errorId = bin2hex(random_bytes(8));
            error_log('[Rubika connection test][' . $errorId . '] ' . $e->getMessage());
            $message = 'تست روبیکا ناموفق بود. شناسه پیگیری: ' . $errorId;
        }
    }
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        http_response_code($messageType === 'success' ? 200 : 400);
        echo json_encode(['success' => $messageType === 'success', 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'test_telegram') {
    if (!csrf_is_valid($_POST['_csrf_token'] ?? null)) {
        $message = 'نشست فرم منقضی شده؛ صفحه را تازه‌سازی کن.';
    } else {
        try {
            $chatIds = array_values(array_unique(array_filter([
                trim((string)($_POST['channel_id'] ?? '')),
                trim((string)($_POST['channel_id_2'] ?? ''))
            ], static fn(string $id): bool => $id !== '')));
            $personalBot = ($_POST['personal_bot'] ?? '') === '1';
            $personalTelegramToken = trim((string)($_POST['credential'] ?? ''));
            $gatewayKey = trim(app_secret_get('telegram_gateway_key'));
            if ($chatIds === []) throw new RuntimeException('حداقل یک آیدی کانال وارد کن.');
            foreach ($chatIds as $chatId) {
                if (strlen($chatId) > 200) throw new RuntimeException('آیدی کانال معتبر نیست.');
            }
            if ($personalBot && ($personalTelegramToken === '' || strlen($personalTelegramToken) > 4096)) throw new RuntimeException('توکن ربات شخصی تلگرام معتبر نیست.');
            if (!$personalBot && $gatewayKey === '') throw new RuntimeException('Gateway تلگرام در تنظیمات مدیر پیکربندی نشده است.');
            if (!function_exists('curl_init')) throw new RuntimeException('افزونه cURL در PHP فعال نیست.');

            $results = [];
            foreach ($chatIds as $index => $chatId) {
                if ($personalBot) {
                    $testUrl = 'https://api.telegram.org/bot' . rawurlencode($personalTelegramToken) . '/sendMessage';
                    $request = ig_connect_json_request($testUrl, [
                        CURLOPT_POST => true,
                        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                        CURLOPT_POSTFIELDS => json_encode(['chat_id' => $chatId, 'text' => 'تست اتصال ربات شخصی تلگرام با موفقیت انجام شد.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                    $raw = $request['raw'];
                    $curlError = $request['error'];
                    $httpStatus = $request['status'];
                    $responseData = is_string($raw) ? json_decode($raw, true) : null;
                    $ok = $curlError === '' && $httpStatus >= 200 && $httpStatus < 300 && is_array($responseData) && !empty($responseData['ok']);
                    $detail = $ok ? 'پیام با موفقیت ارسال شد.' : ($curlError !== '' ? $curlError : (is_array($responseData) ? (string)($responseData['description'] ?? '') : 'HTTP ' . $httpStatus));
                } else {
                    $gatewayResult = cms_telegram_gateway_send_message($chatId, 'تست اتصال کانال تلگرام با موفقیت انجام شد.');
                    $ok = !empty($gatewayResult['ok']);
                    $detail = (string)($gatewayResult['message'] ?? 'ارسال از Gateway ناموفق بود.');
                }
                $results[] = 'کانال ' . ($index + 1) . ' (' . $chatId . '): ' . ($ok ? '✅ ' : '❌ ') . $detail;
            }
            $successCount = count(array_filter($results, static fn(string $line): bool => strpos($line, '✅') !== false));
            $messageType = $successCount === count($results) ? 'success' : 'notice';
            $message = implode("\n", $results);
            if ($successCount > 0 && $successCount < count($results)) $message = "ارسال به بعضی کانال‌ها موفق بود:\n" . $message;
            if ($successCount === 0) $message = "ارسال به هیچ‌کدام از کانال‌ها موفق نبود:\n" . $message;
        } catch (Throwable $e) {
            $errorId = bin2hex(random_bytes(8));
            error_log('[Telegram connection test][' . $errorId . '] ' . $e->getMessage());
            $message = 'تست تلگرام ناموفق بود. شناسه پیگیری: ' . $errorId;
        }
    }
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        http_response_code($messageType === 'success' ? 200 : 400);
        echo json_encode(['success' => $messageType === 'success', 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['_csrf_token'] ?? null)) {
        $message = 'درخواست معتبر نیست. صفحه را تازه‌سازی کن و دوباره تلاش کن.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'save_key') {
            $apiKey = trim((string) ($_POST['chirpie_api_key'] ?? ''));

            if ($apiKey === '' && $hasSavedKey) {
                $messageType = 'success';
                $message = 'کلید قبلی حفظ شد؛ برای تغییر آن، کلید جدید وارد کن.';
            } elseif ($apiKey === '') {
                $message = 'کلید API را وارد کن.';
            } elseif (strlen($apiKey) > 4096) {
                $message = 'کلید واردشده معتبر نیست.';
            } elseif (!function_exists('openssl_encrypt')) {
                $message = 'افزونه OpenSSL در PHP فعال نیست؛ ذخیره امن امکان‌پذیر نیست.';
            } else {
                try {
                    tenant_setting_set($pdo, $userId, 'chirpie_api_key', $apiKey);
                    $hasSavedKey = true;
                    $messageType = 'success';
                    $message = 'کلید به‌صورت رمزنگاری‌شده در مخزن یکپارچه ذخیره شد.';
                    $_POST['chirpie_api_key'] = '';
                } catch (Throwable $e) {
                    error_log('[Chirpie save] ' . $e->getMessage());
                    $message = 'ذخیره امن کلید ناموفق بود.';
                }
            }
        } elseif ($action === 'remove_key') {
            try {
                $connectionSettings = tenant_settings_read($userId);
                unset($connectionSettings['chirpie_api_key']);
                tenant_settings_write($userId, $connectionSettings);
                if (is_file($settingsFile)) @unlink($settingsFile);
                $hasSavedKey = false;
                $messageType = 'success';
                $message = 'کلید ذخیره‌شده از این پروژه حذف شد.';
            } catch (Throwable $e) {
                error_log('[Chirpie remove] ' . $e->getMessage());
                $message = 'حذف کلید ذخیره‌شده ناموفق بود.';
            }
        }
    }
}


/**
 * KEEP: Chirpie adapter stays isolated here so META-MIGRATION can replace it later.
 * HELP: This page can create drafts by default; actual publishing requires explicit checkbox confirmation.
 */
function ig_read_legacy_secret_file(string $path, int $maxBytes): ?string
{
    if ($maxBytes < 1 || is_link($path)) return null;
    $before = @lstat($path);
    if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000)
        || $before['size'] < 1 || $before['size'] > $maxBytes) return null;
    $handle = @fopen($path, 'rb');
    if (!$handle) return null;
    try {
        $opened = @fstat($handle);
        if (!is_array($opened) || (($opened['mode'] & 0170000) !== 0100000)
            || (int)$opened['dev'] !== (int)$before['dev'] || (int)$opened['ino'] !== (int)$before['ino']
            || (int)$opened['size'] !== (int)$before['size'] || is_link($path)) return null;
        $bytes = stream_get_contents($handle, $maxBytes + 1);
        $after = @fstat($handle);
        $pathAfter = @lstat($path);
        if (!is_string($bytes) || strlen($bytes) !== (int)$opened['size'] || strlen($bytes) > $maxBytes
            || !is_array($after) || (int)$after['dev'] !== (int)$opened['dev']
            || (int)$after['ino'] !== (int)$opened['ino'] || (int)$after['size'] !== (int)$opened['size']
            || is_link($path) || !is_array($pathAfter) || (int)$pathAfter['dev'] !== (int)$opened['dev']
            || (int)$pathAfter['ino'] !== (int)$opened['ino']) return null;
        return $bytes;
    } finally {
        fclose($handle);
    }
}

function ig_chirpie_decrypt_key(string $settingsFile, string $keyFile): ?string
{
    if (!is_file($settingsFile) || !is_file($keyFile) || !function_exists('openssl_decrypt')) {
        return null;
    }
    $settingsBytes = ig_read_legacy_secret_file($settingsFile, 16384);
    $keyBytes = ig_read_legacy_secret_file($keyFile, 128);
    if (!is_string($settingsBytes) || !is_string($keyBytes)) return null;
    $settings = json_decode($settingsBytes, true);
    $rawKey = base64_decode($keyBytes, true);
    if (!is_array($settings) || !is_string($rawKey) || strlen($rawKey) !== 32) {
        return null;
    }
    $iv = base64_decode((string) ($settings['iv'] ?? ''), true);
    $tag = base64_decode((string) ($settings['tag'] ?? ''), true);
    $cipher = base64_decode((string) ($settings['value'] ?? ''), true);
    if (!is_string($iv) || !is_string($tag) || !is_string($cipher)) {
        return null;
    }
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $rawKey, OPENSSL_RAW_DATA, $iv, $tag);
    return is_string($plain) && $plain !== '' ? $plain : null;
}

function ig_chirpie_request(string $method, string $path, string $apiKey, ?array $body = null): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'status' => 0, 'error' => 'افزونه cURL در PHP فعال نیست.', 'data' => null];
    }
    $headers = ['Authorization: Bearer ' . $apiKey, 'Accept: application/json'];
    $options = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER] = $headers;
        $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $request = ig_connect_json_request('https://chirpie.ai/api/v1' . $path, $options, 8, 2 * 1024 * 1024);
    $raw = $request['raw'];
    $error = $request['error'];
    $status = $request['status'];
    $decoded = $request['ok'] ? json_decode($raw, true) : null;
    if (!$request['ok'] && $error !== '') {
        return ['ok' => false, 'status' => $status, 'error' => 'ارتباط با Chirpie برقرار نشد: ' . $error, 'data' => null];
    }
    return [
        'ok' => $status >= 200 && $status < 300,
        'status' => $status,
        'error' => $status >= 200 && $status < 300 ? '' : (is_array($decoded) ? (string) ($decoded['error']['message'] ?? $decoded['message'] ?? $decoded['error'] ?? 'خطای API') : 'پاسخ نامعتبر از Chirpie'),
        'data' => is_array($decoded) ? $decoded : null,
    ];
}

function ig_connect_read_accounts_cache(string $path): array
{
    if (is_link($path)) throw new RuntimeException('فهرست حساب‌های اینستاگرام نمی‌تواند پیوند نمادین باشد.');
    if (!file_exists($path)) return [];
    if (!is_file($path)) throw new RuntimeException('مسیر فهرست حساب‌های اینستاگرام معتبر نیست.');
    $maxBytes = 1024 * 1024;
    $handle = @fopen($path, 'rb');
    if (!$handle) throw new RuntimeException('خواندن فهرست حساب‌های اینستاگرام ناموفق بود.');
    try {
        $pathStat = @lstat($path); $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']
            || (int)$handleStat['size'] < 1 || (int)$handleStat['size'] > $maxBytes) {
            throw new RuntimeException('فایل فهرست حساب‌ها از نوع یا اندازه مجاز نیست.');
        }
        $raw = stream_get_contents($handle, $maxBytes + 1);
        $afterStat = @fstat($handle); $pathAfterStat = @lstat($path);
        if (!is_string($raw) || strlen($raw) !== (int)$handleStat['size'] || strlen($raw) > $maxBytes
            || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
            || is_link($path) || !is_array($pathAfterStat)
            || (int)$pathAfterStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathAfterStat['ino'] !== (int)$handleStat['ino']) {
            throw new RuntimeException('فهرست حساب‌ها هنگام خواندن تغییر کرد.');
        }
    } finally {
        fclose($handle);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new RuntimeException('ساختار فهرست حساب‌های اینستاگرام معتبر نیست.');
    return $data;
}

function ig_connect_write_accounts_cache(string $path, array $accounts): bool
{
    $json = json_encode(array_values($accounts), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || strlen($json) > 1024 * 1024) return false;
    $directory = dirname($path);
    if (is_link($directory) || !is_dir($directory) || is_link($path)) return false;
    $lockPath = $path . '.lock';
    if (is_link($lockPath)) return false;
    $lock = @fopen($lockPath, 'c');
    if (!$lock) return false;
    $temporary = '';
    try {
        $lockPathStat = @lstat($lockPath); $lockHandleStat = @fstat($lock);
        if (is_link($lockPath) || !is_array($lockPathStat) || !is_array($lockHandleStat)
            || (($lockPathStat['mode'] & 0170000) !== 0100000)
            || (int)$lockPathStat['dev'] !== (int)$lockHandleStat['dev']
            || (int)$lockPathStat['ino'] !== (int)$lockHandleStat['ino']
            || !flock($lock, LOCK_EX)) return false;
        $lockPathStat = @lstat($lockPath); $lockHandleStat = @fstat($lock);
        if (is_link($lockPath) || !is_array($lockPathStat) || !is_array($lockHandleStat)
            || (int)$lockPathStat['dev'] !== (int)$lockHandleStat['dev']
            || (int)$lockPathStat['ino'] !== (int)$lockHandleStat['ino']
            || !@chmod($lockPath, 0600)) return false;
        $temporary = $directory . '/.chirpie-accounts-' . bin2hex(random_bytes(16)) . '.tmp';
        if (is_link($temporary)) return false;
        $handle = @fopen($temporary, 'x+b');
        if (!$handle) return false;
        try {
            if (!@chmod($temporary, 0600)) return false;
            $offset = 0; $length = strlen($json);
            while ($offset < $length) {
                $written = fwrite($handle, substr($json, $offset));
                if ($written === false || $written === 0) return false;
                $offset += $written;
            }
            if (!fflush($handle)) return false;
            $tempStat = @fstat($handle);
            if (!is_array($tempStat) || (int)$tempStat['size'] !== $length) return false;
        } finally {
            fclose($handle);
        }
        $tempHash = hash_file('sha256', $temporary);
        if (is_link($temporary) || !is_string($tempHash) || !hash_equals(hash('sha256', $json), $tempHash)) return false;
        if (is_link($path) || !@rename($temporary, $path)) return false;
        $temporary = '';
        return !is_link($path) && is_file($path) && @chmod($path, 0600);
    } catch (Throwable $e) {
        error_log('[Instagram account cache write] ' . $e->getMessage());
        return false;
    } finally {
        if ($temporary !== '' && !is_link($temporary) && is_file($temporary)) @unlink($temporary);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

$chirpieKey = $hasSavedKey ? tenant_setting_get($pdo, $userId, 'chirpie_api_key') : null;
$instagramAccounts = [];
$accountLoadError = '';
$savedInstagramAccountId = '';
$legacyAccountsCacheFile = $settingsDir . '/chirpie-accounts.json';
$accountsCacheFile = app_user_json_path($userId, 'settings/chirpie-accounts.json');
if (is_file($legacyAccountsCacheFile)) $accountsCacheFile = app_json_path_from_legacy($legacyAccountsCacheFile, $userId);

// Always restore the last known account list first so a temporary Chirpie/API
// failure or a normal page refresh does not make the saved account disappear.
if (is_file($accountsCacheFile)) {
    try {
        $cachedAccounts = ig_connect_read_accounts_cache($accountsCacheFile);
        foreach ($cachedAccounts as $account) {
            if (is_array($account) && strtolower((string) ($account['platform'] ?? '')) === 'instagram') {
                $instagramAccounts[] = $account;
            }
        }
    } catch (Throwable $cacheError) {
        error_log('[Instagram account cache read] ' . $cacheError->getMessage());
    }
}

try {
    $savedValue = tenant_setting_get($pdo, $userId, 'instagram_account_id');
    if ($savedValue !== '') $savedInstagramAccountId = $savedValue;
} catch (Throwable $e) {
    error_log('[Instagram account setting] ' . $e->getMessage());
}

if (is_string($chirpieKey) && (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') && (($_POST['action'] ?? '') === 'save_key')) {
    // Refresh the account cache only on an explicit save, not on every page load.
    $accountsResponse = ig_chirpie_request('GET', '/accounts', $chirpieKey);
    if ($accountsResponse['ok']) {
        $accountPayload = $accountsResponse['data']['data'] ?? [];
        if (is_array($accountPayload)) {
            $freshAccounts = [];
            foreach ($accountPayload as $account) {
                if (is_array($account) && strtolower((string) ($account['platform'] ?? '')) === 'instagram') {
                    $freshAccounts[] = [
                        'id' => (string) ($account['id'] ?? ''),
                        'platform' => 'instagram',
                        'username' => (string) ($account['username'] ?? ''),
                        'display_name' => (string) ($account['display_name'] ?? ''),
                        'is_active' => !empty($account['is_active']),
                    ];
                }
            }
            if ($freshAccounts !== []) {
                $freshAccounts = array_slice($freshAccounts, 0, 100);
                if (!ig_connect_write_accounts_cache($accountsCacheFile, $freshAccounts)) {
                    error_log('[Instagram account cache] Could not safely persist account list.');
                }
                $instagramAccounts = $freshAccounts;
            } elseif ($instagramAccounts === []) {
                $instagramAccounts = [];
            }
        }
    } else {
        $accountLoadError = 'فهرست حساب‌ها موقتاً از Chirpie دریافت نشد (HTTP ' . (int) $accountsResponse['status'] . ').';
    }
}

// One save button handles the Chirpie key and selected Instagram account.
$activeInstagramAccounts = array_values(array_filter($instagramAccounts, static fn(array $account): bool => !empty($account['is_active']) && !empty($account['id'])));
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'save_key' && $messageType === 'success' && $hasSavedKey && is_string($chirpieKey)) {
    $selectedId = trim((string) ($_POST['account_id'] ?? ''));
    if (count($activeInstagramAccounts) === 1) {
        $selectedId = (string) $activeInstagramAccounts[0]['id'];
    }
    if ($selectedId !== '') {
        foreach ($activeInstagramAccounts as $account) {
            if (hash_equals((string) $account['id'], $selectedId)) {
                try {
                    tenant_setting_set($pdo, $userId, 'instagram_account_id', $selectedId);
                    $savedInstagramAccountId = $selectedId;
                    $accountUsername = trim((string) ($account['username'] ?? ''));
                    if ($accountUsername !== '') tenant_setting_set($pdo, $userId, 'instagram_username', ltrim($accountUsername, '@'));
                    $message = 'تنظیمات اینستاگرام و حساب انتخاب‌شده ذخیره شد.';
                } catch (Throwable $e) {
                    error_log('[Instagram account save] ' . $e->getMessage());
                    $message = 'کلید ذخیره شد، اما ذخیره حساب اینستاگرام ناموفق بود.';
                    $messageType = 'notice';
                }
                break;
            }
        }
    } elseif (count($activeInstagramAccounts) === 1) {
        $message = 'کلید ذخیره شد؛ حساب اینستاگرام به‌صورت خودکار انتخاب و ذخیره شد.';
    }
}

?>


<section class="panel instagram-settings">
    <?php if ($message !== ''): ?>
        <div class="<?= $messageType === 'success' ? 'success' : 'notice' ?>" role="status"><?= e($message) ?></div>
    <?php endif; ?>

    <?php
    $wpSaved = [];
    try {
        $wpSaved['channel_id'] = tenant_setting_get($pdo, $userId, 'wp_site_url');
        $wpSaved['username'] = tenant_setting_get($pdo, $userId, 'wp_username');
        $wpSaved['credential'] = tenant_setting_get($pdo, $userId, 'wp_application_password');
    } catch (Throwable $e) {
        error_log('[WordPress connection card read] ' . $e->getMessage());
    }
    $messengerLabels = ['telegram' => 'تلگرام', 'bale' => 'بله', 'rubika' => 'روبیکا'];
    $messengerHints = [
        'telegram' => 'آیدی کانال را وارد کن؛ ربات مرکزی باید مدیر کانال و دارای مجوز ارسال پیام باشد.',
        'eitaa' => 'توکن ایتایار را وارد کن. شناسه کانال فقط عدد است؛ مثلاً 11286422، بدون @ و بدون لینک دعوت.',
        'bale' => 'توکن مرکزی بله در داشبورد مدیر ثبت می‌شود. آیدی کانال را وارد کن و بازوی مرکزی باید مدیر کانال باشد.',
        'rubika' => 'توکن مرکزی روبیکا در داشبورد مدیر ثبت می‌شود. شناسه کانال را وارد کن و ربات مرکزی باید مجوز انتشار داشته باشد.'
    ];
    $messengerCredentialLabels = [
        'telegram' => 'توکن ربات تلگرام',
        'eitaa' => 'توکن ایتایار',
        'bale' => 'توکن ربات بله',
        'rubika' => 'توکن ربات روبیکا'
    ];
    $messengerCredentialPlaceholders = [
        'telegram' => 'توکن دریافتی از BotFather',
        'eitaa' => 'توکن دریافتی از ایتایار',
        'bale' => 'توکن دریافتی از مدیریت ربات بله',
        'rubika' => 'توکن دریافتی از مدیریت ربات روبیکا'
    ];
    $messengerChannelPlaceholders = [
        'telegram' => '@smartaich',
        'eitaa' => '11286422',
        'bale' => 'شناسه یا آیدی کانال بله',
        'rubika' => 'شناسه یا آیدی کانال روبیکا'
    ];
    $messengerSaved = tenant_messenger_get_all($pdo, $userId);
    ?>
    <?php $wordpressConfigured = trim((string)($wpSaved['channel_id'] ?? '')) !== '' && trim((string)($wpSaved['username'] ?? '')) !== '' && trim((string)($wpSaved['credential'] ?? '')) !== ''; ?>
    <?php $connectedCount = count($messengerSaved) + ($hasSavedKey ? 1 : 0) + ($wordpressConfigured ? 1 : 0); ?>
    <section class="ig-messenger-section">
       
        </form>
        <div class="ig-messenger-grid">
            <form method="post" action="index.php?module=instagram-connect" class="ig-messenger-card ig-connection-card ig-wordpress-wide" autocomplete="off">
                <input type="hidden" name="_csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="save_messenger">
                <input type="hidden" name="platform" value="wordpress">
                <div class="ig-messenger-card-title">
                    <span class="ig-messenger-logo ig-logo-wordpress">W</span>
                    <div><h4>وردپرس</h4><p><?= isset($messengerSaved['wordpress']) ? 'اطلاعات اتصال ذخیره شده' : 'هنوز تنظیم نشده' ?></p></div>
                    <span class="ig-messenger-dot <?= $wordpressConfigured ? 'ready' : '' ?>"></span>
                </div>
                <label for="wordpress_site_url">آدرس سایت</label>
                <input id="wordpress_site_url" name="channel_id" type="url" dir="ltr" value="<?= e((string) ($wpSaved['channel_id'] ?? '')) ?>" placeholder="https://example.com" required>
                <div class="ig-wp-credentials-row">
                    <div class="ig-wp-field">
                        <label for="wordpress_username">نام کاربری وردپرس</label>
                        <input id="wordpress_username" name="username" type="text" dir="ltr" value="<?= e((string) ($wpSaved['username'] ?? '')) ?>" placeholder="نام کاربری" required>
                    </div>
                    <div class="ig-wp-field">
                        <label for="wordpress_app_password">رمز برنامه وردپرس</label>
                        <div class="ig-key-field">
                            <input id="wordpress_app_password" name="credential" type="password" dir="ltr" value="<?= e((string) ($wpSaved['credential'] ?? '')) ?>" placeholder="Application Password" autocomplete="new-password">
                            <button type="button" class="ig-eye-button" data-toggle-password="wordpress_app_password" aria-label="نمایش یا مخفی‌کردن رمز" title="نمایش یا مخفی‌کردن رمز">
                                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                            </button>
                        </div>
                    </div>
                </div>
              
                <div class="ig-auto-save-status" role="status" aria-live="polite"></div>
            </form>
            <?php foreach ($messengerLabels as $platform => $label): ?>
                <?php $saved = $messengerSaved[$platform] ?? []; ?>
                <form method="post" action="index.php?module=instagram-connect" class="ig-messenger-card" autocomplete="off">
                    <input type="hidden" name="_csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="save_messenger">
                    <input type="hidden" name="platform" value="<?= e($platform) ?>">
                    <div class="ig-messenger-card-title">
                        <span class="ig-messenger-logo ig-logo-<?= e($platform) ?>"><?= e(['telegram' => '➤', 'eitaa' => 'ا', 'bale' => 'ب', 'rubika' => 'ر'][$platform]) ?></span>
                        <div><h4><?= e($label) ?></h4><p><?= isset($messengerSaved[$platform]) ? 'اطلاعات اتصال ذخیره شده' : 'هنوز تنظیم نشده' ?></p></div>
                        <span class="ig-messenger-dot <?= isset($messengerSaved[$platform]) ? 'ready' : '' ?>"></span>
                    </div>
                    <?php if (in_array($platform, ['telegram', 'bale', 'rubika'], true)): ?>
                    <input type="hidden" name="personal_bot" value="0">
                    <div class="ig-personal-bot-fields" <?= (($saved['personal_bot'] ?? '0') === '1') ? '' : 'hidden' ?>>
                        <label for="<?= e($platform) ?>_credential">توکن ربات شخصی</label>
                        <div class="ig-key-field">
                            <input id="<?= e($platform) ?>_credential" name="credential" type="password" dir="ltr" value="<?= e((string) ($saved['personal_credential'] ?? $saved['credential'] ?? '')) ?>" placeholder="توکن دریافتی از ربات‌ساز" autocomplete="new-password">
                            <button type="button" class="ig-eye-button" data-toggle-password="<?= e($platform) ?>_credential" aria-label="نمایش یا مخفی‌کردن توکن" title="نمایش یا مخفی‌کردن توکن"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M2 12s3.6-7 10-7 10 7 10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                        </div>
                    </div>
                    <?php else: ?>
                    <?php if (!in_array($platform, ['telegram', 'bale', 'rubika'], true)): ?>
                    <label for="<?= e($platform) ?>_credential"><?= e($messengerCredentialLabels[$platform] ?? 'توکن اتصال') ?></label>
                    <div class="ig-key-field">
                        <input id="<?= e($platform) ?>_credential" name="credential" type="password" dir="ltr" value="<?= e((string) ($saved['credential'] ?? '')) ?>" placeholder="<?= isset($saved['credential']) ? 'توکن ذخیره‌شده' : e($messengerCredentialPlaceholders[$platform] ?? 'توکن اتصال') ?>" autocomplete="new-password">
                        <button type="button" class="ig-eye-button" data-toggle-password="<?= e($platform) ?>_credential" aria-label="نمایش یا مخفی‌کردن توکن" title="نمایش یا مخفی‌کردن توکن">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                    <label for="<?= e($platform) ?>_channel">شناسه یا آیدی کانال</label>
                    <input id="<?= e($platform) ?>_channel" name="channel_id" type="text" dir="ltr" value="<?= e((string) ($saved['channel_id'] ?? '')) ?>" placeholder="<?= e($messengerChannelPlaceholders[$platform] ?? 'شناسه کانال') ?>" required>
                    <?php if (in_array($platform, ['telegram', 'bale', 'rubika'], true)): ?>
                    <label for="<?= e($platform) ?>_channel_2">شناسه یا آیدی کانال دوم (اختیاری)</label>
                    <input id="<?= e($platform) ?>_channel_2" name="channel_id_2" type="text" dir="ltr" value="<?= e((string) ($saved['channel_id_2'] ?? '')) ?>" placeholder="<?= $platform === 'telegram' ? '@channel یا -100...' : '@channel یا شناسه عددی' ?>">
                    <?php endif; ?>
                    
                    
                    <div class="ig-messenger-actions">
                        <?php if ($platform === 'telegram'): ?>
                            <button type="button" class="btn btn-secondary ig-test-telegram" data-form-platform="telegram"><?= (($saved['personal_bot'] ?? '0') === '1') ? 'تست ربات شخصی' : 'تست ربات مرکزی' ?></button>
                        <?php elseif ($platform === 'bale'): ?>
                            <button type="button" class="btn btn-secondary ig-test-bale" data-form-platform="bale"><?= (($saved['personal_bot'] ?? '0') === '1') ? 'تست ربات شخصی' : 'تست ربات مرکزی' ?></button>
                        <?php elseif ($platform === 'rubika'): ?>
                            <button type="button" class="btn btn-secondary ig-test-rubika" data-form-platform="rubika"><?= (($saved['personal_bot'] ?? '0') === '1') ? 'تست ربات شخصی' : 'تست ربات مرکزی' ?></button>
                        <?php endif; ?>
                        <?php if (in_array($platform, ['telegram', 'bale', 'rubika'], true)): ?>
                        <label class="ig-personal-bot-control">
                            <input type="checkbox" name="personal_bot" value="1" <?= (($saved['personal_bot'] ?? '0') === '1') ? 'checked' : '' ?>>
                            <span class="wp-media-switch-track"></span>
                            <span class="ig-personal-bot-label">استفاده از ربات شخصی من</span>
                        </label>
                        <?php endif; ?>
                    </div>
                </form>
            <?php endforeach; ?>

            <section class="ig-messenger-card ig-connection-card">
                <div class="ig-messenger-card-title">
                    <span class="ig-messenger-logo ig-logo-instagram">◎</span>
                    <div><h4>اینستاگرام</h4><p><?= $hasSavedKey ? 'کلید API ذخیره شده' : 'نیاز به تنظیم کلید API' ?></p></div>
                    <span class="ig-messenger-dot <?= $hasSavedKey ? 'ready' : '' ?>"></span>
                </div>
                <form method="post" action="index.php?module=instagram-connect" class="ig-instagram-form" autocomplete="off">
                    <input type="hidden" name="_csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="save_key">
                    <label for="chirpie_api_key">Chirpie API Key</label>
                    <div class="ig-key-field">
                        <input id="chirpie_api_key" name="chirpie_api_key" type="password" dir="ltr" value="<?= $hasSavedKey && is_string($chirpieKey) ? e($chirpieKey) : '' ?>" placeholder="<?= $hasSavedKey ? 'کلید ذخیره شده' : 'کلید API را وارد کن' ?>" autocomplete="new-password" <?= $hasSavedKey ? '' : 'required' ?>>
                        <button type="button" class="ig-eye-button" id="toggleChirpieKey" aria-label="نمایش یا مخفی‌کردن کلید" title="نمایش یا مخفی‌کردن کلید">
                            <svg id="chirpieEyeIcon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div>
                   
                    <label for="ig_account_id">حساب اینستاگرام</label>
                    <select id="ig_account_id" name="account_id" <?= !$hasSavedKey || !is_string($chirpieKey) || $accountLoadError !== '' || count($activeInstagramAccounts) === 0 ? 'disabled' : '' ?> <?= count($activeInstagramAccounts) > 1 && $savedInstagramAccountId === '' ? '' : '' ?>>
                        <?php if (!$hasSavedKey || !is_string($chirpieKey)): ?>
                            <option value="">ابتدا کلید API را وارد کن</option>
                        <?php elseif ($accountLoadError !== ''): ?>
                            <option value="">دریافت حساب‌ها ناموفق بود</option>
                        <?php elseif (count($activeInstagramAccounts) === 0): ?>
                            <option value=""><?= (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') ? 'برای دریافت حساب‌ها، کلید را ذخیره کن' : 'حساب فعالی پیدا نشد' ?></option>
                        <?php else: ?>
                            <?php if (count($activeInstagramAccounts) > 1 && $savedInstagramAccountId === ''): ?>
                                <option value="">حساب موردنظر را انتخاب کن</option>
                            <?php endif; ?>
                            <?php foreach ($activeInstagramAccounts as $account): ?>
                                <option value="<?= e((string) $account['id']) ?>" <?= ($savedInstagramAccountId !== '' && hash_equals($savedInstagramAccountId, (string) $account['id'])) || (count($activeInstagramAccounts) === 1) ? 'selected' : '' ?>><?= e((string) ($account['username'] ?? $account['display_name'] ?? 'Instagram')) ?></option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                    <?php if ($accountLoadError !== ''): ?><p class="ig-messenger-hint"><?= e($accountLoadError) ?></p><?php elseif (count($activeInstagramAccounts) === 0 && $hasSavedKey): ?><p class="ig-messenger-hint">ابتدا حساب Instagram را در Chirpie متصل کن.</p><?php endif; ?>
                    <div class="ig-auto-save-status" role="status" aria-live="polite"></div>
                </form>
                <?php if ($hasSavedKey): ?>
                    <form method="post" action="index.php?module=instagram-connect" class="ig-remove-form" data-app-confirm="کلید اینستاگرام حذف شود؟">
                        <input type="hidden" name="_csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="remove_key">
                        
                    </form>
                <?php endif; ?>

            </section>


        </div>
     
    </section>


</section>




<script>
(function(){
  function attachEye(input,button,icon){
    if(!input||!button)return;
    button.addEventListener("click",function(){
      var show=input.type==="password"; input.type=show?"text":"password";
      button.setAttribute("aria-pressed",show?"true":"false");
      if(icon) icon.innerHTML=show ? '<path d="M3 3l18 18"/><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a16 16 0 0 1-3.1 3.9"/><path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10 10 0 0 0 4-.8"/>' : '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/> ';
    });
  }
  attachEye(document.getElementById("chirpie_api_key"),document.getElementById("toggleChirpieKey"),document.getElementById("chirpieEyeIcon"));
  document.querySelectorAll("[data-toggle-password]").forEach(function(b){attachEye(document.getElementById(b.getAttribute("data-toggle-password")),b,b.querySelector("svg"));});
   document.querySelectorAll(".ig-personal-bot-control").forEach(function(control){
     var toggle=control.querySelector('input[name="personal_bot"]'),form=control.closest("form");
     if(!toggle||!form)return;
     var fields=form.querySelector(".ig-personal-bot-fields"),credential=fields?fields.querySelector('[name="credential"]'):null;
     function update(){var enabled=toggle.checked;if(fields)fields.hidden=!enabled;if(credential){credential.disabled=!enabled;credential.required=enabled&&!credential.value.trim();}var test=form.querySelector(".ig-test-telegram,.ig-test-bale,.ig-test-rubika");if(test)test.textContent=enabled?"تست ربات شخصی":"تست ربات مرکزی";}
     update();toggle.addEventListener("change",update);
     if(credential)credential.addEventListener("input",function(){credential.required=toggle.checked&&!credential.value.trim();});
   });
  document.querySelectorAll(".ig-test-telegram, .ig-test-bale, .ig-test-rubika").forEach(function(button){
    button.addEventListener("click",async function(){
      var form=button.closest("form");
      if(!form)return;
      var data=new FormData(form);
      data.set("action",button.classList.contains("ig-test-rubika")?"test_rubika":(button.classList.contains("ig-test-bale")?"test_bale":"test_telegram"));
      var panel=form.querySelector(".ig-telegram-test-result");
      if(!panel){
        panel=document.createElement("div");
        panel.className="ig-telegram-test-result";
        panel.innerHTML='<div class="ig-telegram-test-message"></div><textarea class="ig-telegram-test-raw" readonly dir="ltr"></textarea><button type="button" class="btn btn-secondary ig-copy-telegram-error">کپی متن خطا</button>';
        button.insertAdjacentElement("afterend",panel);
      }
      var messageNode=panel.querySelector(".ig-telegram-test-message");
      var rawNode=panel.querySelector(".ig-telegram-test-raw");
      var copyButton=panel.querySelector(".ig-copy-telegram-error");
      panel.style.display="block";
      rawNode.style.display="none";
      copyButton.style.display="none";
      messageNode.textContent="در حال بررسی اتصال…";
      button.disabled=true;
      var oldText=button.textContent;
      button.textContent="در حال تست اتصال…";
      try{
        var response=await fetch(window.location.pathname+window.location.search,{method:"POST",body:data,credentials:"same-origin",headers:{"X-Requested-With":"XMLHttpRequest"}});
        var raw=await response.text();
        var result=null;
        try{result=JSON.parse(raw);}catch(parseError){}
        if(!result || typeof result.message!=="string"){
          messageNode.textContent="پاسخ سرور JSON معتبر نیست. متن پاسخ در کادر زیر قرار دارد.";
          rawNode.value=raw || "(پاسخ خالی از سرور دریافت شد)";
          rawNode.style.display="block";
          copyButton.style.display="inline-block";
          panel.style.borderColor="#dc2626";
          panel.style.background="#fef2f2";
          panel.style.color="#991b1b";
          return;
        }
        messageNode.textContent=result.message;
        panel.style.borderColor=result.success?"#16a34a":"#dc2626";
        panel.style.background=result.success?"#f0fdf4":"#fef2f2";
        panel.style.color=result.success?"#166534":"#991b1b";
        if(!response.ok || !result.success){
          rawNode.value=raw;
          rawNode.style.display="block";
          copyButton.style.display="inline-block";
        }
      }catch(error){
        messageNode.textContent="خطا در ارتباط با سرور: "+(error.message||"خطای نامشخص");
        rawNode.value=error.stack||error.message||String(error);
        rawNode.style.display="block";
        copyButton.style.display="inline-block";
        panel.style.borderColor="#dc2626";
        panel.style.background="#fef2f2";
        panel.style.color="#991b1b";
      }finally{
        button.disabled=false;
        button.textContent=oldText;
      }
    });
  });
  document.addEventListener("click",function(event){
    var copyButton=event.target.closest(".ig-copy-telegram-error");
    if(!copyButton)return;
    var panel=copyButton.closest(".ig-telegram-test-result");
    var text=panel?panel.querySelector(".ig-telegram-test-raw").value:"";
    if(navigator.clipboard&&window.isSecureContext){
      navigator.clipboard.writeText(text).then(function(){copyButton.textContent="کپی شد";}).catch(function(){panel.querySelector(".ig-telegram-test-raw").select();document.execCommand("copy");copyButton.textContent="کپی شد";});
    }else{
      panel.querySelector(".ig-telegram-test-raw").select();
      document.execCommand("copy");
      copyButton.textContent="کپی شد";
    }
  });
  document.querySelectorAll("form.ig-messenger-card,form.ig-instagram-form").forEach(function(form){
    var timer=null,busy=false,queued=false,status=form.querySelector(".ig-auto-save-status");
    if(!status){status=document.createElement("div");status.className="ig-auto-save-status";status.setAttribute("role","status");form.appendChild(status);}
    function say(t,s){status.textContent=t;status.className="ig-auto-save-status"+(s?" is-"+s:"");}
    async function save(){
      if(busy){queued=true;return;} if(!form.checkValidity()){say("اطلاعات اتصال را کامل کن.","error");return;}
      busy=true;say("در حال ذخیره خودکار…","saving");
      try{
        var response=await fetch(window.location.pathname+window.location.search,{method:"POST",body:new FormData(form),credentials:"same-origin",headers:{"X-Requested-With":"XMLHttpRequest"}});
        var html=await response.text(),doc=new DOMParser().parseFromString(html,"text/html");
        var notice=doc.querySelector(".instagram-settings .success,.instagram-settings .notice"),message=notice?notice.textContent.trim():"";
        if(!response.ok||(notice&&notice.classList.contains("notice")))throw new Error(message||"ذخیره انجام نشد.");
        if(form.classList.contains("ig-instagram-form")){var fresh=doc.getElementById("ig_account_id"),current=form.querySelector("#ig_account_id");if(fresh&&current){var selected=current.value;current.innerHTML=fresh.innerHTML;if(Array.from(current.options).some(function(o){return o.value===selected;}))current.value=selected;current.disabled=fresh.disabled;}}
        say(message||"تغییرات ذخیره شد.","success");
      }catch(e){say(e.message||"ذخیره انجام نشد.","error");}
      finally{busy=false;if(queued){queued=false;save();}}
    }
    function schedule(){clearTimeout(timer);say("تغییرات در انتظار ذخیره…","pending");timer=setTimeout(save,900);}
    form.addEventListener("submit",function(e){e.preventDefault();clearTimeout(timer);save();});
    form.querySelectorAll("input:not([type=hidden]):not([type=password]),select,textarea").forEach(function(el){el.addEventListener("input",schedule);el.addEventListener("change",schedule);});
    form.querySelectorAll("input[type=password]").forEach(function(el){el.addEventListener("change",schedule);el.addEventListener("blur",function(){if(el.value.trim())schedule();});});
  });
})();
</script>



