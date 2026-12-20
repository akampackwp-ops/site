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
if (!$currentUser) ig_caption_json(401, ['success' => false, 'message' => 'برای دسترسی وارد حساب کاربری شوید.']);
if (($currentUser['role'] ?? '') === 'admin') ig_caption_json(403, ['success' => false, 'message' => 'این بخش فقط برای کاربران عادی در دسترس است.']);

try {
    $siteUrl = rtrim(trim(tenant_setting_get($pdo, (int)$currentUser['id'], 'wp_site_url')), '/');
    if ($siteUrl === '') throw new RuntimeException('ابتدا اتصال وردپرس را تنظیم و ذخیره کن.');

    $siteKey = tenant_site_key($pdo, (int)$currentUser['id'], $siteUrl);
    $stmt = $pdo->prepare('SELECT site_topic, site_description, keywords, language FROM wp_publishing_settings WHERE user_id = :user_id AND site_key = :site LIMIT 1');
    $stmt->execute(['user_id' => (int)$currentUser['id'], 'site' => $siteKey]);
    $settings = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$settings || trim((string)$settings['site_topic']) === '' || trim((string)$settings['site_description']) === '') {
        throw new RuntimeException('اول موضوع، توضیحات و کلیدواژه‌ها را در صفحه انتشار وردپرس ذخیره کن.');
    }

    $language = trim((string)($settings['language'] ?? 'fa'));
    $keywords = trim((string)($settings['keywords'] ?? ''));
    $topic = trim((string)$settings['site_topic']);
    $description = trim((string)$settings['site_description']);
    $nonce = bin2hex(random_bytes(5));
    $prompt = "Write one publish-ready Instagram caption in the business language specified below. Return the caption as plain text only, not JSON, not a title, and no explanation.\n"
        . "Language: {$language}\nBusiness topic: {$topic}\nBusiness description: {$description}\nKeywords: {$keywords}\n"
        . "Requirements: the first line must be a compelling social headline/hook that creates a truthful curiosity gap and gives a concrete reason to read on. Choose a suitable angle from a relevant question, verified update/news, surprising useful fact, problem/solution, comparison, warning, or intriguing detail. Do not merely announce the topic. The caption must then answer or develop the curiosity raised by its opening and remain grounded in the supplied article/business facts. Vary hook styles; do not make every opening a question or repeat one template. No fake urgency, misleading clickbait, invented discoveries, first-time claims, statistics, rankings, or unsupported outcomes. Add natural short paragraphs, a relevant call to action, and 5-8 genuinely relevant hashtags. Maximum 1800 characters. Do not invent claims, facts, prices, or guarantees. Avoid generic filler and vary the angle and structure for this generation. Variation token: {$nonce}.";

    $router = AIProviderFactory::createRouter(['timeout' => 90, 'max_retries' => 1]);
    $options = ['max_completion_tokens' => 2500];
    $result = $router->generate([['role' => 'user', 'content' => $prompt]], $options);
    $caption = ig_extract_caption((string)($result['content'] ?? ''));

    // A second attempt with a larger output budget handles occasional empty/truncated model responses.
    if ($caption === '' || mb_strlen($caption, 'UTF-8') < 25) {
        $retryPrompt = $prompt . "\nReturn a complete caption now. Do not return an empty response.";
        $result = $router->generate([['role' => 'user', 'content' => $retryPrompt]], [
            'max_completion_tokens' => 3500,
        ]);
        $raw = (string)($result['content'] ?? '');
        $caption = ig_extract_caption($raw);
        if ($caption === '' || mb_strlen($caption, 'UTF-8') < 25) {
            error_log('[Instagram caption generation] Empty/short output after retry. Provider=' . ($result['provider'] ?? 'unknown') . '; model=' . ($result['model'] ?? 'unknown') . '; raw=' . mb_substr($raw, 0, 500, 'UTF-8'));
            throw new RuntimeException('مدل دوبار پاسخ کامل نداد. از تنظیمات هوش مصنوعی، معتبر بودن کلید API و مدل‌های اولویت‌بندی‌شده را در تنظیمات مدیریت بررسی کن.');
        }
    }

    if (mb_strlen($caption, 'UTF-8') > 2200) $caption = mb_substr($caption, 0, 2180, 'UTF-8');
    ig_caption_json(200, ['success' => true, 'caption' => $caption]);
} catch (Throwable $e) {
    error_log('[Instagram caption generation] ' . $e->getMessage());
    if (strpos($e->getMessage(), 'AI_CONNECTION_UNAVAILABLE:') === 0) {
        ig_caption_json(503, ['success' => false, 'message' => 'در حال حاضر اتصال هوش مصنوعی برقرار نیست. کپشنی تولید نشد؛ چند دقیقه دیگر دوباره تلاش کنید.']);
    }
    ig_caption_json(422, ['success' => false, 'message' => $e->getMessage()]);
}
