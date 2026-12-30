<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/ui.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/content_renderer.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';
require_once dirname(__DIR__) . '/app/menu_repository.php';
require_once dirname(__DIR__) . '/app/content_revisions.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('menus.manage');
$pdo = cms_auth_db();
$initialConfig = require dirname(__DIR__) . '/config.php';
$initialSiteName = is_array($initialConfig) && is_string($initialConfig['site_name'] ?? null)
    ? $initialConfig['site_name'] : 'وب‌سایت شما';
$error = '';
$success = '';
$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$footerHtml = '';
$footerMenuSlug = '';
$footerAppearanceReady = cms_settings_repository_navigation_appearance_ready($pdo);
$settingsQuery = $footerAppearanceReady
    ? 'SELECT footer_html, footer_menu_slug FROM site_settings WHERE id = 1'
    : 'SELECT footer_html FROM site_settings WHERE id = 1';
$settingsLoad = $pdo->query($settingsQuery)->fetch(PDO::FETCH_ASSOC);
if (is_array($settingsLoad)) {
    $footerHtml = is_string($settingsLoad['footer_html'] ?? null) ? $settingsLoad['footer_html'] : '';
    $footerMenuSlug = is_string($settingsLoad['footer_menu_slug'] ?? null) ? $settingsLoad['footer_menu_slug'] : '';
}
$footerMenus = cms_menu_repository_list_published($pdo);
$buildFooterMenuPreview = static function (string $slug) use ($pdo): string {
    if ($slug === '') return '';
    $menu = cms_menu_repository_find_published_by_slug($pdo, $slug);
    if (!is_array($menu)) return '';
    $custom = is_string($menu['custom_html'] ?? null) ? trim($menu['custom_html']) : '';
    if ($custom !== '') return cms_content_render_sanitize_html($custom, true);
    $itemsByParent = [];
    foreach (is_array($menu['items'] ?? null) ? $menu['items'] : [] as $item) {
        if (!is_array($item) || !isset($item['id'], $item['title'], $item['url'])) continue;
        $parent = ($item['parent_id'] ?? null) === null ? 'root' : (string) $item['parent_id'];
        $itemsByParent[$parent][] = $item;
    }
    $renderItems = null;
    $renderItems = static function (string $parent = 'root') use (&$renderItems, $itemsByParent): string {
        $html = '';
        foreach ($itemsByParent[$parent] ?? [] as $item) {
            $href = cms_menu_url_validate($item['url'] ?? '');
            $target = ($item['target'] ?? '') === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
            $children = $renderItems((string) $item['id']);
            $html .= '<li><a href="' . cms_escape($href) . '"' . $target . '>' . cms_escape((string) $item['title']) . '</a>'
                . ($children !== '' ? '<ul>' . $children . '</ul>' : '') . '</li>';
        }
        return $html;
    };
    $itemsHtml = $renderItems();
    return $itemsHtml !== '' ? '<nav class="public-footer-nav"><ul>' . $itemsHtml . '</ul></nav>' : '';
};
$footerMenuPreviewHtml = $buildFooterMenuPreview($footerMenuSlug);
$footerSourceHtml = trim($footerHtml) !== '' ? $footerHtml : '<div></div>';
$footerSourceText = json_encode(['sections' => [['type' => 'html', 'html' => $footerSourceHtml]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('footer_builder_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        if ($isAjax) cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }

    $posted = $_POST['footer_html'] ?? null;
    $postedMenuSlug = $footerAppearanceReady ? ($_POST['footer_menu_slug'] ?? '') : '';
    if (!is_string($postedMenuSlug)) {
        $error = 'منوی انتخاب‌شده برای فوتر معتبر نیست.';
    } elseif (!is_string($posted) || strlen($posted) > 524288) {
        $error = 'کد فوتر باید متن HTML معتبر و حداکثر ۵۱۲ کیلوبایت باشد.';
    } else {
        $footerHtml = $posted;
        try {
            $footerMenuSlug = trim($postedMenuSlug);
            if ($footerMenuSlug !== '') {
                $footerMenuSlug = cms_menu_slug_validate($footerMenuSlug);
                if (cms_menu_repository_find_published_by_slug($pdo, $footerMenuSlug) === null) {
                    throw new InvalidArgumentException('منوی انتخاب‌شده منتشرشده نیست یا وجود ندارد.');
                }
            }
            if (!class_exists(DOMDocument::class)) {
                throw new RuntimeException('PHP DOM extension is not enabled.');
            }
            $clean = cms_content_render_sanitize_html($posted, true);
            if (strlen($clean) > 524288) {
                $error = 'حجم HTML فوتر از حد مجاز بیشتر است.';
            } else {
                $pdo->beginTransaction();
                if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'menus.manage')) {
                    throw new RuntimeException('Footer permission was revoked.');
                }
                cms_media_repository_lock_content_references($pdo, ['next_source' => ['footer_html' => $clean]]);
                if ($footerAppearanceReady) {
                    $save = $pdo->prepare(
                        "INSERT INTO site_settings (id, site_name, site_tagline, language, timezone, footer_html, footer_template_key, footer_menu_slug, updated_by)
                         VALUES (1, :site_name, '', 'fa', 'UTC', :footer_html, 'minimal', :footer_menu_slug, :updated_by)
                         ON DUPLICATE KEY UPDATE footer_html = VALUES(footer_html), footer_menu_slug = VALUES(footer_menu_slug), updated_by = VALUES(updated_by)"
                    );
                } else {
                    $save = $pdo->prepare(
                        "INSERT INTO site_settings (id, site_name, site_tagline, language, timezone, footer_html, updated_by)
                         VALUES (1, :site_name, '', 'fa', 'UTC', :footer_html, :updated_by)
                         ON DUPLICATE KEY UPDATE footer_html = VALUES(footer_html), updated_by = VALUES(updated_by)"
                    );
                }
                $save->execute(['site_name' => $initialSiteName, 'footer_html' => $clean, 'footer_menu_slug' => $footerMenuSlug !== '' ? $footerMenuSlug : null, 'updated_by' => (int) $actor['id']]);
                if (function_exists('cms_multilingual_queue_shared_refresh')) {
                    try {
                        cms_multilingual_queue_shared_refresh($pdo);
                    } catch (Throwable $queueException) {
                        error_log('Multilingual footer refresh queue failed.');
                    }
                }
                $pdo->commit();
                if (function_exists('cms_multilingual_build_shared_chrome')) {
                    try { cms_multilingual_build_shared_chrome($pdo, 'fa', true); } catch (Throwable $syncException) { error_log('Persian footer shared HTML rebuild failed: ' . $syncException->getMessage()); }
                }
                cms_content_revisions_push('footer', 'site', [
                    'html' => is_string($settingsLoad['footer_html'] ?? null) ? $settingsLoad['footer_html'] : '',
                    'footer_menu_slug' => is_string($settingsLoad['footer_menu_slug'] ?? null) ? $settingsLoad['footer_menu_slug'] : '',
                ]);
                $footerHtml = $clean;
                $footerMenuPreviewHtml = $buildFooterMenuPreview($footerMenuSlug);
                cms_security_audit_log('footer_html_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                $success = 'ساختار فوتر ذخیره شد.';
            }
        } catch (InvalidArgumentException $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'HTML فوتر شامل ساختار یا ویژگی غیرمجاز است؛ کد را بررسی کنید.';
        } catch (RuntimeException $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($exception->getMessage() === 'PHP DOM extension is not enabled.') {
                $error = 'افزونه DOM در PHP فعال نیست؛ در php.ini گزینه extension=dom را فعال و Apache را راه‌اندازی مجدد کنید.';
            } else {
                error_log('CMS footer runtime validation failed.');
                $error = 'ذخیره فوتر انجام نشد؛ دوباره تلاش کنید.';
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('CMS footer save failed: ' . $exception->getCode());
            $error = 'ذخیره فوتر انجام نشد؛ دوباره تلاش کنید.';
        }
    }
}
if ($isAjax) {
    if ($error !== '') cms_admin_json_response(false, $error, 422);
    if ($success !== '') cms_admin_json_response(true, 'فوتر ذخیره شد.');
    cms_admin_json_response(false, 'ذخیره فوتر انجام نشد؛ دوباره تلاش کنید.', 500);
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ویرایش فوتر</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/visual-editor-base.css?v=visual-editor-tokens-2-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/page-editor.css?v=editor-close-position-3-20261226')) ?>">

<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/footer-builder.css?v=footer-builder-menu-parity-3-20261223')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/builder.css?v=section-tool-icons-refined-1-20261226')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/page-builder-workspace.css?v=page-builder-workspace-1-20261221')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css?v=4-20261223')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/editor-workspace.css?v=workspace-9-20261223')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/revision-history.css?v=2')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/visual-preview.js?v=shared-preview-22')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/builder.js?v=target-blank-preview-2-20261228')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js?v=2-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/footer-save.js?v=footer-builder-parity-1-20261223')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/content-transfer.js?v=metadata-restore-1-20261226')) ?>" defer></script>
</head>
<body class="page-editor footer-builder-page menu-builder-page">
<header class="page-workbar editor-workbar">
<div class="page-intro"><div class="page-intro-copy"><h1>ویرایش فوتر</h1></div></div>
<div class="page-workbar-tools">
<div class="page-workbar-actions"><button type="button" class="page-tool-icon" data-revision-history data-revision-type="footer" data-revision-url="<?= cms_escape(CMS_BASE_PATH . '/admin/revisions.php') ?>" aria-label="تاریخچه تغییرات" title="تاریخچه تغییرات"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 2.64-6.36L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/></svg></button>
<button type="button" class="page-tool-icon" data-content-transfer data-transfer-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-transfer.php') ?>" data-transfer-type="footer" aria-label="انتقال محتوا" title="انتقال محتوا"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 7h11m-4-4 4 4-4 4"/><path d="M16 17H5m4-4-4 4 4 4"/></svg></button><a class="page-tool-icon editor-close" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>" data-editor-close aria-label="بستن" title="بستن">×</a><button type="submit" form="footer-form" class="primary page-publish" data-save-indicator>بروزرسانی</button></div>
<div class="page-mode" role="group" aria-label="حالت ویرایش"><button type="button" data-mode-visual aria-pressed="true">دیداری</button><button type="button" data-mode-code aria-pressed="false">کد HTML</button></div>
</div>
</header>
<main class="menu-workspace">
<?php if ($error !== ''): ?><div class="notice" role="alert"><?= cms_escape($error) ?></div><?php endif; ?>
<section class="menu-editor">
<form method="post" id="footer-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">

<input type="hidden" name="source_json" value="<?= cms_escape($footerSourceText) ?>" disabled>
<textarea name="footer_html" data-menu-html hidden><?= cms_escape($footerSourceHtml) ?></textarea>
<div class="builder" data-content-builder data-builder-raw-html data-preview-tail="<?= cms_escape($footerMenuPreviewHtml) ?>" data-preview-url="<?= cms_escape(CMS_BASE_PATH . '/admin/content-preview.php') ?>" data-media-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/media-picker.php') ?>" data-icon-picker-url="<?= cms_escape(CMS_BASE_PATH . '/admin/icon-picker.php') ?>" data-theme-base="<?= cms_escape(cms_theme_base_url()) ?>" data-cms-base="<?= cms_escape(CMS_BASE_PATH) ?>" data-cms-version="<?= cms_escape(CMS_VERSION) ?>" aria-label="صفحه‌ساز فوتر">
<label class="builder-html-label" hidden><textarea data-html-source class="builder-html-source" dir="ltr" spellcheck="false" autocapitalize="off" aria-label="ویرایش کد HTML فوتر"><?= cms_escape($footerSourceHtml) ?></textarea></label>
<div class="builder-unified-preview" data-unified-preview-container><iframe data-unified-preview-frame title="پیش‌نمایش یکپارچه فوتر" referrerpolicy="no-referrer" sandbox="allow-same-origin" scrolling="no"></iframe></div>
</div>
</form>
</section>
</main>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/editor-close.js?v=editor-close-1-20261226')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/revision-history.js?v=3')) ?>" defer></script>
</body>
</html>
