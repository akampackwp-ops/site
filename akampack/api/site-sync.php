<?php
declare(strict_types=1);

define('CMS_SKIP_MODULE_BOOT', true);
require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/site_sync.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['POST'], true)) {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Content-Type: application/json; charset=utf-8');

$length = filter_var($_SERVER['CONTENT_LENGTH'] ?? null, FILTER_VALIDATE_INT);
if ($length !== false && $length !== null && ($length < 0 || $length > CMS_SITE_SYNC_MAX_BODY)) {
    http_response_code(413);
    exit(json_encode(['ok'=>false,'message'=>'حجم درخواست همگام‌سازی بیش از حد مجاز است.'], JSON_UNESCAPED_UNICODE));
}
$body = file_get_contents('php://input', false, null, 0, CMS_SITE_SYNC_MAX_BODY + 1);
if (!is_string($body) || strlen($body) > CMS_SITE_SYNC_MAX_BODY) {
    http_response_code(413);
    exit(json_encode(['ok'=>false,'message'=>'حجم درخواست همگام‌سازی بیش از حد مجاز است.'], JSON_UNESCAPED_UNICODE));
}
try {
    $config = cms_site_sync_config_read();
    $action = is_string($_SERVER['HTTP_X_KAVEH_SYNC_ACTION'] ?? null) ? $_SERVER['HTTP_X_KAVEH_SYNC_ACTION'] : '';
    $authenticated = cms_site_sync_request_authenticate(
        (string) $config['shared_secret'],
        is_string($_SERVER['HTTP_X_KAVEH_SYNC_TIME'] ?? null) ? $_SERVER['HTTP_X_KAVEH_SYNC_TIME'] : '',
        is_string($_SERVER['HTTP_X_KAVEH_SYNC_NONCE'] ?? null) ? $_SERVER['HTTP_X_KAVEH_SYNC_NONCE'] : '',
        is_string($_SERVER['HTTP_X_KAVEH_SYNC_SIGNATURE'] ?? null) ? $_SERVER['HTTP_X_KAVEH_SYNC_SIGNATURE'] : '',
        $body
    );
    if (!$config['configured'] || !$authenticated) {
        http_response_code(401);
        exit(json_encode(['ok'=>false,'message'=>'احراز هویت سایت مقابل ناموفق بود.'], JSON_UNESCAPED_UNICODE));
    }
    if ($action === 'snapshot') {
        if ($body !== '') throw new InvalidArgumentException('درخواست دریافت اطلاعات باید خالی باشد.');
        $package = cms_site_sync_package_create(cms_auth_db());
        while (ob_get_level() > 0) ob_end_clean();
        header_remove('Content-Type');
        header('Content-Type: application/zip');
        header('Content-Length: ' . (string) $package['size']);
        header('Content-Disposition: attachment; filename="kaveh-site-sync.zip"');
        readfile($package['path']);
        @unlink($package['path']);
        exit;
    }
    if ($action === 'apply') {
        if ($body === '') throw new InvalidArgumentException('بسته همگام‌سازی خالی است.');
        $workspace = cms_site_sync_workspace();
        $path = $workspace['staging'] . DIRECTORY_SEPARATOR . 'incoming-' . bin2hex(random_bytes(16)) . '.zip';
        if (file_put_contents($path, $body, LOCK_EX) !== strlen($body)) throw new RuntimeException('ذخیره موقت بسته ناموفق بود.');
        try {
            $package = cms_site_sync_package_inspect($path);
            $overwrite = ($package['manifest']['overwrite'] ?? false) === true;
            $package['zip']->close();
            $pdo = cms_auth_db();
            $actorQuery = $pdo->query("SELECT u.id FROM users u INNER JOIN user_roles ur ON ur.user_id=u.id INNER JOIN role_permissions rp ON rp.role_id=ur.role_id INNER JOIN permissions p ON p.id=rp.permission_id WHERE u.status='active' AND p.slug='settings.manage' ORDER BY u.id LIMIT 1");
            $actorId = (int) $actorQuery->fetchColumn();
            if ($actorId < 1) throw new RuntimeException('کاربر مدیریتی مجاز برای دریافت اطلاعات پیدا نشد.');
            $result = cms_site_sync_package_apply($pdo, $path, $actorId, $overwrite);
        } finally {
            if (is_file($path) && !is_link($path)) @unlink($path);
        }
        echo json_encode(['ok'=>true,'message'=>'اطلاعات انتخاب‌شده دریافت شد.','result'=>$result], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    http_response_code(400);
    echo json_encode(['ok'=>false,'message'=>'عملیات همگام‌سازی شناخته‌شده نیست.'], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $exception) {
    http_response_code(422);
    echo json_encode(['ok'=>false,'message'=>$exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    error_log('Kaveh site sync API failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['ok'=>false,'message'=>'عملیات همگام‌سازی در سایت مقابل ناموفق بود.'], JSON_UNESCAPED_UNICODE);
}
