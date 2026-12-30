<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/menu_repository.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Menu repository test failed: ' . $message);
    }
};
$throws = static function (callable $callback): bool {
    try {
        $callback();
        return false;
    } catch (InvalidArgumentException) {
        return true;
    }
};

$assert(cms_menu_name_validate('منوی اصلی') === 'منوی اصلی', 'Persian menu names are accepted');
$assert($throws(static fn () => cms_menu_name_validate('  ')), 'empty menu names are rejected');
$assert($throws(static fn () => cms_menu_name_validate(str_repeat('x', 361))), 'oversized menu names are rejected');
$assert(cms_menu_slug_validate('main_menu-1') === 'main_menu-1', 'stable lowercase menu slugs are accepted');
$assert($throws(static fn () => cms_menu_slug_validate('Main Menu')), 'spaces and uppercase menu slugs are rejected');
$assert(cms_menu_url_validate('/about-us/') === '/about-us/', 'local absolute paths are accepted');
$assert(cms_menu_url_validate('#contact') === '#contact', 'safe in-page fragments are accepted');
$assert(cms_menu_url_validate('https://example.com/path') === 'https://example.com/path', 'HTTPS links are accepted');
$normalizedAppearance = cms_menu_repository_normalize_appearance(['overlay_enabled' => 1, 'sticky_enabled' => 1]);
$assert($normalizedAppearance['overlay_enabled'] === 0 && $normalizedAppearance['sticky_enabled'] === 0, 'conflicting persisted appearance flags fail closed');
$overlayAppearance = cms_menu_repository_normalize_appearance(['overlay_enabled' => 1, 'sticky_enabled' => 0]);
$assert($overlayAppearance['overlay_enabled'] === 1 && $overlayAppearance['sticky_enabled'] === 0, 'valid overlay appearance remains enabled');
$stickyAppearance = cms_menu_repository_normalize_appearance(['overlay_enabled' => 0, 'sticky_enabled' => 1]);
$assert($stickyAppearance['overlay_enabled'] === 0 && $stickyAppearance['sticky_enabled'] === 1, 'valid sticky appearance remains enabled');

$assert($throws(static fn () => cms_menu_url_validate('//example.com/path')), 'protocol-relative links are rejected');
$assert($throws(static fn () => cms_menu_url_validate('http://example.com')), 'unencrypted external links are rejected');
$assert($throws(static fn () => cms_menu_url_validate('https://user:pass@example.com')), 'credential-bearing links are rejected');
$assert($throws(static fn () => cms_menu_url_validate('/bad path')), 'spaces in menu links are rejected');
$assert($throws(static fn () => cms_menu_url_validate('/bad\\path')), 'backslashes in menu links are rejected');
$assert($throws(static fn () => cms_menu_url_validate("/bad\0path")), 'control characters in menu links are rejected');
$assert(str_contains(file_get_contents(dirname(__DIR__) . '/app/menu_repository.php'), "status = 'published'"), 'public menu lookup only selects published menus');
$menuRepositorySource = file_get_contents(dirname(__DIR__) . '/app/menu_repository.php');
$assert(is_string($menuRepositorySource)
    && str_contains($menuRepositorySource, "CONCAT('/', p.slug, '/')")
    && !str_contains($menuRepositorySource, "CONCAT('/page/', p.slug, '/')"),
    'dynamic menu items point directly to canonical root-level page URLs instead of the legacy redirect route');

foreach (['create', 'set_status', 'add_item', 'update_item', 'delete_item', 'delete', 'update_html', 'update_appearance'] as $mutation) {
    $functionStart = strpos($menuRepositorySource, 'function cms_menu_repository_' . $mutation . '(');
    $functionEnd = $functionStart === false ? false : strpos($menuRepositorySource, "\nfunction ", $functionStart + 10);
    $functionBody = $functionStart !== false
        ? substr($menuRepositorySource, $functionStart, $functionEnd === false ? null : $functionEnd - $functionStart)
        : '';
    $assert($functionStart !== false && str_contains($functionBody, 'cms_menu_repository_notify_multilingual('),
        'menu mutation ' . $mutation . ' queues a shared-fragment refresh');
}


$root = dirname(__DIR__);
$admin = file_get_contents($root . '/admin/menus.php');
$installer = file_get_contents($root . '/install/index.php');
$runner = file_get_contents($root . '/bin/migrate.php');
$repository = file_get_contents($root . '/app/menu_repository.php');
$dashboard = file_get_contents($root . '/admin/index.php');
$users = file_get_contents($root . '/admin/users.php');
$layout = file_get_contents($root . '/admin/layout-start.php');
$footer = file_get_contents($root . '/admin/footer.php');
$menuEditorJs = file_get_contents($root . '/admin/assets/menus.js');
$footerEditorJs = file_get_contents($root . '/admin/assets/builder.js');
$previewEngineJs = file_get_contents($root . '/admin/assets/visual-preview.js');
$builderJs = file_get_contents($root . '/admin/assets/builder.js');
$public = file_get_contents($root . '/index.php');
$renderer = file_get_contents($root . '/app/content_renderer.php');
$assert(str_contains($repository, 'cms_content_render_sanitize_html($html, true)'), 'menu save preserves the trusted top-level builder wrapper after sanitization');
$assert(str_contains($public, '$customMenuHtml = trim($customMenuRawHtml) !==')
    && str_contains($public, 'cms_content_render_sanitize_html($customMenuRawHtml, true)')
    && str_contains($public, "cms_content_render_sanitize_html(\$settings['footer_html'], true)")
    && str_contains($public, "cms_content_render_sanitize_html(\$footerMenu['custom_html'], true)"),
    'public primary menu, custom footer and selected footer menu preserve the builder wrapper for asset detection');
$assert(str_contains($footer, 'cms_content_render_sanitize_html($custom, true)')
    && str_contains($footer, 'cms_content_render_sanitize_html($posted, true)'), 'footer preview and save preserve the trusted builder wrapper');
$assert(str_contains($renderer, '$preserveBuilderMarker && $name === \'data-cms-builder\' && $tag === \'div\'')
    && str_contains($renderer, '$node->parentNode === $root && $value === \'1\''), 'sanitizer preserves only the exact marker on a top-level div when explicitly enabled');
$assert(str_contains($previewEngineJs, 'bindEditable') && str_contains($previewEngineJs, 'readEditable') && str_contains($builderJs, "bindDocumentEvent(unifiedPreviewFrame,'input'") && str_contains($footerEditorJs, "source.form.addEventListener('submit',event=>{"), 'footer visual edits use the shared builder input lifecycle and serialize before form submission');
$assert(str_contains($previewEngineJs, 'bindEditable') && str_contains($previewEngineJs, 'readEditable') && str_contains($builderJs, "bindDocumentEvent(unifiedPreviewFrame,'input'") && str_contains($footerEditorJs, "source.form.addEventListener('submit',event=>{"), 'footer visual edits use the shared builder input lifecycle and serialize before form submission');
$assert(is_string($admin) && str_contains($admin, "cms_require_permission('menus.manage')"), 'menu management requires its dedicated permission');
$assert(str_contains($admin, 'cms_csrf_valid') && str_contains($admin, 'confirm_delete'), 'menu mutations require CSRF and explicit delete confirmation');
$assert(str_contains($admin, 'cms_menu_repository_add_item') && str_contains($admin, 'cms_menu_repository_set_status') && str_contains($admin, 'cms_menu_repository_update_item'), 'menu editor supports adding, editing, ordering and publication state');
$assert(str_contains($admin, 'data-content-builder') && str_contains($admin, 'data-builder-raw-html') && str_contains($admin, 'data-menu-html') && str_contains($admin, 'data-unified-preview-frame'), 'menu HTML is edited through the unified visual builder and saved as authored markup');
$assert(str_contains($admin, 'cms_content_repository_list($pdo, \'page\', 100, 0, \'\', \'published\')'), 'dynamic menu links offer only published pages');
$assert(str_contains($repository, 'cms_menu_repository_update_html') && str_contains($repository, 'site_menus SET custom_html'), 'menu HTML source can be saved safely');
$assert(str_contains($repository, "require_once __DIR__ . '/media_repository.php';")
    && str_contains($repository, "cms_media_repository_lock_content_references(\$pdo, ['next_source' => ['custom_html' => \$html]])")
    && str_contains($repository, 'if (!$pdo->inTransaction())'),
    'custom menu HTML saves lock newly referenced media inside the same transaction as the menu update');
$assert(str_contains($footer, "cms_media_repository_lock_content_references(\$pdo, ['next_source' => ['footer_html' => \$clean]])"),
    'custom footer HTML saves lock newly referenced media inside the settings transaction');

$menuHtmlBegin = strpos($repository, 'function cms_menu_repository_update_html');
$menuHtmlLock = strpos($repository, 'cms_media_repository_lock_content_references(', $menuHtmlBegin === false ? 0 : $menuHtmlBegin);
$menuHtmlWrite = strpos($repository, "UPDATE site_menus SET custom_html", $menuHtmlBegin === false ? 0 : $menuHtmlBegin);
$assert(is_int($menuHtmlBegin) && is_int($menuHtmlLock) && is_int($menuHtmlWrite)
    && $menuHtmlBegin < $menuHtmlLock && $menuHtmlLock < $menuHtmlWrite,
    'menu media references are locked after transaction validation and before the custom HTML update');
$footerTransactionBegin = strpos($footer, '$pdo->beginTransaction();');
$footerMediaLock = strpos($footer, 'cms_media_repository_lock_content_references(');
$footerSettingsWrite = strpos($footer, 'INSERT INTO site_settings', $footerMediaLock === false ? 0 : $footerMediaLock);
$assert(is_int($footerTransactionBegin) && is_int($footerMediaLock) && is_int($footerSettingsWrite)
    && $footerTransactionBegin < $footerMediaLock && $footerMediaLock < $footerSettingsWrite,
    'footer media references are locked inside the transaction before either settings upsert path');


$assert(!str_contains($admin, 'data-menu-template') && !str_contains($menuEditorJs, 'nav-template-') && str_contains($admin, 'data-builder-raw-html') && str_contains($admin, 'data-menu-html') && str_contains($menuEditorJs, 'menu-html-form'), 'menu preview edits the operator-authored HTML through the unified raw-HTML builder instead of a generated layout preset');
$assert(str_contains($admin, "'save_appearance'") && str_contains($admin, 'overlay_enabled') && str_contains($admin, 'sticky_enabled') && !str_contains($admin, 'name="template_key"'), 'menu editor persists only overlay and sticky positioning settings');
$assert(str_contains($admin, '($overlay === \'1\' && $sticky === \'1\')') && str_contains($admin, 'حالت پوششی و چسبان را هم‌زمان فعال نکنید'), 'server rejects mutually enabled overlay and sticky modes even if client-side controls are bypassed');
$assert(substr_count($admin, '<input type="hidden" form="menu-html-form" name="overlay_enabled" value="0"') >= 1 && substr_count($admin, '<input type="hidden" form="menu-html-form" name="sticky_enabled" value="0"') >= 1, 'unchecked appearance controls submit an explicit disabled value');
$assert(str_contains($repository, 'template_key, overlay_enabled, sticky_enabled'), 'public menu repository returns its selected appearance settings');
$assert(!str_contains($footer, 'name="footer_menu_slug"') && str_contains($footer, 'data-preview-tail') && str_contains($footer, 'cms_menu_repository_list_published($pdo)') && str_contains($footer, '$footerMenuSlug = is_string($settingsLoad[\'footer_menu_slug\'] ?? null)') && str_contains($footerEditorJs, 'root.dataset.previewTail') && !str_contains($footer, 'name="footer_template_key"'), 'footer editor selects and previews the operator-authored published menu without a preset selector');
$assert(str_contains($repository, 'CASE WHEN i.link_type = \'dynamic\'') && str_contains($repository, 'p.slug'), 'dynamic menu URLs resolve from the selected page slug');
$assert(str_contains($repository, 'SELECT COUNT(*) FROM site_menu_items WHERE parent_id') && str_contains($repository, 'ابتدا زیرپیوندهای این مورد را حذف'), 'parent links cannot be deleted while child links remain');
$assert(str_contains($installer, '010_create_site_menus') && str_contains($installer, '009_add_media_visibility'), 'fresh installation applies all media and menu migrations');
$assert(str_contains($runner, 'cms_migration_menus_schema_state'), 'upgrade runner verifies the exact menu schema');
$assert(str_contains($layout, '/admin/menus.php'), 'sidebar menu navigation opens the real menu manager');
$assert(!str_contains($dashboard, 'بخش‌های مدیریتی به‌تدریج'), 'obsolete sidebar permission notice is removed');
$assert(substr_count($layout, "'url' => '/admin/module.php?module=' . rawurlencode(" . '$slug' . ")") === 1 && !str_contains($layout, '/admin/modules.php') && !str_contains($layout, '/admin/translations.php'), 'module-specific admin screens are not duplicated in the main sidebar');
$assert(str_contains($layout, "'label' => 'فوتر'") && str_contains($footer, "cms_require_permission('menus.manage')"), 'footer has a permission-protected dedicated editor');
$assert(str_contains($users, 'name="role_ids[]"') && str_contains($users, 'INSERT INTO user_roles'), 'new user roles are selected in the same create-user form');

$menuBegin = strpos($admin, '$pdo->beginTransaction();');
$menuGuard = strpos($admin, "cms_authorization_lock_permission(\$pdo, (int) \$actor['id'], 'menus.manage')");
$firstMenuWrite = strpos($admin, 'cms_menu_repository_set_status(');
$assert(is_int($menuBegin) && is_int($menuGuard) && is_int($firstMenuWrite)
    && $menuBegin < $menuGuard && $menuGuard < $firstMenuWrite, 'menu permission is revalidated inside the transaction before the first mutation');
$assert(substr_count($admin, '$pdo->commit();') === 7, 'each transaction-backed menu mutation commits before its audit/redirect');
$assert(substr_count($admin, '$pdo->rollBack();') === 3, 'all menu mutation error paths roll back an open transaction');
$assert(str_contains($admin, "throw new RuntimeException('Menu-management permission was revoked.')"), 'revoked menu permission aborts the transaction');
$assert(str_contains($admin, "cms_security_audit_log('menu_management_csrf_rejected'") && !str_contains(substr($admin, 0, strpos($admin, '$pdo = cms_auth_db();')), '$pdo->commit();'), 'CSRF rejection stays outside the menu mutation transaction');

echo 'Menu repository tests passed: ' . $assertions . " assertions\n";
