<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$modules = [
    'content_studio' => [
        'admin.php', 'asset.php', 'lib.php', 'module.php', 'publisher.php',
        'social.php', 'worker.php', 'style.css', 'script.js',
    ],
    'google_reports' => [
        'admin.php', 'asset.php', 'google.php', 'lib.php', 'module.php',
        'worker.php', 'style.css', 'script.js',
    ],
];

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

foreach ($modules as $slug => $requiredFiles) {
    $directory = $root . '/modules/' . $slug;
    $manifestPath = $directory . '/module.json';
    $assert(is_file($manifestPath) && !is_link($manifestPath), "{$slug}: manifest exists and is not a symlink");
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 32, JSON_THROW_ON_ERROR);
    $assert(is_array($manifest) && !array_is_list($manifest), "{$slug}: manifest is an object");
    $assert(($manifest['slug'] ?? null) === $slug, "{$slug}: manifest slug matches its directory");
    $assert(($manifest['api'] ?? null) === 1, "{$slug}: supported module API");
    $assert(($manifest['entry'] ?? null) === 'module.php', "{$slug}: valid entrypoint");
    $expectedPermission = $slug === 'content_studio' ? 'content.manage' : 'settings.manage';
    $assert(($manifest['admin_permission'] ?? null) === $expectedPermission, "{$slug}: declares its own admin permission");
    foreach (['routes', 'services', 'permissions', 'tables'] as $field) {
        $assert(isset($manifest[$field]) && is_array($manifest[$field]) && array_is_list($manifest[$field]), "{$slug}: {$field} is a list");
    }
    foreach ($requiredFiles as $file) {
        $path = $directory . '/' . $file;
        $assert(is_file($path) && !is_link($path), "{$slug}: {$file} exists and is not a symlink");
        $assert(realpath(dirname($path)) === realpath($directory), "{$slug}: {$file} stays inside its module directory");
    }
}

$router = (string) file_get_contents($root . '/admin/modules.php');
$assert(strpos($router, '$user = cms_require_login();') < strpos($router, "isset(\$_GET['module'])"), 'module dispatch authenticates before loading a module');
$assert(strpos($router, "\$user = cms_require_permission('settings.manage');") > strpos($router, "isset(\$_GET['module'])"), 'module catalog remains restricted to settings managers');
$assert(str_contains($router, '$user = cms_require_permission($modulePermission);'), 'router enforces the manifest admin permission');
$moduleManager = (string) file_get_contents($root . '/app/module_manager.php');
$assert(str_contains($moduleManager, "!is_file(\$manifestPath)"), 'module discovery ignores unrelated directories without module.json');
$assert(str_contains($moduleManager, "\$GLOBALS['cms_module_boot_errors']"), 'module boot failures are isolated and recorded');
$assert(str_contains($moduleManager, 'CMS module state could not be loaded'), 'corrupt module state does not abort CMS bootstrap');
$assert(str_contains($moduleManager, 'genuine broken installation'), 'missing installed packages remain visible to administrators');
$assert(str_contains($moduleManager, 'Publish a module\'s registrations only after all of its entries'), 'module registries are published atomically per module');

$contentLib = (string) file_get_contents($root . '/modules/content_studio/lib.php');
$assert(str_contains($contentLib, '$deliveryName!==$id.\'.json\''), 'Content Studio verifies delivery filename against order ID');
$assert(str_contains($contentLib, 'delivery-sync.lock'), 'Content Studio serializes concurrent delivery imports');
$assert(str_contains($contentLib, "(\$order['order_id']??null)!==\$orderId"), 'Content Studio binds a delivery to its original order ID');
$assert(str_contains($contentLib, "content_studio_sync():array"), 'Content Studio sync entrypoint exists');

$googleAdmin = (string) file_get_contents($root . '/modules/google_reports/admin.php');
$assert(str_contains($googleAdmin, "cms_require_permission('settings.manage')"), 'Google Reports checks settings permission inside its entrypoint');
$googleLib = (string) file_get_contents($root . '/modules/google_reports/lib.php');
$assert(str_contains($googleLib, 'google_reports_sync_deliveries_unlocked'), 'Google Reports has a locked delivery import implementation');
$assert(str_contains($googleLib, 'delivery-sync.lock'), 'Google Reports serializes concurrent delivery imports');
$assert(str_contains($googleLib, "\$local['snapshot_id']"), 'Google Reports imports only analyses tied to a saved snapshot');
$seoService = (string) file_get_contents($root . '/modules/seo/package_service.php');
$assert(str_contains($seoService, "\$current['slug'] !== \$item['slug']"), 'SEO import rejects packages with changed slugs');
$assert(str_contains($seoService, "\$current['title'] !== \$item['title']"), 'SEO import rejects packages with changed titles');
$assert(str_contains($seoService, "\$current['status'] !== \$item['status']"), 'SEO import rejects packages with changed publication status');

echo "Module contract smoke checks passed: {$assertions} assertions.\n";
