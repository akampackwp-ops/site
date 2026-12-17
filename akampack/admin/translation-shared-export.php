<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';

cms_admin_security_headers();
cms_require_permission('settings.manage');
$state = cms_module_state_read();
if (($state['multilingual']['status'] ?? null) !== 'active') {
    http_response_code(404);
    exit('ماژول چندزبانه فعال نیست.');
}
$locale = $_GET['locale'] ?? null;
if (!is_string($locale)) {
    http_response_code(400);
    exit('زبان مقصد معتبر نیست.');
}
try {
    $service = $GLOBALS['cms_module_services']['multilingual.translation.export_shared'] ?? null;
    if (!is_callable($service)) throw new RuntimeException('سرویس خروجی ترجمه مشترک در دسترس نیست.');
    $package = $service(cms_auth_db(), $locale);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="shared-translation-' . $locale . '.json"');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($package, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
} catch (Throwable $exception) {
    http_response_code(400);
    echo cms_escape($exception->getMessage());
}
