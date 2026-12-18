<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
ob_start();

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

function operation_toggle_json(int $status, array $payload): void
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function operation_toggle_public_ip_is_safe(string $ip): bool
{
    $packed = @inet_pton($ip);
    if ($packed === false || (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff")) return false;
    $flags = (strlen($packed) === 16 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4) | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
}

function operation_toggle_wordpress_target(string $url): array
{
    $parts = parse_url(trim($url));
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])
        || (isset($parts['port']) && (int)$parts['port'] !== 443)
        || preg_match('/[\x00-\x20\x7f]/', $url)) {
        throw new RuntimeException('آدرس وردپرس باید HTTPS معتبر روی پورت ۴۴۳ باشد.');
    }
    $rawHost = strtolower(trim((string)$parts['host'], '[]'));
    if ($rawHost === '' || $rawHost !== rtrim($rawHost, '.')
        || $rawHost === 'localhost' || str_ends_with($rawHost, '.localhost') || str_ends_with($rawHost, '.local')) {
        throw new RuntimeException('میزبان محلی یا نامعتبر برای بررسی اتصال وردپرس مجاز نیست.');
    }
    $addresses = [];
    if (filter_var($rawHost, FILTER_VALIDATE_IP)) {
        $addresses[] = $rawHost;
    } else {
        if (preg_match('/[^a-z0-9.-]/', $rawHost) || strpos($rawHost, '.') === false) {
            throw new RuntimeException('نام دامنه وردپرس معتبر نیست.');
        }
        $records = @dns_get_record($rawHost, DNS_A | DNS_AAAA);
        if (!is_array($records)) $records = [];
        foreach ($records as $record) {
            $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
            if ($ip !== '') $addresses[] = $ip;
        }
    }
    $addresses = array_values(array_unique($addresses));
    if (!$addresses) throw new RuntimeException('میزبان وردپرس به نشانی عمومی قابل‌اعتماد resolve نشد.');
    $resolve = [];
    foreach ($addresses as $ip) {
        if (!operation_toggle_public_ip_is_safe($ip)) {
            throw new RuntimeException('نشانی خصوصی یا رزروشده برای اتصال وردپرس مجاز نیست.');
        }
        if (!filter_var($rawHost, FILTER_VALIDATE_IP)) {
            $resolve[] = $rawHost . ':443:' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip);
        }
    }
    return [$url, $resolve];
}

function operation_toggle_read_manifest(string $path): ?string
{
    if (is_link($path)) throw new RuntimeException('Manifest symlink is not allowed.');
    $before = @lstat($path);
    if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000) || $before['size'] < 0 || $before['size'] > 2 * 1024 * 1024) {
        throw new RuntimeException('Manifest file type or size is invalid.');
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) throw new RuntimeException('Manifest could not be opened.');
    try {
        $opened = fstat($handle);
        if (!is_array($opened) || $opened['dev'] !== $before['dev'] || $opened['ino'] !== $before['ino']
            || (($opened['mode'] & 0170000) !== 0100000) || $opened['size'] !== $before['size']) {
            throw new RuntimeException('Manifest changed while opening.');
        }
        $raw = stream_get_contents($handle, 2 * 1024 * 1024 + 1);
        $after = fstat($handle);
        if (!is_string($raw) || strlen($raw) > 2 * 1024 * 1024 || !is_array($after)
            || $after['dev'] !== $opened['dev'] || $after['ino'] !== $opened['ino'] || $after['size'] !== $opened['size']) {
            throw new RuntimeException('Manifest changed or exceeded its size limit.');
        }
        return $raw;
    } finally {
        fclose($handle);
    }
}

function operation_toggle_manifest(string $path, string $label): array
{
    if (!file_exists($path) && !is_link($path)) return [];
    $raw = operation_toggle_read_manifest($path);
    $items = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($items)) throw new RuntimeException($label . ' خراب است؛ ابتدا فهرست تصاویر را بررسی کنید.');
    if (count($items) > 500) throw new RuntimeException($label . ' بیش از ۵۰۰ ورودی دارد؛ فهرست را بررسی کنید.');
    return $items;
}

function operation_toggle_image_exists(string $directory, string $filename): bool
{
    if ($filename === '' || basename($filename) !== $filename || is_link($directory . DIRECTORY_SEPARATOR . $filename)) return false;
    $root = realpath($directory);
    $file = realpath($directory . DIRECTORY_SEPARATOR . $filename);
    return $root !== false && $file !== false && strpos($file, $root . DIRECTORY_SEPARATOR) === 0 && is_file($file);
}

try {
    if (!$pdo instanceof PDO) operation_toggle_json(500, ['success' => false, 'message' => 'دیتابیس در دسترس نیست.']);

    auth_ensure_schema($pdo);
    $me = auth_current_user($pdo);
    if (!$me) operation_toggle_json(401, ['success' => false, 'message' => 'لطفاً دوباره وارد شوید.']);
    if (($me['role'] ?? '') === 'admin') operation_toggle_json(403, ['success' => false, 'message' => 'این عملیات از حساب مشتری انجام می‌شود.']);

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        operation_toggle_json(405, ['success' => false, 'message' => 'درخواست نامعتبر است.']);
    }
    if (!csrf_is_valid(isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : null)) {
        operation_toggle_json(403, ['success' => false, 'message' => 'نشست منقضی شده است؛ صفحه را تازه‌سازی کنید.']);
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS content_operations (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        status VARCHAR(24) NOT NULL DEFAULT 'active',
        topic_count SMALLINT UNSIGNED NOT NULL DEFAULT 5,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_content_operations_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $operationColumns = $pdo->query('SHOW COLUMNS FROM content_operations')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('keyword_tags_activated', $operationColumns, true)) {
        $pdo->exec('ALTER TABLE content_operations ADD COLUMN keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0 AFTER topic_count');
    }

    $uid = (int) $me['id'];
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'status') {
        $stmt = $pdo->prepare('SELECT status FROM content_operations WHERE user_id = :uid LIMIT 1');
        $stmt->execute(['uid' => $uid]);
        operation_toggle_json(200, ['success' => true, 'active' => $stmt->fetchColumn() === 'active']);
    }

    if ($action === 'deactivate') {
        $stmt = $pdo->prepare("UPDATE content_operations SET status = 'inactive', keyword_tags_activated = 0, updated_at = NOW() WHERE user_id = :uid");
        $stmt->execute(['uid' => $uid]);
        operation_toggle_json(200, ['success' => true, 'active' => false, 'message' => 'عملیات تولید محتوا غیرفعال شد.']);
    }

    if ($action !== 'activate') {
        operation_toggle_json(400, ['success' => false, 'message' => 'عملیات درخواستی معتبر نیست.']);
    }

    $siteUrl = rtrim(trim(tenant_setting_get($pdo, $uid, 'wp_site_url')), '/');
    $wpUser = trim(tenant_setting_get($pdo, $uid, 'wp_username'));
    $wpPass = preg_replace('/\\s+/', '', tenant_setting_get($pdo, $uid, 'wp_application_password'));
    $siteKey = tenant_site_key($pdo, $uid, $siteUrl);
    $issues = [];

    $profileStmt = $pdo->prepare('SELECT site_topic, site_description, keywords, language, profile_details FROM wp_publishing_settings WHERE user_id = :uid AND site_key = :site LIMIT 1');
    $profileStmt->execute(['uid' => $uid, 'site' => $siteKey]);
    $profile = $profileStmt->fetch(PDO::FETCH_ASSOC);

    if (!$profile || trim((string) $profile['site_topic']) === '' || trim((string) $profile['site_description']) === '') {
        $issues[] = 'موضوع و توضیح کسب‌وکار را در صفحه انتشار وردپرس کامل و ذخیره کنید.';
    }
    if (!$profile || trim((string) $profile['keywords']) === '') {
        $issues[] = 'کلمات کلیدی اصلی را وارد و ذخیره کنید.';
    }

    if ($siteUrl === '' || $wpUser === '' || $wpPass === '') {
        $issues[] = 'اتصال وردپرس را کامل کنید.';
    } elseif (!function_exists('curl_init')) {
        $issues[] = 'امکان بررسی اتصال وردپرس در سرور فراهم نیست.';
    } else {
        try {
            [$targetUrl, $pinnedAddresses] = operation_toggle_wordpress_target($siteUrl);
            $body = '';
            $ch = curl_init($targetUrl . '/wp-json/wp/v2/users/me?context=edit');
            $curlOptions = [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_USERPWD => $wpUser . ':' . $wpPass,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_MAXFILESIZE => 2 * 1024 * 1024,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 2 * 1024 * 1024) return 0;
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ];
            if ($pinnedAddresses) $curlOptions[CURLOPT_RESOLVE] = $pinnedAddresses;
            curl_setopt_array($ch, $curlOptions);
            $ok = curl_exec($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $remote = $ok === true ? json_decode($body, true) : null;
            if ($ok !== true || $http < 200 || $http >= 300 || !is_array($remote) || empty($remote['id'])) {
                $issues[] = 'اتصال وردپرس تأیید نشد؛ آدرس، نام کاربری و رمز کاربردی را بررسی کنید.';
            }
        } catch (Throwable $connectionError) {
            $issues[] = 'آدرس یا مقصد اتصال وردپرس امن و معتبر نیست.';
        }
    }

    $profileDetails = json_decode((string) ($profile['profile_details'] ?? '{}'), true);
    if (!is_array($profileDetails)) $profileDetails = [];
    $useProductImages = ($profileDetails['use_product_images'] ?? '1') !== '0';
    $useCompanyImages = ($profileDetails['use_company_images'] ?? '1') !== '0';
    $useBrandLogo = ($profileDetails['use_brand_logo'] ?? '1') !== '0';

    $baseDir = dirname(__DIR__, 2);
    $siteKey = tenant_site_key($pdo, $uid, $siteUrl);
    $productDir = $baseDir . '/user_uploads/user_' . $uid . '/sites/' . $siteKey . '/knowledge_images';
    $legacyProductManifest = $productDir . '/manifest.json';
    $productManifestPath = app_user_json_path($uid, 'uploads/sites/' . $siteKey . '/knowledge_images/manifest.json');
    if (is_file($legacyProductManifest)) $productManifestPath = app_json_path_from_legacy($legacyProductManifest, $uid);
    $productManifest = operation_toggle_manifest($productManifestPath, 'فهرست تصاویر محصولات');
    $products = [];
    foreach ($productManifest as $item) {
        if (!is_array($item)) continue;
        $filename = (string) ($item['stored_name'] ?? '');
        if (!in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['webp', 'jpg', 'jpeg', 'png'], true)) continue;
        if (!operation_toggle_image_exists($productDir, $filename)) continue;
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($productDir . '/' . $filename);
        if (in_array($mime, ['image/webp', 'image/jpeg', 'image/png'], true)) $products[] = $item;
    }

    if ($useProductImages && count($products) < 25) {
        $issues[] = 'حداقل ۲۵ تصویر محصول بارگذاری کنید؛ اکنون ' . count($products) . ' تصویر ثبت شده است.';
    }

    $companyDir = $baseDir . '/user_uploads/user_' . $uid . '/sites/' . $siteKey . '/company_images';
    $legacyCompanyManifest = $companyDir . '/manifest.json';
    $companyManifestPath = app_user_json_path($uid, 'uploads/sites/' . $siteKey . '/company_images/manifest.json');
    if (is_file($legacyCompanyManifest)) $companyManifestPath = app_json_path_from_legacy($legacyCompanyManifest, $uid);
    $companyManifest = operation_toggle_manifest($companyManifestPath, 'فهرست تصاویر شرکت');
    $companyImages = [];
    foreach ($companyManifest as $item) {
        if (!is_array($item)) continue;
        $filename = (string) ($item['stored_name'] ?? '');
        if (operation_toggle_image_exists($companyDir, $filename)) $companyImages[] = $item;
    }
    if ($useCompanyImages && count($companyImages) < 10) {
        $issues[] = 'حداقل ۱۰ تصویر شرکت بارگذاری کنید؛ اکنون ' . count($companyImages) . ' تصویر ثبت شده است.';
    }

    $logoDir = $baseDir . '/user_uploads/user_' . $uid . '/brand_logo';
    $logoFiles = glob($logoDir . '/brand.{png,jpg,webp}', GLOB_BRACE) ?: [];
    if ($useBrandLogo && !$logoFiles) $issues[] = 'لوگوی برند را بارگذاری کنید.';

    $missingNames = 0;
    if ($useProductImages) {
        foreach ($products as $item) {
            if (trim((string) ($item['title'] ?? '')) === '' || empty($item['title_confirmed'])) $missingNames++;
        }
    }
    if ($missingNames > 0) $issues[] = $missingNames . ' تصویر هنوز نام و مشخصات محصول ندارد؛ کادر زیر هر تصویر را تکمیل کنید.';

    if ($issues) {
        operation_toggle_json(422, [
            'success' => false,
            'message' => "برای فعال‌سازی، موارد زیر را تکمیل کنید:\n• " . implode("\n• ", $issues),
            'issues' => $issues
        ]);
    }

    $save = $pdo->prepare("INSERT INTO content_operations (user_id, status, topic_count)
        VALUES (:uid, 'active', 5)
        ON DUPLICATE KEY UPDATE status = 'active', topic_count = 5, updated_at = NOW()");
    $save->execute(['uid' => $uid]);

    operation_toggle_json(200, ['success' => true, 'active' => true, 'message' => 'عملیات با موفقیت فعال شد. برنامه محتوایی شما در حال آماده‌سازی است.']);
} catch (Throwable $e) {
    error_log('[Content operation activation] ' . $e->getMessage());
    operation_toggle_json(500, ['success' => false, 'message' => 'بررسی یا تغییر وضعیت عملیات ناموفق بود.']);
}
