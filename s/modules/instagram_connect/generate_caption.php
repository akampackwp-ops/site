<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';
require_once dirname(__DIR__, 2) . '/modules/dashboard/services/AIProviderFactory.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

function ig_caption_json(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ig_extract_caption(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        foreach (['caption', 'text', 'content'] as $key) {
            if (isset($decoded[$key]) && is_string($decoded[$key])) {
                $raw = trim($decoded[$key]);
                break;
            }
        }
    }
    $raw = preg_replace('/^\s*```(?:json|text)?\s*|\s*```\s*$/u', '', $raw) ?? $raw;
    return trim($raw, " \t\n\r\0\x0B\"'");
}

function ig_caption_hashtags(string $caption): array
{
    preg_match_all('/#[^\\s#]+/u', $caption, $matches);
    return array_values(array_unique($matches[0] ?? []));
}

function ig_caption_normalize_hashtags(string $caption): string
{
    $tags = array_slice(ig_caption_hashtags($caption), 0, 6);
    $caption = preg_replace('/#[^\\s#]+/u', '', $caption) ?? $caption;
    $caption = trim(preg_replace('/[ \\t]{2,}/u', ' ', $caption) ?? $caption);
    return $caption . ($tags ? "\n\n" . implode(' ', $tags) : '');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    ig_caption_json(405, ['success' => false, 'message' => 'درخواست نامعتبر است.']);
}
$csrfToken = $_POST['_csrf_token'] ?? null;
if (!is_string($csrfToken) || !csrf_is_valid($csrfToken)) {
    ig_caption_json(403, ['success' => false, 'message' => 'نشست فرم منقضی شده؛ صفحه را تازه‌سازی کن.']);
}
if (!$pdo instanceof PDO) {
    ig_caption_json(500, ['success' => false, 'message' => 'دیتابیس در دسترس نیست.']);
}

auth_ensure_schema($pdo);
$currentUser = auth_current_user($pdo);
if (!$currentUser) {
    ig_caption_json(401, ['success' => false, 'message' => 'برای دسترسی وارد حساب کاربری شوید.']);
}
if (($currentUser['role'] ?? '') === 'admin') {
    ig_caption_json(403, ['success' => false, 'message' => 'این بخش فقط برای کاربران عادی در دسترس است.']);
}

try {
    // TEMPORARY TEST MODE: return a fixed sample caption without calling OpenAI.
    $testMode = true;
    if ($testMode) {
        $testTitle = trim((string)($_POST['article_title'] ?? 'مقاله آزمایشی'));
        $testUrl = trim((string)($_POST['article_url'] ?? ''));
        $caption = 'این یک پست آزمایشی از Kaveh AI است؛ متن واقعی یا تولیدشده با هوش مصنوعی نیست.' . PHP_EOL
            . $testTitle . PHP_EOL . PHP_EOL
            . 'مشاهده مقاله آزمایشی 👇' . PHP_EOL . $testUrl . PHP_EOL . PHP_EOL
            . '#پست_آزمایشی #تست_انتشار #SmartMarketingAI';
        ig_caption_json(200, ['success' => true, 'caption' => $caption, 'test_mode' => true]);
    }

    $siteUrl = rtrim(trim(tenant_setting_get($pdo, (int)$currentUser['id'], 'wp_site_url')), '/');
    if ($siteUrl === '') throw new RuntimeException('ابتدا اتصال وردپرس را تنظیم و ذخیره کن.');

    $siteKey = tenant_site_key($pdo, (int)$currentUser['id'], $siteUrl);
    $stmt = $pdo->prepare('SELECT site_topic, site_description, keywords, language, profile_details FROM wp_publishing_settings WHERE user_id = :user_id AND site_key = :site LIMIT 1');
    $stmt->execute(['user_id' => (int)$currentUser['id'], 'site' => $siteKey]);
    $settings = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$settings || trim((string)$settings['site_topic']) === '' || trim((string)$settings['site_description']) === '') {
        throw new RuntimeException('اول موضوع، توضیحات و کلیدواژه‌ها را در صفحه انتشار وردپرس ذخیره کن.');
    }

    $articleTitle = trim((string)($_POST['article_title'] ?? ''));
    $articleExcerpt = mb_substr(trim((string)($_POST['article_excerpt'] ?? '')), 0, 3000, 'UTF-8');
    $articleUrl = trim((string)($_POST['article_url'] ?? ''));
    if ($articleUrl !== '' && (!filter_var($articleUrl, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($articleUrl, PHP_URL_SCHEME)), ['http', 'https'], true))) {
        throw new RuntimeException('لینک مقاله معتبر نیست.');
    }

    $languageCode = trim((string)($settings['language'] ?? 'fa'));
    $languageNames = ['fa' => 'Persian', 'en' => 'English', 'ar' => 'Arabic', 'tr' => 'Turkish', 'de' => 'German', 'fr' => 'French', 'es' => 'Spanish', 'it' => 'Italian', 'ru' => 'Russian', 'zh' => 'Chinese', 'ja' => 'Japanese', 'pt' => 'Portuguese', 'hi' => 'Hindi'];
    $language = $languageNames[$languageCode] ?? ($languageCode !== '' && $languageCode !== 'other' ? $languageCode : 'Persian');
    $keywords = trim((string)($settings['keywords'] ?? ''));
    $topic = trim((string)$settings['site_topic']);
    $description = trim((string)$settings['site_description']);
    $nonce = bin2hex(random_bytes(5));
    $prompt = "Write one highly engaging, natural social-media caption in the specified language. Return plain text only.\n"
        . "Language: {$language}\nBusiness topic: {$topic}\nBusiness description: {$description}\nBusiness keywords: {$keywords}\nVariation seed: {$nonce}. Vary the hook and hashtags naturally.\n"
        . "SOURCE RULE: Write only about the exact WordPress article supplied below. The caption is a short teaser, not a second article. Do not change its subject or invent facts.\n"
        . "STYLE: sound like a warm, skilled human editor who teaches something useful. The first line must work as a strong social headline/hook that makes the reader want to continue: use a relevant question, a verified news angle, a surprising useful fact, a concrete problem/solution, a comparison, a warning, or an intriguing detail withheld for the next sentence. Create a truthful curiosity gap, not an empty teaser. Avoid plain topic announcements, robotic phrases, generic openings, exaggerated promises and repeated templates. Vary the hook style between posts; do not make every opening a question. The rest of the caption must satisfy the curiosity raised by the hook and stay faithful to the supplied article. Never invent breaking news, discoveries, first-time claims, statistics, rankings, or outcomes.\n"
        . "LENGTH: aim for 35-55 words before hashtags, normally 1-3 short sentences. Keep it concise and easy to scan.\n"
        . "LINK: add one short CTA such as \"ادامه مقاله را بخوانید 👇\" and put the exact article URL on the next line.\n"
        . "HASHTAGS: use 3-6 unique, relevant hashtags. Vary the number and selection; combine article-specific tags with the website field. Put hashtags together at the end after the URL. Maximum 950 characters total. Do not invent claims or guarantees.\n";
    if ($articleTitle !== '') {
        $prompt .= "EXACT WORDPRESS ARTICLE TITLE: {$articleTitle}\n";
        if ($articleExcerpt !== '') $prompt .= "ARTICLE CONTENT EXCERPT (use as the only subject source): {$articleExcerpt}\n";
    }
    if ($articleTitle !== '' && $articleUrl !== '') {
        $prompt .= "Place a short CTA on its own line, then this exact article URL on the very next line, and place the 3-6 hashtags after the URL: {$articleUrl}";
    }

    $profileDetails = json_decode((string)($settings['profile_details'] ?? '{}'), true);
    if (!is_array($profileDetails)) $profileDetails = [];
    $profileLines = [];
    foreach (['brand_name'=>'Exact brand name','target_audience'=>'Target audience','content_tone'=>'Brand tone','writing_style'=>'Writing style','content_depth'=>'Technical depth','content_format'=>'Content structure','brand_voice'=>'Brand voice and point of view','marketing_intensity'=>'Marketing intensity','content_preferences'=>'Writing preferences','content_avoid'=>'Avoid in content'] as $field=>$label) {
        $value = trim((string)($profileDetails[$field] ?? ''));
        if ($value !== '') $profileLines[] = $label . ': ' . $value;
    }
    foreach (['fact_uncertainty'=>'How to handle uncertain information','statistics_sources'=>'Statistics and sources','general_knowledge'=>'Adding related general information','repetition'=>'Repeated content','unsupported_claims'=>'Unsupported promotional claims','competitor_compare'=>'Competitor comparisons','sales_cta'=>'Direct purchase calls to action','technical_terms'=>'Technical terminology','brand_frequency'=>'Brand name frequency','product_claims'=>'Unverified product claims','other_brands'=>'Mentioning other brands','marketing_language'=>'Exaggerated marketing language','political_content'=>'Political content','religious_content'=>'Religious content','medical_content'=>'Medical and health content','legal_financial_content'=>'Legal and financial content','controversial_content'=>'Controversial topics','offtopic_content'=>'Topics outside the website\'s scope','image_text'=>'Text on images','image_logo'=>'Brand logo in images','product_visual_accuracy'=>'Accuracy of product appearance','people_in_images'=>'People in images','illustration_style'=>'Cartoon and fantasy imagery','image_watermark'=>'Image watermarks','reference_image_use'=>'Use of product reference images','external_competitor_links'=>'Links to competitor websites','internal_links'=>'Internal linking','foreign_sources'=>'Foreign-language sources','citations'=>'Citations and references','keyword_density'=>'Keyword usage','headings'=>'Heading structure','faq_section'=>'FAQ section','external_urls'=>'Inventing or guessing URLs','confidential_data'=>'Confidential and personal information','brand_promises'=>'Guarantees and service promises','language_mixing'=>'English words in Persian text','emoji_usage'=>'Emoji usage'] as $field=>$label) {
        $value = trim((string)($profileDetails[$field] ?? ''));
        if ($value !== '') $profileLines[] = $label . ': ' . $value;
    }
    if ($profileLines) $prompt .= "\nBUSINESS PROFILE AND STYLE PREFERENCES:\n" . implode("\n", $profileLines) . "\nFollow the selected profile rules for this caption wherever relevant. Treat them as preferences, never as factual evidence, and never let them override factual accuracy, privacy, safety, or the prohibition on fabricated claims and sources.\n";

    $router = AIProviderFactory::createRouter(['timeout' => 90, 'max_retries' => 1]);
    $options = ['max_completion_tokens' => 2500];
    $result = $router->generate([['role' => 'user', 'content' => $prompt]], $options);
    $caption = ig_extract_caption((string)($result['content'] ?? ''));

    $tagCount = count(ig_caption_hashtags($caption));
    if ($caption === '' || mb_strlen($caption, 'UTF-8') < 25 || $tagCount < 3) {
        $retryPrompt = $prompt . "\nReturn a complete concise caption now. It must contain 3-6 unique relevant hashtags, a short CTA, and the exact URL on the next line.";
        $result = $router->generate([['role' => 'user', 'content' => $retryPrompt]], [
            'max_completion_tokens' => 1800,
        ]);
        $raw = (string)($result['content'] ?? '');
        $caption = ig_extract_caption($raw);
        if ($caption === '' || mb_strlen($caption, 'UTF-8') < 25 || count(ig_caption_hashtags($caption)) < 3) {
            error_log('[Instagram caption generation] Incomplete caption after retry. Provider=' . ($result['provider'] ?? 'unknown') . '; model=' . ($result['model'] ?? 'unknown') . '; raw=' . mb_substr($raw, 0, 500, 'UTF-8'));
            throw new RuntimeException('کپشن کوتاه با حداقل ۳ هشتگ مرتبط تولید نشد؛ انتشار اینستاگرام متوقف شد.');
        }
    }

    $caption = ig_caption_normalize_hashtags($caption);
    if (mb_strlen($caption, 'UTF-8') > 1100) {
        throw new RuntimeException('کپشن تولیدشده از حد کوتاه تعیین‌شده طولانی‌تر است؛ انتشار اینستاگرام متوقف شد.');
    }
    if ($articleTitle !== '' && $articleUrl !== '' && strpos($caption, $articleUrl) === false) {
        $tags = ig_caption_hashtags($caption);
        $body = preg_replace('/#[^\\s#]+/u', '', $caption) ?? $caption;
        $caption = trim($body) . "\nمشاهده ادامه مقاله 👇\n" . $articleUrl . ($tags ? "\n\n" . implode(' ', array_slice($tags, 0, 6)) : '');
    }
    if (mb_strlen($caption, 'UTF-8') > 1100) throw new RuntimeException('کپشن به‌همراه لینک مقاله از حد کوتاه تعیین‌شده طولانی‌تر است؛ انتشار متوقف شد.');
    ig_caption_json(200, ['success' => true, 'caption' => $caption]);
} catch (Throwable $e) {
    error_log('[Instagram caption generation] ' . $e->getMessage());
    if (strpos($e->getMessage(), 'AI_CONNECTION_UNAVAILABLE:') === 0) {
        ig_caption_json(503, ['success' => false, 'message' => 'در حال حاضر اتصال هوش مصنوعی برقرار نیست. کپشنی تولید نشد؛ چند دقیقه دیگر دوباره تلاش کنید.']);
    }
    ig_caption_json(422, ['success' => false, 'message' => $e->getMessage()]);
}
