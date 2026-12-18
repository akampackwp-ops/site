<?php
declare(strict_types=1);

/** Global encrypted secrets for system-level integrations. */
function app_secret_read_small_file(string $path, int $maxBytes): ?string
{
    if ($maxBytes < 0 || is_link($path)) return null;
    $handle = @fopen($path, 'rb');
    if (!$handle) return null;
    try {
        $pathStat = @lstat($path);
        $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']
            || (int)$handleStat['size'] < 0 || (int)$handleStat['size'] > $maxBytes) return null;
        $contents = stream_get_contents($handle, $maxBytes + 1);
        $afterStat = @fstat($handle);
        $pathAfter = @lstat($path);
        if (!is_string($contents) || strlen($contents) > $maxBytes
            || strlen($contents) !== (int)$handleStat['size']
            || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
            || is_link($path) || !is_array($pathAfter)
            || (int)$pathAfter['dev'] !== (int)$handleStat['dev']
            || (int)$pathAfter['ino'] !== (int)$handleStat['ino']) return null;
        return $contents;
    } finally {
        fclose($handle);
    }
}

function app_secret_dir(): string
{
    $storage = dirname(__DIR__) . '/storage';
    $dir = $storage . '/private';
    if (is_link($storage) || is_link($dir)) {
        throw new RuntimeException('مسیر ذخیره‌سازی کلیدهای سیستمی شامل پیوند نمادین است.');
    }
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('ساخت پوشه خصوصی کلیدها ناموفق بود.');
    }
    if (!@chmod($dir, 0700)) throw new RuntimeException('تنظیم مجوز خصوصی پوشه کلیدها ناموفق بود.');
    $deny = $dir . '/.htaccess';
    if (is_link($deny)) throw new RuntimeException('فایل محافظ پوشه کلیدها معتبر نیست.');
    if (!is_file($deny)) {
        $handle = @fopen($deny, 'x');
        if ($handle) {
            try {
                $rules = "Options -Indexes\nRequire all denied\nDeny from all\n";
                $offset = 0;
                while ($offset < strlen($rules)) {
                    $written = fwrite($handle, substr($rules, $offset));
                    if ($written === false || $written === 0) throw new RuntimeException('نوشتن فایل محافظ پوشه کلیدها ناقص ماند.');
                    $offset += $written;
                }
                if (!fflush($handle)) throw new RuntimeException('ثبت فایل محافظ پوشه کلیدها ناموفق بود.');
            } catch (Throwable $e) {
                fclose($handle);
                if (!is_link($deny) && is_file($deny)) @unlink($deny);
                throw $e;
            }
            fclose($handle);
            if (is_link($deny) || !@chmod($deny, 0644)) throw new RuntimeException('تنظیم مجوز فایل محافظ پوشه کلیدها ناموفق بود.');
        } elseif (!is_file($deny)) {
            throw new RuntimeException('محافظت از پوشه خصوصی کلیدها ناموفق بود.');
        }
    }
    if (is_link($deny) || !is_file($deny)) throw new RuntimeException('فایل محافظ پوشه کلیدها معتبر نیست.');
    if (!@chmod($deny, 0644)) throw new RuntimeException('تنظیم مجوز فایل محافظ پوشه کلیدها ناموفق بود.');
    $denyRules = app_secret_read_small_file($deny, 4096);
    if (!is_string($denyRules) || !str_contains($denyRules, 'Require all denied') || !str_contains($denyRules, 'Deny from all')) {
        throw new RuntimeException('قوانین محافظت از پوشه کلیدها معتبر نیستند.');
    }
    $index = $dir . '/index.html';
    if (is_link($index)) throw new RuntimeException('فایل محافظ نمایه کلیدها معتبر نیست.');
    if (!is_file($index)) {
        $handle = @fopen($index, 'x');
        if ($handle) {
            fclose($handle);
            if (is_link($index) || !@chmod($index, 0644)) throw new RuntimeException('تنظیم مجوز فایل نمایه کلیدها ناموفق بود.');
        } elseif (!is_file($index)) {
            throw new RuntimeException('ساخت فایل محافظ نمایه کلیدها ناموفق بود.');
        }
    }
    if (is_link($index) || !is_file($index)) throw new RuntimeException('فایل محافظ نمایه کلیدها معتبر نیست.');
    if (!@chmod($index, 0644)) throw new RuntimeException('تنظیم مجوز فایل نمایه کلیدها ناموفق بود.');
    return $dir;
}

function app_secret_key(): string
{
    $dir = app_secret_dir();
    $file = $dir . '/.system-secrets-key';
    $lockPath = $dir . '/.system-secrets-key.lock';
    if (is_link($file) || is_link($lockPath)) {
        throw new RuntimeException('فایل کلید رمزنگاری سیستمی نمی‌تواند پیوند نمادین باشد.');
    }
    $lock = @fopen($lockPath, 'c');
    if (!$lock) throw new RuntimeException('قفل کلید رمزنگاری سیستمی در دسترس نیست.');
    $lockPathStat = @lstat($lockPath);
    $lockHandleStat = @fstat($lock);
    if (is_link($lockPath) || !is_array($lockPathStat) || !is_array($lockHandleStat)
        || (($lockPathStat['mode'] & 0170000) !== 0100000)
        || (int)$lockPathStat['dev'] !== (int)$lockHandleStat['dev']
        || (int)$lockPathStat['ino'] !== (int)$lockHandleStat['ino']) {
        fclose($lock);
        throw new RuntimeException('فایل قفل کلید رمزنگاری سیستمی معتبر نیست.');
    }
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        throw new RuntimeException('قفل کلید رمزنگاری سیستمی در دسترس نیست.');
    }
    $lockPathStat = @lstat($lockPath);
    $lockHandleStat = @fstat($lock);
    if (is_link($lockPath) || !is_array($lockPathStat) || !is_array($lockHandleStat)
        || (int)$lockPathStat['dev'] !== (int)$lockHandleStat['dev']
        || (int)$lockPathStat['ino'] !== (int)$lockHandleStat['ino']) {
        flock($lock, LOCK_UN);
        fclose($lock);
        throw new RuntimeException('فایل قفل کلید رمزنگاری سیستمی هنگام قفل‌گذاری تغییر کرده است.');
    }
    if (!@chmod($lockPath, 0600)) {
        flock($lock, LOCK_UN);
        fclose($lock);
        throw new RuntimeException('تنظیم مجوز فایل قفل کلید رمزنگاری ناموفق بود.');
    }
    try {
        if (is_link($file)) throw new RuntimeException('فایل کلید رمزنگاری سیستمی معتبر نیست.');
        if (!is_file($file)) {
            $bytes = random_bytes(32);
            $handle = @fopen($file, 'x');
            if (!$handle) {
                if (!is_file($file) || is_link($file)) throw new RuntimeException('ساخت کلید رمزنگاری ناموفق بود.');
            } else {
                try {
                    if (!flock($handle, LOCK_EX)) throw new RuntimeException('قفل نوشتن کلید رمزنگاری ناموفق بود.');
                    $encoded = base64_encode($bytes);
                    if (fwrite($handle, $encoded) !== strlen($encoded) || !fflush($handle)) {
                        throw new RuntimeException('ذخیره کلید رمزنگاری ناقص ماند.');
                    }
                    @chmod($file, 0600);
                } finally {
                    flock($handle, LOCK_UN);
                    fclose($handle);
                }
            }
        }
        if (is_link($file) || !is_file($file)) throw new RuntimeException('فایل کلید رمزنگاری سیستمی معتبر نیست.');
        if (!@chmod($file, 0600)) throw new RuntimeException('تنظیم مجوز فایل کلید رمزنگاری ناموفق بود.');
        $keyHandle = @fopen($file, 'rb');
        if (!$keyHandle) throw new RuntimeException('خواندن فایل کلید رمزنگاری ناموفق بود.');
        try {
            $keyPathStat = @lstat($file);
            $keyHandleStat = @fstat($keyHandle);
            if (is_link($file) || !is_array($keyPathStat) || !is_array($keyHandleStat)
                || (($keyPathStat['mode'] & 0170000) !== 0100000)
                || (int)$keyPathStat['dev'] !== (int)$keyHandleStat['dev']
                || (int)$keyPathStat['ino'] !== (int)$keyHandleStat['ino']
                || (int)$keyHandleStat['size'] !== 44) {
                throw new RuntimeException('فایل کلید رمزنگاری معتبر نیست.');
            }
            $encodedKey = stream_get_contents($keyHandle, 45);
            if (!is_string($encodedKey) || strlen($encodedKey) !== 44) throw new RuntimeException('فایل کلید رمزنگاری معتبر نیست.');
        } finally {
            fclose($keyHandle);
        }
        $key = base64_decode($encodedKey, true);
        if (!is_string($key) || strlen($key) !== 32) {
            throw new RuntimeException('کلید رمزنگاری معتبر نیست.');
        }
        return $key;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function app_secret_read_envelope(string $path): array
{
    if (is_link($path)) throw new RuntimeException('فایل کلیدهای رمزنگاری‌شده نمی‌تواند پیوند نمادین باشد.');
    if (!file_exists($path)) return [];
    if (!is_file($path)) throw new RuntimeException('مسیر فایل کلیدهای رمزنگاری‌شده معتبر نیست.');
    $maxBytes = 1024 * 1024;
    $handle = @fopen($path, 'rb');
    if (!$handle) throw new RuntimeException('خواندن فایل کلیدهای رمزنگاری‌شده ناموفق بود.');
    try {
        $pathStat = @lstat($path);
        $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']
            || (int)$handleStat['size'] < 1 || (int)$handleStat['size'] > $maxBytes) {
            throw new RuntimeException('فایل کلیدهای رمزنگاری‌شده از نوع یا اندازه مجاز نیست.');
        }
        $raw = stream_get_contents($handle, $maxBytes + 1);
        $afterStat = @fstat($handle);
        $pathAfterStat = @lstat($path);
        if (!is_string($raw) || strlen($raw) !== (int)$handleStat['size'] || strlen($raw) > $maxBytes
            || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
            || is_link($path) || !is_array($pathAfterStat)
            || (int)$pathAfterStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathAfterStat['ino'] !== (int)$handleStat['ino']) {
            throw new RuntimeException('فایل کلیدهای رمزنگاری‌شده هنگام خواندن تغییر کرد.');
        }
    } finally {
        fclose($handle);
    }
    $record = json_decode($raw, true);
    if (!is_array($record)) throw new RuntimeException('فایل کلیدهای رمزنگاری‌شده معتبر نیست.');
    return $record;
}

function app_secrets_read(): array
{
    $legacyFile = app_secret_dir() . '/system-secrets.json';
    $file = app_global_json_path('system-secrets.json');
    if (is_file($legacyFile)) $file = app_json_path_from_legacy($legacyFile);
    $record = app_secret_read_envelope($file);
    if (!$record) return [];
    if (($record['cipher'] ?? '') !== 'aes-256-gcm') {
        throw new RuntimeException('فایل کلیدهای رمزنگاری‌شده معتبر نیست.');
    }
    $iv = base64_decode((string)($record['iv'] ?? ''), true);
    $tag = base64_decode((string)($record['tag'] ?? ''), true);
    $cipher = base64_decode((string)($record['value'] ?? ''), true);
    if (!is_string($iv) || strlen($iv) !== 12 || !is_string($tag) || !is_string($cipher)) {
        throw new RuntimeException('محتوای فایل کلیدها ناقص است.');
    }
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', app_secret_key(), OPENSSL_RAW_DATA, $iv, $tag);
    $data = is_string($plain) ? json_decode($plain, true) : null;
    if (!is_array($data)) throw new RuntimeException('خواندن کلیدهای رمزنگاری‌شده ناموفق بود.');
    return $data;
}

function app_secrets_write(array $secrets): void
{
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('افزونه OpenSSL فعال نیست.');
    $iv = random_bytes(12);
    $tag = '';
    $plain = json_encode($secrets, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', app_secret_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if (!is_string($cipher)) throw new RuntimeException('رمزنگاری کلیدها ناموفق بود.');
    $payload = json_encode(['cipher'=>'aes-256-gcm','iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'value'=>base64_encode($cipher)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($payload) > 1024 * 1024) throw new RuntimeException('حجم فایل کلیدهای رمزنگاری‌شده از سقف یک مگابایت بیشتر است.');
    $target = app_global_json_path('system-secrets.json');
    $dir = dirname($target);
    if (is_link($target) || is_link($dir)) throw new RuntimeException('مسیر ذخیره کلیدهای رمزنگاری‌شده معتبر نیست.');
    $tmp = $dir . '/.system-secrets-' . bin2hex(random_bytes(16)) . '.tmp';
    if (is_link($tmp)) throw new RuntimeException('فایل موقت کلیدهای رمزنگاری‌شده معتبر نیست.');
    $handle = @fopen($tmp, 'x+b');
    if (!$handle) throw new RuntimeException('ساخت فایل موقت کلیدهای رمزنگاری‌شده ناموفق بود.');
    try {
        if (!@chmod($tmp, 0600)) throw new RuntimeException('تنظیم مجوز فایل موقت کلیدها ناموفق بود.');
        $offset = 0;
        $payloadLength = strlen($payload);
        while ($offset < $payloadLength) {
            $written = fwrite($handle, substr($payload, $offset));
            if ($written === false || $written === 0) throw new RuntimeException('نوشتن فایل موقت کلیدها ناقص ماند.');
            $offset += $written;
        }
        if (!fflush($handle)) throw new RuntimeException('ثبت فایل موقت کلیدها ناموفق بود.');
        $tempStat = @fstat($handle);
        if (!is_array($tempStat) || (int)$tempStat['size'] !== $payloadLength) throw new RuntimeException('اندازه فایل موقت کلیدها معتبر نیست.');
    } catch (Throwable $e) {
        fclose($handle);
        if (!is_link($tmp) && is_file($tmp)) @unlink($tmp);
        throw $e;
    }
    fclose($handle);
    $tempHash = hash_file('sha256', $tmp);
    if (is_link($tmp) || !is_string($tempHash) || !hash_equals(hash('sha256', $payload), $tempHash)) {
        if (!is_link($tmp) && is_file($tmp)) @unlink($tmp);
        throw new RuntimeException('تأیید فایل موقت کلیدها ناموفق بود.');
    }
    if (!@rename($tmp, $target)) {
        if (!is_link($tmp) && is_file($tmp)) @unlink($tmp);
        throw new RuntimeException('ذخیره فایل خصوصی کلیدها ناموفق بود.');
    }
    if (is_link($target) || !is_file($target) || !@chmod($target, 0600)) {
        throw new RuntimeException('فایل کلیدهای رمزنگاری‌شده پس از ذخیره معتبر نیست.');
    }
}

function app_secret_get(string $name, string $default = ''): string
{
    $secrets = app_secrets_read();
    $value = $secrets[$name] ?? $default;
    return is_scalar($value) ? (string)$value : $default;
}

function app_secret_set(string $name, string $value): void
{
    if (!in_array($name, ['openai_api_key', 'openai_model', 'openai_model_priority_1', 'openai_model_priority_2', 'openai_model_priority_3', 'telegram_gateway_key', 'bale_bot_token', 'rubika_bot_token', 'gsc_client_id', 'gsc_client_secret', 'gsc_redirect_uri'], true)) {
        throw new InvalidArgumentException('نام کلید سیستمی مجاز نیست.');
    }
    $secrets = app_secrets_read();
    $secrets[$name] = $value;
    app_secrets_write($secrets);
}

/** Move legacy API keys out of app_settings; delete DB rows only after encrypted write succeeds. */
function app_secrets_migrate_legacy(PDO $pdo): void
{
    $exists = $pdo->query("SHOW TABLES LIKE 'app_settings'")->fetchColumn();
    if (!$exists) return;
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('openai_api_key','gemini_api_key')");
    $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $secrets = app_secrets_read();
    $changed = false;
    if ((!isset($secrets['openai_api_key']) || trim((string)$secrets['openai_api_key']) === '') && isset($rows['openai_api_key']) && trim((string)$rows['openai_api_key']) !== '') {
        $secrets['openai_api_key'] = (string)$rows['openai_api_key'];
        $changed = true;
    }
    if (array_key_exists('gemini_api_key', $secrets)) {
        unset($secrets['gemini_api_key']);
        $changed = true;
    }
    if ($changed || $rows) app_secrets_write($secrets);
    $delete = $pdo->prepare("DELETE FROM app_settings WHERE setting_key IN ('openai_api_key','gemini_api_key')");
    $delete->execute();
}
