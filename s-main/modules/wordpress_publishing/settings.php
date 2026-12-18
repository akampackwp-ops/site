<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

function wp_settings_json(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function wp_settings_protect_logo_directory(string $directory, bool $create = false): ?string
{
    $uploadsRoot = APP_ROOT . '/user_uploads';
    $userRoot = dirname($directory);
    if (is_link($uploadsRoot) || is_link($userRoot) || is_link($directory)) {
        throw new RuntimeException('مسیر لوگوی برند شامل پیوند نمادین است.');
    }
    if (!is_dir($directory)) {
        if (!$create) return null;
        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('ساخت پوشه لوگوی برند ناموفق بود.');
        }
    }
    $uploadsReal = realpath($uploadsRoot);
    $userReal = realpath($userRoot);
    $directoryReal = realpath($directory);
    if (!$uploadsReal || !$userReal || !$directoryReal
        || strpos($userReal, $uploadsReal . DIRECTORY_SEPARATOR) !== 0
        || strpos($directoryReal, $userReal . DIRECTORY_SEPARATOR) !== 0) {
        throw new RuntimeException('مسیر واقعی لوگوی برند خارج از پوشه کاربر است.');
    }
    $denyFile = $directory . DIRECTORY_SEPARATOR . '.htaccess';
    if (is_link($denyFile)) throw new RuntimeException('فایل محافظ لوگوی برند معتبر نیست.');
    if (!is_file($denyFile)) {
        $rules = "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
        $handle = @fopen($denyFile, 'x');
        if ($handle) {
            try {
                $offset = 0;
                while ($offset < strlen($rules)) {
                    $written = fwrite($handle, substr($rules, $offset));
                    if ($written === false || $written === 0) throw new RuntimeException('نوشتن فایل محافظ لوگوی برند ناقص ماند.');
                    $offset += $written;
                }
                if (!fflush($handle)) throw new RuntimeException('ثبت فایل محافظ لوگوی برند ناموفق بود.');
            } catch (Throwable $e) {
                fclose($handle);
                @unlink($denyFile);
                throw $e;
            }
            fclose($handle);
            if (!@chmod($denyFile, 0644)) throw new RuntimeException('تنظیم مجوز فایل محافظ لوگوی برند ناموفق بود.');
        } elseif (!is_file($denyFile)) {
            throw new RuntimeException('محافظت از پوشه لوگوی برند ناموفق بود.');
        }
    }
    if (is_link($denyFile) || !is_file($denyFile)) throw new RuntimeException('فایل محافظ لوگوی برند معتبر نیست.');
    $denyRules = @file_get_contents($denyFile);
    if (!is_string($denyRules) || !str_contains($denyRules, 'Require all denied') || !str_contains($denyRules, 'Deny from all')) {
        throw new RuntimeException('قوانین محافظت از پوشه لوگوی برند معتبر نیستند.');
    }
    return $directoryReal;
}

if (!$pdo instanceof PDO) {
    wp_settings_json(500, ['success' => false, 'message' => 'دیتابیس در دسترس نیست؛ تغییرات ذخیره نشد.']);
}
auth_ensure_schema($pdo);
$currentUser = auth_current_user($pdo);
if (!$currentUser) {
    wp_settings_json(401, ['success' => false, 'message' => 'برای دسترسی وارد حساب کاربری شوید.']);
}
$userId = (int)$currentUser['id'];

try {
    $siteUrl = rtrim(trim(tenant_setting_get($pdo, $userId, 'wp_site_url')), '/');
    $siteKey = tenant_site_key($pdo, $userId, $siteUrl);

    $pdo->exec("CREATE TABLE IF NOT EXISTS wp_publishing_settings (
        user_id BIGINT UNSIGNED NOT NULL,
        site_key CHAR(64) NOT NULL,
        site_topic VARCHAR(180) NOT NULL,
        site_description TEXT NOT NULL,
        keywords TEXT NOT NULL,
        language VARCHAR(80) NOT NULL DEFAULT 'fa',
        updated_at DATETIME NOT NULL,
        PRIMARY KEY (user_id, site_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $detailsColumn = $pdo->query("SHOW COLUMNS FROM wp_publishing_settings LIKE 'profile_details'")->fetch(PDO::FETCH_ASSOC);
    if (!$detailsColumn) $pdo->exec("ALTER TABLE wp_publishing_settings ADD COLUMN profile_details LONGTEXT NULL AFTER language");

    // Migrate the old shared table to per-account rows without deleting existing data.
    $userIdColumn = $pdo->query("SHOW COLUMNS FROM wp_publishing_settings LIKE 'user_id'")->fetch(PDO::FETCH_ASSOC);
    if (!$userIdColumn) {
        $pdo->exec("ALTER TABLE wp_publishing_settings ADD COLUMN user_id BIGINT UNSIGNED NOT NULL DEFAULT 0 FIRST");
        $pdo->exec("ALTER TABLE wp_publishing_settings DROP PRIMARY KEY, ADD PRIMARY KEY (user_id, site_key)");
    }

    // Preserve the former shared settings under the administrator account.
    $legacyOwnerStmt = $pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
    $legacyOwnerId = (int)$legacyOwnerStmt->fetchColumn();
    if ($legacyOwnerId > 0) {
        $legacyStmt = $pdo->prepare('UPDATE IGNORE wp_publishing_settings SET user_id = :admin_id WHERE user_id = 0');
        $legacyStmt->execute(['admin_id' => $legacyOwnerId]);
    }

    // Upgrade the column only when an older installation still has the shorter type.
    $column = $pdo->query("SHOW COLUMNS FROM wp_publishing_settings LIKE 'language'")->fetch(PDO::FETCH_ASSOC);
    if ($column && stripos((string)($column['Type'] ?? ''), 'varchar(80)') !== 0) {
        $pdo->exec("ALTER TABLE wp_publishing_settings MODIFY language VARCHAR(80) NOT NULL DEFAULT 'fa'");
    }

    if (($currentUser['role'] ?? '') === 'admin') {
        wp_settings_json(403, ['success' => false, 'message' => 'این بخش فقط در پنل کاربری در دسترس است.']);
    }

    $allowedLanguages = ['fa','en','ar','tr','de','fr','es','it','ru','zh','ja','pt','hi'];
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($method === 'GET') {
        $connectionSettings = [
            'wp_site_url' => tenant_setting_get($pdo, $userId, 'wp_site_url'),
            'wp_username' => tenant_setting_get($pdo, $userId, 'wp_username'),
            'has_application_password' => tenant_setting_get($pdo, $userId, 'wp_application_password') !== '',
        ];
        $settings = [
            'site_topic' => '',
            'site_description' => '',
            'keywords' => '',
            'language' => 'fa',
            'profile_details' => '{}',
        ];
        $stmt = $pdo->prepare('SELECT site_topic, site_description, keywords, language, profile_details FROM wp_publishing_settings WHERE user_id = :user_id AND site_key = :site');
        $stmt->execute(['user_id' => $userId, 'site' => $siteKey]);
        $saved = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($saved)) $settings = array_merge($settings, $saved);
        $profile = json_decode((string)($settings['profile_details'] ?? '{}'), true);
        $logoDir = dirname(__DIR__, 2) . '/user_uploads/user_' . $userId . '/brand_logo';
        $logoRoot = wp_settings_protect_logo_directory($logoDir, false);
        $logoName = is_array($profile) ? (string)($profile['brand_logo'] ?? '') : '';
        $candidateNames = [];
        if ($logoName !== '' && preg_match('/^brand\\.(png|jpg|webp)$/', $logoName)) {
            $candidateNames[] = $logoName;
        }
        // Recover the logo if its file exists but its profile reference was overwritten.
        foreach (['brand.png', 'brand.jpg', 'brand.webp'] as $candidate) {
            if (!in_array($candidate, $candidateNames, true)) $candidateNames[] = $candidate;
        }
        foreach ($candidateNames as $candidate) {
            $logoPath = $logoDir . '/' . $candidate;
            if (!$logoRoot || is_link($logoPath) || !is_file($logoPath) || !is_readable($logoPath)) continue;
            $logoReal = realpath($logoPath);
            if (!$logoReal || strpos($logoReal, $logoRoot . DIRECTORY_SEPARATOR) !== 0) continue;
            $logoHandle = @fopen($logoReal, 'rb');
            if (!$logoHandle) continue;
            try {
                $pathStat = @lstat($logoPath);
                $handleStat = @fstat($logoHandle);
                if (is_link($logoPath) || !is_array($pathStat) || !is_array($handleStat)
                    || (($pathStat['mode'] & 0170000) !== 0100000)
                    || (int)$pathStat['dev'] !== (int)$handleStat['dev']
                    || (int)$pathStat['ino'] !== (int)$handleStat['ino']
                    || (int)$handleStat['size'] < 1 || (int)$handleStat['size'] > 5 * 1024 * 1024) continue;
                $logoBytes = stream_get_contents($logoHandle, 5 * 1024 * 1024 + 1);
                $afterStat = @fstat($logoHandle);
                $pathAfterStat = @lstat($logoPath);
                if (!is_string($logoBytes) || strlen($logoBytes) !== (int)$handleStat['size']
                    || strlen($logoBytes) > 5 * 1024 * 1024
                    || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
                    || is_link($logoPath) || !is_array($pathAfterStat)
                    || (int)$pathAfterStat['dev'] !== (int)$handleStat['dev']
                    || (int)$pathAfterStat['ino'] !== (int)$handleStat['ino']) continue;
                $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($logoBytes);
                if (!in_array($mime, ['image/png','image/jpeg','image/webp'], true)) continue;
                $settings['brand_logo_data_url'] = 'data:' . $mime . ';base64,' . base64_encode($logoBytes);
            } finally {
                fclose($logoHandle);
            }
            if (is_array($profile) && ($profile['brand_logo'] ?? '') !== $candidate) {
                $profile['brand_logo'] = $candidate;
                $settings['profile_details'] = json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $repair = $pdo->prepare('UPDATE wp_publishing_settings SET profile_details = :profile WHERE user_id = :user_id AND site_key = :site');
                $repair->execute(['profile' => $settings['profile_details'], 'user_id' => $userId, 'site' => $siteKey]);
            }
            break;
        }
        wp_settings_json(200, ['success' => true, 'settings' => array_merge($settings, $connectionSettings)]);
    }

    if ($method !== 'POST') {
        header('Allow: GET, POST');
        wp_settings_json(405, ['success' => false, 'message' => 'درخواست نامعتبر است.']);
    }
    if (!csrf_is_valid(isset($_POST['csrf_token']) ? (string)$_POST['csrf_token'] : null)) {
        wp_settings_json(403, ['success' => false, 'message' => 'نشست فرم منقضی شده است؛ صفحه را تازه‌سازی کنید.']);
    }

    $submittedSiteUrl = trim((string)($_POST['wp_site_url'] ?? ''));
    $submittedWpUsername = trim((string)($_POST['wp_username'] ?? ''));
    $submittedWpPassword = trim((string)($_POST['wp_application_password'] ?? ''));
    if ($submittedSiteUrl !== '') {
        if (!filter_var($submittedSiteUrl, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($submittedSiteUrl, PHP_URL_SCHEME)), ['http', 'https'], true) || mb_strlen($submittedSiteUrl, 'UTF-8') > 500) {
            throw new InvalidArgumentException('آدرس وردپرس معتبر نیست؛ آدرس کامل با https:// وارد کنید.');
        }
        tenant_setting_set($pdo, $userId, 'wp_site_url', rtrim($submittedSiteUrl, '/'));
    }
    if ($submittedWpUsername !== '') {
        if (mb_strlen($submittedWpUsername, 'UTF-8') > 190) throw new InvalidArgumentException('نام کاربری وردپرس بیش از حد طولانی است.');
        tenant_setting_set($pdo, $userId, 'wp_username', $submittedWpUsername);
    }
    if ($submittedWpPassword !== '') {
        if (mb_strlen($submittedWpPassword, 'UTF-8') > 500) throw new InvalidArgumentException('رمز اتصال وردپرس بیش از حد طولانی است.');
        tenant_setting_set($pdo, $userId, 'wp_application_password', preg_replace('/\\s+/', '', $submittedWpPassword));
    }

    $siteUrl = rtrim(trim(tenant_setting_get($pdo, $userId, 'wp_site_url')), '/');
    $siteKey = tenant_site_key($pdo, $userId, $siteUrl);

    $topic = trim((string)($_POST['site_topic'] ?? ''));
    $description = trim((string)($_POST['site_description'] ?? ''));
    $keywords = trim((string)($_POST['keywords'] ?? ''));
    $language = trim((string)($_POST['language'] ?? 'fa'));
    $customLanguage = trim((string)($_POST['language_custom'] ?? ''));
    $detailFields = ['brand_name'=>180,'target_audience'=>700,'content_tone'=>300,'writing_style'=>300,'content_depth'=>300,'content_format'=>300,'brand_voice'=>300,'marketing_intensity'=>300,'image_style'=>80,'fact_uncertainty'=>300,'statistics_sources'=>300,'general_knowledge'=>300,'repetition'=>300,'unsupported_claims'=>300,'competitor_compare'=>300,'sales_cta'=>300,'technical_terms'=>300,'brand_frequency'=>300,'product_claims'=>300,'other_brands'=>300,'marketing_language'=>300,'political_content'=>300,'religious_content'=>300,'medical_content'=>300,'legal_financial_content'=>300,'controversial_content'=>300,'offtopic_content'=>300,'image_text'=>300,'image_logo'=>300,'product_visual_accuracy'=>300,'people_in_images'=>300,'illustration_style'=>300,'image_watermark'=>300,'reference_image_use'=>300,'external_competitor_links'=>300,'internal_links'=>300,'foreign_sources'=>300,'citations'=>300,'keyword_density'=>300,'headings'=>300,'faq_section'=>300,'external_urls'=>300,'confidential_data'=>300,'brand_promises'=>300,'language_mixing'=>300,'emoji_usage'=>300,'content_preferences'=>2000,'content_avoid'=>1500,'content_frequency'=>100,'use_product_images'=>1,'use_company_images'=>1,'use_brand_logo'=>1];
    $existingProfileStmt=$pdo->prepare('SELECT profile_details FROM wp_publishing_settings WHERE user_id=:uid AND site_key=:site');$existingProfileStmt->execute(['uid'=>$userId,'site'=>$siteKey]);$existingProfile=json_decode((string)$existingProfileStmt->fetchColumn(),true);if(!is_array($existingProfile))$existingProfile=[];
    $logoDir=dirname(__DIR__,2).'/user_uploads/user_'.$userId.'/brand_logo';
    wp_settings_protect_logo_directory($logoDir, false);
    if (($_POST['remove_brand_logo'] ?? '') === '1') {
        $storedLogo = (string)($existingProfile['brand_logo'] ?? '');
        if ($storedLogo !== '' && preg_match('/^brand\\.(png|jpg|webp)$/', $storedLogo)) {
            $storedPath = $logoDir . '/' . $storedLogo;
            if (is_link($storedPath)) throw new RuntimeException('فایل لوگوی برند پیوند نمادین است؛ حذف متوقف شد.');
            if (is_file($storedPath)) @unlink($storedPath);
        }
        unset($existingProfile['brand_logo']);
    }
    if(isset($_FILES['brand_logo'])&&($_FILES['brand_logo']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
        $upload=$_FILES['brand_logo'];
        $uploadTmp=(string)($upload['tmp_name']??'');
        $uploadSize=is_uploaded_file($uploadTmp)?@filesize($uploadTmp):false;
        if(($upload['error']??UPLOAD_ERR_OK)!==UPLOAD_ERR_OK||!is_uploaded_file($uploadTmp)||!is_int($uploadSize)||$uploadSize<1||$uploadSize>5*1024*1024)throw new InvalidArgumentException('لوگو معتبر نیست یا حجم آن بیش از ۵ مگابایت است.');
        $imageInfo=@getimagesize($uploadTmp);
        if(!is_array($imageInfo)||($imageInfo[0]??0)<1||($imageInfo[1]??0)<1||($imageInfo[0]??0)>6000||($imageInfo[1]??0)>6000||($imageInfo[0]*$imageInfo[1])>25000000)throw new InvalidArgumentException('ابعاد لوگو معتبر نیست یا بیش از حد مجاز است.');
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($uploadTmp);$ext=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'][$mime]??'';if($ext===''||($imageInfo['mime']??'')!==$mime)throw new InvalidArgumentException('فرمت لوگو باید PNG، JPG یا WebP معتبر باشد.');
        wp_settings_protect_logo_directory($logoDir, true);
        $logoName='brand.'.$ext;$dest=$logoDir.'/'.$logoName;if(!move_uploaded_file((string)$upload['tmp_name'],$dest))throw new RuntimeException('ذخیره لوگو ناموفق بود.');@chmod($dest,0600);foreach(['png','jpg','webp'] as $oldExt)if($oldExt!==$ext&&is_file($logoDir.'/brand.'.$oldExt))@unlink($logoDir.'/brand.'.$oldExt);$existingProfile['brand_logo']=$logoName;
    }
    $profileDetails = $existingProfile;
    foreach ($detailFields as $field=>$maxLength) {
        // Update only fields actually submitted by this form version.
        // This preserves legacy/future profile data when a field is not present in the current UI.
        if (!array_key_exists($field, $_POST)) continue;
        $value = trim((string)$_POST[$field]);
        if (in_array($field, ['use_product_images','use_company_images','use_brand_logo'], true)) $value = $value === '0' ? '0' : '1';
        if (mb_strlen($value, 'UTF-8') > $maxLength) throw new InvalidArgumentException('حجم یکی از اطلاعات تکمیلی بیش از حد مجاز است.');
        $profileDetails[$field] = $value;
    }

    $externalSitesRaw = trim((string)($_POST['external_link_sites'] ?? '[]'));
    $externalSites = json_decode($externalSitesRaw, true);
    if (!is_array($externalSites)) throw new InvalidArgumentException('فهرست وب‌سایت‌های پیشنهادی معتبر نیست.');
    $validatedExternalSites = [];
    foreach ($externalSites as $externalSite) {
        if (!is_string($externalSite)) continue;
        $externalSite = trim($externalSite);
        if ($externalSite === '') continue;
        if (!filter_var($externalSite, FILTER_VALIDATE_URL)
            || !in_array(strtolower((string)parse_url($externalSite, PHP_URL_SCHEME)), ['http', 'https'], true)
            || !filter_var((string)parse_url($externalSite, PHP_URL_HOST), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new InvalidArgumentException('یکی از آدرس‌های وب‌سایت پیشنهادی معتبر نیست.');
        }
        $externalSite = rtrim($externalSite, '/');
        if (!in_array($externalSite, $validatedExternalSites, true)) $validatedExternalSites[] = $externalSite;
    }
    if (count($validatedExternalSites) > 50) throw new InvalidArgumentException('حداکثر ۵۰ وب‌سایت پیشنهادی قابل ثبت است.');
    $profileDetails['external_link_sites'] = $validatedExternalSites;

    $profileDetailsJson = json_encode($profileDetails, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (mb_strlen($topic, 'UTF-8') > 180 || mb_strlen($description, 'UTF-8') > 2500 || mb_strlen($keywords, 'UTF-8') > 1000 || mb_strlen($customLanguage, 'UTF-8') > 80) {
        throw new InvalidArgumentException('حجم اطلاعات واردشده بیش از حد مجاز است.');
    }
    if ($language === 'other') {
        $language = $customLanguage !== '' ? $customLanguage : 'fa';
    } elseif (!in_array($language, $allowedLanguages, true)) {
        $language = 'fa';
    }


    $stmt = $pdo->prepare("INSERT INTO wp_publishing_settings (user_id, site_key, site_topic, site_description, keywords, language, profile_details, updated_at)
        VALUES (:user_id, :site, :topic, :description, :keywords, :language, :profile_details, NOW())
        ON DUPLICATE KEY UPDATE site_topic = VALUES(site_topic), site_description = VALUES(site_description),
            keywords = VALUES(keywords), language = VALUES(language), profile_details = VALUES(profile_details), updated_at = NOW()");
    $stmt->execute(['user_id' => $userId, 'site' => $siteKey, 'topic' => $topic, 'description' => $description, 'keywords' => $keywords, 'language' => $language, 'profile_details' => $profileDetailsJson]);
    wp_settings_json(200, ['success' => true, 'message' => 'تغییرات با موفقیت ذخیره شد.']);
} catch (InvalidArgumentException $e) {
    wp_settings_json(422, ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    $errorId = bin2hex(random_bytes(8));
    error_log('[WordPress publishing settings][' . $errorId . '] ' . $e->getMessage());
    wp_settings_json(500, ['success' => false, 'message' => 'ذخیره تنظیمات انجام نشد. شناسه پیگیری: ' . $errorId]);
}
