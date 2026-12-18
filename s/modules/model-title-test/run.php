<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/helpers.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';
require_once dirname(__DIR__, 2) . '/app/secret_store.php';
require_once dirname(__DIR__) . '/knowledge_base/services/KnowledgeDocumentReader.php';
require_once dirname(__DIR__) . '/dashboard/services/OpenAIProvider.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function mtt_json(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function mtt_has_similar_titles(array $titles): bool {
    $normalized = array_map(static function ($title): string {
        $title = mb_strtolower(trim((string)$title), 'UTF-8');
        return preg_replace('/[\\s\\p{P}\\p{S}]+/u', '', $title) ?? $title;
    }, $titles);
    for ($i = 0; $i < count($normalized); $i++) {
        for ($j = $i + 1; $j < count($normalized); $j++) {
            if ($normalized[$i] === $normalized[$j]) return true;
            similar_text($normalized[$i], $normalized[$j], $similarity);
            if ($similarity >= 78) return true;
        }
    }
    return false;
}
function mtt_manifest(string $path): array {
    if (!is_file($path)) return [];
    $data = json_decode((string)@file_get_contents($path), true);
    return is_array($data) ? $data : [];
}
function mtt_safe_file(string $dir, string $name): ?string {
    if ($name === '' || basename($name) !== $name || is_link($dir . DIRECTORY_SEPARATOR . $name)) return null;
    $root = realpath($dir);
    $file = realpath($dir . DIRECTORY_SEPARATOR . $name);
    return $root && $file && strpos($file, $root . DIRECTORY_SEPARATOR) === 0 && is_file($file) ? $file : null;
}
function mtt_image(string $file): array {
    $before = @lstat($file);
    if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000) || $before['size'] < 1 || $before['size'] > 5 * 1024 * 1024) return [];
    $handle = @fopen($file, 'rb');
    if ($handle === false) return [];
    $opened = @fstat($handle);
    if (!is_array($opened) || (($opened['mode'] & 0170000) !== 0100000) || $opened['dev'] !== $before['dev'] || $opened['ino'] !== $before['ino'] || $opened['size'] !== $before['size']) {
        fclose($handle);
        return [];
    }
    $bytes = stream_get_contents($handle, 5 * 1024 * 1024 + 1);
    fclose($handle);
    if (!is_string($bytes) || $bytes === '' || strlen($bytes) !== $before['size']) return [];
    $info = @getimagesizefromstring($bytes);
    if (!is_array($info) || empty($info[0]) || empty($info[1]) || $info[0] > 12000 || $info[1] > 12000 || ($info[0] * $info[1]) > 24000000) return [];
    if (!in_array((string)($info['mime'] ?? ''), ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) return [];
    if (function_exists('imagecreatefromstring') && function_exists('imagewebp')) {
        $image = @imagecreatefromstring($bytes);
        if ($image !== false) {
            $w = imagesx($image); $h = imagesy($image); $max = 1200;
            if ($w > $max || $h > $max) {
                $scale = min($max / $w, $max / $h);
                $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
                $resized = imagecreatetruecolor($nw, $nh);
                imagealphablending($resized, false); imagesavealpha($resized, true);
                imagecopyresampled($resized, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
                imagedestroy($image); $image = $resized;
            }
            ob_start(); $ok = @imagewebp($image, null, 78); $optimized = ob_get_clean(); imagedestroy($image);
            if ($ok && is_string($optimized) && $optimized !== '') $bytes = $optimized;
        }
    }
    $mime = 'image/jpeg';
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        if ($fi) {
            $detected = finfo_buffer($fi, $bytes); finfo_close($fi);
            if (is_string($detected) && in_array($detected, ['image/jpeg','image/png','image/webp','image/gif'], true)) $mime = $detected;
        }
    }
    return ['mime' => $mime, 'data' => base64_encode($bytes), 'size' => strlen($bytes)];
}

$model = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') mtt_json(405, ['success' => false, 'message' => 'روش درخواست معتبر نیست.']);
    if (!$pdo instanceof PDO) mtt_json(503, ['success' => false, 'message' => 'دیتابیس در دسترس نیست.']);
    auth_ensure_schema($pdo);
    $admin = auth_current_user($pdo);
    if (!$admin || ($admin['role'] ?? '') !== 'admin') mtt_json(403, ['success' => false, 'message' => 'دسترسی غیرمجاز است.']);
    if (!csrf_is_valid(isset($_POST['csrf_token']) ? (string)$_POST['csrf_token'] : null)) mtt_json(419, ['success' => false, 'message' => 'نشست منقضی شده است؛ صفحه را تازه‌سازی کنید.']);

    $models = [
    'gpt-4.1',
    'o3',
    'gpt-5.6-luna',
    'gpt-6-luna',
    'gpt-4o-mini',
    'gpt-4.1-mini',
    'gpt-5-mini'
    ];
    $model = trim((string)($_POST['model'] ?? ''));
    if (!in_array($model, $models, true)) mtt_json(422, ['success' => false, 'message' => 'مدل انتخاب‌شده در فهرست آزمون نیست.']);
    $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$userId || $userId < 1) mtt_json(422, ['success' => false, 'message' => 'ابتدا کاربر را انتخاب کنید.']);

    $apiKey = trim((string)app_secret_get('openai_api_key'));
    if ($apiKey === '') mtt_json(400, ['success' => false, 'message' => 'کلید OpenAI در تنظیمات اصلی ذخیره نشده است.']);

    $userStmt = $pdo->prepare("SELECT id,name FROM users WHERE id=:id AND role='user' LIMIT 1");
    $userStmt->execute(['id' => $userId]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) mtt_json(404, ['success' => false, 'message' => 'کاربر انتخاب‌شده پیدا نشد.']);

    $siteUrl = rtrim(trim(tenant_setting_get($pdo, (int)$userId, 'wp_site_url')), '/');
    $siteKey = tenant_site_key($pdo, (int)$userId, $siteUrl);
    $settingsStmt = $pdo->prepare('SELECT site_topic,site_description,keywords,language,profile_details FROM wp_publishing_settings WHERE user_id=:uid AND site_key=:site LIMIT 1');
    $settingsStmt->execute(['uid' => $userId, 'site' => $siteKey]);
    $settings = $settingsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $profile = json_decode((string)($settings['profile_details'] ?? '{}'), true);
    if (!is_array($profile)) $profile = [];

    $context = [
        'نام کسب‌وکار/کاربر' => (string)($user['name'] ?? ''),
        'نام برند' => (string)($profile['brand_name'] ?? ''),
        'موضوع سایت' => (string)($settings['site_topic'] ?? ''),
        'معرفی و توضیحات کسب‌وکار' => (string)($settings['site_description'] ?? ''),
        'زبان محتوا' => (string)($settings['language'] ?? 'fa'),
        'کلمات کلیدی ثبت‌شده' => (string)($settings['keywords'] ?? ''),
    ];
    foreach ($profile as $key => $value) {
        if ($value === null || $value === '' || is_array($value)) {
            if (is_array($value) && $value) $context[(string)$key] = $value;
            continue;
        }
        $context[(string)$key] = (string)$value;
    }

    $bank = [];
    try {
        $bankStmt = $pdo->prepare('SELECT keyword FROM user_keyword_bank WHERE user_id=:uid ORDER BY id');
        $bankStmt->execute(['uid' => $userId]);
        $bank = $bankStmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) { $bank = []; }
    if ($bank) $context['بانک کلمات کلیدی'] = $bank;

    $parts = [];
    $userRoot = dirname(__DIR__, 2) . '/user_uploads/user_' . (int)$userId;
    $imageCount = 0; $imageBytes = 0;
    foreach ([
        [$userRoot . '/sites/' . $siteKey . '/knowledge_images', 'تصاویر محصولات'],
        [$userRoot . '/sites/' . $siteKey . '/company_images', 'تصاویر شرکت و برند'],
    ] as $collection) {
        [$dir, $label] = $collection;
        $addedFromCollection = 0;
        $legacyManifest = $dir . '/manifest.json';
        $manifestPath = app_user_json_path((int)$userId, 'uploads/sites/' . $siteKey . '/' . (str_ends_with($dir, '/company_images') ? 'company_images' : 'knowledge_images') . '/manifest.json');
        if (is_file($legacyManifest)) $manifestPath = app_json_path_from_legacy($legacyManifest, (int)$userId);
        foreach (mtt_manifest($manifestPath) as $item) {
            if (!is_array($item)) continue;
            $file = mtt_safe_file($dir, (string)($item['stored_name'] ?? ''));
            if (!$file) continue;
            $image = mtt_image($file);
            if (!$image) continue;
            if ($imageBytes + $image['size'] > 9000000) break;
            $imageBytes += $image['size']; $imageCount++; $addedFromCollection++;
            $parts[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $image['mime'] . ';base64,' . $image['data'], 'detail' => 'high']];
            $caption = trim((string)($item['title'] ?? '') . ' ' . (string)($item['description'] ?? ''));
            if ($caption !== '') $parts[] = ['type' => 'text', 'text' => $label . ': ' . $caption];
            if ($addedFromCollection >= 5) break;
        }
    }

    $docsDir = $userRoot . '/knowledge_documents/' . $siteKey;
    $docChars = 0; $docCount = 0;
    $legacyDocsManifest = $docsDir . '/manifest.json';
    $docsManifest = app_user_json_path((int)$userId, 'uploads/knowledge_documents/' . $siteKey . '/manifest.json');
    if (is_file($legacyDocsManifest)) $docsManifest = app_json_path_from_legacy($legacyDocsManifest, (int)$userId);
    foreach (mtt_manifest($docsManifest) as $doc) {
        if (!is_array($doc)) continue;
        $file = mtt_safe_file($docsDir, (string)($doc['stored_name'] ?? ''));
        if (!$file) continue;
        try { $txt = KnowledgeDocumentReader::extract($file, (string)($doc['file_type'] ?? '')); }
        catch (Throwable $e) { continue; }
        if ($txt === '') continue;
        $remaining = 60000 - $docChars;
        if ($remaining <= 0) break;
        $txt = mb_substr($txt, 0, $remaining, 'UTF-8');
        $docChars += mb_strlen($txt, 'UTF-8'); $docCount++;
        $parts[] = ['type' => 'text', 'text' => 'سند مرجع ' . (string)($doc['file_name'] ?? '') . ":\n" . $txt];
    }

    if (trim((string)($settings['site_topic'] ?? '')) === '' && trim((string)($settings['site_description'] ?? '')) === '' && trim((string)($profile['brand_name'] ?? '')) === '' && !$imageCount && !$docCount) {
        mtt_json(422, ['success' => false, 'message' => 'برای این کاربر اطلاعات کافی ثبت نشده است.']);
    }

    $prompt = "تو استراتژیست ارشد سئو و تیترنویس رسانه‌ای هستی. پیش از نوشتن، تمام قواعد تحریریه، سئو، دقت factual، تنوع، طول و ترجیحات ثبت‌شده را رعایت کن و از ابتدا فقط تیترهای منطبق بساز.\n\nاطلاعات کسب‌وکار:\n"
        . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        . "\n\nوظیفه: دقیقاً دو ایده محتوایی مستقل تولید کن. برای هر ایده فقط article_title و social_title برگردان. دو ایده باید از دو نیاز مخاطب و دو نیت جست‌وجوی متمایز باشند؛ جابه‌جایی واژه‌ها یا تغییر جمله به حالت پرسشی تنوع محسوب نمی‌شود. هر تیتر فارسی معیار، روان، کامل، روشن، خوش‌خوان و دارای زاویه مشخص باشد. تیتر مقاله باید موضوع و ارزش واقعی محتوا را روشن کند و طول آن باید حداکثر ۶۰ نویسه با احتساب فاصله‌ها و نشانه‌های نگارشی باشد؛ بازه مطلوب ۴۵ تا ۶۰ نویسه است، اما سقف ۶۰ نویسه قانون قطعی و غیرقابل‌تخطی است. هر تیتر را از ابتدا در همین محدوده بنویس؛ پیش از نهایی‌کردن، طول تک‌تک تیترهای مقاله را بررسی و هر تیتر بلندتر از ۶۰ نویسه را بازنویسی و کوتاه کن. تحت هیچ شرایطی تیتر مقاله بیشتر از ۶۰ نویسه تولید نکن. تیتر سوشال باید همان موضوع و وعده را با بیان مستقل، طبیعی، جذاب و رسانه‌ای منتقل کند؛ معمولاً کوتاه‌تر است اما طول ثابت ندارد و نباید با حذف هسته معنا ناقص شود.\n\nزاویه‌های مخاطب‌محور، خلاق، تصویری، خبری، آموزشی، پرسشی، مقایسه‌ای و روایت‌محور را متناسب با ظرفیت واقعی موضوع انتخاب کن؛ هیچ قالب یا نوع موضوعی را اجباری نکن و جزئیات ساختگی نساز.\n\nتیتر باید از عنوان خام، فهرست کلیدواژه‌ها، گزارش بی‌روح و معرفی کاتالوگی فراتر برود و حول نیاز مخاطب، انتخاب، کاربرد، مقایسه واقعی، پرسش پاسخ‌پذیر، راهکار یا نکته مستند شکل بگیرد. قالب پرسشی، خبری، آموزشی، مقایسه‌ای، راهکارمحور یا تصویری را آزادانه و متناسب با موضوع انتخاب کن؛ تعداد پرسش‌ها و نشانه‌های نگارشی را سهمیه‌بندی نکن. از کلیک‌بیت، اغراق، شعار تبلیغاتی، صفت بی‌پشتوانه و شروع‌های کلیشه‌ای دوری کن.\n\nهیچ ویژگی محصول، عملکرد، مزیت، جنس قطعه، ظرفیت، ابعاد، مقاومت، آب‌بندی، آمار، استاندارد، رتبه، ادعای علمی یا توصیه تخصصی را جعل نکن. تصاویر فقط برای شناخت بصری و تشخیص موارد واقعاً قابل مشاهده‌اند و اثبات‌کننده ویژگی فنی یا عملکرد نیستند. هر ادعای ضمنی باید با اطلاعات یا سند معتبر پشتیبانی شود. رابطه میان محصولات و کاربردها را بررسی کن؛ صرف حضور دو محصول در یک کسب‌وکار یا تصویر، دلیل مقایسه نیست. محصولات با کارکرد متفاوت را بدون نیاز مشترک و معیار واقعی کنار هم نگذار.\n\nدر موضوع‌های خرید عمده و تجاری، مخاطب و معیار تصمیم‌گیری را روشن کن؛ فقط وقتی مخاطب مانند فروشگاه، خریدار عمده یا تولیدکننده واقعاً با اطلاعات کسب‌وکار مرتبط است. از تکرار یک ساختار در هر دو تیتر پرهیز کن. نشانه‌های «؛» و «:» را ممنوع، محدود یا سهمیه‌بندی نکن؛ هرجا از نظر معنا و نگارش طبیعی و مفیدند آزادانه استفاده کن و آن‌ها را صرفاً برای رعایت محدودیت ساختگی حذف یا جایگزین نکن.\n\nخروجی فقط یک JSON معتبر با ساختار {\\\"ideas\\\":[{\\\"article_title\\\":\\\"...\\\",\\\"social_title\\\":\\\"...\\\"},{...},{...}]} باشد؛ دقیقاً دو عضو و فقط همین دو فیلد در هر عضو. هیچ عنوان ایده، توضیح، تحلیل یا متن اضافه‌ای تولید نکن.";
    $sharedTitleRules = require dirname(__DIR__) . '/user-management/title_rules.php';
    $prompt .= "\n\nقوانین مشترک و مرجع تیترنویسی؛ دقیقاً همان قوانین عملیات واقعی:\n" . $sharedTitleRules;

    $content = [['type' => 'text', 'text' => $prompt]];
    foreach ($parts as $part) $content[] = $part;
    $provider = new OpenAIProvider($apiKey, 'https://api.openai.com/v1', 115);
    $options = [
        'model' => $model,
        'response_format' => ['type' => 'json_object'],
        'max_completion_tokens' => 2000,
    ];
    if (preg_match('/^(gpt-6|gpt-5\\.6|o3)/', $model)) $options['reasoning_effort'] = 'medium';
    $result = $provider->generate([['role' => 'user', 'content' => $content]], $options);

    $decoded = json_decode((string)$result['content'], true);
    if (!is_array($decoded) || !isset($decoded['ideas']) || !is_array($decoded['ideas'])) {
        mtt_json(502, ['success' => false, 'model' => $model, 'message' => 'پاسخ مدل ساختار JSON مورد انتظار را نداشت.', 'raw' => mb_substr((string)$result['content'], 0, 1200, 'UTF-8')]);
    }
    $ideas = [];
    foreach (array_slice($decoded['ideas'], 0, 2) as $idea) {
        if (!is_array($idea)) continue;
        $article = trim((string)($idea['article_title'] ?? ''));
        $social = trim((string)($idea['social_title'] ?? ''));
        if ($article === '' || $social === '') continue;
        $ideas[] = [
            'topic' => trim((string)($idea['topic'] ?? '')),
            'article_title' => $article,
            'social_title' => $social,
        ];
    }
    if (count($ideas) !== 2) mtt_json(502, ['success' => false, 'model' => $model, 'message' => 'مدل دو ایده کامل و قابل نمایش تولید نکرد.']);
    $normalizedTitles = [];
    foreach ($ideas as $idea) {
        $normalizedTitles[] = preg_replace('/[\\s\\p{P}]+/u', '', mb_strtolower($idea['article_title'], 'UTF-8'));
    }
    if (count(array_unique($normalizedTitles)) !== 2 || mtt_has_similar_titles(array_column($ideas, 'article_title'))) {
        mtt_json(502, ['success' => false, 'model' => $model, 'message' => 'دو تیتر مقاله تکراری یا بیش‌ازحد شبیه یکدیگر هستند؛ مدل باید دو موضوع و تیتر واقعاً متفاوت تولید کند.']);
    }
    $normalizedSocialTitles = [];
    foreach ($ideas as $idea) {
        $normalizedSocialTitles[] = preg_replace('/[\\s\\p{P}]+/u', '', mb_strtolower($idea['social_title'], 'UTF-8'));
    }
    if (count(array_unique($normalizedSocialTitles)) !== 2 || mtt_has_similar_titles(array_column($ideas, 'social_title'))) {
        mtt_json(502, ['success' => false, 'model' => $model, 'message' => 'دو تیتر سوشال تکراری یا بیش‌ازحد شبیه یکدیگر هستند؛ مدل باید دو تیتر متفاوت تولید کند.']);
    }
    mtt_json(200, [
        'success' => true,
        'model' => $model,
        'returned_model' => (string)($result['model'] ?? $model),
        'ideas' => $ideas,
    ]);
} catch (Throwable $e) {
    error_log('[Model title test] ' . $model . ': ' . $e->getMessage());
    $message = $e->getMessage();
    if (preg_match('/OpenAI API error \\((\\d+)\\):/i', $message, $match)) {
        $message = 'خطای API ' . $match[1] . ': ' . preg_replace('/^.*?OpenAI API error \\(\\d+\\):\\s*/i', '', $message);
    }
    mtt_json(502, ['success' => false, 'model' => $model ?? '', 'message' => mb_substr($message, 0, 700, 'UTF-8')]);
}
