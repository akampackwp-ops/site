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
$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
$currentPageKey = match (true) {
    str_ends_with($requestPath, '/page-edit.php') => (isset($_GET['id']) ? 'page-edit' : 'page-create'),
    str_ends_with($requestPath, '/article-edit.php') => (isset($_GET['id']) ? 'article-edit' : 'article-create'),
    str_ends_with($requestPath, '/categories.php') => 'categories',
    default => '',
};
$adminNavigation = [
    ['key' => 'dashboard', 'label' => 'نمای کلی', 'icon' => 'layout-dashboard', 'permission' => 'dashboard.view', 'url' => '/admin/'],
    ['key' => 'pages', 'label' => 'برگه‌ها', 'icon' => 'files', 'permission' => 'content.manage', 'url' => '/admin/pages.php', 'children' => [
        ['key' => 'pages', 'label' => 'همه برگه‌ها', 'url' => '/admin/pages.php'],
        ['key' => 'page-create', 'label' => 'افزودن برگه', 'url' => '/admin/page-edit.php'],
    ]],
    ['key' => 'articles', 'label' => 'مقالات', 'icon' => 'newspaper', 'permission' => 'content.manage', 'url' => '/admin/articles.php', 'children' => [
        ['key' => 'articles', 'label' => 'همه مقالات', 'url' => '/admin/articles.php'],
        ['key' => 'article-create', 'label' => 'افزودن مقاله', 'url' => '/admin/article-edit.php'],
        ['key' => 'categories', 'label' => 'دسته‌بندی‌ها', 'url' => '/admin/categories.php'],
    ]],
    ['key' => 'media', 'label' => 'رسانه', 'icon' => 'image', 'permission' => 'media.manage', 'url' => '/admin/media.php'],
    ['key' => 'menus', 'label' => 'منو', 'icon' => 'list', 'permission' => 'menus.manage', 'url' => '/admin/menus.php'],
    ['key' => 'footer', 'label' => 'فوتر', 'icon' => 'archive', 'permission' => 'menus.manage', 'url' => '/admin/footer.php'],
    ['key' => 'users', 'label' => 'کاربران', 'icon' => 'users', 'permission' => 'users.manage', 'url' => '/admin/users.php'],
    ['key' => 'github', 'label' => 'گیت‌هاب', 'icon' => 'github', 'permission' => 'settings.manage', 'url' => '/admin/github.php'],
    ['key' => 'seo', 'label' => 'سئو', 'icon' => 'search', 'permission' => 'settings.manage', 'url' => '/admin/seo.php'],
    ['key' => 'settings', 'label' => 'تنظیمات', 'icon' => 'settings', 'permission' => 'settings.manage', 'url' => '/admin/settings.php'],
    ['key' => 'modules', 'label' => 'ماژول‌ها', 'icon' => 'blocks', 'permission' => 'settings.manage', 'url' => '/admin/modules.php', 'children' => []],
];
try {
    foreach (cms_modules_catalog() as $moduleItem) {
        if (($moduleItem['status'] ?? '') !== 'active') continue;
        if (($moduleItem['manifest']['slug'] ?? '') === 'multilingual') continue;
        $moduleManifest = $moduleItem['manifest'] ?? [];
        $adminUrl = $moduleManifest['admin_url'] ?? null;
        if (!is_string($adminUrl) || !str_starts_with($adminUrl, '/admin/') || str_contains($adminUrl, '..')) continue;
        $adminNavigation[array_key_last($adminNavigation)]['children'][] = [
            'key' => $moduleManifest['admin_section'] ?? ('module-' . $moduleManifest['slug']),
            'label' => $moduleManifest['name'],
            'url' => $adminUrl,
        ];
    }
} catch (Throwable $exception) {
    error_log('Admin module navigation could not be loaded: ' . get_class($exception));
}
?>
<div class="admin-layout">
<aside class="admin-sidebar">
    <a class="admin-brand" href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">مدیریت سامانه<small>پنل مدیریت</small></a>
    <nav class="admin-nav" aria-label="ناوبری مدیریت">
    <?php foreach ($adminNavigation as $navItem): ?>
        <?php if (cms_user_has_permission((int) $adminUser['id'], $navItem['permission'])): ?>
        <?php
            $children = $navItem['children'] ?? [];
            $parentActive = $activeSection === $navItem['key']
                || ($navItem['key'] === 'pages' && in_array($currentPageKey, ['page-create', 'page-edit'], true))
                || ($navItem['key'] === 'articles' && in_array($currentPageKey, ['article-create', 'article-edit'], true))
                || ($navItem['key'] === 'modules' && str_starts_with($activeSection, 'module-'));
            $childActive = false;
            foreach ($children as $childItem) {
                if ($activeSection === $childItem['key'] || $currentPageKey === $childItem['key']) { $childActive = true; break; }
            }
            $expanded = $parentActive || $childActive;
        ?>
        <div class="admin-nav-group<?= $expanded ? ' expanded' : '' ?>">
            <a class="admin-nav-parent<?= $parentActive || $childActive ? ' active' : '' ?>" href="<?= cms_escape(CMS_BASE_PATH . $navItem['url']) ?>"<?= $parentActive && $children === [] ? ' aria-current="page"' : '' ?>>
                <?= cms_ui_icon($navItem['icon']) ?><span><?= cms_escape($navItem['label']) ?></span>
                <?php if ($children !== []): ?><span class="admin-nav-chevron" aria-hidden="true">⌄</span><?php endif; ?>
            </a>
            <?php if ($children !== [] && $expanded): ?>
            <div class="admin-nav-children">
                <?php foreach ($children as $childItem): ?>
                <?php $selectedChild = $activeSection === $childItem['key'] || $currentPageKey === $childItem['key']
                    || ($childItem['key'] === 'pages' && $currentPageKey === 'page-edit')
                    || ($childItem['key'] === 'articles' && $currentPageKey === 'article-edit'); ?>
                <a class="<?= $selectedChild ? 'active' : '' ?>" href="<?= cms_escape(CMS_BASE_PATH . $childItem['url']) ?>"<?= $selectedChild ? ' aria-current="page"' : '' ?>>
                    <span class="admin-nav-dot" aria-hidden="true"></span><span><?= cms_escape($childItem['label']) ?></span>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    <?php endforeach; ?>
    </nav>
    <div class="admin-sidebar-foot">ساخته شده توسط <a href="https://alikave.ir" target="_blank" rel="noopener noreferrer">علی کاوه</a></div>
</aside>
<div class="admin-main">
