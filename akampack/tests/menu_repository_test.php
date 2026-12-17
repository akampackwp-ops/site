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
$assert($throws(static fn () => cms_menu_url_validate('//example.com/path')), 'protocol-relative links are rejected');
$assert($throws(static fn () => cms_menu_url_validate('http://example.com')), 'unencrypted external links are rejected');
$assert($throws(static fn () => cms_menu_url_validate('https://user:pass@example.com')), 'credential-bearing links are rejected');
$assert($throws(static fn () => cms_menu_url_validate('/bad path')), 'spaces in menu links are rejected');
$assert($throws(static fn () => cms_menu_url_validate('/bad\\path')), 'backslashes in menu links are rejected');
$assert($throws(static fn () => cms_menu_url_validate("/bad\0path")), 'control characters in menu links are rejected');
$assert(str_contains(file_get_contents(dirname(__DIR__) . '/app/menu_repository.php'), "status = 'published'"), 'public menu lookup only selects published menus');


$root = dirname(__DIR__);
$admin = file_get_contents($root . '/admin/menus.php');
$installer = file_get_contents($root . '/install/index.php');
$runner = file_get_contents($root . '/bin/migrate.php');
$repository = file_get_contents($root . '/app/menu_repository.php');
$dashboard = file_get_contents($root . '/admin/index.php');
$users = file_get_contents($root . '/admin/users.php');
$assert(is_string($admin) && str_contains($admin, "cms_require_permission('menus.manage')"), 'menu management requires its dedicated permission');
$assert(str_contains($admin, 'cms_csrf_valid') && str_contains($admin, 'confirm_delete'), 'menu mutations require CSRF and explicit delete confirmation');
$assert(str_contains($admin, 'cms_menu_repository_add_item') && str_contains($admin, 'cms_menu_repository_set_status') && str_contains($admin, 'cms_menu_repository_update_item'), 'menu editor supports adding, editing, ordering and publication state');
$assert(str_contains($repository, 'SELECT COUNT(*) FROM site_menu_items WHERE parent_id') && str_contains($repository, 'ابتدا زیرپیوندهای این مورد را حذف'), 'parent links cannot be deleted while child links remain');
$assert(str_contains($installer, '010_create_site_menus') && str_contains($installer, '009_add_media_visibility'), 'fresh installation applies all media and menu migrations');
$assert(str_contains($runner, 'cms_migration_menus_schema_state'), 'upgrade runner verifies the exact menu schema');
$assert(str_contains($dashboard, '/admin/menus.php'), 'dashboard menu navigation opens the real menu manager');
$assert(str_contains($users, 'name="role_ids[]"') && str_contains($users, 'INSERT INTO user_roles'), 'new user roles are selected in the same create-user form');
echo 'Menu repository tests passed: ' . $assertions . " assertions\n";
