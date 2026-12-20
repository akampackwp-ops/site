<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('content.manage');
$pdo = cms_auth_db();
$selectedCategoryIds = [];
$allowedQueryKeys = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? [] : ['type'];
if (array_diff(array_keys($_GET), $allowedQueryKeys) !== []) {
    http_response_code(400);
    exit('پارامترهای نشانی ایجاد محتوا معتبر نیستند.');
}
foreach ($_GET as $queryValue) {
    if (!is_string($queryValue)) {
        http_response_code(400);
        exit('مقدار پارامتر نشانی ایجاد محتوا معتبر نیست.');
    }
}
$typeSource = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    ? ($_POST['content_type'] ?? 'page')
    : ($_GET['type'] ?? 'page');
$typeIsValid = is_string($typeSource) && in_array($typeSource, ['page', 'article'], true);
if (!$typeIsValid && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(400);
    exit('نوع محتوای درخواستی معتبر نیست.');
}
$type = $typeIsValid ? $typeSource : 'page';
$categories = [];
if ($type === 'article') {
    cms_content_admin_require_category_schema($pdo, $actor);
    $categories = cms_content_category_list($pdo);
}
$error = '';
$values = ['title' => '', 'slug' => '', 'seo_keyword' => '', 'seo_title' => '', 'seo_description' => ''];
$sourceText = json_encode(['title' => 'عنوان محتوا', 'sections' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('content_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $allowedPostFields = [
        'csrf', 'content_type', 'title', 'slug',
        'seo_keyword', 'seo_title', 'seo_description', 'source_json', 'category_ids',
    ];
    if (!$typeIsValid || array_diff(array_keys($_POST), $allowedPostFields) !== []
        || !isset($_POST['content_type']) || !is_string($_POST['content_type'])) {
        http_response_code(400);
        exit('نوع محتوا یا فیلدهای درخواست معتبر نیستند.');
    }
    $postedCategories = $_POST['category_ids'] ?? [];
    if (!is_array($postedCategories) || count($postedCategories) > 50) {
        $error = 'دسته‌بندی‌های انتخاب‌شده معتبر نیستند.';
    } else {
        foreach ($postedCategories as $categoryId) {
            if (!is_string($categoryId) || preg_match('/\\A[1-9][0-9]{0,18}\\z/D', $categoryId) !== 1) {
                $error = 'شناسه یکی از دسته‌بندی‌ها معتبر نیست.';
                break;
            }
            $selectedCategoryIds[] = (int) $categoryId;
        }
    }
    foreach (array_keys($values) as $key) {
        $value = $_POST[$key] ?? '';
        if (!is_string($value)) {
            $error = 'یکی از فیلدهای فرم معتبر نیست.';
            break;
        }
        $values[$key] = $value;
    }
    $sourceText = $_POST['source_json'] ?? $sourceText;
    if (!is_string($sourceText) || strlen($sourceText) > 5242880) {
        $error = 'حجم یا قالب محتوای JSON معتبر نیست.';
    }
    if ($error === '') {
        try {
            $document = cms_content_admin_decode_source($sourceText);
            cms_content_admin_validate_featured_image($pdo, $document);
            cms_content_admin_validate_section_media($pdo, $document);
            $metadata = [
                'content_type' => $type,
                'title' => $values['title'],
                'slug' => $values['slug'],
                'excerpt' => '',
                'seo_keyword' => $values['seo_keyword'],
                'seo_title' => $values['seo_title'],
                'seo_description' => $values['seo_description'],
                'category_ids' => $selectedCategoryIds,
            ];
            $created = cms_content_repository_create_draft(cms_auth_db(), (int) $actor['id'], $metadata, $document);
            cms_security_audit_log('content_draft_created', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            cms_content_admin_flash_set($_SESSION, 'created');
            header('Location: ' . CMS_BASE_PATH . '/admin/' . ($type === 'page' ? 'pages.php' : 'articles.php'), true, 303);
            exit;
        } catch (JsonException|InvalidArgumentException $exception) {
            $error = 'اطلاعات محتوا معتبر نیست؛ عنوان، نشانی و ساختار JSON را بررسی کنید.';
        } catch (Throwable $exception) {
            error_log('CMS content draft creation failed: ' . $exception->getCode());
            $error = 'ذخیره پیش‌نویس انجام نشد؛ ممکن است نشانی تکراری باشد.';
        }
    }
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ایجاد پیش‌نویس</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/content.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/builder.css?v=builder-media-final-20261220')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/content-renderer.css')) ?>">
</head>
<body>
<main>
<header><h1>ایجاد <?= $type === 'page' ? 'برگه' : 'مقاله' ?> جدید</h1><a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . ($type === 'page' ? 'pages.php' : 'articles.php')) ?>">بازگشت به محتوا</a></header>
<?php if ($error !== ''): ?><div class="notice" id="form-error" role="alert" aria-live="assertive"><?= cms_escape($error) ?></div><?php endif; ?>
<section class="panel">
<p class="hint">محتوا در این مرحله فقط به‌صورت پیش‌نویس خصوصی ذخیره می‌شود و هنوز در سایت عمومی نمایش داده نمی‌شود.</p>
<form method="post" autocomplete="off"<?= $error !== '' ? ' aria-describedby="form-error"' : '' ?>>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="content_type" value="<?= cms_escape($type) ?>">
<div class="form-grid page-fields">
<label class="field">عنوان صفحه<input name="title" maxlength="360" required value="<?= cms_escape($values['title']) ?>"></label>
<label class="field">آدرس صفحه<input name="slug" maxlength="190" autocapitalize="off" spellcheck="false" pattern="[A-Za-z0-9]+(-[A-Za-z0-9]+)*" required dir="ltr" value="<?= cms_escape($values['slug']) ?>"></label>
</div>
<section class="featured-image-field" data-featured-image aria-label="تصویر شاخص">
<div class="featured-image-copy"><strong>تصویر شاخص</strong><span>تصویری برای معرفی محتوا و نمایش در نتایج جست‌وجو و اشتراک‌گذاری.</span></div>
<div class="featured-image-preview" data-featured-image-preview><span>هنوز تصویری انتخاب نشده است.</span></div>
<div class="featured-image-actions"><button type="button" class="secondary" data-featured-image-choose>انتخاب تصویر</button><button type="button" class="secondary" data-featured-image-remove hidden>حذف تصویر</button></div>
</section>
<?php if ($type === 'article'): ?>
<section class="category-fields" aria-label="دسته‌بندی مقاله">
<h2>دسته‌بندی‌ها</h2>
<?php if ($categories === []): ?><p class="hint">هنوز دسته‌ای ساخته نشده است. <a href="<?= cms_escape(CMS_BASE_PATH . '/admin/categories.php') ?>">مدیریت دسته‌بندی‌ها</a></p><?php else: ?>
<div class="category-options"><?php foreach ($categories as $category): ?><label><input type="checkbox" name="category_ids[]" value="<?= (int) $category['id'] ?>"<?= in_array((int) $category['id'], $selectedCategoryIds, true) ? ' checked' : '' ?>><?= cms_escape((string) $category['name']) ?></label><?php endforeach; ?></div>
<?php endif; ?>
</section>
<?php endif; ?>
<section class="seo-fields" aria-label="تنظیمات سئو">
<h2>سئو</h2>
<label class="field">کلمه کلیدی<input name="seo_keyword" maxlength="255" value="<?= cms_escape($values['seo_keyword']) ?>"></label>
<label class="field">عنوان سئو<input name="seo_title" maxlength="360" value="<?= cms_escape($values['seo_title']) ?>"></label>
<label class="field">توضیح سئو<textarea name="seo_description" maxlength="500"><?= cms_escape($values['seo_description']) ?></textarea></label>
</section>
<section class="builder" data-content-builder data-preview-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-preview.php') ?>" data-media-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/media-picker.php') ?>" data-section-library-url="<?= cms_escape(CMS_BASE_PATH . '/admin/section-library.php') ?>" data-icon-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/icon-picker.php') ?>" data-theme-base="<?= cms_escape(cms_theme_base_url()) ?>" data-cms-base="<?= cms_escape(CMS_BASE_PATH) ?>" data-cms-version="<?= cms_escape(CMS_VERSION) ?>" aria-label="صفحه‌ساز">
<div class="builder-mode-switch" role="group" aria-label="حالت ویرایش"><button type="button" data-mode-visual aria-pressed="true">دیداری</button><button type="button" data-mode-code aria-pressed="false">کد HTML</button></div>
<?php if ($type === 'page'): ?><div class="builder-import-actions"><button type="button" class="secondary" data-import-home>واردکردن ۱۰ سکشن صفحه اصلی از قالب</button></div><?php endif; ?><label class="field builder-html-label" hidden>کد کامل HTML صفحه<textarea data-html-source class="builder-html-source" dir="ltr" spellcheck="false" autocapitalize="off" placeholder="کل HTML صفحه را اینجا قرار دهید…"></textarea></label>
<p class="builder-status" data-builder-status role="status" aria-live="polite">روی متن پیش‌نمایش کلیک کنید تا همان‌جا ویرایش شود. برای تصویر روی جایگاه آن کلیک کنید.</p>
<details class="builder-structure"><summary>ساختار صفحه</summary><ol class="builder-outline" data-builder-outline aria-label="فهرست سکشن‌های صفحه"></ol></details>
<div class="builder-canvas" data-builder-canvas></div>
<details class="builder-server-preview">
<summary>پیش‌نمایش با قالب واقعی سایت</summary>
<p class="builder-preview-status" data-builder-preview-status role="status" aria-live="polite">در حال آماده‌سازی پیش‌نمایش…</p>
<div class="builder-preview-content" data-builder-preview-content></div>
</details>
<details class="builder-advanced"><summary>ویرایش پیشرفته ساختار محتوا (JSON)</summary>
<label class="field">ساختار محتوا<textarea class="json-source" name="source_json" spellcheck="false" autocapitalize="off"><?= cms_escape($sourceText) ?></textarea></label>
</details>
</section>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/builder.js?v=builder-media-final-20261220')) ?>" defer></script>
<div class="form-actions"><button class="secondary" type="submit" formaction="<?= cms_escape(CMS_BASE_PATH . '/admin/content-preview.php') ?>" formtarget="_blank" formnovalidate>پیش‌نمایش تغییرات</button><button class="primary" type="submit">ذخیره پیش‌نویس</button><a class="secondary" href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . ($type === 'page' ? 'pages.php' : 'articles.php')) ?>">انصراف</a></div>
</form>
</section>
</main>
</body>
</html>
