<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/github.php';

/** Cloudflare connection settings; secrets are encrypted in the private integrations directory. */
function cms_cloudflare_settings_path(): string
{
    return cms_github_storage_directory() . DIRECTORY_SEPARATOR . 'cloudflare.json';
}

function cms_cloudflare_settings_read(): array
{
    $path = cms_cloudflare_settings_path();
    if (is_link($path)) throw new RuntimeException('فایل تنظیمات Cloudflare معتبر نیست.');
    if (!is_file($path)) {
        return [
            'schema' => 1,
            'telegram_worker_url' => '',
            'telegram_bot_username' => '',
            'telegram_gateway_key' => '',
            'google_proxy_url' => '',
            'google_proxy_key' => '',
            'updated_at' => null,
        ];
    }
    $raw = @file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true, 16) : null;
    if (!is_array($data) || array_is_list($data) || (int)($data['schema'] ?? 0) !== 1) {
        throw new RuntimeException('ساختار تنظیمات Cloudflare معتبر نیست.');
    }
    return [
        'schema' => 1,
        'telegram_worker_url' => (string)($data['telegram_worker_url'] ?? ''),
        'telegram_bot_username' => (string)($data['telegram_bot_username'] ?? ''),
        'telegram_gateway_key' => is_array($data['telegram_gateway_key'] ?? null) ? cms_github_decrypt_token($data['telegram_gateway_key']) : '',
        'google_proxy_url' => (string)($data['google_proxy_url'] ?? ''),
        'google_proxy_key' => is_array($data['google_proxy_key'] ?? null) ? cms_github_decrypt_token($data['google_proxy_key']) : '',
        'updated_at' => is_string($data['updated_at'] ?? null) ? $data['updated_at'] : null,
    ];
}

function cms_cloudflare_validate_worker_url(mixed $value, string $label): string
{
    if (!is_string($value) || strlen($value) > 500) throw new InvalidArgumentException($label . ' معتبر نیست.');
    $value = trim($value);
    if ($value === '') return '';
    $parts = parse_url($value);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])
        || !in_array((int)($parts['port'] ?? 443), [443], true)
        || !in_array((string)($parts['path'] ?? ''), ['', '/'], true)
        || preg_match('/\\A(?=.{1,253}\\z)[A-Za-z0-9.-]+\\.[A-Za-z]{2,}\\z/D', (string)$parts['host']) !== 1) {
        throw new InvalidArgumentException($label . ' باید آدرس HTTPS معتبر Worker و بدون مسیر اضافی باشد.');
    }
    return rtrim($value, '/');
}

function cms_cloudflare_settings_save(array $input): void
{
    $current = cms_cloudflare_settings_read();
    $telegramUrl = cms_cloudflare_validate_worker_url($input['telegram_worker_url'] ?? '', 'آدرس Worker تلگرام');
    $googleUrl = cms_cloudflare_validate_worker_url($input['google_proxy_url'] ?? '', 'آدرس Worker گوگل');
    $username = trim(is_string($input['telegram_bot_username'] ?? null) ? $input['telegram_bot_username'] : '');
    if ($username !== '' && preg_match('/\\A[A-Za-z0-9_]{5,32}\\z/D', $username) !== 1) {
        throw new InvalidArgumentException('نام کاربری ربات تلگرام معتبر نیست؛ @ را وارد نکن.');
    }

    $telegramKey = $input['telegram_gateway_key'] ?? '';
    $googleKey = $input['google_proxy_key'] ?? '';
    if (!is_string($telegramKey) || strlen($telegramKey) > 4096 || ($telegramKey !== '' && preg_match('/[\\x00-\\x20\\x7f]/', $telegramKey))) {
        throw new InvalidArgumentException('کلید Gateway تلگرام معتبر نیست.');
    }
    if (!is_string($googleKey) || strlen($googleKey) > 4096 || ($googleKey !== '' && preg_match('/[\\x00-\\x20\\x7f]/', $googleKey))) {
        throw new InvalidArgumentException('کلید Proxy گوگل معتبر نیست.');
    }

    $record = [
        'schema' => 1,
        'telegram_worker_url' => $telegramUrl,
        'telegram_bot_username' => $username,
        'telegram_gateway_key' => $telegramKey !== '' ? cms_github_encrypt_token($telegramKey) : ($current['telegram_gateway_key'] !== '' ? cms_github_encrypt_token($current['telegram_gateway_key']) : []),
        'google_proxy_url' => $googleUrl,
        'google_proxy_key' => $googleKey !== '' ? cms_github_encrypt_token($googleKey) : ($current['google_proxy_key'] !== '' ? cms_github_encrypt_token($current['google_proxy_key']) : []),
        'updated_at' => gmdate(DATE_ATOM),
    ];

    $path = cms_cloudflare_settings_path();
    if (is_link($path) || is_link(dirname($path))) throw new RuntimeException('مسیر ذخیره تنظیمات Cloudflare امن نیست.');
    $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(8));
    $handle = @fopen($tmp, 'x+b');
    if (!is_resource($handle)) throw new RuntimeException('فایل موقت تنظیمات Cloudflare ساخته نشد.');
    try {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($tmp, 0600)) throw new RuntimeException('محدودکردن دسترسی فایل موقت Cloudflare ناموفق بود.');
        if (fwrite($handle, $json) !== strlen($json) || !fflush($handle)) throw new RuntimeException('ذخیره تنظیمات Cloudflare کامل نشد.');
        if (function_exists('fsync')) @fsync($handle);
    } catch (Throwable $e) {
        fclose($handle);
        if (!is_link($tmp) && is_file($tmp)) @unlink($tmp);
        throw $e;
    }
    fclose($handle);
    if (!@rename($tmp, $path)) {
        if (!is_link($tmp) && is_file($tmp)) @unlink($tmp);
        throw new RuntimeException('ثبت تنظیمات Cloudflare ناموفق بود.');
    }
    if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($path, 0600) || ((@fileperms($path) & 0777) !== 0600))) {
        throw new RuntimeException('مجوز فایل تنظیمات خصوصی Cloudflare معتبر نیست.');
    }
}
