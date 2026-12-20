<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

function knowledge_image_json(int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function knowledge_image_open_lock(string $path, int $operation)
{
    if (is_link($path) || is_link(dirname($path))) throw new RuntimeException('فایل قفل تصاویر نمی‌تواند پیوند نمادین باشد.');
    $handle = @fopen($path, 'c');
    if (!$handle) throw new RuntimeException('باز کردن فایل قفل تصاویر ناموفق بود.');
    $pathStat = @lstat($path);
    $handleStat = @fstat($handle);
    if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
        || (($pathStat['mode'] & 0170000) !== 0100000)
        || (int)$pathStat['dev'] !== (int)$handleStat['dev']
        || (int)$pathStat['ino'] !== (int)$handleStat['ino']) {
        fclose($handle);
        throw new RuntimeException('فایل قفل تصاویر معتبر نیست.');
    }
    if (!flock($handle, $operation)) {
        fclose($handle);
        throw new RuntimeException('قفل تصاویر در دسترس نیست.');
    }
    $pathStat = @lstat($path);
    $handleStat = @fstat($handle);
    if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
        || (($pathStat['mode'] & 0170000) !== 0100000)
        || (int)$pathStat['dev'] !== (int)$handleStat['dev']
        || (int)$pathStat['ino'] !== (int)$handleStat['ino']) {
        flock($handle, LOCK_UN);
        fclose($handle);
        throw new RuntimeException('فایل قفل تصاویر پس از قفل‌گذاری تغییر کرده است.');
    }
    return $handle;
}

function knowledge_image_read_bounded_file(string $path, int $maxBytes): ?string {
    if ($maxBytes < 0 || is_link($path) || !is_file($path)) return null;
    $handle = @fopen($path, 'rb');
    if (!$handle) return null;
    try {
        $pathStat = @lstat($path); $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']
            || (int)$handleStat['size'] > $maxBytes) return null;
        $bytes = stream_get_contents($handle, $maxBytes + 1);
        $afterStat = @fstat($handle); $pathAfter = @lstat($path);
        if (!is_string($bytes) || strlen($bytes) !== (int)$handleStat['size'] || strlen($bytes) > $maxBytes
            || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
            || is_link($path) || !is_array($pathAfter)
            || (int)$pathAfter['dev'] !== (int)$handleStat['dev'] || (int)$pathAfter['ino'] !== (int)$handleStat['ino']) return null;
        return $bytes;
    } finally { fclose($handle); }
}
function knowledge_image_copy_legacy_file(string $source, string $destination): bool {
    if (is_link($source) || is_link(dirname($destination)) || file_exists($destination) || is_link($destination)) return false;
    $handle = @fopen($source, 'rb');
    if (!$handle) return false;
    $target = null;
    try {
        $sourceStat = @lstat($source); $handleStat = @fstat($handle);
        if (is_link($source) || !is_array($sourceStat) || !is_array($handleStat)
            || (($sourceStat['mode'] & 0170000) !== 0100000)
            || (int)$sourceStat['dev'] !== (int)$handleStat['dev']
            || (int)$sourceStat['ino'] !== (int)$handleStat['ino']
            || (int)$handleStat['size'] < 1 || (int)$handleStat['size'] > 800 * 1024) return false;
        $bytes = stream_get_contents($handle, 800 * 1024 + 1);
        $afterStat = @fstat($handle); $sourceAfter = @lstat($source);
        if (!is_string($bytes) || strlen($bytes) !== (int)$handleStat['size'] || strlen($bytes) > 800 * 1024
            || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
            || is_link($source) || !is_array($sourceAfter)
            || (int)$sourceAfter['dev'] !== (int)$handleStat['dev'] || (int)$sourceAfter['ino'] !== (int)$handleStat['ino']) return false;
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || ($info['mime'] ?? '') !== 'image/webp'
            || (int)($info[0] ?? 0) < 1 || (int)($info[1] ?? 0) < 1
            || (int)$info[0] > 2000 || (int)$info[1] > 2000 || ((int)$info[0] * (int)$info[1]) > 4000000) return false;
        $target = @fopen($destination, 'xb');
        if (!$target) return false;
        if (!@chmod($destination, 0600)) throw new RuntimeException('legacy image permissions failed');
        $written = 0; $length = strlen($bytes);
        while ($written < $length) {
            $chunk = fwrite($target, substr($bytes, $written));
            if ($chunk === false || $chunk === 0) throw new RuntimeException('legacy image copy failed');
            $written += $chunk;
        }
        if (!fflush($target)) throw new RuntimeException('legacy image flush failed');
        fclose($target); $target = null;
        return true;
    } catch (Throwable $e) {
        if (is_resource($target)) fclose($target);
        if (is_file($destination) && !is_link($destination)) @unlink($destination);
        return false;
    } finally { fclose($handle); }
}
function knowledge_image_safe_file(string $directory, string $storedName, ?string $expectedRoot = null): ?string {
    if ($storedName === '' || basename($storedName) !== $storedName || is_link($directory) || is_link($directory . DIRECTORY_SEPARATOR . $storedName) || ($expectedRoot !== null && is_link($expectedRoot))) return null;
    $rootLimit = realpath($expectedRoot ?? $directory);
    $root = realpath($directory);
    $real = realpath($directory . DIRECTORY_SEPARATOR . $storedName);
    if (!$rootLimit || !$root || !$real || ($root !== $rootLimit && strpos($root, $rootLimit . DIRECTORY_SEPARATOR) !== 0) || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($real)) return null;
    return $real;
}
function knowledge_image_manifest(string $path): array {
    if (is_link($path)) throw new RuntimeException('فهرست تصاویر نمی‌تواند پیوند نمادین باشد.');
    if (!file_exists($path)) return [];
    if (!is_file($path)) throw new RuntimeException('مسیر فهرست تصاویر فایل عادی نیست.');
    $handle = @fopen($path, 'rb');
    if (!$handle) throw new RuntimeException('خواندن فهرست تصاویر ممکن نیست؛ اطلاعات قبلی دست‌نخورده باقی ماند.');
    try {
        $pathStat = @lstat($path); $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']) throw new RuntimeException('فهرست تصاویر هنگام بازکردن تغییر کرده است.');
        if (!flock($handle, LOCK_SH)) throw new RuntimeException('image manifest read lock failed');
        $raw = stream_get_contents($handle, 5 * 1024 * 1024 + 1);
        $afterStat = @fstat($handle); $pathAfter = @lstat($path);
        if (!is_string($raw) || strlen($raw) > 5 * 1024 * 1024 || !is_array($afterStat)
            || (int)$afterStat['dev'] !== (int)$handleStat['dev'] || (int)$afterStat['ino'] !== (int)$handleStat['ino']
            || (int)$afterStat['size'] !== strlen($raw) || is_link($path) || !is_array($pathAfter)
            || (int)$pathAfter['dev'] !== (int)$handleStat['dev'] || (int)$pathAfter['ino'] !== (int)$handleStat['ino']) {
            throw new RuntimeException('فهرست تصاویر هنگام خواندن تغییر کرده یا از سقف مجاز عبور کرده است.');
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) throw new RuntimeException('فهرست تصاویر خراب است؛ برای جلوگیری از حذف اطلاعات، تغییری اعمال نشد.');
        flock($handle, LOCK_UN);
        fclose($handle);
        return $data;
    } catch (Throwable $e) {
        if (is_resource($handle)) { flock($handle, LOCK_UN); fclose($handle); }
        throw $e;
    }
}
function knowledge_image_save_manifest(string $path, array $items): void {
    $json = json_encode(array_values($items), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (!is_string($json) || strlen($json) > 5 * 1024 * 1024) throw new RuntimeException('حجم فهرست تصاویر از سقف ۵ مگابایت بیشتر است.');
    $directory = dirname($path);
    if (is_link($directory) || is_link($path) || !is_dir($directory)) throw new RuntimeException('مسیر فهرست تصاویر معتبر نیست.');
    $handle = @fopen($path, 'c+');
    if (!$handle) throw new RuntimeException('باز کردن فهرست تصاویر ناموفق بود.');
    $oldRaw = null;
    try {
        $pathStat = @lstat($path); $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']) throw new RuntimeException('فهرست تصاویر هنگام بازکردن تغییر کرده است.');
        if (!flock($handle, LOCK_EX)) throw new RuntimeException('image manifest write lock failed');
        $pathStat = @lstat($path); $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']) throw new RuntimeException('فهرست تصاویر پس از قفل‌گذاری تغییر کرده است.');
        rewind($handle);
        $oldRaw = stream_get_contents($handle, 5 * 1024 * 1024 + 1);
        if (!is_string($oldRaw) || strlen($oldRaw) > 5 * 1024 * 1024) throw new RuntimeException('حجم فهرست تصاویر از سقف ۵ مگابایت بیشتر است؛ اطلاعات قبلی حفظ شد.');
        rewind($handle);
        if (!ftruncate($handle, 0)) throw new RuntimeException('پاک‌سازی محتوای قدیمی فهرست تصاویر ناموفق بود.');
        $written = 0;
        $length = strlen($json);
        while ($written < $length) {
            $chunk = fwrite($handle, substr($json, $written));
            if ($chunk === false || $chunk === 0) throw new RuntimeException('ذخیره فهرست تصاویر ناقص ماند.');
            $written += $chunk;
        }
        if (!fflush($handle)) throw new RuntimeException('ثبت نهایی فهرست تصاویر ناموفق بود.');
        flock($handle, LOCK_UN);
        fclose($handle);
    } catch (Throwable $e) {
        if (is_resource($handle)) {
            if (is_string($oldRaw)) {
                try {
                    rewind($handle);
                    if (ftruncate($handle, 0)) {
                        $restored = 0;
                        $oldLength = strlen($oldRaw);
                        while ($restored < $oldLength) {
                            $chunk = fwrite($handle, substr($oldRaw, $restored));
                            if ($chunk === false || $chunk === 0) throw new RuntimeException('manifest restore failed');
                            $restored += $chunk;
                        }
                        fflush($handle);
                    }
                } catch (Throwable $restoreError) {
                    error_log('[Knowledge image manifest restore] ' . $restoreError->getMessage());
                }
            }
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        throw $e;
    }
}
function knowledge_image_db_sync(PDO $pdo, int $userId, string $siteKey, string $collection, string $directory, array $items): void {
    $userRoot = dirname(__DIR__, 2) . '/user_uploads/user_' . $userId;
    $pdo->exec("CREATE TABLE IF NOT EXISTS knowledge_image_assets (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        site_key CHAR(64) NOT NULL,
        collection VARCHAR(20) NOT NULL,
        image_id CHAR(24) NOT NULL,
        stored_name VARCHAR(255) NOT NULL,
        original_name VARCHAR(255) NOT NULL DEFAULT '',
        title VARCHAR(180) NOT NULL DEFAULT '',
        title_confirmed TINYINT(1) NOT NULL DEFAULT 0,
        description TEXT NULL,
        prompt TEXT NULL,
        file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
        width INT UNSIGNED NOT NULL DEFAULT 0,
        height INT UNSIGNED NOT NULL DEFAULT 0,
        content_hash CHAR(64) NOT NULL DEFAULT '',
        processing_version INT UNSIGNED NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_knowledge_image_asset (user_id, site_key, collection, image_id),
        KEY idx_knowledge_image_collection (user_id, site_key, collection)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $upsert = $pdo->prepare("INSERT INTO knowledge_image_assets
        (user_id,site_key,collection,image_id,stored_name,original_name,title,title_confirmed,description,prompt,file_size,width,height,content_hash,processing_version)
        VALUES (:uid,:site,:collection,:image_id,:stored,:original,:title,:confirmed,:description,:prompt,:size,:width,:height,:hash,:version)
        ON DUPLICATE KEY UPDATE stored_name=VALUES(stored_name),original_name=VALUES(original_name),title=VALUES(title),
        title_confirmed=VALUES(title_confirmed),description=VALUES(description),prompt=VALUES(prompt),file_size=VALUES(file_size),
        width=VALUES(width),height=VALUES(height),content_hash=VALUES(content_hash),processing_version=VALUES(processing_version),updated_at=NOW()");
    $verify = $pdo->prepare("SELECT id FROM knowledge_image_assets WHERE user_id=:uid AND site_key=:site AND collection=:collection AND image_id=:image_id LIMIT 1");
    $pdo->beginTransaction();
    try {
        $liveImageIds = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $imageId = (string)($item['id'] ?? '');
            $stored = (string)($item['stored_name'] ?? '');
            if (!preg_match('/^[a-f0-9]{24}$/', $imageId) || $stored !== $imageId . '.webp') {
                throw new RuntimeException('شناسه یا نام فایل یکی از تصاویر معتبر نیست؛ ثبت دیتابیس متوقف شد.');
            }
            $fullPath = knowledge_image_safe_file($directory, $stored, $userRoot);
            if (!$fullPath) continue;
            $liveImageIds[$imageId] = true;
            $hash = (string)($item['content_hash'] ?? '');
            if (!preg_match('/^[a-f0-9]{64}$/', $hash)) {
                $calculatedHash = hash_file('sha256', $fullPath);
                if (!is_string($calculatedHash)) throw new RuntimeException('محاسبه شناسه محتوای تصویر ناموفق بود.');
                $hash = $calculatedHash;
            }
            $upsert->execute([
                'uid'=>$userId,'site'=>$siteKey,'collection'=>$collection,'image_id'=>$imageId,'stored'=>$stored,
                'original'=>mb_substr((string)($item['original_name'] ?? ''),0,255,'UTF-8'),
                'title'=>mb_substr(trim((string)($item['title'] ?? '')),0,180,'UTF-8'),
                'confirmed'=>!empty($item['title_confirmed'])?1:0,
                'description'=>mb_substr((string)($item['description'] ?? ''),0,4000,'UTF-8'),
                'prompt'=>mb_substr((string)($item['prompt'] ?? ''),0,6000,'UTF-8'),
                'size'=>max(0,(int)($item['file_size'] ?? filesize($fullPath))),
                'width'=>max(0,(int)($item['width'] ?? 0)),'height'=>max(0,(int)($item['height'] ?? 0)),
                'hash'=>$hash,'version'=>max(1,(int)($item['processing_version'] ?? 1))
            ]);
            $verify->execute(['uid'=>$userId,'site'=>$siteKey,'collection'=>$collection,'image_id'=>$imageId]);
            if (!$verify->fetchColumn()) throw new RuntimeException('ثبت تصویر در دیتابیس تأیید نشد.');
        }
        // Keep the database mirror aligned with files that still exist in this exact tenant/site collection.
        $existing = $pdo->prepare('SELECT image_id FROM knowledge_image_assets WHERE user_id=:uid AND site_key=:site AND collection=:collection');
        $existing->execute(['uid'=>$userId,'site'=>$siteKey,'collection'=>$collection]);
        $deleteStale = $pdo->prepare('DELETE FROM knowledge_image_assets WHERE user_id=:uid AND site_key=:site AND collection=:collection AND image_id=:image_id');
        foreach ($existing->fetchAll(PDO::FETCH_COLUMN) as $existingImageId) {
            $existingImageId = (string)$existingImageId;
            if (isset($liveImageIds[$existingImageId])) continue;
            $deleteStale->execute(['uid'=>$userId,'site'=>$siteKey,'collection'=>$collection,'image_id'=>$existingImageId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
function knowledge_image_db_delete(PDO $pdo, int $userId, string $siteKey, string $collection, string $imageId): void {
    $stmt = $pdo->prepare('DELETE FROM knowledge_image_assets WHERE user_id=:uid AND site_key=:site AND collection=:collection AND image_id=:image_id');
    $stmt->execute(['uid'=>$userId,'site'=>$siteKey,'collection'=>$collection,'image_id'=>$imageId]);
}
try {
    if (!$pdo instanceof PDO) throw new RuntimeException('اتصال دیتابیس برقرار نیست.');
    auth_ensure_schema($pdo);
    $currentUser = auth_current_user($pdo);
    if (!$currentUser) knowledge_image_json(401, ['success'=>false,'message'=>'برای دسترسی وارد حساب کاربری شوید.']);
    if (($currentUser['role'] ?? '') === 'admin') knowledge_image_json(403, ['success'=>false,'message'=>'این بخش فقط برای کاربران عادی در دسترس است.']);
    $siteUrl = rtrim(trim(tenant_setting_get($pdo, (int)$currentUser['id'], 'wp_site_url')), '/');

    // Keep image knowledge isolated by application user and connected WordPress site.
    $userKey = 'user_' . (int)$currentUser['id'];
    $userId = (int)$currentUser['id'];
    $siteKey = tenant_site_key($pdo, $userId, $siteUrl);
    // Each user's product and company image collections are isolated by stable site identity.
    $collection = (string)($_GET['collection'] ?? $_POST['collection'] ?? 'products');
    if (!in_array($collection, ['products', 'company'], true)) knowledge_image_json(400, ['success'=>false,'message'=>'مجموعه تصاویر نامعتبر است.']);
    $uploadsRoot = dirname(__DIR__, 2) . '/user_uploads';
    $userRoot = $uploadsRoot . '/' . $userKey;
    foreach ([$uploadsRoot, $userRoot] as $candidateDirectory) {
        if (is_link($candidateDirectory)) throw new RuntimeException('ریشه تصاویر کاربر شامل پیوند نمادین است.');
    }
    if (!is_dir($uploadsRoot) && !@mkdir($uploadsRoot, 0775, true) && !is_dir($uploadsRoot)) throw new RuntimeException('ساخت ریشه بارگذاری تصاویر ناموفق بود.');
    if (!is_dir($userRoot) && !@mkdir($userRoot, 0775) && !is_dir($userRoot)) throw new RuntimeException('ساخت پوشه کاربر ناموفق بود.');
    $realUploadsRoot = realpath($uploadsRoot);
    $realUserRoot = realpath($userRoot);
    if (!$realUploadsRoot || !$realUserRoot || $realUserRoot !== $realUploadsRoot . DIRECTORY_SEPARATOR . $userKey) {
        throw new RuntimeException('مسیر واقعی تصاویر با مالک این حساب مطابقت ندارد.');
    }
    // Serialize legacy ownership assignment and migration before any request reads or mutates the target collection.
    $migrationLockPath = $userRoot . '/.' . ($collection === 'company' ? 'company_images' : 'knowledge_images') . '-migration.lock';
    $migrationLock = knowledge_image_open_lock($migrationLockPath, LOCK_EX);
    register_shutdown_function(static function () use ($migrationLock): void {
        if (is_resource($migrationLock)) { flock($migrationLock, LOCK_UN); fclose($migrationLock); }
    });
    $sitesRoot = $userRoot . '/sites';
    $siteRoot = $sitesRoot . '/' . $siteKey;
    $directory = $siteRoot . ($collection === 'company' ? '/company_images' : '/knowledge_images');
    foreach ([$sitesRoot, $siteRoot, $directory] as $candidateDirectory) {
        if (is_link($candidateDirectory)) throw new RuntimeException('مسیر مجموعه تصاویر شامل پیوند نمادین است.');
    }
    if (!is_dir($sitesRoot) && !@mkdir($sitesRoot, 0775) && !is_dir($sitesRoot)) throw new RuntimeException('ساخت ریشه سایت تصاویر ناموفق بود.');
    if (!is_dir($siteRoot) && !@mkdir($siteRoot, 0775) && !is_dir($siteRoot)) throw new RuntimeException('ساخت پوشه سایت تصاویر ناموفق بود.');
    $realSitesRoot = realpath($sitesRoot);
    $realSiteRoot = realpath($siteRoot);
    if (!$realSitesRoot || !$realSiteRoot || $realSitesRoot !== $realUserRoot . DIRECTORY_SEPARATOR . 'sites' || $realSiteRoot !== $realSitesRoot . DIRECTORY_SEPARATOR . $siteKey) {
        throw new RuntimeException('مسیر واقعی مجموعه تصاویر با سایت متصل‌شده مطابقت ندارد.');
    }
    $legacyManifestPath = $directory . DIRECTORY_SEPARATOR . 'manifest.json';
    $manifestPath = app_user_json_path($userId, 'uploads/sites/' . $siteKey . '/' . ($collection === 'company' ? 'company_images' : 'knowledge_images') . '/manifest.json');
    if (is_file($legacyManifestPath)) $manifestPath = app_json_path_from_legacy($legacyManifestPath, $userId);
    // Assign legacy user-wide images to one site only; never duplicate them across sites.
    $legacyFlatDirectory = $userRoot . ($collection === 'company' ? '/company_images' : '/knowledge_images');
    if (is_link($legacyFlatDirectory)) throw new RuntimeException('پوشه قدیمی تصاویر شامل پیوند نمادین است.');
    $ownerFile = $userRoot . '/.' . ($collection === 'company' ? 'company_images' : 'knowledge_images') . '-site-owner';
    if (is_link($ownerFile)) throw new RuntimeException('فایل مالکیت مجموعه تصاویر معتبر نیست.');
    if (!file_exists($ownerFile)) {
        $ownerHandle = @fopen($ownerFile, 'x');
        if ($ownerHandle) {
            $written = fwrite($ownerHandle, $siteKey);
            $flushed = fflush($ownerHandle);
            $permissionsSet = @chmod($ownerFile, 0600);
            fclose($ownerHandle);
            if ($written !== strlen($siteKey) || !$flushed || !$permissionsSet) throw new RuntimeException('ثبت مالکیت مجموعه تصاویر ناموفق بود.');
        }
    }
    if (is_link($ownerFile) || (file_exists($ownerFile) && (!is_file($ownerFile) || (int)@filesize($ownerFile) > 64))) {
        throw new RuntimeException('فایل مالکیت مجموعه تصاویر معتبر نیست.');
    }
    $ownerBytes = is_file($ownerFile) ? knowledge_image_read_bounded_file($ownerFile, 64) : null;
    $ownerKey = is_string($ownerBytes) ? trim($ownerBytes) : '';
    if ($ownerKey !== '' && !preg_match('/^[a-f0-9]{64}$/', $ownerKey)) throw new RuntimeException('فایل مالکیت مجموعه تصاویر معتبر نیست.');
    if ($ownerKey === $siteKey && is_dir($legacyFlatDirectory) && !is_dir($directory)) {
        if (!is_dir(dirname($directory)) && !mkdir(dirname($directory), 0775, true) && !is_dir(dirname($directory))) {
            throw new RuntimeException('ساخت پوشه اختصاصی سایت ناموفق بود.');
        }
        if (!@rename($legacyFlatDirectory, $directory)) {
            throw new RuntimeException('انتقال امن تصاویر قدیمی به فضای اختصاصی سایت ناموفق بود.');
        }
    }
    // Legacy product images previously stored under a per-site storage path.
    $legacyRoot = dirname(__DIR__, 2) . '/storage/knowledge-images';
    $legacyDirectory = $collection === 'products' ? $legacyRoot . '/' . $userKey . '/' . $siteKey : $userRoot . '/.no-legacy-company-images';
    if ($collection === 'products' && is_dir($legacyDirectory) && !is_file($manifestPath)) {
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('ساخت پوشه تصاویر ناموفق بود.');
        }
        $legacyManifestFile = $legacyDirectory . DIRECTORY_SEPARATOR . 'manifest.json';
        $centralLegacyManifest = is_file($legacyManifestFile) ? app_json_path_from_legacy($legacyManifestFile, $userId) : app_user_json_path($userId, 'knowledge-images/' . $siteKey . '/manifest.json');
        $legacyManifest = knowledge_image_manifest($centralLegacyManifest);
        $migrated = [];
        foreach ($legacyManifest as $legacyItem) {
            if (!is_array($legacyItem)) continue;
            $legacyName = (string)($legacyItem['stored_name'] ?? '');
            if (!preg_match('/^[a-f0-9]{24}\\.webp$/', $legacyName)) continue;
            $legacySafeFile = knowledge_image_safe_file($legacyDirectory, $legacyName, $legacyRoot);
            if (!$legacySafeFile) continue;
            if (!knowledge_image_copy_legacy_file($legacySafeFile, $directory . DIRECTORY_SEPARATOR . $legacyName)) continue;
            $legacyItem['file_size'] = (int)filesize($directory . DIRECTORY_SEPARATOR . $legacyName);
            $migrated[] = $legacyItem;
        }
        if ($migrated) knowledge_image_save_manifest($manifestPath, $migrated);
    }
    flock($migrationLock, LOCK_UN);
    fclose($migrationLock);
    $migrationLock = null;
    if (is_link($directory) || is_link($siteRoot) || is_link($userRoot)) throw new RuntimeException('مسیر پوشه تصاویر شامل پیوند نمادین است.');
    if (!is_dir($directory) && !mkdir($directory, 0775) && !is_dir($directory)) throw new RuntimeException('ساخت پوشه تصاویر ناموفق بود.');
    $realDirectory = realpath($directory);
    if (!$realDirectory || $realDirectory !== $realSiteRoot . DIRECTORY_SEPARATOR . ($collection === 'company' ? 'company_images' : 'knowledge_images')) {
        throw new RuntimeException('مسیر واقعی پوشه تصاویر با مجموعه انتخاب‌شده مطابقت ندارد.');
    }
    $imageAccessFile = $directory . DIRECTORY_SEPARATOR . '.htaccess';
    if (is_link($imageAccessFile)) throw new RuntimeException('فایل محافظ پوشه تصاویر معتبر نیست.');
    if (!is_file($imageAccessFile)) {
        $imageAccessHandle = @fopen($imageAccessFile, 'x');
        if ($imageAccessHandle) {
            $rules = "Options -Indexes\nRequire all denied\nDeny from all\n";
            $written = fwrite($imageAccessHandle, $rules);
            $flushed = fflush($imageAccessHandle);
            fclose($imageAccessHandle);
            if ($written !== strlen($rules) || !$flushed || !@chmod($imageAccessFile, 0644)) {
                @unlink($imageAccessFile);
                throw new RuntimeException('ساخت فایل محافظ تصاویر ناموفق بود.');
            }
        }
    }
    if (!is_file($imageAccessFile) || is_link($imageAccessFile)) throw new RuntimeException('فایل محافظ پوشه تصاویر در دسترس نیست.');
    $imageAccessRules = knowledge_image_read_bounded_file($imageAccessFile, 4096);
    if (!is_string($imageAccessRules) || !str_contains($imageAccessRules, 'Options -Indexes') || !str_contains($imageAccessRules, 'Require all denied') || !str_contains($imageAccessRules, 'Deny from all')) {
        throw new RuntimeException('دسترسی مستقیم به پوشه تصاویر مسدود نشده است؛ عملیات متوقف شد.');
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) throw new RuntimeException('ساخت پوشه تصاویر ناموفق بود.');
        // Readers hold a shared lock through DB synchronization and file reads.
        $readLockPath = $directory . DIRECTORY_SEPARATOR . '.manifest-mutation.lock';
        $readLock = knowledge_image_open_lock($readLockPath, LOCK_SH);
        register_shutdown_function(static function () use ($readLock): void {
            if (is_resource($readLock)) { flock($readLock, LOCK_UN); fclose($readLock); }
        });
        $items = [];
        $manifestItems = knowledge_image_manifest($manifestPath);
        $maxImageCount = 100;
        // Base64 expands binary data by roughly one third; keep the aggregate
        // source bytes low enough for a bounded JSON response and memory use.
        $maxImageBytes = 20 * 1024 * 1024;
        if (count($manifestItems) > $maxImageCount) knowledge_image_json(413, ['success'=>false,'message'=>'تعداد تصاویر از سقف مجاز دریافت هم‌زمان بیشتر است.']);
        knowledge_image_db_sync($pdo, $userId, $siteKey, $collection, $directory, $manifestItems);
        $totalImageBytes = 0;
        foreach ($manifestItems as $item) {
            if (!is_array($item)) continue;
            $file = basename((string)($item['stored_name'] ?? ''));
            $safeFile = knowledge_image_safe_file($directory, $file, $userRoot);
            if (!$safeFile) continue;
            $size = @filesize($safeFile);
            if (!is_int($size) || $size < 0 || $totalImageBytes + $size > $maxImageBytes) knowledge_image_json(413, ['success'=>false,'message'=>'حجم مجموع تصاویر برای دریافت هم‌زمان بیش از حد مجاز است.']);
            $handle = @fopen($safeFile, 'rb');
            if (!$handle) knowledge_image_json(413, ['success'=>false,'message'=>'خواندن تصویر برای دریافت هم‌زمان ناموفق بود.']);
            try {
                $pathStat = @lstat($safeFile);
                $handleStat = @fstat($handle);
                if (is_link($safeFile) || !is_array($pathStat) || !is_array($handleStat)
                    || (($pathStat['mode'] & 0170000) !== 0100000)
                    || (int)$pathStat['dev'] !== (int)$handleStat['dev']
                    || (int)$pathStat['ino'] !== (int)$handleStat['ino']) {
                    knowledge_image_json(413, ['success'=>false,'message'=>'فایل تصویر هنگام خواندن تغییر کرده است.']);
                }
                $remainingBytes = $maxImageBytes - $totalImageBytes;
                $bytes = stream_get_contents($handle, $remainingBytes + 1);
                $afterStat = @fstat($handle);
                $pathAfter = @lstat($safeFile);
                if (!is_string($bytes) || !is_array($afterStat) || !is_array($pathAfter)
                    || is_link($safeFile)
                    || (int)$afterStat['dev'] !== (int)$handleStat['dev']
                    || (int)$afterStat['ino'] !== (int)$handleStat['ino']
                    || (int)$afterStat['size'] !== (int)$handleStat['size']
                    || (int)$pathAfter['dev'] !== (int)$handleStat['dev']
                    || (int)$pathAfter['ino'] !== (int)$handleStat['ino']) {
                    knowledge_image_json(413, ['success'=>false,'message'=>'هویت فایل تصویر هنگام خواندن تغییر کرده است.']);
                }
            } finally {
                fclose($handle);
            }
            if (!is_string($bytes) || strlen($bytes) !== $size || strlen($bytes) !== (int)$handleStat['size']
                || strlen($bytes) > ($maxImageBytes - $totalImageBytes)) {
                knowledge_image_json(413, ['success'=>false,'message'=>'حجم تصاویر هنگام دریافت از سقف مجاز عبور کرد.']);
            }
            $imageInfo = @getimagesizefromstring($bytes);
            if (!is_array($imageInfo) || ($imageInfo['mime'] ?? '') !== 'image/webp'
                || (int)($imageInfo[0] ?? 0) < 1 || (int)($imageInfo[1] ?? 0) < 1
                || (int)$imageInfo[0] > 2000 || (int)$imageInfo[1] > 2000
                || ((int)$imageInfo[0] * (int)$imageInfo[1]) > 4000000) {
                knowledge_image_json(413, ['success'=>false,'message'=>'ساختار تصویر ذخیره‌شده معتبر نیست.']);
            }
            $totalImageBytes += strlen($bytes);
            $items[] = ['id'=>(string)($item['id'] ?? ''), 'title'=>(!empty($item['title_confirmed']) ? (string)($item['title'] ?? '') : ''), 'description'=>(string)($item['description'] ?? ''), 'prompt'=>(string)($item['prompt'] ?? ''), 'file_size'=>(int)($item['file_size'] ?? 0), 'width'=>(int)($item['width'] ?? 0), 'height'=>(int)($item['height'] ?? 0), 'data_url'=>'data:image/webp;base64,'.base64_encode($bytes)];
        }
        knowledge_image_json(200, ['success'=>true, 'images'=>$items]);
    }
    if ($method !== 'POST') { header('Allow: GET, POST'); knowledge_image_json(405, ['success'=>false,'message'=>'روش درخواست پشتیبانی نمی‌شود.']); }
    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfToken) || !csrf_is_valid($csrfToken)) knowledge_image_json(403, ['success'=>false,'message'=>'نشست فرم منقضی شده است؛ صفحه را تازه‌سازی کنید.']);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) throw new RuntimeException('ساخت پوشه تصاویر ناموفق بود.');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST') {
        // Serialize the complete read-modify-write cycle, not only the final file write.
        // The separate lock inode remains stable while manifest.json is updated.
        $mutationLockPath = $directory . DIRECTORY_SEPARATOR . '.manifest-mutation.lock';
        $mutationLock = knowledge_image_open_lock($mutationLockPath, LOCK_EX);
        register_shutdown_function(static function () use ($mutationLock): void {
            if (is_resource($mutationLock)) { flock($mutationLock, LOCK_UN); fclose($mutationLock); }
        });
    }
    $manifest = knowledge_image_manifest($manifestPath);
    knowledge_image_db_sync($pdo, $userId, $siteKey, $collection, $directory, $manifest);
    $actionInput = $_POST['action'] ?? null;
    if (!is_string($actionInput)) knowledge_image_json(422, ['success'=>false,'message'=>'نوع عملیات معتبر نیست.']);
    $action = $actionInput;
    if ($action === 'delete') {
        $idInput = $_POST['image_id'] ?? null;
        if (!is_string($idInput)) knowledge_image_json(422, ['success'=>false,'message'=>'شناسه تصویر معتبر نیست.']);
        $id = $idInput;
        if (!preg_match('/^[a-f0-9]{24}$/', $id)) knowledge_image_json(422, ['success'=>false,'message'=>'شناسه تصویر معتبر نیست.']);
        $originalManifest = $manifest;
        $tombstones = [];
        $found = false;
        try {
            foreach ($manifest as $key => $item) {
                if (!is_array($item) || (string)($item['id'] ?? '') !== $id) continue;
                $stored = (string)($item['stored_name'] ?? '');
                if ($stored !== $id . '.webp') throw new RuntimeException('نام فایل تصویر معتبر نیست؛ حذف انجام نشد.');

                $currentCandidate = $directory . DIRECTORY_SEPARATOR . $stored;
                $currentPath = knowledge_image_safe_file($directory, $stored, $userRoot);
                if (file_exists($currentCandidate) && !$currentPath) throw new RuntimeException('مسیر واقعی تصویر خارج از پوشه مجاز است؛ حذف متوقف شد.');
                if ($currentPath) {
                    $tombstone = $directory . DIRECTORY_SEPARATOR . '.delete-' . $id . '-' . bin2hex(random_bytes(4));
                    if (!rename($currentPath, $tombstone)) throw new RuntimeException('انتقال امن تصویر برای حذف ناموفق بود.');
                    $tombstones[] = ['temporary'=>$tombstone,'original'=>$currentCandidate];
                }

                // Remove any legacy duplicate only after validating its real path.
                $legacyCandidate = $legacyDirectory . DIRECTORY_SEPARATOR . $stored;
                $legacyPath = knowledge_image_safe_file($legacyDirectory, $stored, $legacyRoot);
                if (file_exists($legacyCandidate) && !$legacyPath) throw new RuntimeException('مسیر نسخه قدیمی تصویر معتبر نیست؛ حذف متوقف شد.');
                if ($legacyPath) {
                    $legacyTombstone = $legacyDirectory . DIRECTORY_SEPARATOR . '.delete-' . $id . '-' . bin2hex(random_bytes(4));
                    if (!rename($legacyPath, $legacyTombstone)) throw new RuntimeException('انتقال امن نسخه قدیمی تصویر ناموفق بود.');
                    $tombstones[] = ['temporary'=>$legacyTombstone,'original'=>$legacyCandidate];
                }

                unset($manifest[$key]);
                $found = true;
                break;
            }
            if (!$found) knowledge_image_json(404, ['success'=>false,'message'=>'تصویر پیدا نشد.']);
            knowledge_image_save_manifest($manifestPath, $manifest);
            knowledge_image_db_delete($pdo, $userId, $siteKey, $collection, $id);
        } catch (Throwable $deleteError) {
            foreach (array_reverse($tombstones) as $moved) {
                if (is_file($moved['temporary']) && !file_exists($moved['original'])) {
                    if (!@rename($moved['temporary'], $moved['original'])) error_log('[Knowledge image delete rollback] Could not restore ' . $moved['original']);
                }
            }
            try {
                knowledge_image_save_manifest($manifestPath, $originalManifest);
                knowledge_image_db_sync($pdo, $userId, $siteKey, $collection, $directory, $originalManifest);
            } catch (Throwable $restoreError) {
                error_log('[Knowledge image delete rollback] ' . $restoreError->getMessage());
            }
            throw $deleteError;
        }
        foreach ($tombstones as $moved) {
            if (is_file($moved['temporary']) && !@unlink($moved['temporary'])) {
                error_log('[Knowledge image delete cleanup] Could not remove ' . $moved['temporary']);
            }
        }
        knowledge_image_json(200, ['success'=>true,'message'=>'تصویر حذف شد.']);
    }
    if ($action === 'update') {
        $idInput = $_POST['image_id'] ?? null;
        $titleInput = $_POST['title'] ?? '';
        $descriptionInput = $_POST['description'] ?? '';
        $promptInput = $_POST['prompt'] ?? '';
        if (!is_string($idInput) || !is_string($titleInput) || !is_string($descriptionInput) || !is_string($promptInput)) {
            knowledge_image_json(422, ['success'=>false,'message'=>'اطلاعات تصویر معتبر نیست.']);
        }
        $id = preg_replace('/[^a-f0-9]/', '', $idInput);
        if (!preg_match('/^[a-f0-9]{24}$/', $id)) knowledge_image_json(422, ['success'=>false,'message'=>'شناسه تصویر معتبر نیست.']);
        $found = false;
        foreach ($manifest as &$item) {
            if (!is_array($item) || (string)($item['id'] ?? '') !== $id) continue;
            $item['title'] = mb_substr(trim($titleInput), 0, 180);
            $item['title_confirmed'] = $item['title'] !== '';
            $item['description'] = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 1500); $item['prompt'] = mb_substr(trim((string)($_POST['prompt'] ?? '')), 0, 3000);
            $item['updated_at'] = date(DATE_ATOM); $found = true; break;
        }
        unset($item);
        if (!$found) knowledge_image_json(404, ['success'=>false,'message'=>'تصویر پیدا نشد.']);
        knowledge_image_save_manifest($manifestPath, $manifest);
        knowledge_image_db_sync($pdo, $userId, $siteKey, $collection, $directory, $manifest);
        knowledge_image_json(200, ['success'=>true,'message'=>'مشخصات تصویر ذخیره شد.']);
    }
    if ($action !== 'upload') knowledge_image_json(422, ['success'=>false,'message'=>'عملیات نامعتبر است.']);
    $files = $_FILES['knowledge_images'] ?? null;
    if (!is_array($files) || !isset($files['name'], $files['type'], $files['tmp_name'], $files['error'], $files['size'])
        || !is_array($files['name']) || !is_array($files['type']) || !is_array($files['tmp_name'])
        || !is_array($files['error']) || !is_array($files['size'])) {
        knowledge_image_json(422, ['success'=>false,'message'=>'ساختار اطلاعات بارگذاری تصویر معتبر نیست.']);
    }
    if (count($files['name']) > 20 || count($files['type']) !== count($files['name'])
        || count($files['tmp_name']) !== count($files['name']) || count($files['error']) !== count($files['name'])
        || count($files['size']) !== count($files['name'])) knowledge_image_json(422, ['success'=>false,'message'=>'ساختار فایل‌های انتخاب‌شده معتبر نیست.']);
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagewebp')) throw new RuntimeException('سرور باید افزونه GD با پشتیبانی WebP داشته باشد.');
    $maxStoredImages = 100;
    $maxStoredImageBytes = 40 * 1024 * 1024;
    $maxBatchInputBytes = 100 * 1024 * 1024;
    $existingStoredImageBytes = 0;
    foreach ($manifest as $existingItem) {
        if (!is_array($existingItem)) continue;
        $existingName = basename((string)($existingItem['stored_name'] ?? ''));
        $existingPath = knowledge_image_safe_file($directory, $existingName, $userRoot);
        if ($existingPath === null) continue;
        $existingSize = @filesize($existingPath);
        if (is_int($existingSize) && $existingSize > 0) $existingStoredImageBytes += $existingSize;
    }
    $batchInputBytes = 0;
    $newStoredImageBytes = 0;
    $results = [];
    $newItems = [];
    $createdFiles = [];
    $originalManifest = $manifest;
    foreach ($files['name'] as $i => $originalName) {
        $tmpInput = $files['tmp_name'][$i] ?? null;
        $sizeInput = $files['size'][$i] ?? null;
        $errorInput = $files['error'][$i] ?? null;
        if (!is_string($originalName) || !is_string($tmpInput) || !is_int($sizeInput) || !is_int($errorInput)) {
            $results[]=['success'=>false,'name'=>'','message'=>'ساختار اطلاعات یکی از فایل‌ها معتبر نیست.'];
            continue;
        }
        $name = basename($originalName);
        $tmp = $tmpInput;
        $size = $sizeInput;
        $err = $errorInput;
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($err !== UPLOAD_ERR_OK || $size < 1 || $size > 25 * 1024 * 1024 || !is_uploaded_file($tmp)) { $results[]=['success'=>false,'name'=>$name,'message'=>'حجم یا بارگذاری نامعتبر است؛ سقف هر تصویر ۲۵ مگابایت است.']; continue; }
        if (count($manifest) + count($newItems) >= $maxStoredImages) { $results[]=['success'=>false,'name'=>$name,'message'=>'سقف ۱۰۰ تصویر برای این مجموعه تکمیل شده است.']; continue; }
        if ($batchInputBytes + $size > $maxBatchInputBytes) { $results[]=['success'=>false,'name'=>$name,'message'=>'حجم مجموع فایل‌های این نوبت از سقف ۱۰۰ مگابایت بیشتر است.']; continue; }
        $batchInputBytes += $size;
        if ($existingStoredImageBytes + $newStoredImageBytes >= $maxStoredImageBytes) { $results[]=['success'=>false,'name'=>$name,'message'=>'حجم ذخیره‌شده تصاویر به سقف ۴۰ مگابایت رسیده است.']; continue; }
        if (!in_array($ext, ['jpg','jpeg','png','webp'], true)) { $results[]=['success'=>false,'name'=>$name,'message'=>'فقط JPG، PNG و WebP مجاز است.']; continue; }
        $info = @getimagesize($tmp);
        $detectedMime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!is_array($info) || empty($info[0]) || empty($info[1]) || (int)$info[0] > 8000 || (int)$info[1] > 8000 || ((int)$info[0] * (int)$info[1]) > 16000000
            || !in_array($detectedMime, ['image/jpeg', 'image/png', 'image/webp'], true)
            || (string)($info['mime'] ?? '') !== $detectedMime) { $results[]=['success'=>false,'name'=>$name,'message'=>'فایل تصویر معتبر نیست یا ابعاد/قالب آن از محدوده مجاز خارج است.']; continue; }
        $mime = $detectedMime;
        $source = false;
        if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
            $source = @imagecreatefromjpeg($tmp);
        } elseif ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
            $source = @imagecreatefrompng($tmp);
        } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
            $source = @imagecreatefromwebp($tmp);
        }
        if (!$source) { $results[]=['success'=>false,'name'=>$name,'message'=>'خواندن این تصویر توسط GD ممکن نیست.']; continue; }
        $w=(int)$info[0]; $h=(int)$info[1]; $scale=min(1, 2000/max($w,$h)); $id=bin2hex(random_bytes(12)); $dest=$directory.'/'.$id.'.webp'; $ok=false; $outW=0; $outH=0;
        while (true) {
            $outW=max(1,(int)round($w*$scale)); $outH=max(1,(int)round($h*$scale));
            $canvas=imagecreatetruecolor($outW,$outH);
            if (!$canvas) break;
            imagealphablending($canvas,false); imagesavealpha($canvas,true);
            $transparent=imagecolorallocatealpha($canvas,0,0,0,127); imagefilledrectangle($canvas,0,0,$outW,$outH,$transparent);
            imagecopyresampled($canvas,$source,0,0,0,0,$outW,$outH,$w,$h);
            foreach ([84,76,68,60,52,44] as $quality) {
                if (@imagewebp($canvas,$dest,$quality) && is_file($dest) && filesize($dest)<=800*1024) { $ok=true; break; }
            }
            imagedestroy($canvas);
            if ($ok || min($outW,$outH)<=500) break;
            $scale*=0.82;
        }
        imagedestroy($source);
        if (!$ok) { if (is_file($dest)) @unlink($dest); $results[]=['success'=>false,'name'=>$name,'message'=>'تصویر پس از فشرده‌سازی به سقف ۸۰۰ کیلوبایت نرسید و ذخیره نشد.']; continue; }
        $storedImageSize = @filesize($dest);
        if (!is_int($storedImageSize) || $storedImageSize < 1 || $existingStoredImageBytes + $newStoredImageBytes + $storedImageSize > $maxStoredImageBytes) {
            if (is_file($dest)) @unlink($dest);
            $results[]=['success'=>false,'name'=>$name,'message'=>'حجم مجموع تصاویر از سقف ۴۰ مگابایت عبور می‌کند؛ فایل ذخیره نشد.'];
            continue;
        }
        if (!@chmod($dest, 0600)) {
            if (!is_link($dest) && is_file($dest)) @unlink($dest);
            $results[]=['success'=>false,'name'=>$name,'message'=>'تنظیم دسترسی امن فایل تصویر ناموفق بود.'];
            continue;
        }
        $safeDestination = knowledge_image_safe_file($directory, $id . '.webp', $userRoot);
        if ($safeDestination === null) {
            if (is_link($dest) || is_file($dest)) @unlink($dest);
            $results[]=['success'=>false,'name'=>$name,'message'=>'مسیر ذخیره تصویر معتبر نیست.'];
            continue;
        }
        $dest = $safeDestination;
        $createdFiles[] = $dest;
        try {
            $imageHash = hash_file('sha256', $dest);
            if (!is_string($imageHash)) throw new RuntimeException('ثبت شناسه تصویر ناموفق بود.');
            $imageMeta = ['sha256'=>$imageHash,'width'=>$outW,'height'=>$outH,'mime'=>'image/webp','collection'=>$collection];
            $imageProcessing = KnowledgeProcessingStore::begin(
                $pdo,
                (int)$currentUser['id'],
                $siteKey,
                $collection === 'company' ? 'company_image_metadata' : 'product_image_metadata',
                $imageMeta,
                'image-normalize-v1',
                'local-gd',
                ['original_name'=>$name,'original_size'=>$size]
            );
            if (($imageProcessing['status'] ?? '') === 'started') {
                KnowledgeProcessingStore::complete($pdo, (int)$imageProcessing['run_id'], (int)$imageProcessing['source_version'], $imageMeta);
            }
            // Never infer a commercial product name from its image or filename.
            $imageTitle = '';
            $imageDescription = 'ویژگی‌های بصری محصول هنگام تولید محتوا مستقیماً از تصویر بررسی می‌شود.';
            $newItems[]=['id'=>$id,'stored_name'=>$id.'.webp','title'=>$imageTitle,'title_confirmed'=>false,'description'=>$imageDescription,'prompt'=>'','file_size'=>$storedImageSize,'original_name'=>$name,'width'=>$outW,'height'=>$outH,'content_hash'=>$imageHash,'processing_version'=>(int)($imageProcessing['source_version'] ?? 1),'uploaded_at'=>date(DATE_ATOM)];
            $newStoredImageBytes += $storedImageSize;
            $results[]=['success'=>true,'name'=>$name,'message'=>'تصویر ذخیره شد؛ نام دقیق محصول را در کادر زیر تصویر وارد کنید.'];
        } catch (Throwable $processingError) {
            if (is_file($dest) && !@unlink($dest)) error_log('[Knowledge image upload cleanup] Could not remove ' . $dest);
            $createdFiles = array_values(array_filter($createdFiles, static fn($file) => $file !== $dest));
            $results[]=['success'=>false,'name'=>$name,'message'=>'ثبت اطلاعات پردازش تصویر ناموفق بود؛ فایل ذخیره نشد.'];
            error_log('[Knowledge image processing] ' . $processingError->getMessage());
        }
    }
    if ($newItems) {
        $manifest = array_merge($newItems, $originalManifest);
        try {
            knowledge_image_save_manifest($manifestPath,$manifest);
            knowledge_image_db_sync($pdo, $userId, $siteKey, $collection, $directory, $manifest);
            $pdo->exec("CREATE TABLE IF NOT EXISTS admin_notifications (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,type VARCHAR(40) NOT NULL,reference_id BIGINT UNSIGNED NOT NULL DEFAULT 0,title VARCHAR(220) NOT NULL,details TEXT NULL,is_read TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,read_at DATETIME NULL,PRIMARY KEY(id),KEY idx_admin_notifications_read(is_read,created_at),KEY idx_admin_notifications_type(type,is_read)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $notice = $pdo->prepare('INSERT INTO admin_notifications(type,reference_id,title,details) VALUES(:type,:ref,:title,:details)');
            $notice->execute(['type'=>'image_upload','ref'=>$userId,'title'=>'تصویر جدید ثبت شد','details'=>($collection==='company'?'تصاویر شرکت':'تصاویر محصولات').' · '.count($newItems).' تصویر']);
        } catch (Throwable $commitError) {
            try {
                knowledge_image_save_manifest($manifestPath, $originalManifest);
                knowledge_image_db_sync($pdo, $userId, $siteKey, $collection, $directory, $originalManifest);
            } catch (Throwable $rollbackError) {
                error_log('[Knowledge image upload rollback] ' . $rollbackError->getMessage());
            }
            foreach ($createdFiles as $createdFile) {
                if (is_file($createdFile) && !@unlink($createdFile)) error_log('[Knowledge image upload rollback] Could not remove ' . $createdFile);
            }
            throw $commitError;
        }
    }
    $okCount=count(array_filter($results,static fn($r)=>!empty($r['success'])));
    knowledge_image_json(200,['success'=>$okCount>0,'message'=>$okCount?'پردازش تصاویر انجام شد.':'هیچ تصویری ذخیره نشد.','results'=>$results]);
} catch (Throwable $e) {
    $errorId = bin2hex(random_bytes(8));
    error_log('[WordPress user image knowledge][' . $errorId . '] ' . $e->getMessage());
    knowledge_image_json(500,['success'=>false,'message'=>'خطای داخلی پایگاه دانش تصویری رخ داد. شناسه پیگیری: '.$errorId]);
}
