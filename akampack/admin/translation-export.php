<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';

cms_admin_security_headers();
cms_require_permission('settings.manage');
if (array_diff(array_keys($_GET), ['mode']) !== []
    || (isset($_GET['mode']) && (!is_string($_GET['mode']) || $_GET['mode'] !== 'ai'))) {
    http_response_code(400);
    exit('پارامترهای دریافت بسته ترجمه معتبر نیستند.');
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$state = cms_module_state_read();
if (($state['multilingual']['status'] ?? null) !== 'active') {
    http_response_code(404);
    exit('ماژول چندزبانه فعال نیست.');
}
$service = $GLOBALS['cms_module_services']['multilingual.translation.export_bundle'] ?? null;
if (!is_callable($service)) {
    http_response_code(503);
    exit('سرویس بسته یکپارچه ترجمه در دسترس نیست.');
}
try {
    $aiReady = ($_GET['mode'] ?? '') === 'ai';
    $package = $service(cms_auth_db());
    if ($aiReady) {
        $package['ai_ready'] = true;
        $package['ai_instructions'] = [
            'Complete every included translation package and shared segment.',
            'Preserve the exact JSON structure, format, schema, identifiers, locale values, paths, source text and source hashes.',
            'Translate naturally for the target locale; do not translate identifiers, URLs, hashes or technical keys.',
            'Return one valid UTF-8 JSON file with the same bundle structure, ready for import.',
            'Do not add content that is not present in the source package.',
        ];
    }
    $filename = 'kaveh-translation-' . ($aiReady ? 'ai-' : 'bundle-') . gmdate('Ymd-His') . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
        echo json_encode($package, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    }
} catch (Throwable $exception) {
    error_log('Multilingual bundle export failed: ' . $exception->getMessage());
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ساخت بسته ترجمه انجام نشد. گزارش خطا در گزارش PHP ثبت شده است.';
}
