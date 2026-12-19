<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';

cms_admin_security_headers();
$actor = cms_require_permission('settings.manage');
$moduleState = cms_module_state_read();
if (($moduleState['modules']['multilingual']['status'] ?? null) !== 'active') {
    http_response_code(404);
    exit('ماژول چندزبانه فعال نیست.');
}
require_once dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php';
$orderSyncError = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    try {
        $githubRepository = cms_github_repository_settings();
        if ($githubRepository['repository'] !== '' && !empty(cms_github_connection_status()['connected'])) {
            cms_order_chatgpt_import_multilingual();
        }
    } catch (Throwable $syncError) {
        error_log('Multilingual automatic order import failed: ' . get_class($syncError));
        $orderSyncError = 'بررسی خودکار تحویل ترجمه انجام نشد؛ صفحه گیت‌هاب را بررسی کنید.';
    }
}
$pdo = cms_auth_db();
$languages = cms_multilingual_languages($pdo);
$targets = array_values(array_filter($languages, static fn (array $row): bool => !(bool) $row['is_source']));
$enabledTargets = array_values(array_filter($targets, static fn (array $row): bool => (bool) $row['is_enabled']));
$pendingChanges = (int) $pdo->query(
    "SELECT COUNT(*)
     FROM content_items c
     INNER JOIN mod_multilingual_languages l ON l.is_enabled = 1 AND l.is_source = 0
     LEFT JOIN mod_multilingual_entries e
       ON e.source_content_id = c.public_id AND e.locale = l.locale
     WHERE c.status = 'published'
       AND (e.id IS NULL OR e.source_hash IS NULL OR e.source_hash <> c.source_hash
            OR e.status <> 'published' OR e.equivalence_verified <> 1)"
)->fetchColumn();
$sharedChanged = false;
$sharedSources = cms_multilingual_shared_sources($pdo);
$sharedLookup = $pdo->prepare(
    "SELECT source_hash FROM mod_multilingual_shared
     WHERE locale = :locale AND component_key = :component_key AND status = 'approved' LIMIT 1"
);
foreach ($enabledTargets as $language) {
    foreach ($sharedSources as $shared) {
        $sharedLookup->execute(['locale' => $language['locale'], 'component_key' => $shared['key']]);
        $storedHash = $sharedLookup->fetchColumn();
        if (!is_string($storedHash) || !hash_equals(hash('sha256', $shared['source']), $storedHash)) {
            $sharedChanged = true;
            break;
        }
    }
    if ($sharedChanged) break;
}
if ($sharedChanged) $pendingChanges++;
$notice = $orderSyncError;
foreach ([
    'imported' => 'بسته ترجمه وارد شد و خروجی‌های زبان مقصد به‌روزرسانی شدند.',
    'language_saved' => 'تنظیم زبان ذخیره شد.',
    'language_deleted' => 'زبان و اطلاعات و خروجی‌های مربوط به آن حذف شد.',
] as $key => $message) {
    if (isset($_GET[$key])) { $notice = $message; break; }
}
if (isset($_GET['orders_created']) || isset($_GET['orders_failed'])) {
    $created = max(0, (int) ($_GET['orders_created'] ?? 0));
    $failed = max(0, (int) ($_GET['orders_failed'] ?? 0));
    $notice = $created . ' سفارش ترجمه در صف مرکزی ChatGPT ثبت شد.' . ($failed > 0 ? ' تعداد سفارش‌های ناموفق: ' . $failed . '؛ جزئیات را در گزارش خطای سرور بررسی کنید.' : '');
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>زبان‌ها و ترجمه‌ها</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin.css')) ?>">
<style>
.translation-card{background:#fff;border:1px solid #dfe6eb;border-radius:12px;padding:20px;margin:18px 0}
.translation-card h2{margin-top:0;font-size:18px}
.translation-card p,.hint{color:#62727d;line-height:1.8}
.translation-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:14px}
.translation-form{display:grid;gap:12px}
.translation-form label{display:grid;gap:6px;font-size:13px}
.translation-form input,.translation-form select{width:100%;min-height:40px;padding:8px 10px;border:1px solid #cbd6de;border-radius:7px;font:inherit;background:#fff}
.translation-form button,.translation-action,.translation-main-button{border:0;border-radius:8px;padding:12px 18px;background:#24475c;color:#fff;font:inherit;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center}
.translation-form button.secondary{background:#eaf0f4;color:#24475c}
.translation-form button.danger{background:#8c3434;color:#fff}
.translation-inline{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.translation-status{display:inline-flex;align-items:center;gap:8px;padding:12px 15px;border-radius:9px;background:#f1f5f7;color:#24475c;font-weight:600}
.translation-status.pending{background:#fff5e5;color:#79510c}
.translation-notice{padding:12px 15px;background:#edf7f0;border:1px solid #c8e5d0;border-radius:8px;margin:14px 0;color:#235a36}
.language-tile{border:1px solid #e3e9ed;border-radius:9px;padding:14px}
.language-tile p{margin:6px 0 12px}
dialog.translation-dialog{width:min(640px,calc(100% - 28px));border:0;border-radius:14px;padding:24px;box-shadow:0 18px 70px #152b3b33}
dialog.translation-dialog::backdrop{background:#10233188}
.dialog-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px}
.dialog-head h2{margin:0}
.dialog-close{border:0;background:#eef2f4;border-radius:50%;width:36px;height:36px;font-size:20px;cursor:pointer}
.translation-actions{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.translation-actions form{margin:0}
.translation-actions button{width:100%;min-height:58px;font-size:15px}
@media(max-width:600px){.translation-actions{grid-template-columns:1fr}}
</style>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'translations'; $adminTitle = 'زبان‌ها و ترجمه‌ها'; require __DIR__ . '/layout-start.php'; ?>
<main>
<div class="heading"><div><p class="eyebrow">ماژول چندزبانه</p><h1>مدیریت زبان‌ها و ترجمه‌ها</h1><p class="subtitle">زبان‌های موردنیاز را یک‌بار فعال کن؛ سپس همه تغییرات محتوا و اجزای مشترک از طریق یک بسته مدیریت می‌شوند.</p></div></div>
<?php if ($notice !== ''): ?><div class="translation-notice" role="status"><?= cms_escape($notice) ?></div><?php endif; ?>

<section class="translation-card">
<div class="dialog-head"><h2>زبان‌های سایت</h2><button class="translation-action" type="button" data-open-language>افزودن زبان جدید</button></div>
<p>فارسی زبان مبدأ است. زبان مقصد را فعال یا غیرفعال کن؛ غیرفعال‌سازی اطلاعات ترجمه و فایل‌های ساخته‌شده را حذف نمی‌کند.</p>
<div class="translation-grid">
<?php foreach ($languages as $language): ?>
<div class="language-tile">
<strong><?= cms_escape($language['native_name']) ?></strong>
<p dir="ltr"><?= cms_escape($language['locale'] . ' · ' . $language['english_name']) ?></p>
<p dir="ltr">مسیر عمومی: <?= (string) ($language['url_prefix'] ?? '') !== '' ? '/' . cms_escape((string) $language['url_prefix']) . '/' : '/' ?></p>
<?php if ((bool) $language['is_source']): ?>
<span class="hint">زبان اصلی · همیشه فعال</span>
<form class="translation-form" method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-language.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="operation" value="source-robots">
<label>تنظیم robots<select name="robots">
<option value="index,follow" <?= $language['robots'] === 'index,follow' ? 'selected' : '' ?>>Index, Follow</option>
<option value="index,nofollow" <?= $language['robots'] === 'index,nofollow' ? 'selected' : '' ?>>Index, Nofollow</option>
<option value="noindex,follow" <?= $language['robots'] === 'noindex,follow' ? 'selected' : '' ?>>Noindex, Follow</option>
<option value="noindex,nofollow" <?= $language['robots'] === 'noindex,nofollow' ? 'selected' : '' ?>>Noindex, Nofollow</option>
</select></label>
<button type="submit">ذخیره تنظیم robots</button>
</form>
<?php else: ?>
<form class="translation-form" method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-language.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="locale" value="<?= cms_escape($language['locale']) ?>">
<label>پیشوند URL<input name="url_prefix" value="<?= cms_escape((string) $language['url_prefix']) ?>" pattern="[a-z0-9]+(-[a-z0-9]+)*" maxlength="35" required dir="ltr"></label>
<label>نام بومی<input name="native_name" value="<?= cms_escape($language['native_name']) ?>" maxlength="100" required></label>
<label>نام انگلیسی<input name="english_name" value="<?= cms_escape($language['english_name']) ?>" maxlength="100" required></label>
<label>جهت نوشتار<select name="direction"><option value="ltr" <?= $language['direction'] === 'ltr' ? 'selected' : '' ?>>چپ به راست</option><option value="rtl" <?= $language['direction'] === 'rtl' ? 'selected' : '' ?>>راست به چپ</option></select></label>
<label>تنظیم robots<select name="robots">
<option value="index,follow" <?= $language['robots'] === 'index,follow' ? 'selected' : '' ?>>Index, Follow</option>
<option value="index,nofollow" <?= $language['robots'] === 'index,nofollow' ? 'selected' : '' ?>>Index, Nofollow</option>
<option value="noindex,follow" <?= $language['robots'] === 'noindex,follow' ? 'selected' : '' ?>>Noindex, Follow</option>
<option value="noindex,nofollow" <?= $language['robots'] === 'noindex,nofollow' ? 'selected' : '' ?>>Noindex, Nofollow</option>
</select></label>
<input type="hidden" name="enabled" value="<?= $language['is_enabled'] ? '1' : '0' ?>">
<button type="submit" name="operation" value="save">ذخیره تنظیمات</button>
<button class="secondary" type="submit" name="operation" value="toggle"><?= $language['is_enabled'] ? 'غیرفعال‌سازی' : 'فعال‌سازی' ?></button>
</form>
<form class="translation-form" method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-language-delete.php') ?>" data-confirm-delete-language>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="locale" value="<?= cms_escape($language['locale']) ?>">
<input type="hidden" name="confirm" value="1">
<button class="danger" type="submit">حذف زبان و ترجمه‌ها</button>
</form>
<?php endif; ?>
</div>
<?php endforeach; ?>
</div>
</section>

<section class="translation-card">
<h2>بسته ترجمه</h2>
<p>بسته به‌صورت خودکار فقط صفحه‌ها و مقاله‌های تغییرکرده را به‌همراه تغییرات منو، فوتر و عبارت‌های مشترک جمع‌آوری می‌کند. لازم نیست محتوا یا زبان را جداگانه انتخاب کنی.</p>
<p class="translation-status <?= $pendingChanges > 0 ? 'pending' : '' ?>" role="status">
<?php if ($pendingChanges > 0): ?><?= (int) $pendingChanges ?> تغییر در انتظار دریافت<?php else: ?>در حال حاضر تغییری ثبت نشده<?php endif; ?>
</p>
<div class="translation-actions">
<div class="translation-inline">
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-order.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<button class="translation-main-button" type="submit" <?= $pendingChanges < 1 ? 'disabled' : '' ?>>ارسال تغییرات ترجمه برای ChatGPT</button>
</form>
<a class="translation-action" href="<?= cms_escape(CMS_BASE_PATH . '/admin/github.php') ?>">پیگیری سفارش‌ها در گیت‌هاب</a>
<form method="get" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-export.php') ?>">
<button class="translation-main-button" type="submit">دریافت بسته ترجمه</button>
</form>
<form method="get" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-export.php') ?>">
<input type="hidden" name="mode" value="ai">
<button class="translation-main-button" type="submit">دریافت AI</button>
</form>
</div>
<form method="post" enctype="multipart/form-data" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-import.php') ?>" class="translation-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<label>آپلود بسته ترجمه<input type="file" name="package" accept=".json,application/json" required></label>
<button class="translation-main-button" type="submit">ورود بسته ترجمه</button>
</form>
</div>
<p class="hint">با ارسال برای ChatGPT، بسته تغییرات به بخش‌های کوچک و قابل پردازش تقسیم می‌شود. پس از تحویل هر بخش، سایت آن را اعتبارسنجی و به‌صورت خودکار وارد می‌کند؛ HTML زبان‌های مقصد و اجزای مشترک بازسازی می‌شوند. پیگیری همه سفارش‌ها در صفحه گیت‌هاب انجام می‌شود.</p>
</section>
</main>

<dialog class="translation-dialog" data-language-dialog>
<div class="dialog-head"><h2>افزودن زبان جدید</h2><button class="dialog-close" type="button" data-close-language aria-label="بستن">×</button></div>
<form class="translation-form" method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-language.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<label>کد زبان (Locale)<input name="locale" placeholder="de یا de-DE" pattern="[a-z]{2,3}(-[A-Z][a-z]{3})?(-([A-Z]{2}|[0-9]{3}))?" required dir="ltr"></label>
<label>پیشوند مستقل URL<input name="url_prefix" placeholder="de" pattern="[a-z0-9]+(-[a-z0-9]+)*" maxlength="35" required dir="ltr"><small>مثلاً کد زبان de-DE و مسیر عمومی de قابل انتخاب است.</small></label>
<label>نام بومی زبان<input name="native_name" maxlength="100" required></label>
<label>نام انگلیسی<input name="english_name" maxlength="100" required></label>
<label>جهت نوشتار<select name="direction"><option value="ltr">چپ به راست</option><option value="rtl">راست به چپ</option></select></label>
<input type="hidden" name="enabled" value="1">
<div class="translation-inline"><button type="submit">افزودن و فعال‌سازی زبان</button><button class="secondary" type="button" data-close-language>انصراف</button></div>
</form>
</dialog>
<?php require __DIR__ . '/layout-end.php'; ?>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/translations.js')) ?>" defer></script>
</body>
</html>
