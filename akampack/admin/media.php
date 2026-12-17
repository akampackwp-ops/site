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
            if (!isset($_FILES['media_file']) || !is_array($_FILES['media_file'])) {
                throw new InvalidArgumentException('فایلی برای بارگذاری انتخاب نشده است.');
            }
            $item = cms_media_repository_create(
                $pdo,
                (int) $actor['id'],
                $_FILES['media_file'],
                $_POST['alt_text'] ?? ''
            );
            cms_security_audit_log('media_upload_success', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            header('Location: ' . CMS_BASE_PATH . '/admin/media.php?uploaded=1', true, 303);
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

foreach (['uploaded' => 'فایل با موفقیت به کتابخانه اضافه شد.', 'updated' => 'متن جایگزین ذخیره شد.', 'deleted' => 'رسانه حذف شد.', 'visibility_updated' => 'وضعیت دسترسی تصویر تغییر کرد.'] as $key => $message) {
    if (isset($_GET[$key]) && $_GET[$key] === '1') {
        $notice = $message;
        break;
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
<section class="panel">
<h2>افزودن تصویر</h2>
<p class="hint">فرمت‌های مجاز: JPEG، PNG و WebP. حداکثر حجم ۱۰ مگابایت و حداکثر ابعاد هر ضلع ۱۰٬۰۰۰ پیکسل است. تصاویر پس از بارگذاری خصوصی می‌مانند و فقط با انتخاب «انتشار عمومی تصویر» در دسترس بازدیدکنندگان قرار می‌گیرند.</p>
<form method="post" enctype="multipart/form-data" class="media-upload">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="upload">
<label>انتخاب تصویر<input type="file" name="media_file" accept="image/jpeg,image/png,image/webp" required></label>
<label>متن جایگزین تصویر<input type="text" name="alt_text" maxlength="500" placeholder="توضیح کوتاه و دقیق تصویر"></label>
<button type="submit">بارگذاری تصویر</button>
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
<img src="<?= cms_escape(CMS_BASE_PATH . '/admin/media-file.php?id=' . rawurlencode((string) $item['public_id'])) ?>" alt="<?= cms_escape((string) $item['alt_text']) ?>" loading="lazy">
<?php
$mediaPublicUrl = CMS_BASE_PATH . '/media.php?id=' . rawurlencode((string) $item['public_id']);
$mediaCreatedAt = (string) $item['created_at'];
try {
    $mediaCreatedAt = (new DateTimeImmutable($mediaCreatedAt))->format('Y-m-d H:i');
} catch (Throwable) {
    $mediaCreatedAt = '—';
}
?>
<div class="media-meta">
<strong><?= cms_escape((string) $item['original_name']) ?></strong>
<small><?= number_format((int) $item['width']) ?> × <?= number_format((int) $item['height']) ?> پیکسل · <?= number_format((int) $item['file_size'] / 1024, 1) ?> KB</small>
</div>
<details class="media-details">
<summary>جزئیات فایل</summary>
<dl>
<div><dt>نوع فایل</dt><dd><?= cms_escape((string) $item['mime_type']) ?></dd></div>
<div><dt>شناسه رسانه</dt><dd><code><?= cms_escape((string) $item['public_id']) ?></code></dd></div>
<div><dt>تاریخ ثبت</dt><dd dir="ltr"><?= cms_escape($mediaCreatedAt) ?></dd></div>
</dl>
<?php if (($item['visibility'] ?? 'private') === 'public'): ?>
<label class="media-url-label">نشانی عمومی تصویر<input type="url" readonly value="<?= cms_escape($mediaPublicUrl) ?>" class="media-public-url" dir="ltr"></label>
<button type="button" class="media-copy" aria-live="polite">کپی نشانی تصویر</button>
<a class="media-open" href="<?= cms_escape($mediaPublicUrl) ?>" target="_blank" rel="noopener">نمایش تصویر عمومی</a>
<?php else: ?>
<p class="media-private-note">این تصویر خصوصی است و نشانی عمومی آن تا زمان انتشار فعال نیست.</p>
<a class="media-open" href="<?= cms_escape(CMS_BASE_PATH . '/admin/media-file.php?id=' . rawurlencode((string) $item['public_id'])) ?>" target="_blank" rel="noopener">پیش‌نمایش خصوصی تصویر</a>
<?php endif; ?>
</details>
<p class="media-visibility <?= ($item['visibility'] ?? 'private') === 'public' ? 'is-public' : 'is-private' ?>"><?= ($item['visibility'] ?? 'private') === 'public' ? 'قابل نمایش عمومی' : 'خصوصی؛ فقط مدیران' ?></p>
<form method="post" class="media-visibility-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="update_visibility">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $item['public_id']) ?>">
<input type="hidden" name="visibility" value="<?= ($item['visibility'] ?? 'private') === 'public' ? 'private' : 'public' ?>">
<button type="submit" class="<?= ($item['visibility'] ?? 'private') === 'public' ? 'danger' : '' ?>"><?= ($item['visibility'] ?? 'private') === 'public' ? 'خصوصی‌کردن تصویر' : 'انتشار عمومی تصویر' ?></button>
</form>
<form method="post" class="media-edit">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="update_alt">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $item['public_id']) ?>">
<label>متن جایگزین<input type="text" name="alt_text" maxlength="500" value="<?= cms_escape((string) $item['alt_text']) ?>"></label>
<button type="submit">ذخیره متن</button>
</form>
<form method="post" class="media-delete">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="delete">
<input type="hidden" name="public_id" value="<?= cms_escape((string) $item['public_id']) ?>">
<button type="submit" class="danger">حذف تصویر</button>
</form>
</article>
<?php endforeach; ?>
</div>
<?php endif; ?>
<nav class="pagination" aria-label="صفحه‌های کتابخانه">
<?php if ($page > 1): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php?' . $filterQuery . ($filterQuery !== '' ? '&' : '') . 'page=' . ($page - 1)) ?>">صفحه قبلی</a><?php endif; ?>
<span>صفحه <?= $page ?> از <?= $totalPages ?></span>
<?php if ($page < $totalPages): ?><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/media.php?' . $filterQuery . ($filterQuery !== '' ? '&' : '') . 'page=' . ($page + 1)) ?>">صفحه بعدی</a><?php endif; ?>
</nav>
</section>
</main>
</body>
</html>
