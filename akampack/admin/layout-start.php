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
    ['key' => 'settings', 'label' => 'تنظیمات', 'icon' => 'settings', 'permission' => 'settings.manage', 'url' => '/admin/settings.php'],
    ['key' => 'integrity', 'label' => 'سلامت محتوا', 'icon' => 'shield-check', 'permission' => 'settings.manage', 'url' => '/admin/content-integrity.php'],
    ['key' => 'multilingual-integrity', 'label' => 'سلامت ترجمه‌ها', 'icon' => 'languages', 'permission' => 'settings.manage', 'url' => '/admin/multilingual-integrity.php'],
    ['key' => 'media-integrity', 'label' => 'سلامت رسانه', 'icon' => 'image-check', 'permission' => 'settings.manage', 'url' => '/admin/media-integrity.php'],
    ['key' => 'pages', 'label' => 'برگه‌ها', 'icon' => 'files', 'permission' => 'content.manage', 'url' => '/admin/pages.php'],
    ['key' => 'articles', 'label' => 'مقالات', 'icon' => 'newspaper', 'permission' => 'content.manage', 'url' => '/admin/articles.php'],
    ['key' => 'social', 'label' => 'سوشال', 'icon' => 'share-2', 'permission' => 'content.manage', 'url' => '/admin/social.php'],
    ['key' => 'media', 'label' => 'رسانه', 'icon' => 'image', 'permission' => 'media.manage', 'url' => '/admin/media.php'],
    ['key' => 'menus', 'label' => 'منو', 'icon' => 'list', 'permission' => 'menus.manage', 'url' => '/admin/menus.php'],
    ['key' => 'footer', 'label' => 'فوتر', 'icon' => 'archive', 'permission' => 'menus.manage', 'url' => '/admin/footer.php'],
    ['key' => 'users', 'label' => 'کاربران', 'icon' => 'users', 'permission' => 'users.manage', 'url' => '/admin/users.php'],
    ['key' => 'github', 'label' => 'گیت‌هاب', 'icon' => 'github', 'permission' => 'settings.manage', 'url' => '/admin/github.php'],
    ['key' => 'seo', 'label' => 'سئو', 'icon' => 'search', 'permission' => 'settings.manage', 'url' => '/admin/seo.php'],
];
require_once dirname(__DIR__) . '/app/integrations.php';
// Social publishing is a core destination feature and remains visible when Content Studio is active.

// Add active module pages to the shared sidebar. Build the route from the
// validated slug rather than trusting a URL supplied by a module manifest.
try {
    foreach (cms_modules_catalog() as $moduleItem) {
        $manifest = $moduleItem['manifest'] ?? null;
        if (($moduleItem['status'] ?? '') !== 'active' || !is_array($manifest)) {
            continue;
        }
        $slug = $manifest['slug'] ?? null;
        $moduleName = $manifest['name'] ?? null;
        $permission = $manifest['admin_permission'] ?? 'settings.manage';
        if (!is_string($slug) || !cms_module_slug_valid($slug)
            || !is_string($moduleName) || trim($moduleName) === ''
            || !is_string($permission)) {
            continue;
        }
        // Language management belongs in Settings, not as a separate sidebar destination.
        if ($slug === 'multilingual') {
            continue;
        }
        $moduleIcons = [
            'chatbot' => 'message-circle',
            'content_studio' => 'pen-tool',
            'google_reports' => 'chart-no-axes-combined',
        ];
        $moduleLabels = [
            'google_reports' => 'تحلیل گوگل',
            'chatbot' => 'چت هوشمند',
        ];
        $adminNavigation[] = [
            'key' => 'module-' . $slug,
            'label' => $moduleLabels[$slug] ?? $moduleName,
            'icon' => $moduleIcons[$slug] ?? 'blocks',
            'permission' => $permission,
            'url' => '/admin/module.php?module=' . rawurlencode($slug),
        ];
    }
    // Keep the chatbot as the final sidebar destination when it is installed.
    $chatbotNavigation = [];
    $adminNavigation = array_values(array_filter(
        $adminNavigation,
        static function (array $item) use (&$chatbotNavigation): bool {
            if (($item['key'] ?? '') !== 'module-chatbot') return true;
            $chatbotNavigation[] = $item;
            return false;
        }
    ));
    foreach ($chatbotNavigation as $chatbotItem) {
        $adminNavigation[] = $chatbotItem;
    }
} catch (Throwable $moduleNavigationError) {
    error_log('CMS module sidebar navigation could not be loaded: ' . get_class($moduleNavigationError));
}
?>
<div class="admin-layout">
<aside class="admin-sidebar">
    <a class="admin-brand" href="<?= cms_escape(CMS_BASE_PATH . '/') ?>" target="_blank" rel="noopener noreferrer">مدیریت سامانه<small>مشاهده سایت <span aria-hidden="true">↗</span></small></a>
    <nav class="admin-nav" aria-label="ناوبری مدیریت">
    <?php foreach ($adminNavigation as $navItem): ?>
        <?php if (cms_user_has_permission((int) $adminUser['id'], $navItem['permission'])): ?>
        <?php
            $children = $navItem['children'] ?? [];
            $parentActive = $activeSection === $navItem['key']
                || ($navItem['key'] === 'pages' && in_array($currentPageKey, ['page-create', 'page-edit'], true))
                || ($navItem['key'] === 'articles' && in_array($currentPageKey, ['article-create', 'article-edit'], true));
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
