<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';
require_once __DIR__ . '/services/ArticlePublisher.php';
require_once __DIR__ . '/services/TopicPlanner.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

if (!$pdo instanceof PDO) {
    publish_json(500, ['success' => false, 'message' => 'دیتابیس در دسترس نیست.']);
}
auth_ensure_schema($pdo);
$currentUser = auth_current_user($pdo);
if (!$currentUser) {
    publish_json(401, ['success' => false, 'message' => 'برای انتشار وارد حساب کاربری شوید.']);
}

function publish_json(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    publish_json(405, ['success' => false, 'message' => 'درخواست نامعتبر است.']);
}
if (!csrf_is_valid(isset($_POST['csrf_token']) ? (string)$_POST['csrf_token'] : null)) {
    publish_json(403, ['success' => false, 'message' => 'نشست فرم منقضی شده است؛ صفحه را تازه‌سازی کنید.']);
}
 $planner = null;
 $plannedTitle = null;
try {
    $topic = trim((string)($_POST['site_topic'] ?? ''));
    $description = trim((string)($_POST['site_description'] ?? ''));
    $keywordText = trim((string)($_POST['keywords'] ?? ''));
    $languageCodes = ['fa' => 'Persian', 'en' => 'English', 'ar' => 'Arabic', 'tr' => 'Turkish', 'de' => 'German', 'fr' => 'French', 'es' => 'Spanish', 'it' => 'Italian', 'ru' => 'Russian', 'zh' => 'Chinese', 'ja' => 'Japanese', 'pt' => 'Portuguese', 'hi' => 'Hindi'];
    $languageCode = (string)($_POST['language'] ?? 'fa');
    $language = $languageCode === 'other' ? trim((string)($_POST['language_custom'] ?? '')) : ($languageCodes[$languageCode] ?? 'Persian');
    if ($language === '') $language = 'Persian';
    if (mb_strlen($language, 'UTF-8') > 80) $language = mb_substr($language, 0, 80, 'UTF-8');
    $keywords = $keywordText === '' ? [] : preg_split('/[,،]+/u', $keywordText);
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('دیتابیس در دسترس نیست؛ برای ذخیره صف موضوعات، ابتدا اتصال MySQL را برقرار کنید.');
    }
    if (($currentUser['role'] ?? '') === 'admin') publish_json(403, ['success' => false, 'message' => 'این بخش فقط برای کاربران عادی در دسترس است.']);
    $siteUrl = rtrim(trim(tenant_setting_get($pdo, (int)$currentUser['id'], 'wp_site_url')), '/');
    if ($siteUrl === '') {
        throw new RuntimeException('آدرس سایت وردپرس را در بخش «اتصال به وردپرس» وارد و ذخیره کنید.');
    }
    $profileDetails = [];
    $profileStmt = $pdo->prepare('SELECT profile_details FROM wp_publishing_settings WHERE user_id = :uid AND site_key = :site LIMIT 1');
    $profileStmt->execute(['uid' => (int)$currentUser['id'], 'site' => tenant_site_key($pdo, (int)$currentUser['id'], $siteUrl)]);
    $savedProfile = $profileStmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($savedProfile)) {
        $decodedProfile = json_decode((string)($savedProfile['profile_details'] ?? '{}'), true);
        if (is_array($decodedProfile)) $profileDetails = $decodedProfile;
    }

    // Keep a versioned snapshot of the structured business profile.
    // This is local bookkeeping only; it does not call an AI provider.
    try {
        $profileProcessing = KnowledgeProcessingStore::begin(
            $pdo,
            (int)$currentUser['id'],
            tenant_site_key($pdo, (int)$currentUser['id'], $siteUrl),
            'business_profile_snapshot',
            $profileDetails,
            'business-profile-snapshot-v1',
            'local-normalizer',
            ['source' => 'wp_publishing_settings.profile_details']
        );
        if ($profileProcessing['status'] === 'started') {
            KnowledgeProcessingStore::complete($pdo, (int)$profileProcessing['run_id'], ['profile' => $profileDetails]);
        } elseif ($profileProcessing['status'] === 'cached' && is_array($profileProcessing['result']['profile'] ?? null)) {
            $profileDetails = $profileProcessing['result']['profile'];
        }
    } catch (Throwable $profileCacheError) {
        error_log('[Business profile processing cache] ' . $profileCacheError->getMessage());
        // Cache failure must never block the existing publishing/test flow.
    }

    // TEMPORARY: publish only a sample article/image. No OpenAI or image-generation API calls.
    // Keep enabled until the user explicitly approves restoring live AI generation.
    $testMode = true;
    if ($testMode) {
        $testPublisher = new ArticlePublisher(true, (int)$currentUser['id']);
        $testResult = $testPublisher->publishTest();
        publish_json(200, $testResult);
    }

    // Allow localhost for local integration testing. Public Instagram links require a public domain.

    // User-provided document uploads have been retired; only saved structured profile details are used.
    $profileLabels = ['brand_name'=>'نام دقیق برند یا شرکت','target_audience'=>'مخاطب اصلی محتوا','content_tone'=>'لحن برند','writing_style'=>'سبک نگارش','content_depth'=>'سطح تخصص و عمق محتوا','content_format'=>'روش ارائه مطالب','brand_voice'=>'زاویه دید و صدای برند','marketing_intensity'=>'میزان تبلیغاتی بودن','image_style'=>'سبک تصاویر','fact_uncertainty'=>'نحوه بیان اطلاعات نامطمئن','statistics_sources'=>'استفاده از آمار و ارقام','competitor_compare'=>'مقایسه با محصولات و برندهای رقیب','sales_cta'=>'دعوت مستقیم به خرید یا ثبت سفارش','other_brands'=>'ذکر نام برندهای دیگر','offtopic_content'=>'موضوعات خارج از حوزه فعالیت سایت','product_visual_accuracy'=>'تطابق ظاهری محصول در تصویر','people_in_images'=>'حضور انسان در تصاویر','faq_section'=>'بخش پرسش‌های متداول','language_mixing'=>'واژه‌های انگلیسی در متن فارسی','emoji_usage'=>'استفاده از ایموجی','content_preferences'=>'دستورالعمل‌های اختصاصی','content_avoid'=>'موارد و عبارت‌های ممنوع'];
    $profileLines = [];
    foreach ($profileLabels as $field=>$label) {
        $value = trim((string)($profileDetails[$field] ?? ''));
        if ($value !== '') $profileLines[] = $label . ': ' . $value;
    }
    $externalLinkSites = $profileDetails['external_link_sites'] ?? [];
    if (is_array($externalLinkSites) && $externalLinkSites) {
        $externalLinkSites = array_values(array_filter($externalLinkSites, static function ($site) {
            return is_string($site) && filter_var($site, FILTER_VALIDATE_URL)
                && in_array(strtolower((string)parse_url($site, PHP_URL_SCHEME)), ['http', 'https'], true);
        }));
        if ($externalLinkSites) {
            $profileLines[] = 'وب‌سایت‌های پیشنهادی کاربر برای لینک‌دهی خارجی: ' . implode('، ', $externalLinkSites);
            $profileLines[] = 'پیش از درج لینک خارجی، ابتدا وب‌سایت‌های پیشنهادی بالا را بررسی کن؛ فقط در صورتی به آن‌ها لینک بده که صفحه‌ای واقعی، قابل دسترسی و مستقیماً مرتبط با موضوع همان بخش پیدا شود. URL یا مسیر صفحه را حدس نزن و لینک ساختگی نساز. اگر صفحه مرتبط و قابل تأیید پیدا نشد، از آن وب‌سایت لینک نده.';
        }
    }
    $knowledgeContext = $profileLines ? "اطلاعات تکمیلی کسب‌وکار و ترجیحات اختصاصی:\n" . implode("\n", $profileLines) : '';

    $planner = new TopicPlanner($pdo, $siteUrl, (int)$currentUser['id']);
    $publisher = new ArticlePublisher(false, (int)$currentUser['id']);
    $result = null;
    $skippedDuplicates = [];

    // If a queued topic overlaps existing content, permanently skip it and
    // try the next queued topic instead of making the user retry manually.
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $plannedTitle = $planner->reserveNext($topic, $description, $keywords ?: [], $language);
        try {
            $result = $publisher->publish($topic, $description, $keywords ?: [], $plannedTitle, $language, $knowledgeContext);
            $planner->finish($plannedTitle, true, (int)($result['post_id'] ?? 0));
            break;
        } catch (Throwable $publishError) {
            if (strpos($publishError->getMessage(), 'DUPLICATE_CONTENT:') === 0) {
                $reason = trim(substr($publishError->getMessage(), strlen('DUPLICATE_CONTENT:')));
                $planner->skipDuplicate($plannedTitle, $reason);
                $skippedDuplicates[] = $plannedTitle;
                $plannedTitle = null;
                continue;
            }
            $planner->finish($plannedTitle, false, null, $publishError->getMessage());
            throw $publishError;
        }
    }

    if (!is_array($result)) {
        throw new RuntimeException('پس از بررسی ۵ موضوع، محتوای کاملاً متمایزی پیدا نشد؛ برای جلوگیری از انتشار تکراری، انتشار متوقف شد.');
    }
    $result['planned_topic'] = $plannedTitle;
    $result['skipped_duplicate_topics'] = $skippedDuplicates;
    $result['topic_queue'] = 'موضوع منتشرشده ذخیره شد؛ موضوعات تکراری از صف کنار گذاشته می‌شوند.';
    publish_json(200, $result);
} catch (InvalidArgumentException $e) {
    if ($planner instanceof TopicPlanner && is_string($plannedTitle) && $plannedTitle !== '') $planner->finish($plannedTitle, false, null, $e->getMessage());
    publish_json(422, ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    if ($planner instanceof TopicPlanner && is_string($plannedTitle) && $plannedTitle !== '') {
        try { $planner->finish($plannedTitle, false, null, $e->getMessage()); } catch (Throwable $ignored) {}
    }
    $errorId = bin2hex(random_bytes(8));
    error_log('[WordPress publishing][' . $errorId . '] ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    if (strpos($e->getMessage(), 'AI_CONNECTION_UNAVAILABLE:') === 0) {
        publish_json(503, ['success' => false, 'message' => 'در حال حاضر اتصال هوش مصنوعی برقرار نیست. هیچ مقاله‌ای منتشر نشد؛ چند دقیقه دیگر دوباره تلاش کنید.', 'error_id' => $errorId]);
    }
    publish_json(500, ['success' => false, 'message' => 'انتشار انجام نشد. برای پیگیری، شناسه خطا را به پشتیبانی ارائه کنید.', 'error_id' => $errorId]);
}
