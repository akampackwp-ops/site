<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/tenant_settings.php';
require_once __DIR__ . '/services/KnowledgeDocumentReader.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

function knowledge_json(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function knowledge_document_read_small_file(string $path, int $maxBytes): ?string
{
    if ($maxBytes < 0 || is_link($path)) return null;
    $before = @lstat($path);
    if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000) || $before['size'] < 0 || $before['size'] > $maxBytes) return null;
    $handle = @fopen($path, 'rb');
    if (!$handle) return null;
    try {
        $opened = @fstat($handle);
        if (!is_array($opened) || (($opened['mode'] & 0170000) !== 0100000)
            || (int)$opened['dev'] !== (int)$before['dev'] || (int)$opened['ino'] !== (int)$before['ino']
            || (int)$opened['size'] !== (int)$before['size'] || is_link($path)) return null;
        $bytes = stream_get_contents($handle, $maxBytes + 1);
        $after = @fstat($handle);
        if (!is_string($bytes) || strlen($bytes) > $maxBytes || !is_array($after)
            || (int)$after['dev'] !== (int)$opened['dev'] || (int)$after['ino'] !== (int)$opened['ino']
            || (int)$after['size'] !== (int)$opened['size'] || strlen($bytes) !== (int)$opened['size']) return null;
        return $bytes;
    } finally {
        fclose($handle);
    }
}

function knowledge_document_open_lock(string $path, int $operation)
{
    if (is_link($path) || is_link(dirname($path))) throw new RuntimeException('فایل قفل اسناد نمی‌تواند پیوند نمادین باشد.');
    $handle = @fopen($path, 'c');
    if (!$handle) throw new RuntimeException('باز کردن فایل قفل اسناد ناموفق بود.');
    $pathStat = @lstat($path);
    $handleStat = @fstat($handle);
    if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
        || (($pathStat['mode'] & 0170000) !== 0100000)
        || (int)$pathStat['dev'] !== (int)$handleStat['dev']
        || (int)$pathStat['ino'] !== (int)$handleStat['ino']) {
        fclose($handle);
        throw new RuntimeException('فایل قفل اسناد معتبر نیست.');
    }
    if (!flock($handle, $operation)) {
        fclose($handle);
        throw new RuntimeException('قفل اسناد در دسترس نیست.');
    }
    $pathStat = @lstat($path);
    $handleStat = @fstat($handle);
    if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
        || (($pathStat['mode'] & 0170000) !== 0100000)
        || (int)$pathStat['dev'] !== (int)$handleStat['dev']
        || (int)$pathStat['ino'] !== (int)$handleStat['ino']) {
        flock($handle, LOCK_UN);
        fclose($handle);
        throw new RuntimeException('فایل قفل اسناد پس از قفل‌گذاری تغییر کرده است.');
    }
    return $handle;
}

function knowledge_safe_document_file(string $directory, string $storedName, ?string $expectedRoot = null): ?string
{
    if ($storedName === '' || basename($storedName) !== $storedName || is_link($directory) || is_link($directory . DIRECTORY_SEPARATOR . $storedName) || ($expectedRoot !== null && is_link($expectedRoot))) return null;
    $rootLimit = realpath($expectedRoot ?? $directory);
    $root = realpath($directory);
    $real = realpath($directory . DIRECTORY_SEPARATOR . $storedName);
    if (!$rootLimit || !$root || !$real || ($root !== $rootLimit && strpos($root, $rootLimit . DIRECTORY_SEPARATOR) !== 0) || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($real)) return null;
    return $real;
}

function knowledge_manifest(string $path): array
{
    if (is_link($path)) throw new RuntimeException('فهرست فایل‌های پایگاه دانش نمی‌تواند پیوند نمادین باشد.');
    if (!file_exists($path)) return [];
    if (!is_file($path)) throw new RuntimeException('مسیر فهرست فایل‌های پایگاه دانش فایل عادی نیست.');
    $handle = @fopen($path, 'rb');
    if (!$handle) throw new RuntimeException('خواندن فهرست فایل‌های پایگاه دانش ناموفق بود؛ اطلاعات قبلی حفظ شد.');
    try {
        $pathStat = @lstat($path);
        $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']) throw new RuntimeException('فهرست فایل‌های پایگاه دانش هنگام بازکردن تغییر کرده است.');
        if (!flock($handle, LOCK_SH)) throw new RuntimeException('قفل خواندن فهرست فایل‌ها ناموفق بود.');
        $raw = stream_get_contents($handle, 5 * 1024 * 1024 + 1);
        if (!is_string($raw) || strlen($raw) > 5 * 1024 * 1024) throw new RuntimeException('حجم فهرست فایل‌های پایگاه دانش از سقف ۵ مگابایت بیشتر است.');
        $data = json_decode($raw, true);
        if (!is_array($data)) throw new RuntimeException('فهرست فایل‌های پایگاه دانش خراب است؛ برای جلوگیری از حذف اطلاعات، تغییری اعمال نشد.');
        flock($handle, LOCK_UN);
        fclose($handle);
        return $data;
    } catch (Throwable $e) {
        if (is_resource($handle)) { flock($handle, LOCK_UN); fclose($handle); }
        throw $e;
    }
}

function knowledge_save_manifest(string $path, array $manifest): void
{
    $json = json_encode(array_values($manifest), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (!is_string($json) || strlen($json) > 5 * 1024 * 1024) throw new RuntimeException('حجم فهرست فایل‌های پایگاه دانش از سقف ۵ مگابایت بیشتر است.');
    $directory = dirname($path);
    if (is_link($directory) || is_link($path) || !is_dir($directory)) throw new RuntimeException('مسیر فهرست فایل‌های پایگاه دانش معتبر نیست.');
    $temporary = @tempnam($directory, '.knowledge-manifest-');
    if (!is_string($temporary)) throw new RuntimeException('ساخت فایل موقت فهرست پایگاه دانش ناموفق بود.');
    try {
        $handle = @fopen($temporary, 'wb');
        if (!$handle) throw new RuntimeException('باز کردن فایل موقت فهرست پایگاه دانش ناموفق بود.');
        try {
            if (!flock($handle, LOCK_EX)) throw new RuntimeException('قفل نوشتن فهرست فایل‌ها ناموفق بود.');
            $length = strlen($json);
            $written = 0;
            while ($written < $length) {
                $chunk = fwrite($handle, substr($json, $written));
                if ($chunk === false || $chunk === 0) throw new RuntimeException('ذخیره فهرست فایل‌های پایگاه دانش ناقص ماند.');
                $written += $chunk;
            }
            if (!fflush($handle)) throw new RuntimeException('ثبت نهایی فهرست فایل‌های پایگاه دانش ناموفق بود.');
            flock($handle, LOCK_UN);
            fclose($handle);
        } catch (Throwable $e) {
            if (is_resource($handle)) { flock($handle, LOCK_UN); fclose($handle); }
            throw $e;
        }
        @chmod($temporary, 0600);
        if (!@rename($temporary, $path)) throw new RuntimeException('جایگزینی امن فهرست فایل‌های پایگاه دانش ناموفق بود؛ نسخه قبلی حفظ شد.');
    } finally {
        if (is_file($temporary)) @unlink($temporary);
    }
}

try {
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('اتصال دیتابیس برقرار نیست.');
    }

    auth_ensure_schema($pdo);
    $currentUser = auth_current_user($pdo);
    if (!$currentUser) knowledge_json(401, ['success' => false, 'message' => 'برای دسترسی وارد حساب کاربری شوید.']);
    if (($currentUser['role'] ?? '') === 'admin') knowledge_json(403, ['success' => false, 'message' => 'این بخش فقط برای کاربران عادی در دسترس است.']);

    $siteUrl = rtrim(trim(tenant_setting_get($pdo, (int)$currentUser['id'], 'wp_site_url')), '/');

    $userKey = 'user_' . (int)$currentUser['id'];
    $userId = (int)$currentUser['id'];
    $siteKey = tenant_site_key($pdo, $userId, $siteUrl);
    $uploadsRoot = dirname(__DIR__, 2) . '/user_uploads';
    $userRoot = $uploadsRoot . '/' . $userKey;
    $knowledgeRoot = $userRoot . '/knowledge_documents';
    $directory = $knowledgeRoot . '/' . $siteKey;
    foreach ([$uploadsRoot, $userRoot, $knowledgeRoot, $directory] as $candidateDirectory) {
        if (is_link($candidateDirectory)) throw new RuntimeException('مسیر پوشه اسناد شامل پیوند نمادین است.');
    }
    if (!is_dir($uploadsRoot) && !@mkdir($uploadsRoot, 0775, true) && !is_dir($uploadsRoot)) {
        throw new RuntimeException('ساخت ریشه بارگذاری فایل‌ها ناموفق بود.');
    }
    $legacyManifestPath = $directory . DIRECTORY_SEPARATOR . 'manifest.json';
    $manifestPath = app_user_json_path($userId, 'uploads/knowledge_documents/' . $siteKey . '/manifest.json');
    if (is_file($legacyManifestPath)) $manifestPath = app_json_path_from_legacy($legacyManifestPath, $userId);

    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت پوشه پایگاه دانش ناموفق بود.');
    }
    $realUploadsRoot = realpath($uploadsRoot);
    $realUserRoot = realpath($userRoot);
    $realKnowledgeRoot = realpath($knowledgeRoot);
    $realDirectory = realpath($directory);
    if (!$realUploadsRoot || !$realUserRoot || !$realKnowledgeRoot || !$realDirectory
        || $realUserRoot !== $realUploadsRoot . DIRECTORY_SEPARATOR . $userKey
        || $realKnowledgeRoot !== $realUserRoot . DIRECTORY_SEPARATOR . 'knowledge_documents'
        || $realDirectory !== $realKnowledgeRoot . DIRECTORY_SEPARATOR . $siteKey) {
        throw new RuntimeException('مسیر واقعی پوشه اسناد با مالک این حساب مطابقت ندارد.');
    }
    // Knowledge documents contain private user content and must never be served directly by Apache.
    $accessFile = $directory . DIRECTORY_SEPARATOR . '.htaccess';
    if (is_link($accessFile)) throw new RuntimeException('فایل محافظ پوشه اسناد معتبر نیست.');
    if (!is_file($accessFile)) {
        $accessHandle = @fopen($accessFile, 'x');
        if ($accessHandle) {
            $rules = "Options -Indexes\nRequire all denied\nDeny from all\n";
            $written = fwrite($accessHandle, $rules);
            $flushed = fflush($accessHandle);
            fclose($accessHandle);
            if ($written !== strlen($rules) || !$flushed || !@chmod($accessFile, 0644)) {
                @unlink($accessFile);
                throw new RuntimeException('ساخت فایل محافظ اسناد ناموفق بود.');
            }
        }
    }
    if (!is_file($accessFile) || is_link($accessFile)) throw new RuntimeException('فایل محافظ پوشه اسناد در دسترس نیست.');
    $accessRules = knowledge_document_read_small_file($accessFile, 4096);
    if (!is_string($accessRules) || !str_contains($accessRules, 'Options -Indexes') || !str_contains($accessRules, 'Require all denied') || !str_contains($accessRules, 'Deny from all')) {
        throw new RuntimeException('دسترسی مستقیم به پوشه اسناد مسدود نشده است؛ عملیات متوقف شد.');
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $documents = [];
        $documentManifest = knowledge_manifest($manifestPath);
        if (count($documentManifest) > 100) knowledge_json(413, ['success' => false, 'message' => 'تعداد اسناد از سقف مجاز دریافت هم‌زمان بیشتر است.']);
        foreach ($documentManifest as $document) {
            if (!is_array($document)) continue;
            $storedName = (string)($document['stored_name'] ?? '');
            if (knowledge_safe_document_file($directory, $storedName, $userRoot) === null) continue;
            $documents[] = [
                'id' => (string)($document['id'] ?? ''),
                'file_name' => (string)($document['file_name'] ?? 'بدون نام'),
                'file_type' => (string)($document['file_type'] ?? ''),
                'file_size' => (int)($document['file_size'] ?? 0),
                'text_length' => (int)($document['text_length'] ?? 0),
            ];
        }
        knowledge_json(200, ['success' => true, 'documents' => $documents]);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: GET, POST');
        knowledge_json(405, ['success' => false, 'message' => 'روش درخواست پشتیبانی نمی‌شود.']);
    }

    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfToken) || !csrf_is_valid($csrfToken)) {
        knowledge_json(403, ['success' => false, 'message' => 'نشست فرم منقضی شده است؛ صفحه را تازه‌سازی کنید.']);
    }

    // Serialize the entire document manifest read-modify-write cycle across requests.
    $mutationLockPath = $directory . DIRECTORY_SEPARATOR . '.manifest-mutation.lock';
    $mutationLock = knowledge_document_open_lock($mutationLockPath, LOCK_EX);
    register_shutdown_function(static function () use ($mutationLock): void {
        if (is_resource($mutationLock)) { flock($mutationLock, LOCK_UN); fclose($mutationLock); }
    });
    $manifest = knowledge_manifest($manifestPath);
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'delete') {
        $id = trim((string)($_POST['document_id'] ?? ''));
        if ($id === '') knowledge_json(422, ['success' => false, 'message' => 'شناسه فایل مشخص نیست.']);
        $found = false;
        $filePath = '';
        $temporaryPath = '';
        foreach ($manifest as $index => $document) {
            if (!is_array($document) || (string)($document['id'] ?? '') !== $id) continue;
            $storedName = (string)($document['stored_name'] ?? '');
            if ($storedName === '' || basename($storedName) !== $storedName) {
                knowledge_json(500, ['success' => false, 'message' => 'مسیر فایل معتبر نیست؛ حذف انجام نشد.']);
            }
            $filePath = $directory . DIRECTORY_SEPARATOR . $storedName;
            $safePath = knowledge_safe_document_file($directory, $storedName, $userRoot);
            if (file_exists($filePath) && !$safePath) {
                knowledge_json(500, ['success' => false, 'message' => 'مسیر واقعی فایل خارج از پوشه مجاز است؛ حذف متوقف شد.']);
            }
            if ($safePath) {
                $temporaryPath = $directory . DIRECTORY_SEPARATOR . '.delete-' . bin2hex(random_bytes(8));
                if (!@rename($safePath, $temporaryPath)) {
                    knowledge_json(500, ['success' => false, 'message' => 'انتقال امن فایل برای حذف ناموفق بود.']);
                }
            }
            unset($manifest[$index]);
            $found = true;
            break;
        }
        if (!$found) knowledge_json(404, ['success' => false, 'message' => 'فایل موردنظر پیدا نشد.']);
        try {
            // The extracted text is cached in the tenant-scoped processing history.
            // Remove every cached version before committing the source deletion.
            $sourceHash = (string)($document['content_hash'] ?? '');
            $sourceType = (string)($document['file_type'] ?? '');
            if (preg_match('/^[a-f0-9]{64}$/', $sourceHash)
                && preg_match('/^[a-z0-9]{2,8}$/', $sourceType)) {
                $processingHash = KnowledgeProcessingStore::fingerprint(['sha256' => $sourceHash, 'type' => $sourceType]);
                KnowledgeProcessingStore::deleteSource($pdo, $userId, $siteKey, 'document_text', $processingHash);
            }
            knowledge_save_manifest($manifestPath, $manifest);
        } catch (Throwable $saveError) {
            if ($temporaryPath !== '' && is_file($temporaryPath) && !@rename($temporaryPath, $filePath)) {
                error_log('[Knowledge document delete rollback] Could not restore ' . $filePath);
            }
            throw $saveError;
        }
        if ($temporaryPath !== '' && is_file($temporaryPath) && !@unlink($temporaryPath)) {
            error_log('[Knowledge document delete cleanup] Could not remove ' . $temporaryPath);
        }
        knowledge_json(200, ['success' => true, 'message' => 'فایل از پایگاه دانش حذف شد.']);
    }

    if ($action !== 'upload') {
        knowledge_json(422, ['success' => false, 'message' => 'عملیات نامعتبر است.']);
    }

    $allowed = ['txt', 'md', 'csv', 'json', 'xml', 'html', 'htm', 'docx', 'xlsx', 'pptx', 'pdf'];
    $maxBytes = 10 * 1024 * 1024;
    $files = $_FILES['knowledge_files'] ?? null;
    if (!is_array($files) || !isset($files['name']) || !is_array($files['name'])) {
        knowledge_json(422, ['success' => false, 'message' => 'فایلی برای بارگذاری انتخاب نشده است.']);
    }
    if (count($files['name']) > 5) knowledge_json(422, ['success' => false, 'message' => 'در هر بار حداکثر ۵ فایل انتخاب کنید.']);

    $maxStoredDocuments = 100;
    $maxStoredDocumentBytes = 100 * 1024 * 1024;
    $maxBatchDocumentBytes = 50 * 1024 * 1024;
    $existingDocumentBytes = 0;
    foreach ($manifest as $existingDocument) {
        if (!is_array($existingDocument)) continue;
        $existingPath = knowledge_safe_document_file($directory, basename((string)($existingDocument['stored_name'] ?? '')), $userRoot);
        if ($existingPath === null) continue;
        $existingSize = @filesize($existingPath);
        if (is_int($existingSize) && $existingSize > 0) $existingDocumentBytes += $existingSize;
    }
    $batchDocumentBytes = 0;
    $newDocumentBytes = 0;
    $results = [];
    $originalManifest = $manifest;
    $createdFiles = [];
    foreach ($files['name'] as $i => $originalName) {
        $name = basename((string)$originalName);
        $error = (int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            $results[] = ['success' => false, 'name' => $name, 'message' => 'بارگذاری فایل ناموفق بود (کد ' . $error . ').'];
            continue;
        }
        $tmp = (string)($files['tmp_name'][$i] ?? '');
        $size = (int)($files['size'][$i] ?? 0);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed, true)) {
            $results[] = ['success' => false, 'name' => $name, 'message' => 'قالب فایل پشتیبانی نمی‌شود.'];
            continue;
        }
        if ($size < 1 || $size > $maxBytes || !is_uploaded_file($tmp)) {
            $results[] = ['success' => false, 'name' => $name, 'message' => 'حجم یا محتوای فایل معتبر نیست؛ سقف هر فایل ۱۰ مگابایت است.'];
            continue;
        }
        if (count($manifest) >= $maxStoredDocuments) {
            $results[] = ['success' => false, 'name' => $name, 'message' => 'سقف ۱۰۰ سند برای این مجموعه تکمیل شده است.'];
            continue;
        }
        if ($batchDocumentBytes + $size > $maxBatchDocumentBytes) {
            $results[] = ['success' => false, 'name' => $name, 'message' => 'حجم مجموع فایل‌های این نوبت از سقف ۵۰ مگابایت بیشتر است.'];
            continue;
        }
        if ($existingDocumentBytes + $newDocumentBytes + $size > $maxStoredDocumentBytes) {
            $results[] = ['success' => false, 'name' => $name, 'message' => 'حجم ذخیره‌شده اسناد از سقف ۱۰۰ مگابایت عبور می‌کند.'];
            continue;
        }
        $batchDocumentBytes += $size;

        $id = bin2hex(random_bytes(12));
        $storedName = $id . '.' . $ext;
        $target = $directory . DIRECTORY_SEPARATOR . $storedName;
        if (!move_uploaded_file($tmp, $target)) {
            $results[] = ['success' => false, 'name' => $name, 'message' => 'ذخیره فایل روی سرور ناموفق بود.'];
            continue;
        }
        $createdFiles[] = $target;
        $safeTarget = knowledge_safe_document_file($directory, $storedName, $userRoot);
        if ($safeTarget === null) {
            if (is_link($target) || is_file($target)) @unlink($target);
            $createdFiles = array_values(array_filter($createdFiles, static fn($file) => $file !== $target));
            $results[] = ['success' => false, 'name' => $name, 'message' => 'مسیر ذخیره فایل معتبر نیست.'];
            continue;
        }
        $target = $safeTarget;
        $processingRunId = 0;
        $processingSourceVersion = 0;
        try {
            $fileHash = hash_file('sha256', $target);
            if (!is_string($fileHash)) throw new RuntimeException('محاسبه شناسه محتوای فایل ناموفق بود.');
            $processing = KnowledgeProcessingStore::begin(
                $pdo,
                (int)$currentUser['id'],
                $siteKey,
                'document_text',
                ['sha256' => $fileHash, 'type' => $ext],
                'document-reader-v1',
                'local-extractor',
                ['file_type' => $ext, 'file_size' => $size]
            );
            if ($processing['status'] === 'busy') {
                throw new RuntimeException('این فایل هم‌اکنون در حال پردازش است؛ چند لحظه دیگر دوباره تلاش کنید.');
            }
            if ($processing['status'] === 'cached') {
                $extracted = (string)($processing['result']['text'] ?? '');
            } else {
                $processingRunId = (int)$processing['run_id'];
                $processingSourceVersion = (int)$processing['source_version'];
                $extracted = KnowledgeDocumentReader::extract($target, $ext);
            }
            $extracted = trim(mb_substr(trim($extracted), 0, 7000, 'UTF-8'));
            if ($extracted === '') throw new RuntimeException('متن ذخیره‌شده برای این فایل خالی است.');
            if ($processingRunId > 0) {
                KnowledgeProcessingStore::complete($pdo, $processingRunId, $processingSourceVersion, ['text' => $extracted]);
                $processingRunId = 0;
            }
            $manifest[] = [
                'id' => $id,
                'stored_name' => $storedName,
                'file_name' => $name,
                'file_type' => $ext,
                'file_size' => $size,
                'content_hash' => $fileHash,
                'processing_version' => (int)($processing['source_version'] ?? 1),
                'text_length' => mb_strlen($extracted, 'UTF-8'),
                'uploaded_at' => date('c'),
            ];
            $newDocumentBytes += $size;
            $results[] = ['success' => true, 'name' => $name, 'message' => $processing['status'] === 'cached' ? 'ذخیره شد؛ متن استخراج‌شده از پردازش قبلی بازیابی شد.' : 'ذخیره شد و متن استخراج‌شده ثبت شد.'];
        } catch (Throwable $e) {
            $fileErrorId = bin2hex(random_bytes(8));
            error_log('[Knowledge document upload][' . $fileErrorId . '] ' . $e->getMessage());
            if ($processingRunId > 0) KnowledgeProcessingStore::fail($pdo, $processingRunId, $processingSourceVersion, 'استخراج متن سند ناموفق بود.');
            if (is_file($target) && !@unlink($target)) error_log('[Knowledge document upload cleanup] Could not remove ' . $target);
            $createdFiles = array_values(array_filter($createdFiles, static fn($file) => $file !== $target));
            $results[] = ['success' => false, 'name' => $name, 'message' => 'پردازش فایل ناموفق بود. شناسه پیگیری: ' . $fileErrorId];
        }
    }

    try {
        if ($manifest !== $originalManifest) knowledge_save_manifest($manifestPath, $manifest);
    } catch (Throwable $manifestError) {
        // The atomic manifest writer preserves the previous index on failure.
        // Remove only files created by this request; never touch earlier uploads.
        foreach ($createdFiles as $createdFile) {
            if (is_file($createdFile) && !@unlink($createdFile)) error_log('[Knowledge document upload rollback] Could not remove ' . $createdFile);
        }
        throw $manifestError;
    }
    $successCount = count(array_filter($results, static function (array $item): bool { return !empty($item['success']); }));
    knowledge_json(200, [
        'success' => $successCount > 0,
        'message' => $successCount > 0 ? 'پردازش فایل‌های پایگاه دانش انجام شد.' : 'هیچ فایلی ثبت نشد.',
        'results' => $results,
    ]);
} catch (Throwable $e) {
    $errorId = bin2hex(random_bytes(8));
    error_log('[Knowledge base][' . $errorId . '] ' . $e->getMessage());
    knowledge_json(500, ['success' => false, 'message' => 'خطای داخلی پایگاه دانش رخ داد. شناسه پیگیری: ' . $errorId]);
}
