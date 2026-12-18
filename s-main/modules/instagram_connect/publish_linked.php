<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

function linked_json(int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function linked_public_ip_is_safe(string $ip): bool {
    $packed = @inet_pton($ip);
    if ($packed === false) return false;
    if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") return false;
    $flags = strlen($packed) === 16 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;
    return filter_var($ip, FILTER_VALIDATE_IP, $flags | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}
function linked_request(int $userId, string $method, string $url, array $headers, ?array $body = null): array {
    if (!function_exists('curl_init')) throw new RuntimeException('افزونه cURL در PHP فعال نیست.');
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        throw new RuntimeException('آدرس سرویس خارجی معتبر نیست.');
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $rawHost = strtolower((string)$parts['host']);
    if ($rawHost !== rtrim($rawHost, '.')) throw new RuntimeException('نام دامنه مقصد با نقطه پایانی مجاز نیست.');
    $host = $rawHost;
    $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    $allowedHost = $host === 'chirpie.ai';
    $resolve = [];
    if (!$allowedHost) {
        global $pdo;
        if ($userId < 1 || !$pdo instanceof PDO) throw new RuntimeException('شناسه کاربر معتبر نیست.');
        $configured = rtrim(trim(tenant_setting_get($pdo, $userId, 'wp_site_url')), '/');
        $configuredParts = $configured !== '' ? parse_url($configured) : false;
        $configuredRawHost = is_array($configuredParts) ? strtolower((string)($configuredParts['host'] ?? '')) : '';
        if ($configuredRawHost !== rtrim($configuredRawHost, '.')) throw new RuntimeException('نام دامنه وردپرس ذخیره‌شده با نقطه پایانی مجاز نیست.');
        $configuredHost = $configuredRawHost;
        $configuredScheme = is_array($configuredParts) ? strtolower((string)($configuredParts['scheme'] ?? '')) : '';
        $configuredPort = is_array($configuredParts) ? (int)($configuredParts['port'] ?? ($configuredScheme === 'https' ? 443 : 80)) : 0;
        if ($host === '' || $host !== $configuredHost || $scheme !== $configuredScheme || $port !== $configuredPort) {
            throw new RuntimeException('مقصد درخواست با اتصال وردپرس ذخیره‌شده مطابقت ندارد.');
        }
        $isLocal = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($isLocal && getenv('KAVEH_ALLOW_LOCAL_WORDPRESS') !== '1') {
            throw new RuntimeException('اتصال به WordPress محلی فقط با فعال‌سازی صریح KAVEH_ALLOW_LOCAL_WORDPRESS در محیط توسعه مجاز است.');
        }
        if ($isLocal && $host === 'localhost') {
            $resolve = [
                'localhost:' . $port . ':127.0.0.1',
                'localhost:' . $port . ':[::1]',
            ];
        }
        if (!$isLocal) {
            if ($scheme !== 'https' || $port !== 443) throw new RuntimeException('اتصال وردپرس در محیط عملیاتی باید HTTPS/443 باشد.');
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            foreach (is_array($records) ? $records : [] as $record) {
                $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
                if ($ip === '') continue;
                if (!linked_public_ip_is_safe($ip)) {
                    throw new RuntimeException('دامنه وردپرس به IP خصوصی یا رزروشده متصل است.');
                }
                $resolve[] = $host . ':' . $port . ':' . (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $ip . ']' : $ip);
            }
            if (!$resolve) throw new RuntimeException('IP عمومی دامنه وردپرس قابل تأیید نیست.');
        }
    } else {
        if ($scheme !== 'https' || $port !== 443) {
            throw new RuntimeException('اتصال Chirpie فقط از HTTPS/443 مجاز است.');
        }
        // The fixed provider hostname is also resolved and pinned to public IPs;
        // a trusted hostname alone must not bypass private-address protection.
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $record) {
            $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
            if ($ip === '') continue;
            if (!linked_public_ip_is_safe($ip)) {
                throw new RuntimeException('دامنه Chirpie به IP خصوصی یا رزروشده متصل است.');
            }
            $resolve[] = $host . ':' . $port . ':' . (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $ip . ']' : $ip);
        }
        if (!$resolve) throw new RuntimeException('IP عمومی دامنه Chirpie قابل تأیید نیست.');
    }
    $responseBody = '';
    $maxResponseBytes = 16 * 1024 * 1024;
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => false, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_MAXFILESIZE => $maxResponseBytes, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, $maxResponseBytes): int {
            if (strlen($responseBody) + strlen($chunk) > $maxResponseBytes) return 0;
            $responseBody .= $chunk;
            return strlen($chunk);
        }
    ];
    if ($resolve) $opts[CURLOPT_RESOLVE] = array_values(array_unique($resolve));
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_HTTPHEADER] = $headers;
    }
    curl_setopt_array($ch, $opts);
    $ok = curl_exec($ch); $error = curl_error($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($ok !== true) throw new RuntimeException('ارتباط با سرویس برقرار نشد یا پاسخ از سقف ۱۶ مگابایت بیشتر بود: ' . $error);
    $data = json_decode($responseBody, true);
    return ['status' => $status, 'data' => is_array($data) ? $data : [], 'raw' => $responseBody];
}
function linked_is_instagram_url(string $url): bool {
    if (!filter_var($url, FILTER_VALIDATE_URL) || strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https') return false;
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    return in_array($host, ['instagram.com', 'www.instagram.com', 'm.instagram.com'], true)
        && preg_match('~^/(p|reel|tv)/[^/?#]+~', (string)parse_url($url, PHP_URL_PATH)) === 1;
}
function linked_find_url($value): string {
    if (!is_array($value)) return '';
    foreach (['instagram_url', 'instagram_permalink', 'permalink', 'post_url', 'post_permalink', 'published_url', 'share_url'] as $key) {
        if (isset($value[$key]) && is_string($value[$key]) && linked_is_instagram_url($value[$key])) return $value[$key];
    }
    foreach ($value as $child) {
        if (is_array($child)) {
            $found = linked_find_url($child);
            if ($found !== '') return $found;
        }
    }
    foreach (['url', 'link'] as $key) {
        if (isset($value[$key]) && is_string($value[$key]) && linked_is_instagram_url($value[$key])) return $value[$key];
    }
    return '';
}
function linked_find_shortcode($value): string {
    if (!is_array($value)) return '';
    // Never treat a generic API "code" field as an Instagram shortcode; it may be an unrelated media/job ID.
    foreach (['shortcode', 'short_code', 'instagram_shortcode'] as $key) {
        $candidate = $value[$key] ?? null;
        if (is_string($candidate) && preg_match('/^[A-Za-z0-9_-]{5,30}$/', trim($candidate))) return trim($candidate);
    }
    foreach ($value as $child) {
        if (is_array($child)) {
            $found = linked_find_shortcode($child);
            if ($found !== '') return $found;
        }
    }
    return '';
}

if (!$pdo instanceof PDO) linked_json(500, ['success' => false, 'message' => 'دیتابیس در دسترس نیست.']);
auth_ensure_schema($pdo);
$currentUser = auth_current_user($pdo);
if (!$currentUser || ($currentUser['role'] ?? '') === 'admin') linked_json(403, ['success' => false, 'message' => 'دسترسی مجاز نیست.']);
$userId = (int)$currentUser['id'];
tenant_settings_ensure_schema($pdo);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    linked_json(405, ['success' => false, 'message' => 'درخواست نامعتبر است.']);
}
if (!csrf_is_valid($_POST['csrf_token'] ?? null)) linked_json(403, ['success' => false, 'message' => 'نشست فرم منقضی شده؛ صفحه را تازه‌سازی کن.']);
try {
    $articleId = filter_var($_POST['article_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $articleUrl = trim((string)($_POST['article_url'] ?? ''));
    $articleTitle = trim((string)($_POST['article_title'] ?? ''));
    $imageUrl = trim((string)($_POST['image_url'] ?? ''));
    if ($imageUrl !== '' && (!filter_var($imageUrl, FILTER_VALIDATE_URL) || strtolower((string)parse_url($imageUrl, PHP_URL_SCHEME)) !== 'https')) $imageUrl = '';
    $caption = trim((string)($_POST['caption'] ?? ''));
    $mediaId = trim((string)($_POST['media_id'] ?? ''));
    if (($articleId && ($articleUrl === '' || !filter_var($articleUrl, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($articleUrl, PHP_URL_SCHEME)), ['http', 'https'], true))) || (!$articleId && $articleUrl !== '')) throw new RuntimeException('شناسه یا لینک مقاله معتبر نیست.');
    if ($articleId) {
        $articleSiteUrl = rtrim(trim(tenant_setting_get($pdo, $userId, 'wp_site_url')), '/');
        if ($articleSiteUrl === '') throw new RuntimeException('اتصال وردپرس برای بررسی مالکیت مقاله تنظیم نشده است.');
        $articleSiteKey = tenant_site_key($pdo, $userId, $articleSiteUrl);
        $ownership = $pdo->prepare('SELECT post_id FROM content_topic_queue WHERE user_id = :user_id AND site_key = :site_key AND post_id = :post_id LIMIT 1');
        $ownership->execute(['user_id' => $userId, 'site_key' => $articleSiteKey, 'post_id' => (int)$articleId]);
        if (!$ownership->fetchColumn()) throw new RuntimeException('مقاله انتخاب‌شده در سوابق همین حساب کاربری یافت نشد.');
    }
    if ($caption === '' || mb_strlen($caption, 'UTF-8') > 2200) throw new RuntimeException('کپشن خالی است یا بیش از حد مجاز طول دارد.');
    if (!preg_match('/^[a-f0-9-]{16,}$/i', $mediaId)) throw new RuntimeException('شناسه تصویر Chirpie معتبر نیست.');

    $chirpieKey = tenant_setting_get($pdo, $userId, 'chirpie_api_key');
    if ($chirpieKey === '') throw new RuntimeException('کلید Chirpie ذخیره نشده است.');

    $accountId = tenant_setting_get($pdo, $userId, 'instagram_account_id');
    if ($accountId === '') throw new RuntimeException('ابتدا یک حساب فعال اینستاگرام را در بخش اتصال انتخاب و ذخیره کن.');

    $post = linked_request($userId, 'POST', 'https://chirpie.ai/api/v1/posts', [
        'Authorization: Bearer ' . $chirpieKey, 'Accept: application/json', 'Content-Type: application/json'
    ], ['account_id' => $accountId, 'text' => $caption, 'media_ids' => [$mediaId], 'draft' => false]);
    if ($post['status'] < 200 || $post['status'] >= 300) {
        $err = $post['data']['error']['message'] ?? $post['data']['message'] ?? 'خطای نامشخص';
        throw new RuntimeException('انتشار اینستاگرام ناموفق بود (HTTP ' . $post['status'] . '): ' . (is_string($err) ? $err : 'خطای API'));
    }
    $postData = $post['data']['data'] ?? $post['data'];
    $instagramUrl = linked_find_url(is_array($postData) ? $postData : []);
    if ($instagramUrl === '') {
        $shortcode = linked_find_shortcode(is_array($postData) ? $postData : []);
        if ($shortcode !== '') $instagramUrl = 'https://www.instagram.com/p/' . rawurlencode($shortcode) . '/';
    }
    $steps = [['label' => 'انتشار اینستاگرام', 'message' => 'درخواست انتشار با موفقیت به Chirpie ارسال شد.']];

    // Save the Instagram outcome against the article row displayed in modules=jobs.
    if ($articleId && $articleUrl !== '') {
        try {
            $historySiteUrl = rtrim(trim(tenant_setting_get($pdo, $userId, 'wp_site_url')), '/');
            if ($historySiteUrl !== '') {
                $historyColumns = $pdo->query("SHOW COLUMNS FROM content_topic_queue")->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array('instagram_url', $historyColumns, true)) $pdo->exec("ALTER TABLE content_topic_queue ADD COLUMN instagram_url TEXT NULL");
                if (!in_array('instagram_status', $historyColumns, true)) $pdo->exec("ALTER TABLE content_topic_queue ADD COLUMN instagram_status VARCHAR(20) NOT NULL DEFAULT 'pending'");
                $historyUpdate = $pdo->prepare("UPDATE content_topic_queue SET instagram_url = :url, instagram_status = 'published' WHERE user_id = :user_id AND site_key = :site AND post_id = :post_id");
                $historyUpdate->execute(['url' => $instagramUrl !== '' ? $instagramUrl : null, 'user_id' => $userId, 'site' => tenant_site_key($pdo, $userId, $historySiteUrl), 'post_id' => (int)$articleId]);
            }
        } catch (Throwable $historyError) {
            error_log('[Instagram history update] ' . $historyError->getMessage());
        }
    }

    if ($instagramUrl !== '' && $articleId && $articleUrl !== '') {
        $siteUrl = rtrim(trim(tenant_setting_get($pdo, $userId, 'wp_site_url')), '/');
        $username = trim(tenant_setting_get($pdo, $userId, 'wp_username'));
        $appPassword = preg_replace('/\\s+/', '', tenant_setting_get($pdo, $userId, 'wp_application_password'));
        if ($siteUrl !== '' && $username !== '' && $appPassword !== '') {
            $auth = 'Authorization: Basic ' . base64_encode($username . ':' . $appPassword);
            $prettyApi = rtrim($siteUrl, '/') . '/wp-json/wp/v2/posts/' . (int)$articleId . '?context=edit';
            // The site's pretty REST route may be unavailable on local XAMPP or
            // installations whose rewrite rules are not configured. Use WordPress'
            // query-based REST route as a fallback (also used by ArticlePublisher).
            $queryApi = rtrim($siteUrl, '/') . '/?rest_route=' . rawurlencode('/wp/v2/posts/' . (int)$articleId) . '&context=edit';
            $api = $prettyApi;
            $current = linked_request($userId, 'GET', $api, [$auth, 'Accept: application/json']);
            if (
                $current['status'] < 200 ||
                $current['status'] >= 300 ||
                !isset($current['data']['content']['raw'])
            ) {
                $api = $queryApi;
                $current = linked_request($userId, 'GET', $api, [$auth, 'Accept: application/json']);
            }
            if ($current['status'] >= 200 && $current['status'] < 300 && isset($current['data']['content']['raw'])) {
                $html = (string)$current['data']['content']['raw'];
                if (strpos($html, $instagramUrl) === false) {
                    $safeInstagramUrl = htmlspecialchars($instagramUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $safeImageUrl = htmlspecialchars($imageUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $safeTitle = htmlspecialchars($articleTitle !== '' ? $articleTitle : 'پست مرتبط در اینستاگرام', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $box = '<div class="instagram-post-box" class="instagram-post-box">'
                        . '<p><strong>این مطلب را در اینستاگرام هم ببینید</strong></p>';
                    if ($safeImageUrl !== '') {
                        $box .= '<p><a href="' . $safeInstagramUrl . '" target="_blank" rel="noopener noreferrer">'
                            . '<img src="' . $safeImageUrl . '" alt="' . $safeTitle . '" class="instagram-post-image" loading="lazy" />'
                            . '</a></p>';
                    }
                    $box .= '<p><a href="' . $safeInstagramUrl . '" target="_blank" rel="noopener noreferrer">مشاهده پست در اینستاگرام</a></p></div>';
                    $html .= "\n\n" . $box;
                    $updated = linked_request($userId, 'POST', $api, [$auth, 'Accept: application/json'], ['content' => $html]);
                    if ($updated['status'] >= 200 && $updated['status'] < 300) {
                        $steps[] = ['label' => 'لینک دوطرفه', 'message' => $imageUrl !== '' ? 'کادر تصویری و لینک پست اینستاگرام به مقاله اضافه شد؛ لینک مقاله نیز در کپشن اینستاگرام قرار گرفت.' : 'کادر لینک اینستاگرام به مقاله اضافه شد؛ سرویس آدرس عمومی تصویر را برنگرداند. لینک مقاله نیز در کپشن قرار گرفت.'];
                    } else {
                        $steps[] = ['label' => 'کادر اینستاگرام در مقاله', 'message' => 'پست اینستاگرام منتشر شد اما ذخیره کادر تصویری در مقاله ناموفق بود.'];
                    }
                } else {
                    $steps[] = ['label' => 'کادر اینستاگرام در مقاله', 'message' => 'لینک این پست از قبل در محتوای مقاله وجود داشت؛ کادر تکراری اضافه نشد.'];
                }
            } else {
                $steps[] = ['label' => 'کادر اینستاگرام در مقاله', 'message' => 'پست منتشر شد؛ دریافت محتوای مقاله برای افزودن کادر ناموفق بود.'];
            }
        } else {
            $steps[] = ['label' => 'کادر اینستاگرام در مقاله', 'message' => 'اطلاعات اتصال وردپرس کامل نیست؛ کادر اینستاگرام اضافه نشد.'];
        }
    } elseif ($instagramUrl === '') {
        $steps[] = ['label' => 'لینک پست', 'message' => 'Chirpie لینک عمومی پست را در پاسخ برنگرداند؛ کادر لینک مقاله قابل ساخت نبود.'];
    }

    linked_json(200, ['success' => true, 'instagram_url' => $instagramUrl, 'steps' => $steps]);
} catch (Throwable $e) {
    error_log('[Linked publishing] ' . $e->getMessage());
    if (isset($articleId, $articleUrl) && $articleId && $articleUrl !== '') {
        try {
            $historySiteUrl = rtrim(trim(tenant_setting_get($pdo, $userId, 'wp_site_url')), '/');
            if ($historySiteUrl !== '') {
                $historyColumns = $pdo->query("SHOW COLUMNS FROM content_topic_queue")->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array('instagram_url', $historyColumns, true)) $pdo->exec("ALTER TABLE content_topic_queue ADD COLUMN instagram_url TEXT NULL");
                if (!in_array('instagram_status', $historyColumns, true)) $pdo->exec("ALTER TABLE content_topic_queue ADD COLUMN instagram_status VARCHAR(20) NOT NULL DEFAULT 'pending'");
                $failedHistory = $pdo->prepare("UPDATE content_topic_queue SET instagram_status = 'failed' WHERE user_id = :user_id AND site_key = :site AND post_id = :post_id AND instagram_status = 'pending'");
                $failedHistory->execute(['user_id' => $userId, 'site' => tenant_site_key($pdo, $userId, $historySiteUrl), 'post_id' => (int)$articleId]);
            }
        } catch (Throwable $historyError) {
            error_log('[Instagram history failure update] ' . $historyError->getMessage());
        }
    }
    linked_json(422, ['success' => false, 'message' => $e->getMessage()]);
}
