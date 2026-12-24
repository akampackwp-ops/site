<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$adminCommon = file_get_contents($root . '/admin/assets/admin-common.css');
$dashboardCss = file_get_contents($root . '/admin/assets/admin.css');
$dashboardRoute = file_get_contents($root . '/admin/index.php');
$settingsRoute = file_get_contents($root . '/admin/settings.php');
$contentCss = file_get_contents($root . '/admin/assets/content.css');
$contentRoute = file_get_contents($root . '/admin/content.php');
$editorWorkspace = file_get_contents($root . '/admin/assets/editor-workspace.css');
$menuCss = file_get_contents($root . '/admin/assets/menus.css');
$footerCss = file_get_contents($root . '/admin/assets/footer-builder.css');
$visualEditorBaseCss = file_get_contents($root . '/admin/assets/visual-editor-base.css');
$menuRoute = file_get_contents($root . '/admin/menus.php');
$footerRoute = file_get_contents($root . '/admin/footer.php');
$contentEditorRoute = file_get_contents($root . '/admin/content-edit.php');
if (!is_string($adminCommon) || !is_string($dashboardCss) || !is_string($dashboardRoute) || !is_string($contentCss) || !is_string($contentRoute)
    || !is_string($settingsRoute) || !is_string($editorWorkspace) || !is_string($menuCss) || !is_string($footerCss)
    || !is_string($visualEditorBaseCss) || !is_string($menuRoute) || !is_string($footerRoute) || !is_string($contentEditorRoute)) {
    throw new RuntimeException('Admin CSS token test could not read its source files.');
}

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Admin CSS token test failed: ' . $message);
    }
};

$tokens = [
    '--admin-ink',
    '--admin-text',
    '--admin-muted',
    '--admin-line',
    '--admin-line-soft',
    '--admin-border',
    '--admin-surface',
    '--admin-canvas',
    '--admin-accent',
    '--admin-accent-link',
    '--admin-accent-soft',
];
foreach ($tokens as $token) {
    $assert(str_contains($adminCommon, $token . ':'), 'shared token is defined: ' . $token);
}
$assert(str_contains($contentCss, 'color:var(--admin-accent-link)') && str_contains($contentCss, 'background:var(--admin-accent-soft)'), 'content navigation uses shared accent tokens');
$assert(str_contains($adminCommon, 'body{margin:0;background:var(--admin-canvas);color:var(--admin-ink)'), 'admin shell canvas and text use shared tokens');
$assert(!str_contains($dashboardCss, '--ink:') && !str_contains($dashboardCss, '--muted:') && !str_contains($dashboardCss, '--line:'), 'dashboard does not redeclare legacy color tokens');
$assert(str_contains($dashboardCss, 'border-left:1px solid var(--admin-line)') && str_contains($dashboardCss, 'color:var(--admin-muted)'), 'dashboard shell uses shared line and muted tokens');
$assert(str_contains($dashboardCss, 'background:var(--admin-surface)') && str_contains($dashboardCss, 'color:var(--admin-ink)'), 'dashboard surfaces and account controls use shared surface and ink tokens');
$assert(str_contains($dashboardCss, 'color:var(--admin-text)') && str_contains($dashboardCss, 'background:var(--admin-accent-soft)'), 'dashboard navigation uses shared text and accent surface tokens');
$assert(str_contains($dashboardCss, 'background:var(--admin-line-soft);color:var(--admin-muted)'), 'dashboard status chips use shared subtle surface and muted tokens');
$assert(str_contains($dashboardCss, 'border:1px dashed var(--admin-border)'), 'dashboard empty state uses shared border token');
$commonDashboardPosition = strpos($settingsRoute, '/admin/assets/admin-common.css');
$dashboardPosition = strpos($settingsRoute, '/admin/assets/settings.css');
$assert(str_contains($dashboardRoute, '/admin/settings.php?tab=status') && $commonDashboardPosition !== false && $dashboardPosition !== false && $commonDashboardPosition < $dashboardPosition, 'admin entry redirects to the settings page, which loads shared tokens before page styles');
$assert(str_contains($adminCommon, '.back{color:var(--admin-accent-link)'), 'admin back links use the shared link token');
$assert(str_contains($adminCommon, '--admin-surface:#fff') && str_contains($adminCommon, '--admin-line:#e2e8ec'), 'shared admin foundation defines the surface and border tokens');
$assert(str_contains($adminCommon, 'outline:2px solid var(--admin-accent-link)'), 'base keyboard focus uses the shared accent token');
$shellTokens = [
    '--admin-shell-canvas', '--admin-shell-scroll-track', '--admin-shell-scroll-thumb',
    '--admin-shell-scroll-hover', '--admin-sidebar-start', '--admin-sidebar-end',
    '--admin-sidebar-text', '--admin-sidebar-muted', '--admin-sidebar-link',
    '--admin-sidebar-active', '--admin-sidebar-active-text', '--admin-sidebar-account',
    '--admin-sidebar-account-link', '--admin-sidebar-foot', '--admin-sidebar-foot-link',
    '--admin-sidebar-highlight', '--admin-sidebar-panel', '--admin-sidebar-border',
    '--admin-sidebar-border-soft', '--admin-sidebar-panel-border', '--admin-sidebar-subtle',
    '--admin-sidebar-parent-active', '--admin-sidebar-parent-border', '--admin-sidebar-child-border',
    '--admin-sidebar-child-active', '--admin-sidebar-dot', '--admin-sidebar-dot-active',
    '--admin-sidebar-dot-ring', '--admin-back-link',
];
foreach ($shellTokens as $token) {
    $assert(str_contains($adminCommon, $token . ':'), 'shared shell token is defined: ' . $token);
}
$assert(str_contains($adminCommon, 'background:linear-gradient(165deg,var(--admin-sidebar-start),var(--admin-sidebar-end))'), 'sidebar gradient uses shared shell tokens');
$assert(str_contains($adminCommon, 'scrollbar-color:var(--admin-shell-scroll-thumb) var(--admin-shell-scroll-track)'), 'admin scrollbar uses shared shell tokens');
$assert(str_contains($adminCommon, '.admin-nav a.active{background:var(--admin-sidebar-active)'), 'active navigation uses shared shell tokens');
$assert(str_contains($adminCommon, '.admin-layout .back{color:var(--admin-back-link)}'), 'admin layout back link uses shared shell token');

$formTokens = [
    '--admin-control-border', '--admin-control-text', '--admin-placeholder',
    '--admin-control-hover', '--admin-focus', '--admin-focus-soft',
    '--admin-disabled-surface', '--admin-disabled-text', '--admin-label',
    '--admin-check', '--admin-button', '--admin-button-hover',
    '--admin-danger', '--admin-danger-hover',
];
foreach ($formTokens as $token) {
    $assert(str_contains($adminCommon, $token . ':'), 'shared form token is defined: ' . $token);
}
$assert(str_contains($adminCommon, 'border:1px solid var(--admin-control-border)'), 'form controls use the shared control border token');
$assert(str_contains($adminCommon, 'box-shadow:0 0 0 3px var(--admin-focus-soft)'), 'form focus uses the shared focus surface token');
$assert(str_contains($adminCommon, 'accent-color:var(--admin-check)'), 'checkboxes and radios use the shared accent token');
$assert(str_contains($adminCommon, 'background:var(--admin-button)') && str_contains($adminCommon, 'background:var(--admin-danger)'), 'form actions use shared action color tokens');

$assert(str_contains($contentCss, 'border:1px solid var(--admin-line)') && str_contains($contentCss, 'color:var(--admin-muted)'), 'content surfaces and metadata use shared line and muted tokens');
$assert(str_contains($contentCss, 'background:var(--admin-surface);border:1px solid var(--admin-line)'), 'content panels use the shared surface token');
$assert(str_contains($contentCss, 'border:1px solid var(--admin-control-border)') && str_contains($contentCss, 'background:var(--admin-surface);color:var(--admin-ink)'), 'content form fields reuse shared control and surface tokens');
$assert(str_contains($contentCss, 'accent-color:var(--admin-accent-link)'), 'content selection controls use the shared accent token');
$assert(str_contains($contentCss, 'color:var(--admin-accent-link);font-size:11px;font-weight:500'), 'content view links use the shared link token');

$assert(substr_count($contentCss, '.content-actions{') === 1, 'content action base styles are declared once without losing responsive modifiers');
$commonPosition = strpos($contentRoute, '/admin/assets/admin-common.css');
$contentPosition = strpos($contentRoute, '/admin/assets/content.css');
$assert($commonPosition !== false && $contentPosition !== false && $commonPosition < $contentPosition, 'shared admin tokens load before content component styles');
$sharedTokens = ['--admin-ink:', '--admin-text:', '--admin-muted:', '--admin-line:', '--admin-line-soft:', '--admin-border:', '--admin-surface:', '--admin-canvas:', '--admin-accent:', '--admin-accent-link:', '--admin-accent-soft:', '--admin-success:', '--admin-success-soft:'];
foreach ($sharedTokens as $token) {
    $assert(str_contains($editorWorkspace, $token), 'shared editor workspace defines token: ' . $token);
}
$assert(str_contains($menuCss, 'color:var(--admin-muted)') && str_contains($menuCss, 'border:1px solid var(--admin-border)'), 'menu workspace uses shared text and border tokens');
$assert(str_contains($menuCss, 'background:var(--admin-canvas);color:var(--admin-ink)'), 'menu editor canvas and text use shared tokens');
$assert(str_contains($menuCss, 'background:#fff;color:#243b49') && str_contains($menuCss, 'border:1px solid var(--admin-border)'), 'menu HTML editor surface uses a white canvas and shared border token');
$assert(str_contains($footerCss, 'background:var(--admin-canvas);color:var(--admin-ink)'), 'footer editor canvas and text use shared tokens');
$assert(str_contains($footerCss, 'background:var(--admin-surface)'), 'footer preview surface uses shared surface token');
$assert(str_contains($visualEditorBaseCss, 'background:var(--admin-canvas)') && str_contains($visualEditorBaseCss, 'outline:2px solid var(--admin-focus)'), 'visual editor foundation uses shared canvas and focus tokens');
$assert(str_contains($menuRoute, 'menus.css?v=menu-display-icons-3-20261223') && str_contains($footerRoute, 'footer-builder.css?v=footer-builder-menu-parity-3-20261223') && str_contains($menuRoute, 'visual-editor-base.css?v=visual-editor-tokens-2-20261221') && str_contains($footerRoute, 'visual-editor-base.css?v=visual-editor-tokens-2-20261221'), 'menu and footer routes refresh tokenized stylesheet caches');

$assert(str_contains($footerCss, 'color:var(--admin-muted)') && str_contains($footerCss, 'background:var(--admin-success)'), 'footer workspace uses shared muted and action tokens');
$assert(str_contains($menuRoute, 'editor-workspace.css?v=workspace-9-20261223') && str_contains($footerRoute, 'editor-workspace.css?v=workspace-9-20261223') && str_contains($contentEditorRoute, 'editor-workspace.css?v=workspace-date-control-10-20261224'), 'all editor routes request the shared token stylesheet version');


echo 'Admin CSS token tests passed (' . $assertions . " assertions).\\n";
