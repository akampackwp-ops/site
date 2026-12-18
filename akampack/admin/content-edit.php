<?php
declare(strict_types=1);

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
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log('content_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}
$idSource = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    ? ($_POST['public_id'] ?? '')
    : ($_GET['id'] ?? '');
$id = $idSource;
if (!is_string($id) || !cms_content_json_id_is_valid($id)) {
    http_response_code(400);
    exit('شناسه محتوا معتبر نیست.');
}
$pdo = cms_auth_db();
$item = cms_content_repository_find($pdo, $id);
if ($item === null) {
    http_response_code(404);
    exit('محتوا پیدا نشد.');
}
$expectedType = $_GET['content_type'] ?? null;
if ($expectedType !== null && (!is_string($expectedType) || $item['content_type'] !== $expectedType)) {
    http_response_code(404);
    exit('محتوا در این بخش پیدا نشد.');
}
if (!in_array($item['status'], ['draft', 'published', 'archived'], true)) {
    http_response_code(409);
    exit('وضعیت این محتوا قابل ویرایش نیست.');
}
$error = '';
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
$viewUrl = $item['status'] === 'published'
    ? CMS_BASE_PATH . '/' . ($item['content_type'] === 'page' ? 'page/' : 'article/') . rawurlencode((string) $item['slug']) . '/'
    : CMS_BASE_PATH . '/admin/content-preview.php?id=' . rawurlencode($id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedStatus = $_POST['target_status'] ?? null;
    if (!is_string($postedStatus) || !in_array($postedStatus, ['draft', 'published'], true)) {
        $error = 'وضعیت انتخاب‌شده معتبر نیست.';
    } else {
        $formStatus = $postedStatus;
    }
    $postedHash = $_POST['expected_hash'] ?? null;
    $postedHashValid = is_string($postedHash) && preg_match('/\A[a-f0-9]{64}\z/D', $postedHash) === 1;
    if (!$postedHashValid) {
        $error = 'نسخه محتوای فرم معتبر نیست؛ صفحه را دوباره بارگذاری کنید.';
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
            if ($formStatus === 'published') {
                cms_content_render_document($document);
            }
            $updated = cms_content_repository_update($pdo, (int) $actor['id'], $id, $postedHash, [
                'content_type' => $item['content_type'],
                'title' => $values['title'],
                'slug' => $values['slug'],
                'excerpt' => (string) ($item['excerpt'] ?? ''),
                'seo_keyword' => $values['seo_keyword'],
                'seo_title' => $values['seo_title'],
                'seo_description' => $values['seo_description'],
            ], $document, $formStatus, $publishedAtUtc);
            $event = $formStatus === 'published'
                ? ($item['status'] === 'published' ? 'content_published_updated' : 'content_published')
                : ($item['status'] === 'published' ? 'content_status_changed_to_draft' : 'content_draft_updated');
            cms_security_audit_log($event, (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
            cms_content_admin_flash_set($_SESSION, $formStatus === 'published' && $item['status'] !== 'published' ? 'published' : 'updated');
            header('Location: ' . CMS_BASE_PATH . '/admin/content-edit.php?id=' . rawurlencode($id), true, 303);
            exit;
        } catch (JsonException|InvalidArgumentException $exception) {
            $error = 'اطلاعات محتوا معتبر نیست؛ ساختار JSON و فیلدها را بررسی کنید.';
        } catch (Throwable $exception) {
            error_log('CMS content update failed: ' . $exception->getCode());
            $error = 'ذخیره انجام نشد؛ ممکن است نسخه تغییر کرده یا نشانی تکراری باشد. برای جلوگیری از بازنویسی نسخه جدید، صفحه را دوباره بارگذاری کنید.';
        }
    }
    if (isset($updated) && is_array($updated) && is_string($updated['source_hash'] ?? null)) {
        $expectedHash = $updated['source_hash'];
    } elseif ($postedHashValid) {
        $expectedHash = $postedHash;
    }
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $item['content_type'] === 'page' ? 'ویرایش برگه' : 'ویرایش مقاله' ?></title>
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/admin-common.css') ?>">
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/content.css?v=page-editor-featured-1') ?>">
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/builder.css?v=builder-polish-1') ?>">
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/assets/content-renderer.css?v=video-3') ?>">

</head>
<body class="<?= $item['content_type'] === 'page' ? 'page-editor' : 'article-editor' ?>">
<main>
<header class="editor-header"><h1><?= $item['content_type'] === 'page' ? 'ویرایش برگه' : 'ویرایش مقاله' ?></h1><div class="content-actions"><a class="back" href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . ($item['content_type'] === 'page' ? 'pages.php' : 'articles.php')) ?>">بازگشت</a></div></header>
<?php if ($error !== ''): ?><div class="notice" id="form-error" role="alert" aria-live="assertive"><?= cms_escape($error) ?></div><?php endif; ?>
<section class="panel<?= $item['content_type'] === 'page' ? ' page-editor-panel' : '' ?>">

<form method="post" autocomplete="off"<?= $error !== '' ? ' aria-describedby="form-error"' : '' ?>>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="public_id" value="<?= cms_escape($id) ?>">
<input type="hidden" name="content_type" value="<?= cms_escape((string) $item['content_type']) ?>">
<input type="hidden" name="expected_hash" value="<?= cms_escape($expectedHash) ?>">
<div class="editor-meta">
<div class="editor-sticky-actions"><label class="editor-status">وضعیت <?= $item['content_type'] === 'page' ? 'برگه' : 'مقاله' ?><select name="target_status"><option value="draft"<?= $formStatus === 'draft' ? ' selected' : '' ?>>پیش‌نویس</option><option value="published"<?= $formStatus === 'published' ? ' selected' : '' ?>>منتشرشده</option></select></label><?php if ($item['content_type'] === 'article'): ?><?php if ($item['content_type'] === 'page'): ?><input type="hidden" name="published_at" value="<?= cms_escape($publishedAtLocal) ?>"><div class="page-date-control" data-jalali-picker data-value="<?= cms_escape($publishedAtLocal) ?>"><button class="page-date-trigger" type="button" data-calendar-open aria-haspopup="dialog" aria-expanded="false">ویرایش تاریخ</button><span class="page-date-current" data-current-date><?= cms_escape($publishedAtLocal) ?></span><div class="jalali-calendar" data-calendar hidden role="dialog" aria-modal="false" aria-label="ویرایش تاریخ و ساعت انتشار"><div class="calendar-current"><span>تاریخ و ساعت فعلی برگه</span><strong data-calendar-current><?= cms_escape($publishedAtLocal) ?></strong></div><div class="calendar-heading"><button type="button" data-month-prev aria-label="ماه قبل">‹</button><strong data-month-label></strong><button type="button" data-month-next aria-label="ماه بعد">›</button></div><div class="calendar-weekdays" aria-hidden="true"><span>ش</span><span>ی</span><span>د</span><span>س</span><span>چ</span><span>پ</span><span>ج</span></div><div class="calendar-days" data-calendar-days></div><label class="calendar-time">ساعت انتشار<input type="time" data-calendar-time value="12:00" dir="ltr"></label><div class="calendar-actions"><button type="button" data-calendar-cancel>انصراف</button><button type="button" data-calendar-apply>ثبت تاریخ</button></div></div></div><?php else: ?><label class="editor-publication-date">تاریخ و ساعت انتشار (شمسی)<input type="text" name="published_at" maxlength="40" inputmode="numeric" dir="ltr" autocomplete="off" placeholder="۱۴۰۵/۰۹/۲۶ ۱۶:۳۰" value="<?= cms_escape($publishedAtLocal) ?>" required></label><?php endif; ?><?php endif; ?><button class="primary" type="submit">ذخیره تغییرات</button><a class="secondary" target="_blank" rel="noopener" href="<?= cms_escape($viewUrl) ?>">مشاهده</a></div>
<div class="form-grid page-fields">
<label class="field"><?= $item['content_type'] === 'page' ? 'عنوان برگه' : 'عنوان مقاله' ?><input name="title" maxlength="360" required value="<?= cms_escape($values['title']) ?>"></label>
<label class="field">نشانی<input name="slug" maxlength="190" autocapitalize="off" spellcheck="false" pattern="[A-Za-z0-9]+(-[A-Za-z0-9]+)*" required dir="ltr" value="<?= cms_escape($values['slug']) ?>"></label>
</div>
<section class="seo-fields" aria-label="تنظیمات سئو">
<h2>سئو</h2>
<label class="field">کلمه کلیدی<input name="seo_keyword" maxlength="255" value="<?= cms_escape($values['seo_keyword']) ?>"></label>
<label class="field">عنوان سئو<input name="seo_title" maxlength="360" value="<?= cms_escape($values['seo_title']) ?>"></label>
<label class="field">توضیح سئو<textarea name="seo_description" maxlength="500"><?= cms_escape($values['seo_description']) ?></textarea></label>
</section>
<?php if ($item['content_type'] === 'page'): ?>
<section class="featured-image-field" data-featured-image aria-label="تصویر شاخص">
<div class="featured-image-copy"><strong>تصویر شاخص</strong><span>تصویری که برای معرفی برگه و اشتراک‌گذاری آن استفاده می‌شود.</span></div>
<div class="featured-image-preview" data-featured-image-preview><span>هنوز تصویری انتخاب نشده است.</span></div>
<div class="featured-image-actions"><button type="button" class="secondary" data-featured-image-choose>انتخاب تصویر</button><button type="button" class="secondary" data-featured-image-remove hidden>حذف تصویر</button></div>
</section>
<?php endif; ?>
</div>
<section class="builder" data-content-builder data-preview-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-preview.php') ?>" data-media-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/media-picker.php') ?>" data-section-library-url="<?= cms_escape(CMS_BASE_PATH . '/admin/section-library.php') ?>" data-icon-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/icon-picker.php') ?>" data-theme-base="<?= cms_escape((CMS_BASE_PATH === '' ? '/theme/' : rtrim(dirname(CMS_BASE_PATH), '/') . '/theme/')) ?>" data-cms-base="<?= cms_escape(CMS_BASE_PATH) ?>" aria-label="صفحه‌ساز">
<div class="builder-mode-switch" role="group" aria-label="حالت ویرایش"><button type="button" data-mode-visual aria-pressed="true">دیداری</button><button type="button" data-mode-code aria-pressed="false">کد HTML</button></div><label class="field builder-html-label" hidden>کد کامل HTML صفحه<textarea data-html-source class="builder-html-source" dir="ltr" spellcheck="false" autocapitalize="off" placeholder="کل HTML صفحه را اینجا قرار دهید…"></textarea></label>
<p class="builder-status" data-builder-status role="status" aria-live="polite">روی متن پیش‌نمایش کلیک کنید تا همان‌جا ویرایش شود. برای تصویر روی جایگاه آن کلیک کنید.</p>
<details class="builder-structure"><summary>ساختار صفحه</summary><ol class="builder-outline" data-builder-outline aria-label="فهرست سکشن‌های صفحه"></ol></details>
<div class="builder-canvas" data-builder-canvas></div>
<textarea class="json-source" name="source_json" hidden spellcheck="false" autocapitalize="off"><?= cms_escape($sourceText) ?></textarea>


</section>
<script src="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/jalali-picker.js?v=1') ?>" defer></script>
<script src="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/builder.js?v=page-editor-featured-1') ?>" defer></script>

</form>
</section>
</main>
</body>
</html>
