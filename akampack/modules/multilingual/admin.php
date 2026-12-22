<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/assets.php';
require_once dirname(__DIR__, 2) . '/app/authorization.php';
require_once dirname(__DIR__, 2) . '/app/security_audit.php';
require_once __DIR__ . '/translation_service.php';

$actor = cms_require_permission('translations.manage');
$pdo = cms_auth_db();
$error = '';
$notice = '';

$catalog = [
    'en' => ['url_prefix' => 'en', 'native_name' => 'English', 'english_name' => 'English', 'direction' => 'ltr'],
    'ar' => ['url_prefix' => 'ar', 'native_name' => 'العربية', 'english_name' => 'Arabic', 'direction' => 'rtl'],
    'de' => ['url_prefix' => 'de', 'native_name' => 'Deutsch', 'english_name' => 'German', 'direction' => 'ltr'],
    'fr' => ['url_prefix' => 'fr', 'native_name' => 'Français', 'english_name' => 'French', 'direction' => 'ltr'],
    'tr' => ['url_prefix' => 'tr', 'native_name' => 'Türkçe', 'english_name' => 'Turkish', 'direction' => 'ltr'],
    'es' => ['url_prefix' => 'es', 'native_name' => 'Español', 'english_name' => 'Spanish', 'direction' => 'ltr'],
    'it' => ['url_prefix' => 'it', 'native_name' => 'Italiano', 'english_name' => 'Italian', 'direction' => 'ltr'],
    'ru' => ['url_prefix' => 'ru', 'native_name' => 'Русский', 'english_name' => 'Russian', 'direction' => 'ltr'],
    'zh-CN' => ['url_prefix' => 'zh-cn', 'native_name' => '简体中文', 'english_name' => 'Chinese (Simplified)', 'direction' => 'ltr'],
    'ja' => ['url_prefix' => 'ja', 'native_name' => '日本語', 'english_name' => 'Japanese', 'direction' => 'ltr'],
    'ko' => ['url_prefix' => 'ko', 'native_name' => '한국어', 'english_name' => 'Korean', 'direction' => 'ltr'],
    'pt-BR' => ['url_prefix' => 'pt-br', 'native_name' => 'Português (Brasil)', 'english_name' => 'Portuguese (Brazil)', 'direction' => 'ltr'],
    'nl' => ['url_prefix' => 'nl', 'native_name' => 'Nederlands', 'english_name' => 'Dutch', 'direction' => 'ltr'],
    'hi' => ['url_prefix' => 'hi', 'native_name' => 'हिन्दी', 'english_name' => 'Hindi', 'direction' => 'ltr'],
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('settings_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    try {
        if (($_POST['action'] ?? '') !== 'save_languages') {
            http_response_code(400);
            exit('عملیات معتبر نیست.');
        }
        $selectedLocales = $_POST['target_locales'] ?? [];
        if (!is_array($selectedLocales) || count($selectedLocales) > 30) {
            throw new InvalidArgumentException('فهرست زبان‌های انتخاب‌شده معتبر نیست.');
        }
        $selected = [];
        foreach ($selectedLocales as $locale) {
            if (!is_string($locale) || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1) {
                throw new InvalidArgumentException('شناسه یکی از زبان‌های انتخاب‌شده معتبر نیست.');
            }
            $selected[$locale] = true;
        }
        $currentLanguages = cms_multilingual_languages($pdo);
        $currentByLocale = [];
        foreach ($currentLanguages as $language) {
            if (empty($language['is_source'])) $currentByLocale[(string) $language['locale']] = $language;
        }
        $allLocales = $catalog;
        foreach ($currentByLocale as $locale => $language) {
            if (!isset($allLocales[$locale])) {
                $allLocales[$locale] = [
                    'url_prefix' => (string) $language['url_prefix'],
                    'native_name' => (string) $language['native_name'],
                    'english_name' => (string) $language['english_name'],
                    'direction' => (string) $language['direction'],
                ];
            }
        }
        foreach (array_keys($selected) as $locale) {
            if (!isset($allLocales[$locale])) throw new InvalidArgumentException('یکی از زبان‌های انتخاب‌شده در فهرست مجاز نیست.');
        }
        $newlyEnabled = false;
        foreach ($allLocales as $locale => $defaults) {
            $current = $currentByLocale[$locale] ?? [];
            $enabled = isset($selected[$locale]);
            if (!$enabled && $current === []) continue;
            $languageInput = [
                'locale' => $locale,
                'url_prefix' => (string) ($current['url_prefix'] ?? $defaults['url_prefix']),
                'native_name' => (string) ($current['native_name'] ?? $defaults['native_name']),
                'english_name' => (string) ($current['english_name'] ?? $defaults['english_name']),
                'direction' => (string) ($current['direction'] ?? $defaults['direction']),
                'robots' => (string) ($current['robots'] ?? 'index,follow'),
                'enabled' => $enabled,
            ];
            if ($enabled && empty($current['is_enabled'])) $newlyEnabled = true;
            if ($current !== []
                && (bool) ($current['is_enabled'] ?? false) === $enabled
                && (string) ($current['url_prefix'] ?? '') === $languageInput['url_prefix']
                && (string) ($current['native_name'] ?? '') === $languageInput['native_name']
                && (string) ($current['english_name'] ?? '') === $languageInput['english_name']
                && (string) ($current['direction'] ?? '') === $languageInput['direction']
                && (string) ($current['robots'] ?? '') === $languageInput['robots']) {
                continue;
            }
            cms_multilingual_save_language($pdo, $languageInput);
        }
        if ($newlyEnabled) {
            require_once dirname(__DIR__, 2) . '/app/order_chatgpt_automation.php';
            $publishedIds = $pdo->query(
                "SELECT public_id FROM content_items
                 WHERE status = 'published'
                   AND TRIM(COALESCE(seo_title, '')) <> ''
                   AND TRIM(COALESCE(seo_description, '')) <> ''
                   AND TRIM(COALESCE(seo_keyword, '')) <> ''
                 ORDER BY id"
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($publishedIds as $contentId) {
                if (is_string($contentId)) cms_order_chatgpt_enqueue_content_event($pdo, $contentId);
            }
        }
        $notice = 'زبان‌های مقصد ذخیره شدند؛ ترجمه محتواهای آماده به‌صورت خودکار در صف مرکزی قرار می‌گیرد.';
        cms_security_audit_log('multilingual_target_languages_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Multilingual language update failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
        $error = 'ذخیره زبان‌های مقصد انجام نشد؛ گزارش خطای سرور را بررسی کنید.';
    }
}

$languages = cms_multilingual_languages($pdo);
$existingByLocale = [];
foreach ($languages as $language) $existingByLocale[(string) $language['locale']] = $language;
$options = [];
foreach ($catalog as $locale => $defaults) {
    $options[$locale] = array_merge($defaults, $existingByLocale[$locale] ?? [], ['locale' => $locale]);
}
foreach ($existingByLocale as $locale => $language) {
    if (!isset($options[$locale]) && empty($language['is_source'])) $options[$locale] = $language;
}

$adminUser = $actor;
$activeSection = 'module-multilingual';
$adminTitle = 'زبان‌های سایت';
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= cms_escape($adminTitle) ?></title>
    <link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
    <link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
    <link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin.css')) ?>">
    <link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/settings.css')) ?>">
</head>
<body>
<?php require dirname(__DIR__, 2) . '/admin/layout-start.php'; ?>
<main class="settings-page">
    <header>
        <p class="eyebrow">ماژول چندزبانه</p>
        <h1>زبان‌های سایت</h1>
        <p class="hint">فارسی زبان اصلی است. زبان‌های مقصد را انتخاب کن؛ پس از تکمیل اطلاعات سئو و انتشار هر محتوا، ترجمه آن‌ها به‌صورت خودکار برای ChatGPT سفارش می‌شود.</p>
    </header>
    <?php if ($error !== ''): ?><p class="notice error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
    <?php if ($notice !== ''): ?><p class="notice success" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
    <section class="panel">
        <h2>زبان‌های مقصد</h2>
        <form method="post" class="settings-form">
            <input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
            <input type="hidden" name="action" value="save_languages">
            <div class="fields">
                <?php foreach ($options as $language): if (!empty($language['is_source'])) continue; ?>
                    <label class="check">
                        <input type="checkbox" name="target_locales[]" value="<?= cms_escape((string) $language['locale']) ?>" <?= !empty($language['is_enabled']) ? 'checked' : '' ?>>
                        <span><?= cms_escape((string) $language['native_name']) ?> <small dir="ltr"><?= cms_escape((string) $language['locale']) ?></small></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <p class="hint">غیرفعال‌کردن زبان، خروجی عمومی آن را متوقف می‌کند؛ برای حذف دائمی داده‌های ترجمه باید از عملیات حذف مستقل استفاده شود.</p>
            <button type="submit">ذخیره زبان‌های انتخاب‌شده</button>
        </form>
    </section>
</main>
<?php require dirname(__DIR__, 2) . '/admin/layout-end.php'; ?>
</body>
</html>
