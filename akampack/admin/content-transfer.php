<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/content_transfer_export.php';
require_once dirname(__DIR__) . '/app/content_transfer_admin.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    header('Allow: POST'); http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    exit('درخواست POST لازم است.');
}
if ($_GET !== [] || $_FILES !== []) {
    http_response_code(400); header('Content-Type: text/plain; charset=utf-8');
    exit('پارامتر نشانی یا ارسال فایل مجاز نیست.');
}
$operation = $_SERVER['HTTP_X_KAVEH_OPERATION'] ?? ($_POST['operation'] ?? 'copy');
$type = $_SERVER['HTTP_X_KAVEH_TYPE'] ?? ($_POST['content_type'] ?? '');
$csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? null);
$actor = cms_require_permission(in_array($type, ['menu','footer'], true) ? 'menus.manage' : 'content.manage');
if (!is_string($operation) || !in_array($operation, ['copy','preview'], true)
    || !is_string($type) || !in_array($type, ['page','article','menu','footer'], true)
    || !cms_csrf_valid($csrf)) {
    http_response_code(403); header('Content-Type: text/plain; charset=utf-8');
    exit('نوع عملیات، بخش مقصد یا نشست امنیتی معتبر نیست.');
}
if (in_array($type, ['page','article'], true) && in_array($operation, ['preview'], true)) {
    $requestType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
    if ($requestType !== 'application/json') {
        http_response_code(415); header('Content-Type: text/plain; charset=utf-8');
        exit('بدنه JSON درخواست معتبر نیست.');
    }
    $json = file_get_contents('php://input');
    if (!is_string($json) || $json === '' || strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        http_response_code(413); header('Content-Type: text/plain; charset=utf-8');
        exit('کد انتقال خالی یا بزرگ‌تر از پنج مگابایت است.');
    }
} elseif (in_array($operation, ['apply', 'preview'], true)) {
    $requestType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
    if ($requestType !== 'application/json') {
        http_response_code(415); header('Content-Type: text/plain; charset=utf-8');
        exit('بدنه JSON درخواست معتبر نیست.');
    }
    $json = file_get_contents('php://input');
    if (!is_string($json) || $json === '' || strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        http_response_code(413); header('Content-Type: text/plain; charset=utf-8');
        exit('کد انتقال خالی یا بزرگ‌تر از پنج مگابایت است.');
    }
} else {
    $requestType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
    if ($requestType !== 'application/x-www-form-urlencoded') {
        http_response_code(415); header('Content-Type: text/plain; charset=utf-8');
        exit('نوع درخواست کپی معتبر نیست.');
    }
    $json = '';
}
$publicId = $_SERVER['HTTP_X_KAVEH_PUBLIC_ID'] ?? ($_POST['public_id'] ?? '');
$menuId = filter_var($_SERVER['HTTP_X_KAVEH_MENU_ID'] ?? ($_POST['menu_id'] ?? 0), FILTER_VALIDATE_INT);
if ($operation === 'copy') {
    try {
        $pdo = cms_auth_db();
        if ($type === 'page' || $type === 'article') {
            if (!is_string($publicId) || !cms_content_json_id_is_valid($publicId)) throw new InvalidArgumentException('شناسه محتوا معتبر نیست.');
            $item = cms_content_repository_find($pdo, $publicId);
            if (!is_array($item) || ($item['content_type'] ?? null) !== $type) throw new InvalidArgumentException('محتوا در این بخش پیدا نشد.');
            $output = cms_content_transfer_build_envelope($pdo, $item);
        } elseif ($type === 'menu') {
            if (!is_int($menuId) || $menuId < 1) throw new InvalidArgumentException('شناسه منو معتبر نیست.');
            $output = cms_admin_transfer_export_menu($pdo, $menuId);
        } else {
            $output = cms_admin_transfer_export_footer($pdo);
        }
        if (strlen($output) > CMS_CONTENT_TRANSFER_MAX_BYTES) throw new RuntimeException('Transfer output exceeds size limit.');
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . strlen($output));
        header('Cache-Control: no-store, private, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache'); header('X-Content-Type-Options: nosniff');
        echo $output; exit;
    } catch (CmsMediaTransferResolutionException $e) {
        http_response_code(422); header('Content-Type: text/plain; charset=utf-8');
        echo cms_content_transfer_error_report([cms_content_transfer_issue($e->errorCode, $e->jsonPath, $e->getMessage(), 'وابستگی رسانه‌ای را از HTML سفارشی جدا کنید و دوباره تلاش کنید.')]); exit;
    } catch (CmsContentTransferExportException $e) {
        http_response_code(422); header('Content-Type: text/plain; charset=utf-8');
        echo cms_content_transfer_error_report($e->errors); exit;
    } catch (Throwable $e) {
        error_log('CMS content transfer copy failed: ' . get_class($e) . ': ' . $e->getMessage());
        http_response_code(422); header('Content-Type: text/plain; charset=utf-8');
        echo cms_content_transfer_error_report([cms_content_transfer_issue('export.failed', '$', 'ساخت کد انتقال انجام نشد.', 'محتوا و رسانه‌های وابسته را بررسی کنید و دوباره تلاش کنید.')]); exit;
    }
}

if ($operation === 'preview') {
    try {
        $pdo = cms_auth_db();
        if ($type === 'page' || $type === 'article') {
            if (!is_string($publicId) || !cms_content_json_id_is_valid($publicId)) throw new InvalidArgumentException('شناسه محتوای مقصد معتبر نیست.');
            $preview = cms_admin_transfer_preview_content($pdo, $type, $publicId, $json);
            $publishedAt = $preview['metadata']['published_at'] ?? null;
            $preview['published_at_local'] = $type === 'article' && is_string($publishedAt) && $publishedAt !== ''
                ? cms_content_admin_tehran_datetime_input($publishedAt)
                : '';
        } else {
            $validated = cms_admin_transfer_validate_admin_json($json, $type);
            if (!$validated['ok']) {
                http_response_code(422); header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'report' => $validated['report']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); exit;
            }
            $preview = ['content' => cms_admin_transfer_to_array($validated['root']->content)];
        }
        http_response_code(200); header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private'); header('X-Content-Type-Options: nosniff');
        echo json_encode(['ok' => true, 'preview' => $preview], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); exit;
    } catch (CmsContentTransferImportValidationException $e) {
        http_response_code(422); header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'report' => cms_content_transfer_error_report($e->errors)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); exit;
    } catch (Throwable $e) {
        error_log('CMS content transfer preview failed: ' . get_class($e) . ': ' . $e->getMessage());
        http_response_code(422); header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'report' => 'پیش‌نمایش انجام نشد؛ هیچ تغییری ذخیره نشده است.'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); exit;
    }
}

try {
    $pdo = cms_auth_db();
    if ($type === 'page' || $type === 'article') {
        if (!is_string($publicId) || !cms_content_json_id_is_valid($publicId)) throw new InvalidArgumentException('شناسه محتوای مقصد معتبر نیست.');
        cms_admin_transfer_apply_content($pdo, (int) $actor['id'], $type, $publicId, $json);
    } else {
        $validated = cms_admin_transfer_validate_admin_json($json, $type);
        if (!$validated['ok']) {
            http_response_code(422); header('Content-Type: text/plain; charset=utf-8');
            echo $validated['report']; exit;
        }
        if ($type === 'menu' && (!is_int($menuId) || $menuId < 1)) throw new InvalidArgumentException('شناسه منوی مقصد معتبر نیست.');
        cms_admin_transfer_apply_admin($pdo, (int) $actor['id'], $type, (int) $menuId, $validated['root']);
    }
    http_response_code(200); header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, private'); header('X-Content-Type-Options: nosniff');
    echo 'کد با موفقیت بررسی و اعمال شد.'; exit;
} catch (CmsContentTransferImportValidationException $e) {
    http_response_code(422); header('Content-Type: text/plain; charset=utf-8');
    echo cms_content_transfer_error_report($e->errors); exit;
} catch (CmsMediaTransferResolutionException $e) {
    http_response_code(422); header('Content-Type: text/plain; charset=utf-8');
    echo cms_content_transfer_error_report([cms_content_transfer_issue($e->errorCode, $e->jsonPath, $e->getMessage(), 'شناسه رسانه یا وابستگی موردنظر را در مقصد بررسی کنید.')]); exit;
} catch (InvalidArgumentException $e) {
    http_response_code(422); header('Content-Type: text/plain; charset=utf-8');
    echo cms_content_transfer_error_report([cms_content_transfer_issue('transfer.invalid', '$', $e->getMessage(), 'کد را اصلاح کنید و دوباره تلاش کنید.')]); exit;
} catch (Throwable $e) {
    error_log('CMS content transfer apply failed: ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(500); header('Content-Type: text/plain; charset=utf-8');
    echo cms_content_transfer_error_report([cms_content_transfer_issue('transfer.failed', '$', 'اعمال کد انتقال انجام نشد؛ محتوای قبلی حفظ شد.', 'گزارش خطای سرور را بررسی و سپس دوباره تلاش کنید.')]); exit;
}
