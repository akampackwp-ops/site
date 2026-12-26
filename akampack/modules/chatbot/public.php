<?php
declare(strict_types=1);

// Public, fixed-name assets must not depend on database availability or module runtime boot.
$asset = $_GET['asset'] ?? '';
if (is_string($asset) && in_array($asset, ['css', 'js', 'icon', 'icon-video'], true)) {
    $assets = [
        'css' => [__DIR__ . '/style.css', 'text/css; charset=utf-8', 3600],
        'js' => [__DIR__ . '/script.js', 'application/javascript; charset=utf-8', 3600],
        'icon' => [__DIR__ . '/img/icon.webp', 'image/webp', 86400],
        'icon-video' => [__DIR__ . '/img/icon.mp4', 'video/mp4', 86400],
    ];
    [$assetPath, $contentType, $maxAge] = $assets[$asset];
    if (!is_file($assetPath) || !is_readable($assetPath)) {
        http_response_code(404);
        exit;
    }
    $assetContents = @file_get_contents($assetPath);
    if (!is_string($assetContents)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $contentType);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=' . $maxAge);
    header('Content-Length: ' . (string) strlen($assetContents));
    echo $assetContents;
    exit;
}

if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) { http_response_code(503); exit; }
require_once dirname(__DIR__, 2) . '/app/module_manager.php';
cms_modules_sync();
require_once __DIR__ . '/lib.php';
require_once dirname(__DIR__, 2) . '/app/rate_limit.php';
$moduleState = cms_module_state_read();
if (($moduleState['chatbot']['status'] ?? '') !== 'active') { http_response_code(404); exit; }
if ($asset === 'version') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['version' => (string) (chatbot_config()['history_version'] ?? 1)]);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); http_response_code(405); exit; }
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store, private'); header('X-Content-Type-Options: nosniff');
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$fetchSite = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
if ($fetchSite === 'cross-site') { http_response_code(403); echo json_encode(['error' => 'درخواست بین‌سایتی مجاز نیست.'], JSON_UNESCAPED_UNICODE); exit; }
if ($origin !== '') {
    $originParts = parse_url($origin);
    $hostHeader = (string)($_SERVER['HTTP_HOST'] ?? '');
    $hostParts = parse_url('//' . $hostHeader);
    $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
    $expectedScheme = ($https !== '' && $https !== 'off' && $https !== '0') ? 'https' : 'http';
    $expectedHost = is_array($hostParts) ? strtolower((string)($hostParts['host'] ?? '')) : '';
    $originHost = is_array($originParts) ? strtolower((string)($originParts['host'] ?? '')) : '';
    $originScheme = is_array($originParts) ? strtolower((string)($originParts['scheme'] ?? '')) : '';
    $expectedPort = is_array($hostParts) && isset($hostParts['port']) ? (int)$hostParts['port'] : ($expectedScheme === 'https' ? 443 : 80);
    $originPort = is_array($originParts) && isset($originParts['port']) ? (int)$originParts['port'] : ($originScheme === 'https' ? 443 : 80);
    $validOrigin = is_array($originParts)
        && in_array($originScheme, ['http', 'https'], true)
        && $originScheme === $expectedScheme
        && $originHost !== ''
        && hash_equals($expectedHost, $originHost)
        && $originPort === $expectedPort
        && !array_key_exists('user', $originParts) && !array_key_exists('pass', $originParts) && !array_key_exists('query', $originParts) && !array_key_exists('fragment', $originParts)
        && in_array($originParts['path'] ?? '', ['', '/'], true);
    if (!$validOrigin) { http_response_code(403); echo json_encode(['error' => 'درخواست نامعتبر است.'], JSON_UNESCAPED_UNICODE); exit; }
}
$contentType = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));
if ($contentType !== 'application/json') { http_response_code(415); echo json_encode(['error' => 'نوع محتوای درخواست معتبر نیست.'], JSON_UNESCAPED_UNICODE); exit; }
$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 12000) { http_response_code(413); echo json_encode(['error' => 'حجم درخواست بیش از حد مجاز است.'], JSON_UNESCAPED_UNICODE); exit; }
$raw = file_get_contents('php://input',false,null,0,12001);
if (!is_string($raw)) { http_response_code(400); echo json_encode(['error' => 'خواندن درخواست ممکن نیست.'], JSON_UNESCAPED_UNICODE); exit; }
if (strlen($raw) > 12000) { http_response_code(413); echo json_encode(['error' => 'حجم درخواست بیش از حد مجاز است.'], JSON_UNESCAPED_UNICODE); exit; }
$data = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($data)) { http_response_code(400); echo json_encode(['error' => 'درخواست معتبر نیست.']); exit; }
try {
    $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP);
    if (!is_string($ip)) { http_response_code(400); echo json_encode(['error' => 'نشانی درخواست معتبر نیست.']); exit; }
    $ipHash = hash_hmac('sha256', $ip, cms_rate_limit_secret());
    $pdo = chatbot_db();
    $stmt = $pdo->prepare("INSERT INTO mod_chatbot_rate_limits (ip_hash, window_started_at, attempts) VALUES (:ip, UTC_TIMESTAMP(), 1)
        ON DUPLICATE KEY UPDATE attempts = IF(window_started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE), 1, attempts + 1),
        window_started_at = IF(window_started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE), UTC_TIMESTAMP(), window_started_at)");
    $stmt->execute(['ip' => $ipHash]);
    $check = $pdo->prepare('SELECT attempts FROM mod_chatbot_rate_limits WHERE ip_hash = :ip');
    $check->execute(['ip' => $ipHash]);
    $attempts = (int)$check->fetchColumn();
    if ($attempts === 1 && hexdec(substr($ipHash, 0, 2)) === 0) {
        $pdo->exec('DELETE FROM mod_chatbot_rate_limits WHERE window_started_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) LIMIT 200');
    }
    if ($attempts > 15) { http_response_code(429); echo json_encode(['error' => 'تعداد درخواست‌ها بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.'], JSON_UNESCAPED_UNICODE); exit; }
    echo json_encode(chatbot_handle_question($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}
catch (InvalidArgumentException $e) { http_response_code(422); echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE); }
catch (Throwable $e) { error_log('Chatbot request failed: ' . get_class($e) . ' / ' . $e->getMessage()); http_response_code(503); echo json_encode(['error' => 'پاسخ‌گویی در حال حاضر ممکن نیست. اتصال هوش مصنوعی یا تنظیمات ماژول را بررسی کنید.'], JSON_UNESCAPED_UNICODE); }
