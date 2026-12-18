<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';
require_once dirname(__DIR__, 2) . '/modules/dashboard/services/AIProviderSettings.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
function ig_image_json(int $status, array $data): void { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function ig_image_public_ip_safe(string $ip): bool {
    $packed = @inet_pton($ip);
    if ($packed === false || (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff")) return false;
    return filter_var($ip, FILTER_VALIDATE_IP, (strlen($packed) === 16 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4) | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}
function ig_image_public_resolution(string $host): array {
    $host = strtolower($host);
    if ($host === '' || $host !== rtrim($host, '.')) throw new RuntimeException('نام میزبان سرویس تصویر معتبر نیست.');
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (!ig_image_public_ip_safe($host)) throw new RuntimeException('IP مقصد سرویس تصویر عمومی نیست.');
        return [];
    }
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    if (!is_array($records) || !$records) throw new RuntimeException('IP عمومی سرویس تصویر قابل تأیید نیست.');
    $resolve = [];
    foreach ($records as $record) {
        $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
        if ($ip === '') continue;
        $flags = str_contains($ip, ':') ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;
        if (!ig_image_public_ip_safe($ip)) {
            throw new RuntimeException('دامنه سرویس تصویر به IP خصوصی یا رزروشده متصل است.');
        }
        $resolve[] = $host . ':443:' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip);
    }
    $resolve = array_values(array_unique($resolve));
    if (!$resolve) throw new RuntimeException('IP عمومی سرویس تصویر قابل تأیید نیست.');
    return $resolve;
}
function ig_image_curl(string $url, array $headers, $body, string $method = 'POST', int $timeout = 180): array {
    if (!function_exists('curl_init')) throw new RuntimeException('افزونه cURL در PHP فعال نیست.');
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || !in_array(strtolower((string)($parts['host'] ?? '')), ['api.openai.com', 'chirpie.ai'], true)
        || (int)($parts['port'] ?? 443) !== 443 || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])) {
        throw new RuntimeException('مقصد سرویس تصویر معتبر نیست.');
    }
    $host = strtolower((string)$parts['host']);
    $resolve = ig_image_public_resolution($host);
    $ch = curl_init($url);
    $raw = '';
    $maxResponseBytes = 25 * 1024 * 1024;
    $opts = [CURLOPT_RETURNTRANSFER=>false, CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_HTTPHEADER=>$headers, CURLOPT_CONNECTTIMEOUT=>15, CURLOPT_TIMEOUT=>$timeout, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_MAXFILESIZE=>$maxResponseBytes, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_RESOLVE=>$resolve,
        CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$raw, $maxResponseBytes): int {
            if (strlen($raw) + strlen($chunk) > $maxResponseBytes) return 0;
            $raw .= $chunk;
            return strlen($chunk);
        }];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = $body;
    curl_setopt_array($ch, $opts); $ok = curl_exec($ch); $err = curl_error($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($ok !== true) { $host = strtolower((string)parse_url($url, PHP_URL_HOST)); if ($host === 'api.openai.com') throw new RuntimeException('AI_CONNECTION_UNAVAILABLE: '.$err); throw new RuntimeException('ارتباط با سرویس برقرار نشد یا پاسخ از سقف ۲۵ مگابایت بیشتر بود: '.$err); }
    return ['status'=>$status,'body'=>$raw];
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); ig_image_json(405,['success'=>false,'message'=>'درخواست نامعتبر است.']); }
$csrfToken = $_POST['_csrf_token'] ?? null;
if (!is_string($csrfToken) || !csrf_is_valid($csrfToken)) ig_image_json(403,['success'=>false,'message'=>'نشست فرم منقضی شده؛ صفحه را تازه‌سازی کن.']);
if (!$pdo instanceof PDO) ig_image_json(500,['success'=>false,'message'=>'دیتابیس در دسترس نیست.']);
auth_ensure_schema($pdo);
$currentUser = auth_current_user($pdo);
if (!$currentUser) ig_image_json(401,['success'=>false,'message'=>'برای دسترسی وارد حساب کاربری شوید.']);
if (($currentUser['role'] ?? '') === 'admin') ig_image_json(403,['success'=>false,'message'=>'این بخش فقط برای کاربران عادی در دسترس است.']);
$temp = '';
try {
    $siteUrl = rtrim(trim(tenant_setting_get($pdo, (int)$currentUser['id'], 'wp_site_url')), '/');
    if ($siteUrl === '') throw new RuntimeException('ابتدا اتصال وردپرس را تنظیم و ذخیره کن.');
    $siteKey = tenant_site_key($pdo, (int)$currentUser['id'], $siteUrl);
    $stmt = $pdo->prepare('SELECT site_topic, site_description, keywords FROM wp_publishing_settings WHERE user_id = :user_id AND site_key = :site LIMIT 1');
    $stmt->execute(['user_id'=>(int)$currentUser['id'], 'site'=>$siteKey]); $settings = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$settings) throw new RuntimeException('اول تنظیمات موضوع و توضیحات را در صفحه انتشار وردپرس ذخیره کن.');
    $providerSettings = new AIProviderSettings();
    $binary = false;
    $prompt = 'Create a premium, photorealistic Instagram business post image in portrait 4:5 composition. Business topic: '.trim((string)$settings['site_topic']).'. Business description: '.trim((string)$settings['site_description']).'. Keywords: '.trim((string)$settings['keywords']).'. Make it visually striking, clean commercial art direction, polished lighting, clear focal point, Instagram-ready. No fake logos, no random text, no watermark. Keep the main subject within the central safe area.';

    if (!is_string($binary)) {
        $apiKey = $providerSettings->getProviderApiKey('openai');
        if (!$apiKey) throw new RuntimeException('کلید OpenAI در داشبورد تنظیم نشده است.');
        $gen = ig_image_curl('https://api.openai.com/v1/images/generations', ['Authorization: Bearer '.$apiKey, 'Content-Type: application/json'], json_encode([
            'model' => 'gpt-image-2.5-sunburst',
            'prompt' => $prompt,
            'size' => '1024x1536',
            'quality' => 'medium'
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $data = json_decode($gen['body'], true);
        if ($gen['status'] < 200 || $gen['status'] >= 300) throw new RuntimeException('تولید تصویر با OpenAI ناموفق بود (OpenAI HTTP '.$gen['status'].').');
        $binary = base64_decode((string)($data['data'][0]['b64_json'] ?? ''), true);
        if (!is_string($binary) || strlen($binary) < 1000) throw new RuntimeException('داده تصویر معتبر نیست.');
    }
    if (!is_string($binary) || strlen($binary) < 1000 || strlen($binary) > 25 * 1024 * 1024) throw new RuntimeException('حجم داده تصویر تولیدشده معتبر نیست.');
    $imageInfo = @getimagesizefromstring($binary);
    if (!is_array($imageInfo) || !in_array((string)($imageInfo['mime'] ?? ''), ['image/png','image/jpeg','image/webp'], true)
        || (int)($imageInfo[0] ?? 0) < 1 || (int)($imageInfo[1] ?? 0) < 1
        || (int)$imageInfo[0] > 6000 || (int)$imageInfo[1] > 6000
        || ((int)$imageInfo[0] * (int)$imageInfo[1]) > 25000000) throw new RuntimeException('ابعاد یا قالب تصویر تولیدشده معتبر نیست.');
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) throw new RuntimeException('افزونه GD در PHP فعال نیست؛ برای ساخت JPEG عمودی، GD را فعال کن.');
    $src = imagecreatefromstring($binary);
    if (!$src) throw new RuntimeException('فایل تصویر تولیدشده قابل خواندن نیست.');
    $sw=imagesx($src); $sh=imagesy($src); $targetRatio=4/5; $sourceRatio=$sw/$sh;
    if ($sourceRatio > $targetRatio) { $cropW=(int)round($sh*$targetRatio); $cropH=$sh; $cropX=(int)(($sw-$cropW)/2); $cropY=0; }
    else { $cropW=$sw; $cropH=(int)round($sw/$targetRatio); $cropX=0; $cropY=(int)(($sh-$cropH)/2); }
    $crop=imagecrop($src,['x'=>$cropX,'y'=>$cropY,'width'=>$cropW,'height'=>$cropH]); imagedestroy($src);
    if (!$crop) throw new RuntimeException('برش تصویر به نسبت 4:5 ناموفق بود.');
    $dest=imagecreatetruecolor(1080,1350);
    imagecopyresampled($dest,$crop,0,0,0,0,1080,1350,imagesx($crop),imagesy($crop)); imagedestroy($crop);
    $tmpDir=sys_get_temp_dir(); $temp=tempnam($tmpDir,'ig-post-');
    if (!$temp || !@chmod($temp, 0600) || !imagejpeg($dest,$temp,92)) { imagedestroy($dest); throw new RuntimeException('ساخت فایل JPEG ناموفق بود.'); }
    imagedestroy($dest);
    $tempSize = @filesize($temp);
    if (!is_int($tempSize) || $tempSize < 1000 || $tempSize > 4 * 1024 * 1024) throw new RuntimeException('فایل JPEG نهایی معتبر نیست یا حجم آن از سقف ۴ مگابایت بیشتر است.');
    $filename='instagram-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.jpg';
    $chirpieKey = trim(tenant_setting_get($pdo, (int)$currentUser['id'], 'chirpie_api_key'));
    if ($chirpieKey === '') throw new RuntimeException('کلید Chirpie را در بخش اتصال اینستاگرام ذخیره کن.');
    $upload = ig_image_curl('https://chirpie.ai/api/v1/media',['Authorization: Bearer '.$chirpieKey,'Accept: application/json'],['file'=>new CURLFile($temp,'image/jpeg',$filename)],'POST',90);
    $media=json_decode($upload['body'],true);
    $mediaData=$media['data'] ?? [];
    if ($upload['status']<200 || $upload['status']>=300 || empty($mediaData['id'])) throw new RuntimeException('آپلود تصویر به Chirpie ناموفق بود (HTTP '.$upload['status'].'). '.(string)($media['error']['message'] ?? ''));
    ig_image_json(200,['success'=>true,'media_id'=>(string)$mediaData['id'],'width'=>1080,'height'=>1350,'format'=>'image/jpeg']);
} catch (Throwable $e) {
    error_log('[Instagram image generation] '.$e->getMessage());
    if (strpos($e->getMessage(), 'AI_CONNECTION_UNAVAILABLE:') === 0) ig_image_json(503,['success'=>false,'message'=>'در حال حاضر اتصال هوش مصنوعی برقرار نیست. تصویری تولید یا ذخیره نشد؛ چند دقیقه دیگر دوباره تلاش کنید.']); ig_image_json(422,['success'=>false,'message'=>$e->getMessage()]);
} finally { if (is_string($temp) && $temp !== '' && is_file($temp)) @unlink($temp); }
