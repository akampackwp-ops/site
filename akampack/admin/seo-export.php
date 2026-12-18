<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/modules/seo/package_service.php';

cms_admin_security_headers();
cms_require_permission('settings.manage');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$aiReady = ($_GET['mode'] ?? '') === 'ai';
try {
    $package = cms_seo_build_package(cms_auth_db(), $aiReady);
    $filename = 'kaveh-seo-' . ($aiReady ? 'ai-' : 'package-') . gmdate('Ymd-His') . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
        echo json_encode($package, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    }
} catch (Throwable $exception) {
    error_log('SEO package export failed: ' . $exception->getMessage());
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ساخت بسته سئو انجام نشد. گزارش خطا در گزارش PHP ثبت شده است.';
}
