<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_admin.php';
require_once dirname(__DIR__) . '/app/content_renderer.php';
require_once dirname(__DIR__) . '/app/assets.php';

cms_admin_security_headers();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet');
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');
header('Vary: Cookie');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$actor = cms_require_permission('content.manage');
$allowedQueryKeys = $method === 'POST' ? [] : ['id'];
if (array_diff(array_keys($_GET), $allowedQueryKeys) !== []) {
    http_response_code(400);
    exit('پارامترهای نشانی پیش‌نمایش معتبر نیستند.');
}
foreach ($_GET as $queryValue) {
    if (!is_string($queryValue)) {
        http_response_code(400);
        exit('مقدار پارامتر نشانی پیش‌نمایش معتبر نیست.');
    }
}
header("Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' https: data:; media-src 'self' https:; font-src 'self'; connect-src 'self'");

$item = null;
$id = null;
$title = '';
$description = '';
$seoTitle = '';
$seoDescription = '';
$type = 'page';

if ($method === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    foreach ($_POST as $postValue) {
        if (!is_string($postValue)) {
            http_response_code(400);
            exit('مقادیر فیلدهای پیش‌نمایش باید متنی باشند.');
        }
    }
    if (($_POST['preview_fragment'] ?? null) === '1') {
        $fragmentKeys = ['csrf', 'preview_fragment', 'content_type', 'source_json'];
        if (array_diff(array_keys($_POST), $fragmentKeys) !== []) {
            http_response_code(400);
            exit('فیلدهای درخواست پیش‌نمایش معتبر نیستند.');
        }
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
            http_response_code(400);
            exit('درخواست پیش‌نمایش معتبر نیست.');
        }
        $fragmentType = $_POST['content_type'] ?? null;
        $fragmentSource = $_POST['source_json'] ?? null;
        if (!is_string($fragmentType) || !in_array($fragmentType, ['page', 'article'], true)
            || !is_string($fragmentSource) || strlen($fragmentSource) > 5242880) {
            http_response_code(422);
            exit('اطلاعات پیش‌نمایش معتبر نیست.');
        }
        try {
            $fragmentDocument = cms_content_admin_decode_source($fragmentSource);
            $fragmentHtml = cms_content_render_document($fragmentDocument);
            $fragmentHtml = cms_public_html_rebase_legacy_paths($fragmentHtml);
        } catch (LengthException $exception) {
            http_response_code(413);
            exit('حجم خروجی پیش‌نمایش بیش از حد مجاز است.');
        } catch (Throwable $exception) {
            http_response_code(422);
            exit('ساختار محتوای پیش‌نمایش معتبر نیست.');
        }
        header('Content-Type: text/html; charset=utf-8');
        header('X-CMS-Preview-Fragment: 1');
        echo $fragmentHtml;
        exit;
    }
    $allowedPreviewFields = [
        'csrf', 'content_type', 'source_json', 'title', 'slug', 'excerpt',
        'seo_keyword', 'seo_title', 'seo_description', 'public_id', 'expected_hash',
        'target_status', 'published_at',
    ];
    if (array_diff(array_keys($_POST), $allowedPreviewFields) !== []) {
        http_response_code(400);
        exit('فیلدهای درخواست پیش‌نمایش معتبر نیستند.');
    }
    $type = $_POST['content_type'] ?? 'page';
    $sourceText = $_POST['source_json'] ?? null;
    $metadataInput = [];
    foreach (['title', 'slug', 'excerpt', 'seo_title', 'seo_description'] as $field) {
        $value = $_POST[$field] ?? '';
        if (!is_string($value)) {
            http_response_code(422);
            exit('اطلاعات پیش‌نمایش معتبر نیست.');
        }
        $metadataInput[$field] = $value;
    }
    if (!is_string($type) || !in_array($type, ['page', 'article'], true)
        || !is_string($sourceText) || strlen($sourceText) > 5242880) {
        http_response_code(422);
        exit('اطلاعات پیش‌نمایش معتبر نیست.');
    }
    try {
        $metadata = cms_content_metadata_validate([
            'content_type' => $type,
            'title' => $metadataInput['title'],
            'slug' => $metadataInput['slug'],
            'excerpt' => $metadataInput['excerpt'],
            'seo_title' => $metadataInput['seo_title'],
            'seo_description' => $metadataInput['seo_description'],
        ]);
    } catch (InvalidArgumentException $exception) {
        http_response_code(422);
        exit('عنوان، نشانی یا اطلاعات سئوی پیش‌نمایش معتبر نیست.');
    }
    $title = $metadata['title'];
    $description = (string) ($metadata['excerpt'] ?? '');
    $seoTitle = (string) ($metadata['seo_title'] ?? $title);
    $seoDescription = (string) ($metadata['seo_description'] ?? $description);

    $idSource = $_POST['public_id'] ?? '';
    if ($idSource !== '') {
        if (!is_string($idSource) || !cms_content_json_id_is_valid($idSource)) {
            http_response_code(400);
            exit('شناسه محتوا معتبر نیست.');
        }
        $id = $idSource;
        try {
            $item = cms_content_repository_find(cms_auth_db(), $id);
        } catch (Throwable $exception) {
            error_log('CMS private preview source verification failed.');
            http_response_code(503);
            exit('نسخه محتوای ذخیره‌شده قابل تأیید نیست.');
        }
        $postedHash = $_POST['expected_hash'] ?? null;
        if ($item === null || $item['status'] !== 'draft' || $item['content_type'] !== $type
            || !is_string($postedHash) || !hash_equals((string) $item['source_hash'], $postedHash)) {
            http_response_code(409);
            exit('نسخه محتوا تغییر کرده است؛ صفحه ویرایش را دوباره بارگذاری کنید.');
        }
    }

    try {
        $document = cms_content_admin_decode_source($sourceText);
        $document['title'] = $title;
        $body = cms_content_render_document($document);
        $body = cms_public_html_rebase_legacy_paths($body);
    } catch (LengthException $exception) {
        http_response_code(413);
        exit('حجم خروجی پیش‌نمایش بیش از حد مجاز است.');
    } catch (Throwable $exception) {
        http_response_code(422);
        exit('ساختار محتوای پیش‌نمایش معتبر نیست.');
    }
} else {
    $idSource = $_GET['id'] ?? null;
    if (!is_string($idSource) || !cms_content_json_id_is_valid($idSource)) {
        http_response_code(400);
        exit('شناسه محتوا معتبر نیست.');
    }
    $id = $idSource;
    try {
        $item = cms_content_repository_find(cms_auth_db(), $id);
    } catch (Throwable $exception) {
        error_log('CMS private preview source verification failed.');
        http_response_code(503);
        exit('پیش‌نمایش در دسترس نیست؛ منبع محتوا قابل تأیید نیست.');
    }
    if ($item === null || !in_array($item['status'], ['draft', 'archived'], true)) {
        http_response_code(404);
        exit('محتوا برای پیش‌نمایش پیدا نشد.');
    }
    $type = (string) $item['content_type'];
    $title = (string) $item['title'];
    $description = (string) ($item['excerpt'] ?? '');
    $seoTitle = (string) ($item['seo_title'] ?? $title);
    $seoDescription = (string) ($item['seo_description'] ?? $description);
    try {
        $body = cms_content_render_document($item['source_document']['content']);
        $body = cms_public_html_rebase_legacy_paths($body);
    } catch (LengthException $exception) {
        http_response_code(413);
        exit('حجم خروجی پیش‌نمایش بیش از حد مجاز است.');
    } catch (Throwable $exception) {
        error_log('CMS private preview rendering failed.');
        http_response_code(422);
        exit('ساختار محتوای پیش‌نویس برای نمایش معتبر نیست.');
    }
}

$backUrl = $id !== null
    ? CMS_BASE_PATH . '/admin/' . ($type === 'page' ? 'page-edit.php' : 'article-edit.php') . '?id=' . rawurlencode($id)
    : CMS_BASE_PATH . '/admin/' . ($type === 'page' ? 'page-create.php' : 'article-create.php');
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= cms_escape($seoTitle !== '' ? $seoTitle : $title) ?> — پیش‌نمایش خصوصی</title>
<?php if ($seoDescription !== ''): ?><meta name="description" content="<?= cms_escape($seoDescription) ?>"><?php endif; ?>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/style.css?v=background-picker-2')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/rtl.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/content-renderer.css?v=video-3')) ?>">
</head><body class="content-preview">
<div class="content-preview__notice">این پیش‌نمایش خصوصی است؛ تغییرات فرم هنوز ذخیره یا منتشر نشده‌اند.
<a href="<?= cms_escape($backUrl) ?>">بازگشت به ویرایش</a></div>
<main><?= $body ?></main><script src="<?= cms_escape(cms_asset_url('/assets/script.js')) ?>" defer></script></body></html>
