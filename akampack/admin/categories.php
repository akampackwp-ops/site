<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/redirects.php';
require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';
$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$ajaxStatus = 422;

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('content.manage');
$allowedQuery = ['edit', 'saved', 'deleted'];
if (array_diff(array_keys($_GET), $allowedQuery) !== []) {
    http_response_code(400);
    exit('پارامترهای نشانی دسته‌بندی معتبر نیستند.');
}
foreach ($_GET as $key => $value) {
    if (!is_string($value)) {
        http_response_code(400);
        exit('مقدار پارامتر دسته‌بندی معتبر نیست.');
    }
    if ($key === 'edit' && preg_match('/\\A[1-9][0-9]{0,18}\\z/D', $value) !== 1) {
        http_response_code(400);
        exit('شناسه دسته‌بندی معتبر نیست.');
    }
    if (in_array($key, ['saved', 'deleted'], true) && $value !== '1') {
        http_response_code(400);
        exit('وضعیت عملیات دسته‌بندی معتبر نیست.');
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid($_POST['csrf'] ?? null)) {
    if ($isAjax) cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}
$pdo = cms_auth_db();
cms_content_admin_require_category_schema($pdo, $actor);
$error = '';
$success = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? null;
    $fields = [
        'save' => ['csrf', 'action', 'category_id', 'name', 'slug', 'description'],
        'delete' => ['csrf', 'action', 'category_id'],
        'set_default' => ['csrf', 'action', 'default_category_id'],
    ];
    if (!is_string($action) || !isset($fields[$action])
        || array_diff(array_keys($_POST), $fields[$action]) !== []) {
        if ($isAjax) cms_admin_json_response(false, 'فیلدهای درخواست دسته‌بندی معتبر نیستند.', 422);
        http_response_code(400);
        exit('فیلدهای درخواست دسته‌بندی معتبر نیستند.');
    }
    try {
        $categoryId = null;
        if ($action === 'set_default') {
            $rawDefault = $_POST['default_category_id'] ?? '';
            if (!is_string($rawDefault) || ($rawDefault !== '' && preg_match('/\\A[1-9][0-9]{0,18}\\z/D', $rawDefault) !== 1)) {
                throw new InvalidArgumentException('دسته پیش‌فرض معتبر نیست.');
            }
            $defaultId = $rawDefault === '' ? null : (int) $rawDefault;
            cms_content_default_article_category_set($pdo, (int) $actor['id'], $defaultId);
            cms_security_audit_log('content_default_article_category_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, $defaultId === null ? null : 'category:' . $defaultId);
            if ($isAjax) cms_admin_json_response(true, 'دسته پیش‌فرض ذخیره شد.');
            header('Location: ' . CMS_BASE_PATH . '/admin/categories.php?saved=1', true, 303);
            exit;
        }
        if ($action === 'save') {
            $rawId = $_POST['category_id'] ?? '';
            if (!is_string($rawId) || ($rawId !== '' && preg_match('/\\A[1-9][0-9]{0,18}\\z/D', $rawId) !== 1)) {
                throw new InvalidArgumentException('شناسه دسته‌بندی معتبر نیست.');
            }
            $categoryId = $rawId === '' ? null : (int) $rawId;
            $savedId = cms_content_category_save(
                $pdo,
                (int) $actor['id'],
                $categoryId,
                $_POST['name'] ?? null,
                $_POST['slug'] ?? null,
                $_POST['description'] ?? null
            );
            cms_security_audit_log($categoryId === null ? 'content_category_created' : 'content_category_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'category:' . $savedId);
            if ($isAjax) cms_admin_json_response(true, 'دسته‌بندی ذخیره شد.', 200, ['category_id' => $savedId]);
            header('Location: ' . CMS_BASE_PATH . '/admin/categories.php?saved=1', true, 303);
            exit;
        }
        $rawId = $_POST['category_id'] ?? null;
        if (!is_string($rawId) || preg_match('/\\A[1-9][0-9]{0,18}\\z/D', $rawId) !== 1) {
            throw new InvalidArgumentException('شناسه دسته‌بندی معتبر نیست.');
        }
        cms_content_category_delete($pdo, (int) $actor['id'], (int) $rawId);
        cms_security_audit_log('content_category_deleted', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null, 'category:' . $rawId);
        if ($isAjax) cms_admin_json_response(true, 'دسته‌بندی حذف شد.', 200, ['deleted' => true]);
        header('Location: ' . CMS_BASE_PATH . '/admin/categories.php?deleted=1', true, 303);
        exit;
    } catch (Throwable $exception) {
        $error = $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException
            ? $exception->getMessage()
            : 'عملیات دسته‌بندی انجام نشد؛ نشانی تکراری یا ارتباط فعال با مقاله‌ها را بررسی کنید.';
        $ajaxStatus = $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException ? 422 : 500;
    }
}
if ($isAjax) {
    if ($error !== '') cms_admin_json_response(false, $error, $ajaxStatus);
    cms_admin_json_response(false, 'درخواست دسته‌بندی کامل نشد.', 500);
}
$categories = cms_content_category_list($pdo);
$defaultArticleCategoryId = cms_content_default_article_category_id($pdo);
$editingId = filter_var($_GET['edit'] ?? 0, FILTER_VALIDATE_INT);
$editingId = is_int($editingId) && $editingId > 0 ? $editingId : 0;
$editing = null;
foreach ($categories as $category) {
    if ((int) $category['id'] === $editingId) {
        $editing = $category;
        break;
    }
}
if ($editingId > 0 && $editing === null) {
    http_response_code(404);
    exit('دسته‌بندی پیدا نشد.');
}
$adminUser = $actor;
$activeSection = 'articles';
$adminTitle = 'دسته‌بندی مقالات';
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>دسته‌بندی مقالات</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/content.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=5-20261223')) ?>">
</head>
<body>
<?php require __DIR__ . '/layout-start.php'; ?>
<main class="category-admin">
<header class="category-page-header"><div><p>دسته‌ها را مدیریت کن و آن‌ها را برای مرتب‌سازی مقاله‌ها به‌کار ببر.</p></div><a class="category-back-link" href="<?= cms_escape(CMS_BASE_PATH . '/admin/articles.php') ?>">بازگشت به مقالات</a></header>
<section class="category-panel">
<?php if ($error !== ''): ?><div class="notice" role="alert"><?= cms_escape($error) ?></div><?php endif; ?>


<div class="category-form-column">
<form method="post" class="category-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save">
<input type="hidden" name="category_id" value="<?= $editing ? (int) $editing['id'] : '' ?>">
<h2><?= $editing ? 'ویرایش دسته‌بندی' : 'افزودن دسته‌بندی' ?></h2><p class="category-form-help">نام دسته را وارد کن؛ نشانی صفحه متناسب با زبان دسته است و اگر خالی بماند، خودکار ساخته می‌شود.</p>
<label class="field">نام دسته‌بندی<input name="name" maxlength="190" required value="<?= cms_escape((string) ($editing['name'] ?? '')) ?>"></label>
<label class="field">نشانی دسته‌بندی<input name="slug" maxlength="190" dir="auto" placeholder="در صورت خالی بودن، خودکار ساخته می‌شود" value="<?= cms_escape((string) ($editing['slug'] ?? '')) ?>"></label>
<label class="field">توضیحات<textarea name="description" maxlength="5000"><?= cms_escape((string) ($editing['description'] ?? '')) ?></textarea></label>
<div class="form-actions"><button class="primary" type="submit" data-save-indicator><?= $editing ? 'ذخیره تغییرات' : 'ایجاد دسته‌بندی' ?></button><?php if ($editing): ?><a class="secondary" href="<?= cms_escape(CMS_BASE_PATH . '/admin/categories.php') ?>">انصراف</a><?php endif; ?></div>
</form>
<form method="post" class="category-default-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="set_default">
<label class="field">دسته‌بندی پیش‌فرض مقالات
<select name="default_category_id" required>
<option value="">انتخاب دسته پیش‌فرض</option>
<?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>"<?= $defaultArticleCategoryId === (int) $category['id'] ? ' selected' : '' ?>><?= cms_escape((string) $category['name']) ?></option><?php endforeach; ?>
</select>
</label>
<p class="category-form-help">اگر هنگام انتشار مقاله هیچ دسته‌ای انتخاب نشده باشد، این دسته به‌صورت خودکار برای مقاله ثبت می‌شود.</p>
<button class="primary" type="submit" data-save-indicator <?= $categories === [] ? 'disabled' : '' ?>>ذخیره دسته پیش‌فرض</button>
</form>
</div>
<div class="table-wrap category-table-wrap">
<table><thead><tr><th>نام</th><th>نشانی</th><th>توضیحات</th><th>عملیات</th></tr></thead><tbody>
<?php foreach ($categories as $category): ?>
<tr><th scope="row"><?= cms_escape((string) $category['name']) ?></th><td dir="ltr"><?= cms_escape((string) $category['slug']) ?></td><td><?= cms_escape((string) ($category['description'] ?? '')) ?></td><td><a class="secondary" href="<?= cms_escape(CMS_BASE_PATH . '/admin/categories.php?edit=' . (int) $category['id']) ?>">ویرایش</a><form method="post" class="inline-form" data-ajax-save><input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="category_id" value="<?= (int) $category['id'] ?>"><button class="secondary" type="submit" data-save-indicator>حذف</button></form></td></tr>
<?php endforeach; ?>
<?php if ($categories === []): ?><tr><td colspan="4">هنوز دسته‌بندی‌ای ساخته نشده است.</td></tr><?php endif; ?>
</tbody></table>
</div>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/settings-save.js')) ?>" defer></script>
</body>
</html>
