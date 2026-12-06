<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function respond(int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, ['success' => false, 'message' => 'روش درخواست مجاز نیست.']);
}

$contentType = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
if (!str_contains($contentType, 'application/json')) {
    respond(415, ['success' => false, 'message' => 'نوع اطلاعات ارسالی معتبر نیست.']);
}

$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 12000) {
    respond(413, ['success' => false, 'message' => 'حجم اطلاعات ارسالی بیش از حد مجاز است.']);
}

$input = json_decode($raw, true);
if (!is_array($input)) {
    respond(400, ['success' => false, 'message' => 'اطلاعات فرم قابل خواندن نیست.']);
}

// Honeypot field for basic bot filtering.
if (!empty($input['website'])) {
    respond(200, ['success' => true, 'message' => 'درخواست ثبت شد.']);
}

function clean_text(mixed $value, int $max): string {
    if (!is_string($value)) return '';
    $value = trim(strip_tags($value));
    $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';
    return mb_substr($value, 0, $max, 'UTF-8');
}

$name = clean_text($input['name'] ?? '', 80);
$phone = preg_replace('/\D+/', '', clean_text($input['phone'] ?? '', 20)) ?? '';
$service = clean_text($input['service'] ?? '', 80);
$date = clean_text($input['date'] ?? '', 10);
$note = clean_text($input['note'] ?? '', 500);

if ($name === '' || mb_strlen($name, 'UTF-8') < 3) {
    respond(422, ['success' => false, 'message' => 'نام و نام خانوادگی را به‌درستی وارد کنید.']);
}
if (!preg_match('/^09\d{9}$/', $phone)) {
    respond(422, ['success' => false, 'message' => 'شماره موبایل معتبر نیست.']);
}
if ($service === '') {
    respond(422, ['success' => false, 'message' => 'لطفاً خدمت موردنظر را انتخاب کنید.']);
}
if ($date !== '') {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $dateParts)
        || !checkdate((int) $dateParts[2], (int) $dateParts[3], (int) $dateParts[1])) {
        respond(422, ['success' => false, 'message' => 'تاریخ واردشده معتبر نیست.']);
    }
    if ($date < date('Y-m-d')) {
        respond(422, ['success' => false, 'message' => 'تاریخ پیشنهادی نمی‌تواند در گذشته باشد.']);
    }
}

$storageDir = dirname(__DIR__) . '/private-data';
if (!is_dir($storageDir) && !mkdir($storageDir, 0750, true) && !is_dir($storageDir)) {
    respond(500, ['success' => false, 'message' => 'ذخیره درخواست در حال حاضر ممکن نیست.']);
}
$rateFile = $storageDir . '/rate-' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown') . '.json';
$now = time();
$attempts = [];
if (is_file($rateFile)) {
    $attempts = json_decode((string) file_get_contents($rateFile), true) ?: [];
}
$attempts = array_values(array_filter($attempts, fn($time) => is_int($time) && $time > $now - 900));
if (count($attempts) >= 5) {
    respond(429, ['success' => false, 'message' => 'تعداد درخواست‌ها زیاد است. لطفاً کمی بعد دوباره تلاش کنید.']);
}
$attempts[] = $now;
file_put_contents($rateFile, json_encode($attempts), LOCK_EX);

$request = [
    'id' => bin2hex(random_bytes(6)),
    'created_at' => date('c'),
    'name' => $name,
    'phone' => $phone,
    'service' => $service,
    'preferred_date' => $date,
    'note' => $note,
    'status' => 'pending'
];

$dataFile = $storageDir . '/requests.jsonl';
$line = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
$handle = fopen($dataFile, 'ab');
if ($handle === false) {
    respond(500, ['success' => false, 'message' => 'ذخیره درخواست انجام نشد.']);
}
if (!flock($handle, LOCK_EX) || fwrite($handle, $line) === false) {
    flock($handle, LOCK_UN);
    fclose($handle);
    respond(500, ['success' => false, 'message' => 'ذخیره درخواست انجام نشد.']);
}
flock($handle, LOCK_UN);
fclose($handle);

// Load private settings from the account directory, outside public_html.
$configFile = dirname(__DIR__, 3) . '/dental-private/bale.php';
$baleConfig = is_file($configFile) ? require $configFile : [];
$token = is_array($baleConfig) ? trim((string) ($baleConfig['bale_bot_token'] ?? '')) : '';
$chatIds = [];
if (is_array($baleConfig)) {
    if (isset($baleConfig['bale_chat_ids']) && is_array($baleConfig['bale_chat_ids'])) {
        $chatIds = $baleConfig['bale_chat_ids'];
    } elseif (!empty($baleConfig['bale_chat_id'])) {
        $chatIds = [$baleConfig['bale_chat_id']];
    }
}
$chatIds = array_values(array_unique(array_filter(array_map(
    static fn($id) => trim((string) $id),
    $chatIds
), static fn($id) => $id !== '')));

// Send to every configured recipient. A failed delivery never discards the saved request.
if ($token !== '' && $chatIds !== [] && function_exists('curl_init')) {
    $message = "درخواست نوبت جدید\\n"
        . "کد پیگیری: {$request['id']}\\n"
        . "نام: {$name}\\n"
        . "موبایل: {$phone}\\n"
        . "خدمت: {$service}\\n"
        . "تاریخ پیشنهادی: " . ($date !== '' ? $date : 'تعیین نشده') . "\\n"
        . "توضیحات: " . ($note !== '' ? $note : 'ندارد');

    foreach ($chatIds as $chatId) {
        $ch = curl_init('https://tapi.bale.ai/bot' . rawurlencode($token) . '/sendMessage');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['chat_id' => $chatId, 'text' => $message], JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8
        ]);
        curl_exec($ch);
        curl_close($ch);
    }
}

respond(200, ['success' => true, 'request_id' => $request['id']]);