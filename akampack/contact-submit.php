<?php
declare(strict_types=1);

define('CMS_SKIP_MODULE_BOOT', true);
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/settings_repository.php';

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    http_response_code(503);
    exit('سامانه در دسترس نیست.');
}

header('Cache-Control: no-store, private, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
$localeInput = is_string($_POST['_locale'] ?? null) ? strtolower(trim($_POST['_locale'])) : '';
$locale = preg_match('/\\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\\z/D', $localeInput) === 1 ? $localeInput : '';
if ($locale === '' && is_string($_SERVER['HTTP_REFERER'] ?? null) && is_string($_SERVER['HTTP_HOST'] ?? null)) {
    $referer = trim($_SERVER['HTTP_REFERER']);
    $refererHost = parse_url($referer, PHP_URL_HOST);
    $requestHost = parse_url('http://' . $_SERVER['HTTP_HOST'], PHP_URL_HOST);
    $refererPath = parse_url($referer, PHP_URL_PATH);
    if (is_string($refererHost) && is_string($requestHost)
        && strtolower($refererHost) === strtolower($requestHost)
        && is_string($refererPath)) {
        $pathSegments = array_values(array_filter(
            explode('/', trim($refererPath, '/')),
            static fn (string $segment): bool => $segment !== ''
        ));
        $basePath = defined('CMS_BASE_PATH') ? trim((string) CMS_BASE_PATH, '/') : '';
        if ($basePath !== '' && ($pathSegments[0] ?? '') === $basePath) {
            array_shift($pathSegments);
        }
        $refererLocale = strtolower(rawurldecode((string) ($pathSegments[0] ?? '')));
        $supportedMessageLocales = ['fa', 'en', 'ar', 'fr', 'ru', 'tr', 'zh'];
        $refererLanguage = explode('-', $refererLocale, 2)[0];
        if (preg_match('/\\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\\z/D', $refererLocale) === 1
            && in_array($refererLanguage, $supportedMessageLocales, true)) {
            $locale = $refererLocale;
        } else {
            // A same-origin page without a locale prefix is a Persian source page.
            $locale = 'fa';
        }
    }
}
if ($locale === '' && is_string($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null)
    && preg_match('/\\A\\s*([a-z]{2,3}(?:-[a-z0-9]{2,8})*)/i', $_SERVER['HTTP_ACCEPT_LANGUAGE'], $localeMatch) === 1) {
    $locale = strtolower($localeMatch[1]);
}
if ($locale === '') {
    $locale = 'fa';
}
$messages = [
    'fa' => [
        'sent' => 'درخواست شما با موفقیت ارسال شد. کارشناسان آکام‌پک با شما تماس می‌گیرند.',
        'failed' => 'ارسال درخواست انجام نشد. لطفاً دوباره تلاش کنید.',
        'missing' => 'ایمیل دریافت فرم تماس در تنظیمات سایت ثبت نشده است.',
        'invalid' => 'لطفاً اطلاعات فرم را بررسی و دوباره ارسال کنید.',
        'limited' => 'تعداد درخواست‌ها بیش از حد مجاز است. چند دقیقه دیگر دوباره تلاش کنید.',
        'method' => 'روش ارسال درخواست معتبر نیست.',
    ],
    'en' => [
        'sent' => 'Your request has been sent successfully. Our team will contact you.',
        'failed' => 'Your request could not be sent. Please try again.',
        'missing' => 'The contact form recipient email has not been configured.',
        'invalid' => 'Please check the form details and submit again.',
        'limited' => 'Too many requests. Please try again in a few minutes.',
        'method' => 'The request method is not allowed.',
    ],
    'ar' => [
        'sent' => 'تم إرسال طلبك بنجاح. سيتواصل معك فريقنا.',
        'failed' => 'تعذر إرسال طلبك. يرجى المحاولة مرة أخرى.',
        'missing' => 'لم يتم ضبط بريد استقبال نموذج الاتصال.',
        'invalid' => 'يرجى مراجعة بيانات النموذج وإعادة الإرسال.',
        'limited' => 'عدد الطلبات كبير جدًا. يرجى المحاولة بعد بضع دقائق.',
        'method' => 'طريقة إرسال الطلب غير مسموح بها.',
    ],
    'fr' => [
        'sent' => 'Votre demande a bien été envoyée. Notre équipe vous contactera.',
        'failed' => 'Votre demande n’a pas pu être envoyée. Veuillez réessayer.',
        'missing' => 'L’adresse e-mail de réception du formulaire n’est pas configurée.',
        'invalid' => 'Veuillez vérifier les informations du formulaire et réessayer.',
        'limited' => 'Trop de demandes. Veuillez réessayer dans quelques minutes.',
        'method' => 'La méthode de requête n’est pas autorisée.',
    ],
    'ru' => [
        'sent' => 'Ваш запрос успешно отправлен. Наши специалисты свяжутся с вами.',
        'failed' => 'Не удалось отправить запрос. Попробуйте ещё раз.',
        'missing' => 'Не указан адрес электронной почты для формы обратной связи.',
        'invalid' => 'Проверьте данные формы и отправьте её снова.',
        'limited' => 'Слишком много запросов. Повторите попытку через несколько минут.',
        'method' => 'Метод отправки запроса не разрешён.',
    ],
    'tr' => [
        'sent' => 'Talebiniz başarıyla gönderildi. Ekibimiz sizinle iletişime geçecek.',
        'failed' => 'Talebiniz gönderilemedi. Lütfen tekrar deneyin.',
        'missing' => 'İletişim formu alıcı e-posta adresi ayarlanmamış.',
        'invalid' => 'Lütfen form bilgilerini kontrol edip tekrar gönderin.',
        'limited' => 'Çok fazla istek gönderildi. Lütfen birkaç dakika sonra tekrar deneyin.',
        'method' => 'İstek yöntemi kabul edilmiyor.',
    ],
    'zh' => [
        'sent' => '请求已成功发送。我们的团队将与您联系。',
        'failed' => '请求发送失败，请重试。',
        'missing' => '尚未设置联系表单的接收邮箱。',
        'invalid' => '请检查表单信息并重新提交。',
        'limited' => '请求过于频繁，请几分钟后重试。',
        'method' => '不允许使用此请求方法。',
    ],
];
// Locale tags such as fa-IR and zh-CN use the primary language for messages.
$messageLocale = explode('-', $locale, 2)[0];
$t = $messages[$messageLocale] ?? $messages['en'];

$wantsJson = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
    || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
$respond = static function (bool $ok, string $message, int $status) use ($locale, $wantsJson): never {
    http_response_code($status);
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeLocale = htmlspecialchars($locale, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $backUrl = htmlspecialchars((defined('CMS_BASE_PATH') ? CMS_BASE_PATH : '') . '/', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        echo '<!doctype html><html lang="' . $safeLocale . '"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
            . ($ok ? 'Success' : 'Request error') . '</title><body><main><p>' . $safeMessage . '</p><a href="' . $backUrl . '">Back to website</a></main></body></html>';
    }
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $respond(false, $t['method'], 405);
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 16384) {
    $respond(false, $t['invalid'], 413);
}

// A filled honeypot is treated as accepted without sending mail.
if (is_string($_POST['_website'] ?? null) && trim($_POST['_website']) !== '') {
    $respond(true, $t['sent'], 200);
}

$ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP);
$rateFile = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'contact-form-rate-limit.json';
if (is_link($rateFile)) {
    error_log('Contact form rate-limit file unexpectedly became a symlink.');
    $respond(false, $t['failed'], 503);
}
$rateHandle = @fopen($rateFile, 'c+');
if ($rateHandle === false || !flock($rateHandle, LOCK_EX)) {
    if (is_resource($rateHandle)) fclose($rateHandle);
    error_log('Contact form rate-limit storage is unavailable.');
    $respond(false, $t['failed'], 503);
}
$rateRaw = stream_get_contents($rateHandle);
$rateData = is_string($rateRaw) ? json_decode($rateRaw, true) : [];
if (!is_array($rateData)) $rateData = [];
$now = time();
$rateKey = hash('sha256', CMS_INSTALLATION_ID . '|' . (is_string($ip) ? $ip : 'unknown'));
$attempts = array_values(array_filter(
    is_array($rateData[$rateKey] ?? null) ? $rateData[$rateKey] : [],
    static fn (mixed $timestamp): bool => is_int($timestamp) && $timestamp > $now - 600
));
if (count($attempts) >= 5) {
    flock($rateHandle, LOCK_UN);
    fclose($rateHandle);
    $respond(false, $t['limited'], 429);
}
$attempts[] = $now;
$rateData[$rateKey] = $attempts;
foreach ($rateData as $storedKey => $storedAttempts) {
    if (!is_array($storedAttempts)) {
        unset($rateData[$storedKey]);
        continue;
    }
    $storedAttempts = array_values(array_filter(
        $storedAttempts,
        static fn (mixed $timestamp): bool => is_int($timestamp) && $timestamp > $now - 600
    ));
    if ($storedAttempts === []) unset($rateData[$storedKey]);
    else $rateData[$storedKey] = $storedAttempts;
}
rewind($rateHandle);
ftruncate($rateHandle, 0);
fwrite($rateHandle, json_encode($rateData, JSON_UNESCAPED_SLASHES));
fflush($rateHandle);
if (function_exists('chmod')) @chmod($rateFile, 0600);
flock($rateHandle, LOCK_UN);
fclose($rateHandle);

$name = is_string($_POST['نام و نام خانوادگی'] ?? null) ? trim($_POST['نام و نام خانوادگی']) : '';
$phone = is_string($_POST['شماره همراه'] ?? null) ? trim($_POST['شماره همراه']) : '';
$topic = is_string($_POST['موضوع'] ?? null) ? trim($_POST['موضوع']) : '';
$email = is_string($_POST['ایمیل'] ?? null) ? trim($_POST['ایمیل']) : '';
$message = is_string($_POST['متن پیام'] ?? null) ? trim($_POST['متن پیام']) : '';

if ($name === '' || strlen($name) > 320 || $phone === '' || strlen($phone) > 80
    || $topic === '' || strlen($topic) > 240 || $message === '' || strlen($message) > 12000
    || ($email !== '' && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false))) {
    $respond(false, $t['invalid'], 422);
}

try {
    $settings = cms_settings_repository_get(cms_db($config));
    $recipient = is_string($settings['contact_form_email'] ?? null) ? trim($settings['contact_form_email']) : '';
} catch (Throwable $exception) {
    error_log('Contact form settings could not be loaded: ' . get_class($exception));
    $respond(false, $t['failed'], 503);
}
if ($recipient === '' || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
    $respond(false, $t['missing'], 503);
}

$host = parse_url((string) ($config['site_origin'] ?? ''), PHP_URL_HOST);
if (!is_string($host) || preg_match('/\\A(?=.{1,253}\\z)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\\z/iD', $host) !== 1) {
    $host = is_string($_SERVER['HTTP_HOST'] ?? null) ? preg_replace('/:\\d+\\z/', '', $_SERVER['HTTP_HOST']) : '';
}
if (!is_string($host) || preg_match('/\\A(?=.{1,253}\\z)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\\z/iD', $host) !== 1) {
    $host = 'localhost.localdomain';
}
$sender = 'no-reply@' . $host;

$body = implode("\r\n", [
    'New contact form request',
    'Name: ' . $name,
    'Phone: ' . $phone,
    'Topic: ' . $topic,
    'Email: ' . ($email !== '' ? $email : '-'),
    '',
    'Message:',
    $message,
    '',
    'Source IP: ' . (is_string($ip) ? $ip : 'unknown'),
]);
$subject = '=?UTF-8?B?' . base64_encode('درخواست جدید از فرم تماس سایت') . '?=';
$headers = [
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'From: ' . $sender,
];
if ($email !== '') {
    $headers[] = 'Reply-To: ' . $email;
}

try {
    $sent = mail($recipient, $subject, $body, implode("\r\n", $headers));
} catch (Throwable $exception) {
    error_log('Contact form mail transport failed: ' . get_class($exception));
    $sent = false;
}
if (!$sent) {
    error_log('Contact form mail() returned false; check the hosting mail transport configuration.');
    $respond(false, $t['failed'], 503);
}

$respond(true, $t['sent'], 200);
