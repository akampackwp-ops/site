<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/github.php';

/** Cloudflare connection settings; secrets are encrypted in the private integrations directory. */

/** Encrypt Cloudflare secrets without GitHub-token-specific length restrictions. */
function cms_cloudflare_encrypt_secret(string $secret): array
{
    if ($secret === '') return [];
    if (strlen($secret) > 4096 || preg_match('/[\\x00-\\x20\\x7f]/', $secret) === 1) {
        throw new InvalidArgumentException('مقدار محرمانه Cloudflare معتبر نیست.');
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($secret, 'aes-256-gcm', cms_github_key(), OPENSSL_RAW_DATA, $iv, $tag, 'kaveh-github-v1', 16);
    if (!is_string($cipher)) throw new RuntimeException('رمزنگاری اطلاعات Cloudflare ناموفق بود.');
    return ['iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'value' => base64_encode($cipher)];
}

function cms_cloudflare_decrypt_secret(mixed $box): string
{
    if ($box === [] || $box === null) return '';
    if (!is_array($box) || array_diff(array_keys($box), ['iv', 'tag', 'value']) !== []
        || !isset($box['iv'], $box['tag'], $box['value'])
        || !is_string($box['iv']) || !is_string($box['tag']) || !is_string($box['value'])) {
        throw new RuntimeException('ساختار اطلاعات رمزنگاری‌شده Cloudflare معتبر نیست.');
    }
    $iv = base64_decode($box['iv'], true);
    $tag = base64_decode($box['tag'], true);
    $cipher = base64_decode($box['value'], true);
    if (!is_string($iv) || strlen($iv) !== 12 || base64_encode($iv) !== $box['iv']
        || !is_string($tag) || strlen($tag) !== 16 || base64_encode($tag) !== $box['tag']
        || !is_string($cipher) || strlen($cipher) < 1 || strlen($cipher) > 4096
        || base64_encode($cipher) !== $box['value']) {
        throw new RuntimeException('اطلاعات رمزنگاری‌شده Cloudflare معتبر نیست.');
    }
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', cms_github_key(), OPENSSL_RAW_DATA, $iv, $tag, 'kaveh-github-v1');
    if (!is_string($plain) || $plain === '' || strlen($plain) > 4096
        || preg_match('/[\\x00-\\x20\\x7f]/', $plain) === 1) {
        throw new RuntimeException('رمزگشایی اطلاعات Cloudflare ناموفق بود.');
    }
    return $plain;
}
function cms_cloudflare_settings_path(): string
{
    return cms_github_storage_directory() . DIRECTORY_SEPARATOR . 'cloudflare.json';
}

function cms_cloudflare_settings_read(): array
{
    $path = cms_cloudflare_settings_path();
    if (is_link($path)) throw new RuntimeException('فایل تنظیمات Cloudflare معتبر نیست.');
    clearstatcache(true, $path);
    $before = @lstat($path);
    if ($before === false) {
        if (file_exists($path) || is_link($path)) throw new RuntimeException('مسیر تنظیمات Cloudflare قابل بررسی نیست.');
        return [
            'schema' => 2,
            'worker_url' => '',
            'telegram_bot_username' => '',
            'telegram_gateway_key' => '',
            'updated_at' => null,
        ];
    }
    if (($before['mode'] & 0170000) !== 0100000 || is_link($path)
        || !is_int($before['size'] ?? null) || $before['size'] < 2 || $before['size'] > 32768) {
        throw new RuntimeException('حجم یا نوع فایل تنظیمات Cloudflare معتبر نیست.');
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) throw new RuntimeException('فایل تنظیمات Cloudflare باز نشد.');
    try {
        $opened = @fstat($handle);
        if (!is_array($opened) || (($opened['mode'] & 0170000) !== 0100000)
            || (int)$opened['dev'] !== (int)$before['dev'] || (int)$opened['ino'] !== (int)$before['ino']
            || (int)$opened['size'] !== (int)$before['size']) {
            throw new RuntimeException('هویت فایل تنظیمات Cloudflare معتبر نیست.');
        }
        $raw = stream_get_contents($handle, 32769);
        $after = @fstat($handle);
        clearstatcache(true, $path);
        $pathAfter = @lstat($path);
        if (!is_string($raw) || strlen($raw) > 32768 || !is_array($after) || !is_array($pathAfter)
            || is_link($path) || (int)$after['dev'] !== (int)$opened['dev']
            || (int)$after['ino'] !== (int)$opened['ino'] || (int)$after['size'] !== strlen($raw)
            || (int)$pathAfter['dev'] !== (int)$opened['dev'] || (int)$pathAfter['ino'] !== (int)$opened['ino']
            || (int)$pathAfter['size'] !== strlen($raw)) {
            throw new RuntimeException('فایل تنظیمات Cloudflare هنگام خواندن تغییر کرد.');
        }
    } finally {
        fclose($handle);
    }
    $data = json_decode($raw, true, 16);
    if (!is_array($data) || array_is_list($data) || !in_array((int)($data['schema'] ?? 0), [1, 2], true)) {
        throw new RuntimeException('ساختار تنظیمات Cloudflare معتبر نیست.');
    }
    return [
        'schema' => 2,
        'worker_url' => (string)($data['worker_url'] ?? $data['telegram_worker_url'] ?? $data['google_proxy_url'] ?? ''),
        'telegram_bot_username' => (string)($data['telegram_bot_username'] ?? ''),
        'telegram_gateway_key' => cms_cloudflare_decrypt_secret($data['telegram_gateway_key'] ?? []),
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
    $workerUrl = cms_cloudflare_validate_worker_url($input['worker_url'] ?? $current['worker_url'], 'آدرس Worker مشترک');
    $username = trim(is_string($input['telegram_bot_username'] ?? null) ? $input['telegram_bot_username'] : (string)$current['telegram_bot_username']);
    if ($username !== '' && preg_match('/\\A[A-Za-z0-9_]{5,32}\\z/D', $username) !== 1) {
        throw new InvalidArgumentException('نام کاربری ربات تلگرام معتبر نیست؛ @ را وارد نکن.');
    }

    $clearGatewayKey = ($input['clear_gateway_key'] ?? '') === '1';
    $telegramKey = $input['telegram_gateway_key'] ?? '';
    if (!is_string($telegramKey) || strlen($telegramKey) > 4096 || ($telegramKey !== '' && preg_match('/[\\x00-\\x20\\x7f]/', $telegramKey))) {
        throw new InvalidArgumentException('کلید Gateway تلگرام معتبر نیست.');
    }

    $record = [
        'schema' => 2,
        'worker_url' => $workerUrl,
        'telegram_bot_username' => $username,
        'telegram_gateway_key' => $clearGatewayKey ? [] : ($telegramKey !== '' ? cms_cloudflare_encrypt_secret($telegramKey) : ($current['telegram_gateway_key'] !== '' ? cms_cloudflare_encrypt_secret($current['telegram_gateway_key']) : [])),
        'updated_at' => gmdate(DATE_ATOM),
    ];

    $path = cms_cloudflare_settings_path();
    if (is_link($path) || is_link(dirname($path))) throw new RuntimeException('مسیر ذخیره تنظیمات Cloudflare امن نیست.');
    $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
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

    // Read the committed file back and verify that the shared Gateway secret decrypts
    // to the exact value accepted by this save operation.
    $verified = cms_cloudflare_settings_read();
    if (!hash_equals($workerUrl, (string) $verified['worker_url'])
        || !hash_equals($username, (string) $verified['telegram_bot_username'])
        || !hash_equals($clearGatewayKey ? '' : ($telegramKey !== '' ? $telegramKey : (string) $current['telegram_gateway_key']), (string) $verified['telegram_gateway_key'])
) {
        throw new RuntimeException('تأیید اطلاعات ذخیره‌شده Cloudflare ناموفق بود؛ مقدار ذخیره‌شده با اطلاعات ارسالی یکسان نیست.');
    }
}

function cms_cloudflare_settings_disconnect(): void
{
    cms_cloudflare_settings_save([
        'worker_url' => '',
        'telegram_bot_username' => '',
        'telegram_gateway_key' => '',
        'clear_gateway_key' => '1',
    ]);
}

/**
 * Check whether the configured Cloudflare Worker endpoint is reachable.
 * Any HTTP response means the host answered; this does not authenticate API secrets.
 */
function cms_cloudflare_connection_status(string $workerUrl, string $gatewayKey): array
{
    if ($workerUrl === '') return ['connected' => false, 'message' => 'آدرس Worker تنظیم نشده است.'];
    if ($gatewayKey === '') return ['connected' => false, 'message' => 'کلید Gateway وارد نشده است.'];
    if (!function_exists('curl_init')) return ['connected' => false, 'message' => 'افزونه cURL در PHP فعال نیست.'];

    $handle = curl_init($workerUrl . '/health');
    if ($handle === false) return ['connected' => false, 'message' => 'آزمایش اتصال آغاز نشد.'];
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['X-Gateway-Key: ' . $gatewayKey, 'Accept: application/json'],
        CURLOPT_USERAGENT => 'Kaveh-CMS-Worker-Health/1.1',
    ]);
    $body = curl_exec($handle);
    $httpCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $errorNumber = curl_errno($handle);
    curl_close($handle);

    if ($httpCode === 200 && is_string($body)) {
        $result = json_decode($body, true);
        if (is_array($result) && ($result['ok'] ?? false) === true
            && ($result['authenticated'] ?? false) === true
            && ($result['service'] ?? '') === 'kavehai') {
            return ['connected' => true, 'reachable' => true, 'message' => 'Worker در دسترس است و کلید Gateway تأیید شد.'];
        }
    }
    if ($httpCode === 401) {
        return [
            'connected' => false,
            'reachable' => true,
            'diagnostic' => 'gateway_rejected',
            'message' => 'Worker درخواست را دریافت کرده و هدر X-Gateway-Key ارسال شده است، اما خود Worker کلید را رد کرده (HTTP 401). کلید در CMS خوانده و به درخواست افزوده شده؛ بنابراین مقدار GATEWAY_KEY محیط فعال Worker را بررسی کن. اگر چند Environment یا Deployment داری، Secret باید در همان محیطی تعریف شده باشد که دامنه workers.dev به آن وصل است. پس از تغییر Secret، Worker را Deploy کن.',
        ];
    }
    if ($httpCode === 503) return ['connected' => false, 'reachable' => true, 'diagnostic' => 'gateway_missing', 'message' => 'Worker در دسترس است، اما در محیط فعال آن Secret با نام دقیق GATEWAY_KEY تعریف نشده است. Secret را در Environment متصل به Deployment دامنه workers.dev اضافه و Worker را Deploy کن.'];
    $curlMessage = curl_strerror($errorNumber);
    if ($errorNumber === CURLE_COULDNT_RESOLVE_HOST) {
        return ['connected' => false, 'message' => 'خطای DNS سرور میزبان: نام دامنه Worker resolve نشد. این خطا قبل از بررسی کلید رخ می‌دهد؛ DNS خروجی هاست یا تنظیمات resolver سرور باید توسط شرکت میزبانی بررسی شود.'];
    }
    return ['connected' => false, 'reachable' => $errorNumber === CURLE_OK, 'message' => $errorNumber === CURLE_OPERATION_TIMEDOUT
        ? 'اتصال IPv4 به Worker در مهلت ۱۵ ثانیه پاسخ نداد؛ شبکه خروجی سرور یا مسیر Worker را بررسی کن.'
        : ($errorNumber !== CURLE_OK
            ? 'خطای ارتباط cURL (' . $errorNumber . '): ' . $curlMessage
            : 'Worker پاسخ داد، اما کد HTTP یا ساختار پاسخ معتبر نبود (HTTP ' . $httpCode . ').')];
}

/** Stable identity for the exact endpoint and Gateway secret that were verified. */
function cms_cloudflare_connection_fingerprint(string $workerUrl, string $gatewayKey): string
{
    return hash('sha256', $workerUrl . "\\0" . hash('sha256', $gatewayKey));
}

function cms_cloudflare_connection_status_path(): string
{
    return dirname(cms_cloudflare_settings_path()) . DIRECTORY_SEPARATOR . 'cloudflare-status.json';
}

/** Persist the last explicit health-check result without storing credentials. */
function cms_cloudflare_connection_status_store(array $status): void
{
    $config = cms_cloudflare_settings_read();
    $record = [
        'schema' => 1,
        'fingerprint' => cms_cloudflare_connection_fingerprint((string)$config['worker_url'], (string)$config['telegram_gateway_key']),
        'connected' => ($status['connected'] ?? false) === true,
        'reachable' => ($status['reachable'] ?? false) === true,
        'message' => is_string($status['message'] ?? null) ? substr($status['message'], 0, 1200) : '',
        'checked_at' => gmdate(DATE_ATOM),
    ];
    $path = cms_cloudflare_connection_status_path();
    if (is_link($path) || is_link(dirname($path))) throw new RuntimeException('مسیر وضعیت Cloudflare امن نیست.');
    $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(8));
    $handle = @fopen($tmp, 'x+b');
    if (!is_resource($handle)) throw new RuntimeException('فایل وضعیت Cloudflare ساخته نشد.');
    try {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($tmp, 0600)) throw new RuntimeException('محدودکردن دسترسی فایل وضعیت Cloudflare ناموفق بود.');
        if (fwrite($handle, $json) !== strlen($json) || !fflush($handle)) throw new RuntimeException('ذخیره وضعیت Cloudflare کامل نشد.');
        if (function_exists('fsync')) @fsync($handle);
    } catch (Throwable $e) {
        fclose($handle);
        if (!is_link($tmp) && is_file($tmp)) @unlink($tmp);
        throw $e;
    }
    fclose($handle);
    if (!@rename($tmp, $path)) {
        if (!is_link($tmp) && is_file($tmp)) @unlink($tmp);
        throw new RuntimeException('ثبت وضعیت Cloudflare ناموفق بود.');
    }
    if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($path, 0600) || ((@fileperms($path) & 0777) !== 0600))) {
        throw new RuntimeException('مجوز فایل وضعیت Cloudflare معتبر نیست.');
    }
}

/** Reuse the last successful check when credentials and endpoint have not changed. */
function cms_cloudflare_connection_status_cached(): array
{
    $config = cms_cloudflare_settings_read();
    $refresh = static function () use ($config): array {
        $status = cms_cloudflare_connection_status((string)$config['worker_url'], (string)$config['telegram_gateway_key']);
        cms_cloudflare_connection_status_store($status);
        $status['checked_at'] = gmdate(DATE_ATOM);
        return $status;
    };
    $path = cms_cloudflare_connection_status_path();
    if (is_link($path)) {
        return ['connected' => false, 'reachable' => false, 'message' => 'فایل وضعیت ذخیره‌شده Cloudflare معتبر نیست.'];
    }
    if (!is_file($path)) {
        if (trim((string)$config['worker_url']) === '' || trim((string)$config['telegram_gateway_key']) === '') {
            return ['connected' => false, 'reachable' => false, 'message' => 'ابتدا آدرس Worker و کلید Gateway را ذخیره کن.'];
        }
        $initial = $refresh();
        $initial['message'] .= ' (بررسی اولیه خودکار)';
        return $initial;
    }
    $before = @lstat($path);
    if (!is_array($before) || (($before['mode'] ?? 0) & 0170000) !== 0100000
        || !is_int($before['size'] ?? null) || $before['size'] < 2 || $before['size'] > 8192) {
        return $refresh();
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) return is_link($path) ? ['connected' => false, 'reachable' => false, 'message' => 'فایل وضعیت ذخیره‌شده Cloudflare معتبر نیست.'] : $refresh();
    $opened = @fstat($handle);
    $raw = is_array($opened) && ($opened['dev'] ?? null) === ($before['dev'] ?? null)
        && ($opened['ino'] ?? null) === ($before['ino'] ?? null) ? stream_get_contents($handle, 8193) : false;
    $after = @fstat($handle);
    fclose($handle);
    $current = @lstat($path);
    if (!is_string($raw) || strlen($raw) !== (int)$before['size'] || !is_array($after) || !is_array($current)
        || ($after['dev'] ?? null) !== ($before['dev'] ?? null) || ($after['ino'] ?? null) !== ($before['ino'] ?? null)
        || ($current['dev'] ?? null) !== ($before['dev'] ?? null) || ($current['ino'] ?? null) !== ($before['ino'] ?? null)
        || is_link($path)) {
        return is_link($path)
            ? ['connected' => false, 'reachable' => false, 'message' => 'فایل وضعیت ذخیره‌شده Cloudflare معتبر نیست.']
            : $refresh();
    }
    $data = json_decode($raw, true, 12);
    $fingerprint = cms_cloudflare_connection_fingerprint((string)$config['worker_url'], (string)$config['telegram_gateway_key']);
    if (!is_array($data) || ($data['schema'] ?? null) !== 1
        || !is_string($data['fingerprint'] ?? null) || !hash_equals($fingerprint, $data['fingerprint'])
        || !is_bool($data['connected'] ?? null) || !is_string($data['message'] ?? null)
        || !is_string($data['checked_at'] ?? null)) {
        return $refresh();
    }
    if (!$data['connected']) return $refresh();
    return [
        'connected' => $data['connected'],
        'reachable' => (bool)($data['reachable'] ?? false),
        'message' => $data['message'] . ' (آخرین بررسی: ' . $data['checked_at'] . ')',
        'checked_at' => $data['checked_at'],
    ];
}

