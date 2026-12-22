<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/settings.php';

/**
 * Server-side Telegram gateway client.
 * Worker URL, bot username, and Gateway secret are read from the encrypted
 * CMS Cloudflare connection settings, with environment/legacy fallbacks.
 */

function cms_telegram_gateway_config(): array
{
    $saved = cms_cloudflare_settings_read();
    $base = trim((string)($saved['telegram_worker_url'] ?? ''));
    if ($base === '') $base = trim((string)getenv('CLOUDFLARE_TELEGRAM_WORKER_URL'));
    $parts = parse_url($base);
    if (
        $base === '' || !is_array($parts)
        || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])
        || !in_array((int)($parts['port'] ?? 443), [443], true)
    ) {
        throw new RuntimeException('آدرس Worker تلگرام در تنظیمات سرور معتبر نیست.');
    }

    $key = trim((string)($saved['telegram_gateway_key'] ?? ''));
    if ($key === '' && function_exists('app_secret_get')) $key = trim((string)app_secret_get('telegram_gateway_key'));
    if ($key === '') $key = trim((string)getenv('CLOUDFLARE_TELEGRAM_GATEWAY_KEY'));
    if ($key === '' || strlen($key) > 500 || preg_match('/[\r\n]/', $key)) {
        throw new RuntimeException('کلید Gateway تلگرام تنظیم نشده است.');
    }
    return ['base' => rtrim($base, '/'), 'key' => $key];
}

function cms_telegram_gateway_connect_url(int $appUserId): string
{
    if ($appUserId < 1) return '';
    try {
        $config = cms_telegram_gateway_config();
        $saved = cms_cloudflare_settings_read();
        $username = trim((string)($saved['telegram_bot_username'] ?? ''));
        if ($username === '') $username = trim((string)getenv('CLOUDFLARE_TELEGRAM_BOT_USERNAME'));
        if ($username === '' || !preg_match('/^[A-Za-z0-9_]{5,32}$/', $username)) return '';
        $payload = 'u' . $appUserId . '_' . substr(hash_hmac('sha256', (string)$appUserId, $config['key']), 0, 32);
        return 'https://t.me/' . $username . '?start=' . rawurlencode($payload);
    } catch (Throwable $e) {
        return '';
    }
}

function cms_telegram_gateway_request(string $path, array $fields, ?string $photoPath = null): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'message' => 'افزونه cURL در PHP فعال نیست.'];
    }
    try {
        $config = cms_telegram_gateway_config();
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    }

    $url = $config['base'] . '/' . ltrim($path, '/');
    $headers = ['X-Gateway-Key: ' . $config['key']];
    $options = [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => $headers,
    ];

    if ($photoPath !== null) {
        if (!is_file($photoPath) || !is_readable($photoPath) || filesize($photoPath) > 8 * 1024 * 1024) {
            return ['ok' => false, 'message' => 'فایل تصویر معتبر نیست یا از ۸ مگابایت بزرگ‌تر است.'];
        }
        $mime = function_exists('mime_content_type') ? (mime_content_type($photoPath) ?: 'application/octet-stream') : 'application/octet-stream';
        if (!str_starts_with($mime, 'image/')) {
            return ['ok' => false, 'message' => 'فایل انتخاب‌شده تصویر معتبر نیست.'];
        }
        $fields['photo'] = new CURLFile($photoPath, $mime, basename($photoPath));
        $options[CURLOPT_POSTFIELDS] = $fields;
    } else {
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER] = $headers;
        $options[CURLOPT_POSTFIELDS] = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    $handle = curl_init($url);
    if ($handle === false) return ['ok' => false, 'message' => 'آماده‌سازی درخواست Gateway ناموفق بود.'];
    curl_setopt_array($handle, $options);
    $raw = curl_exec($handle);
    $error = curl_error($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);

    $data = is_string($raw) ? json_decode($raw, true) : null;
    if ($error !== '' || $status < 200 || $status >= 300 || !is_array($data) || empty($data['ok'])) {
        $detail = is_array($data) ? (string)($data['error'] ?? '') : '';
        return ['ok' => false, 'message' => $error !== '' ? $error : ($detail !== '' ? $detail : 'ارسال از طریق Gateway ناموفق بود (HTTP ' . $status . ').')];
    }
    return ['ok' => true, 'message' => 'پیام با موفقیت ارسال شد.'];
}

function cms_telegram_gateway_send_message(string $channelId, string $message): array
{
    $channelId = trim($channelId);
    $message = trim($message);
    if ($channelId === '' || strlen($channelId) > 200 || $message === '' || (function_exists('mb_strlen') ? mb_strlen($message, 'UTF-8') : strlen($message)) > 4000) {
        return ['ok' => false, 'message' => 'شناسه کانال یا متن پیام معتبر نیست.'];
    }
    return cms_telegram_gateway_request('send-channel-message', ['channel_id' => $channelId, 'text' => $message]);
}

function cms_telegram_gateway_send_photo(string $channelId, string $photoPath, string $caption = ''): array
{
    $channelId = trim($channelId);
    if ($channelId === '' || strlen($channelId) > 200 || (function_exists('mb_strlen') ? mb_strlen($caption, 'UTF-8') : strlen($caption)) > 1024) {
        return ['ok' => false, 'message' => 'شناسه کانال یا توضیح تصویر معتبر نیست.'];
    }
    return cms_telegram_gateway_request('send-channel-photo', ['channel_id' => $channelId, 'caption' => $caption], $photoPath);
}
