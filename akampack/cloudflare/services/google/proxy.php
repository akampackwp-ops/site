<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/settings.php';

/** Send an allowlisted Google request through the shared Cloudflare Worker. */
function cms_google_proxy_request(string $url, string $method = 'GET', ?array $body = null, string $accessToken = '', ?array $form = null): array
{
    $config = cms_cloudflare_settings_read();
    $worker = rtrim((string)($config['worker_url'] ?? ''), '/');
    $key = (string)($config['telegram_gateway_key'] ?? '');
    if ($worker === '' || $key === '') {
        throw new RuntimeException('اتصال Google Proxy کامل نیست؛ آدرس Worker و کلید مشترک Gateway را در تنظیمات اتصالات وارد کنید.');
    }
    $payload = ['url' => $url, 'method' => strtoupper($method)];
    if ($form !== null) $payload['form'] = $form;
    else {
        $payload['access_token'] = $accessToken;
        if ($body !== null) $payload['body'] = $body;
    }
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $ch = curl_init($worker . '/google-proxy');
    if ($ch === false) throw new RuntimeException('ساخت درخواست Cloudflare Google Proxy ناموفق بود.');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 120, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Gateway-Key: ' . $key],
        CURLOPT_MAXFILESIZE => 9 * 1024 * 1024,
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if (!is_string($raw) || $status !== 200) {
        $detail = '';
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $detail = (string)($decoded['error'] ?? $decoded['message'] ?? '');
                if (isset($decoded['code']) && is_string($decoded['code'])) $detail .= ' [' . $decoded['code'] . ']';
                if (isset($decoded['buildId']) && is_string($decoded['buildId'])) $detail .= ' [build ' . $decoded['buildId'] . ']';
                if (isset($decoded['environment']) && is_string($decoded['environment'])) $detail .= ' [env ' . $decoded['environment'] . ']';
            }
        }
        throw new RuntimeException('ارتباط با Cloudflare Google Proxy ناموفق بود.' . ($error !== '' ? ' ' . $error : ' HTTP ' . $status) . ($detail !== '' ? '؛ ' . $detail : ''));
    }
    $envelope = json_decode($raw, true);
    if (!is_array($envelope) || !array_key_exists('status', $envelope) || !is_string($envelope['body'] ?? null)) {
        throw new RuntimeException('پاسخ Cloudflare Google Proxy معتبر نیست.');
    }
    $data = json_decode($envelope['body'], true);
    if (!is_array($data)) throw new RuntimeException('پاسخ Google API از طریق Cloudflare JSON معتبر نیست (HTTP ' . (int)$envelope['status'] . ').');
    if ((int)$envelope['status'] < 200 || (int)$envelope['status'] >= 300) {
        $message = (string)($data['error']['message'] ?? $data['error_description'] ?? $data['error'] ?? 'Google API request failed.');
        throw new RuntimeException('Google API: ' . $message . ' [HTTP ' . (int)$envelope['status'] . ']');
    }
    return $data;
}
