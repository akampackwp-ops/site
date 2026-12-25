<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';
$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$user = cms_require_login();

// Generic authenticated dispatcher: each module owns its page and assets.
// Each package owns its administration screen and enforces its declared capability.
// This dispatcher is not a module-management interface.
if (in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true) && isset($_GET['module'])) {
    $moduleSlug = $_GET['module'];
    if (!is_string($moduleSlug) || !cms_module_slug_valid($moduleSlug)) {
        http_response_code(404);
        exit('ماژول پیدا نشد.');
    }
    try {
        $moduleManifest = cms_module_manifest($moduleSlug);
        $modulePermission = (string) ($moduleManifest['admin_permission'] ?? 'settings.manage');
        $user = cms_require_permission($modulePermission);
        $route = parse_url((string) ($moduleManifest['admin_url'] ?? ''));
        $routeQuery = [];
        if (is_array($route) && isset($route['query'])) parse_str($route['query'], $routeQuery);
        if (!is_array($route) || ($route['path'] ?? '') !== '/admin/module.php'
            || ($routeQuery['module'] ?? null) !== $moduleSlug) {
            http_response_code(404);
            exit('مسیر مدیریتی این ماژول تعریف نشده است.');
        }
        $moduleState = cms_module_state_read();
        if (($moduleState[$moduleSlug]['status'] ?? null) !== 'active') {
            http_response_code(404);
            exit('ماژول فعال نیست.');
        }
        $moduleDirectory = cms_module_root() . DIRECTORY_SEPARATOR . $moduleSlug;
        if (isset($_GET['module_asset']) && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            http_response_code(405);
            header('Allow: GET');
            exit;
        }
        $entryName = isset($_GET['module_asset']) ? 'asset.php' : 'admin.php';
        $entryPath = $moduleDirectory . DIRECTORY_SEPARATOR . $entryName;
        if (is_link($moduleDirectory) || is_link($entryPath) || !is_file($entryPath)
            || realpath(dirname($entryPath)) !== realpath($moduleDirectory)) {
            http_response_code(404);
            exit('فایل این بخش در دسترس نیست.');
        }
        // Buffer module output until its entrypoint completes. If it throws after
        // rendering layout-start.php, discard that partial HTML before returning
        // the generic error response so headers can still be sent safely.
        $moduleBufferLevel = ob_get_level();
        ob_start();
        try {
            require $entryPath;
            while (ob_get_level() > $moduleBufferLevel) ob_end_flush();
        } catch (Throwable $moduleException) {
            while (ob_get_level() > $moduleBufferLevel) ob_end_clean();
            throw $moduleException;
        }
        exit;
    } catch (Throwable $exception) {
        $diagnosticId = 'MOD-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        error_log('Module admin dispatch failed [' . $diagnosticId . ']: ' . get_class($exception) . ' / ' . $exception->getMessage() . ' at ' . $exception->getFile() . ':' . $exception->getLine());
        if (!headers_sent()) http_response_code(500);
        $safeDiagnosticId = htmlspecialchars($diagnosticId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // Explicit, authenticated diagnostic mode helps administrators identify
        // local runtime failures that GitHub Actions cannot reproduce.
        if ($moduleSlug === 'google_reports' && ($_GET['module_debug'] ?? '') === '1') {
            $safeType = htmlspecialchars(get_class($exception), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeMessage = htmlspecialchars(substr($exception->getMessage(), 0, 1200), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeLocation = htmlspecialchars(basename($exception->getFile()) . ':' . $exception->getLine(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            header('Content-Type: text/plain; charset=utf-8');
            exit("Google Reports diagnostic\\nID: {$safeDiagnosticId}\\nType: {$safeType}\\nMessage: {$safeMessage}\\nLocation: {$safeLocation}");
        }
        exit('بخش درخواستی در دسترس نیست. شناسه خطا: ' . $safeDiagnosticId);
    }
}

http_response_code(404);
exit('صفحه موردنظر پیدا نشد.');
