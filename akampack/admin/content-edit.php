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
$allowedQueryKeys = ['id', 'content_type'];
if (array_diff(array_keys($_GET), $allowedQueryKeys) !== []) {
    http_response_code(400);
    exit('پارامترهای نشانی ویرایش محتوا معتبر نیستند.');
}
foreach ($_GET as $queryValue) {
    if (!is_string($queryValue)) {
        http_response_code(400);
        exit('مقدار پارامتر نشانی ویرایش محتوا معتبر نیست.');
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log('content_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}
$expectedType = $_GET['content_type'] ?? null;
if (!is_string($expectedType) || !in_array($expectedType, ['page', 'article'], true)) {
    http_response_code(400);
    exit('نوع محتوای درخواستی معتبر نیست.');
}
$idSource = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    ? ($_POST['public_id'] ?? '')
    : ($_GET['id'] ?? '');
if (!is_string($idSource)) {
    http_response_code(400);
    exit('شناسه محتوا معتبر نیست.');
}
$isNew = $idSource === '';
$id = $idSource;
if (!$isNew && !cms_content_json_id_is_valid($id)) {
    http_response_code(400);
    exit('شناسه محتوا معتبر نیست.');
}
$pdo = cms_auth_db();
$item = $isNew ? null : cms_content_repository_find($pdo, $id);
if (!$isNew && $item === null) {
    http_response_code(404);
    exit('محتوا پیدا نشد.');
}
if ($item !== null && $item['content_type'] !== $expectedType) {
    http_response_code(404);
    exit('محتوا در این بخش پیدا نشد.');
}
if ($item !== null && !in_array($item['status'], ['draft', 'published', 'archived'], true)) {
    http_response_code(409);
    exit('وضعیت این محتوا قابل ویرایش نیست.');
}
if ($isNew) {
    $emptyDocument = ['title' => 'عنوان محتوا', 'sections' => []];
    $item = [
        'id' => 0, 'public_id' => '', 'content_type' => $expectedType, 'status' => 'draft',
        'title' => '', 'slug' => '', 'excerpt' => '', 'seo_keyword' => '',
        'seo_title' => '', 'seo_description' => '', 'source_hash' => '',
        'published_at' => null, 'source_document' => ['content' => $emptyDocument],
    ];
}
if ($item['content_type'] === 'article') cms_content_admin_require_category_schema($pdo, $actor);
$categories = $item['content_type'] === 'article' ? cms_content_category_list($pdo) : [];
$selectedCategoryIds = $item['content_type'] === 'article' ? cms_content_category_ids_for_item($pdo, (int) $item['id']) : [];
$error = '';
$notice = cms_content_admin_flash_take($_SESSION);
$formStatus = in_array($item['status'], ['draft', 'published'], true) ? $item['status'] : 'draft';
$values = [
    'title' => (string) $item['title'],
    'slug' => (string) $item['slug'],
    'seo_keyword' => (string) ($item['seo_keyword'] ?? ''),
    'seo_title' => (string) ($item['seo_title'] ?? ''),
    'seo_description' => (string) ($item['seo_description'] ?? ''),
];
$publishedAtLocal = $item['content_type'] === 'article' ? cms_content_admin_tehran_datetime_input($item['published_at'] ?? null) : '';
$publishedAtUtc = '';
$expectedHash = (string) $item['source_hash'];
$sourceText = json_encode($item['source_document']['content'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$viewUrl = $isNew ? null : ($item['status'] === 'published'
    ? CMS_BASE_PATH . '/' . ($item['content_type'] === 'page' ? 'page/' : 'article/') . rawurlencode((string) $item['slug']) . '/'
    : CMS_BASE_PATH . '/admin/content-preview.php?id=' . rawurlencode($id));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $allowedPostFields = [
        'csrf', 'public_id', 'content_type', 'expected_hash', 'target_status',
        'title', 'slug', 'seo_keyword', 'seo_title', 'seo_description', 'source_json', 'category_ids',
    ];
    if ($item['content_type'] === 'article') {
        $allowedPostFields[] = 'published_at';
    }
    if (array_diff(array_keys($_POST), $allowedPostFields) !== []
        || !isset($_POST['content_type']) || !is_string($_POST['content_type'])
        || $_POST['content_type'] !== $item['content_type']) {
        http_response_code(400);
        exit('نوع محتوا یا فیلدهای درخواست معتبر نیستند.');
    }
    $postedStatus = $_POST['target_status'] ?? null;
    if (!is_string($postedStatus) || !in_array($postedStatus, ['draft', 'published'], true)) {
        $error = 'وضعیت انتخاب‌شده معتبر نیست.';
    } else {
        $formStatus = $postedStatus;
    }
    $postedHash = $_POST['expected_hash'] ?? null;
    $postedHashValid = $isNew
        ? ($postedHash === '')
        : (is_string($postedHash) && preg_match('/\A[a-f0-9]{64}\z/D', $postedHash) === 1);
    if (!$postedHashValid) {
        $error = 'نسخه محتوای فرم معتبر نیست؛ صفحه را دوباره بارگذاری کنید.';
    }
    $postedCategories = $_POST['category_ids'] ?? [];
    if (!is_array($postedCategories) || count($postedCategories) > 50) {
        $error = 'دسته‌بندی‌های انتخاب‌شده معتبر نیستند.';
    } else {
        $selectedCategoryIds = [];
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
    if (!array_key_exists('source_json', $_POST) || !is_string($_POST['source_json']) || strlen($_POST['source_json']) > 5242880) {
        $error = 'حجم یا قالب محتوای JSON معتبر نیست.';
    } else {
        $sourceText = $_POST['source_json'];
    }
    if ($item['content_type'] === 'article') {
        $postedPublicationDate = $_POST['published_at'] ?? null;
        if (!is_string($postedPublicationDate)) {
            $error = 'تاریخ و ساعت انتشار معتبر نیست.';
        } else {
            $publishedAtLocal = $postedPublicationDate;
            try {
                $publishedAtUtc = cms_content_admin_jalali_datetime_to_utc($postedPublicationDate);
            } catch (InvalidArgumentException $dateException) {
                $error = $dateException->getMessage();
            }
        }
    }
    if ($error === '') {
        try {
            $document = cms_content_admin_decode_source($sourceText);
            cms_content_admin_validate_featured_image($pdo, $document);
            cms_content_admin_validate_section_media($pdo, $document);
            if ($formStatus === 'published') {
                cms_content_render_document($document);
            }
            $metadata = [
                'content_type' => $item['content_type'],
                'title' => $values['title'],
                'slug' => $values['slug'],
                'excerpt' => (string) ($item['excerpt'] ?? ''),
                'seo_keyword' => $values['seo_keyword'],
                'seo_title' => $values['seo_title'],
                'seo_description' => $values['seo_description'],
                'category_ids' => $selectedCategoryIds,
            ];
            if ($isNew) {
                $saved = cms_content_repository_create($pdo, (int) $actor['id'], $metadata, $document, $formStatus, $publishedAtUtc);
                cms_security_audit_log(
                    $formStatus === 'published' ? 'content_published' : 'content_draft_created',
                    (string) $actor['username'],
                    filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
                );
                cms_content_admin_flash_set($_SESSION, $formStatus === 'published' ? 'published' : 'created');
                header('Location: ' . CMS_BASE_PATH . '/admin/' . ($item['content_type'] === 'page' ? 'page-edit.php' : 'article-edit.php') . '?id=' . rawurlencode((string) $saved['public_id']), true, 303);
                exit;
            }
            $updated = cms_content_repository_update($pdo, (int) $actor['id'], $id, (string) $postedHash, $metadata, $document, $formStatus, $publishedAtUtc);
            $event = $formStatus === 'published'
                ? ($item['status'] === 'published' ? 'content_published_updated' : 'content_published')
                : ($item['status'] === 'published' ? 'content_status_changed_to_draft' : 'content_draft_updated');
            cms_security_audit_log($event, (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            cms_content_admin_flash_set($_SESSION, $formStatus === 'published' && $item['status'] !== 'published' ? 'published' : 'updated');
            header('Location: ' . CMS_BASE_PATH . '/admin/' . ($item['content_type'] === 'page' ? 'page-edit.php' : 'article-edit.php') . '?id=' . rawurlencode($id), true, 303);
            exit;
        } catch (JsonException|InvalidArgumentException $exception) {
            error_log('CMS content validation rejected save: ' . get_class($exception) . ': ' . $exception->getMessage());
            $error = $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'ساختار JSON محتوا معتبر نیست؛ جزئیات خطا در گزارش PHP ثبت شد.';
        } catch (Throwable $exception) {
            error_log('CMS content update failed: ' . get_class($exception) . ': ' . $exception->getMessage());
            $error = 'ذخیره انجام نشد؛ ممکن است نسخه تغییر کرده یا نشانی تکراری باشد. برای جلوگیری از بازنویسی نسخه جدید، صفحه را دوباره بارگذاری کنید.';
        }
    }
    if (isset($updated) && is_array($updated) && is_string($updated['source_hash'] ?? null)) {
        $expectedHash = $updated['source_hash'];
    } elseif (!$isNew && $postedHashValid) {
        $expectedHash = $postedHash;
    }
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $item['content_type'] === 'page' ? ($isNew ? 'ایجاد برگه' : 'ویرایش برگه') : ($isNew ? 'ایجاد مقاله' : 'ویرایش مقاله') ?></title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<?php if ($item['content_type'] === 'page'): ?>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/visual-editor-base.css')) ?>">
<?php else: ?>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<?php endif; ?>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/content.css?v=article-page-style-split-20261221')) ?>">
<?php if ($item['content_type'] === 'page'): ?>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/page-editor.css?v=page-style-split-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/builder.css?v=unified-preview-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/content-renderer.css?v=video-3')) ?>">
<?php endif; ?>

</head>
<body class="<?= $item['content_type'] === 'page' ? 'page-editor' : 'article-editor' ?>">
<main>
<?php if ($item['content_type'] === 'page'): ?>
<?php else: ?>
<header class="editor-header"><h1>ویرایش مقاله</h1><div class="content-actions"><a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/articles.php') ?>">بازگشت</a></div></header>
<?php endif; ?>
<?php if ($notice === 'created'): ?><div class="notice ok" role="status">محتوا با موفقیت ایجاد شد.</div><?php elseif ($notice === 'updated'): ?><div class="notice ok" role="status">تغییرات با موفقیت ذخیره شد.</div><?php endif; ?>
<?php if ($error !== ''): ?><div class="notice" id="form-error" role="alert" aria-live="assertive"><?= cms_escape($error) ?></div><?php endif; ?>
<section class="panel<?= $item['content_type'] === 'page' ? ' page-editor-panel' : '' ?>">
<form method="post" autocomplete="off"<?= $error !== '' ? ' aria-describedby="form-error"' : '' ?>>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="public_id" value="<?= cms_escape($id) ?>">
<input type="hidden" name="content_type" value="<?= cms_escape((string) $item['content_type']) ?>">
<input type="hidden" name="expected_hash" value="<?= cms_escape($expectedHash) ?>">
<?php if ($item['content_type'] === 'page'): ?>
<div class="page-workbar">
<div class="page-intro">
<div class="page-intro-copy">
<h1><input id="page-title-input" name="title" maxlength="360" required value="<?= cms_escape($values['title']) ?>" placeholder="نام برگه را وارد کنید" aria-label="نام برگه"></h1>
</div>
<div class="page-slug-area" data-page-slug>
<div class="page-slug-line">
<code class="page-slug-value" data-page-slug-value dir="ltr" hidden><?= cms_escape($values['slug']) ?></code>
<div class="page-slug-tool">
<button type="button" class="page-slug-edit" data-page-slug-edit aria-expanded="false">ویرایش آدرس</button>
<div class="page-slug-popover" data-page-slug-popover hidden>
<input id="page-slug-input" name="slug" maxlength="190" autocapitalize="off" spellcheck="false" pattern="[A-Za-z0-9]+(-[A-Za-z0-9]+)*" dir="ltr" value="<?= cms_escape($values['slug']) ?>">
</div>
</div>
<?php if ($viewUrl !== null): ?><a class="page-tool-icon page-slug-view" href="<?= cms_escape($viewUrl) ?>" target="_blank" rel="noopener" aria-label="مشاهده برگه" title="مشاهده برگه"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 12s3.5-7 9.5-7 9.5 7 9.5 7-3.5 7-9.5 7-9.5-7-9.5-7Z"/><circle cx="12" cy="12" r="3"/></svg></a><?php endif; ?>
</div>
</div>
</div>
<div class="page-workbar-tools">
<div class="page-workbar-actions"><button class="page-draft" type="submit" name="target_status" value="draft">پیش‌نویس</button><button class="primary page-publish" type="submit" name="target_status" value="published"><?= $formStatus === 'published' ? 'بروزرسانی' : 'انتشار' ?></button><?php if ($notice === 'published'): ?><span class="page-publish-success" role="status" aria-label="منتشر شد">✓</span><?php endif; ?></div>
<div class="page-workbar-main">
<span class="page-workbar-divider" aria-hidden="true"></span>

<details class="page-tool">
<summary class="page-tool-icon page-seo-trigger" aria-label="تنظیمات سئو" title="سئو"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 4.2 4.2"/></svg></summary>
<div class="page-tool-popover page-seo-popover">
<div class="seo-panel-heading"><strong>تنظیمات سئو</strong><span class="seo-status is-none" data-seo-status>سئو نشده</span></div>
<div class="seo-score-grid"><div class="seo-score-card"><span>امتیاز سئو</span><strong data-seo-score>۰</strong><small>از ۱۰۰</small></div><div class="seo-score-card readability"><span>خوانایی محتوا</span><strong data-readability-score>۰</strong><small>از ۱۰۰</small></div></div>
<div class="seo-progress"><span data-seo-progress></span></div>
<p class="seo-hint" data-seo-hint>برای دریافت ارزیابی، عنوان و توضیحات سئو را تکمیل کنید.</p>
<label class="field">کلمه کلیدی<input name="seo_keyword" maxlength="255" value="<?= cms_escape($values['seo_keyword']) ?>"></label>
<label class="field">عنوان سئو<input name="seo_title" maxlength="360" value="<?= cms_escape($values['seo_title']) ?>"></label>
<label class="field">توضیح سئو<textarea name="seo_description" maxlength="500"><?= cms_escape($values['seo_description']) ?></textarea></label>
</div>
</details>
<details class="page-tool">
<summary class="page-tool-icon" aria-label="تصویر شاخص" title="تصویر شاخص">▧</summary>
<div class="page-tool-popover page-image-popover">
<section class="featured-image-field" data-featured-image aria-label="تصویر شاخص">
<div class="featured-image-copy"><strong>تصویر شاخص</strong><span>تصویر معرفی برگه و اشتراک‌گذاری آن</span></div>
<div class="featured-image-control">
<button type="button" class="featured-image-preview" data-featured-image-preview aria-label="انتخاب تصویر شاخص"><span class="featured-image-add" aria-hidden="true">+</span></button>
<button type="button" class="featured-image-remove" data-featured-image-remove aria-label="حذف تصویر شاخص" title="حذف تصویر" hidden><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m3 0-1 14H6L5 6m4 4v6m6-6v6"/></svg></button>
</div>
</section>
</div>
</details>
<a class="page-tool-icon" href="<?= cms_escape(CMS_BASE_PATH . '/admin/pages.php') ?>" aria-label="بازگشت به برگه‌ها" title="بازگشت">←</a>
</div>
<div class="page-mode" role="group" aria-label="حالت ویرایش">
<button type="button" data-mode-visual aria-pressed="true">دیداری</button>
<button type="button" data-mode-code aria-pressed="false">کد HTML</button>
</div>
</div>
</div>

<?php else: ?>
<div class="editor-meta">
<div class="editor-sticky-actions"><label class="editor-status">وضعیت مقاله<select name="target_status"><option value="draft"<?= $formStatus === 'draft' ? ' selected' : '' ?>>پیش‌نویس</option><option value="published"<?= $formStatus === 'published' ? ' selected' : '' ?>>منتشرشده</option></select></label><label class="editor-publication-date">تاریخ و ساعت انتشار (شمسی)<input type="text" name="published_at" maxlength="40" inputmode="numeric" dir="ltr" autocomplete="off" placeholder="۱۴۰۵/۰۹/۲۶ ۱۶:۳۰" value="<?= cms_escape($publishedAtLocal) ?>" required></label><button class="primary" type="submit"><?= $isNew ? 'ذخیره' : 'ذخیره تغییرات' ?></button><?php if ($viewUrl !== null): ?><a class="secondary" target="_blank" rel="noopener" href="<?= cms_escape($viewUrl) ?>">مشاهده</a><?php endif; ?></div>
<div class="form-grid page-fields"><label class="field">عنوان مقاله<input name="title" maxlength="360" required value="<?= cms_escape($values['title']) ?>"></label><label class="field">نشانی<input name="slug" maxlength="190" autocapitalize="off" spellcheck="false" pattern="[A-Za-z0-9]+(-[A-Za-z0-9]+)*" required dir="ltr" value="<?= cms_escape($values['slug']) ?>"></label></div>
<section class="category-fields" aria-label="دسته‌بندی مقاله"><h2>دسته‌بندی‌ها</h2><?php if ($categories === []): ?><p class="hint">هنوز دسته‌ای ساخته نشده است. <a href="<?= cms_escape(CMS_BASE_PATH . '/admin/categories.php') ?>">مدیریت دسته‌بندی‌ها</a></p><?php else: ?><div class="category-options"><?php foreach ($categories as $category): ?><label><input type="checkbox" name="category_ids[]" value="<?= (int) $category['id'] ?>"<?= in_array((int) $category['id'], $selectedCategoryIds, true) ? ' checked' : '' ?>><?= cms_escape((string) $category['name']) ?></label><?php endforeach; ?></div><?php endif; ?></section>
<section class="seo-fields" aria-label="تنظیمات سئو"><h2>سئو</h2><label class="field">کلمه کلیدی<input name="seo_keyword" maxlength="255" value="<?= cms_escape($values['seo_keyword']) ?>"></label><label class="field">عنوان سئو<input name="seo_title" maxlength="360" value="<?= cms_escape($values['seo_title']) ?>"></label><label class="field">توضیح سئو<textarea name="seo_description" maxlength="500"><?= cms_escape($values['seo_description']) ?></textarea></label></section>
<section class="featured-image-field" data-featured-image aria-label="تصویر شاخص"><div class="featured-image-copy"><strong>تصویر شاخص</strong><span>تصویری که برای معرفی محتوا و اشتراک‌گذاری آن استفاده می‌شود.</span></div><div class="featured-image-preview" data-featured-image-preview><span>هنوز تصویری انتخاب نشده است.</span></div><div class="featured-image-actions"><button type="button" class="secondary" data-featured-image-choose>انتخاب تصویر</button><button type="button" class="secondary" data-featured-image-remove hidden>حذف تصویر</button></div></section>
</div>
<?php endif; ?>
<?php if ($item['content_type'] === 'page'): ?>
<section class="builder" data-content-builder data-preview-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-preview.php') ?>" data-media-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/media-picker.php') ?>" data-section-library-url="<?= cms_escape(CMS_BASE_PATH . '/admin/section-library.php') ?>" data-icon-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/icon-picker.php') ?>" data-theme-base="<?= cms_escape(cms_theme_base_url()) ?>" data-cms-base="<?= cms_escape(CMS_BASE_PATH) ?>" data-cms-version="<?= cms_escape(CMS_VERSION) ?>" aria-label="صفحه‌ساز">
<label class="field builder-html-label" hidden>کد کامل HTML صفحه<textarea data-html-source class="builder-html-source" dir="ltr" spellcheck="false" autocapitalize="off" placeholder="کل HTML صفحه را اینجا قرار دهید…"></textarea></label>
<div class="builder-preview-controls"><button type="button" data-unified-preview aria-pressed="false">پیش‌نمایش یکپارچه صفحه</button><button type="button" data-unified-palette="dark" disabled>زمینه تیره</button><button type="button" data-unified-palette="muted" disabled>زمینه ملایم</button><button type="button" data-unified-palette="light" disabled>زمینه روشن</button><button type="button" data-unified-background-media disabled>تصویر/ویدئوی پس‌زمینه</button><button type="button" data-unified-poster disabled>کاور ویدئو</button><button type="button" data-unified-move-up disabled>انتقال به بالا</button><button type="button" data-unified-move-down disabled>انتقال به پایین</button><button type="button" data-unified-duplicate disabled>تکثیر سکشن</button><button type="button" data-unified-remove disabled>حذف سکشن</button><button type="button" data-unified-add="text" disabled>افزودن متن</button><button type="button" data-unified-add="hero" disabled>افزودن معرفی</button><button type="button" data-unified-add="image_text" disabled>افزودن تصویر و متن</button><button type="button" data-unified-add="cards" disabled>افزودن کارت‌ها</button></div>
<div class="builder-unified-preview" data-unified-preview-container hidden><iframe data-unified-preview-frame title="پیش‌نمایش یکپارچه برگه" referrerpolicy="no-referrer" sandbox="allow-same-origin"></iframe></div>
<div class="builder-canvas" data-builder-canvas></div>
<input type="hidden" name="source_json" value="<?= cms_escape($sourceText) ?>">
</section>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/page-slug.js?v=professional-seo-panel-20261220')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/visual-preview.js?v=shared-preview-18')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/builder.js?v=inline-section-tools-29-20261221')) ?>" defer></script>
<?php else: ?>
<input type="hidden" name="source_json" value="<?= cms_escape($sourceText) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/jalali-picker.js?v=1')) ?>" defer></script>
<?php endif; ?>

</form>
</section>
</main>

</body>
</html>
