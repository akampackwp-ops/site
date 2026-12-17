<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/media_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/ui.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('media.manage');
$pdo = cms_auth_db();
$error = '';
$notice = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('media_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $action = $_POST['action'] ?? null;
    try {
        if ($action === 'upload') {
            $files = $_FILES['media_files'] ?? null;
            if (!is_array($files) || !is_array($files['name'] ?? null)
                || !is_array($files['tmp_name'] ?? null) || !is_array($files['error'] ?? null)
                || !is_array($files['size'] ?? null) || count($files['name']) < 1
                || count($files['name']) > 20
                || count($files['tmp_name']) !== count($files['name'])
                || count($files['error']) !== count($files['name'])
                || count($files['size']) !== count($files['name'])) {
                throw new InvalidArgumentException('یک تا ۲۰ تصویر برای بارگذاری انتخاب کنید.');
            }

            $uploadedCount = 0;
            $failedCount = 0;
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
                try {
                    $item = cms_media_repository_create($pdo, (int) $actor['id'], $upload, '');
                    cms_media_repository_update_visibility($pdo, (string) $item['public_id'], 'public');
                    $uploadedCount++;
                } catch (Throwable $uploadException) {
                    $failedCount++;
                    error_log('CMS media batch upload item failed: ' . $uploadException->getMessage());
                }
            }

            if ($uploadedCount === 0) {
                throw new InvalidArgumentException('هیچ تصویری بارگذاری نشد؛ فرمت، حجم و تنظیمات آپلود سرور را بررسی کنید.');
            }
            cms_security_audit_log('media_upload_success', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/media.php?uploaded=' . $uploadedCount . '&failed=' . $failedCount, true, 303);
            exit;
        }
        if ($action === 'update_visibility') {
            $id = $_POST['public_id'] ?? null;
            $visibility = $_POST['visibility'] ?? null;
            if (!is_string($id) || !cms_media_public_id_is_valid($id)
                || !cms_media_repository_update_visibility($pdo, $id, $visibility)) {
                throw new InvalidArgumentException('رسانه پیدا نشد یا وضعیت انتشار تغییر نکرد.');
            }
            cms_security_audit_log('media_visibility_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/media.php?visibility_updated=1', true, 303);
            exit;
        }
        if ($action === 'update_alt') {
            $id = $_POST['public_id'] ?? null;
            if (!is_string($id) || !cms_media_public_id_is_valid($id)
                || !cms_media_repository_update_alt($pdo, $id, $_POST['alt_text'] ?? null)) {
                throw new InvalidArgumentException('رسانه پیدا نشد یا متن جایگزین تغییر نکرد.');
            }
            cms_security_audit_log('media_alt_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/media.php?updated=1', true, 303);
            exit;
        }
        if ($action === 'delete') {
            $id = $_POST['public_id'] ?? null;
            if (!is_string($id) || !cms_media_public_id_is_valid($id)
                || !cms_media_repository_delete($pdo, $id)) {
                throw new InvalidArgumentException('رسانه پیدا نشد یا حذف نشد.');
            }
            cms_security_audit_log('media_deleted', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/media.php?deleted=1', true, 303);
            exit;
        }
        throw new InvalidArgumentException('عملیات رسانه معتبر نیست.');
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('CMS media operation failed: ' . $exception->getCode());
        $error = 'عملیات رسانه انجام نشد. تنظیمات فضای خصوصی و محدودیت‌های آپلود سرور را بررسی کنید.';
    }
}

foreach (['updated' => 'متن تصویر ذخیره شد.', 'deleted' => 'رسانه حذف شد.'] as $key => $message) {
    if (isset($_GET[$key]) && $_GET[$key] === '1') {
        $notice = $message;
        break;
    }
}
$uploadedCount = filter_var($_GET['uploaded'] ?? 0, FILTER_VALIDATE_INT);
$failedCount = filter_var($_GET['failed'] ?? 0, FILTER_VALIDATE_INT);
if (is_int($uploadedCount) && $uploadedCount > 0) {
    $notice = number_format($uploadedCount) . ' تصویر به کتابخانه اضافه شد.';
    if (is_int($failedCount) && $failedCount > 0) {
        $notice .= ' بارگذاری ' . number_format($failedCount) . ' تصویر ناموفق بود.';
    }
}
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
$page = is_int($page) && $page > 0 ? min($page, 100000) : 1;
$search = $_GET['q'] ?? '';
$mimeType = $_GET['type'] ?? '';
$visibility = $_GET['visibility'] ?? '';
try {
    $filters = cms_media_repository_filters($search, $mimeType, $visibility);
} catch (InvalidArgumentException) {
    $filters = ['search' => '', 'mime_type' => '', 'visibility' => ''];
    $error = 'فیلتر جست‌وجو معتبر نیست.';
}
$totalItems = cms_media_repository_count($pdo, $filters);
$totalPages = max(1, (int) ceil($totalItems / 48));
$page = min($page, $totalPages);
$items = cms_media_repository_list($pdo, $page, 48, $filters);
$filterQuery = http_build_query(array_filter([
    'q' => $filters['search'],
    'type' => $filters['mime_type'],
    'visibility' => $filters['visibility'],
], static fn (string $value): bool => $value !== ''));
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>کتابخانه رسانه</title>
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/admin-common.css') ?>">
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/media.css') ?>">
<script src="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/media.js') ?>" defer></script>
</head>
<body>
<main class="media-page">
<header><div><p class="eyebrow">مدیریت فایل‌ها</p><h1>کتابخانه رسانه</h1></div><a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">بازگشت به داشبورد</a></header>
<?php if ($error !== ''): ?><p class="notice error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="notice success" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
<section class="panel media-upload-panel">
<form method="post" enctype="multipart/form-data" class="media-upload" data-media-upload>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="upload">
<label class="media-dropzone" tabindex="0" aria-label="انتخاب یا رهاکردن چند تصویر برای بارگذاری">
<span aria-hidden="true">+</span>
<input type="file" name="media_files[]" accept="image/jpeg,image/png,image/webp" multiple required>
</label>
<p class="media-upload-status" data-upload-status role="status" aria-live="polite">تصاویر را اینجا رها کن یا روی + بزن؛ امکان انتخاب هم‌زمان تا ۲۰ تصویر وجود دارد.</p>
<button type="submit" class="media-upload-submit">بارگذاری تصاویر</button>
</form>
</section>
<section class="media-library">
<h2>فایل‌های بارگذاری‌شده <small>(<?= number_format($totalItems) ?>)</small></h2>
<form method="get" class="media-filters">
<label>جست‌وجوی نام یا متن جایگزین<input type="search" name="q" maxlength="200" value="<?= cms_escape($filters['search']) ?>" placeholder="جست‌وجو در کتابخانه"></label>
<label>نوع فایل<select name="type"><option value="">همه تصویرها</option><option value="image/jpeg"<?= $filters['mime_type'] === 'image/jpeg' ? ' selected' : '' ?>>JPEG</option><option value="image/png"<?= $filters['mime_type'] === 'image/png' ? ' selected' : '' ?>>PNG</option><option value="image/webp"<?= $filters['mime_type'] === 'image/webp' ? ' selected' : '' ?>>WebP</option></select></label>
<label>دسترسی عمومی<select name="visibility"><option value="">همه</option><option value="private"<?= $filters['visibility'] === 'private' ? ' selected' : '' ?>>خصوصی</option><option value="public"<?= $filters['visibility'] === 'public' ? ' selected' : '' ?>>عمومی</option></select></label>
<button type="submit">اعمال فیلتر</button>
<?php if ($filterQuery !== ''): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php') ?>">پاک‌کردن فیلتر</a><?php endif; ?>
</form>
<?php if ($items === []): ?><p class="empty">هنوز تصویری در کتابخانه ثبت نشده است.</p><?php else: ?>
<div class="media-grid">
<?php foreach ($items as $item): ?>
<article class="media-card">
<img src="<?= cms_escape(CMS_BASE_PATH . (($item['visibility'] ?? 'private') === 'public' ? '/media.php?id=' : '/admin/media-file.php?id=') . rawurlencode((string) $item['public_id'])) ?>" alt="<?= cms_escape((string) $item['alt_text']) ?>" loading="lazy" width="<?= max(1, (int) $item['width']) ?>" height="<?= max(1, (int) $item['height']) ?>">
<form method="post" class="media-edit">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="update_alt">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $item['public_id']) ?>">
<input type="text" name="alt_text" maxlength="500" value="<?= cms_escape((string) $item['alt_text']) ?>" placeholder="متن تصویر را وارد کنید" aria-label="متن تصویر را وارد کنید">
<button type="submit">ذخیره متن</button>
</form>
<form method="post" class="media-delete" data-media-delete>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="delete">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $item['public_id']) ?>">
<button type="submit" class="danger" aria-label="حذف تصویر">حذف</button>
</form>
</article>
<?php endforeach; ?>
</div><?php endif; ?>
<nav class="pagination" aria-label="صفحه‌های کتابخانه">
<?php if ($page > 1): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php?' . $filterQuery . ($filterQuery !== '' ? '&' : '') . 'page=' . ($page - 1)) ?>">صفحه قبلی</a><?php endif; ?>
<span>صفحه <?= $page ?> از <?= $totalPages ?></span>
<?php if ($page < $totalPages): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php?' . $filterQuery . ($filterQuery !== '' ? '&' : '') . 'page=' . ($page + 1)) ?>">صفحه بعدی</a><?php endif; ?>
</nav>
</section>
</main>
</body>
</html>
