<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/media_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/ui.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';
$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = $isAjax ? cms_current_user() : cms_require_permission('media.manage');
if ($isAjax) {
    if ($actor === null) cms_admin_json_response(false, 'نشست مدیریت منقضی شده است؛ دوباره وارد مدیریت شوید.', 401);
    if (!cms_user_has_permission((int) $actor['id'], 'media.manage')) {
        cms_admin_json_response(false, 'اجازه دسترسی به مدیریت رسانه را ندارید.', 403);
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $_GET !== []) {
    http_response_code(400);
    exit('درخواست رسانه نباید پارامتر نشانی داشته باشد.');
}
$pdo = cms_auth_db();
$error = '';
$notice = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? 0, FILTER_VALIDATE_INT);
    $postLimitBytes = cms_media_ini_size_bytes(ini_get('post_max_size'));
    if (is_int($contentLength) && $contentLength > 0 && $postLimitBytes !== PHP_INT_MAX
        && $contentLength > $postLimitBytes && $_POST === [] && $_FILES === []) {
        $error = 'حجم فایل‌ها از محدودیت post_max_size سرور بیشتر است؛ مقدار آن را در php.ini افزایش دهید.';
        if ($isAjax) cms_admin_json_response(false, $error, 413);
    } elseif (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        $submittedCsrf = $_POST['csrf'] ?? null;
        $sessionCsrf = $_SESSION['cms_csrf'] ?? null;
        $csrfReason = !is_string($submittedCsrf) ? 'missing_or_non_string'
            : (preg_match('/\\A[a-f0-9]{64}\\z/D', $submittedCsrf) !== 1 ? 'malformed'
                : (!is_string($sessionCsrf) ? 'session_token_missing'
                    : (!hash_equals($sessionCsrf, $submittedCsrf) ? 'token_mismatch' : 'validation_failed')));
        error_log('CMS media CSRF rejected: reason=' . $csrfReason
            . '; session_cookie=' . (isset($_COOKIE[session_name()]) ? 'present' : 'missing')
            . '; session_active=' . (session_status() === PHP_SESSION_ACTIVE ? 'yes' : 'no'));
        cms_security_audit_log('media_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        if ($isAjax) cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $action = $error === '' ? ($_POST['action'] ?? null) : null;
    try {
        if ($error !== '') {
            // The request exceeded the PHP POST body limit; keep the upload form visible.
        } else {
        if (!is_string($action) || !in_array($action, ['upload', 'scan_import', 'update_alt', 'delete'], true)) {
            throw new InvalidArgumentException('عملیات رسانه معتبر نیست.');
        }
        $allowedPostFields = match ($action) {
            'upload' => ['csrf', 'action'],
            'scan_import' => ['csrf', 'action', 'cursor'],
            'update_alt' => ['csrf', 'action', 'public_id', 'alt_text'],
            'delete' => ['csrf', 'action', 'public_id'],
        };
        $allowedFileFields = $action === 'upload' ? ['media_files'] : [];
        if (array_diff(array_keys($_POST), $allowedPostFields) !== []
            || array_diff(array_keys($_FILES), $allowedFileFields) !== []) {
            throw new InvalidArgumentException('فیلدهای درخواست رسانه معتبر نیستند.');
        }
        if ($action === 'upload') {
            $files = $_FILES['media_files'] ?? null;
            $fileFieldNames = ['name', 'type', 'tmp_name', 'error', 'size'];
            if (!is_array($files)
                || array_diff(array_keys($files), [...$fileFieldNames, 'full_path']) !== []
                || array_diff($fileFieldNames, array_keys($files)) !== []
                || !is_array($files['name']) || !array_is_list($files['name'])
                || !is_array($files['type']) || !array_is_list($files['type'])
                || !is_array($files['tmp_name']) || !array_is_list($files['tmp_name'])
                || !is_array($files['error']) || !array_is_list($files['error'])
                || !is_array($files['size']) || !array_is_list($files['size'])
                || count($files['name']) < 1 || count($files['name']) > 20
                || count($files['tmp_name']) !== count($files['name'])
                || count($files['type']) !== count($files['name'])
                || count($files['error']) !== count($files['name'])
                || count($files['size']) !== count($files['name'])
                || (isset($files['full_path']) && (!is_array($files['full_path'])
                    || !array_is_list($files['full_path'])
                    || count($files['full_path']) !== count($files['name'])))) {
                throw new InvalidArgumentException('یک تا ۲۰ فایل برای بارگذاری انتخاب کنید.');
            }
            $batchBytes = 0;
            foreach ($files['size'] as $fileSize) {
                if (!is_int($fileSize) || $fileSize < 0 || $fileSize > CMS_MEDIA_MAX_VIDEO_BYTES) {
                    throw new InvalidArgumentException('اندازه یکی از فایل‌های انتخاب‌شده معتبر نیست.');
                }
                $batchBytes += $fileSize;
                if ($batchBytes > CMS_MEDIA_MAX_BATCH_BYTES) {
                    throw new InvalidArgumentException('حجم مجموع فایل‌های هر نوبت نباید از ۵۰۰ مگابایت بیشتر باشد.');
                }
            }

            $uploadErrorMessage = static function (int $code): string {
                return match ($code) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم فایل از محدودیت آپلود PHP بیشتر است.',
                    UPLOAD_ERR_PARTIAL => 'فایل فقط به‌صورت ناقص ارسال شده است.',
                    UPLOAD_ERR_NO_TMP_DIR => 'پوشه موقت آپلود PHP وجود ندارد یا تنظیم نشده است.',
                    UPLOAD_ERR_CANT_WRITE => 'سرور نتوانست فایل را روی دیسک بنویسد.',
                    UPLOAD_ERR_EXTENSION => 'یک افزونه PHP مانع بارگذاری فایل شده است.',
                    UPLOAD_ERR_NO_FILE => 'هیچ فایلی به سرور نرسیده است.',
                    default => 'خطای نامشخص در دریافت فایل از سرور.',
                };
            };
            $uploadedCount = 0;
            $failedCount = 0;
            $firstUploadError = '';
            foreach (array_keys($files['name']) as $index) {
                if (($files['error'][$index] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $upload = [
                    'name' => $files['name'][$index] ?? null,
                    'tmp_name' => $files['tmp_name'][$index] ?? null,
                    'error' => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $files['size'][$index] ?? null,
                ];
                $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
                if (!is_int($uploadError) || $uploadError !== UPLOAD_ERR_OK) {
                    $failedCount++;
                    $firstUploadError = $firstUploadError ?: $uploadErrorMessage(is_int($uploadError) ? $uploadError : -1);
                    continue;
                }
                try {
                    $createdMedia = cms_media_repository_create($pdo, (int) $actor['id'], $upload, '');
                    $uploadedCount++;
                    cms_security_audit_log(
                        'media_upload_success',
                        (string) $actor['username'],
                        filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null,
                        'media:' . (string) $createdMedia['public_id']
                    );
                } catch (Throwable $uploadException) {
                    $failedCount++;
                    $firstUploadError = $firstUploadError ?: $uploadException->getMessage();
                    error_log('CMS media batch upload item failed: ' . $uploadException->getMessage());
                }
            }

            if ($uploadedCount === 0) {
                throw new InvalidArgumentException($firstUploadError !== '' ? $firstUploadError : 'هیچ فایلی به سرور نرسیده است؛ دوباره فایل را انتخاب کنید.');
            }
            if ($isAjax) cms_admin_json_response(true, number_format($uploadedCount) . ' فایل بارگذاری شد.' . ($failedCount > 0 ? ' بارگذاری ' . number_format($failedCount) . ' فایل ناموفق بود.' : ''), 200, ['uploaded' => $uploadedCount, 'failed' => $failedCount]);
            header('Location: ' . CMS_BASE_PATH . '/admin/media.php?uploaded=' . $uploadedCount . '&failed=' . $failedCount, true, 303);
            exit;
        }
        if ($action === 'scan_import') {
            $scanCursor = $_POST['cursor'] ?? '';
            if (!is_string($scanCursor)) {
                throw new InvalidArgumentException('نشانگر ادامه اسکن معتبر نیست.');
            }
            $importResult = cms_media_repository_import_public_directory($pdo, (int) $actor['id'], 20, $scanCursor);
            cms_security_audit_log(
                'media_directory_import',
                (string) $actor['username'],
                filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null,
                'imported:' . (int) $importResult['imported'] . ';duplicates:' . (int) $importResult['duplicates'] . ';failed:' . (int) $importResult['failed']
            );
            $hasMore = (int) $importResult['remaining'] > 0 && is_string($importResult['next_cursor'] ?? null);
            $redirect = CMS_BASE_PATH . '/admin/media.php?imported=' . (int) $importResult['imported']
                . '&duplicates=' . (int) $importResult['duplicates'] . '&import_failed=' . (int) $importResult['failed']
                . '&more=' . ($hasMore ? '1' : '0');
            if ($isAjax) cms_admin_json_response(true, number_format((int) $importResult['imported']) . ' فایل وارد شد؛ ' . number_format((int) $importResult['duplicates']) . ' مورد تکراری بود.', 200, ['imported' => (int) $importResult['imported'], 'duplicates' => (int) $importResult['duplicates'], 'failed' => (int) $importResult['failed'], 'has_more' => $hasMore, 'next_cursor' => $hasMore ? $importResult['next_cursor'] : null]);
            if ($hasMore) {
                $redirect .= '&cursor=' . rawurlencode($importResult['next_cursor']);
            }
            header('Location: ' . $redirect, true, 303);
            exit;
        }
        if ($action === 'update_alt') {
            $id = $_POST['public_id'] ?? null;
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'media.manage')) {
                throw new RuntimeException('Media-management permission was revoked.');
            }
            if (!is_string($id) || !cms_media_public_id_is_valid($id)
                || !cms_media_repository_update_alt($pdo, $id, $_POST['alt_text'] ?? null)) {
                throw new InvalidArgumentException('رسانه پیدا نشد یا متن جایگزین تغییر نکرد.');
            }
            $pdo->commit();
            cms_security_audit_log(
                'media_alt_updated',
                (string) $actor['username'],
                filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null,
                'media:' . $id
            );
            if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
                && str_contains(strtolower($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
                echo json_encode(['ok' => true, 'message' => 'ذخیره شد.'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                exit;
            }
            header('Location: ' . CMS_BASE_PATH . '/admin/media.php?updated=1', true, 303);
            exit;
        }
        if ($action === 'delete') {
            $id = $_POST['public_id'] ?? null;
            if (!is_string($id) || !cms_media_public_id_is_valid($id)
                || !cms_media_repository_delete($pdo, (int) $actor['id'], $id)) {
                throw new InvalidArgumentException('رسانه پیدا نشد یا حذف نشد.');
            }
            try {
                cms_security_audit_log(
                    'media_deleted',
                    (string) $actor['username'],
                    filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null,
                    'media:' . $id
                );
            } catch (Throwable $auditException) {
                error_log('Media deletion audit log failed: ' . get_class($auditException) . ': ' . $auditException->getMessage());
            }
            if ($isAjax) cms_admin_json_response(true, 'رسانه حذف شد.', 200, ['deleted' => true]);
            header('Location: ' . CMS_BASE_PATH . '/admin/media.php?deleted=1', true, 303);
            exit;
        }
        throw new InvalidArgumentException('عملیات رسانه معتبر نیست.');
        }
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $exception->getMessage();
        if (($action ?? null) === 'upload' && in_array($error, [
            'مسیر عمومی رسانه معتبر نیست.',
            'ساخت پوشه عمومی رسانه ممکن نیست.',
            'ایجاد حفاظت پوشه عمومی رسانه ممکن نیست.',
            'نوشتن قوانین حفاظت پوشه عمومی رسانه ناموفق بود.',
            'نوشتن قوانین حفاظت رسانه ناموفق بود.',
            'کپی امن فایل به پوشه عمومی رسانه ناموفق بود.',
            'تنظیم مجوز فایل عمومی رسانه ناممکن است.',
            'تنظیم مجوز فایل عمومی رسانه ناموفق است.',
            'ثبت امن فایل در پوشه عمومی رسانه ناموفق بود.',
            'ساخت فایل موقت به‌روزرسانی حفاظت رسانه ممکن نیست.',
            'آماده‌سازی به‌روزرسانی امن قوانین حفاظت رسانه ناموفق بود.',
            'جایگزینی امن قوانین حفاظت رسانه ناموفق بود.',
        ], true)) {
            $error = 'بارگذاری دستی به پوشه عمومی akampack/media دسترسی نوشتن ندارد. مالکیت پوشه و مجوز آن را با کاربر PHP هاست بررسی کنید؛ اسکن پوشه به این مجوز نیاز ندارد.';
        }
        if ($isAjax) cms_admin_json_response(false, $error, 422);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log(
            'CMS media operation failed'
            . ' [action=' . (is_string($action ?? null) ? $action : 'unknown') . ']'
            . ' [' . get_class($exception) . ']'
            . ' [code=' . (string) $exception->getCode() . ']'
            . ' [message=' . $exception->getMessage() . ']'
            . ' [file=' . $exception->getFile() . ':' . $exception->getLine() . ']'
        );
        $message = $exception->getMessage();
        $publicMediaWriteFailure = in_array($message, [
            'مسیر عمومی رسانه معتبر نیست.',
            'ساخت پوشه عمومی رسانه ممکن نیست.',
            'ایجاد حفاظت پوشه عمومی رسانه ممکن نیست.',
            'نوشتن قوانین حفاظت پوشه عمومی رسانه ناموفق بود.',
            'نوشتن قوانین حفاظت رسانه ناموفق بود.',
            'کپی امن فایل به پوشه عمومی رسانه ناموفق بود.',
            'تنظیم مجوز فایل عمومی رسانه ناممکن است.',
            'تنظیم مجوز فایل عمومی رسانه ناموفق است.',
            'ثبت امن فایل در پوشه عمومی رسانه ناموفق بود.',
            'ساخت فایل موقت به‌روزرسانی حفاظت رسانه ممکن نیست.',
            'آماده‌سازی به‌روزرسانی امن قوانین حفاظت رسانه ناموفق بود.',
            'جایگزینی امن قوانین حفاظت رسانه ناموفق بود.',
        ], true);
        $error = ($action ?? null) === 'scan_import'
            ? 'اسکن پوشه رسانه عمومی انجام نشد. جزئیات خطا در گزارش خطای PHP ثبت شد؛ پوشه akampack/media و مجوز دسترسی آن را بررسی کنید.'
            : ($publicMediaWriteFailure
                ? 'بارگذاری دستی به پوشه عمومی akampack/media دسترسی نوشتن ندارد. مالکیت پوشه و مجوز آن را با کاربر PHP هاست بررسی کنید؛ اسکن پوشه به این مجوز نیاز ندارد.'
                : 'عملیات رسانه انجام نشد. مسیر فضای ذخیره‌سازی، مجوز پوشه مدیا و محدودیت‌های آپلود سرور را بررسی کنید.');
        if ($isAjax) cms_admin_json_response(false, $error, 500);
    }
}

$allowedQueryKeys = ['updated', 'deleted', 'uploaded', 'failed', 'imported', 'duplicates', 'import_failed', 'more', 'page', 'cursor', 'q', 'type'];
if (array_diff(array_keys($_GET), $allowedQueryKeys) !== []) {
    http_response_code(400);
    exit('پارامترهای نشانی رسانه معتبر نیستند.');
}
foreach ($_GET as $queryValue) {
    if (!is_string($queryValue)) {
        http_response_code(400);
        exit('مقدار پارامتر نشانی رسانه معتبر نیست.');
    }
}
foreach (['updated' => 'متن تصویر ذخیره شد.', 'deleted' => 'رسانه حذف شد.'] as $key => $message) {
    if (isset($_GET[$key])) {
        if ($_GET[$key] !== '1') {
            http_response_code(400);
            exit('وضعیت عملیات رسانه معتبر نیست.');
        }
        $notice = $message;
        break;
    }
}
$uploadedCount = 0;
$failedCount = 0;
foreach (['uploaded', 'failed'] as $key) {
    if (!isset($_GET[$key])) {
        continue;
    }
    if (preg_match('/\\A(?:0|[1-9][0-9]?)\\z/D', $_GET[$key]) !== 1
        || (int) $_GET[$key] > 20) {
        http_response_code(400);
        exit('تعداد فایل‌های عملیات رسانه معتبر نیست.');
    }
    if ($key === 'uploaded') {
        $uploadedCount = (int) $_GET[$key];
    } else {
        $failedCount = (int) $_GET[$key];
    }
}
if ($uploadedCount > 0) {
    $notice = number_format($uploadedCount) . ' فایل رسانه به کتابخانه اضافه شد.';
    if ($failedCount > 0) {
        $notice .= ' بارگذاری ' . number_format($failedCount) . ' فایل ناموفق بود.';
    }
}
$importedCount = 0;
$duplicateCount = 0;
$importFailedCount = 0;
foreach (['imported' => 'importedCount', 'duplicates' => 'duplicateCount', 'import_failed' => 'importFailedCount'] as $key => $target) {
    if (!isset($_GET[$key])) {
        continue;
    }
    if (preg_match('/\\A(?:0|[1-9][0-9]{0,5})\\z/D', $_GET[$key]) !== 1 || (int) $_GET[$key] > 100000) {
        http_response_code(400);
        exit('تعداد فایل‌های اسکن‌شده معتبر نیست.');
    }
    $$target = (int) $_GET[$key];
}
$hasImportMore = false;
$importCursor = '';
$hasImportStatus = isset($_GET['imported']) || isset($_GET['duplicates']) || isset($_GET['import_failed']) || isset($_GET['more']);
if (isset($_GET['cursor']) && !$hasImportStatus) {
    http_response_code(400);
    exit('نشانگر اسکن بدون وضعیت ادامه معتبر نیست.');
}
if ($hasImportStatus) {
    if (isset($_GET['more']) && !in_array($_GET['more'], ['0', '1'], true)) {
        http_response_code(400);
        exit('وضعیت ادامه اسکن معتبر نیست.');
    }
    $hasImportMore = ($_GET['more'] ?? '0') === '1';
    if ($hasImportMore) {
        $cursorValue = $_GET['cursor'] ?? null;
        if (!is_string($cursorValue) || strlen($cursorValue) > 342
            || preg_match('/\A[A-Za-z0-9_-]{1,342}\z/D', $cursorValue) !== 1) {
            http_response_code(400);
            exit('نشانگر ادامه اسکن معتبر نیست.');
        }
        $importCursor = $cursorValue;
    } elseif (isset($_GET['cursor'])) {
        http_response_code(400);
        exit('نشانگر اسکن بدون ادامه معتبر نیست.');
    }
    $notice = number_format($importedCount) . ' فایل رسانه‌ای جدید وارد شد؛ '
        . number_format($duplicateCount) . ' مورد تکراری بود؛ '
        . number_format($importFailedCount) . ' مورد نامعتبر یا ناموفق بود.';
    if ($hasImportMore) {
        $notice .= ' فایل‌های بیشتری باقی مانده‌اند؛ برای ادامه، دکمه ادامه اسکن را بزن.';
    }
}
$pageInput = $_GET['page'] ?? '1';
if (preg_match('/\\A[1-9][0-9]{0,5}\\z/D', $pageInput) !== 1) {
    http_response_code(400);
    exit('شماره صفحه رسانه معتبر نیست.');
}
$page = min((int) $pageInput, 100000);
$searchInput = $_GET['q'] ?? '';
$mimeTypeInput = $_GET['type'] ?? '';
if (preg_match('//u', $searchInput) !== 1 || strlen($searchInput) > 200
    || preg_match('/[\\x00-\\x1F\\x7F]/', $searchInput) === 1
    || !in_array($mimeTypeInput, ['', 'image', 'video'], true)) {
    http_response_code(400);
    exit('فیلترهای کتابخانه رسانه معتبر نیستند.');
}
$filters = cms_media_repository_filters($searchInput, $mimeTypeInput);
$totalItems = cms_media_repository_count($pdo, $filters);
$typeCounts = $pdo->query("SELECT SUM(CASE WHEN mime_type LIKE 'image/%' THEN 1 ELSE 0 END) AS images, SUM(CASE WHEN mime_type LIKE 'video/%' THEN 1 ELSE 0 END) AS videos FROM media_items")->fetch(PDO::FETCH_ASSOC) ?: ['images' => 0, 'videos' => 0];
$imageCount = (int) ($typeCounts['images'] ?? 0);
$videoCount = (int) ($typeCounts['videos'] ?? 0);
$totalPages = max(1, (int) ceil($totalItems / 48));
$page = min($page, $totalPages);
$items = cms_media_repository_list($pdo, $page, 48, $filters);
$uploadIniBytes = cms_media_ini_size_bytes(ini_get('upload_max_filesize'));
$postIniBytes = cms_media_ini_size_bytes(ini_get('post_max_size'));
$maxUploadFiles = max(0, (int) ini_get('max_file_uploads'));
$uploadEnabled = filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOLEAN);
$effectiveImageBytes = min(CMS_MEDIA_MAX_BYTES, $uploadIniBytes);
$effectiveVideoBytes = min(CMS_MEDIA_MAX_VIDEO_BYTES, $uploadIniBytes);
$effectiveBatchBytes = min(CMS_MEDIA_MAX_BATCH_BYTES, $postIniBytes === PHP_INT_MAX ? PHP_INT_MAX : max(0, $postIniBytes - 1_048_576));
$effectiveFileCount = $uploadEnabled ? min(20, $maxUploadFiles) : 0;
$uploadTempDirectory = trim((string) ini_get('upload_tmp_dir'));
if ($uploadTempDirectory === '') $uploadTempDirectory = sys_get_temp_dir();
$uploadTempReady = is_dir($uploadTempDirectory) && is_writable($uploadTempDirectory);
$publicMediaDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'media';
$publicMediaExists = is_dir($publicMediaDirectory) && !is_link($publicMediaDirectory);
$publicMediaWritable = $publicMediaExists
    ? is_writable($publicMediaDirectory)
    : is_writable(dirname($publicMediaDirectory));
$pageUrl = static function (int $targetPage) use ($filters): string {
    $query = ['page' => $targetPage];
    if ($filters['search'] !== '') {
        $query['q'] = $filters['search'];
    }
    if ($filters['mime_type'] !== '') {
        $query['type'] = $filters['mime_type'];
    }
    return CMS_BASE_PATH . '/admin/media.php?' . http_build_query($query);
};
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>کتابخانه رسانه</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/media.css?v=media-layout-8')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=4-20261223')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/media.js?v=media-upload-20261230-2')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js')) ?>" defer></script>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'media'; $adminTitle = 'رسانه'; require __DIR__ . '/layout-start.php'; ?>
<main class="media-page">
<header class="media-heading">

<p class="notice success" data-media-operation-status role="status" hidden></p>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php') ?>" class="media-scan-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="scan_import">
<?php if ($hasImportMore): ?><input type="hidden" name="cursor" value="<?= cms_escape($importCursor) ?>"><?php endif; ?>
<button type="submit" class="media-scan-button">
<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"></circle><path d="m16 16 5 5"></path></svg>
<?= $hasImportMore ? 'ادامه اسکن' : 'اسکن پوشه مدیا' ?>
</button>
</form>
<p class="media-scan-status" data-media-scan-status role="status" aria-live="polite" hidden></p>
</header>
<?php if ($error !== ''): ?><p class="notice error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>

<section class="panel media-upload-panel">
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php') ?>" enctype="multipart/form-data" class="media-upload" data-media-upload data-max-image-bytes="<?= $effectiveImageBytes ?>" data-max-video-bytes="<?= $effectiveVideoBytes ?>" data-max-batch-bytes="<?= $effectiveBatchBytes ?>" data-max-files="<?= $effectiveFileCount ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="upload">
<label class="media-dropzone" tabindex="0" aria-label="انتخاب یا رهاکردن تصویر و ویدئو برای بارگذاری">
<span aria-hidden="true">+</span>
<input type="file" name="media_files[]" accept="image/jpeg,image/png,image/webp,video/mp4,video/webm" multiple required>
</label>
<p class="media-upload-status" data-upload-status role="status" aria-live="polite">تصویر یا ویدئو را اینجا رها کن یا روی + بزن؛ <?= $effectiveFileCount > 0 ? 'حداکثر ' . number_format($effectiveFileCount) . ' فایل در هر نوبت.' : 'بارگذاری فایل در PHP روی این هاست غیرفعال است.' ?></p>
<button type="submit" class="media-upload-submit">بارگذاری</button>
</form>
<p class="hint media-upload-environment" role="status">
محدودیت واقعی PHP این هاست: تصویر <?= cms_escape(ini_get('upload_max_filesize') ?: 'نامحدود') ?>، درخواست <?= cms_escape(ini_get('post_max_size') ?: 'نامحدود') ?>، تعداد فایل <?= $maxUploadFiles ?>، زمان دریافت <?= cms_escape(ini_get('max_input_time') ?: 'نامشخص') ?> ثانیه، زمان پردازش <?= cms_escape(ini_get('max_execution_time') ?: 'نامشخص') ?> ثانیه، حافظه <?= cms_escape(ini_get('memory_limit') ?: 'نامشخص') ?>.
حداکثر قابل‌استفاده در این فرم: تصویر <?= cms_escape(number_format($effectiveImageBytes / 1_048_576, 1)) ?> مگابایت، ویدئو <?= cms_escape(number_format($effectiveVideoBytes / 1_048_576, 1)) ?> مگابایت، مجموع <?= cms_escape(number_format($effectiveBatchBytes / 1_048_576, 1)) ?> مگابایت.
<?= !$uploadEnabled ? 'بارگذاری PHP خاموش است. ' : '' ?><?= !$uploadTempReady ? 'پوشه موقت آپلود PHP قابل‌نوشتن نیست. ' : '' ?><?= !$publicMediaWritable ? 'پوشه عمومی akampack/media نه قابل‌نوشتن است و نه قابل‌ساخت؛ اسکن ممکن است همچنان کار کند.' : ($publicMediaExists ? 'پوشه عمومی مدیا قابل‌نوشتن است.' : 'پوشه عمومی مدیا هنوز ساخته نشده، اما کاربر PHP اجازه ساخت آن را دارد.') ?>
</p>
</section>
<section class="media-library">
<div class="media-library-heading"><h2>فایل‌های بارگذاری‌شده</h2><span class="media-total-count"><?= number_format($totalItems) ?> فایل مطابق فیلتر</span><div class="media-type-counts" aria-label="تعداد فایل‌ها"><div class="media-count-images"><strong><?= number_format($imageCount) ?></strong><span>تصویر</span></div><div class="media-count-videos"><strong><?= number_format($videoCount) ?></strong><span>ویدئو</span></div></div></div>
<form method="get" action="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php') ?>" class="media-filters">
<label>جست‌وجوی نام یا متن جایگزین<input type="search" name="q" maxlength="200" value="<?= cms_escape($filters['search']) ?>" placeholder="نام فایل یا متن جایگزین…"></label>
<label>نوع رسانه<select name="type"><option value="" <?= $filters['mime_type'] === '' ? 'selected' : '' ?>>همه فایل‌ها</option><option value="image" <?= $filters['mime_type'] === 'image' ? 'selected' : '' ?>>تصویر</option><option value="video" <?= $filters['mime_type'] === 'video' ? 'selected' : '' ?>>ویدئو</option></select></label>
<button type="submit">اعمال فیلتر</button>
<?php if ($filters['search'] !== '' || $filters['mime_type'] !== ''): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php') ?>">پاک کردن فیلتر</a><?php endif; ?>
</form>

<?php if ($items === []): ?><p class="empty"><?= $filters['search'] !== '' || $filters['mime_type'] !== '' ? 'فایلی با فیلترهای انتخاب‌شده پیدا نشد.' : 'هنوز فایلی در کتابخانه ثبت نشده است.' ?></p><?php else: ?>
<div class="media-grid">
<?php foreach ($items as $item): ?>
<article class="media-card">
<div class="media-preview">
<?php if (str_starts_with((string) $item['mime_type'], 'video/')): ?>
<video src="<?= cms_escape(cms_media_public_url($item)) ?>" controls preload="metadata" playsinline></video>
<?php else: ?>
<img src="<?= cms_escape(cms_media_public_url($item)) ?>" alt="<?= cms_escape((string) $item['alt_text']) ?>" loading="lazy" width="<?= max(1, (int) $item['width']) ?>" height="<?= max(1, (int) $item['height']) ?>">
<?php endif; ?>
<small class="media-edit-status" data-alt-status aria-live="polite"></small>
</div>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php') ?>" class="media-edit">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="update_alt">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $item['public_id']) ?>">
<input type="text" name="alt_text" maxlength="500" value="<?= cms_escape(trim((string) $item['alt_text']) !== '' ? (string) $item['alt_text'] : (str_starts_with((string) $item['mime_type'], 'image/') ? pathinfo((string) $item['original_name'], PATHINFO_FILENAME) : '')) ?>" placeholder="نام تصویر (متن جایگزین)" aria-label="نام تصویر" autocomplete="off">
</form>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php') ?>" class="media-delete" data-media-delete>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="delete">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $item['public_id']) ?>">
<button type="submit" class="danger media-delete-button" aria-label="حذف رسانه" title="حذف رسانه"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 6h18M8 6V4h8v2m3 0-.9 14H5.9L5 6m4 4v6m6-6v6"></path></svg></button>
</form>
</article>
<?php endforeach; ?>
</div><?php endif; ?>
<?php if ($totalPages > 1): ?>
<nav class="pagination" aria-label="صفحه‌بندی کتابخانه رسانه">
<?php if ($page > 1): ?><a rel="prev" href="<?= cms_escape($pageUrl($page - 1)) ?>">قبلی</a><?php endif; ?>
<span>صفحه <?= number_format($page) ?> از <?= number_format($totalPages) ?></span>
<?php if ($page < $totalPages): ?><a rel="next" href="<?= cms_escape($pageUrl($page + 1)) ?>">بعدی</a><?php endif; ?>
</nav>
<?php endif; ?>

</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
