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
require_once dirname(__DIR__) . '/app/site_sync.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';
require_once dirname(__DIR__) . '/app/media_repository.php';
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
$contactFormEmailReady = cms_settings_repository_contact_form_ready($pdo);
$publishedPages = cms_settings_repository_published_pages($pdo);
$faviconItem = null;
$faviconPreviewUrl = '';
$faviconPreviewFallbackUrl = '';
$faviconStatus = '';
$faviconSchemaReady = cms_settings_repository_favicon_ready($pdo);
$faviconPublicId = is_string($settings['favicon_media_public_id'] ?? null) ? trim($settings['favicon_media_public_id']) : '';
if (!$faviconSchemaReady) {
    $faviconStatus = 'پیش‌نمایش فایکون در این نسخه از پایگاه داده فعال نیست؛ مهاجرت 023_add_site_favicon اجرا نشده است.';
} elseif ($faviconPublicId !== '' && preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $faviconPublicId) !== 1) {
    $faviconStatus = 'شناسه فایکون ذخیره‌شده معتبر نیست؛ دوباره از کتابخانه رسانه انتخاب و ذخیره کنید.';
}
if ($faviconSchemaReady && preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $faviconPublicId) === 1) {
    // Resolve only the saved metadata here. The full media lookup may attempt
    // legacy-file migration and return no preview even though the media row exists.
    $faviconPreviewFallbackUrl = rtrim((string) CMS_BASE_PATH, '/') . '/media.php?id=' . rawurlencode($faviconPublicId);
    $faviconPreviewUrl = $faviconPreviewFallbackUrl;
    try {
        $faviconLookup = $pdo->prepare(
            "SELECT public_id, stored_name, mime_type FROM media_items WHERE public_id = :public_id LIMIT 1"
        );
        $faviconLookup->execute(['public_id' => $faviconPublicId]);
        $faviconItem = $faviconLookup->fetch(PDO::FETCH_ASSOC);
        if (is_array($faviconItem)
            && in_array((string) ($faviconItem['mime_type'] ?? ''), ['image/png', 'image/jpeg', 'image/webp'], true)) {
            $faviconPreviewUrl = cms_media_public_url($faviconItem);
        } else {
            $faviconItem = null;
            $faviconPreviewUrl = '';
            $faviconPreviewFallbackUrl = '';
        }
    } catch (Throwable $exception) {
        // Keep the media endpoint fallback if metadata URL resolution fails.
        error_log('Site favicon preview could not be loaded: ' . get_class($exception));
    }
    if ($faviconStatus === '' && $faviconItem === null) {
        $faviconStatus = 'فایکون ذخیره‌شده در کتابخانه رسانه پیدا نشد؛ تصویر را دوباره انتخاب کنید.';
    }
}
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
    if ($action === 'reveal_integration_secret') {
        if (!$isAjax) {
            http_response_code(400);
            exit('درخواست نمایش رمز معتبر نیست.');
        }
        try {
            $secretKind = is_string($_POST['secret_kind'] ?? null) ? $_POST['secret_kind'] : '';
            $secret = match ($secretKind) {
                'openai' => cms_openai_api_key(),
                'github' => cms_github_decrypt_token(cms_github_config_read()['token']),
                'cloudflare' => (string) cms_cloudflare_settings_read()['telegram_gateway_key'],
                'google' => (string) (google_reports_config()['oauth_client_secret'] ?? ''),
                default => throw new InvalidArgumentException('نوع رمز برای نمایش معتبر نیست.'),
            };
            if ($secret === '') throw new RuntimeException('رمز ذخیره‌شده‌ای برای نمایش وجود ندارد.');
            cms_admin_json_response(true, 'رمز دریافت شد.', 200, ['secret' => $secret]);
        } catch (Throwable $exception) {
            cms_admin_json_response(false, $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'خواندن رمز ذخیره‌شده انجام نشد.', 422);
        }
    }
    if (in_array($action, ['create_site_sync_api_key','revoke_site_sync_api_key','save_site_sync_peer','disconnect_site_sync_peer','test_site_sync_peer','scan_site_sync_peer','send_site_sync_changes','receive_site_sync_changes'], true)) {
        try {
            if (in_array($action, ['create_site_sync_api_key','revoke_site_sync_api_key','test_site_sync_peer','scan_site_sync_peer','send_site_sync_changes','receive_site_sync_changes'], true)
                && !cms_site_sync_schema_available($pdo)) {
                throw new RuntimeException('ابتدا مهاجرت دیتابیس ۰۲۵ را اجرا کن؛ سپس همگام‌سازی فعال می‌شود.');
            }
            if ($action === 'create_site_sync_api_key') {
                $label = is_string($_POST['key_label'] ?? null) ? trim($_POST['key_label']) : '';
                $scopes = $_POST['key_scopes'] ?? ['read','write','media:read','media:write'];
                if (!is_array($scopes)) throw new InvalidArgumentException('سطح دسترسی کلید معتبر نیست.');
                $created = cms_site_sync_api_key_create($pdo, (int) $actor['id'], $label, array_values($scopes));
                $_SESSION['site_sync_key_once'] = $created['secret'];
                $_SESSION['site_sync_key_label_once'] = $created['label'];
                cms_site_sync_history_append('key-create', 1, 'success');
                $_SESSION['site_sync_notice'] = 'کلید API ساخته شد؛ این مقدار فقط همین یک‌بار نمایش داده می‌شود.';
                header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=site_sync', true, 303);
                exit;
            }
            if ($action === 'revoke_site_sync_api_key') {
                $keyId = filter_var($_POST['key_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$keyId || $keyId < 1) throw new InvalidArgumentException('شناسه کلید API معتبر نیست.');
                if (!cms_site_sync_api_key_revoke($pdo, (int) $keyId, (int) $actor['id'])) throw new InvalidArgumentException('کلید فعال برای لغو پیدا نشد.');
                cms_site_sync_history_append('key-revoke', 1, 'success');
                $_SESSION['site_sync_notice'] = 'کلید API لغو شد.';
                header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=site_sync', true, 303);
                exit;
            }
            if ($action === 'save_site_sync_peer') {
                $url = is_string($_POST['peer_url'] ?? null) ? trim($_POST['peer_url']) : '';
                $apiKey = is_string($_POST['peer_api_key'] ?? null) ? trim($_POST['peer_api_key']) : '';
                $peerName = is_string($_POST['peer_name'] ?? null) ? trim($_POST['peer_name']) : '';
                cms_site_sync_peer_config_save($url, $apiKey, $peerName);
                cms_site_sync_history_append('configure', 0, 'success');
                $_SESSION['site_sync_notice'] = 'اتصال امن سایت مقابل ذخیره شد.';
                header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=site_sync', true, 303);
                exit;
            }
            if ($action === 'disconnect_site_sync_peer') {
                $workspace = cms_site_sync_workspace();
                if (is_link($workspace['peer'])) throw new RuntimeException('فایل اتصال معتبر نیست.');
                if (is_file($workspace['peer'])) @unlink($workspace['peer']);
                unset($_SESSION['site_sync_stage']);
                $_SESSION['site_sync_notice'] = 'اتصال سایت مقابل حذف شد.';
                header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=site_sync', true, 303);
                exit;
            }
            if (!$isAjax) throw new InvalidArgumentException('این عملیات باید از طریق پنل همگام‌سازی اجرا شود.');
            if ($action === 'test_site_sync_peer') {
                $capabilities = cms_site_sync_http_request('GET', 'capabilities');
                cms_admin_json_response(true, 'ارتباط امن و نسخه API سایت مقابل تأیید شد.', 200, ['capabilities' => $capabilities]);
            }
            if (function_exists('set_time_limit')) @set_time_limit(0);
            if ($action === 'scan_site_sync_peer') {
                $changes = cms_site_sync_compare($pdo);
                $stageId = bin2hex(random_bytes(16));
                $_SESSION['site_sync_stage'] = $stageId;
                cms_site_sync_history_append('scan', count($changes), 'success');
                cms_admin_json_response(true, 'بررسی دو سایت کامل شد.', 200, ['stage_id' => $stageId, 'changes' => $changes]);
            }
            $stageId = is_string($_POST['stage_id'] ?? null) ? $_POST['stage_id'] : '';
            if (!preg_match('/\A[a-f0-9]{32}\z/D', $stageId)
                || !hash_equals((string) ($_SESSION['site_sync_stage'] ?? ''), $stageId)) {
                throw new InvalidArgumentException('نتیجه بررسی منقضی شده است؛ دوباره تفاوت‌ها را بررسی کن.');
            }
            $rawSelection = is_string($_POST['selection'] ?? null) ? $_POST['selection'] : '';
            $selection = $rawSelection !== '' ? json_decode($rawSelection, true, 32, JSON_THROW_ON_ERROR) : null;
            if (!is_array($selection) || !array_is_list($selection)) throw new InvalidArgumentException('فهرست موارد انتخاب‌شده معتبر نیست.');
            $direction = $action === 'send_site_sync_changes' ? 'send' : 'receive';
            $result = cms_site_sync_apply_direction($pdo, (int) $actor['id'], $direction, $selection);
            unset($_SESSION['site_sync_stage']);
            cms_site_sync_history_append($direction, (int) ($result['applied'] ?? count($selection)), 'success');
            cms_admin_json_response(true, $direction === 'send' ? 'موارد انتخاب‌شده به سایت مقابل ارسال شدند.' : 'موارد انتخاب‌شده از سایت مقابل دریافت شدند.', 200, ['result' => $result]);
        } catch (Throwable $exception) {
            error_log('Kaveh site sync action failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
            cms_site_sync_history_append(
                in_array($action, ['send_site_sync_changes','receive_site_sync_changes'], true) ? ($action === 'send_site_sync_changes' ? 'send' : 'receive') : ($action === 'scan_site_sync_peer' ? 'scan' : 'configure'),
                0,
                'failed'
            );
            if ($isAjax) cms_admin_json_response(false, $exception instanceof InvalidArgumentException ? $exception->getMessage() : ($exception->getMessage() !== '' ? $exception->getMessage() : 'عملیات همگام‌سازی ناموفق بود.'), 422);
            $_SESSION['site_sync_error'] = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'عملیات همگام‌سازی ناموفق بود؛ جزئیات در گزارش سرور ثبت شد.';
            header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=site_sync', true, 303);
            exit;
        }
    }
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
            // The six catalog locales share the same HTML translation-notice and
            // publication pipeline. Existing database values remain authoritative.
            $catalog = [
                'zh-CN' => ['native_name' => 'چینی ساده‌شده', 'url_prefix' => 'zh', 'english_name' => 'Chinese (Simplified)', 'direction' => 'ltr'],
                'ar' => ['native_name' => 'عربی', 'url_prefix' => 'ar', 'english_name' => 'Arabic', 'direction' => 'rtl'],
                'fr-FR' => ['native_name' => 'فرانسوی', 'url_prefix' => 'fr', 'english_name' => 'French', 'direction' => 'ltr'],
                'en' => ['native_name' => 'انگلیسی', 'url_prefix' => 'en', 'english_name' => 'English', 'direction' => 'ltr'],
                'ru' => ['native_name' => 'روسی', 'url_prefix' => 'ru', 'english_name' => 'Russian', 'direction' => 'ltr'],
                'tr-TR' => ['native_name' => 'ترکی', 'url_prefix' => 'tr', 'english_name' => 'Turkish', 'direction' => 'ltr'],
            ];
            $selected = [];
            foreach ($selectedLocales as $locale) {
                if (!is_string($locale) || !isset($catalog[$locale])) {
                    throw new InvalidArgumentException('یکی از زبان‌های انتخاب‌شده معتبر نیست.');
                }
                $selected[$locale] = true;
            }
            // Re-seed the canonical locale catalog before reading the checkbox state.
            // This repairs a manually removed inactive locale row (notably canonical ru)
            // on the next explicit save instead of silently dropping that checkbox.
            cms_multilingual_seed_supported_languages($pdo);
            $currentByLocale = [];
            foreach (cms_multilingual_languages($pdo) as $language) {
                if (empty($language['is_source'])) $currentByLocale[(string) $language['locale']] = $language;
            }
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
                $wasEnabled = !empty($current['is_enabled']);
                if ($current === [] && !$enabled) continue;
                if ($current !== [] && $wasEnabled === $enabled) continue;
                // Enabling/disabling must rebuild route maps and enqueue the shared
                // chrome/site work; false here was the reason the checkbox did nothing.
                cms_multilingual_save_language($pdo, $input, true);
            }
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
                ], true);
            }

            // Reconcile every published source against every selected locale, not
            // only locales that were just toggled. This backfills missing notices,
            // draft entries and build jobs without duplicating unchanged notices.
            $publishedSources = $pdo->query(
                "SELECT public_id FROM content_items
                 WHERE status = 'published' AND content_type IN ('page','article')
                 ORDER BY content_type, slug"
            )->fetchAll(PDO::FETCH_COLUMN);
            $activeAfterSave = [];
            foreach (cms_multilingual_languages($pdo) as $language) {
                if (empty($language['is_source']) && !empty($language['is_enabled'])) {
                    $activeAfterSave[(string) $language['locale']] = $language;
                }
            }
            $queuedNoticeCount = 0;
            $queuedDraftBuildCount = 0;
            $reconciliationFailures = [];
            foreach (array_keys($selected) as $locale) {
                if (!isset($activeAfterSave[$locale])) {
                    $reconciliationFailures[] = $locale . ': language activation did not persist';
                    continue;
                }
                try {
                    // Repair locales that were already enabled but never completed
                    // their first shared-shell or route build in an earlier broken save.
                    if (empty($activeAfterSave[$locale]['is_public_ready'])) {
                        cms_multilingual_queue_locale_refresh($pdo, $locale);
                        cms_multilingual_queue_locale_url_rebuild($pdo, $locale);
                    }
                    foreach ($publishedSources as $sourceId) {
                        if (!is_string($sourceId) || $sourceId === '') continue;
                        $result = cms_multilingual_publish_translation_notices($pdo, $sourceId, [$locale]);
                        $queuedNoticeCount += count($result['queued'] ?? []);
                        $queuedDraftBuildCount += (int) ($result['draft_builds_queued'] ?? 0);
                    }
                } catch (Throwable $reconcileError) {
                    $reconciliationFailures[] = $locale;
                    error_log('Multilingual activation reconciliation failed for ' . $locale . ': ' . get_class($reconcileError) . ' / ' . $reconcileError->getMessage());
                }
            }
            try {
                cms_multilingual_build_locale_map($pdo);
                cms_multilingual_build_sitemap($pdo);
            } catch (Throwable $mapError) {
                error_log('Multilingual route map refresh after language save failed: ' . $mapError->getMessage());
                throw $mapError;
            }
            // Re-run the safe source mirror on every explicit language save. This
            // repairs stale lang/dir/canonical/JSON-LD metadata in already-enabled
            // locales even when their checkboxes did not change, while preserving
            // any existing translated body and non-identical HTML.
            $mirrorSyncFailed = false;
            try {
                cms_multilingual_sync_source_tree_to_enabled_locales($pdo);
            } catch (Throwable $mirrorError) {
                $mirrorSyncFailed = true;
                error_log('Multilingual HTML mirror refresh after language save failed: ' . get_class($mirrorError) . ' / ' . $mirrorError->getMessage());
            }
            $notice = 'زبان‌ها ذخیره شدند؛ ' . $queuedNoticeCount . ' اعلان ترجمه و '
                . $queuedDraftBuildCount . ' پیش‌نویس HTML برای ساخت در صف قرار گرفت.';
            if ($reconciliationFailures !== []) {
                $notice .= ' برای ' . count(array_unique($reconciliationFailures)) . ' مورد خطا رخ داد؛ گزارش سرور را بررسی کنید.';
            }
            if ($mirrorSyncFailed) {
                $notice .= ' همگام‌سازی HTML زبان‌ها کامل نشد؛ جزئیات در گزارش سرور ثبت شد.';
            }
            cms_security_audit_log('multilingual_target_languages_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
            $ajaxStatus = 422;
        } catch (Throwable $exception) {
            error_log('Multilingual language update failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
            $error = 'ذخیره زبان‌ها انجام نشد؛ گزارش خطای سرور را بررسی کنید.';
            $ajaxStatus = 500;
        }
    } elseif ($action === 'toggle_cloudflare_connection') {
        try {
            $cloudflareConfig = cms_cloudflare_settings_read();
            $currentlyConnected = !empty($cloudflareStatus['connected']) && !empty($cloudflareConfig['worker_url']) && !empty($cloudflareConfig['telegram_gateway_key']);
            if ($currentlyConnected) {
                cms_cloudflare_settings_disconnect();
                $cloudflareStatus = ['connected' => false, 'reachable' => false, 'message' => 'اتصال Cloudflare قطع شد.'];
                cms_cloudflare_connection_status_store($cloudflareStatus);
                $notice = 'اتصال Cloudflare قطع شد.';
                cms_security_audit_log('cloudflare_connection_removed', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } else {
                cms_cloudflare_settings_save($_POST);
                $cloudflareConfig = cms_cloudflare_settings_read();
                $cloudflareStatus = cms_cloudflare_connection_status((string)$cloudflareConfig['worker_url'], (string)$cloudflareConfig['telegram_gateway_key']);
                cms_cloudflare_connection_status_store($cloudflareStatus);
                if (empty($cloudflareStatus['connected'])) throw new RuntimeException('اتصال Cloudflare تأیید نشد: ' . (string)($cloudflareStatus['message'] ?? 'خطای نامشخص'));
                $notice = 'اتصال Cloudflare ذخیره و تأیید شد.';
                cms_security_audit_log('cloudflare_connections_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            }
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : ($exception->getMessage() !== '' ? $exception->getMessage() : 'اتصال Cloudflare انجام نشد.');
            $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500;
            try { $cloudflareConfig = cms_cloudflare_settings_read(); } catch (Throwable $ignored) {}
        }
    } elseif ($action === 'toggle_openai_connection') {
        try {
            $config = cms_openai_config_read();
            if (!empty($config['enabled']) && !empty($config['api_key']) && !empty($config['tested_at'])) {
                cms_openai_disconnect();
                $notice = 'اتصال OpenAI قطع شد.';
                cms_security_audit_log('openai_connection_removed', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            } else {
                $key = $_POST['openai_api_key'] ?? '';
                if (!is_string($key) || strlen($key) > 4096) throw new InvalidArgumentException('کلید OpenAI معتبر نیست.');
                if (trim($key) !== '') $config['api_key'] = cms_github_encrypt_token(trim($key));
                $model = is_string($_POST['openai_model'] ?? null) ? $_POST['openai_model'] : '';
                if (!isset(cms_openai_models()[$model])) throw new InvalidArgumentException('مدل انتخاب‌شده معتبر نیست.');
                $modelChanged = $model !== (string)($config['model'] ?? 'gpt-6-luna');
                $config['model'] = $model;
                if ($modelChanged) $config['tested_at'] = null;
                if (empty($config['api_key'])) throw new InvalidArgumentException('کلید API را وارد کن.');
                $config['enabled'] = false;
                cms_openai_config_write($config);
                $result = cms_openai_test_connection();
                $config = cms_openai_config_read();
                $config['enabled'] = true;
                cms_openai_config_write($config);
                $notice = 'اتصال OpenAI با مدل ' . $result['model'] . ' ذخیره و فعال شد.';
                cms_security_audit_log('openai_connection_enabled', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            }
        } catch (Throwable $exception) {
            $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : ($exception->getMessage() !== '' ? $exception->getMessage() : 'اتصال OpenAI انجام نشد.');
            $ajaxStatus = $exception instanceof InvalidArgumentException ? 422 : 500;
            try { $failedConfig = cms_openai_config_read(); $failedConfig['enabled'] = false; cms_openai_config_write($failedConfig); } catch (Throwable $ignored) {}
        }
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
            if ($action === 'save') {
                if (($_POST['remove_favicon'] ?? '') === '1') {
                    $_POST['favicon_media_public_id'] = '';
                } else {
                    $faviconPublicId = is_string($_POST['favicon_media_public_id'] ?? null)
                        ? trim($_POST['favicon_media_public_id'])
                        : '';
                    if ($faviconPublicId !== '') {
                        cms_require_permission('media.manage');
                        $faviconMedia = cms_media_repository_find($pdo, $faviconPublicId);
                        if (!is_array($faviconMedia)
                            || !in_array((string) ($faviconMedia['mime_type'] ?? ''), ['image/png', 'image/jpeg', 'image/webp'], true)) {
                            throw new InvalidArgumentException('فایل انتخاب‌شده از کتابخانه رسانه، تصویر PNG، JPEG یا WebP معتبر نیست.');
                        }
                    }
                }
            }
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) throw new RuntimeException('Settings-management permission was revoked.');
            $settings = cms_settings_repository_update($pdo, $_POST, (int) $actor['id']);
            $pdo->commit();
            try {
                cms_media_repository_sync_favicon_manifest($pdo);
            } catch (Throwable $faviconManifestException) {
                error_log('Site favicon manifest refresh failed: ' . $faviconManifestException->getMessage());
                $notice = 'تنظیمات ذخیره شد؛ بروزرسانی فایکون خروجی سایت نیازمند بررسی است.';
            }
            if ($multilingualEnabled) {
                try {
                    require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
                    cms_multilingual_build_shared_chrome($pdo, 'fa', true);
                    cms_multilingual_build_source_archive($pdo);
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
            $submitted = array_intersect_key($_POST, array_flip(['site_name', 'site_tagline', 'contact_form_email', 'homepage_page_id', 'blog_homepage_page_id', 'favicon_media_public_id']));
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
if ($isAjax && in_array($action ?? '', ['save', 'toggle_cloudflare_connection', 'toggle_openai_connection', 'save_cloudflare', 'test_cloudflare', 'disconnect_cloudflare', 'save_openai', 'test_openai', 'save_languages', 'save_cloudflare', 'test_cloudflare', 'save_social_connections', 'refresh_instagram_accounts', 'save_social_destination', 'test_social_destination', 'disconnect_social_destination'], true)) {
    $extra = [];
    if (in_array($action ?? '', ['toggle_cloudflare_connection', 'save_cloudflare', 'test_cloudflare', 'disconnect_cloudflare'], true) && isset($cloudflareStatus) && is_array($cloudflareStatus)) {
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
    'zh-CN' => ['native_name' => 'چینی ساده‌شده', 'url_prefix' => 'zh', 'english_name' => 'Chinese (Simplified)', 'direction' => 'ltr'],
    'ar' => ['native_name' => 'عربی', 'url_prefix' => 'ar', 'english_name' => 'Arabic', 'direction' => 'rtl'],
    'fr-FR' => ['native_name' => 'فرانسوی', 'url_prefix' => 'fr', 'english_name' => 'French', 'direction' => 'ltr'],
    'en' => ['native_name' => 'انگلیسی', 'url_prefix' => 'en', 'english_name' => 'English', 'direction' => 'ltr'],
    'ru' => ['native_name' => 'روسی', 'url_prefix' => 'ru', 'english_name' => 'Russian', 'direction' => 'ltr'],
    'tr-TR' => ['native_name' => 'ترکی', 'url_prefix' => 'tr', 'english_name' => 'Turkish', 'direction' => 'ltr'],
];
$languageOptions = [];
$languageQueueStatus = [];
$maintenanceModules = array_values(array_filter(
    cms_modules_catalog(),
    static fn (array $item): bool => ($item['status'] ?? '') !== 'invalid'
        && is_array($item['manifest'] ?? null)
        && cms_module_slug_valid((string) ($item['manifest']['slug'] ?? ''))
));
if ($multilingualEnabled) {
    require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';
    foreach (cms_multilingual_languages($pdo) as $language) $languageOptions[(string) $language['locale']] = $language;
    try {
        $languageQueueStatus = cms_multilingual_locale_queue_status($pdo);
    } catch (Throwable $exception) {
        error_log('Multilingual language queue status could not be read: ' . get_class($exception));
    }
}
$translationDrafts = [];
if ($multilingualEnabled) {
    try {
        $translationDrafts = $pdo->query(
            "SELECT e.source_content_id, e.locale, e.content_type, e.slug,
                    COALESCE(c.title, e.title) AS source_title,
                    (SELECT GROUP_CONCAT(m.section_id ORDER BY m.section_id SEPARATOR ', ')
                     FROM mod_multilingual_section_memory m
                     WHERE m.source_content_id = e.source_content_id
                       AND m.locale = e.locale AND m.status = 'pending') AS pending_section_ids
             FROM mod_multilingual_entries e
             LEFT JOIN content_items c ON c.public_id = e.source_content_id
             WHERE e.content_type IN ('page', 'article')
               AND c.status = 'published'
               AND EXISTS (
                   SELECT 1 FROM mod_multilingual_languages active_locale
                   WHERE active_locale.locale = e.locale
                     AND active_locale.is_source = 0 AND active_locale.is_enabled = 1
               )
               AND e.pending_body_html_path IS NOT NULL
               AND e.pending_body_html_path <> ''
             ORDER BY e.updated_at DESC
             LIMIT 30"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $exception) {
        error_log('Multilingual private draft list could not be loaded: ' . get_class($exception));
        $translationDrafts = [];
    }
}
$enabledTargetLocales = [];
foreach ($languageOptions as $localeCode => $languageRow) {
    if (empty($languageRow['is_source']) && !empty($languageRow['is_enabled'])) {
        $enabledTargetLocales[] = (string) $localeCode;
    }
}
$sharedTranslationSources = [];
$sharedTranslationValues = [];
if ($multilingualEnabled) {
    try {
        $sharedTranslationSources = cms_multilingual_shared_sources($pdo);
        $sharedRows = $pdo->query(
            "SELECT component_key, locale, source_hash, translation, status
             FROM mod_multilingual_shared"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($sharedRows as $sharedRow) {
            $sharedTranslationValues[(string) $sharedRow['locale']][(string) $sharedRow['component_key']] = $sharedRow;
        }
    } catch (Throwable $exception) {
        error_log('Multilingual shared translation editor could not be loaded: ' . get_class($exception));
        $sharedTranslationSources = [];
        $sharedTranslationValues = [];
    }
}
$translationContentCounts = ['pages' => 0, 'articles' => 0, 'shared' => 0];
if ($multilingualEnabled) {
    $openTranslationItems = [];
    try {
        $openNoticeRows = $pdo->query(
            "SELECT n.source_content_id, n.locale, c.content_type
             FROM mod_multilingual_translation_notices n
             INNER JOIN mod_multilingual_languages l
               ON l.locale = n.locale AND l.is_source = 0 AND l.is_enabled = 1
             INNER JOIN content_items c ON c.public_id = n.source_content_id
             WHERE n.status IN ('pending', 'sent')
               AND c.status = 'published'
               AND c.content_type IN ('page', 'article')
             ORDER BY n.locale, n.source_content_id"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($openNoticeRows as $noticeRow) {
            $locale = (string) ($noticeRow['locale'] ?? '');
            $sourceId = (string) ($noticeRow['source_content_id'] ?? '');
            $type = (string) ($noticeRow['content_type'] ?? '');
            if (!in_array($type, ['page', 'article'], true) || $sourceId === '') continue;
            $openTranslationItems[$locale . ':' . $sourceId] = $type;
        }
    } catch (Throwable $exception) {
        error_log('Multilingual open translation count could not be loaded: ' . get_class($exception));
    }
    // Count draft entries independently of notices so a delayed worker or failed
    // GitHub send cannot make published source content disappear from the counter.
    try {
        $openEntryRows = $pdo->query(
            "SELECT e.source_content_id, e.locale, e.content_type
             FROM mod_multilingual_entries e
             INNER JOIN content_items c ON c.public_id = e.source_content_id
             INNER JOIN mod_multilingual_languages l
               ON l.locale = e.locale AND l.is_source = 0 AND l.is_enabled = 1
             WHERE c.status = 'published'
               AND e.content_type IN ('page', 'article')
               AND (e.status = 'draft' OR e.source_hash <> c.source_hash
                    OR e.source_meta_hash IS NULL
                    OR e.source_meta_hash <> SHA2(CONCAT(COALESCE(c.title, ''), CHAR(31),
                         COALESCE(c.slug, ''), CHAR(31), COALESCE(c.excerpt, '')), 256)
                    OR (COALESCE(c.excerpt, '') <> '' AND (e.excerpt IS NULL OR e.excerpt = ''))
                    OR (e.pending_body_html_path IS NOT NULL AND e.pending_body_html_path <> ''))
             ORDER BY e.locale, e.source_content_id"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($openEntryRows as $entryRow) {
            $locale = (string) ($entryRow['locale'] ?? '');
            $sourceId = (string) ($entryRow['source_content_id'] ?? '');
            $type = (string) ($entryRow['content_type'] ?? '');
            if (in_array($type, ['page', 'article'], true) && $sourceId !== '') {
                $openTranslationItems[$locale . ':' . $sourceId] = $type;
            }
        }
    } catch (Throwable $exception) {
        error_log('Multilingual draft entry count could not be loaded: ' . get_class($exception));
    }
    // A private page or article draft remains an open review item even if its notice was
    // already acknowledged; deduplicate it against the page/locale notice.
    foreach ($translationDrafts as $draftRow) {
        $locale = (string) ($draftRow['locale'] ?? '');
        $sourceId = (string) ($draftRow['source_content_id'] ?? '');
        if ($sourceId !== '' && in_array($locale, $enabledTargetLocales, true)) {
            $draftType = (string) ($draftRow['content_type'] ?? 'page');
            if (in_array($draftType, ['page', 'article'], true)) {
                $openTranslationItems[$locale . ':' . $sourceId] = $draftType;
            }
        }
    }
    foreach ($openTranslationItems as $type) {
        if ($type === 'page') $translationContentCounts['pages']++;
        elseif ($type === 'article') $translationContentCounts['articles']++;
    }
    foreach ($enabledTargetLocales as $sharedLocale) {
        foreach ($sharedTranslationSources as $sharedSource) {
            $key = (string) ($sharedSource['key'] ?? '');
            $source = (string) ($sharedSource['source'] ?? '');
            if ($key === '' || $source === '') continue;
            $row = $sharedTranslationValues[$sharedLocale][$key] ?? null;
            $approved = is_array($row)
                && ($row['status'] ?? '') === 'approved'
                && is_string($row['source_hash'] ?? null)
                && hash_equals(hash('sha256', $source), (string) $row['source_hash'])
                && is_string($row['translation'] ?? null)
                && trim((string) $row['translation']) !== ''
                && !cms_multilingual_translation_is_source_copy($source, (string) $row['translation'], $sharedLocale)
                && cms_multilingual_translation_preserves_protected_tokens($source, (string) $row['translation'], $sharedLocale);
            if (!$approved) $translationContentCounts['shared']++;
        }
    }
}
$translationContentTotal = array_sum($translationContentCounts);
$formatTranslationCount = static fn (int $count): string => strtr((string) $count, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
$activeLanguageCount = count(array_filter(
    array_keys($languageCatalog),
    static fn (string $locale): bool => !empty($languageOptions[$locale]['is_enabled'])
));
$activeLanguageCountFa = strtr((string) $activeLanguageCount, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
$maintenanceActions = ['create_backup', 'optimize_database', 'purge_revisions', 'purge_module_data'];
$updateState = cms_update_current_version();
$updateReleases = cms_update_release_list();
$siteSyncConfig = cms_site_sync_peer_config_read();
$siteSyncReady = cms_site_sync_schema_available($pdo);
$siteSyncApiKeys = cms_site_sync_api_keys_list($pdo);
$siteSyncNotice = is_string($_SESSION['site_sync_notice'] ?? null) ? (string) $_SESSION['site_sync_notice'] : '';
$siteSyncError = is_string($_SESSION['site_sync_error'] ?? null) ? (string) $_SESSION['site_sync_error'] : '';
$siteSyncKeyOnce = is_string($_SESSION['site_sync_key_once'] ?? null) ? (string) $_SESSION['site_sync_key_once'] : '';
$siteSyncKeyLabelOnce = is_string($_SESSION['site_sync_key_label_once'] ?? null) ? (string) $_SESSION['site_sync_key_label_once'] : '';
unset($_SESSION['site_sync_notice'], $_SESSION['site_sync_error'], $_SESSION['site_sync_key_once'], $_SESSION['site_sync_key_label_once']);
$activeSettingsTab = ($postedAction === 'save') ? 'general' : (($multilingualEnabled && $postedAction === 'save_languages') ? 'languages' : (in_array($postedAction, ['toggle_cloudflare_connection', 'toggle_openai_connection', 'save_cloudflare', 'test_cloudflare', 'disconnect_cloudflare', 'save_openai', 'test_openai', 'disconnect_openai', 'test_cloudflare', 'disconnect_cloudflare', 'save_social_connections', 'refresh_instagram_accounts', 'save_social_destination', 'test_social_destination', 'disconnect_social_destination'], true)
    ? 'connections'
    : (in_array($postedAction, ['create_update_release', 'import_update_release'], true)
        ? 'updates'
        : (in_array($postedAction, $maintenanceActions, true)
        ? 'maintenance'
        : (in_array($_GET['tab'] ?? '', ['status', 'general', 'connections', 'maintenance', 'languages', 'updates', 'site_sync'], true) ? (string) $_GET['tab'] : 'status')))));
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
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/settings.css?v=shared-translations-20261230')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=5-20261223')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js?v=3-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/settings-save.js?v=site-favicon-1-20261226')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/favicon-picker.js?v=4-20261230')) ?>" defer></script>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/maintenance.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/site-sync.css?v=site-sync-api-keys-2-20261226')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/site-sync.js?v=site-sync-versioned-api-ui-20261226')) ?>" defer></script>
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
<a class="settings-tab <?= $activeSettingsTab === 'site_sync' ? 'is-active' : '' ?>" href="?tab=site_sync" <?= $activeSettingsTab === 'site_sync' ? 'aria-current="page"' : '' ?>>همگام‌سازی سایت</a>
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
<form method="post" enctype="multipart/form-data" class="panel settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save">
<section>
<h2>هویت سایت</h2>
<p class="hint">این اطلاعات برای معرفی سایت و تنظیمات عمومی استفاده می‌شوند.</p>
<div class="fields">
<label>نام سایت<input name="site_name" maxlength="160" value="<?= cms_escape((string) $settings['site_name']) ?>" required></label>
<label>شعار یا توضیح کوتاه<input name="site_tagline" maxlength="240" value="<?= cms_escape((string) $settings['site_tagline']) ?>"></label>
<label>ایمیل دریافت درخواست‌های فرم تماس<input type="email" name="contact_form_email" maxlength="254" dir="ltr" autocomplete="email" placeholder="info@example.com" value="<?= cms_escape((string) ($settings['contact_form_email'] ?? '')) ?>" <?= $contactFormEmailReady ? '' : 'disabled' ?>><small class="hint"><?= $contactFormEmailReady ? 'پیام فرم‌های تماس سایت به این نشانی ارسال می‌شوند؛ ایمیل تماس فوتر جداگانه باقی می‌ماند.' : 'برای فعال‌شدن این گزینه، مهاجرت پایگاه داده 026 باید اجرا شود.' ?></small></label>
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

<section class="favicon-settings-section">
<h2>فایکون مرورگر</h2>
<div class="favicon-settings-control">
<div class="favicon-upload-wrap">
<button type="button" class="favicon-dropzone" aria-label="انتخاب فایکون از کتابخانه رسانه">
<?php if ($faviconPreviewUrl !== ''): ?><img class="favicon-dropzone-image" src="<?= cms_escape($faviconPreviewUrl) ?>" data-fallback-src="<?= cms_escape($faviconPreviewFallbackUrl) ?>" alt="فایکون فعلی سایت"><?php else: ?><span class="favicon-dropzone-plus" aria-hidden="true">+</span><?php endif; ?>
</button>
<button type="button" class="favicon-delete-button" aria-label="حذف فایکون فعلی" title="حذف فایکون" <?= $faviconPreviewUrl === '' ? 'hidden' : '' ?>>×</button>
</div>
<?php if ($faviconStatus !== ''): ?><p class="hint favicon-settings-status" role="status"><?= cms_escape($faviconStatus) ?></p><?php endif; ?>
<div class="favicon-picker-dialog" hidden role="dialog" aria-modal="true" aria-label="انتخاب فایکون از کتابخانه رسانه">
<div class="favicon-picker-panel">
<header><strong>انتخاب فایکون از کتابخانه رسانه</strong><button type="button" class="favicon-picker-close" aria-label="بستن">×</button></header>
<input type="search" class="favicon-picker-search" maxlength="200" placeholder="جست‌وجوی تصویر…" aria-label="جست‌وجوی تصویر">
<p class="favicon-picker-status" role="status">در حال دریافت تصاویر…</p>
<div class="favicon-picker-grid"></div>
<button type="button" class="favicon-picker-more" hidden>تصاویر بیشتر</button>
</div>
</div>
<input type="checkbox" name="remove_favicon" value="1" class="favicon-remove-state" tabindex="-1" aria-hidden="true">
<input type="hidden" name="favicon_media_public_id" value="<?= cms_escape((string) ($settings['favicon_media_public_id'] ?? '')) ?>">
</div>
</section>

<footer><span class="hint">اطلاعات حساس مانند رمز عبور یا کلیدهای API در این بخش ذخیره نمی‌شوند.</span><button type="submit" data-save-indicator>ذخیره تنظیمات</button></footer>
</form>
</div>
<?php if ($multilingualEnabled): ?>
<section class="settings-tab-panel" data-settings-panel="languages" <?= $activeSettingsTab === 'languages' ? '' : 'hidden' ?>>
<div class="language-settings-panel">
<header><div><h2>زبان‌های سایت</h2><p class="hint">فارسی زبان اصلی است. زبان‌های موردنیاز را انتخاب کن؛ ترجمه محتواهای منتشرشده به‌صورت خودکار در صف قرار می‌گیرد.</p></div><span class="language-count"><?= cms_escape($activeLanguageCountFa) ?> زبان فعال</span></header>
<section class="panel language-translation-summary" aria-label="ترجمه محتوا">
<header><h3>ترجمه محتوا</h3><strong><?= cms_escape($formatTranslationCount($translationContentTotal)) ?> مورد</strong></header>
<p class="hint">برگه‌ها: <?= cms_escape($formatTranslationCount((int) $translationContentCounts['pages'])) ?> · مقاله‌ها: <?= cms_escape($formatTranslationCount((int) $translationContentCounts['articles'])) ?> · اجزای مشترک هدر، فوتر و منو: <?= cms_escape($formatTranslationCount((int) $translationContentCounts['shared'])) ?></p>
</section>
<form method="post" class="language-settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_languages">
<div class="language-options">
<?php foreach ($languageCatalog as $locale => $defaults): $saved = $languageOptions[$locale] ?? []; ?>
<?php
$queueState = $languageQueueStatus[$locale] ?? [];
$buildPending = (int) ($queueState['build_pending'] ?? 0) + (int) ($queueState['build_processing'] ?? 0);
$buildFailed = (int) ($queueState['build_failed'] ?? 0);
if (empty($saved['is_enabled'])) {
    $languageStatusText = 'غیرفعال';
} elseif (!empty($saved['is_public_ready']) && $buildFailed > 0) {
    $languageStatusText = 'منتشر · خطای بروزرسانی خروجی ' . $buildFailed;
} elseif (!empty($saved['is_public_ready']) && $buildPending > 0) {
    $languageStatusText = 'منتشر · بروزرسانی خروجی ' . $buildPending;
} elseif (!empty($saved['is_public_ready'])) {
    $languageStatusText = 'منتشر';
} elseif ($buildFailed > 0) {
    $languageStatusText = 'نیازمند تلاش مجدد · ' . $buildFailed;
} elseif ($buildPending > 0) {
    $languageStatusText = 'در حال ساخت خروجی · ' . $buildPending;
} else {
    $languageStatusText = 'در انتظار تکمیل';
}
?>
<label class="language-option">
<input type="checkbox" name="target_locales[]" value="<?= cms_escape($locale) ?>" <?= !empty($saved['is_enabled']) ? 'checked' : '' ?>>
<span class="language-option-meta"><strong><?= cms_escape($defaults['native_name']) ?></strong><small dir="ltr"><?= cms_escape($locale) ?></small></span>
<small class="language-option-status <?= $buildFailed > 0 ? 'has-failure' : (!empty($saved['is_public_ready']) ? 'is-ready' : '') ?>"><?= cms_escape($languageStatusText) ?></small>
</label>
<?php endforeach; ?>
</div>
<footer><p class="hint">با غیرفعال‌کردن زبان، خروجی عمومی آن متوقف می‌شود؛ ترجمه‌های ذخیره‌شده حذف نخواهند شد.</p><button type="submit" data-save-indicator>ذخیره زبان‌ها</button></footer>
</form>
</div>
<?php if ($translationDrafts !== []): ?>
<section class="panel language-drafts-panel">
<header><h3>پیش‌نویس‌های ترجمهٔ آمادهٔ بازبینی</h3><span><?= count($translationDrafts) ?> مورد</span></header>
<p class="hint">این فایل‌ها در فضای خصوصی ساخته شده‌اند و تا تأیید و همگام‌سازی، جایگزین نسخهٔ منتشرشده نمی‌شوند.</p>
<ul>
<?php foreach ($translationDrafts as $draft): ?>
<li>
<div>
<strong><?= cms_escape((string) ($draft['source_title'] ?? $draft['slug'] ?? 'محتوا')) ?></strong>
<small><?= ($draft['content_type'] ?? 'page') === 'article' ? 'مقاله' : 'برگه' ?></small>
<small dir="ltr"><?= cms_escape((string) $draft['locale']) ?></small>
<?php if (is_string($draft['pending_section_ids'] ?? null) && $draft['pending_section_ids'] !== ''): ?>
<small>سکشن‌های نیازمند ترجمه: <code dir="ltr"><?= cms_escape((string) $draft['pending_section_ids']) ?></code></small>
<?php else: ?>
<small>سکشن‌ها از حافظهٔ تأییدشده آماده‌اند؛ متادیتا و خروجی نهایی نیازمند بازبینی است.</small>
<?php endif; ?>
</div>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/multilingual-draft.php?source_id=' . rawurlencode((string) $draft['source_content_id']) . '&locale=' . rawurlencode((string) $draft['locale'])) ?>">دریافت HTML پیش‌نویس</a>
</li>
<?php endforeach; ?>
</ul>
</section>
<?php endif; ?>
<?php if ($sharedTranslationSources !== []): ?>
<section class="panel shared-translation-panel">
<header><h3>ترجمهٔ هدر، فوتر، منو و متن‌های مشترک</h3><span><?= count($sharedTranslationSources) ?> عبارت</span></header>
<p class="hint">ترجمه‌ها بر اساس متن فارسی جاری ذخیره می‌شوند و پس از ذخیره، فقط کش مشترک همان زبان برای بازسازی در صف قرار می‌گیرد.</p>
<?php if (($_GET['shared_saved'] ?? '') === '1'): ?><p class="success-message">ترجمه ذخیره شد و بازسازی زبان در صف قرار گرفت.</p><?php endif; ?>
<?php if (in_array((string) ($_GET['shared_error'] ?? ''), ['stale', 'invalid'], true)): ?><p class="error-message">ترجمه ذخیره نشد؛ متن فارسی یا اعتبار ترجمه تغییر کرده است. صفحه را تازه‌سازی و دوباره بررسی کنید.</p><?php endif; ?>
<?php foreach ($enabledTargetLocales as $sharedLocale): $sharedLocaleLabel = (string) ($languageCatalog[$sharedLocale]['native_name'] ?? $languageOptions[$sharedLocale]['native_name'] ?? $sharedLocale); ?>
<details class="shared-translation-locale">
<summary><?= cms_escape($sharedLocaleLabel) ?> · <?= count($sharedTranslationSources) ?> عبارت</summary>
<div class="shared-translation-list">
<?php foreach ($sharedTranslationSources as $sharedSource): ?>
<?php
$sharedKey = (string) ($sharedSource['key'] ?? '');
$sharedText = (string) ($sharedSource['source'] ?? '');
$sharedHash = hash('sha256', $sharedText);
$sharedRow = $sharedTranslationValues[$sharedLocale][$sharedKey] ?? null;
$sharedValue = is_array($sharedRow)
    && ($sharedRow['status'] ?? '') === 'approved'
    && is_string($sharedRow['source_hash'] ?? null)
    && hash_equals($sharedHash, (string) $sharedRow['source_hash'])
    ? (string) ($sharedRow['translation'] ?? '') : '';
?>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/shared-translation-save.php') ?>" class="shared-translation-row">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="locale" value="<?= cms_escape($sharedLocale) ?>">
<input type="hidden" name="component_key" value="<?= cms_escape($sharedKey) ?>">
<input type="hidden" name="source_hash" value="<?= cms_escape($sharedHash) ?>">
<div class="shared-source-copy">
<small dir="ltr"><?= cms_escape($sharedKey) ?></small>
<p><?= cms_escape($sharedText) ?></p>
</div>
<label>ترجمهٔ <?= cms_escape($sharedLocaleLabel) ?>
<textarea name="translation" rows="2" maxlength="65535" required dir="<?= cms_escape((string) ($languageOptions[$sharedLocale]['direction'] ?? 'ltr')) ?>" placeholder="ترجمه را وارد کنید"><?= cms_escape($sharedValue) ?></textarea>
</label>
<div class="shared-translation-actions">
<small><?= $sharedValue !== '' ? 'ترجمهٔ تأییدشده' : 'نیازمند ترجمه' ?></small>
<button type="submit" class="secondary-button">ذخیره و بازسازی</button>
</div>
</form>
<?php endforeach; ?>
</div>
</details>
<?php endforeach; ?>
<p class="hint">در HTML سفارشی هدر و فوتر، شناسهٔ فعلی عبارت‌ها بر اساس ترتیب متن‌هاست؛ تغییر ساختار HTML ممکن است بعضی ترجمه‌های قدیمی را نیازمند ثبت دوباره کند.</p>
</section>
<?php endif; ?>

</section>
<?php endif; ?>
<section class="settings-tab-panel" data-settings-panel="connections" <?= $activeSettingsTab === 'connections' ? '' : 'hidden' ?>>
<div class="connections-grid">
<section class="panel connection-panel settings-social-card">
<?php $openaiConnected = !empty($openaiConfig['enabled']) && !empty($openaiConfig['api_key']) && !empty($openaiConfig['tested_at']); ?>
<div class="connection-card-title"><h2>اتصال OpenAI API</h2><span class="connection-indicator <?= $openaiConnected ? 'is-connected' : 'is-disconnected' ?>" role="img" aria-label="<?= $openaiConnected ? 'متصل' : 'قطع' ?>"></span></div>
<form method="post" class="settings-form" autocomplete="off">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="toggle_openai_connection">
<div class="fields">
<label>کلید API<input type="password" name="openai_api_key" data-secret-reveal="openai" dir="ltr" autocomplete="new-password" maxlength="4096" value="" placeholder="<?= empty($openaiConfig['api_key']) ? 'کلید OpenAI' : '••••••••••••••••' ?>" aria-label="کلید API؛ برای حفظ کلید ذخیره‌شده خالی بگذار"></label>
<label>مدل اجرا
<select name="openai_model" <?= $openaiConnected ? 'disabled' : '' ?>>
<?php foreach (cms_openai_models() as $modelId => $modelLabel): ?>
<option value="<?= cms_escape($modelId) ?>" <?= ($openaiConfig['model'] ?? 'gpt-6-luna') === $modelId ? 'selected' : '' ?>><?= cms_escape($modelLabel) ?> · <?= cms_escape($modelId) ?></option>
<?php endforeach; ?>
</select></label>
</div>
<button type="submit" class="<?= $openaiConnected ? 'danger-button' : '' ?>" data-save-indicator><?= $openaiConnected ? 'قطع اتصال' : 'ذخیره اتصال' ?></button>
</form>
<div class="hint">مصرف ثبت‌شده: <?= (int)$openaiUsage['requests'] ?> درخواست · ورودی <?= number_format((int)$openaiUsage['input_tokens']) ?> توکن · خروجی <?= number_format((int)$openaiUsage['output_tokens']) ?> توکن · هزینه تخمینی <?= number_format((float)$openaiUsage['estimated_usd'], 6) ?> دلار</div>

</section>
<section class="panel connection-panel settings-social-card">
<?php $cloudflareConnected = !empty($cloudflareStatus['connected']) && !empty($cloudflareConfig['worker_url']) && !empty($cloudflareConfig['telegram_gateway_key']); ?>
<div class="connection-card-title"><h2>اتصال Cloudflare</h2><span class="connection-indicator <?= $cloudflareConnected ? 'is-connected' : 'is-disconnected' ?>" role="img" aria-label="<?= $cloudflareConnected ? 'متصل' : 'قطع' ?>"></span></div>
<form method="post" class="settings-form" autocomplete="off">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="toggle_cloudflare_connection">
<div class="fields">
<label>آدرس Cloudflare<input name="worker_url" type="url" dir="ltr" autocomplete="url" autocapitalize="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" value="<?= cms_escape((string)$cloudflareConfig['worker_url']) ?>" placeholder="https://kavehai.lexounwp.workers.dev" maxlength="500" required></label>
<label class="connection-secret">کلید مشترک Gateway برای تلگرام و Google Proxy (مقدار Secret با نام GATEWAY_KEY در Cloudflare)<span class="secret-input-wrap"><input id="cloudflare-key" name="telegram_gateway_key" type="password" data-secret-reveal="cloudflare" dir="ltr" autocomplete="new-password" data-form-type="other" data-lpignore="true" data-1p-ignore="true" spellcheck="false" maxlength="4096" value="" placeholder="<?= $cloudflareConfig['telegram_gateway_key'] !== '' ? '••••••••••••••••' : 'مقدار Secret با نام GATEWAY_KEY را وارد کن' ?>"></span></label>
</div>
<button type="submit" class="<?= $cloudflareConnected ? 'danger-button' : '' ?>" data-save-indicator><?= $cloudflareConnected ? 'قطع اتصال' : 'ذخیره اتصال' ?></button>
</form>
</section>
<?php
$githubConnectionStatus = ['connected' => false, 'account' => '', 'updated_at' => '', 'last_checked_at' => ''];
try { $githubConnectionStatus = cms_github_connection_status(); }
catch (Throwable $exception) { error_log('Central GitHub connection status unavailable: ' . get_class($exception)); }
$githubConnectionAction = CMS_BASE_PATH . '/admin/github.php';
?>
<section class="panel connection-panel settings-social-card">
    <?php $githubConnected = !empty($githubConnectionStatus['connected']); ?>
    <div class="connection-card-title"><h2>اتصال GitHub</h2><span class="connection-indicator <?= $githubConnected ? 'is-connected' : 'is-disconnected' ?>" role="img" aria-label="<?= $githubConnected ? 'متصل' : 'قطع' ?>"></span></div>
    <form method="post" action="<?= cms_escape($githubConnectionAction) ?>" class="settings-form" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
        <input type="hidden" name="action" value="toggle_github_connection">
        <input type="hidden" name="return_to_settings" value="1">
        <label>توکن دسترسی GitHub<input type="password" name="github_token" data-secret-reveal="github" dir="ltr" autocomplete="new-password" spellcheck="false" maxlength="4096" value="" placeholder="<?= $githubConnected ? '••••••••••••••••' : 'توکن با دسترسی Contents مخزن مقصد' ?>" aria-label="توکن GitHub؛ برای حفظ توکن ذخیره‌شده خالی بگذار"></label>
        <button type="submit" class="<?= $githubConnected ? 'danger-button' : '' ?>" data-save-indicator><?= $githubConnected ? 'قطع اتصال' : 'ذخیره اتصال' ?></button>
    </form>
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
<section class="panel connection-panel settings-social-card google-connection-panel">
    <div class="connection-card-title"><h2>اتصال Google Analytics و Search Console</h2><span class="connection-indicator <?= $googleConnected ? 'is-connected' : 'is-disconnected' ?>" role="img" aria-label="<?= $googleConnected ? 'متصل' : 'قطع' ?>"></span></div>
    <form method="post" action="<?= cms_escape($googleFormAction) ?>" class="settings-form" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
        <input type="hidden" name="return_to_settings" value="1">
        <div class="fields">
            <label>آدرس سایت<input name="site_url" type="text" dir="ltr" value="<?= cms_escape((string)($googleReportsConfig['site_url'] ?? '')) ?>" placeholder="https://example.com" required></label>
            <label style="display:none">نوع مالکیت Search Console<select name="gsc_property_type"><option value="url-prefix" <?= ($googleReportsConfig['gsc_property_type'] ?? 'url-prefix') === 'url-prefix' ? 'selected' : '' ?>>آدرس دقیق سایت (URL Prefix)</option><option value="domain" <?= ($googleReportsConfig['gsc_property_type'] ?? 'url-prefix') === 'domain' ? 'selected' : '' ?>>کل دامنه (Domain)</option></select></label>
            <label>ایمیل حساب گوگل<input name="google_email" type="email" dir="ltr" value="<?= cms_escape((string)($googleReportsConfig['google_email'] ?? '')) ?>" placeholder="name@gmail.com"></label>
            <label>OAuth Client ID<input name="oauth_client_id" type="password" dir="ltr" autocomplete="off" value="<?= cms_escape((string)($googleReportsConfig['oauth_client_id'] ?? '')) ?>" placeholder="Client ID"></label>
            <label>OAuth Client Secret<input name="oauth_client_secret" type="password" data-secret-reveal="google" dir="ltr" autocomplete="new-password" placeholder="<?= $googleSecretConfigured ? '••••••••••••••••' : 'Client Secret' ?>" data-masked-placeholder="<?= $googleSecretConfigured ? '••••••••••••••••' : 'Client Secret' ?>"></label>
            <label>Authorized Redirect URI<input name="redirect_uri" dir="ltr" value="<?= cms_escape($googleRedirectDefault) ?>" placeholder="<?= cms_escape($googleRedirectPlaceholder) ?>"></label>
        </div>
        <?php if ($googleConnected && $googleProperties !== []): ?>
        <label style="display:none">Property آنالیتیکس
            <select name="property_id">
                <option value="">انتخاب یا حفظ Property فعلی</option>
                <?php foreach ($googleProperties as $property): if (!is_array($property)) continue; ?>
                <option value="<?= cms_escape((string)($property['id'] ?? '')) ?>" <?= (string)($googleReportsConfig['selected_ga4_property'] ?? '') === (string)($property['id'] ?? '') ? 'selected' : '' ?>><?= cms_escape((string)($property['display_name'] ?? 'GA4')) ?> — <?= cms_escape((string)($property['account'] ?? '')) ?> (<?= cms_escape((string)($property['id'] ?? '')) ?>)</option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>
        <footer>
            <span class="hint" style="display:none">Client Secret در صفحه نمایش داده نمی‌شود؛ برای حفظ آن کادر را خالی بگذار.</span>
            <?php if (!$googleConnected): ?>
            <button type="submit" name="operation" value="connect_google" <?= empty($googleReportsConfig['oauth_client_id']) || !$googleSecretConfigured || $googleRedirectDefault === '' ? 'disabled' : '' ?>>ذخیره و اتصال</button>
            <?php else: ?>
            <?php if ($googleProperties !== []): ?><button type="submit" name="action" value="save_ga4_property" style="display:none">ذخیره Property</button><?php endif; ?>
            <button type="submit" name="action" value="refresh_google_properties" style="display:none">به‌روزرسانی دسترسی‌های گوگل</button>
            
            <button type="submit" name="action" value="disconnect_google" class="danger-button" style="display:block;width:100%">قطع اتصال</button>
            <?php endif; ?>
        </footer>
    </form>
</section>
<?php endif; ?>
</div>
<section class="panel settings-social-panel">
<?php if ($contentStudioInstalled && !$contentStudioAvailable): ?><?php endif; ?>

<?php $socialProducerTokenStatus = []; if (!$contentStudioInstalled) { try { $socialProducerTokenStatus = cms_social_producer_token_read(); } catch (Throwable $exception) { $error = $error !== '' ? $error : 'خواندن وضعیت کلید دریافت صف ناموفق بود.'; error_log('Social producer token status read failed: ' . get_class($exception)); } } ?>
<?php if (!$contentStudioInstalled): ?>
<div class="social-producer-token">
    <div><strong>کلید دریافت پست از مرکز عملیات</strong></div>
    <?php if (!empty($socialProducerTokenStatus['last_four'])): ?><span class="hint">کلید فعال ····<?= cms_escape((string)$socialProducerTokenStatus['last_four']) ?></span><?php else: ?><span class="hint">هنوز کلیدی ساخته نشده است.</span><?php endif; ?>
    <?php if ($socialProducerTokenOnce !== ''): ?><label>کلید جدید — فقط همین بار نمایش داده می‌شود<input type="text" dir="ltr" readonly value="<?= cms_escape($socialProducerTokenOnce) ?>" onclick="this.select()"></label><?php endif; ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="rotate_social_producer_token"><button type="submit" class="secondary-button"><?= !empty($socialProducerTokenStatus['last_four']) ? 'ساخت و جایگزینی کلید دریافت' : 'ساخت کلید دریافت' ?></button></form>
</div>
<?php endif; ?>
<div class="settings-social-head"><div><h2>اتصال شبکه‌های اجتماعی</h2></div></div>
<form method="post" class="settings-social-form" autocomplete="off">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save_social_connections">
<div class="settings-social-grid">
<?php foreach (cms_social_platforms() as $platform => $meta): $saved = $socialConnections[$platform] ?? []; $instagram = $platform === 'instagram'; ?>
<article class="settings-social-card">
<div class="settings-social-card-head"><strong><?= cms_escape($meta['label']) ?></strong><span class="connection-indicator <?= !empty($saved['configured']) && !empty($saved['enabled']) ? 'is-connected' : 'is-disconnected' ?>" role="img" aria-label="<?= !empty($saved['configured']) && !empty($saved['enabled']) ? 'متصل' : 'قطع' ?>"></span></div>
<label class="settings-social-toggle"><input type="checkbox" name="channels[<?= cms_escape($platform) ?>][enabled]" value="1" <?= !empty($saved['enabled']) ? 'checked' : '' ?>><span>فعال‌سازی انتشار در این شبکه</span></label>
<label><?= $instagram ? 'شناسه حساب اینستاگرام' : 'شناسه یا آیدی کانال' ?>
<?php if ($instagram && !empty($saved['accounts'])): ?><select name="channels[<?= cms_escape($platform) ?>][account_id]"><option value="">انتخاب حساب اینستاگرام</option><?php foreach ($saved['accounts'] as $account): ?><option value="<?= cms_escape((string) $account['id']) ?>" <?= (string) ($saved['target'] ?? '') === (string) $account['id'] ? 'selected' : '' ?>><?= cms_escape((string) ($account['username'] ?? $account['display_name'] ?? $account['id'])) ?> · <?= cms_escape((string) $account['id']) ?></option><?php endforeach; ?></select>
<?php else: ?><input name="channels[<?= cms_escape($platform) ?>][<?= $instagram ? 'account_id' : 'channel_id' ?>]" dir="ltr" maxlength="512" value="<?= cms_escape((string) ($saved['target'] ?? '')) ?>" placeholder="<?= $instagram ? 'شناسه حساب از Chirpie' : 'شناسه کانال یا Chat ID' ?>"><?php endif; ?></label>
<label><?= $instagram ? 'کلید API سرویس Chirpie' : 'توکن ربات / سرویس' ?><input type="password" name="channels[<?= cms_escape($platform) ?>][<?= $instagram ? 'api_key' : 'token' ?>]" dir="ltr" maxlength="4096" autocomplete="new-password" placeholder="<?= !empty($saved['configured']) ? 'کلید ذخیره شده؛ برای حفظ آن خالی بگذار' : 'کلید اتصال را وارد کن' ?>"></label>
<?php if ($instagram): ?><button class="secondary-button settings-social-refresh" type="submit" form="instagram-accounts-refresh" style="width:100%">دریافت حساب‌های فعال اینستاگرام از Chirpie</button><?php else: ?><button class="secondary-button settings-social-test" type="submit" name="test_platform" value="<?= cms_escape($platform) ?>" <?= empty($saved['configured']) ? 'disabled' : '' ?>>ارسال پیام آزمایشی</button><?php endif; ?>
<?php if (!empty($saved['configured'])): ?>
<label class="settings-social-disconnect-confirm"><input type="checkbox" name="confirm_disconnect_platform[<?= cms_escape($platform) ?>]" value="yes"> حذف اطلاعات این اتصال را تأیید می‌کنم</label>
<button class="danger-button settings-social-disconnect" type="submit" name="disconnect_platform" value="<?= cms_escape($platform) ?>">قطع اتصال <?= cms_escape($meta['label']) ?></button>
<?php endif; ?>
</article>
<?php endforeach; ?>
</div>
<footer><span class="hint">کلیدهای محرمانه در این صفحه نمایش داده نمی‌شوند.</span><button type="submit" data-save-indicator>ذخیره اتصال شبکه‌ها</button></footer>
</form>
<form id="instagram-accounts-refresh" method="post" class="settings-social-refresh" aria-hidden="true"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="refresh_instagram_accounts"></form>
</section>
<?php if ($contentStudioAvailable): ?>
<section class="panel connection-panel settings-social-card producer-destination-panel" style="display:none">
    <div><h2>اتصال مرکز عملیات به سایت آنلاین</h2></div>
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

<section class="settings-tab-panel site-sync-panel" data-settings-panel="site_sync" <?= $activeSettingsTab === 'site_sync' ? '' : 'hidden' ?>>
<header><div><p class="eyebrow">همگام‌سازی کنترل‌شده دو نصب Kaveh</p><h2>همگام‌سازی سایت</h2><p class="hint">دو نصب را با کلیدهای API مستقل متصل کن؛ تغییرات را مقایسه کن و فقط رکوردهای انتخاب‌شده را در هر جهت اعمال کن. رمزها، کاربران و تنظیمات محرمانه نصب منتقل نمی‌شوند.</p></div></header>
<?php if ($siteSyncNotice !== ''): ?><p class="notice success" role="status"><?= cms_escape($siteSyncNotice) ?></p><?php endif; ?>
<?php if ($siteSyncError !== ''): ?><p class="notice error" role="alert"><?= cms_escape($siteSyncError) ?></p><?php endif; ?>
<?php if (!$siteSyncReady): ?><p class="notice warning" role="status">برای فعال‌سازی API همگام‌سازی، ابتدا مهاجرت دیتابیس ۰۲۵ را اجرا کن. تا آن زمان عملیات عادی CMS بدون تغییر کار می‌کند.</p><?php endif; ?>
<?php if ($siteSyncKeyOnce !== ''): ?>
<section class="site-sync-key-once" role="status">
<strong>کلید جدید «<?= cms_escape($siteSyncKeyLabelOnce) ?>» — فقط همین یک‌بار نمایش داده می‌شود</strong>
<p>این کلید را در تنظیمات اتصال سایت مقابل وارد کن. پس از بستن یا تازه‌سازی صفحه، امکان نمایش دوباره آن وجود ندارد.</p>
<div><input type="text" readonly dir="ltr" value="<?= cms_escape($siteSyncKeyOnce) ?>" data-site-sync-issued-key><button type="button" data-copy-issued-key>کپی کلید</button></div>
</section>
<?php endif; ?>
<section class="site-sync-connection">
<div class="site-sync-section-head"><div><h3>کلیدهای دسترسی این سایت</h3><p>کلیدی بساز تا نصب دیگر بتواند با سطح دسترسی مشخص به داده‌های این سایت متصل شود. کلید فقط یک‌بار نمایش داده می‌شود.</p></div></div>
<form method="post" class="site-sync-config-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="create_site_sync_api_key">
<label>نام کلید<input name="key_label" maxlength="120" required placeholder="مثلاً اتصال سایت لوکال"></label>
<div class="site-sync-scope-list">
<label><input type="checkbox" name="key_scopes[]" value="read" checked> خواندن و مقایسه</label>
<label><input type="checkbox" name="key_scopes[]" value="write" checked> اعمال تغییرات انتخاب‌شده</label>
<label><input type="checkbox" name="key_scopes[]" value="media:read" checked> دریافت فایل‌های رسانه</label>
<label><input type="checkbox" name="key_scopes[]" value="media:write" checked> ارسال و جایگزینی فایل‌های رسانه</label>
</div>
<footer><button type="submit" <?= $siteSyncReady ? '' : 'disabled' ?>>ساخت کلید API</button></footer>
</form>
<?php if ($siteSyncApiKeys !== []): ?>
<div class="site-sync-api-keys">
<?php foreach ($siteSyncApiKeys as $apiKeyItem): ?>
<div class="site-sync-api-key-row">
<div><strong><?= cms_escape((string) $apiKeyItem['label']) ?></strong><small dir="ltr"><?= cms_escape((string) $apiKeyItem['key_id']) ?></small><small>دسترسی: <?= cms_escape(implode('، ', $apiKeyItem['scopes'])) ?></small><small>آخرین استفاده: <?= cms_escape((string) ($apiKeyItem['last_used_at'] ?? 'هنوز استفاده نشده')) ?></small></div>
<?php if ($apiKeyItem['revoked_at'] === null): ?>
<form method="post" data-confirm-message="این کلید API فوراً لغو شود؟">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="revoke_site_sync_api_key"><input type="hidden" name="key_id" value="<?= (int) $apiKeyItem['id'] ?>">
<button type="submit" class="danger-button">لغو کلید</button>
</form>
<?php else: ?><span class="site-sync-state is-disconnected">لغوشده</span><?php endif; ?>
</div>
<?php endforeach; ?>
</div>
<?php else: ?><p class="hint">هنوز کلید API ساخته نشده است.</p><?php endif; ?>
</section>
<section class="site-sync-connection">
<div class="site-sync-section-head"><div><h3>اتصال به سایت مقابل</h3><p>برای اتصال لوکال به هاست، کلید را در نصب هاست بساز و همین‌جا در نصب لوکال وارد کن. از همین پنل می‌توانی هم اطلاعات را ارسال کنی و هم دریافت؛ نیازی نیست هاست به آدرس localhost دسترسی داشته باشد.</p></div><span class="site-sync-state <?= $siteSyncConfig['configured'] ? 'is-connected' : 'is-disconnected' ?>"><?= $siteSyncConfig['configured'] ? 'اتصال تنظیم شده' : 'بدون اتصال' ?></span></div>
<form method="post" class="site-sync-config-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="save_site_sync_peer">
<label>نام سایت مقابل<input name="peer_name" maxlength="120" value="<?= cms_escape($siteSyncConfig['peer_name']) ?>" placeholder="مثلاً سایت آنلاین"></label>
<label>مبدأ سایت مقابل<input name="peer_url" type="url" required maxlength="2048" value="<?= cms_escape($siteSyncConfig['peer_url']) ?>" placeholder="https://example.com"></label>
<label class="site-sync-secret-field">کلید API سایت مقابل<input name="peer_api_key" type="password" required minlength="47" maxlength="47" pattern="ssk_[A-Za-z0-9_-]{43}" autocomplete="new-password" placeholder="ssk_…"></label>
<p class="hint">کلید در فایل خصوصی خارج از پوشه عمومی ذخیره می‌شود. فقط HTTPS پذیرفته می‌شود و کلید در URL یا گزارش‌ها قرار نمی‌گیرد.</p>
<footer><button type="submit">ذخیره اتصال</button></footer>
</form>
<?php if ($siteSyncConfig['configured']): ?>
<div class="site-sync-connection-actions"><button type="button" data-site-sync-test <?= $siteSyncReady ? '' : 'disabled' ?>>آزمایش اتصال</button>
<form method="post" data-confirm-message="اتصال سایت مقابل حذف شود؟"><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="disconnect_site_sync_peer"><button type="submit" class="danger-button">قطع اتصال</button></form></div>
<?php endif; ?>
</section>
<section class="site-sync-workspace">
<div class="site-sync-section-head"><div><h3>مقایسه تغییرات</h3><p>ابتدا تغییرات هر دو نصب و نسخه رکوردها دریافت می‌شود. انتقال فقط پس از انتخاب و تأیید انجام خواهد شد.</p></div><button type="button" data-site-sync-scan <?= $siteSyncConfig['configured'] && $siteSyncReady ? '' : 'disabled' ?>>بررسی تفاوت‌ها</button></div>
<p class="site-sync-status" data-site-sync-status role="status">برای شروع، اتصال سایت مقابل را ذخیره و آزمایش کن.</p>
<div class="site-sync-review" data-site-sync-review hidden>
<div class="site-sync-review-head"><strong data-site-sync-summary>تغییرات پیدا شده</strong><span class="site-sync-review-note">هیچ موردی از پیش انتخاب نشده است.</span></div>
<div class="site-sync-change-list" data-site-sync-change-list></div>
<div class="site-sync-actions"><button type="button" data-site-sync-send>ارسال به سایت مقابل</button><button type="button" data-site-sync-receive>دریافت از سایت مقابل</button></div>
<p class="hint">تعارض حذف و ویرایش خودکار حل نمی‌شود. نسخه مقصد هنگام اعمال دوباره بررسی می‌شود؛ اگر پس از مقایسه تغییر کرده باشد، عملیات متوقف خواهد شد.</p>
</div>
</section>
<section class="site-sync-history"><h3>گزارش عملیات اخیر</h3>
<?php
$syncHistoryPath = cms_site_sync_workspace()['history'] . DIRECTORY_SEPARATOR . gmdate('Y-m') . '.jsonl';
$syncHistoryLines = [];
if (!is_link($syncHistoryPath) && is_file($syncHistoryPath)) {
    $rawHistory = file($syncHistoryPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (is_array($rawHistory)) $syncHistoryLines = array_slice(array_reverse($rawHistory), 0, 10);
}
?>
<?php if ($syncHistoryLines === []): ?><p class="hint">هنوز عملیاتی ثبت نشده است.</p><?php else: ?>
<ul><?php foreach ($syncHistoryLines as $historyLine): $historyItem = json_decode($historyLine, true); if (!is_array($historyItem)) continue; ?>
<li><span><?= cms_escape((string) ($historyItem['action'] ?? '')) ?></span><time><?= cms_escape((string) ($historyItem['at'] ?? '')) ?></time><b><?= ($historyItem['result'] ?? '') === 'success' ? 'موفق' : 'ناموفق' ?></b><small><?= cms_escape((string) ($historyItem['items'] ?? 0)) ?> مورد</small></li>
<?php endforeach; ?></ul><?php endif; ?>
</section>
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
