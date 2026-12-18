
<?php
set_time_limit(0);
ignore_user_abort(true);

$listFile = __DIR__ . '/socks5.txt';

echo '<!DOCTYPE html><html lang="fa" dir="rtl"><meta charset="UTF-8">';
echo '<title>تست SOCKS5</title>';
echo '<style>
body{font:14px Tahoma;background:#f5f6fa;padding:20px}
table{border-collapse:collapse;width:100%;background:white}
td,th{padding:9px;border:1px solid #ddd;text-align:center}
th{background:#222;color:white}
.good{color:green}.bad{color:red}
</style>';

echo '<h3>تست اتصال SOCKS5 به تلگرام</h3>';

if (!extension_loaded('curl')) {
    exit('خطا: افزونه cURL فعال نیست.');
}

if (!file_exists($listFile)) {
    exit('فایل socks5.txt پیدا نشد.');
}

$proxies = array_slice(
    array_unique(array_filter(array_map('trim', file($listFile)))),
    0,
    30
);

echo '<table><tr><th>پراکسی</th><th>زمان</th><th>وضعیت</th></tr>';
flush();

foreach ($proxies as $proxy) {
    if (!preg_match('/^([a-zA-Z0-9.\-:\[\]]+):(\d+)$/', $proxy)) {
        continue;
    }

    $start = microtime(true);
    $ch = curl_init('https://api.telegram.org/');

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_PROXY => $proxy,
        CURLOPT_PROXYTYPE => CURLPROXY_SOCKS5_HOSTNAME,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'SOCKS5-Test'
    ]);

    curl_exec($ch);

    $error = curl_error($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $elapsed = round((microtime(true) - $start) * 1000);

    $ok = ($error === '' && $http > 0);

    echo '<tr>';
    echo '<td>' . htmlspecialchars($proxy) . '</td>';
    echo '<td>' . $elapsed . ' ms</td>';
    echo '<td class="' . ($ok ? 'good' : 'bad') . '">';
    echo $ok ? 'اتصال برقرار - HTTP ' . $http : 'ناموفق';
    echo '</td></tr>';

    curl_close($ch);

    echo str_repeat(' ', 2048);
    flush();
}

echo '</table><h3>پایان بررسی</h3></html>';
