<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/settings_repository.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Settings test failed: ' . $message);
    }
};
$throws = static function (callable $callback): bool {
    try { $callback(); return false; }
    catch (InvalidArgumentException) { return true; }
};

$valid = [
    'site_name' => 'نمونه وب‌سایت',
    'site_tagline' => 'توضیح کوتاه',
    'contact_form_email' => 'forms@example.com',
];
$clean = cms_settings_validate($valid);
$assert($clean['site_name'] === $valid['site_name'], 'Persian site names are retained');
$assert(($clean['favicon_media_public_id'] ?? '') === '', 'favicon selection defaults to empty when no image is supplied');
$assert($clean['contact_form_email'] === 'forms@example.com', 'contact form destination email is validated and retained');
$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['contact_form_email' => 'not-an-email']))), 'invalid contact form destination email is rejected');

$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['site_name' => '']))), 'empty site name is rejected');
$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['site_name' => str_repeat('x', 641)]))), 'oversized site name is rejected');
$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['site_tagline' => "bad\0value"]))), 'control characters are rejected');

$root = dirname(__DIR__);
$page = file_get_contents($root . '/admin/settings.php');
$dashboard = file_get_contents($root . '/admin/index.php');
$navigation = file_get_contents($root . '/admin/layout-start.php');
$audit = file_get_contents($root . '/app/security_audit.php');
$repository = file_get_contents($root . '/app/settings_repository.php');
$mediaRepository = file_get_contents($root . '/app/media_repository.php');
$faviconPicker = file_get_contents($root . '/admin/assets/favicon-picker.js');
$staticDelivery = file_get_contents($root . '/static.php');
$assert(is_string($page) && str_contains($page, "cms_require_permission('settings.manage')"), 'settings page enforces settings permission');
$assert(str_contains($page, 'cms_csrf_valid') && str_contains($page, "cms_settings_repository_update(\$pdo, \$_POST, (int) \$actor['id'])") && str_contains($repository, 'site_name = VALUES(site_name)') && !str_contains($repository, 'primary_menu_slug = VALUES(primary_menu_slug)') && !str_contains($repository, 'language = VALUES(language)'), 'general settings update is CSRF-protected and repository writes only its owned fields');
$assert(str_contains($page, 'name="homepage_page_id"') && str_contains($page, 'name="blog_homepage_page_id"'), 'settings exposes both published page selectors');
$assert(str_contains($page, 'name="contact_form_email"') && str_contains($page, 'ایمیل دریافت درخواست‌های فرم تماس'), 'general settings exposes the contact form recipient email');
$contactEndpoint = file_get_contents($root . '/contact-submit.php');
$publicScript = file_get_contents($root . '/assets/public.js');
$assert(is_string($contactEndpoint) && str_contains($contactEndpoint, 'cms_settings_repository_get(cms_db($config))')
    && str_contains($contactEndpoint, 'mail($recipient') && str_contains($contactEndpoint, 'contact-form-rate-limit.json'),
    'public contact endpoint sends to the configured site email and rate-limits submissions');
$assert(is_string($publicScript) && str_contains($publicScript, "fa: {required:'تکمیل این فیلد الزامی است.'")
    && str_contains($publicScript, 'form.noValidate = true') && str_contains($publicScript, 'firstInvalid.reportValidity()')
    && str_contains($publicScript, 'Your request has been sent successfully'),
    'contact form validation and submission feedback are localized by page language');
$assert(str_contains($page, 'class="favicon-dropzone"') && str_contains($page, 'class="favicon-picker-dialog"') && str_contains($page, 'name="favicon_media_public_id"') && str_contains($page, 'name="remove_favicon"')
    && str_contains($page, 'favicon-picker.js?v=4-20261230'), 'general settings supports selecting, previewing and removing a favicon from the media library and refreshes the picker script after preview fixes');
$assert(str_contains($repository, 'cms_settings_repository_favicon_ready') && str_contains($repository, 'favicon_media_public_id = VALUES(favicon_media_public_id)'), 'favicon setting is optional before migration and persisted after migration');
$assert(str_contains($page, 'مهاجرت 023_add_site_favicon اجرا نشده است.')
    && str_contains($page, 'فایکون ذخیره‌شده در کتابخانه رسانه پیدا نشد')
    && str_contains($page, 'data-fallback-src'), 'favicon settings diagnose a missing schema or media record and retain a same-origin fallback preview route');
$assert(is_string($faviconPicker) && str_contains($faviconPicker, 'bindPreview')
    && str_contains($faviconPicker, 'تصویر فایکون از مسیر رسانه قابل‌خواندن نیست')
    && str_contains($faviconPicker, 'setPreviewStatus'), 'favicon settings report broken or unreadable saved image URLs after both preview and fallback fail');
$assert(is_string($mediaRepository) && str_contains($mediaRepository, 'function cms_media_repository_favicon_link')
    && str_contains($mediaRepository, 'function cms_media_repository_sync_favicon_manifest')
    && str_contains($mediaRepository, "'site-favicon.html'")
    && str_contains($mediaRepository, 'cms_media_repository_favicon_link($pdo)'), 'favicon setting is published through a separate validated manifest without rewriting cached page bodies');
$manifestStart = strpos($mediaRepository, 'function cms_media_repository_sync_favicon_manifest');
$manifestEnd = strpos($mediaRepository, 'function cms_media_public_url', $manifestStart === false ? 0 : $manifestStart);
$manifestSource = $manifestStart !== false && $manifestEnd !== false ? substr($mediaRepository, $manifestStart, $manifestEnd - $manifestStart) : '';
$replacementStart = strpos($manifestSource, '// POSIX rename atomically replaces');
$replacementSource = is_int($replacementStart) ? substr($manifestSource, $replacementStart) : '';
$assert($replacementSource !== '' && str_contains($replacementSource, '@rename($temporary, $target)')
    && str_contains($replacementSource, '@rename($target, $backup)')
    && str_contains($replacementSource, '@rename($backup, $target)')
    && !str_contains($replacementSource, '@unlink($target)'), 'favicon manifest replacement preserves the previous manifest and restores it if Windows-style replacement fails');
$assert(is_string($page) && strpos($page, 'cms_settings_repository_update($pdo, $_POST') < strpos($page, 'cms_media_repository_sync_favicon_manifest($pdo)')
    && str_contains($page, 'تنظیمات ذخیره شد؛ بروزرسانی فایکون خروجی سایت نیازمند بررسی است.'), 'favicon manifest refresh runs only after the settings transaction commits and reports a refresh failure honestly');
$assert(is_string($staticDelivery) && str_contains($staticDelivery, "'site-favicon.html'")
    && str_contains($staticDelivery, 'preg_replace_callback')
    && str_contains($staticDelivery, 'Always remove stale embedded icons first'), 'static delivery applies the latest favicon manifest to existing locale pages and removes stale embedded icons');
$assert(str_contains($repository, "'footer_template_key' => 'minimal'") && str_contains($repository, "'footer_menu_slug' => null"), 'footer appearance settings have safe defaults');
$assert(str_contains($repository, 'footer_template_key, footer_menu_slug'), 'settings repository loads the selected footer appearance');
$assert(str_contains($repository, 'cms_settings_repository_navigation_appearance_ready') && str_contains($repository, 'if ($appearanceReady) $columns .=') && str_contains($repository, "'footer_template_key' => 'minimal'"), 'public settings remain readable before the optional navigation migration is applied');
$assert(str_contains($repository, 'cms_settings_repository_published_pages') && str_contains($repository, 'homepage_page_id = VALUES(homepage_page_id)') && str_contains($repository, 'blog_homepage_page_id = VALUES(blog_homepage_page_id)'), 'homepage selections are validated and persisted');
$assert(str_contains($repository, '$previousHomepageId')
    && str_contains($repository, 'homepage-selection-changed')
    && str_contains($repository, 'cms_multilingual_queue_source_changes')
    && str_contains($repository, 'SELECT public_id FROM content_items'), 'changing the selected homepage queues both previous and new page translation outputs for canonical refresh');
$assert(is_string($navigation) && str_contains($navigation, "'url' => '/admin/settings.php'"), 'shared admin navigation links to the settings page');
$assert(str_contains($audit, 'site_settings_updated'), 'settings updates are included in security audit allowlist');

$authorization = file_get_contents($root . '/app/authorization.php');
$beginAt = strrpos($page, '$pdo->beginTransaction();');
$permissionAt = is_int($beginAt) ? strpos($page, "cms_authorization_lock_permission(\$pdo, (int) \$actor['id'], 'settings.manage')", $beginAt) : false;
$writeAt = strpos($page, 'cms_settings_repository_update($pdo, $_POST, (int) $actor[\'id\'])');
$commitAt = is_int($writeAt) ? strpos($page, '$pdo->commit();', $writeAt) : false;
$assert(is_string($authorization) && str_contains($authorization, 'function cms_authorization_lock_permission'), 'shared transaction-scoped permission guard exists');
$assert(str_contains($authorization, 'if ($userId < 1 || !$pdo->inTransaction()')
    && str_contains($authorization, 'if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== \'sqlite\')') 
    && preg_match('/LIMIT 1[\s\S]*?FOR UPDATE/', $authorization) === 1, 'permission guard requires a transaction and uses a row lock on supported production databases while remaining SQLite-testable');
$assert(is_int($beginAt) && is_int($permissionAt) && is_int($writeAt) && is_int($commitAt)
    && $beginAt < $permissionAt && $permissionAt < $writeAt && $writeAt < $commitAt, 'settings permission is revalidated and locked before the settings write commits');
$assert(str_contains($page, "throw new RuntimeException('Settings-management permission was revoked.')"), 'revoked settings permission aborts the transaction');
$assert(substr_count($page, '$pdo->rollBack();') >= 2, 'settings validation and runtime failures roll back the transaction');

$assert(is_string($repository) && str_contains($repository, 'updated_by = VALUES(updated_by)') && !str_contains($repository, 'language = VALUES(language)') && !str_contains($repository, 'primary_menu_slug = VALUES(primary_menu_slug)') && str_contains($repository, 'contact_form_email = VALUES(contact_form_email)') && str_contains($repository, 'cms_settings_repository_contact_form_ready'), 'saving general settings preserves language and navigation settings while managing the contact form destination email');
$assert(str_contains($page, 'name="homepage_page_id"') && str_contains($page, 'name="blog_homepage_page_id"'), 'settings renders both homepage selectors');
$assert(str_contains($repository, 'cms_settings_repository_published_pages')
    && str_contains($repository, 'cms_settings_page_selection')
    && str_contains($repository, 'blog_homepage_page_id = VALUES(blog_homepage_page_id)'), 'homepage choices are restricted to published pages and persisted independently');
$assert(str_contains($repository, "content_type = 'page' AND status = 'published'"), 'only published pages can be selected');
echo 'Settings tests passed: ' . $assertions . " assertions\n";
