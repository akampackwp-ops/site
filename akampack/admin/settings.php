<?php
declare(strict_types=1);

// Buffer all output so AJAX responses remain valid JSON even if a PHP warning occurs.
ob_start();

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/system_status.php';
require_once dirname(__DIR__) . '/app/version.php';
require_once dirname(__DIR__) . '/app/system_updates.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/site_maintenance.php';
require_once dirname(__DIR__) . '/app/module_manager.php';
require_once dirname(__DIR__) . '/app/integrations.php';
require_once dirname(__DIR__) . '/app/openai.php';
require_once dirname(__DIR__) . '/app/social.php';
require_once dirname(__DIR__) . '/app/social_publisher.php';
require_once dirname(__DIR__) . '/cloudflare/settings.php';

$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

if ($isAjax) {
    register_shutdown_function(static function (): void {
        $lastError = error_get_last();
        if (!is_array($lastError) || !in_array($lastError['type'] ?? 0, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return;
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        error_log('CMS settings AJAX fatal error: ' . (string) ($lastError['message'] ?? 'unknown')
            . ' at ' . (string) ($lastError['file'] ?? 'unknown') . ':' . (string) ($lastError['line'] ?? 0));
        if (headers_sent()) return;
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(
            ['ok' => false, 'message' => 'خطای داخلی PHP هنگام پردازش تنظیمات رخ داد؛ جزئیات در گزارش خطای سرور ثبت شده است.'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    });
}

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('settings.manage');
header('Cache-Control: no-store, private, max-age=0, must-revalidate');
header('Pragma: no-cache');
try {
    cms_modules_sync();
} catch (Throwable $exception) {
    error_log('CMS module synchronization before admin page failed: ' . get_class($exception));
}
$googleReportsAvailable = cms_integration_is_available('google_reports');
if ($googleReportsAvailable) {
    $googleReportsRoot = dirname(__DIR__) . '/modules/google_reports';
    foreach (['lib.php', 'google.php'] as $googleFile) {
        $googlePath = $googleReportsRoot . DIRECTORY_SEPARATOR . $googleFile;
        if (is_link($googlePath) || !is_file($googlePath)) { $googleReportsAvailable = false; break; }
        require_once $googlePath;
    }
    if ($googleReportsAvailable) {
        try { google_reports_storage_bootstrap(); }
        catch (Throwable $exception) {
            $googleReportsAvailable = false;
            error_log('Google Reports connection integration could not load: ' . get_class($exception));
        }
    }
}
$googleReportsConfig = [];
if ($googleReportsAvailable) {
    try { $googleReportsConfig = google_reports_config(); }
    catch (Throwable $exception) { error_log('Google Reports connection settings could not be read: ' . get_class($exception)); }
}
$contentStudioInstalled = cms_integration_module_package_present('content_studio');
$contentStudioAvailable = cms_integration_is_available('content_studio');
$contentStudioDestinationConfig = [];
if ($contentStudioAvailable) {
    $contentStudioLib = dirname(__DIR__) . '/modules/content_studio/lib.php';
    if (is_link($contentStudioLib) || !is_file($contentStudioLib)) $contentStudioAvailable = false;
    else {
        try {
            require_once $contentStudioLib;
            $contentStudioDestinationConfig = content_studio_social_destination_config();
        } catch (Throwable $exception) {
            $contentStudioAvailable = false;
            error_log('Content Studio destination connection integration could not load: ' . get_class($exception));
        }
    }
}
$pdo = cms_auth_db();
$systemStatus = cms_system_status($pdo);
$publishedPages = cms_settings_repository_published_pages($pdo);
$error = is_string($_SESSION['github_connection_error'] ?? null) ? (string)$_SESSION['github_connection_error'] : '';
$notice = is_string($_SESSION['google_reports_notice'] ?? null) ? (string)$_SESSION['google_reports_notice'] : '';
$socialProducerTokenOnce = is_string($_SESSION['social_producer_token_once'] ?? null) ? (string)$_SESSION['social_producer_token_once'] : '';
unset($_SESSION['social_producer_token_once']);
$githubNotice = is_string($_SESSION['github_connection_notice'] ?? null) ? (string)$_SESSION['github_connection_notice'] : '';
$updateNotice = is_string($_SESSION['update_notice'] ?? null) ? (string) $_SESSION['update_notice'] : '';
$updateError = is_string($_SESSION['update_error'] ?? null) ? (string) $_SESSION['update_error'] : '';
unset($_SESSION['update_notice'], $_SESSION['update_error']);
if ($notice === '' && $githubNotice !== '') $notice = $githubNotice;
unset($_SESSION['google_reports_notice'], $_SESSION['github_connection_notice'], $_SESSION['github_connection_error']);
$maintenanceError = '';
$maintenanceNotice = '';
$maintenanceDetails = [];
$maintenanceSummary = null;
$modulePurgeResult = null;
if (isset($_GET['download_update'])) {
    $versionId = is_string($_GET['download_update']) ? $_GET['download_update'] : '';
    $updatePath = cms_update_release_download_path($versionId);
    if ($updatePath === null) { http_response_code(404); exit('بسته نسخه پیدا نشد.'); }
    header('Content-Type: application/zip');
    header('Content-Length: ' . (string) filesize($updatePath));
    header('Content-Disposition: attachment; filename="update-' . $versionId . '.zip"');
    header('X-Content-Type-Options: nosniff');
    readfile($updatePath);
    exit;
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
        if ($isAjax) cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : 'save';
    $ajaxStatus = 500;
    if (in_array($action, ['create_update_release', 'import_update_release'], true)) {
        try {
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
                throw new RuntimeException('Update permission was revoked.');
            }
            $pdo->commit();
            if (function_exists('set_time_limit')) @set_time_limit(0);
            if ($action === 'create_update_release') {
                $versionName = is_string($_POST['version_name'] ?? null) ? $_POST['version_name'] : '';
                $release = cms_update_release_create($versionName);
                $_SESSION['update_notice'] = 'نسخه جدید ساخته شد؛ بسته ZIP آماده دریافت است.';
                cms_security_audit_log('system_update_release_created', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=updates', true, 303);
                exit;
            }
            $upload = $_FILES['update_package'] ?? null;
            if (($_POST['confirm_update'] ?? '') !== 'yes') throw new InvalidArgumentException('برای درون‌ریزی نسخه تأیید لازم است.');
            if (!is_array($upload) || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
                throw new InvalidArgumentException('فایل ZIP نسخه جدید انتخاب نشده یا بارگذاری آن کامل نیست.');
            }
            $imported = cms_update_package_import($upload['tmp_name']);
            $_SESSION['update_notice'] = 'نسخه «' . $imported['version_name'] . '» با موفقیت نصب شد؛ ' . $imported['files_updated'] . ' فایل بروزرسانی و ' . $imported['files_deleted'] . ' فایل حذف شد.';
            cms_security_audit_log('system_update_package_imported', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=updates', true, 303);
            exit;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Kaveh system update failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
            $_SESSION['update_error'] = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'عملیات بروزرسانی انجام نشد؛ کدهای قبلی تا حد امکان بازیابی شدند. گزارش سرور را بررسی کن.';
            header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=updates', true, 303);
            exit;
        }
    }
    if ($action === 'rotate_social_producer_token') {
        try {
            if ($contentStudioInstalled) throw new RuntimeException('کلید دریافت صف فقط روی سایت آنلاینِ مقصد ساخته می‌شود.');
            cms_social_storage_bootstrap();
            $socialProducerTokenOnce = cms_social_producer_token_rotate((int)$actor['id']);
            $_SESSION['social_producer_token_once'] = $socialProducerTokenOnce;
            cms_security_audit_log('social_producer_token_rotated', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: '.CMS_BASE_PATH.'/admin/settings.php?tab=connections', true, 303);
            exit;
        } catch (Throwable $exception) {
            $error = 'ساخت کلید دریافت صف برای سایت مقصد انجام نشد.';
            error_log('Social producer token rotation failed: ' . get_class($exception));
        }
    } elseif ($action === 'save_social_destination') {
        try {
            if (!$contentStudioAvailable || !function_exists('content_studio_social_destination_save')) throw new RuntimeException('ماژول مرکز عملیات محلی فعال نیست.');
            cms_social_storage_bootstrap();
            $contentStudioDestinationConfig = content_studio_social_destination_save($_POST);
            $notice = 'اتصال مرکز عملیات به سایت مقصد ذخیره شد؛ ارسال پست‌ها از این پس به صف سایت آنلاین تحویل می‌شود.';
            cms_security_audit_log('social_destination_connection_updated', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'ذخیره اتصال سایت مقصد انجام نشد.';
            $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500;
            error_log('Social destination connection save failed: ' . get_class($exception));
        }
    } elseif ($action === 'disconnect_social_destination') {
        try {
            if (!$contentStudioAvailable || !function_exists('content_studio_social_destination_disconnect')) throw new RuntimeException('ماژول مرکز عملیات محلی فعال نیست.');
            if (($_POST['confirm_disconnect'] ?? '') !== 'yes') throw new InvalidArgumentException('برای قطع اتصال سایت مقصد، تأیید صریح لازم است.');
            content_studio_social_destination_disconnect();
            $contentStudioDestinationConfig = [];
            $notice = 'اتصال مرکز عملیات به سایت آنلاین حذف شد؛ تحویل پست‌ها تا اتصال مجدد متوقف می‌شود.';
            cms_security_audit_log('social_destination_connection_removed', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'قطع اتصال سایت مقصد انجام نشد.';
            $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500;
        }
    } elseif ($action === 'test_social_destination') {
        try {
            if (!$contentStudioAvailable || !function_exists('content_studio_social_destination_test')) throw new RuntimeException('ماژول مرکز عملیات محلی فعال نیست.');
            $test = content_studio_social_destination_test();
            $notice = 'اتصال به سایت آنلاین تأیید شد و شبکه‌های انتخاب‌شده در مقصد فعال هستند.';
            cms_security_audit_log('social_destination_connection_tested', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : ($exception->getMessage() !== '' ? $exception->getMessage() : 'آزمایش اتصال سایت مقصد انجام نشد.');
            $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500;
            error_log('Social destination connection test failed: ' . get_class($exception));
        }
    } elseif (in_array($action, ['save_social_connections', 'refresh_instagram_accounts'], true)) {
        try {
            if ($contentStudioInstalled) throw new RuntimeException('اتصال حساب‌های اجتماعی فقط روی سایت آنلاینِ مقصد مدیریت می‌شود.');
            cms_social_storage_bootstrap();
            $disconnectPlatform = is_string($_POST['disconnect_platform'] ?? null) ? $_POST['disconnect_platform'] : '';
            if ($action === 'save_social_connections' && $disconnectPlatform !== '') {
                $disconnectConfirmations = $_POST['confirm_disconnect_platform'] ?? [];
                if (!is_array($disconnectConfirmations) || ($disconnectConfirmations[$disconnectPlatform] ?? '') !== 'yes') throw new InvalidArgumentException('برای قطع اتصال این شبکه، تأیید همان شبکه را فعال کن.');
                cms_social_connection_disconnect($disconnectPlatform);
                $notice = 'اطلاعات اتصال ' . (cms_social_platforms()[$disconnectPlatform]['label'] ?? 'شبکه انتخاب‌شده') . ' حذف شد.';
                cms_security_audit_log('social_platform_connection_removed', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } elseif ($action === 'save_social_connections' && isset($_POST['test_platform'])) {
                $platform = is_string($_POST['test_platform']) ? $_POST['test_platform'] : '';
                cms_social_test_connection($platform);
                $notice = 'پیام آزمایشی با موفقیت ارسال شد؛ دریافت آن را در کانال بررسی کنید.';
                cms_security_audit_log('social_connection_tested', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } elseif ($action === 'save_social_connections') {
                $channels = $_POST['channels'] ?? [];
                if (!is_array($channels)) throw new InvalidArgumentException('تنظیمات شبکه‌ها معتبر نیست.');
                cms_social_connections_save($channels);
                $notice = 'تنظیمات اتصال شبکه‌های اجتماعی در فضای مستقل هسته ذخیره شد.';
                cms_security_audit_log('social_connections_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } else {
                $accounts = cms_social_refresh_instagram_accounts();
                $notice = 'حساب‌های فعال اینستاگرام دریافت شد: ' . count($accounts) . ' حساب.';
                cms_security_audit_log('social_instagram_accounts_refreshed', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            }
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'عملیات اتصال شبکه‌های اجتماعی انجام نشد.';
            $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500;
            error_log('Social connection settings action failed: ' . get_class($exception));
        }
    } elseif ($action === 'save_languages') {
        try {
            $moduleState = cms_module_state_read();
            if (($moduleState['multilingual']['status'] ?? null) !== 'active') {
                if ($isAjax) cms_admin_json_response(false, 'ماژول چندزبانه فعال نیست.', 404);
                http_response_code(404);
                exit('ماژول چندزبانه فعال نیست.');
            }
            cms_require_permission('settings.manage');
            require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
            $selectedLocales = $_POST['target_locales'] ?? [];
            if (!is_array($selectedLocales) || count($selectedLocales) > 6) throw new InvalidArgumentException('فهرست زبان‌های انتخاب‌شده معتبر نیست.');
            $catalog = [
                'zh-CN' => ['url_prefix' => 'zh-cn', 'native_name' => '简体中文', 'english_name' => 'Chinese (Simplified)', 'direction' => 'ltr'],
                'ar' => ['url_prefix' => 'ar', 'native_name' => 'العربية', 'english_name' => 'Arabic', 'direction' => 'rtl'],
                'fr' => ['url_prefix' => 'fr', 'native_name' => 'Français', 'english_name' => 'French', 'direction' => 'ltr'],
                'en' => ['url_prefix' => 'en', 'native_name' => 'English', 'english_name' => 'English', 'direction' => 'ltr'],
                'ru' => ['url_prefix' => 'ru', 'native_name' => 'Русский', 'english_name' => 'Russian', 'direction' => 'ltr'],
                'tr' => ['url_prefix' => 'tr', 'native_name' => 'Türkçe', 'english_name' => 'Turkish', 'direction' => 'ltr'],
            ];
            $selected = [];
            foreach ($selectedLocales as $locale) {
                if (!is_string($locale) || !isset($catalog[$locale])) throw new InvalidArgumentException('یکی از زبان‌های انتخاب‌شده معتبر نیست.');
                $selected[$locale] = true;
            }
            $currentByLocale = [];
            foreach (cms_multilingual_languages($pdo) as $language) {
                if (empty($language['is_source'])) $currentByLocale[(string) $language['locale']] = $language;
            }
            $newlyEnabled = false;
            foreach ($catalog as $locale => $defaults) {
                $current = $currentByLocale[$locale] ?? [];
                $enabled = isset($selected[$locale]);
                $input = [
                    'locale' => $locale,
                    'url_prefix' => (string) ($current['url_prefix'] ?? $defaults['url_prefix']),
                    'native_name' => (string) ($current['native_name'] ?? $defaults['native_name']),
                    'english_name' => (string) ($current['english_name'] ?? $defaults['english_name']),
                    'direction' => (string) ($current['direction'] ?? $defaults['direction']),
                    'robots' => (string) ($current['robots'] ?? 'index,follow'),
                    'enabled' => $enabled,
                ];
                if ($enabled && empty($current['is_enabled'])) $newlyEnabled = true;
                if ($current !== [] && (bool) ($current['is_enabled'] ?? false) === $enabled) continue;
                cms_multilingual_save_language($pdo, $input);
            }
            // Preserve legacy translation data while disabling unsupported language outputs.
            foreach ($currentByLocale as $locale => $current) {
                if (isset($catalog[$locale]) || empty($current['is_enabled'])) continue;
                cms_multilingual_save_language($pdo, [
                    'locale' => $locale,
                    'url_prefix' => (string) $current['url_prefix'],
                    'native_name' => (string) $current['native_name'],
                    'english_name' => (string) $current['english_name'],
                    'direction' => (string) $current['direction'],
                    'robots' => (string) ($current['robots'] ?? 'index,follow'),
                    'enabled' => false,
                ]);
            }
            if ($newlyEnabled) {
                require_once dirname(__DIR__) . '/app/order_chatgpt_automation.php';
                $ids = $pdo->query("SELECT public_id FROM content_items WHERE status = 'published' AND TRIM(COALESCE(seo_title, '')) <> '' AND TRIM(COALESCE(seo_description, '')) <> '' AND TRIM(COALESCE(seo_keyword, '')) <> '' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($ids as $contentId) if (is_string($contentId)) cms_order_chatgpt_enqueue_content_event($pdo, $contentId);
            }
            $notice = 'زبان‌های انتخاب‌شده ذخیره شدند.';
            cms_security_audit_log('multilingual_target_languages_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
            $ajaxStatus = 422;
        } catch (Throwable $exception) {
            error_log('Multilingual language update failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
            $error = 'ذخیره زبان‌ها انجام نشد؛ گزارش خطای سرور را بررسی کنید.';
            $ajaxStatus = 500;
        }
    } elseif ($action === 'save_translation_robots') {
        try {
            $moduleState = cms_module_state_read();
            if (($moduleState['multilingual']['status'] ?? null) !== 'active') {
                if ($isAjax) cms_admin_json_response(false, 'ماژول چندزبانه فعال نیست.', 404);
                http_response_code(404);
                exit('ماژول چندزبانه فعال نیست.');
            }
            require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
            $sourceId = $_POST['source_content_id'] ?? null;
            $locale = $_POST['locale'] ?? null;
            $robots = $_POST['robots'] ?? '';
            if (!is_string($sourceId) || !is_string($locale) || !is_string($robots)) {
                throw new InvalidArgumentException('اطلاعات تنظیم Robots ترجمه معتبر نیست.');
            }
            cms_multilingual_save_entry_robots($pdo, $sourceId, $locale, $robots === '' ? null : $robots);
            $notice = 'تنظیم Robots ترجمه ذخیره شد و خروجی عمومی و نقشه سایت بروزرسانی شدند.';
            cms_security_audit_log('multilingual_translation_robots_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
            $ajaxStatus = 422;
        } catch (Throwable $exception) {
            error_log('Multilingual translation robots update failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
            $error = 'ذخیره تنظیم Robots ترجمه انجام نشد.';
            $ajaxStatus = 500;
        }
    } elseif ($action === 'save_cloudflare') {
        try {
            cms_cloudflare_settings_save($_POST);
            $cloudflareConfig = cms_cloudflare_settings_read();
            $cloudflareStatus = cms_cloudflare_connection_status(
                (string) $cloudflareConfig['worker_url'],
                (string) $cloudflareConfig['telegram_gateway_key']
            );
            cms_cloudflare_connection_status_store($cloudflareStatus);
            $notice = $cloudflareStatus['connected']
                ? 'تنظیمات ذخیره شد و اتصال Cloudflare تأیید و وضعیت آن ثبت شد.'
                : 'تنظیمات ذخیره شد؛ نتیجه آزمایش: ' . $cloudflareStatus['message'];
            cms_security_audit_log('cloudflare_connections_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'ذخیره تنظیمات Cloudflare انجام نشد.';
            $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500;
            error_log('Cloudflare connection settings save failed: ' . get_class($exception));
        }
    } elseif ($action === 'disconnect_cloudflare') {
        try {
            if (($_POST['confirm_disconnect'] ?? '') !== 'yes') throw new InvalidArgumentException('برای قطع اتصال Cloudflare، تأیید صریح لازم است.');
            cms_cloudflare_settings_disconnect();
            $cloudflareStatus = ['connected' => false, 'reachable' => false, 'message' => 'اتصال Cloudflare قطع شد و کلید Gateway از این نصب حذف شد.'];
            cms_cloudflare_connection_status_store($cloudflareStatus);
            $notice = 'اتصال Cloudflare قطع شد؛ برای استفاده دوباره باید آدرس Worker و کلید Gateway را وارد کنی.';
            cms_security_audit_log('cloudflare_connection_removed', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'قطع اتصال Cloudflare انجام نشد.';
            $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500;
            error_log('Cloudflare connection removal failed: ' . get_class($exception));
        }
    } elseif ($action === 'test_cloudflare') {
        try {
            $cloudflareConfig = cms_cloudflare_settings_read();
            $cloudflareGatewayKey = (string) $cloudflareConfig['telegram_gateway_key'];
            $cloudflareStatus = cms_cloudflare_connection_status(
                (string) $cloudflareConfig['worker_url'],
                $cloudflareGatewayKey
            );
            cms_cloudflare_connection_status_store($cloudflareStatus);
            $notice = $cloudflareStatus['connected']
                ? 'اتصال Cloudflare تأیید شد و نتیجه برای مراجعات بعدی ذخیره شد.'
                : 'بررسی اتصال انجام شد: ' . $cloudflareStatus['message'];
            cms_security_audit_log('cloudflare_connection_tested', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) {
            $cloudflareStatus = ['connected' => false, 'reachable' => false, 'message' => 'خواندن تنظیمات یا بررسی اتصال Cloudflare ناموفق بود.'];
            $error = $cloudflareStatus['message'];
            $ajaxStatus = 500;
            error_log('Cloudflare connection test failed: ' . get_class($exception));
        }
    } elseif ($action === 'save_openai') {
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
        } catch (Throwable $exception) { $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'ذخیره تنظیمات OpenAI انجام نشد.'; $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500; }
    } elseif ($action === 'disconnect_openai') {
        try {
            if (($_POST['confirm_disconnect'] ?? '') !== 'yes') throw new InvalidArgumentException('برای قطع اتصال OpenAI، تأیید صریح لازم است.');
            cms_openai_disconnect();
            $notice = 'کلید OpenAI از این نصب حذف شد و استفاده از API غیرفعال شد.';
            cms_security_audit_log('openai_connection_removed', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'قطع اتصال OpenAI انجام نشد.';
            $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500;
        }
    } elseif ($action === 'test_openai') {
        try {
            $result = cms_openai_test_connection();
            $notice = 'اتصال OpenAI با مدل ' . $result['model'] . ' با موفقیت آزمایش شد.';
            cms_security_audit_log('openai_connection_tested', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (Throwable $exception) { $error = $exception->getMessage(); $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500; }
    } elseif (in_array($action, ['create_backup', 'optimize_database', 'purge_revisions', 'purge_module_data'], true)) {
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
            } elseif ($action === 'purge_module_data') {
                if (($_POST['confirm'] ?? '') !== 'yes') {
                    throw new InvalidArgumentException('تأیید حذف اطلاعات ماژول دریافت نشد.');
                }
                $purgeSlug = is_string($_POST['module_slug'] ?? null) ? $_POST['module_slug'] : '';
                if (!cms_module_slug_valid($purgeSlug)) {
                    throw new InvalidArgumentException('ماژول انتخاب‌شده معتبر نیست.');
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
            } elseif ($action === 'purge_module_data') {
                $modulePurgeResult = cms_module_purge_data($pdo, $purgeSlug);
                $maintenanceNotice = 'اطلاعات ماژول «' . $modulePurgeResult['module'] . '» پاک شد؛ پوشه کد باقی ماند و ماژول فعال است.';
                cms_security_audit_log('module_data_purged', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } else {
                $maintenanceSummary = cms_maintenance_purge_all_revisions($pdo, (int) $actor['id']);
                $maintenanceNotice = 'عملیات پاکسازی نسخه‌های محتوا به پایان رسید.';
                cms_security_audit_log('content_revision_history_purged', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            }
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $maintenanceError = $exception->getMessage();
            $ajaxStatus = 422;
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
            if ($multilingualEnabled) {
                try {
                    require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
                    cms_multilingual_build_locale_map($pdo);
                    cms_multilingual_build_sitemap($pdo);
                } catch (Throwable $mapException) {
                    // Settings are already committed. The map builder invalidates stale
                    // homepage output on failure; log the refresh issue without claiming
                    // the settings transaction was rolled back.
                    error_log('Multilingual route map refresh after site settings update failed: ' . $mapException->getMessage());
                    $notice = 'تنظیمات ذخیره شد؛ بازسازی مسیرهای چندزبانه با خطا روبه‌رو شد و نیازمند بررسی است.';
                }
            }
            cms_security_audit_log('site_settings_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            if ($notice === '') $notice = 'تنظیمات سایت ذخیره شد.';
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $error = $exception->getMessage();
            $ajaxStatus = 422;
            $submitted = array_intersect_key($_POST, array_flip(['site_name', 'site_tagline', 'homepage_page_id', 'blog_homepage_page_id']));
            $submitted = array_filter($submitted, static fn (mixed $value): bool => is_string($value));
            $settings = array_merge(cms_settings_repository_get($pdo), $submitted);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('CMS site settings update failed: ' . $exception->getCode());
            $error = 'ذخیره تنظیمات انجام نشد. دوباره تلاش کنید.';
            $ajaxStatus = 500;
            $settings = cms_settings_repository_get($pdo);
        }
    }
} else {
    $settings = cms_settings_repository_get($pdo);
}
if ($isAjax && in_array($action ?? '', ['create_backup', 'optimize_database', 'purge_revisions', 'purge_module_data'], true)) {
    if ($maintenanceError !== '') cms_admin_json_response(false, $maintenanceError, $ajaxStatus);
    $extra = [];
    if ($action === 'optimize_database') $extra['tables_checked'] = count($maintenanceDetails);
    if (is_array($modulePurgeResult)) {
        $extra['module_purge'] = [
            'tables_cleared' => (int) $modulePurgeResult['tables_cleared'],
            'files_deleted' => (int) $modulePurgeResult['files_deleted'],
            'usage_records_deleted' => (int) $modulePurgeResult['usage_records_deleted'],
        ];
    }
    if (is_array($maintenanceSummary)) {
        $extra['summary'] = [
            'processed' => (int) ($maintenanceSummary['processed'] ?? 0),
            'deleted_files' => (int) ($maintenanceSummary['deleted_files'] ?? 0),
            'deleted_bytes' => (int) ($maintenanceSummary['deleted_bytes'] ?? 0),
            'skipped' => (int) ($maintenanceSummary['skipped'] ?? 0),
            'remaining' => (int) ($maintenanceSummary['remaining'] ?? 0),
        ];
    }
    cms_admin_json_response(true, $maintenanceNotice !== '' ? $maintenanceNotice : 'عملیات نگهداری انجام شد.', 200, $extra);
}
if ($isAjax && in_array($action ?? '', ['save', 'save_openai', 'test_openai', 'save_languages', 'save_translation_robots', 'save_cloudflare', 'test_cloudflare', 'save_social_connections', 'refresh_instagram_accounts', 'save_social_destination', 'test_social_destination', 'disconnect_social_destination'], true)) {
    $extra = [];
    if (in_array($action ?? '', ['save_cloudflare', 'test_cloudflare'], true) && isset($cloudflareStatus) && is_array($cloudflareStatus)) {
        $extra['cloudflare_status'] = [
            'connected' => ($cloudflareStatus['connected'] ?? false) === true,
            'reachable' => ($cloudflareStatus['reachable'] ?? false) === true,
            'message' => is_string($cloudflareStatus['message'] ?? null) ? $cloudflareStatus['message'] : '',
            'checked_at' => is_string($cloudflareStatus['checked_at'] ?? null) ? $cloudflareStatus['checked_at'] : gmdate(DATE_ATOM),
        ];
    }
    if ($error !== '') cms_admin_json_response(false, $error, $ajaxStatus, $extra);
    cms_admin_json_response(true, $notice !== '' ? $notice : 'تنظیمات ذخیره شد.', 200, $extra);
}
if (!isset($settings) || !is_array($settings)) {
    $settings = cms_settings_repository_get($pdo);
}
$backups = cms_maintenance_backup_list();
$openaiConfig = cms_openai_config_read();
$openaiUsage = cms_openai_usage_summary();
$cloudflareConfig = cms_cloudflare_settings_read();
$postedAction = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
if (!isset($cloudflareStatus) || !is_array($cloudflareStatus)) {
    try {
        $cloudflareStatus = cms_cloudflare_connection_status_cached();
    } catch (Throwable $exception) {
        $cloudflareStatus = ['connected' => false, 'reachable' => false, 'message' => 'خواندن وضعیت ذخیره‌شده Cloudflare ناموفق بود.'];
        error_log('Cloudflare cached connection status could not be read: ' . get_class($exception));
    }
}
$moduleState = [];
try {
    $moduleState = cms_module_state_read();
} catch (Throwable $exception) {
    error_log('Multilingual settings availability check failed: ' . get_class($exception));
}
$multilingualEnabled = ($moduleState['multilingual']['status'] ?? null) === 'active'
    && cms_user_has_permission((int) $actor['id'], 'settings.manage');
$languageCatalog = [
    'zh-CN' => ['native_name' => '简体中文'],
    'ar' => ['native_name' => 'العربية'],
    'fr' => ['native_name' => 'Français'],
    'en' => ['native_name' => 'English'],
    'ru' => ['native_name' => 'Русский'],
    'tr' => ['native_name' => 'Türkçe'],
];
$languageOptions = [];
$maintenanceModules = array_values(array_filter(
    cms_modules_catalog(),
    static fn (array $item): bool => ($item['status'] ?? '') !== 'invalid'
        && is_array($item['manifest'] ?? null)
        && cms_module_slug_valid((string) ($item['manifest']['slug'] ?? ''))
));
if ($multilingualEnabled) {
    require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
    foreach (cms_multilingual_languages($pdo) as $language) $languageOptions[(string) $language['locale']] = $language;
}
$translationRobotsRows = [];
if ($multilingualEnabled) {
    // Older installations may have the multilingual table from before per-entry robots was added.
    // Bring this single optional column forward before querying the language settings panel.
    $translationEntryColumns = $pdo->query('SHOW COLUMNS FROM mod_multilingual_entries')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('robots', $translationEntryColumns, true)) {
        $pdo->exec('ALTER TABLE mod_multilingual_entries ADD COLUMN robots VARCHAR(30) NULL DEFAULT NULL');
    }
    $translationRobotsRows = $pdo->query(
        "SELECT e.source_content_id, e.locale, c.title AS source_title, e.title AS translated_title, e.status, e.robots
         FROM mod_multilingual_entries e
         INNER JOIN content_items c ON c.public_id = e.source_content_id
         INNER JOIN mod_multilingual_languages l ON l.locale = e.locale AND l.is_enabled = 1 AND l.is_source = 0
         WHERE e.status IN ('published', 'review')
         ORDER BY e.updated_at DESC, e.id DESC LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC);
}
$maintenanceActions = ['create_backup', 'optimize_database', 'purge_revisions', 'purge_module_data'];
$updateState = cms_update_current_version();
$updateReleases = cms_update_release_list();
$activeSettingsTab = ($multilingualEnabled && in_array($postedAction, ['save_languages', 'save_translation_robots'], true)) ? 'languages' : (in_array($postedAction, ['save_openai', 'test_openai', 'disconnect_openai', 'save_cloudflare', 'test_cloudflare', 'disconnect_cloudflare', 'save_social_connections', 'refresh_instagram_accounts', 'save_social_destination', 'test_social_destination', 'disconnect_social_destination'], true)
    ? 'connections'
    : (in_array($postedAction, ['create_update_release', 'import_update_release'], true)
        ? 'updates'
        : (in_array($postedAction, $maintenanceActions, true)
        ? 'maintenance'
        : (in_array($_GET['tab'] ?? '', ['status', 'general', 'connections', 'maintenance', 'languages', 'updates'], true) ? (string) $_GET['tab'] : 'status'))));
if (!$multilingualEnabled && ($_GET['tab'] ?? '') === 'languages') $activeSettingsTab = 'status';
$socialConnections = [];
if ($activeSettingsTab === 'connections' && !$contentStudioInstalled) {
    try {
        cms_social_storage_bootstrap();
        $socialConnections = cms_social_connections_summary();
    } catch (Throwable $exception) {
        error_log('Core social connection summary could not be loaded: ' . get_class($exception));
    }
}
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
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=5-20261223')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js?v=3-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/settings-save.js?v=8-20261223')) ?>" defer></script>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/maintenance.css')) ?>">
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'settings'; $adminTitle = 'تنظیمات'; require __DIR__ . '/layout-start.php'; ?>
<main class="settings-page">
<?php if ($error !== ''): ?><p class="notice error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>

<nav class="settings-tabs" aria-label="بخش‌های تنظیمات">
<a class="settings-tab <?= $activeSettingsTab === 'status' ? 'is-active' : '' ?>" href="?tab=status" <?= $activeSettingsTab === 'status' ? 'aria-current="page"' : '' ?>>وضعیت سیستم</a>
<a class="settings-tab <?= $activeSettingsTab === 'general' ? 'is-active' : '' ?>" href="?tab=general" <?= $activeSettingsTab === 'general' ? 'aria-current="page"' : '' ?>>تنظیمات عمومی</a>
<?php if ($multilingualEnabled): ?><a class="settings-tab <?= $activeSettingsTab === 'languages' ? 'is-active' : '' ?>" href="?tab=languages" <?= $activeSettingsTab === 'languages' ? 'aria-current="page"' : '' ?>>زبان‌ها</a><?php endif; ?>
<a class="settings-tab <?= $activeSettingsTab === 'connections' ? 'is-active' : '' ?>" href="?tab=connections" <?= $activeSettingsTab === 'connections' ? 'aria-current="page"' : '' ?>>اتصالات</a>
<a class="settings-tab <?= $activeSettingsTab === 'maintenance' ? 'is-active' : '' ?>" href="?tab=maintenance" <?= $activeSettingsTab === 'maintenance' ? 'aria-current="page"' : '' ?>>پشتیبان‌گیری و نگهداری</a>
<a class="settings-tab <?= $activeSettingsTab === 'updates' ? 'is-active' : '' ?>" href="?tab=updates" <?= $activeSettingsTab === 'updates' ? 'aria-current="page"' : '' ?>>بروزرسانی سامانه</a>
</nav>
<section class="settings-tab-panel" data-settings-panel="status" <?= $activeSettingsTab === 'status' ? '' : 'hidden' ?>>
<section class="system-version" aria-label="نسخه سامانه">
<div class="version-current"><span>نسخه فعلی سامانه</span><strong><?= cms_escape((string) $updateState['version']) ?></strong></div>
<div class="version-update is-current"><span class="version-indicator"></span><b><?= cms_escape((string) $updateState['name']) ?></b></div>
</section>
<section class="system-status" aria-labelledby="system-status-title">
<div class="system-status-head">
<div>
<p class="eyebrow">پایش فنی</p>
<h2 id="system-status-title">وضعیت سیستم</h2>
<p>موارد فنی مهمی که می‌توانند روی عملکرد سایت و بارگذاری فایل‌ها اثر بگذارند.</p>
</div>
<span class="system-state system-state-<?= cms_escape($systemStatus['state']) ?>"><i></i><?= $systemStatus['state'] === 'ok' ? 'همه‌چیز عادی است' : ($systemStatus['state'] === 'warning' ? 'نیازمند توجه' : 'نیازمند بررسی فوری') ?></span>
</div>
<div class="system-status-grid">
<?php foreach ($systemStatus['items'] as $statusItem): ?>
<div class="system-status-item">
<span class="status-dot status-dot-<?= cms_escape($statusItem['state']) ?>"></span>
<div>
<strong><?= cms_escape($statusItem['label']) ?></strong>
<b><?= cms_escape($statusItem['value']) ?></b>
<?php if ($statusItem['detail'] !== ''): ?><small><?= cms_escape($statusItem['detail']) ?></small><?php endif; ?>
</div>
</div>
<?php endforeach; ?>
</div>
</section>
</section>
<div class="settings-tab-panel" data-settings-panel="general" <?= $activeSettingsTab === 'general' ? '' : 'hidden' ?>>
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

<footer><span class="hint">اطلاعات حساس مانند رمز عبور یا کلیدهای API در این بخش ذخیره نمی‌شوند.</span><button type="submit" data-save-indicator>ذخیره تنظیمات</button></footer>
</form>
</div>
<?php if ($multilingualEnabled): ?>
<section class="settings-tab-panel" data-settings-panel="languages" <?= $activeSettingsTab === 'languages' ? '' : 'hidden' ?>>
<div class="language-settings-panel">
<header><div><h2>زبان‌های سایت</h2><p class="hint">فارسی زبان اصلی است. زبان‌های موردنیاز را انتخاب کن؛ ترجمه محتواهای منتشرشده به‌صورت خودکار در صف قرار می‌گیرد.</p></div><span class="language-count">۶ زبان</span></header>
<form method="post" class="language-settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_languages">
<div class="language-options">
<?php foreach ($languageCatalog as $locale => $defaults): $saved = $languageOptions[$locale] ?? []; ?>
<label class="language-option">
<input type="checkbox" name="target_locales[]" value="<?= cms_escape($locale) ?>" <?= !empty($saved['is_enabled']) ? 'checked' : '' ?>>
<span><strong><?= cms_escape($defaults['native_name']) ?></strong><small dir="ltr"><?= cms_escape($locale) ?></small></span>
</label>
<?php endforeach; ?>
</div>
<footer><p class="hint">با غیرفعال‌کردن زبان، خروجی عمومی آن متوقف می‌شود؛ ترجمه‌های ذخیره‌شده حذف نخواهند شد.</p><button type="submit" data-save-indicator>ذخیره زبان‌ها</button></footer>
</form>
<section class="panel language-robots-panel">
<header><h3>تنظیم Robots ترجمه‌های هر محتوا (۱۰۰ مورد اخیر)</h3><p class="hint">این مقدار مستقل از پیش‌فرض زبان است؛ گزینه پیش‌فرض، سیاست عمومی همان زبان را به ارث می‌برد.</p></header>
<?php if ($translationRobotsRows === []): ?>
<p class="hint">هنوز ترجمه منتشرشده یا آماده بازبینی برای تنظیم مستقل وجود ندارد.</p>
<?php else: ?>
<div class="table-wrap"><table class="settings-table">
<thead><tr><th>محتوای فارسی و ترجمه</th><th>زبان</th><th>دستور Robots</th><th>وضعیت</th></tr></thead>
<tbody>
<?php foreach ($translationRobotsRows as $translationRow): ?>
<tr>
<td><strong><?= cms_escape((string) $translationRow['source_title']) ?></strong><small><?= cms_escape((string) $translationRow['translated_title']) ?></small></td>
<td dir="ltr"><?= cms_escape((string) $translationRow['locale']) ?></td>
<td><form method="post" class="translation-robots-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_translation_robots">
<input type="hidden" name="source_content_id" value="<?= cms_escape((string) $translationRow['source_content_id']) ?>">
<input type="hidden" name="locale" value="<?= cms_escape((string) $translationRow['locale']) ?>">
<select name="robots">
<option value="" <?= ($translationRow['robots'] ?? null) === null ? 'selected' : '' ?>>پیش‌فرض زبان</option>
<option value="index,follow" <?= ($translationRow['robots'] ?? null) === 'index,follow' ? 'selected' : '' ?>>index, follow</option>
<option value="index,nofollow" <?= ($translationRow['robots'] ?? null) === 'index,nofollow' ? 'selected' : '' ?>>index, nofollow</option>
<option value="noindex,follow" <?= ($translationRow['robots'] ?? null) === 'noindex,follow' ? 'selected' : '' ?>>noindex, follow</option>
<option value="noindex,nofollow" <?= ($translationRow['robots'] ?? null) === 'noindex,nofollow' ? 'selected' : '' ?>>noindex, nofollow</option>
</select>
<button type="submit" data-save-indicator>ذخیره</button>
</form></td>
<td><?= cms_escape((string) $translationRow['status']) ?></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
</div>
</section>
<?php endif; ?>
<section class="settings-tab-panel" data-settings-panel="connections" <?= $activeSettingsTab === 'connections' ? '' : 'hidden' ?>>
<section class="panel connection-panel">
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
<div class="actions"><button type="submit" data-save-indicator>ذخیره تنظیمات OpenAI</button></div>
</form>
<form method="post" class="actions">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="test_openai">
<button type="submit" class="secondary-button" <?= empty($openaiConfig['api_key']) ? 'disabled' : '' ?>>تست اتصال API</button>
</form>
<form method="post" class="actions connection-disconnect-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="disconnect_openai">
<label><input type="checkbox" name="confirm_disconnect" value="yes" required> حذف کلید ذخیره‌شده OpenAI را تأیید می‌کنم.</label>
<button type="submit" class="danger-button" <?= empty($openaiConfig['api_key']) ? 'disabled' : '' ?>>قطع اتصال OpenAI</button>
</form>
<div class="hint">مصرف ثبت‌شده: <?= (int)$openaiUsage['requests'] ?> درخواست · ورودی <?= number_format((int)$openaiUsage['input_tokens']) ?> توکن · خروجی <?= number_format((int)$openaiUsage['output_tokens']) ?> توکن · هزینه تخمینی <?= number_format((float)$openaiUsage['estimated_usd'], 6) ?> دلار</div>
<p class="hint">هزینه بر اساس توکن‌های گزارش‌شده و نرخ استاندارد مدل محاسبه می‌شود؛ صورتحساب نهایی را در داشبورد OpenAI بررسی کن.</p>
</section>
<section class="panel connection-panel">
<h2>اتصال Cloudflare</h2>
<div data-cloudflare-status class="cloudflare-status <?= $cloudflareStatus['connected'] ? 'is-connected' : (!empty($cloudflareStatus['reachable']) ? 'is-warning' : 'is-disconnected') ?>" role="status" aria-live="polite"><span class="status-dot" aria-hidden="true"></span><strong><?= $cloudflareStatus['connected'] ? 'اتصال و احراز هویت تأیید شد' : (!empty($cloudflareStatus['reachable']) ? 'Worker در دسترس است؛ احراز هویت ناموفق' : 'عدم دسترسی به Worker') ?></strong><span><?= cms_escape($cloudflareStatus['message']) ?></span></div>
<p class="hint">کلید فعلی هرگز در صفحه یا کد HTML نمایش داده نمی‌شود. برای حفظ کلید ذخیره‌شده، کادر را خالی بگذار؛ فقط اگر قصد تغییر کلید را داری، مقدار جدید GATEWAY_KEY را وارد کن.</p>
<form method="post" class="settings-form" autocomplete="off">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_cloudflare">
<div class="fields">
<label>آدرس Cloudflare
<input name="worker_url" type="url" dir="ltr" autocomplete="url" autocapitalize="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" value="<?= cms_escape((string)$cloudflareConfig['worker_url']) ?>" placeholder="https://kavehai.lexounwp.workers.dev" maxlength="500">
</label>
<label class="connection-secret">کلید مشترک Gateway برای تلگرام و Google Proxy (مقدار Secret با نام GATEWAY_KEY در Cloudflare)
<span class="secret-input-wrap"><input id="cloudflare-key" name="telegram_gateway_key" type="password" dir="ltr" autocomplete="off" data-form-type="other" data-lpignore="true" data-1p-ignore="true" spellcheck="false" maxlength="4096" value="" placeholder="<?= $cloudflareConfig['telegram_gateway_key'] !== '' ? 'برای حفظ کلید ذخیره‌شده خالی بگذار' : 'مقدار Secret با نام GATEWAY_KEY را وارد کن' ?>"></span>
<small><?= $cloudflareConfig['telegram_gateway_key'] !== '' ? '✓ کلید Gateway روی سرور ذخیره است؛ مقدار محرمانه عمداً نمایش داده نمی‌شود.' : '⚠ کلید Gateway هنوز ذخیره نشده است.' ?></small></label>
<p class="hint">همین کلید مشترک برای احراز هویت تلگرام و مسیر Google Proxy استفاده می‌شود؛ در Cloudflare فقط Secret با نام GATEWAY_KEY لازم است. مقدار محرمانه روی سرور رمزنگاری می‌شود؛ برای حفظ کلید فعلی، کادر را خالی بگذار و فقط هنگام تغییر، کلید جدید را وارد کن.</p>
</div>
<footer><span class="hint">پس از ذخیره، مقدار محرمانه دوباره از فضای خصوصی خوانده و صحت ذخیره‌سازی آن بررسی می‌شود؛ سپس اتصال خودکار آزمایش خواهد شد. اگر HTTP 401 دیدی، محیط فعال Worker و Secret متصل به همان Deployment را بررسی کن.</span><button type="submit" data-save-indicator>ذخیره و آزمایش اتصال</button></footer>
</form>
<form method="post" class="actions">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="test_cloudflare">
<button type="submit" class="secondary-button" data-save-indicator>بررسی اتصال</button>
</form>
<form method="post" class="actions connection-disconnect-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="disconnect_cloudflare">
<label><input type="checkbox" name="confirm_disconnect" value="yes" required> حذف آدرس و کلید Gateway ذخیره‌شده را تأیید می‌کنم.</label>
<button type="submit" class="danger-button" <?= $cloudflareConfig['telegram_gateway_key'] === '' && $cloudflareConfig['worker_url'] === '' && $cloudflareConfig['telegram_bot_username'] === '' ? 'disabled' : '' ?>>قطع اتصال Cloudflare</button>
</form>
</section>
<?php
$githubConnectionStatus = ['connected' => false, 'account' => '', 'updated_at' => '', 'last_checked_at' => ''];
try { $githubConnectionStatus = cms_github_connection_status(); }
catch (Throwable $exception) { error_log('Central GitHub connection status unavailable: ' . get_class($exception)); }
$githubConnectionAction = CMS_BASE_PATH . '/admin/github.php';
?>
<section class="panel connection-panel">
    <div><h2>اتصال GitHub</h2><p class="hint">این اتصال مرکزی است و برای سفارش‌ها، دریافت تحویل‌ها و یکپارچه‌سازی‌های سایت استفاده می‌شود؛ مستقل از Content Studio باقی می‌ماند.</p></div>
    <div class="cloudflare-status <?= !empty($githubConnectionStatus['connected']) ? 'is-connected' : 'is-disconnected' ?>" role="status"><span class="status-dot" aria-hidden="true"></span><strong><?= !empty($githubConnectionStatus['connected']) ? 'حساب GitHub متصل است' : 'حساب GitHub متصل نیست' ?></strong><span><?= cms_escape((string)($githubConnectionStatus['account'] ?? '')) ?></span></div>
    <?php if (!empty($githubConnectionStatus['updated_at'])): ?><p class="hint">آخرین تغییر اتصال: <?= cms_escape((string)$githubConnectionStatus['updated_at']) ?></p><?php endif; ?>
    <form method="post" action="<?= cms_escape($githubConnectionAction) ?>" class="settings-form" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="save_github"><input type="hidden" name="return_to_settings" value="1">
        <label>توکن دسترسی GitHub<input type="password" name="github_token" dir="ltr" autocomplete="new-password" spellcheck="false" maxlength="4096" required placeholder="<?= !empty($githubConnectionStatus['connected']) ? 'توکن جدید را فقط برای جایگزینی وارد کنید' : 'توکن با دسترسی Contents مخزن مقصد' ?>"></label>
        <footer><span class="hint">توکن ذخیره‌شده رمزنگاری می‌شود و در صفحه نمایش داده نخواهد شد.</span><button type="submit">ذخیره / اتصال GitHub</button></footer>
    </form>
    <div class="actions">
        <?php if (!empty($githubConnectionStatus['connected'])): ?>
        <form method="post" action="<?= cms_escape($githubConnectionAction) ?>"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="test_github"><input type="hidden" name="return_to_settings" value="1"><button type="submit" class="secondary-button">تست اتصال GitHub</button></form>
        <form method="post" action="<?= cms_escape($githubConnectionAction) ?>"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="disconnect_github"><input type="hidden" name="return_to_settings" value="1"><label><input type="checkbox" name="confirm_disconnect" value="yes" required> قطع اتصال را تأیید می‌کنم</label><button type="submit" class="danger-button">قطع اتصال GitHub</button></form>
        <?php endif; ?>
    </div>
</section>
<?php if ($googleReportsAvailable): ?>
<?php
$googleConnected = !empty($googleReportsConfig['refresh_token']['value']);
$googleSecretConfigured = !empty($googleReportsConfig['oauth_client_secret']);
$googleRedirectDefault = (string)($googleReportsConfig['redirect_uri'] ?? '');
$googleRedirectPlaceholder = 'https://example.com' . CMS_BASE_PATH . '/admin/modules.php?module=google_reports&oauth_callback=1';
$googleFormAction = CMS_BASE_PATH . '/admin/module.php?module=google_reports';
$googleProperties = is_array($googleReportsConfig['ga4_properties'] ?? null) ? $googleReportsConfig['ga4_properties'] : [];
?>
<section class="panel connection-panel google-connection-panel">
    <div><h2>اتصال Google Analytics و Search Console</h2><p class="hint">این اتصال متعلق به ماژول گزارش گوگل است و فقط در نصب‌هایی نمایش داده می‌شود که پوشه ماژول فعال باشد. این اتصال برای مرکز عملیات محلی است و به سایت آنلاین مقصد منتقل نمی‌شود.</p></div>
    <div class="cloudflare-status <?= $googleConnected ? 'is-connected' : 'is-disconnected' ?>" role="status"><span class="status-dot" aria-hidden="true"></span><strong><?= $googleConnected ? 'حساب گوگل متصل است' : 'حساب گوگل متصل نیست' ?></strong><span><?= cms_escape((string)($googleReportsConfig['google_email'] ?? '')) ?></span></div>
    <form method="post" action="<?= cms_escape($googleFormAction) ?>" class="settings-form" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
        <input type="hidden" name="operation" value="save_settings">
        <input type="hidden" name="return_to_settings" value="1">
        <div class="fields">
            <label>آدرس سایت<input name="site_url" type="text" dir="ltr" value="<?= cms_escape((string)($googleReportsConfig['site_url'] ?? '')) ?>" placeholder="https://example.com" required></label>
            <label>نوع مالکیت Search Console<select name="gsc_property_type"><option value="url-prefix" <?= ($googleReportsConfig['gsc_property_type'] ?? 'url-prefix') === 'url-prefix' ? 'selected' : '' ?>>آدرس دقیق سایت (URL Prefix)</option><option value="domain" <?= ($googleReportsConfig['gsc_property_type'] ?? 'url-prefix') === 'domain' ? 'selected' : '' ?>>کل دامنه (Domain)</option></select></label>
            <label>ایمیل حساب گوگل<input name="google_email" type="email" dir="ltr" value="<?= cms_escape((string)($googleReportsConfig['google_email'] ?? '')) ?>" placeholder="name@gmail.com"></label>
            <label>OAuth Client ID<input name="oauth_client_id" type="password" dir="ltr" autocomplete="off" value="<?= cms_escape((string)($googleReportsConfig['oauth_client_id'] ?? '')) ?>" placeholder="Client ID"></label>
            <label>OAuth Client Secret<input name="oauth_client_secret" type="password" dir="ltr" autocomplete="new-password" placeholder="<?= $googleSecretConfigured ? 'برای حفظ مقدار ذخیره‌شده خالی بگذار' : 'Client Secret' ?>"></label>
            <label>Authorized Redirect URI<input name="redirect_uri" dir="ltr" value="<?= cms_escape($googleRedirectDefault) ?>" placeholder="<?= cms_escape($googleRedirectPlaceholder) ?>"></label>
        </div>
        <footer><span class="hint">Client Secret در صفحه نمایش داده نمی‌شود؛ برای حفظ آن کادر را خالی بگذار.</span><button type="submit">ذخیره تنظیمات گوگل</button></footer>
    </form>
    <form method="post" action="<?= cms_escape($googleFormAction) ?>" class="actions">
        <input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
        <input type="hidden" name="operation" value="connect_google">
        <input type="hidden" name="return_to_settings" value="1">
        <button type="submit" <?= empty($googleReportsConfig['oauth_client_id']) || !$googleSecretConfigured || $googleRedirectDefault === '' ? 'disabled' : '' ?>><?= $googleConnected ? 'اتصال مجدد به گوگل' : 'اتصال به حساب گوگل' ?></button>
    </form>
    <?php if ($googleConnected): ?>
    <div class="fields">
        <form method="post" action="<?= cms_escape($googleFormAction) ?>"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="refresh_gsc_site"><input type="hidden" name="return_to_settings" value="1"><button type="submit">دریافت Property سرچ کنسول</button></form>
        <form method="post" action="<?= cms_escape($googleFormAction) ?>"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="refresh_ga4_properties"><input type="hidden" name="return_to_settings" value="1"><button type="submit">به‌روزرسانی Propertyهای آنالیتیکس</button></form>
    </div>
    <?php if ($googleProperties !== []): ?>
    <form method="post" action="<?= cms_escape($googleFormAction) ?>" class="settings-form"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="save_ga4_property"><input type="hidden" name="return_to_settings" value="1"><label>Property آنالیتیکس<select name="property_id" required><option value="">انتخاب Property</option><?php foreach ($googleProperties as $property): if (!is_array($property)) continue; ?><option value="<?= cms_escape((string)($property['id'] ?? '')) ?>" <?= (string)($googleReportsConfig['selected_ga4_property'] ?? '') === (string)($property['id'] ?? '') ? 'selected' : '' ?>><?= cms_escape((string)($property['display_name'] ?? 'GA4')) ?> — <?= cms_escape((string)($property['account'] ?? '')) ?> (<?= cms_escape((string)($property['id'] ?? '')) ?>)</option><?php endforeach; ?></select><footer><span class="hint">Property انتخاب‌شده برای گزارش‌گیری استفاده می‌شود.</span><button type="submit">ذخیره Property</button></footer></label></form>
    <?php endif; ?>
    <form method="post" action="<?= cms_escape($googleFormAction) ?>" class="actions"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="disconnect_google"><input type="hidden" name="return_to_settings" value="1"><label><input type="checkbox" name="confirm_disconnect" value="1" required> حذف توکن‌های ذخیره‌شده این ماژول را تأیید می‌کنم.</label><button type="submit" class="danger-button">قطع اتصال گوگل</button></form>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($contentStudioAvailable): ?>
<section class="panel connection-panel producer-destination-panel">
    <div><h2>اتصال مرکز عملیات به سایت آنلاین</h2><p class="hint">این اتصال فقط در نصب محلی Content Studio نمایش داده می‌شود. محتوای اجتماعی و تصویر از مرکز عملیات به صف سایت مقصد تحویل می‌شود؛ کلیدهای شبکه‌های اجتماعی فقط روی سایت آنلاین می‌مانند. قطع اتصال در این صفحه فقط کلید را از مرکز عملیات پاک می‌کند؛ برای باطل‌کردن کلید قبلی، در سایت مقصد کلید دریافت جدید بساز.</p></div>
    <div class="cloudflare-status <?= $contentStudioDestinationConfig !== [] && !empty($contentStudioDestinationConfig['url']) && !empty($contentStudioDestinationConfig['token']) ? 'is-connected' : 'is-disconnected' ?>" role="status"><span class="status-dot" aria-hidden="true"></span><strong><?= $contentStudioDestinationConfig !== [] && !empty($contentStudioDestinationConfig['url']) && !empty($contentStudioDestinationConfig['token']) ? 'اتصال مقصد تنظیم شده است' : 'اتصال مقصد تنظیم نشده است' ?></strong><span><?= !empty($contentStudioDestinationConfig['last_four']) ? 'کلید مقصد ····' . cms_escape((string)$contentStudioDestinationConfig['last_four']) : '' ?></span></div>
    <form method="post" class="settings-form" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="save_social_destination">
        <div class="fields">
            <label>آدرس کامل سایت آنلاین<input name="destination_url" type="url" dir="ltr" value="<?= cms_escape((string)($contentStudioDestinationConfig['url'] ?? '')) ?>" placeholder="https://example.com" required></label>
            <label>کلید دریافت صف در سایت آنلاین<input name="destination_token" type="password" dir="ltr" autocomplete="new-password" maxlength="64" placeholder="<?= !empty($contentStudioDestinationConfig['token']) ? 'برای حفظ کلید فعلی خالی بگذار' : 'کلید ۶۴ رقمی را از سایت آنلاین کپی کن' ?>"></label>
        </div>
        <div class="producer-destination-channels"><strong>شبکه‌های مجاز برای تحویل</strong><div><?php foreach (cms_social_platforms() as $platform => $meta): ?><label><input type="checkbox" name="destination_channels[]" value="<?= cms_escape($platform) ?>" <?= in_array($platform, $contentStudioDestinationConfig['channels'] ?? [], true) ? 'checked' : '' ?>><?= cms_escape($meta['label']) ?></label><?php endforeach; ?></div></div>
        <footer><span class="hint">در سایت آنلاین، از بخش اتصال شبکه‌های اجتماعی یک کلید دریافت برای مرکز عملیات بساز و اینجا وارد کن.</span><button type="submit" data-save-indicator>ذخیره اتصال سایت مقصد</button></footer>
    </form>
    <form method="post" class="producer-destination-test"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="test_social_destination"><button type="submit" data-save-indicator>بررسی اتصال سایت آنلاین</button></form>
<form method="post" class="actions connection-disconnect-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="disconnect_social_destination">
<label><input type="checkbox" name="confirm_disconnect" value="yes" required> حذف آدرس و کلید سایت مقصد را تأیید می‌کنم.</label>
<button type="submit" class="danger-button" <?= empty($contentStudioDestinationConfig['url']) && empty($contentStudioDestinationConfig['token']) ? 'disabled' : '' ?>>حذف اتصال از این مرکز عملیات</button>
</form>
</section>
<?php endif; ?>
<section class="panel settings-social-panel">
<?php if ($contentStudioInstalled && !$contentStudioAvailable): ?><p class="notice error">بسته Content Studio در این نصب وجود دارد، اما وضعیت فعال و قابل‌استفاده بودن آن تأیید نشده است. برای جلوگیری از مدیریت حساب‌های مقصد در نصب محلی، اتصال‌های مستقیم شبکه‌های اجتماعی پنهان نگه داشته شده‌اند.</p><?php endif; ?>

<?php $socialProducerTokenStatus = []; if (!$contentStudioInstalled) { try { $socialProducerTokenStatus = cms_social_producer_token_read(); } catch (Throwable $exception) { $error = $error !== '' ? $error : 'خواندن وضعیت کلید دریافت صف ناموفق بود.'; error_log('Social producer token status read failed: ' . get_class($exception)); } } ?>
<?php if (!$contentStudioInstalled): ?>
<div class="social-producer-token">
    <div><strong>کلید دریافت پست از مرکز عملیات</strong><p class="hint">این کلید را فقط در نصب آنلاین بساز و یک‌بار در تنظیمات اتصال مقصدِ Content Studio محلی وارد کن. با ساخت کلید جدید، کلید قبلی فوراً باطل می‌شود.</p></div>
    <?php if (!empty($socialProducerTokenStatus['last_four'])): ?><span class="hint">کلید فعال ····<?= cms_escape((string)$socialProducerTokenStatus['last_four']) ?></span><?php else: ?><span class="hint">هنوز کلیدی ساخته نشده است.</span><?php endif; ?>
    <?php if ($socialProducerTokenOnce !== ''): ?><label>کلید جدید — فقط همین بار نمایش داده می‌شود<input type="text" dir="ltr" readonly value="<?= cms_escape($socialProducerTokenOnce) ?>" onclick="this.select()"></label><?php endif; ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="rotate_social_producer_token"><button type="submit" class="secondary-button"><?= !empty($socialProducerTokenStatus['last_four']) ? 'ساخت و جایگزینی کلید دریافت' : 'ساخت کلید دریافت' ?></button></form>
</div>
<?php endif; ?>
<?php if (!$contentStudioInstalled): ?>
<div class="settings-social-head"><div><p class="eyebrow">حساب‌های انتشار</p><h2>اتصال شبکه‌های اجتماعی</h2><p class="hint">اطلاعات اتصال در فضای خصوصی سایت و به‌صورت رمزنگاری‌شده نگهداری می‌شوند. برای حفظ کلید قبلی، فیلد کلید را خالی بگذار.</p></div></div>
<form method="post" class="settings-social-form" autocomplete="off">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_social_connections">
<div class="settings-social-grid">
<?php foreach (cms_social_platforms() as $platform => $meta): $saved = $socialConnections[$platform] ?? []; $instagram = $platform === 'instagram'; ?>
<article class="settings-social-card">
<div class="settings-social-card-head"><strong><?= cms_escape($meta['label']) ?></strong><span class="<?= !empty($saved['configured']) ? 'is-configured' : '' ?>"><?= !empty($saved['configured']) ? 'اطلاعات اتصال ذخیره شده' : 'هنوز متصل نشده' ?></span></div>
<label class="settings-social-toggle"><input type="checkbox" name="channels[<?= cms_escape($platform) ?>][enabled]" value="1" <?= !empty($saved['enabled']) ? 'checked' : '' ?>><span>فعال‌سازی انتشار در این شبکه</span></label>
<label><?= $instagram ? 'شناسه حساب اینستاگرام' : 'شناسه یا آیدی کانال' ?>
<?php if ($instagram && !empty($saved['accounts'])): ?><select name="channels[<?= cms_escape($platform) ?>][account_id]"><option value="">انتخاب حساب اینستاگرام</option><?php foreach ($saved['accounts'] as $account): ?><option value="<?= cms_escape((string) $account['id']) ?>" <?= (string) ($saved['target'] ?? '') === (string) $account['id'] ? 'selected' : '' ?>><?= cms_escape((string) ($account['username'] ?? $account['display_name'] ?? $account['id'])) ?> · <?= cms_escape((string) $account['id']) ?></option><?php endforeach; ?></select>
<?php else: ?><input name="channels[<?= cms_escape($platform) ?>][<?= $instagram ? 'account_id' : 'channel_id' ?>]" dir="ltr" maxlength="512" value="<?= cms_escape((string) ($saved['target'] ?? '')) ?>" placeholder="<?= $instagram ? 'شناسه حساب از Chirpie' : 'شناسه کانال یا Chat ID' ?>"><?php endif; ?></label>
<label><?= $instagram ? 'کلید API سرویس Chirpie' : 'توکن ربات / سرویس' ?><input type="password" name="channels[<?= cms_escape($platform) ?>][<?= $instagram ? 'api_key' : 'token' ?>]" dir="ltr" maxlength="4096" autocomplete="new-password" placeholder="<?= !empty($saved['configured']) ? 'کلید ذخیره شده؛ برای حفظ آن خالی بگذار' : 'کلید اتصال را وارد کن' ?>"></label>
<?php if (!$instagram): ?><button class="secondary-button settings-social-test" type="submit" name="test_platform" value="<?= cms_escape($platform) ?>" <?= empty($saved['configured']) ? 'disabled' : '' ?>>ارسال پیام آزمایشی</button><?php endif; ?>
<?php if (!empty($saved['configured'])): ?>
<label class="settings-social-disconnect-confirm"><input type="checkbox" name="confirm_disconnect_platform[<?= cms_escape($platform) ?>]" value="yes"> حذف اطلاعات این اتصال را تأیید می‌کنم</label>
<button class="danger-button settings-social-disconnect" type="submit" name="disconnect_platform" value="<?= cms_escape($platform) ?>">قطع اتصال <?= cms_escape($meta['label']) ?></button>
<?php endif; ?>
</article>
<?php endforeach; ?>
</div>
<footer><span class="hint">کلیدهای محرمانه در این صفحه نمایش داده نمی‌شوند.</span><button type="submit" data-save-indicator>ذخیره اتصال شبکه‌ها</button></footer>
</form>
<form method="post" class="settings-social-refresh"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="refresh_instagram_accounts"><button class="secondary-button" type="submit">دریافت حساب‌های فعال اینستاگرام از Chirpie</button></form>
<?php else: ?><p class="hint">این نصب مرکز عملیات محلی است؛ اتصال حساب‌های شبکه‌های اجتماعی و صف انتشار در سایت آنلاین مدیریت می‌شوند. از کارت «اتصال مرکز عملیات به سایت آنلاین» برای تحویل پست‌ها استفاده کن.</p><?php endif; ?>
</section>
</section>


<section class="settings-tab-panel system-updates-panel" data-settings-panel="updates" <?= $activeSettingsTab === 'updates' ? '' : 'hidden' ?>>
<header><div><p class="eyebrow">مدیریت نسخه‌های Kaveh</p><h2>بروزرسانی سامانه</h2><p class="hint">از این بخش نسخه کدهای اصلی سامانه را بساز یا بسته نسخه را روی این نصب درون‌ریزی کن. اطلاعات اختصاصی سایت منتقل یا جایگزین نمی‌شوند.</p></div></header>
<?php if ($updateNotice !== ''): ?><p class="notice success" role="status"><?= cms_escape($updateNotice) ?></p><?php endif; ?>
<?php if ($updateError !== ''): ?><p class="notice error" role="alert"><?= cms_escape($updateError) ?></p><?php endif; ?>
<section class="update-version-card">
<div><span>نسخه نصب‌شده در این سایت</span><strong dir="ltr"><?= cms_escape((string) $updateState['version']) ?></strong><b><?= cms_escape((string) $updateState['name']) ?></b></div>
<small>نسخه هر نصب مستقل است و فقط با ساخت یا درون‌ریزی بسته تغییر می‌کند.</small>
</section>
<section class="update-operation-card">
<div><h3>ایجاد نسخه جدید</h3><p>از کدهای مجاز و ساختار اجرایی Kaveh یک ZIP کامل بساز. فایل‌های داده، JSONهای سایت، تصاویر، رسانه‌ها، کاربران، تنظیمات، کلیدها و اطلاعات خصوصی وارد بسته نمی‌شوند.</p></div>
<form method="post" class="update-create-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="create_update_release">
<label>نام نسخه جدید<input name="version_name" maxlength="160" required placeholder="مثلاً نسخه پایدار چندزبانه"></label>
<button type="submit" <?= class_exists(ZipArchive::class) ? '' : 'disabled' ?>>ایجاد نسخه جدید</button>
</form>
</section>
<section class="update-operation-card">
<div><h3>درون‌ریزی نسخه</h3><p>فایل ZIP را در این نصب اعمال کن. قبل از جایگزینی، فایل‌های کد فعلی در فضای خصوصی پشتیبان‌گیری می‌شوند. فایل‌های حذف‌شده فقط طبق فهرست صریح manifest حذف می‌شوند.</p></div>
<form method="post" enctype="multipart/form-data" class="update-import-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="import_update_release">
<label>فایل بسته نسخه ZIP<input type="file" name="update_package" accept=".zip,application/zip" required></label>
<p class="hint">حداکثر حجم بسته ۵۰ مگابایت است؛ محدودیت‌های upload_max_filesize و post_max_size در PHP نیز باید اجازه بارگذاری بدهند.</p>
<label class="update-confirm"><input type="checkbox" name="confirm_update" value="yes" required> می‌دانم کدهای سامانه جایگزین می‌شوند و پیش از اجرا پشتیبان کدها ساخته می‌شود.</label>
<button type="submit" <?= class_exists(ZipArchive::class) ? '' : 'disabled' ?>>اعتبارسنجی و درون‌ریزی نسخه</button>
</form>
</section>
<section class="update-release-list">
<h3>بسته‌های ساخته‌شده در این نصب</h3>
<?php if ($updateReleases === []): ?><p class="hint">هنوز بسته نسخه‌ای ساخته نشده است.</p><?php else: ?>
<?php foreach ($updateReleases as $releaseItem): ?>
<div class="update-release-row"><div><strong><?= cms_escape((string) ($releaseItem['version_name'] ?? 'نسخه Kaveh')) ?></strong><small dir="ltr"><?= cms_escape((string) $releaseItem['version_id']) ?></small><small><?= cms_escape(gmdate('Y-m-d H:i:s', strtotime((string) $releaseItem['modified']))) ?> UTC · <?= cms_escape($formatBytes((int) $releaseItem['size'])) ?></small></div><a href="?tab=updates&download_update=<?= rawurlencode((string) $releaseItem['version_id']) ?>">دریافت ZIP</a></div>
<?php endforeach; ?>
<?php endif; ?>
</section>
<p class="update-safety-note">توجه: این نسخه‌بندی فقط کدهای مجاز را منتقل می‌کند. فایل‌های migration در بسته به‌عنوان کد نگهداری می‌شوند، اما تغییرات دیتابیس یا داده‌های سایت به‌صورت خودکار اجرا نمی‌شوند؛ برای آن‌ها باید migration سازگار و جداگانه طراحی شود.</p>
</section>

<section id="maintenance" class="settings-tab-panel maintenance-page settings-maintenance" data-settings-panel="maintenance" <?= $activeSettingsTab === 'maintenance' ? '' : 'hidden' ?>>
<header><div><p class="eyebrow">ابزارهای مدیریتی</p><h2>پشتیبان‌گیری و نگهداری</h2><p class="hint">امکانات حفاظتی و بهینه‌سازی سایت در همین صفحه تنظیمات.</p></div></header>
<p data-maintenance-status role="status" hidden></p>
<?php if ($maintenanceError !== ''): ?><p class="notice error" role="alert"><?= cms_escape($maintenanceError) ?></p><?php endif; ?>
<?php if ($maintenanceNotice !== ''): ?><p class="notice success" role="status"><?= cms_escape($maintenanceNotice) ?></p><?php endif; ?>

<section class="maintenance-panel"><div><h2>پشتیبان‌گیری کامل سایت</h2><p>فایل‌های سایت، فضای خصوصی و دیتابیس در یک فایل ZIP قرار می‌گیرند. فایل پیکربندی هم داخل بسته است؛ بکاپ را محرمانه نگه دار.</p>
<?php if (!class_exists(ZipArchive::class)): ?><p class="maintenance-warning">افزونه ZIP در PHP فعال نیست؛ برای ساخت بکاپ باید ZipArchive را در php.ini فعال کنی.</p><?php endif; ?></div>
<form method="post" data-maintenance-action="create_backup"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="create_backup"><button type="submit" <?= class_exists(ZipArchive::class) ? '' : 'disabled' ?>>ساخت بکاپ کامل</button></form>
<?php if ($backups !== []): ?><div class="backup-list" data-backup-list><h3>بکاپ‌های موجود</h3><?php foreach ($backups as $backup): ?><div class="backup-row"><div><strong><?= cms_escape($backup['name']) ?></strong><small><?= cms_escape(gmdate('Y-m-d H:i:s', strtotime($backup['modified']))) ?> UTC · <?= cms_escape($formatBytes((int) $backup['size'])) ?></small></div><a href="?download=<?= rawurlencode($backup['name']) ?>">دریافت فایل</a></div><?php endforeach; ?></div><?php else: ?><p class="hint" data-backup-empty>هنوز بکاپی ساخته نشده است.</p><?php endif; ?></section>
<section class="maintenance-panel"><div><h2>بهینه‌سازی دیتابیس</h2><p>جدول‌ها بررسی و در صورت پشتیبانی بهینه می‌شوند؛ هیچ ردیف یا جدولی حذف نمی‌شود. بهتر است پیش از اجرا بکاپ بگیری.</p></div><form method="post" data-maintenance-action="optimize_database"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="optimize_database"><button type="submit">بررسی و بهینه‌سازی جدول‌ها</button></form>
<?php if ($maintenanceDetails !== [] && $maintenanceSummary === null): ?><div class="maintenance-results"><h3>نتیجه عملیات</h3><?php foreach ($maintenanceDetails as $item): ?><?php if (isset($item['name'])): ?><p>فایل بکاپ: <strong><?= cms_escape((string) $item['name']) ?></strong> · حجم <?= cms_escape($formatBytes((int) $item['size'])) ?></p><?php else: ?><p><strong><?= cms_escape((string) ($item['table'] ?? '')) ?></strong> — <?= cms_escape((string) ($item['status'] ?? '')) ?> — <?= cms_escape((string) ($item['message'] ?? '')) ?></p><?php endif; ?><?php endforeach; ?></div><?php endif; ?></section>
<section class="maintenance-panel danger-panel"><div><h2>حذف تاریخچه نسخه‌های برگه‌ها و نوشته‌ها</h2><p>فقط نسخه‌های قدیمی حذف می‌شوند؛ فایل JSON جاری و محتوای منتشرشده باقی می‌ماند. بکاپ‌های کامل ZIP حذف نمی‌شوند.</p></div><form method="post" class="danger-form" data-maintenance-action="purge_revisions"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="purge_revisions"><label class="confirm-check"><input type="checkbox" name="backup_confirm" value="yes" required> بکاپ کامل ساخته‌ام و در فهرست بالا موجود است.</label><label class="confirm-check"><input type="checkbox" name="confirm" value="yes" required> از حذف دائمی تاریخچه نسخه‌ها مطمئنم.</label><label>عبارت «پاکسازی نسخه‌ها» را وارد کن<input name="confirmation" autocomplete="off" required></label><button type="submit" class="danger-button">حذف همه نسخه‌های قدیمی</button></form>
<?php if (is_array($maintenanceSummary)): ?><div class="maintenance-results"><h3>گزارش پاکسازی</h3><p>محتواهای پردازش‌شده: <?= (int) $maintenanceSummary['processed'] ?></p><p>فایل‌های حذف‌شده: <?= (int) $maintenanceSummary['deleted_files'] ?></p><p>فضای آزادشده: <?= cms_escape($formatBytes((int) $maintenanceSummary['deleted_bytes'])) ?></p><p>موارد قفل‌شده: <?= (int) $maintenanceSummary['skipped'] ?></p><p>موارد باقی‌مانده: <?= (int) $maintenanceSummary['remaining'] ?></p><?php foreach ($maintenanceSummary['errors'] as $item): ?><p class="result-error">شناسه محتوا <?= (int) $item['title'] ?>: <?= cms_escape((string) $item['message']) ?></p><?php endforeach; ?></div><?php endif; ?></section>
<section class="maintenance-panel module-data-panel"><div><h2>اطلاعات ماژول‌ها</h2><p>فایل‌های خصوصی، سفارش‌ها و خروجی‌های محلی و محتوای جدول‌های اختصاصی همان سایت پاک می‌شوند. پوشه اجرایی، فایل module.json و فایل‌های schema باقی می‌مانند و ماژول فعال می‌ماند. داده‌های مخزن خصوصی مشترک مرکز عملیات حذف نمی‌شوند.</p></div>
<?php if ($maintenanceModules === []): ?><p class="hint">ماژول معتبری برای پاک‌سازی پیدا نشد.</p><?php else: ?>
<div class="module-data-list">
<?php foreach ($maintenanceModules as $moduleItem): $moduleManifest = $moduleItem['manifest']; $moduleSlug = (string) $moduleManifest['slug']; ?>
<article class="module-data-row"><div><strong><?= cms_escape((string) $moduleManifest['name']) ?></strong><small dir="ltr"><?= cms_escape($moduleSlug) ?> · نسخه <?= cms_escape((string) $moduleManifest['version']) ?></small></div>
<form method="post" data-maintenance-action="purge_module_data" data-confirm-message="<?= cms_escape('تمام داده‌های محلی ماژول «' . (string) $moduleManifest['name'] . '» شامل فایل‌های خصوصی، سفارش‌های محلی و محتوای جدول‌های اختصاصی برای همیشه پاک می‌شود. پوشه و کد بسته باقی می‌مانند و ماژول فعال می‌ماند. ادامه می‌دهی؟') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="purge_module_data"><input type="hidden" name="module_slug" value="<?= cms_escape($moduleSlug) ?>"><input type="hidden" name="confirm" value="yes">
<button type="submit" class="danger-button" data-save-indicator>حذف کامل اطلاعات ماژول</button></form></article>
<?php endforeach; ?>
</div>
<?php endif; ?></section>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>

</body>
</html>
