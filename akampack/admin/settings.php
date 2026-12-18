<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('settings.manage');
$pdo = cms_auth_db();
$publishedPages = cms_settings_repository_published_pages($pdo);
$error = '';
$notice = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('settings_management_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    try {
        $pdo->beginTransaction();
        if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'settings.manage')) {
            throw new RuntimeException('Settings-management permission was revoked.');
        }
        $settings = cms_settings_repository_update($pdo, $_POST, (int) $actor['id']);
        $pdo->commit();
        cms_security_audit_log('site_settings_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        $notice = 'تنظیمات سایت ذخیره شد.';
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $exception->getMessage();
        $submitted = array_intersect_key($_POST, array_flip([
            'site_name', 'site_tagline', 'homepage_page_id', 'blog_homepage_page_id',
        ]));
        $submitted = array_filter($submitted, static fn (mixed $value): bool => is_string($value));
        $settings = array_merge(cms_settings_repository_get($pdo), $submitted);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('CMS site settings update failed: ' . $exception->getCode());
        $error = 'ذخیره تنظیمات انجام نشد. دوباره تلاش کنید.';
        $settings = cms_settings_repository_get($pdo);
    }
} else {
    $settings = cms_settings_repository_get($pdo);
}
if (($settings['updated_at'] ?? null) === null) {
    $initialConfig = require dirname(__DIR__) . '/config.php';
    if (is_array($initialConfig) && is_string($initialConfig['site_name'] ?? null)) {
        $settings['site_name'] = $initialConfig['site_name'];
    }
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>تنظیمات سایت</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/settings.css')) ?>">
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'settings'; $adminTitle = 'تنظیمات'; require __DIR__ . '/layout-start.php'; ?>
<main class="settings-page">
<header><div><p class="eyebrow">پیکربندی عمومی</p><h1>تنظیمات سایت</h1></div></header>
<?php if ($error !== ''): ?><p class="notice error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="notice success" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
<form method="post" class="panel settings-form">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="action" value="save">
<section>
<h2>هویت سایت</h2>
<p class="hint">این اطلاعات برای معرفی سایت و تنظیمات عمومی استفاده می‌شوند.</p>
<div class="fields">
<label>نام سایت<input name="site_name" maxlength="160" value="<?= cms_escape((string) $settings['site_name']) ?>" required></label>
<label>شعار یا توضیح کوتاه<input name="site_tagline" maxlength="240" value="<?= cms_escape((string) $settings['site_tagline']) ?>"></label>
</div>
</section>

<section>
<h2>صفحات ورودی سایت</h2>
<p class="hint">مشخص کن بازدیدکننده هنگام ورود به دامنه و بخش بلاگ چه برگه‌ای را ببیند. فقط برگه‌های منتشرشده قابل انتخاب هستند.</p>
<div class="fields">
<label>برگه صفحه اصلی دامنه
<select name="homepage_page_id">
<option value="">نمایش پیش‌فرض سایت</option>
<?php foreach ($publishedPages as $page): ?>
<option value="<?= (int) $page['id'] ?>" <?= (string) ($settings['homepage_page_id'] ?? '') === (string) $page['id'] ? 'selected' : '' ?>><?= cms_escape((string) $page['title']) ?></option>
<?php endforeach; ?>
</select>
</label>
<label>برگه صفحه اصلی بلاگ
<select name="blog_homepage_page_id">
<option value="">نمایش فهرست پیش‌فرض بلاگ</option>
<?php foreach ($publishedPages as $page): ?>
<option value="<?= (int) $page['id'] ?>" <?= (string) ($settings['blog_homepage_page_id'] ?? '') === (string) $page['id'] ? 'selected' : '' ?>><?= cms_escape((string) $page['title']) ?></option>
<?php endforeach; ?>
</select>
</label>
</div>
<?php if ($publishedPages === []): ?><p class="hint">هنوز برگه منتشرشده‌ای برای انتخاب وجود ندارد. ابتدا یک برگه را منتشر کن.</p><?php endif; ?>
</section>

<footer><span class="hint">اطلاعات حساس مانند رمز عبور یا کلیدهای API در این بخش ذخیره نمی‌شوند.</span><button type="submit">ذخیره تنظیمات</button></footer>
</form>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
