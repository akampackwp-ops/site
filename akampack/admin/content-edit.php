<?php
declare(strict_types=1);

// Capture every byte emitted by includes during AJAX saves so the shared JSON
// response can discard accidental output before headers are committed.
$cmsEarlyAjaxSave = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && (strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json'));
if ($cmsEarlyAjaxSave && ob_get_level() === 0) {
    ob_start();
}

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/seo.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';
require_once dirname(__DIR__) . '/app/content_revisions.php';

$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('content.manage');
$allowedQueryKeys = ['id', 'slug', 'content_type'];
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
    if ($isAjax && in_array($_GET['content_type'] ?? '', ['page', 'article'], true)) {
        cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
    }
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
$slugSource = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' ? ($_GET['slug'] ?? '') : '';
if (!is_string($slugSource) || ($slugSource !== '' && !cms_content_slug_is_valid($slugSource))) {
    http_response_code(400);
    exit('نشانی محتوای درخواستی معتبر نیست.');
}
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
$item = $isNew
    ? ($slugSource !== '' ? cms_content_repository_find_published_by_slug($pdo, $expectedType, $slugSource) : null)
    : cms_content_repository_find($pdo, $id);
if ($slugSource !== '' && $item !== null) {
    $id = (string) $item['public_id'];
    $isNew = false;
}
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
$previousCategoryIds = $selectedCategoryIds;
$error = '';
$notice = cms_content_admin_flash_take($_SESSION);
$formStatus = in_array($item['status'], ['draft', 'published'], true) ? $item['status'] : 'draft';
$values = [
    'title' => (string) $item['title'],
    'slug' => (string) $item['slug'],
    'seo_keyword' => (string) ($item['seo_keyword'] ?? ''),
    'seo_title' => (string) ($item['seo_title'] ?? ''),
    'seo_description' => (string) ($item['seo_description'] ?? ''),
    'excerpt' => (string) ($item['excerpt'] ?? ''),
    'transfer_robots' => (string) ($item['robots'] ?? ''),
];
$publishedAtLocal = cms_content_admin_tehran_datetime_input($item['published_at'] ?? null);
$publishedAtDisplay = preg_match('/^(\d{4}\/\d{2}\/\d{2})\s+(\d{2}:\d{2})$/', $publishedAtLocal, $publishedAtParts) === 1
    ? $publishedAtParts[1] . '  |   ' . $publishedAtParts[2]
    : $publishedAtLocal;
$publishedAtUtc = '';
$expectedHash = (string) $item['source_hash'];
$sourceText = json_encode($item['source_document']['content'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$articleDocument = $item['source_document']['content'];
$articleHasBody = is_array($articleDocument['sections'] ?? null) && $articleDocument['sections'] !== [];
$articleHasBody = $articleHasBody || (is_string($articleDocument['body'] ?? null) && trim($articleDocument['body']) !== '');
$articleEditorHtml = $item['content_type'] === 'article' && $articleHasBody ? cms_content_render_document($articleDocument) : '';
$editorSiteUrl = '';
try { $editorSiteUrl = (string) (cms_seo_settings_get()['site_url'] ?? ''); } catch (Throwable) {}
$homepageSettings = $item['content_type'] === 'page' ? cms_settings_repository_get($pdo) : [];
$isSelectedHomepage = $item['content_type'] === 'page'
    && !empty($homepageSettings['homepage_page_id'])
    && (int) $homepageSettings['homepage_page_id'] === (int) ($item['id'] ?? 0);
$viewUrl = $isNew ? null : ($item['status'] === 'published'
    ? ($isSelectedHomepage
        ? CMS_BASE_PATH . '/'
        : CMS_BASE_PATH . '/' . ($item['content_type'] === 'article' ? 'article/' : '') . rawurlencode((string) $item['slug']) . '/')
    : CMS_BASE_PATH . '/admin/content-preview.php?id=' . rawurlencode($id));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $allowedPostFields = [
        'csrf', 'public_id', 'content_type', 'expected_hash', 'target_status',
        'title', 'slug', 'seo_keyword', 'seo_title', 'seo_description', 'excerpt', 'transfer_robots', 'source_json', 'category_ids',
    ];
    $allowedPostFields[] = 'published_at';
    if (array_diff(array_keys($_POST), $allowedPostFields) !== []
        || !isset($_POST['content_type']) || !is_string($_POST['content_type'])
        || $_POST['content_type'] !== $item['content_type']) {
        if ($isAjax && in_array($expectedType, ['page', 'article'], true)) {
            cms_admin_json_response(false, 'اطلاعات ارسالی معتبر نیست.', 400);
        }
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
    if ($item['content_type'] === 'article' && $formStatus === 'published') {
        $defaultCategoryId = cms_content_default_article_category_id($pdo);
        if ($defaultCategoryId === null) {
            $error = 'پیش از انتشار مقاله، ابتدا در مدیریت دسته‌بندی‌ها یک دسته پیش‌فرض تعیین کنید.';
        } elseif ($selectedCategoryIds === []) {
            $selectedCategoryIds = [$defaultCategoryId];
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
    $postedPublicationDate = $_POST['published_at'] ?? null;
    if (!is_string($postedPublicationDate)) {
        $error = 'تاریخ و ساعت انتشار معتبر نیست.';
    } elseif ($item['content_type'] === 'article' && $formStatus === 'draft') {
        // Draft articles do not carry a publication date.
        $publishedAtLocal = '';
        $publishedAtUtc = '';
    } elseif ($item['content_type'] === 'article' && trim($postedPublicationDate) === '') {
        // An empty date means publish immediately (or preserve an existing publication date).
        $publishedAtLocal = '';
        $publishedAtUtc = '';
    } else {
        $publishedAtLocal = $postedPublicationDate;
        try {
            $publishedAtUtc = cms_content_admin_jalali_datetime_to_utc($postedPublicationDate);
        } catch (InvalidArgumentException $dateException) {
            $error = $dateException->getMessage();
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
                'excerpt' => $values['excerpt'],
                'seo_keyword' => $values['seo_keyword'],
                'robots' => $values['transfer_robots'] !== '' ? $values['transfer_robots'] : null,
                'seo_title' => $values['seo_title'],
                'seo_description' => $values['seo_description'],
                'category_ids' => $selectedCategoryIds,
            ];
            if ($isNew) {
                $saved = cms_content_repository_create($pdo, (int) $actor['id'], $metadata, $document, $formStatus, $publishedAtUtc);
                if ($formStatus === 'published' && function_exists('cms_multilingual_build_source_entry')) {
                    try {
                        cms_multilingual_build_source_entry($pdo, (string) $saved['public_id']);
                        if (function_exists('cms_multilingual_build_source_archive')) {
                            cms_multilingual_build_source_archive($pdo);
                        }
                    } catch (Throwable $syncException) {
                        error_log('Published Persian content mirror failed after create: ' . $syncException->getMessage());
                    }
                }
                cms_security_audit_log(
                    $formStatus === 'published' ? 'content_published' : 'content_draft_created',
                    (string) $actor['username'],
                    filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null
                );
                if ($isAjax && in_array($expectedType, ['page', 'article'], true)) {
                    cms_admin_json_response(true, $expectedType === 'page' ? 'برگه ذخیره شد.' : 'مقاله ذخیره شد.', 200, [
                        'public_id' => (string) $saved['public_id'],
                        'source_hash' => (string) $saved['source_hash'],
                        'status' => $formStatus,
                    ]);
                }
                cms_content_admin_flash_set($_SESSION, $formStatus === 'published' ? 'published' : 'created');
                header('Location: ' . CMS_BASE_PATH . '/admin/' . ($item['content_type'] === 'page' ? 'page-edit.php' : 'article-edit.php') . '?id=' . rawurlencode((string) $saved['public_id']), true, 303);
                exit;
            }
            $updated = cms_content_repository_update($pdo, (int) $actor['id'], $id, (string) $postedHash, $metadata, $document, $formStatus, $publishedAtUtc);
            if (function_exists('cms_multilingual_build_source_entry')) {
                try {
                    // Reconcile every edit, including published-to-draft changes,
                    // so withdrawn source HTML and its page-identity route disappear.
                    cms_multilingual_build_source_entry($pdo, $id);
                    if (function_exists('cms_multilingual_build_source_archive')) {
                        cms_multilingual_build_source_archive($pdo);
                    }
                } catch (Throwable $syncException) {
                    error_log('Published Persian content mirror failed after update: ' . $syncException->getMessage());
                }
            }
            cms_content_revisions_push($item['content_type'], $id, [
                'title' => (string) $item['title'],
                'slug' => (string) $item['slug'],
                'excerpt' => (string) ($item['excerpt'] ?? ''),
                'seo_keyword' => (string) ($item['seo_keyword'] ?? ''),
                'seo_title' => (string) ($item['seo_title'] ?? ''),
                'seo_description' => (string) ($item['seo_description'] ?? ''),
                'robots' => $item['robots'] ?? null,
                'category_ids' => $previousCategoryIds,
                'document' => $item['source_document']['content'],
                'status' => (string) $item['status'],
                'published_at' => (string) ($item['published_at'] ?? ''),
            ]);
            $event = $formStatus === 'published'
                ? ($item['status'] === 'published' ? 'content_published_updated' : 'content_published')
                : ($item['status'] === 'published' ? 'content_status_changed_to_draft' : 'content_draft_updated');
            cms_security_audit_log($event, (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            if ($isAjax && in_array($expectedType, ['page', 'article'], true)) {
                cms_admin_json_response(true, $expectedType === 'page' ? 'برگه ذخیره شد.' : 'مقاله ذخیره شد.', 200, [
                    'public_id' => $id,
                    'source_hash' => (string) ($updated['source_hash'] ?? ''),
                    'status' => $formStatus,
                ]);
            }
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
            $ajaxFailureStatus = 409;
        }
    }
    if ($isAjax && in_array($expectedType, ['page', 'article'], true) && $error !== '') {
        cms_admin_json_response(false, $error, (int) ($ajaxFailureStatus ?? 422));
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
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/content.css?v=date-parts-layout-20261226')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/page-editor.css?v=editor-featured-image-larger-20261226')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=4-20261223')) ?>">
<?php if ($item['content_type'] === 'article'): ?><link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/article-editor.css?rev=article-rich-10-20261222')) ?>"><?php endif; ?>
<?php if ($item['content_type'] === 'page'): ?>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/builder.css?v=section-tool-icons-refined-1-20261226')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/page-builder-workspace.css?v=page-builder-workspace-1-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/content-renderer.css?v=video-3')) ?>">
<?php endif; ?>

<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/editor-workspace.css?v=workspace-date-separator-20261226')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/revision-history.css?v=toolbar-no-popover-arrows-20261226')) ?>">
</head>
<body class="<?= $item['content_type'] === 'page' ? 'page-editor' : 'article-editor' ?>">
<main>

<?php if ($error !== ''): ?><div class="notice" id="form-error" role="alert" aria-live="assertive"><?= cms_escape($error) ?></div><?php endif; ?>
<section class="panel<?= $item['content_type'] === 'page' ? ' page-editor-panel' : '' ?>">
<form method="post" autocomplete="off" data-ajax-save data-site-url="<?= cms_escape($editorSiteUrl) ?>"<?= $error !== '' ? ' aria-describedby="form-error"' : '' ?>>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="public_id" value="<?= cms_escape($id) ?>">
<input type="hidden" name="content_type" value="<?= cms_escape((string) $item['content_type']) ?>">
<input type="hidden" name="expected_hash" value="<?= cms_escape($expectedHash) ?>">
<input type="hidden" name="excerpt" value="<?= cms_escape($values['excerpt']) ?>">
<input type="hidden" name="transfer_robots" value="<?= cms_escape($values['transfer_robots']) ?>">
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
<input id="page-slug-input" name="slug" maxlength="190" autocapitalize="off" spellcheck="false" dir="ltr" value="<?= cms_escape($values['slug']) ?>">
</div>
</div>
<?php if ($viewUrl !== null): ?><a class="page-tool-icon page-slug-view" data-page-slug-view data-homepage-view="<?= $isSelectedHomepage ? 1 : 0 ?>" href="<?= cms_escape($viewUrl) ?>" target="_blank" rel="noopener" aria-label="مشاهده برگه" title="مشاهده برگه"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 12s3.5-7 9.5-7 9.5 7 9.5 7-3.5 7-9.5 7-9.5-7-9.5-7Z"/><circle cx="12" cy="12" r="3"/></svg></a><?php endif; ?>
</div>
</div>
</div>
<div class="page-workbar-tools">
<div class="page-workbar-actions page-publication-actions">
<div class="page-date-control" data-jalali-picker>
<input type="hidden" name="published_at" value="<?= cms_escape($publishedAtLocal) ?>">
<button type="button" class="page-date-trigger" data-calendar-open aria-expanded="false"><span class="page-date-current" data-current-date><span data-date-part><?= cms_escape($publishedAtParts[1] ?? $publishedAtLocal) ?></span><?php if (isset($publishedAtParts[2])): ?><span class="page-date-separator" aria-hidden="true">|</span><span data-time-part><?= cms_escape($publishedAtParts[2]) ?></span><?php endif; ?></span></button>
<div class="jalali-calendar" data-calendar hidden>
<div class="calendar-current"><span>تاریخ انتخاب‌شده</span><strong data-calendar-current><?= cms_escape($publishedAtLocal) ?></strong></div>
<div class="calendar-heading"><button type="button" data-month-prev aria-label="ماه قبل">‹</button><strong data-month-label></strong><button type="button" data-month-next aria-label="ماه بعد">›</button></div>
<div class="calendar-weekdays"><span>ش</span><span>ی</span><span>د</span><span>س</span><span>چ</span><span>پ</span><span>ج</span></div>
<div class="calendar-days" data-calendar-days></div>
<label class="calendar-time"><span>ساعت انتشار</span><input type="time" data-calendar-time value="12:00"></label>
<div class="calendar-actions"><button type="button" data-calendar-cancel>انصراف</button><button type="button" data-calendar-apply>ثبت تاریخ</button></div>
</div>
</div>
<button class="page-draft" type="submit" name="target_status" value="draft" data-save-indicator>پیش‌نویس</button>
<button class="primary page-publish" type="submit" name="target_status" value="published" data-save-indicator><?= $formStatus === 'published' ? 'بروزرسانی' : 'انتشار' ?></button>

</div>
<div class="page-workbar-main">
<span class="page-workbar-divider" aria-hidden="true"></span>


<details class="page-tool">
<summary class="page-tool-icon page-seo-trigger" aria-label="تنظیمات سئو" title="سئو"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8"/><path d="m16 16 4.2 4.2"/></svg></summary>
<div class="page-tool-popover page-seo-popover">
<div class="seo-panel-heading"><strong>تنظیمات سئو</strong><span class="seo-status is-none" data-seo-status>سئو نشده</span></div>
<label class="field">کلمه کلیدی<input name="seo_keyword" maxlength="255" value="<?= cms_escape($values['seo_keyword']) ?>"></label>
<label class="field">عنوان سئو<input name="seo_title" maxlength="360" value="<?= cms_escape($values['seo_title']) ?>"></label>
<label class="field">توضیح سئو<textarea name="seo_description" maxlength="500"><?= cms_escape($values['seo_description']) ?></textarea></label>

<div class="seo-score-grid"><div class="seo-score-card"><span>سئو</span><strong data-seo-score>۰</strong></div><div class="seo-score-card readability"><span>خوانایی</span><strong data-readability-score>۰</strong></div></div>
<div class="page-seo-analysis-scroll" aria-label="نکته‌ها و ارزیابی سئو">
<div class="seo-findings" data-seo-findings aria-live="polite"></div>
</div>
</div>
</details>
<details class="page-tool">
<summary class="page-tool-icon" aria-label="تصویر شاخص" title="تصویر شاخص">▧</summary>
<div class="page-tool-popover page-image-popover">
<section class="featured-image-field" data-featured-image data-cms-base="<?= cms_escape(CMS_BASE_PATH) ?>" aria-label="تصویر شاخص">
<div class="featured-image-copy"><strong>تصویر شاخص</strong><span>تصویر معرفی برگه و اشتراک‌گذاری آن</span></div>
<div class="featured-image-control">
<button type="button" class="featured-image-preview" data-featured-image-preview aria-label="انتخاب تصویر شاخص"><span class="featured-image-add" aria-hidden="true">+</span></button>
<button type="button" class="featured-image-remove" data-featured-image-remove aria-label="حذف تصویر شاخص" title="حذف تصویر" hidden><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m3 0-1 14H6L5 6m4 4v6m6-6v6"/></svg></button>
</div>
</section>
</div>
</details>
<button type="button" class="page-tool-icon" data-revision-history data-revision-type="<?= cms_escape((string) $item['content_type']) ?>" data-revision-url="<?= cms_escape(CMS_BASE_PATH . '/admin/revisions.php') ?>" aria-label="تاریخچه تغییرات" title="تاریخچه تغییرات"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 2.64-6.36L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/></svg></button>
<button type="button" class="page-tool-icon" data-content-transfer data-transfer-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-transfer.php') ?>" aria-label="انتقال محتوا" title="انتقال محتوا"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 7h11m-4-4 4 4-4 4"/><path d="M16 17H5m4-4-4 4 4 4"/></svg></button>
<a class="page-tool-icon editor-close" href="<?= cms_escape(CMS_BASE_PATH . '/admin/pages.php') ?>" data-editor-close aria-label="بستن" title="بستن">×</a>
</div>
<div class="page-mode" role="group" aria-label="حالت ویرایش">
<button type="button" data-mode-visual aria-pressed="true">دیداری</button>
<button type="button" data-mode-code aria-pressed="false">کد HTML</button>
</div>
</div>
</div>

<?php else: ?>
<div class="page-workbar article-workbar">
<div class="page-intro">
<div class="page-intro-copy">
<h1><input id="page-title-input" name="title" maxlength="360" required value="<?= cms_escape($values['title']) ?>" placeholder="عنوان مقاله را وارد کنید" aria-label="عنوان مقاله"></h1>
</div>
<div class="page-slug-area" data-page-slug>
<div class="page-slug-line">
<code class="page-slug-value" data-page-slug-value dir="ltr" hidden><?= cms_escape($values['slug']) ?></code>
<div class="page-slug-tool">
<button type="button" class="page-slug-edit" data-page-slug-edit aria-expanded="false">ویرایش آدرس</button>
<div class="page-slug-popover" data-page-slug-popover hidden>
<input id="page-slug-input" name="slug" maxlength="190" autocapitalize="off" spellcheck="false" dir="ltr" value="<?= cms_escape($values['slug']) ?>">
</div>
</div>
<?php if ($viewUrl !== null): ?><a class="page-tool-icon page-slug-view" href="<?= cms_escape($viewUrl) ?>" target="_blank" rel="noopener" aria-label="مشاهده مقاله" title="مشاهده مقاله">↗</a><?php endif; ?>
</div>
</div>
</div>
<div class="page-workbar-tools">
<div class="page-workbar-actions article-publish-actions">
<label class="article-publication-date"><input type="text" name="published_at" maxlength="40" inputmode="numeric" dir="ltr" autocomplete="off" placeholder="۱۴۰۵/۰۹/۲۶ ۱۶:۳۰" aria-label="تاریخ و ساعت انتشار" value="<?= cms_escape($publishedAtLocal) ?>">
</label>
<button class="page-draft" type="submit" name="target_status" value="draft" data-save-indicator>پیش‌نویس</button>
<button class="primary page-publish" type="submit" name="target_status" value="published" data-save-indicator><?= $formStatus === 'published' ? 'بروزرسانی' : 'انتشار' ?></button>
</div>
<div class="page-workbar-main">
<?php if ($item['content_type'] === 'article'): ?>
<details class="page-tool category-tool">
<summary class="page-tool-icon" aria-label="دسته‌بندی مقاله" title="دسته‌بندی">☷</summary>
<div class="page-tool-popover category-popover">
<section class="category-fields" aria-label="دسته‌بندی مقاله">
<strong>دسته‌بندی‌ها</strong>
<?php if ($categories === []): ?>
<p class="hint">هنوز دسته‌ای ساخته نشده است.</p>
<a class="category-manage-link" href="<?= cms_escape(CMS_BASE_PATH . '/admin/categories.php') ?>">مدیریت دسته‌بندی‌ها</a>
<?php else: ?>
<div class="category-options"><?php foreach ($categories as $category): ?><label><input type="checkbox" name="category_ids[]" value="<?= (int) $category['id'] ?>"<?= in_array((int) $category['id'], $selectedCategoryIds, true) ? ' checked' : '' ?>><?= cms_escape((string) $category['name']) ?></label><?php endforeach; ?></div>
<a class="category-manage-link" href="<?= cms_escape(CMS_BASE_PATH . '/admin/categories.php') ?>">مدیریت دسته‌بندی‌ها</a>
<?php endif; ?>
</section>
</div>
</details>
<?php endif; ?>
<details class="page-tool">
<summary class="page-tool-icon page-seo-trigger" aria-label="تنظیمات سئو" title="سئو">⌕</summary>
<div class="page-tool-popover page-seo-popover">
<section class="seo-fields" aria-label="تنظیمات سئو">
<div class="seo-panel-heading"><h2>سئو</h2><span class="seo-status is-none" data-seo-status>در حال بررسی</span></div>
<label class="field">کلمه کلیدی<input name="seo_keyword" maxlength="255" value="<?= cms_escape($values['seo_keyword']) ?>"></label>
<label class="field">عنوان سئو<input name="seo_title" maxlength="360" value="<?= cms_escape($values['seo_title']) ?>"></label>
<label class="field">توضیح سئو<textarea name="seo_description" maxlength="500"><?= cms_escape($values['seo_description']) ?></textarea></label>
<div class="seo-analysis-box"><div class="seo-score-grid"><div class="seo-score-card"><span>امتیاز سئو</span><strong data-seo-score>۰</strong><small>از ۱۰۰</small></div><div class="seo-score-card readability"><span>خوانایی محتوا</span><strong data-readability-score>۰</strong><small>از ۱۰۰</small></div></div><div class="seo-progress"><span data-seo-progress></span></div><p class="seo-hint" data-seo-hint>در حال بررسی متن، تصاویر و لینک‌ها…</p><div class="seo-findings" data-seo-findings aria-live="polite"></div></div>
</section>
</div>
</details>
<details class="page-tool">
<summary class="page-tool-icon" aria-label="تصویر شاخص" title="تصویر شاخص">▧</summary>
<div class="page-tool-popover page-image-popover">
<section class="featured-image-field" data-featured-image data-cms-base="<?= cms_escape(CMS_BASE_PATH) ?>" aria-label="تصویر شاخص">
<div class="featured-image-copy"><strong>تصویر شاخص</strong><span>تصویر معرفی مقاله و اشتراک‌گذاری آن</span></div>
<button type="button" class="featured-image-preview" data-featured-image-preview aria-label="انتخاب یا تغییر تصویر شاخص"><span>+</span></button>
<div class="featured-image-actions"><button type="button" class="secondary" data-featured-image-choose>انتخاب تصویر</button><button type="button" class="secondary" data-featured-image-remove hidden>حذف تصویر</button></div>
</section>
</div>
</details>
<button type="button" class="page-tool-icon" data-revision-history data-revision-type="<?= cms_escape((string) $item['content_type']) ?>" data-revision-url="<?= cms_escape(CMS_BASE_PATH . '/admin/revisions.php') ?>" aria-label="تاریخچه تغییرات" title="تاریخچه تغییرات"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 2.64-6.36L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/></svg></button>
<button type="button" class="page-tool-icon" data-content-transfer data-transfer-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-transfer.php') ?>" aria-label="انتقال محتوا" title="انتقال محتوا"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 7h11m-4-4 4 4-4 4"/><path d="M16 17H5m4-4-4 4 4 4"/></svg></button>
<a class="page-tool-icon editor-close" href="<?= cms_escape(CMS_BASE_PATH . '/admin/articles.php') ?>" data-editor-close aria-label="بستن" title="بستن">×</a>
</div>
<div class="page-mode article-mode" role="group" aria-label="حالت ویرایش"><button type="button" data-mode-visual aria-pressed="true">دیداری</button><button type="button" data-mode-code aria-pressed="false">کد HTML</button></div>
</div>
</div>
<?php endif; ?>
<?php if ($item['content_type'] === 'page'): ?>
<section class="builder" data-content-builder data-preview-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-preview.php') ?>" data-media-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/media-picker.php') ?>" data-icon-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/icon-picker.php') ?>" data-theme-base="<?= cms_escape(cms_theme_base_url()) ?>" data-cms-base="<?= cms_escape(CMS_BASE_PATH) ?>" data-cms-version="<?= cms_escape(CMS_VERSION) ?>" aria-label="صفحه‌ساز">
<label class="builder-html-label" hidden><textarea data-html-source class="builder-html-source" dir="rtl" spellcheck="false" autocapitalize="off" aria-label="ویرایش کد HTML برگه" placeholder="کد HTML برگه را اینجا وارد کنید…"></textarea></label>
<div class="builder-unified-preview" data-unified-preview-container><iframe data-unified-preview-frame title="پیش‌نمایش یکپارچه برگه" referrerpolicy="no-referrer" sandbox="allow-same-origin" scrolling="no"></iframe></div>
<input type="hidden" name="source_json" value="<?= cms_escape($sourceText) ?>">
</section>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/page-slug.js?v=page-slug-auto-persist-4-20261224')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/visual-preview.js?v=shared-preview-22')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/builder.js?v=target-blank-preview-2-20261228')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/featured-image.js?v=featured-media-canonical-1-20261226')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/jalali-picker.js?v=date-trigger-date-time-separator-2-20261226')) ?>" defer></script>
<?php else: ?>
<section class="article-rich-editor" aria-label="متن مقاله">
<div class="article-editor-toolbar" role="toolbar" aria-label="ابزارهای ویرایش متن">
<label class="article-editor-style">نوع متن<select data-rich-format aria-label="نوع پاراگراف یا تیتر"><option value="p">پاراگراف</option><option value="h1">عنوان ۱</option><option value="h2">عنوان ۲</option><option value="h3">عنوان ۳</option><option value="h4">عنوان ۴</option><option value="h5">عنوان ۵</option><option value="h6">عنوان ۶</option><option value="blockquote">نقل‌قول</option></select></label>
<button type="button" data-rich-command="bold" title="توپر" aria-label="توپر"><strong>B</strong></button>
<button type="button" data-rich-command="italic" title="مورب" aria-label="مورب"><em>I</em></button>
<button type="button" data-rich-command="underline" title="زیرخط" aria-label="زیرخط"><u>U</u></button>
<span class="article-editor-divider" aria-hidden="true"></span>
<button type="button" data-rich-command="insertUnorderedList" title="فهرست نقطه‌ای" aria-label="فهرست نقطه‌ای">☷</button>
<button type="button" data-rich-command="insertOrderedList" title="فهرست شماره‌ای" aria-label="فهرست شماره‌ای">۱.</button>
<button type="button" data-rich-link title="افزودن پیوند" aria-label="افزودن پیوند">↗</button>
<button type="button" data-rich-image title="افزودن تصویر" aria-label="افزودن تصویر">▧</button>
<label class="article-editor-color">رنگ متن<input type="color" data-rich-color value="#263e49" aria-label="رنگ متن"></label>
</div>
<div class="article-rich-canvas" data-rich-editor contenteditable="true" role="textbox" aria-multiline="true" aria-label="متن مقاله"><?= $articleEditorHtml ?></div>
<textarea class="article-html-source" data-html-source hidden aria-label="کد HTML مقاله"><?= cms_escape($articleEditorHtml) ?></textarea>
<input type="hidden" name="source_json" value="<?= cms_escape($sourceText) ?>">
</section>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/article-editor.js?rev=article-mode-switch-12-20261222')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/page-slug.js?v=page-slug-auto-persist-4-20261224')) ?>" defer></script>

<?php endif; ?>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/seo-audit.js?v=editor-audit-21-20261228')) ?>" defer></script>

</form>
</section>
</main>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/content-transfer.js?v=metadata-restore-1-20261226')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js?v=2-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/content-save.js?v=content-ajax-live-preview-5-20261224')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/editor-close.js?v=editor-close-1-20261226')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/revision-history.js?v=toolbar-popovers-5-20261226')) ?>" defer></script>
</body>
</html>
