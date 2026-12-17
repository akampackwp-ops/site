<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/content_renderer.php';
cms_admin_security_headers();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD'); http_response_code(405); exit('روش درخواست مجاز نیست.');
}
cms_require_permission('content.manage');
header("Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' https: data:; font-src 'self'; connect-src 'self'");
$id = $_GET['id'] ?? null;
if (!is_string($id) || !cms_content_json_id_is_valid($id)) { http_response_code(400); exit('شناسه محتوا معتبر نیست.'); }
try { $item = cms_content_repository_find(cms_auth_db(), $id); }
catch (Throwable $exception) { error_log('CMS private preview source verification failed.'); http_response_code(503); exit('پیش‌نمایش در دسترس نیست؛ منبع محتوا قابل تأیید نیست.'); }
if ($item === null || $item['status'] !== 'draft') { http_response_code(404); exit('پیش‌نویس پیدا نشد.'); }
try { $body = cms_content_render_document($item['source_document']['content']); }
catch (Throwable $exception) { error_log('CMS private preview rendering failed.'); http_response_code(422); exit('ساختار محتوای پیش‌نویس برای نمایش معتبر نیست.'); }
$title = (string) $item['title'];
$description = (string) ($item['excerpt'] ?? '');
?><!doctype html>
<html lang="fa" dir="rtl"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= cms_escape($title) ?> — پیش‌نمایش خصوصی</title>
<?php if ($description !== ''): ?><meta name="description" content="<?= cms_escape($description) ?>"><?php endif; ?>
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/assets/content-renderer.css') ?>">
<style>.preview-notice{position:sticky;inset-block-start:0;z-index:10;padding:10px 16px;background:#fff3d8;color:#654b16;border-bottom:1px solid #e8d8ae;font:13px/1.8 Tahoma,Arial,sans-serif;text-align:center}.preview-notice a{margin-inline-start:12px;color:inherit}body{margin:0;font-family:Tahoma,Arial,sans-serif}</style>
</head><body>
<div class="preview-notice">این پیش‌نمایش خصوصی است و محتوا هنوز منتشر نشده است.
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/' . ($item['content_type'] === 'page' ? 'page-edit.php' : 'article-edit.php') . '?id=' . rawurlencode($id)) ?>">بازگشت به ویرایش</a></div>
<main><?= $body ?></main></body></html>
