<?php
declare(strict_types=1);

/**
 * Shared admin shell. The caller must provide $adminUser, $activeSection and $adminTitle.
 */
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/ui.php';
require_once dirname(__DIR__) . '/app/module_manager.php';
$adminUser = is_array($adminUser ?? null) ? $adminUser : (is_array($actor ?? null) ? $actor : (is_array($user ?? null) ? $user : null));
$activeSection = is_string($activeSection ?? null) ? $activeSection : '';
$adminTitle = is_string($adminTitle ?? null) ? $adminTitle : 'مدیریت سامانه';
$adminNavigation = [
    ['key' => 'dashboard', 'label' => 'نمای کلی', 'icon' => 'layout-dashboard', 'permission' => 'dashboard.view', 'url' => '/admin/'],
    ['key' => 'pages', 'label' => 'برگه‌ها', 'icon' => 'files', 'permission' => 'content.manage', 'url' => '/admin/pages.php'],
    ['key' => 'articles', 'label' => 'مقالات', 'icon' => 'newspaper', 'permission' => 'content.manage', 'url' => '/admin/articles.php'],
    ['key' => 'media', 'label' => 'رسانه', 'icon' => 'image', 'permission' => 'media.manage', 'url' => '/admin/media.php'],
    ['key' => 'menus', 'label' => 'فهرست‌ها', 'icon' => 'list', 'permission' => 'menus.manage', 'url' => '/admin/menus.php'],
    ['key' => 'users', 'label' => 'کاربران', 'icon' => 'users', 'permission' => 'users.manage', 'url' => '/admin/users.php'],
    ['key' => 'audit', 'label' => 'گزارش امنیتی', 'icon' => 'shield-check', 'permission' => 'roles.manage', 'url' => '/admin/audit.php'],
    ['key' => 'settings', 'label' => 'تنظیمات', 'icon' => 'settings', 'permission' => 'settings.manage', 'url' => '/admin/settings.php'],
    ['key' => 'modules', 'label' => 'ماژول‌ها', 'icon' => 'blocks', 'permission' => 'settings.manage', 'url' => '/admin/modules.php'],
];
if (function_exists('cms_module_state_read')) {
    try {
        $adminModuleState = cms_module_state_read();
    } catch (Throwable $moduleStateException) {
        $adminModuleState = [];
    }
    if (($adminModuleState['multilingual']['status'] ?? null) === 'active') {
        $adminNavigation[] = ['key' => 'translations', 'label' => 'زبان‌ها و ترجمه‌ها', 'icon' => 'blocks', 'permission' => 'settings.manage', 'url' => '/admin/translations.php'];
    }
}
?>
<div class="admin-layout">
<aside class="admin-sidebar">
    <a class="admin-brand" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">مدیریت سامانه<small>پنل مدیریت</small></a>
    <nav class="admin-nav" aria-label="ناوبری مدیریت">
    <?php foreach ($adminNavigation as $navItem): ?>
        <?php if (cms_user_has_permission((int) $adminUser['id'], $navItem['permission'])): ?>
        <a class="<?= $activeSection === $navItem['key'] ? 'active' : '' ?>" href="<?= cms_escape(CMS_BASE_PATH . $navItem['url']) ?>"<?= $activeSection === $navItem['key'] ? ' aria-current="page"' : '' ?>>
            <?= cms_ui_icon($navItem['icon']) ?><span><?= cms_escape($navItem['label']) ?></span>
        </a>
        <?php endif; ?>
    <?php endforeach; ?>
    </nav>
    <div class="admin-sidebar-foot">مدیریت یکپارچهٔ سایت</div>
</aside>
<div class="admin-main">
<header class="admin-topbar">
    <strong><?= cms_escape($adminTitle) ?></strong>
    <div class="admin-account">
        <span><?= cms_escape((string) ($adminUser['username'] ?? '')) ?></span>
        <a href="<?= cms_escape(CMS_BASE_PATH . '/admin/password.php') ?>">گذرواژه</a>
        <form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/logout.php') ?>">
            <input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
            <button type="submit">خروج امن</button>
        </form>
    </div>
</header>
