<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function api_test_openai_resolve(): array
{
    $host = 'api.openai.com';
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    $resolve = [];
    foreach (is_array($records) ? $records : [] as $record) {
        $ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
        if ($ip === '') continue;
        $flags = (strpos($ip, ':') !== false ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)
            | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (!filter_var($ip, FILTER_VALIDATE_IP, $flags)) {
            throw new RuntimeException('OpenAI API hostname resolved to a non-public IP.');
        }
        $resolve[] = $host . ':443:' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip);
    }
    $resolve = array_values(array_unique($resolve));
    if (!$resolve) throw new RuntimeException('OpenAI API public IP could not be verified.');
    return $resolve;
}

function api_test_response(int $status, bool $success, string $message, array $models = []): never
{
    http_response_code($status);
    echo json_encode(['success' => $success, 'message' => $message, 'models' => $models], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once APP_ROOT . '/app/helpers.php';
require_once APP_ROOT . '/app/security.php';
require_once APP_ROOT . '/app/auth.php';
require_once APP_ROOT . '/app/secret_store.php';

if (!$pdo instanceof PDO) api_test_response(503, false, 'اتصال دیتابیس برقرار نیست.');
auth_ensure_schema($pdo);
$user = auth_current_user($pdo);
if (!$user || ($user['role'] ?? '') !== 'admin') api_test_response(403, false, 'دسترسی غیرمجاز است.');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') api_test_response(405, false, 'روش درخواست معتبر نیست.');
$payload = json_decode((string) file_get_contents('php://input'), true);
$token = is_array($payload) && isset($payload['csrf_token']) && is_string($payload['csrf_token']) ? $payload['csrf_token'] : null;
if (!csrf_is_valid($token)) api_test_response(419, false, 'نشست یا اعتبار درخواست منقضی شده است؛ صفحه را تازه‌سازی کن.');

try {
    app_secrets_migrate_legacy($pdo);
    $apiKey = app_secret_get('openai_api_key');
    if (!is_string($apiKey) || trim($apiKey) === '') api_test_response(400, false, 'کلید OpenAI ذخیره نشده است.');
    if (!function_exists('curl_init')) api_test_response(500, false, 'افزونه cURL در PHP فعال نیست.');

    $allowedModels = ['gpt-6-luna', 'gpt-5.4-mini', 'gpt-4o-mini'];
    $models = [];
    for ($i = 1; $i <= 3; $i++) {
        $model = trim((string) app_secret_get('openai_model_priority_' . $i, $allowedModels[$i - 1]));
        if (!in_array($model, $allowedModels, true)) $model = $allowedModels[$i - 1];
        $models[] = $model;
    }

    $response = '';
    $maxResponseBytes = 3 * 1024 * 1024;
    $resolve = api_test_openai_resolve();
    $ch = curl_init('https://api.openai.com/v1/models');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RESOLVE => $resolve,
        CURLOPT_MAXFILESIZE => $maxResponseBytes,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . trim($apiKey), 'Accept: application/json'],
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, $maxResponseBytes): int {
            if (strlen($response) + strlen($chunk) > $maxResponseBytes) return 0;
            $response .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($ok !== true) {
        error_log('[API connection test] cURL: ' . $curlError);
        api_test_response(502, false, 'ارتباط سرور با api.openai.com برقرار نشد؛ اتصال اینترنت، DNS، SSL و تنظیمات cURL سرور را بررسی کن.');
    }

    $data = json_decode($response, true);
    if ($httpCode >= 200 && $httpCode < 300 && is_array($data) && isset($data['data']) && is_array($data['data'])) {
        $availableIds = [];
        foreach ($data['data'] as $item) if (is_array($item) && isset($item['id'])) $availableIds[] = (string) $item['id'];
        $modelResults = [];
        foreach ($models as $model) $modelResults[] = ['id' => $model, 'available' => in_array($model, $availableIds, true)];
        $availableCount = count(array_filter($modelResults, static function ($item) { return $item['available']; }));
        api_test_response(200, true, 'اتصال OpenAI برقرار است؛ ' . $availableCount . ' مدل از 3 مدل در فهرست مدل‌های قابل دسترس این کلید قرار دارند.', $modelResults);
    }

    $apiMessage = is_array($data) ? (string) ($data['error']['message'] ?? '') : '';
    if ($httpCode === 401) api_test_response(401, false, 'کلید API نامعتبر یا غیرفعال است.');
    if ($httpCode === 403) api_test_response(403, false, 'کلید به این سرویس دسترسی ندارد یا محدودیت دسترسی دارد.');
    if ($httpCode === 429) api_test_response(429, false, 'محدودیت درخواست یا اعتبار حساب API؛ وضعیت مصرف و پرداخت را بررسی کن.');
    error_log('[API connection test] HTTP ' . $httpCode . ': ' . substr($apiMessage, 0, 500));
    api_test_response(502, false, 'پاسخ API ناموفق بود (HTTP ' . $httpCode . '). جزئیات در لاگ خطای PHP ثبت شد.');
} catch (Throwable $e) {
    error_log('[API connection test] ' . $e->getMessage());
    api_test_response(500, false, 'خطای داخلی هنگام بررسی اتصال؛ لاگ خطای PHP را بررسی کن.');
}
