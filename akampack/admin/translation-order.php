<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';
require_once dirname(__DIR__) . '/modules/multilingual/order-chatgpt.php';

cms_admin_security_headers();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('settings.manage');
if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}
$state = cms_module_state_read();
if (($state['modules']['multilingual']['status'] ?? null) !== 'active') {
    http_response_code(404);
    exit('ماژول چندزبانه فعال نیست.');
}
try {
    $result = cms_multilingual_create_chatgpt_orders(cms_auth_db(), (int) $actor['id']);
    $query = http_build_query([
        'orders_created' => count($result['created']),
        'orders_failed' => count($result['failed']),
    ]);
    header('Location: ' . CMS_BASE_PATH . '/admin/translations.php?' . $query, true, 303);
    exit;
} catch (Throwable $exception) {
    error_log('Multilingual ChatGPT order creation failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException
        ? $exception->getMessage()
        : 'ساخت سفارش ترجمه انجام نشد. گزارش خطای سرور را بررسی کنید.';
}
