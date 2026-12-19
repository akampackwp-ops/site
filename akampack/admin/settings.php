<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/site_maintenance.php';
require_once dirname(__DIR__) . '/app/module_manager.php';
require_once dirname(__DIR__) . '/app/openai.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('settings.manage');
$pdo = cms_auth_db();
$publishedPages = cms_settings_repository_published_pages($pdo);
$error = '';
$notice = '';
$maintenanceError = '';
$maintenanceNotice = '';
$maintenanceDetails = [];
$maintenanceSummary = null;
$moduleState = cms_module_state_read();
$multilingualActive = (($moduleState['multilingual']['status'] ?? '') === 'active');
$multilingualUpdateRequired = false;
if ($multilingualActive) {
    try { $multilingualManifest = cms_module_manifest('multilingual'); $multilingualUpdateRequired = (string) ($moduleState['multilingual']['version'] ?? '') !== (string) ($multilingualManifest['version'] ?? ''); }
    catch (Throwable $manifestError) { $multilingualUpdateRequired = true; }
}
$multilingualLanguages = [];
$languageListService = $GLOBALS['cms_module_services']['multilingual.translation.languages'] ?? null;
$languageSaveService = $GLOBALS['cms_module_services']['multilingual.translation.save_language'] ?? null;
$multilingualCatalog = [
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
$multilingualOptions = [];
if ($multilingualActive && is_callable($languageListService)) {
    try {
        $multilingualLanguages = $languageListService($pdo);
        $existingByLocale = [];
        foreach ($multilingualLanguages as $language) $existingByLocale[(string) $language['locale']] = $language;
        foreach ($multilingualCatalog as $locale => $defaults) {
            $multilingualOptions[$locale] = array_merge($defaults, $existingByLocale[$locale] ?? [], ['locale' => $locale]);
        }
        foreach ($existingByLocale as $locale => $language) {
            if (!isset($multilingualOptions[$locale]) && empty($language['is_source'])) $multilingualOptions[$locale] = $language;
        }
    } catch (Throwable $languageError) {
        error_log('Multilingual settings read failed: ' . get_class($languageError));
    }
}

if (isset($_GET['download'])) {
    $name = is_string($_GET['download']) ? $_GET['download'] : '';
    if (preg_match('/\\Abackup-[0-9]{8}-[0-9]{6}-[a-f0-9]{32}\\.zip\\z/D', $name) !== 1) {
        http_response_code(404);
        exit('فایل پشتیبان پیدا نشد.');
    }
    $directory = cms_maintenance_backup_directory();
    $path = $directory . DIRECTORY_SEPARATOR . $name;
    if (is_link($path) || !is_file($path) || realpath($path) === false || dirname(realpath($path)) !== $directory) {
        http_response_code(404);
        exit('فایل پشتیبان پیدا نشد.');
    }
    cms_security_audit_log('backup_download_requested', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    header('Content-Type: application/zip');
    header('Content-Length: ' . (string) filesize($path));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('settings_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : 'save';
    if ($action === 'save_openai') {
        try {
            $config = cms_openai_config_read();
            $key = $_POST['openai_api_key'] ?? '';
            if (!is_string($key) || strlen($key) > 4096) throw new InvalidArgumentException('کلید OpenAI معتبر نیست.');
            $keyChanged = trim($key) !== '';
            if ($keyChanged) $config['api_key'] = cms_github_encrypt_token(trim($key));
            $model = is_string($_POST['openai_model'] ?? null) ? $_POST['openai_model'] : '';
            if (!isset(cms_openai_models()[$model])) throw new InvalidArgumentException('مدل انتخاب‌شده معتبر نیست.');
            $modelChanged = $model !== (string)($config['model'] ?? 'gpt-6-luna');
            $config['model'] = $model;
            if ($keyChanged || $modelChanged) { $config['tested_at'] = null; $config['enabled'] = false; }
            else $config['enabled'] = ($_POST['openai_enabled'] ?? '') === '1';
            if ($config['enabled'] && (empty($config['api_key']) || empty($config['tested_at']))) throw new InvalidArgumentException('برای فعال‌کردن OpenAI ابتدا کلید را ذخیره و اتصال را آزمایش کن.');
            cms_openai_config_write($config);
            $notice = ($keyChanged || $modelChanged) ? 'کلید یا مدل تغییر کرد؛ برای امنیت، OpenAI موقتاً خاموش شد. اتصال را دوباره آزمایش کن و سپس فعالش کن.' : 'تنظیمات OpenAI ذخیره شد.';
            cms_security_audit_log('openai_settings_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) { $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'ذخیره تنظیمات OpenAI انجام نشد.'; }
    } elseif ($action === 'test_openai') {
        try {
            $result = cms_openai_test_connection();
            $notice = 'اتصال OpenAI با مدل ' . $result['model'] . ' با موفقیت آزمایش شد.';
            cms_security_audit_log('openai_connection_tested', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) { $error = $exception->getMessage(); }
    } elseif ($action === 'save_multilingual_languages') {
        try {
            if (!$multilingualActive || !is_callable($languageListService) || !is_callable($languageSaveService)) {
                throw new RuntimeException('ماژول چندزبانه فعال یا آماده نیست.');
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
            $currentLanguages = $languageListService($pdo);
            $currentByLocale = [];
            foreach ($currentLanguages as $language) {
                if (empty($language['is_source'])) $currentByLocale[(string) $language['locale']] = $language;
            }
            $allLocales = $multilingualCatalog;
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
                $languageSaveService($pdo, $languageInput);
            }
            if ($newlyEnabled) {
                require_once dirname(__DIR__) . '/app/order_chatgpt_automation.php';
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
            error_log('Multilingual settings update failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
            $error = 'ذخیره زبان‌های مقصد انجام نشد؛ گزارش خطای سرور را بررسی کنید.';
        }
    } elseif (in_array($action, ['create_backup', 'optimize_database', 'purge_revisions'], true)) {
        try {
            if (function_exists('set_time_limit')) { @set_time_limit(0); }
            if ($action === 'purge_revisions') {
                if (($_POST['confirm'] ?? '') !== 'yes' || ($_POST['backup_confirm'] ?? '') !== 'yes'
                    || ($_POST['confirmation'] ?? '') !== 'پاکسازی نسخه‌ها') {
                    throw new InvalidArgumentException('برای پاکسازی، وجود بکاپ، دو تیک تأیید و عبارت «پاکسازی نسخه‌ها» لازم است.');
                }
                if (cms_maintenance_backup_list() === []) {
                    throw new InvalidArgumentException('ابتدا یک بکاپ کامل بساز؛ بدون وجود بکاپ، پاکسازی تاریخچه مجاز نیست.');
                }
            }
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
                throw new RuntimeException('Maintenance permission was revoked.');
            }
            $pdo->commit();
            if ($action === 'create_backup') {
                $maintenanceDetails = [cms_maintenance_backup_create($pdo)];
                $maintenanceNotice = 'بکاپ کامل با موفقیت ساخته شد.';
                cms_security_audit_log('full_site_backup_created', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } elseif ($action === 'optimize_database') {
                $maintenanceDetails = cms_maintenance_database_optimize($pdo);
                $maintenanceNotice = 'بررسی و بهینه‌سازی جدول‌های دیتابیس به پایان رسید. هیچ ردیفی حذف نشده است.';
                cms_security_audit_log('database_tables_optimized', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } else {
                $maintenanceSummary = cms_maintenance_purge_all_revisions($pdo, (int) $actor['id']);
                $maintenanceNotice = 'عملیات پاکسازی نسخه‌های محتوا به پایان رسید.';
                cms_security_audit_log('content_revision_history_purged', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            }
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $maintenanceError = $exception->getMessage();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('CMS maintenance operation failed: ' . $exception->getMessage());
            $maintenanceError = 'عملیات انجام نشد یا کامل نشد. جزئیات فنی در گزارش خطای سرور ثبت شده است.';
        }
    } else {
        try {
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
                throw new RuntimeException('Settings-management permission was revoked.');
            }
            $settings = cms_settings_repository_update($pdo, $_POST, (int) $actor['id']);
            $pdo->commit();
            cms_security_audit_log('site_settings_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            $notice = 'تنظیمات سایت ذخیره شد.';
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $error = $exception->getMessage();
            $submitted = array_intersect_key($_POST, array_flip(['site_name', 'site_tagline', 'homepage_page_id', 'blog_homepage_page_id']));
            $submitted = array_filter($submitted, static fn (mixed $value): bool => is_string($value));
            $settings = array_merge(cms_settings_repository_get($pdo), $submitted);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('CMS site settings update failed: ' . $exception->getCode());
            $error = 'ذخیره تنظیمات انجام نشد. دوباره تلاش کنید.';
            $settings = cms_settings_repository_get($pdo);
        }
    }
} else {
    $settings = cms_settings_repository_get($pdo);
}
if (!isset($settings) || !is_array($settings)) {
    $settings = cms_settings_repository_get($pdo);
}
$backups = cms_maintenance_backup_list();
$openaiConfig = cms_openai_config_read();
$openaiUsage = cms_openai_usage_summary();
$formatBytes = static function (int $bytes): string {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $size = max(0, $bytes);
    $unit = 0;
    while ($size >= 1024 && $unit < count($units) - 1) {
        $size /= 1024;
        $unit++;
    }
    return number_format($size, $unit === 0 ? 0 : 2) . ' ' . $units[$unit];
};

if (($settings['updated_at'] ?? null) === null) {
    $initialConfig = require dirname(__DIR__) . '/config.php';
    if (is_array($initialConfig) && is_string($initialConfig['site_name'] ?? null)) {
        $settings['site_name'] = $initialConfig['site_name'];
    }
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>تنظیمات سایت</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/settings.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/maintenance.css')) ?>">
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'settings'; $adminTitle = 'تنظیمات'; require __DIR__ . '/layout-start.php'; ?>
<main class="settings-page">
<header><div><p class="eyebrow">پیکربندی عمومی</p><h1>تنظیمات سایت</h1></div></header>
<?php if ($error !== ''): ?><p class="notice error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="notice success" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
<section class="panel" style="margin-bottom:20px">
<h2>اتصال OpenAI API</h2>
<p class="hint">این اتصال مستقل از اشتراک ChatGPT است و هزینه مصرف API جداگانه محاسبه می‌شود. کلید فقط در فضای خصوصی سرور و به‌صورت رمزنگاری‌شده نگهداری می‌شود.</p>
<form method="post" class="settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_openai">
<div class="fields">
<label>کلید API جدید (برای حفظ کلید فعلی خالی بگذار)
<input type="password" name="openai_api_key" dir="ltr" autocomplete="new-password" maxlength="4096" placeholder="<?= empty($openaiConfig['api_key']) ? 'کلید OpenAI' : 'کلید ذخیره شده است؛ برای جایگزینی وارد کن' ?>"></label>
<label>مدل اجرا
<select name="openai_model">
<?php foreach (cms_openai_models() as $modelId => $modelLabel): ?>
<option value="<?= cms_escape($modelId) ?>" <?= ($openaiConfig['model'] ?? 'gpt-6-luna') === $modelId ? 'selected' : '' ?>><?= cms_escape($modelLabel) ?> · <?= cms_escape($modelId) ?></option>
<?php endforeach; ?>
</select></label>
</div>
<label class="check-row"><input type="checkbox" name="openai_enabled" value="1" <?= !empty($openaiConfig['enabled']) ? 'checked' : '' ?>> اجازه استفاده از OpenAI در حالت خودکار GitHub</label>
<p class="hint"><?= !empty($openaiConfig['api_key']) ? 'کلید API ذخیره شده است.' : 'هنوز کلیدی ذخیره نشده است.' ?> <?= !empty($openaiConfig['tested_at']) ? 'آخرین آزمایش موفق: ' . cms_escape((string)$openaiConfig['tested_at']) : 'اتصال هنوز آزمایش نشده است.' ?></p>
<div class="actions"><button type="submit">ذخیره تنظیمات OpenAI</button></div>
</form>
<form method="post" class="actions">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="test_openai">
<button type="submit" class="secondary-button" <?= empty($openaiConfig['api_key']) ? 'disabled' : '' ?>>تست اتصال API</button>
</form>
<div class="hint">مصرف ثبت‌شده: <?= (int)$openaiUsage['requests'] ?> درخواست · ورودی <?= number_format((int)$openaiUsage['input_tokens']) ?> توکن · خروجی <?= number_format((int)$openaiUsage['output_tokens']) ?> توکن · هزینه تخمینی <?= number_format((float)$openaiUsage['estimated_usd'], 6) ?> دلار</div>
<p class="hint">هزینه بر اساس توکن‌های گزارش‌شده و نرخ استاندارد مدل محاسبه می‌شود؛ صورتحساب نهایی را در داشبورد OpenAI بررسی کن.</p>
</section>
<form method="post" class="panel settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save">
<section>
<h2>هویت سایت</h2>
<p class="hint">این اطلاعات برای معرفی سایت و تنظیمات عمومی استفاده می‌شوند.</p>
<div class="fields">
<label>نام سایت<input name="site_name" maxlength="160" value="<?= cms_escape((string) $settings['site_name']) ?>" required></label>
<label>شعار یا توضیح کوتاه<input name="site_tagline" maxlength="240" value="<?= cms_escape((string) $settings['site_tagline']) ?>"></label>
</div>
</section>

<section>
<h2>صفحات ورودی سایت</h2>
<p class="hint">مشخص کن بازدیدکننده هنگام ورود به دامنه و بخش بلاگ چه برگه‌ای را ببیند. فقط برگه‌های منتشرشده قابل انتخاب هستند.</p>
<div class="fields">
<label>برگه صفحه اصلی دامنه
<select name="homepage_page_id">
<option value="">نمایش پیش‌فرض سایت</option>
<?php foreach ($publishedPages as $page): ?>
<option value="<?= (int) $page['id'] ?>" <?= (string) ($settings['homepage_page_id'] ?? '') === (string) $page['id'] ? 'selected' : '' ?>><?= cms_escape((string) $page['title']) ?></option>
<?php endforeach; ?>
</select>
</label>
<label>برگه صفحه اصلی بلاگ
<select name="blog_homepage_page_id">
<option value="">نمایش فهرست پیش‌فرض بلاگ</option>
<?php foreach ($publishedPages as $page): ?>
<option value="<?= (int) $page['id'] ?>" <?= (string) ($settings['blog_homepage_page_id'] ?? '') === (string) $page['id'] ? 'selected' : '' ?>><?= cms_escape((string) $page['title']) ?></option>
<?php endforeach; ?>
</select>
</label>
</div>
<?php if ($publishedPages === []): ?><p class="hint">هنوز برگه منتشرشده‌ای برای انتخاب وجود ندارد. ابتدا یک برگه را منتشر کن.</p><?php endif; ?>
</section>

<footer><span class="hint">اطلاعات حساس مانند رمز عبور یا کلیدهای API در این بخش ذخیره نمی‌شوند.</span><button type="submit">ذخیره تنظیمات</button></footer>
</form>
<?php if ($multilingualActive): ?>
<section class="panel" id="multilingual">
<h2>زبان‌های سایت</h2>
<p class="hint">فارسی زبان اصلی است. زبان‌های مقصد را انتخاب کن؛ پس از تکمیل اطلاعات سئو و انتشار هر محتوا، ترجمه آن‌ها به‌صورت خودکار برای ChatGPT سفارش می‌شود.</p>
<?php if ($multilingualUpdateRequired): ?><p class="notice warning">نسخه جدید ماژول چندزبانه شامل به‌روزرسانی ساختار ذخیره hash فراداده محتوا است. ابتدا از بخش <a href="<?= cms_escape(CMS_BASE_PATH . '/admin/modules.php') ?>">ماژول‌ها</a> ماژول چندزبانه را یک‌بار به‌روزرسانی کن؛ تا آن زمان Worker سفارش ترجمه را در انتظار نگه می‌دارد.</p><?php endif; ?>
<?php if ($multilingualLanguages === []): ?>
<p class="hint">فهرست زبان‌های مقصد در دسترس نیست. ابتدا ماژول چندزبانه را به‌روزرسانی کن.</p>
<?php else: ?>
<form method="post" class="settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_multilingual_languages">
<div class="fields">
<?php foreach ($multilingualOptions as $language): if (!empty($language['is_source'])) continue; ?>
<label class="check">
<input type="checkbox" name="target_locales[]" value="<?= cms_escape((string) $language['locale']) ?>" <?= !empty($language['is_enabled']) ? 'checked' : '' ?>>
<span><?= cms_escape((string) $language['native_name']) ?> <small dir="ltr"><?= cms_escape((string) $language['locale']) ?></small></span>
</label>
<?php endforeach; ?>
</div>
<p class="hint">غیرفعال‌کردن زبان، خروجی عمومی آن را متوقف می‌کند؛ برای حذف دائمی داده‌های ترجمه باید از عملیات حذف مستقل استفاده شود.</p>
<button type="submit">ذخیره زبان‌های انتخاب‌شده</button>
</form>
<?php endif; ?>
</section>
<?php endif; ?>
</main>
<main id="maintenance" class="maintenance-page settings-maintenance">
<header><div><p class="eyebrow">ابزارهای مدیریتی</p><h2>پشتیبان‌گیری و نگهداری</h2><p class="hint">امکانات حفاظتی و بهینه‌سازی سایت در همین صفحه تنظیمات.</p></div></header>
<?php if ($maintenanceError !== ''): ?><p class="notice error" role="alert"><?= cms_escape($maintenanceError) ?></p><?php endif; ?>
<?php if ($maintenanceNotice !== ''): ?><p class="notice success" role="status"><?= cms_escape($maintenanceNotice) ?></p><?php endif; ?>
<section class="maintenance-panel"><div><h2>پشتیبان‌گیری کامل سایت</h2><p>فایل‌های سایت، فضای خصوصی و دیتابیس در یک فایل ZIP قرار می‌گیرند. فایل پیکربندی هم داخل بسته است؛ بکاپ را محرمانه نگه دار.</p>
<?php if (!class_exists(ZipArchive::class)): ?><p class="maintenance-warning">افزونه ZIP در PHP فعال نیست؛ برای ساخت بکاپ باید ZipArchive را در php.ini فعال کنی.</p><?php endif; ?></div>
<form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="create_backup"><button type="submit" <?= class_exists(ZipArchive::class) ? '' : 'disabled' ?>>ساخت بکاپ کامل</button></form>
<?php if ($backups !== []): ?><div class="backup-list"><h3>بکاپ‌های موجود</h3><?php foreach ($backups as $backup): ?><div class="backup-row"><div><strong><?= cms_escape($backup['name']) ?></strong><small><?= cms_escape(gmdate('Y-m-d H:i:s', strtotime($backup['modified']))) ?> UTC · <?= cms_escape($formatBytes((int) $backup['size'])) ?></small></div><a href="?download=<?= rawurlencode($backup['name']) ?>">دریافت فایل</a></div><?php endforeach; ?></div><?php else: ?><p class="hint">هنوز بکاپی ساخته نشده است.</p><?php endif; ?></section>
<section class="maintenance-panel"><div><h2>بهینه‌سازی دیتابیس</h2><p>جدول‌ها بررسی و در صورت پشتیبانی بهینه می‌شوند؛ هیچ ردیف یا جدولی حذف نمی‌شود. بهتر است پیش از اجرا بکاپ بگیری.</p></div><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="optimize_database"><button type="submit">بررسی و بهینه‌سازی جدول‌ها</button></form>
<?php if ($maintenanceDetails !== [] && $maintenanceSummary === null): ?><div class="maintenance-results"><h3>نتیجه عملیات</h3><?php foreach ($maintenanceDetails as $item): ?><?php if (isset($item['name'])): ?><p>فایل بکاپ: <strong><?= cms_escape((string) $item['name']) ?></strong> · حجم <?= cms_escape($formatBytes((int) $item['size'])) ?></p><?php else: ?><p><strong><?= cms_escape((string) ($item['table'] ?? '')) ?></strong> — <?= cms_escape((string) ($item['status'] ?? '')) ?> — <?= cms_escape((string) ($item['message'] ?? '')) ?></p><?php endif; ?><?php endforeach; ?></div><?php endif; ?></section>
<section class="maintenance-panel danger-panel"><div><h2>حذف تاریخچه نسخه‌های برگه‌ها و نوشته‌ها</h2><p>فقط نسخه‌های قدیمی حذف می‌شوند؛ فایل JSON جاری و محتوای منتشرشده باقی می‌ماند. بکاپ‌های کامل ZIP حذف نمی‌شوند.</p></div><form method="post" class="danger-form"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="purge_revisions"><label class="confirm-check"><input type="checkbox" name="backup_confirm" value="yes" required> بکاپ کامل ساخته‌ام و در فهرست بالا موجود است.</label><label class="confirm-check"><input type="checkbox" name="confirm" value="yes" required> از حذف دائمی تاریخچه نسخه‌ها مطمئنم.</label><label>عبارت «پاکسازی نسخه‌ها» را وارد کن<input name="confirmation" autocomplete="off" required></label><button type="submit" class="danger-button">حذف همه نسخه‌های قدیمی</button></form>
<?php if (is_array($maintenanceSummary)): ?><div class="maintenance-results"><h3>گزارش پاکسازی</h3><p>محتواهای پردازش‌شده: <?= (int) $maintenanceSummary['processed'] ?></p><p>فایل‌های حذف‌شده: <?= (int) $maintenanceSummary['deleted_files'] ?></p><p>فضای آزادشده: <?= cms_escape($formatBytes((int) $maintenanceSummary['deleted_bytes'])) ?></p><p>موارد قفل‌شده: <?= (int) $maintenanceSummary['skipped'] ?></p><p>موارد باقی‌مانده: <?= (int) $maintenanceSummary['remaining'] ?></p><?php foreach ($maintenanceSummary['errors'] as $item): ?><p class="result-error">شناسه محتوا <?= (int) $item['title'] ?>: <?= cms_escape((string) $item['message']) ?></p><?php endforeach; ?></div><?php endif; ?></section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
