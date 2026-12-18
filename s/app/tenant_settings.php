<?php
declare(strict_types=1);

/** Read a small regular file through one inode-verified handle. */
function tenant_settings_read_small_file(string $path, int $maxBytes): ?string
{
    if ($maxBytes < 1 || is_link($path)) return null;
    $handle = @fopen($path, 'rb');
    if (!$handle) return null;
    try {
        $pathStat = @lstat($path);
        $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']
            || (int)$handleStat['size'] < 0 || (int)$handleStat['size'] > $maxBytes) {
            return null;
        }
        $contents = stream_get_contents($handle, $maxBytes + 1);
        $afterStat = @fstat($handle);
        $pathAfterStat = @lstat($path);
        if (!is_string($contents) || strlen($contents) > $maxBytes
            || strlen($contents) !== (int)$handleStat['size']
            || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
            || is_link($path) || !is_array($pathAfterStat)
            || (int)$pathAfterStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathAfterStat['ino'] !== (int)$handleStat['ino']) {
            return null;
        }
        return $contents;
    } finally {
        fclose($handle);
    }
}

/**
 * Encrypted per-user connection settings stored outside the database.
 * Database remains responsible for users, authentication and application data.
 */
function tenant_settings_dir(int $userId): string
{
    if ($userId < 1) throw new InvalidArgumentException('شناسه کاربر معتبر نیست.');
    return dirname(__DIR__) . '/storage/private/user_' . $userId;
}

function tenant_settings_key(int $userId): string
{
    $dir = tenant_settings_dir($userId);
    $storageRoot = dirname(__DIR__) . '/storage';
    $privateRoot = $storageRoot . '/private';
    if (is_link($storageRoot) || is_link($privateRoot) || is_link($dir)) {
        throw new RuntimeException('مسیر امن تنظیمات شامل پیوند نمادین است.');
    }
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('ساخت پوشه امن تنظیمات ناموفق بود.');
    }
    foreach ([$storageRoot, $privateRoot, $dir] as $privateDirectory) {
        if (is_link($privateDirectory) || !is_dir($privateDirectory) || !@chmod($privateDirectory, 0700)) {
            throw new RuntimeException('اعمال مجوزهای پوشه خصوصی تنظیمات ناموفق بود.');
        }
    }
    $deny = $dir . '/.htaccess';
    if (is_link($deny)) throw new RuntimeException('فایل محافظ تنظیمات معتبر نیست.');
    if (!is_file($deny)) {
        $rules = "Options -Indexes\nRequire all denied\nDeny from all\n";
        $handle = @fopen($deny, 'x');
        if ($handle) {
            try {
                $offset = 0;
                while ($offset < strlen($rules)) {
                    $written = fwrite($handle, substr($rules, $offset));
                    if ($written === false || $written === 0) throw new RuntimeException('نوشتن فایل محافظ تنظیمات ناقص ماند.');
                    $offset += $written;
                }
                if (!fflush($handle)) throw new RuntimeException('ثبت فایل محافظ تنظیمات ناموفق بود.');
                if (!@chmod($deny, 0600)) throw new RuntimeException('تنظیم مجوز فایل محافظ تنظیمات ناموفق بود.');
            } catch (Throwable $e) {
                fclose($handle);
                @unlink($deny);
                throw $e;
            }
            fclose($handle);
        } elseif (!is_file($deny)) {
            throw new RuntimeException('محافظت از پوشه تنظیمات ناموفق بود.');
        }
    }
    if (is_link($deny) || !is_file($deny)) throw new RuntimeException('فایل محافظ تنظیمات معتبر نیست.');
    $denyRules = tenant_settings_read_small_file($deny, 4096);
    if (!is_string($denyRules) || !str_contains($denyRules, 'Require all denied') || !str_contains($denyRules, 'Deny from all')) {
        throw new RuntimeException('قوانین محافظت از پوشه تنظیمات معتبر نیستند.');
    }
    if (!@chmod($deny, 0600)) throw new RuntimeException('تنظیم مجوز فایل محافظ تنظیمات ناموفق بود.');
    $keyFile = $dir . '/.encryption-key';
    if (is_link($keyFile)) throw new RuntimeException('فایل کلید رمزنگاری نمی‌تواند پیوند نمادین باشد.');
    if (!is_file($keyFile)) {
        $candidate = base64_encode(random_bytes(32));
        $handle = @fopen($keyFile, 'x');
        if ($handle) {
            try {
                if (!flock($handle, LOCK_EX)) throw new RuntimeException('قفل ساخت کلید رمزنگاری ناموفق بود.');
                $keyPathStat = @lstat($keyFile);
                $keyHandleStat = @fstat($handle);
                if (is_link($keyFile) || !is_array($keyPathStat) || !is_array($keyHandleStat)
                    || (($keyPathStat['mode'] & 0170000) !== 0100000)
                    || (int)$keyPathStat['dev'] !== (int)$keyHandleStat['dev']
                    || (int)$keyPathStat['ino'] !== (int)$keyHandleStat['ino']) {
                    throw new RuntimeException('فایل کلید رمزنگاری هنگام ساخت تغییر کرده است.');
                }
                $offset = 0;
                while ($offset < strlen($candidate)) {
                    $written = fwrite($handle, substr($candidate, $offset));
                    if ($written === false || $written === 0) throw new RuntimeException('ذخیره کلید رمزنگاری ناقص ماند.');
                    $offset += $written;
                }
                if (!fflush($handle)) throw new RuntimeException('ثبت کلید رمزنگاری ناموفق بود.');
                flock($handle, LOCK_UN);
            } catch (Throwable $e) {
                flock($handle, LOCK_UN);
                fclose($handle);
                @unlink($keyFile);
                throw $e;
            }
            fclose($handle);
        } elseif (!is_file($keyFile)) {
            throw new RuntimeException('ساخت کلید رمزنگاری تنظیمات ناموفق بود.');
        }
    }
    if (is_link($keyFile) || !is_file($keyFile) || !@chmod($keyFile, 0600)) throw new RuntimeException('فایل کلید رمزنگاری معتبر نیست.');
    $keyHandle = @fopen($keyFile, 'rb');
    if (!$keyHandle) throw new RuntimeException('خواندن فایل کلید رمزنگاری ناموفق بود.');
    try {
        $keyPathStat = @lstat($keyFile);
        $keyHandleStat = @fstat($keyHandle);
        if (is_link($keyFile) || !is_array($keyPathStat) || !is_array($keyHandleStat)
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
    if (!is_string($key) || strlen($key) !== 32) throw new RuntimeException('کلید رمزنگاری تنظیمات معتبر نیست.');
    return $key;
}

function tenant_settings_read_envelope(string $path): array
{
    if (is_link($path)) throw new RuntimeException('فایل تنظیمات اتصال نمی‌تواند پیوند نمادین باشد.');
    if (!file_exists($path)) return [];
    if (!is_file($path)) throw new RuntimeException('مسیر فایل تنظیمات اتصال معتبر نیست.');
    $maxBytes = 1024 * 1024;
    $handle = @fopen($path, 'rb');
    if (!$handle) throw new RuntimeException('خواندن فایل تنظیمات اتصال ناموفق بود.');
    try {
        $pathStat = @lstat($path);
        $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']
            || (int)$handleStat['size'] < 1 || (int)$handleStat['size'] > $maxBytes) {
            throw new RuntimeException('فایل تنظیمات اتصال از نوع یا اندازه مجاز نیست.');
        }
        $raw = stream_get_contents($handle, $maxBytes + 1);
        $afterStat = @fstat($handle);
        $pathAfterStat = @lstat($path);
        if (!is_string($raw) || strlen($raw) !== (int)$handleStat['size'] || strlen($raw) > $maxBytes
            || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
            || is_link($path) || !is_array($pathAfterStat)
            || (int)$pathAfterStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathAfterStat['ino'] !== (int)$handleStat['ino']) {
            throw new RuntimeException('فایل تنظیمات اتصال هنگام خواندن تغییر کرد.');
        }
    } finally {
        fclose($handle);
    }
    $record = json_decode($raw, true);
    if (!is_array($record)) throw new RuntimeException('فایل تنظیمات اتصال معتبر نیست.');
    return $record;
}

function tenant_settings_read(int $userId): array
{
    $legacyFile = tenant_settings_dir($userId) . '/connection-settings.json';
    $file = app_user_json_path($userId, 'settings/connection-settings.json');
    if (is_file($legacyFile)) $file = app_json_path_from_legacy($legacyFile, $userId);
    $record = tenant_settings_read_envelope($file);
    if (!$record) return [];
    if (($record['cipher'] ?? '') !== 'aes-256-gcm') {
        throw new RuntimeException('ساختار فایل تنظیمات اتصال معتبر نیست.');
    }
    $iv = base64_decode((string)($record['iv'] ?? ''), true);
    $tag = base64_decode((string)($record['tag'] ?? ''), true);
    $cipher = base64_decode((string)($record['value'] ?? ''), true);
    if (!is_string($iv) || strlen($iv) !== 12 || !is_string($tag) || !is_string($cipher)) {
        throw new RuntimeException('داده رمزنگاری تنظیمات اتصال ناقص است.');
    }
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', tenant_settings_key($userId), OPENSSL_RAW_DATA, $iv, $tag);
    $settings = is_string($plain) ? json_decode($plain, true) : null;
    if (!is_array($settings)) throw new RuntimeException('رمزگشایی تنظیمات اتصال ناموفق بود.');
    return $settings;
}

function tenant_settings_write(int $userId, array $settings): void
{
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('افزونه OpenSSL در PHP فعال نیست.');
    $iv = random_bytes(12);
    $tag = '';
    $plain = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', tenant_settings_key($userId), OPENSSL_RAW_DATA, $iv, $tag);
    if (!is_string($cipher)) throw new RuntimeException('رمزنگاری تنظیمات اتصال ناموفق بود.');
    $payload = json_encode(['cipher' => 'aes-256-gcm', 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'value' => base64_encode($cipher)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($payload) > 1024 * 1024) throw new RuntimeException('حجم تنظیمات اتصال از سقف یک مگابایت بیشتر است.');
    $target = app_user_json_path($userId, 'settings/connection-settings.json');
    $dir = dirname($target);
    if (is_link($dir) || is_link($target)) throw new RuntimeException('مسیر ذخیره تنظیمات اتصال معتبر نیست.');
    $tmp = $dir . '/.connection-settings-' . bin2hex(random_bytes(16)) . '.tmp';
    $handle = @fopen($tmp, 'xb');
    if (!$handle) throw new RuntimeException('ساخت فایل موقت تنظیمات اتصال ناموفق بود.');
    try {
        if (!flock($handle, LOCK_EX)) throw new RuntimeException('قفل نوشتن تنظیمات اتصال ناموفق بود.');
        if (!@chmod($tmp, 0600)) throw new RuntimeException('تنظیم مجوز فایل موقت تنظیمات اتصال ناموفق بود.');
        $length = strlen($payload);
        $written = 0;
        while ($written < $length) {
            $chunk = fwrite($handle, substr($payload, $written));
            if ($chunk === false || $chunk === 0) throw new RuntimeException('ذخیره تنظیمات اتصال ناقص ماند.');
            $written += $chunk;
        }
        if (!fflush($handle)) throw new RuntimeException('ثبت نهایی تنظیمات اتصال ناموفق بود.');
        $tempStat = @fstat($handle);
        if (!is_array($tempStat) || (int)$tempStat['size'] !== $length) throw new RuntimeException('اندازه فایل موقت تنظیمات اتصال معتبر نیست.');
        flock($handle, LOCK_UN);
        fclose($handle);
        $tempHash = hash_file('sha256', $tmp);
        if (is_link($tmp) || !is_string($tempHash) || !hash_equals(hash('sha256', $payload), $tempHash)) {
            throw new RuntimeException('تأیید فایل موقت تنظیمات اتصال ناموفق بود.');
        }
        if (!@rename($tmp, $target)) throw new RuntimeException('جایگزینی امن تنظیمات اتصال ناموفق بود؛ نسخه قبلی حفظ شد.');
        if (is_link($target) || !is_file($target) || !@chmod($target, 0600)) throw new RuntimeException('فایل تنظیمات اتصال پس از ذخیره معتبر نیست.');
    } catch (Throwable $e) {
        if (is_resource($handle)) { flock($handle, LOCK_UN); fclose($handle); }
        if (!is_link($tmp) && is_file($tmp)) @unlink($tmp);
        throw $e;
    }
}

/**
 * One-time, lossless migration of this user's legacy settings from user_app_settings.
 * Rows are deleted only after the encrypted file has been written successfully.
 */
function tenant_settings_migrate_legacy(PDO $pdo, int $userId): void
{
    static $migrated = [];
    if (isset($migrated[$userId])) return;
    $migrated[$userId] = true;
    $allowed = ['wp_site_url', 'seo_site_url', 'wp_username', 'wp_application_password', 'instagram_account_id', 'instagram_username'];
    try {
        $table = $pdo->query("SHOW TABLES LIKE 'user_app_settings'")->fetchColumn();
        if (!$table) return;
        $stmt = $pdo->prepare('SELECT setting_key, setting_value FROM user_app_settings WHERE user_id = :uid AND setting_key IN (\'wp_site_url\',\'seo_site_url\',\'wp_username\',\'wp_application_password\',\'instagram_account_id\',\'instagram_username\')');
        $stmt->execute(['uid' => $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return;
        $settings = tenant_settings_read($userId);
        foreach ($rows as $row) {
            $key = (string)$row['setting_key'];
            if (in_array($key, $allowed, true) && !array_key_exists($key, $settings)) $settings[$key] = (string)$row['setting_value'];
        }
        tenant_settings_write($userId, $settings);
        $delete = $pdo->prepare('DELETE FROM user_app_settings WHERE user_id = :uid AND setting_key = :key');
        foreach ($allowed as $key) $delete->execute(['uid' => $userId, 'key' => $key]);
    } catch (Throwable $e) {
        unset($migrated[$userId]);
        error_log('[Connection settings migration] ' . $e->getMessage());
        throw $e;
    }
}

function tenant_connection_setting_key(string $key): bool
{
    return in_array($key, [
        'wp_site_url', 'seo_site_url', 'wp_username', 'wp_application_password',
        'instagram_account_id', 'instagram_username', 'chirpie_api_key',
        'gsc_property', 'gsc_property_type', 'gsc_google_email', 'gsc_access_token', 'gsc_refresh_token', 'gsc_token_expires_at', 'gsc_connected', 'gsc_connected_at'
    ], true);
}

function tenant_settings_ensure_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_app_settings (
        user_id BIGINT UNSIGNED NOT NULL,
        setting_key VARCHAR(100) NOT NULL,
        setting_value LONGTEXT NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, setting_key),
        CONSTRAINT fk_user_app_settings_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function tenant_setting_get(PDO $pdo, int $userId, string $key, string $default = ''): string
{
    if (tenant_connection_setting_key($key)) {
        tenant_settings_migrate_legacy($pdo, $userId);
        $settings = tenant_settings_read($userId);
        $value = $settings[$key] ?? $default;
        return is_scalar($value) ? (string)$value : $default;
    }
    tenant_settings_ensure_schema($pdo);
    $stmt = $pdo->prepare('SELECT setting_value FROM user_app_settings WHERE user_id = :uid AND setting_key = :key LIMIT 1');
    $stmt->execute(['uid' => $userId, 'key' => $key]);
    $value = $stmt->fetchColumn();
    return $value === false ? $default : (string)$value;
}

function tenant_setting_set(PDO $pdo, int $userId, string $key, string $value): void
{
    if (tenant_connection_setting_key($key)) {
        tenant_settings_migrate_legacy($pdo, $userId);
        $settings = tenant_settings_read($userId);
        $settings[$key] = $value;
        tenant_settings_write($userId, $settings);
        return;
    }
    tenant_settings_ensure_schema($pdo);
    $stmt = $pdo->prepare('INSERT INTO user_app_settings (user_id, setting_key, setting_value) VALUES (:uid, :key, :value)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    $stmt->execute(['uid' => $userId, 'key' => $key, 'value' => $value]);
}

/** Read the legacy encrypted messenger file once and merge it into the common store. */
function tenant_messenger_settings_migrate(PDO $pdo, int $userId): void
{
    $dir = tenant_settings_dir($userId);
    $legacyFile = $dir . '/messenger-settings.json';
    $centralFile = app_user_json_path($userId, 'settings/messenger-settings.json');
    if (is_file($legacyFile)) $centralFile = app_json_path_from_legacy($legacyFile, $userId);
    if (!is_file($centralFile)) return;
    $marker = $dir . '/.messenger-migrated';
    if (is_file($marker)) return;
    $storedRaw = tenant_settings_read_small_file($centralFile, 1024 * 1024);
    if (!is_string($storedRaw)) throw new RuntimeException('فایل قدیمی تنظیمات پیام‌رسان معتبر یا در محدوده مجاز نیست.');
    $stored = json_decode($storedRaw, true);
    $connections = is_array($stored) ? ($stored['connections'] ?? []) : [];
    $key = tenant_settings_key($userId);
    $settings = tenant_settings_read($userId);
    foreach (is_array($connections) ? $connections : [] as $platform => $record) {
        if (!in_array((string)$platform, ['telegram', 'bale', 'rubika', 'eitaa'], true) || !is_array($record)) continue;
        $iv = base64_decode((string)($record['iv'] ?? ''), true);
        $tag = base64_decode((string)($record['tag'] ?? ''), true);
        $cipher = base64_decode((string)($record['value'] ?? ''), true);
        if (!is_string($iv) || !is_string($tag) || !is_string($cipher)) throw new RuntimeException('اطلاعات رمزنگاری پیام‌رسان قدیمی معتبر نیست.');
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        $values = is_string($plain) ? json_decode($plain, true) : null;
        if (!is_array($values)) throw new RuntimeException('انتقال اطلاعات پیام‌رسان قدیمی ناموفق بود.');
        $settings['messenger_' . $platform] = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    tenant_settings_write($userId, $settings);
    $markerHandle = @fopen($marker, 'xb');
    if (!$markerHandle) throw new RuntimeException('ساخت نشانگر پایان انتقال پیام‌رسان‌ها ناموفق بود.');
    try {
        if (!@chmod($marker, 0600)) throw new RuntimeException('تنظیم مجوز نشانگر انتقال پیام‌رسان‌ها ناموفق بود.');
        $markerValue = date(DATE_ATOM);
        if (fwrite($markerHandle, $markerValue) !== strlen($markerValue) || !fflush($markerHandle)) {
            throw new RuntimeException('ثبت پایان انتقال پیام‌رسان‌ها ناموفق بود.');
        }
    } catch (Throwable $e) {
        fclose($markerHandle);
        @unlink($marker);
        throw $e;
    }
    fclose($markerHandle);
    @unlink($centralFile);
}

function tenant_messenger_get_all(PDO $pdo, int $userId): array
{
    tenant_settings_migrate_legacy($pdo, $userId);
    tenant_messenger_settings_migrate($pdo, $userId);
    $settings = tenant_settings_read($userId);
    $result = [];
    foreach (['telegram', 'bale', 'rubika', 'eitaa'] as $platform) {
        $raw = $settings['messenger_' . $platform] ?? '';
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded)) $result[$platform] = $decoded;
    }
    return $result;
}

function tenant_messenger_set(PDO $pdo, int $userId, string $platform, array $values): void
{
    if (!in_array($platform, ['telegram', 'bale', 'rubika', 'eitaa'], true)) throw new InvalidArgumentException('پیام‌رسان نامعتبر است.');
    tenant_settings_migrate_legacy($pdo, $userId);
    tenant_messenger_settings_migrate($pdo, $userId);
    $settings = tenant_settings_read($userId);
    $settings['messenger_' . $platform] = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    tenant_settings_write($userId, $settings);
}


/**
 * Stable per-user WordPress site identity. The first observed URL establishes
 * the legacy-compatible key; later URL edits keep that key unchanged.
 */
function tenant_settings_read_bounded_file(string $path, int $maxBytes): ?string
{
    if ($maxBytes < 1 || is_link($path)) return null;
    $handle = @fopen($path, 'rb');
    if (!$handle) return null;
    try {
        $pathStat = @lstat($path);
        $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']
            || (int)$handleStat['size'] < 1 || (int)$handleStat['size'] > $maxBytes) return null;
        $contents = stream_get_contents($handle, $maxBytes + 1);
        $afterStat = @fstat($handle);
        $pathAfter = @lstat($path);
        if (!is_string($contents) || strlen($contents) !== (int)$handleStat['size']
            || strlen($contents) > $maxBytes || !is_array($afterStat)
            || (int)$afterStat['size'] !== (int)$handleStat['size'] || is_link($path)
            || !is_array($pathAfter) || (int)$pathAfter['dev'] !== (int)$handleStat['dev']
            || (int)$pathAfter['ino'] !== (int)$handleStat['ino']) return null;
        return $contents;
    } finally {
        fclose($handle);
    }
}

function tenant_settings_copy_legacy_image(string $source, string $destination, int $maxBytes = 25 * 1024 * 1024): bool
{
    if (is_link($source) || is_link(dirname($destination)) || file_exists($destination)) return false;
    $maxBytes = min(max(1, $maxBytes), 25 * 1024 * 1024);
    $bytes = tenant_settings_read_bounded_file($source, $maxBytes);
    if (!is_string($bytes)) return false;
    $info = @getimagesizefromstring($bytes);
    if (!is_array($info) || !in_array($info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) return false;
    $width = (int)($info[0] ?? 0);
    $height = (int)($info[1] ?? 0);
    if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000 || $width * $height > 25000000) return false;
    $handle = @fopen($destination, 'xb');
    if (!$handle) return false;
    $success = false;
    try {
        if (!@chmod($destination, 0644)) return false;
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $written = fwrite($handle, substr($bytes, $offset));
            if ($written === false || $written === 0) return false;
            $offset += $written;
        }
        if (!fflush($handle)) return false;
        $stat = @fstat($handle);
        $success = is_array($stat) && (int)$stat['size'] === $length;
        return $success;
    } finally {
        fclose($handle);
        if (!$success && !is_link($destination) && is_file($destination)) @unlink($destination);
    }
}

function tenant_site_key_migrate_legacy_paths(int $userId, string $siteUrl, string $siteKey): void
{
    $legacyKey = hash('sha256', strtolower(rtrim(trim($siteUrl), '/')));
    $root = dirname(__DIR__);
    $userRoot = $root . '/user_uploads/user_' . $userId;
    $siteRoot = $userRoot . '/sites/' . $siteKey;

    // Older working versions stored product/company images directly under user_uploads/user_ID.
    // Content generation reads the site-scoped folders, so safely copy the legacy collections
    // into the active site's folders before any consumer tries to select or display references.
    foreach ([
        'knowledge_images' => 'knowledge_images',
        'company_images' => 'company_images',
    ] as $legacyFolder => $siteFolder) {
        $legacyDirectory = $userRoot . '/' . $legacyFolder;
        if (!is_dir($legacyDirectory) || is_link($legacyDirectory) || is_link($userRoot) || is_link($siteRoot)) continue;

        $ownerFile = $userRoot . '/.' . $legacyFolder . '-site-owner';
        if (!is_file($ownerFile)) {
            $ownerHandle = @fopen($ownerFile, 'x');
            if ($ownerHandle) {
                fwrite($ownerHandle, $siteKey);
                fflush($ownerHandle);
                fclose($ownerHandle);
            }
        }
        $ownerBytes = is_file($ownerFile) ? tenant_settings_read_bounded_file($ownerFile, 80) : null;
        $ownerKey = is_string($ownerBytes) ? trim($ownerBytes) : '';
        if ($ownerKey === '' || !hash_equals($ownerKey, $siteKey)) continue;

        $destination = $siteRoot . '/' . $siteFolder;
        if (!is_dir($destination) && !@mkdir($destination, 0775, true) && !is_dir($destination)) {
            error_log('[Tenant image migration] Could not create ' . $destination);
            continue;
        }

        $lockPath = $userRoot . '/.' . $legacyFolder . '-site-migration.lock';
        $lock = @fopen($lockPath, 'c');
        if (!$lock || !@flock($lock, LOCK_EX)) {
            if (is_resource($lock)) fclose($lock);
            error_log('[Tenant image migration] Could not lock ' . $legacyDirectory);
            continue;
        }

        try {
            $sourceManifestPath = $legacyDirectory . '/manifest.json';
            $targetManifestPath = $destination . '/manifest.json';
            $sourceItems = [];
            $targetItems = [];
            if (file_exists($sourceManifestPath) || is_link($sourceManifestPath)) {
                $manifestBytes = tenant_settings_read_bounded_file($sourceManifestPath, 2 * 1024 * 1024);
                $decoded = is_string($manifestBytes) ? json_decode($manifestBytes, true) : null;
                if (!is_array($decoded)) throw new RuntimeException('Legacy source image manifest is invalid or exceeds its size limit.');
                $sourceItems = $decoded;
            }
            if (file_exists($targetManifestPath) || is_link($targetManifestPath)) {
                $manifestBytes = tenant_settings_read_bounded_file($targetManifestPath, 2 * 1024 * 1024);
                $decoded = is_string($manifestBytes) ? json_decode($manifestBytes, true) : null;
                if (!is_array($decoded)) throw new RuntimeException('Target image manifest is invalid or exceeds its size limit.');
                $targetItems = $decoded;
            }
            if (count($sourceItems) > 500 || count($targetItems) > 500) {
                throw new RuntimeException('Image manifest contains more than 500 entries; legacy migration was stopped.');
            }
            $totalCopiedBytes = 0;
            $maxMigrationBytes = 100 * 1024 * 1024;

            $knownNames = [];
            foreach ($targetItems as $targetItem) {
                if (is_array($targetItem)) {
                    $name = basename((string)($targetItem['stored_name'] ?? ''));
                    if ($name !== '') $knownNames[$name] = true;
                }
            }
            $mergedItems = $targetItems;
            foreach ($sourceItems as $sourceItem) {
                if (!is_array($sourceItem)) continue;
                $storedName = (string)($sourceItem['stored_name'] ?? '');
                if ($storedName === '' || basename($storedName) !== $storedName || !preg_match('/^[A-Za-z0-9._-]{1,180}$/', $storedName) || $storedName === '.' || $storedName === '..') continue;
                $sourceFile = $legacyDirectory . '/' . $storedName;
                $targetFile = $destination . '/' . $storedName;
                if (is_link($sourceFile) || !is_file($sourceFile)) continue;
                if (is_link($targetFile)) continue;
                if (!file_exists($targetFile)) {
                    $remainingBytes = $maxMigrationBytes - $totalCopiedBytes;
                    if ($remainingBytes < 1 || !tenant_settings_copy_legacy_image($sourceFile, $targetFile, min(25 * 1024 * 1024, $remainingBytes))) {
                        error_log('[Tenant image migration] Copy rejected by per-file or aggregate size limits: ' . $sourceFile);
                        continue;
                    }
                    $copiedSize = @filesize($targetFile);
                    if (!is_int($copiedSize) || $copiedSize < 1 || $copiedSize > $remainingBytes) {
                        if (!is_link($targetFile) && is_file($targetFile)) @unlink($targetFile);
                        error_log('[Tenant image migration] Copied image exceeded aggregate size limits: ' . $targetFile);
                        continue;
                    }
                    $totalCopiedBytes += $copiedSize;
                }
                if (!isset($knownNames[$storedName])) {
                    $mergedItems[] = $sourceItem;
                    $knownNames[$storedName] = true;
                }
            }

            if ($mergedItems !== $targetItems) {
                $json = json_encode(array_values($mergedItems), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
                if (is_string($json)) {
                    $temporary = $targetManifestPath . '.migration-' . bin2hex(random_bytes(4)) . '.tmp';
                    if (@file_put_contents($temporary, $json, LOCK_EX) !== false) {
                        if (!@rename($temporary, $targetManifestPath)) @unlink($temporary);
                    }
                }
            }
            // Keep both legacy manifests, but move their JSON records out of upload folders.
            if (is_file($targetManifestPath)) app_json_path_from_legacy($targetManifestPath, $userId);
            if (is_file($sourceManifestPath)) app_json_path_from_legacy($sourceManifestPath, $userId);
        } catch (Throwable $migrationError) {
            error_log('[Tenant image migration] ' . $migrationError->getMessage());
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    $parents = [
        $root . '/user_uploads/user_' . $userId . '/knowledge_documents',
        $root . '/storage/knowledge-images/user_' . $userId,
        $root . '/storage/knowledge/user_' . $userId,
    ];
    foreach ($parents as $parent) {
        if (!is_dir($parent)) continue;
        $directories = glob($parent . '/*', GLOB_ONLYDIR) ?: [];
        $keys = [];
        foreach ($directories as $directory) {
            $candidate = basename($directory);
            if (preg_match('/^[a-f0-9]{64}$/', $candidate)) $keys[] = $candidate;
        }
        $keys = array_values(array_unique($keys));
        $moveKeys = [];
        if (in_array($legacyKey, $keys, true)) $moveKeys[] = $legacyKey;
        elseif (count($keys) === 1) $moveKeys[] = $keys[0];
        foreach ($moveKeys as $oldKey) {
            if (hash_equals($oldKey, $siteKey)) continue;
            $destination = $parent . '/' . $siteKey;
            if (!file_exists($destination)) @rename($parent . '/' . $oldKey, $destination);
        }
    }
    // Centralize any remaining legacy site manifests after the folder identity is resolved.
    foreach ($parents as $parent) {
        $legacySiteManifest = $parent . '/' . $siteKey . '/manifest.json';
        if (is_file($legacySiteManifest)) {
            try { app_json_path_from_legacy($legacySiteManifest, $userId); }
            catch (Throwable $manifestMigrationError) {
                error_log('[Tenant JSON manifest migration] ' . $manifestMigrationError->getMessage());
            }
        }
    }

    // Final allowlisted sweep: move this user's JSON settings and manifest files only.
    // Uploaded JSON documents are deliberately excluded; only metadata named manifest.json is moved.
    $legacyRoots = [
        ['path' => $root . '/storage/private/user_' . $userId, 'all_json' => true],
        ['path' => $userRoot, 'all_json' => false],
        ['path' => $root . '/storage/knowledge/user_' . $userId, 'all_json' => true],
        ['path' => $root . '/storage/knowledge-images/user_' . $userId, 'all_json' => true],
    ];
    foreach ($legacyRoots as $legacyRoot) {
        $scanRoot = $legacyRoot['path'];
        if (!is_dir($scanRoot) || is_link($scanRoot)) continue;
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($scanRoot, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($iterator as $entry) {
                if (!$entry->isFile() || $entry->isLink()) continue;
                $legacyJson = $entry->getPathname();
                if (strtolower($entry->getExtension()) !== 'json') continue;
                if (!$legacyRoot['all_json'] && strtolower($entry->getFilename()) !== 'manifest.json') continue;
                try { app_json_path_from_legacy($legacyJson, $userId); }
                catch (Throwable $jsonMigrationError) {
                    error_log('[Tenant JSON migration] ' . $jsonMigrationError->getMessage());
                }
            }
        } catch (Throwable $scanError) {
            error_log('[Tenant JSON scan] ' . $scanError->getMessage());
        }
    }
}

function tenant_site_key(PDO $pdo, int $userId, string $siteUrl): string
{
    if ($userId < 1) throw new InvalidArgumentException('شناسه کاربر معتبر نیست.');
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_site_identity (
        user_id BIGINT UNSIGNED NOT NULL,
        site_key CHAR(64) NOT NULL,
        current_url VARCHAR(500) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id),
        KEY idx_user_site_identity_key (site_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $normalizedUrl = mb_substr(rtrim(trim($siteUrl), '/'), 0, 500, 'UTF-8');
    $stmt = $pdo->prepare('SELECT site_key FROM user_site_identity WHERE user_id = :uid LIMIT 1');
    $stmt->execute(['uid' => $userId]);
    $existing = $stmt->fetchColumn();
    if (is_string($existing) && preg_match('/^[a-f0-9]{64}$/', $existing)) {
        $update = $pdo->prepare('UPDATE user_site_identity SET current_url = :url, updated_at = NOW() WHERE user_id = :uid');
        $update->execute(['url' => $normalizedUrl, 'uid' => $userId]);
        tenant_site_key_migrate_legacy_paths($userId, $normalizedUrl, $existing);
        return $existing;
    }

    // Adopt the only existing site key for this user when the URL changed before
    // this identity migration was first installed. Never choose arbitrarily among multiple sites.
    $legacyKey = hash('sha256', $normalizedUrl !== '' ? $normalizedUrl : 'user-profile:' . $userId);
    $adoptedKeys = [];
    try {
        $settingsTable = $pdo->query("SHOW TABLES LIKE 'wp_publishing_settings'")->fetchColumn();
        if ($settingsTable) {
            $userColumn = $pdo->query("SHOW COLUMNS FROM wp_publishing_settings LIKE 'user_id'")->fetch(PDO::FETCH_ASSOC);
            if ($userColumn) {
                $legacyStmt = $pdo->prepare('SELECT DISTINCT site_key FROM wp_publishing_settings WHERE user_id = :uid');
                $legacyStmt->execute(['uid' => $userId]);
                foreach ($legacyStmt->fetchAll(PDO::FETCH_COLUMN) as $candidate) {
                    $candidate = (string)$candidate;
                    if (preg_match('/^[a-f0-9]{64}$/', $candidate)) $adoptedKeys[] = $candidate;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[Tenant site identity adoption] ' . $e->getMessage());
    }
    $adoptedKeys = array_values(array_unique($adoptedKeys));
    if (in_array($legacyKey, $adoptedKeys, true)) {
        $legacyKey = $legacyKey;
    } elseif (count($adoptedKeys) === 1) {
        $legacyKey = $adoptedKeys[0];
    } else {
        $documentRoot = dirname(__DIR__) . '/user_uploads/user_' . $userId . '/knowledge_documents';
        $legacyDirectories = glob($documentRoot . '/*', GLOB_ONLYDIR) ?: [];
        $directoryKeys = [];
        foreach ($legacyDirectories as $directory) {
            $candidate = basename($directory);
            if (preg_match('/^[a-f0-9]{64}$/', $candidate)) $directoryKeys[] = $candidate;
        }
        $directoryKeys = array_values(array_unique($directoryKeys));
        if (!$adoptedKeys && count($directoryKeys) === 1) $legacyKey = $directoryKeys[0];
    }
    $insert = $pdo->prepare('INSERT INTO user_site_identity (user_id, site_key, current_url) VALUES (:uid, :site, :url) ON DUPLICATE KEY UPDATE current_url = VALUES(current_url)');
    $insert->execute(['uid' => $userId, 'site' => $legacyKey, 'url' => $normalizedUrl]);
    $read = $pdo->prepare('SELECT site_key FROM user_site_identity WHERE user_id = :uid LIMIT 1');
    $read->execute(['uid' => $userId]);
    $key = $read->fetchColumn();
    if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/', $key)) throw new RuntimeException('شناسه پایدار سایت ساخته نشد.');
    tenant_site_key_migrate_legacy_paths($userId, $normalizedUrl, $key);
    return $key;
}
