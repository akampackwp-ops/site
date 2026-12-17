<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/module_manager.php';

cms_admin_security_headers();
cms_require_permission('settings.manage');
$moduleState = cms_module_state_read();
if (($moduleState['multilingual']['status'] ?? null) !== 'active') {
    http_response_code(404);
    exit('ماژول چندزبانه فعال نیست.');
}
$pdo = cms_auth_db();
$articles = cms_content_repository_list($pdo, 'article', 100, 0, '', 'all');
$pages = cms_content_repository_list($pdo, 'page', 100, 0, '', 'all');
$languages = $pdo->query(
    'SELECT locale, native_name, english_name, direction, is_source, is_enabled
     FROM mod_multilingual_languages ORDER BY is_source DESC, native_name'
)->fetchAll(PDO::FETCH_ASSOC);
$entries = $pdo->query(
    "SELECT e.source_content_id, e.locale, e.content_type, e.title, e.slug, e.status,
            e.source_hash, e.published_at, c.title AS source_title, c.source_hash AS current_source_hash
     FROM mod_multilingual_entries e
     LEFT JOIN content_items c ON c.public_id = e.source_content_id
     ORDER BY e.updated_at DESC LIMIT 100"
)->fetchAll(PDO::FETCH_ASSOC);
$queueCounts = $pdo->query(
    "SELECT status, COUNT(*) AS total FROM mod_multilingual_build_queue
     WHERE status IN ('pending','processing','failed') GROUP BY status"
)->fetchAll(PDO::FETCH_KEY_PAIR);
$enabledTargets = array_values(array_filter($languages, static fn (array $row): bool => !(bool) $row['is_source'] && (bool) $row['is_enabled']));
$sharedSources = cms_multilingual_shared_sources($pdo);
$sharedStale = [];
$sharedLookup = $pdo->prepare(
    "SELECT source_hash FROM mod_multilingual_shared
     WHERE locale = :locale AND component_key = :component_key AND status = 'approved' LIMIT 1"
);
foreach ($enabledTargets as $language) {
    $sharedStale[$language['locale']] = 0;
    foreach ($sharedSources as $shared) {
        $sharedLookup->execute(['locale' => $language['locale'], 'component_key' => $shared['key']]);
        $storedHash = $sharedLookup->fetchColumn();
        if (!is_string($storedHash) || !hash_equals(hash('sha256', $shared['source']), $storedHash)) {
            $sharedStale[$language['locale']]++;
        }
    }
}
$notice = '';
foreach ([
    'imported' => 'فایل ترجمه وارد شد و HTML زبان مقصد برای بازبینی آماده است.',
    'shared_imported' => 'ترجمه اجزای مشترک ذخیره شد؛ صفحات وابسته در صف بازسازی قرار گرفتند.',
    'language_saved' => 'تنظیم زبان ذخیره شد.',
    'published' => 'نسخه HTML زبان مقصد منتشر شد.',
    'queued' => 'بررسی و بازسازی در صف قرار گرفت.',
] as $key => $message) {
    if (isset($_GET[$key])) { $notice = $message; break; }
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>زبان‌ها و ترجمه‌ها</title>
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/admin.css') ?>">
<style>
.translation-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px}
.translation-card{background:#fff;border:1px solid #dfe6eb;border-radius:12px;padding:20px;margin:18px 0}
.translation-card h2{margin-top:0;font-size:18px}
.translation-card p,.hint{color:#62727d;line-height:1.8}
.translation-form{display:grid;gap:12px}
.translation-form label{display:grid;gap:6px;font-size:13px}
.translation-form input,.translation-form select{width:100%;min-height:40px;padding:8px 10px;border:1px solid #cbd6de;border-radius:7px;font:inherit;background:#fff}
.translation-form button,.translation-action{border:0;border-radius:7px;padding:10px 15px;background:#24475c;color:#fff;font:inherit;cursor:pointer;text-decoration:none;display:inline-block}
.translation-form button.secondary{background:#eaf0f4;color:#24475c}
.translation-list{width:100%;border-collapse:collapse}
.translation-list th,.translation-list td{padding:10px;border-bottom:1px solid #e6ebef;text-align:right;vertical-align:middle}
.translation-list th{font-size:12px;color:#62727d}
.translation-list td{font-size:13px}
.translation-inline{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.translation-notice{padding:12px 15px;background:#edf7f0;border:1px solid #c8e5d0;border-radius:8px;margin:14px 0;color:#235a36}
.translation-status{display:inline-block;padding:3px 8px;border-radius:20px;background:#edf1f4;font-size:12px}
@media(max-width:700px){.translation-list{display:block;overflow-x:auto;white-space:nowrap}}
</style>
</head>
<body>
<div class="layout">
<aside class="sidebar">
<div class="brand">مدیریت سامانه<small>پنل مدیریت</small></div>
<nav class="nav">
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">نمای کلی</a>
<a class="active" href="<?= cms_escape(CMS_BASE_PATH . '/admin/translations.php') ?>">زبان‌ها و ترجمه‌ها</a>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/modules.php') ?>">ماژول‌ها</a>
</nav>
</aside>
<div class="main">
<header class="topbar"><strong>زبان‌ها و ترجمه‌ها</strong><a href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">بازگشت به داشبورد</a></header>
<main class="content">
<div class="heading"><div><p class="eyebrow">ماژول چندزبانه</p><h1>مدیریت زبان‌ها و ترجمه‌ها</h1><p class="subtitle">زبان‌ها را یک‌بار فعال کنید؛ برای هر محتوا بسته ترجمه مستقل ساخته می‌شود و خروجی هر زبان HTML خواهد بود.</p></div></div>
<?php if ($notice !== ''): ?><div class="translation-notice" role="status"><?= cms_escape($notice) ?></div><?php endif; ?>

<section class="translation-card">
<h2>زبان‌های سایت</h2>
<p>فارسی زبان مبدأ است. زبان مقصد را فعال یا غیرفعال کنید؛ با غیرفعال‌سازی، ترجمه‌ها و فایل‌های HTML حذف نمی‌شوند.</p>
<div class="translation-grid">
<?php foreach ($languages as $language): ?>
<div class="translation-card">
<strong><?= cms_escape($language['native_name']) ?></strong>
<p dir="ltr"><?= cms_escape($language['locale'] . ' · ' . $language['english_name']) ?></p>
<?php if ((bool) $language['is_source']): ?>
<span class="translation-status">زبان اصلی · همیشه فعال</span>
<?php else: ?>
<form class="translation-form" method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-language.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="locale" value="<?= cms_escape($language['locale']) ?>">
<input type="hidden" name="native_name" value="<?= cms_escape($language['native_name']) ?>">
<input type="hidden" name="english_name" value="<?= cms_escape($language['english_name']) ?>">
<input type="hidden" name="direction" value="<?= cms_escape($language['direction']) ?>">
<input type="hidden" name="enabled" value="<?= $language['is_enabled'] ? '0' : '1' ?>">
<button class="<?= $language['is_enabled'] ? 'secondary' : '' ?>" type="submit"><?= $language['is_enabled'] ? 'غیرفعال‌سازی زبان' : 'فعال‌سازی زبان' ?></button>
</form>
<?php endif; ?>
</div>
<?php endforeach; ?>
</div>
<form class="translation-form" method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-language.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<h3>افزودن زبان جدید</h3>
<div class="translation-grid">
<label>کد زبان (Locale)<input name="locale" placeholder="de یا de-DE" pattern="[a-z]{2,3}(-[A-Z][a-z]{3})?(-([A-Z]{2}|[0-9]{3}))?" required dir="ltr"></label>
<label>نام بومی زبان<input name="native_name" maxlength="100" required></label>
<label>نام انگلیسی<input name="english_name" maxlength="100" required></label>
<label>جهت نوشتار<select name="direction"><option value="ltr">چپ به راست</option><option value="rtl">راست به چپ</option></select></label>
</div>
<input type="hidden" name="enabled" value="1">
<button type="submit">افزودن و فعال‌سازی زبان</button>
</form>
</section>

<div class="translation-grid">
<section class="translation-card">
<h2>خروجی ترجمه صفحه یا مقاله</h2>
<p>هر بسته فقط یک محتوا و یک زبان مقصد را مشخص می‌کند. شناسه قطعه‌ها، مسیرها و نسخه منبع باید بدون تغییر بمانند.</p>
<form class="translation-form" method="get" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-export.php') ?>">
<label>محتوای فارسی<select name="content" required><option value="">انتخاب محتوا</option>
<?php foreach (array_merge($articles, $pages) as $item): ?>
<option value="<?= cms_escape((string) $item['public_id']) ?>"><?= cms_escape(($item['content_type'] === 'article' ? 'مقاله — ' : 'برگه — ') . $item['title']) ?></option>
<?php endforeach; ?>
</select></label>
<label>زبان مقصد<select name="locale" required><option value="">انتخاب زبان فعال</option>
<?php foreach ($enabledTargets as $language): ?><option value="<?= cms_escape($language['locale']) ?>"><?= cms_escape($language['native_name'] . ' (' . $language['locale'] . ')') ?></option><?php endforeach; ?>
</select></label>
<button type="submit">دریافت بسته ترجمه JSON</button>
</form>
</section>
<section class="translation-card">
<h2>ورود فایل ترجمه محتوا</h2>
<p>فایل ترجمه‌شده را که توسط مترجم یا دستیار تکمیل شده بارگذاری کن. سامانه زبان مقصد، نسخه منبع و تمام شناسه‌ها را کنترل می‌کند و HTML مستقل می‌سازد؛ سپس برای بازبینی آماده می‌شود.</p>
<form class="translation-form" method="post" enctype="multipart/form-data" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-import.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<label>فایل بسته ترجمه JSON<input type="file" name="package" accept=".json,application/json" required></label>
<button type="submit">ورود و ساخت HTML ترجمه</button>
</form>
</section>
</div>

<section class="translation-card">
<h2>ترجمه اجزای مشترک سایت</h2>
<p>منوها، عنوان و شعار فوتر و عبارت‌های ثابت رابط سایت فقط یک‌بار برای هر زبان ترجمه می‌شوند؛ تمام صفحات همان ترجمه مرکزی را استفاده می‌کنند.</p>
<div class="translation-grid">
<?php foreach ($enabledTargets as $language): ?>
<div class="translation-card">
<strong><?= cms_escape($language['native_name']) ?></strong>
<p>بسته شامل متن منوها و اجزای مشترک همین زبان است.</p>
<p class="hint"><?= (int) ($sharedStale[$language['locale']] ?? 0) ?> رشته مشترک نیازمند ترجمه یا به‌روزرسانی است.</p>
<a class="translation-action" href="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-shared-export.php?locale=' . rawurlencode($language['locale'])) ?>">خروجی اجزای مشترک</a>
</div>
<?php endforeach; ?>
</div>
<form class="translation-form" method="post" enctype="multipart/form-data" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-shared-import.php') ?>">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<label>ورود بسته ترجمه منو و فوتر<input type="file" name="package" accept=".json,application/json" required></label>
<button type="submit">ثبت ترجمه مشترک و قرار دادن صفحات در صف بازسازی</button>
</form>
</section>

<section class="translation-card">
<h2>ترجمه‌های آماده بازبینی و انتشار</h2>
<p>تا زمان انتشار، فایل ترجمه در فضای خصوصی می‌ماند و در سایت عمومی نمایش داده نمی‌شود.</p>
<?php if ($entries === []): ?><p class="hint">هنوز ترجمه‌ای وارد نشده است.</p><?php else: ?>
<table class="translation-list"><thead><tr><th>محتوای فارسی</th><th>زبان</th><th>عنوان ترجمه</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>
<?php foreach ($entries as $entry): ?>
<tr>
<td><?= cms_escape((string) ($entry['source_title'] ?? $entry['source_content_id'])) ?></td>
<td dir="ltr"><?= cms_escape($entry['locale']) ?></td>
<td><?= cms_escape($entry['title']) ?></td>
<td><span class="translation-status"><?php if ($entry['status'] === 'published' && is_string($entry['current_source_hash']) && !hash_equals((string) $entry['source_hash'], $entry['current_source_hash'])): ?>منبع تغییر کرده؛ نیازمند ترجمه مجدد<?php else: ?><?= cms_escape($entry['status']) ?><?php endif; ?></span></td>
<td><?php if ($entry['status'] === 'review'): ?>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-publish.php') ?>" class="translation-inline">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="content_id" value="<?= cms_escape($entry['source_content_id']) ?>">
<input type="hidden" name="locale" value="<?= cms_escape($entry['locale']) ?>">
<button type="submit">انتشار HTML</button>
</form>
<?php elseif ($entry['status'] === 'published'): ?><span class="translation-status">HTML منتشرشده</span><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</tbody></table>
<?php endif; ?>
</section>

<section class="translation-card">
<h2>بازسازی و به‌روزرسانی خروجی‌ها</h2>
<p>صف پردازش: <?= (int) ($queueCounts['pending'] ?? 0) ?> در انتظار، <?= (int) ($queueCounts['processing'] ?? 0) ?> در حال اجرا، <?= (int) ($queueCounts['failed'] ?? 0) ?> ناموفق.</p>
<p>بازسازی عادی مواردی را بررسی می‌کند که منبع یا اجزای مشترکشان تغییر کرده است. بازسازی اجباری تمام خروجی‌های زبان‌های فعال را برای تولید مجدد در صف می‌گذارد؛ متن ترجمه‌ای که منبعش تغییر کرده باشد، بدون ترجمه مجدد منتشر نمی‌شود.</p>
<div class="translation-inline">
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-rebuild.php') ?>" data-translation-rebuild>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="force" value="0">
<button type="submit">بررسی و بازسازی موارد تغییرکرده</button>
</form>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/translation-rebuild.php') ?>" data-translation-rebuild>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="force" value="1">
<button class="secondary" type="submit">بازسازی اجباری همه خروجی‌ها</button>
</form>
</div>
<p class="hint" data-translation-rebuild-status role="status" aria-live="polite">بازسازی با دسته‌های کوچک پردازش می‌شود؛ لازم نیست صفحه را ترک کنی.</p>
</section>
</main>
</div>
</div>
<script src="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/translations.js') ?>" defer></script>
</body>
</html>
