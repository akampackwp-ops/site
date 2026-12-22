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
        CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 120, CURLOPT_FOLLOWLOCATION => false,
        // Match the Worker health check: this hosting environment is validated over IPv4.
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Gateway-Key: ' . $key],
        CURLOPT_MAXFILESIZE => 9 * 1024 * 1024,
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    $errorNumber = (int)curl_errno($ch);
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
        $transport = $error !== '' ? ' ' . $error . ' [cURL ' . $errorNumber . ']' : ' HTTP ' . $status;
        if ($errorNumber === CURLE_OPERATION_TIMEDOUT) $transport .= '؛ اتصال به Worker در مهلت اتصال برقرار نشد؛ وضعیت شبکه خروجی هاست و دسترسی IPv4 باید بررسی شود.';
        throw new RuntimeException('ارتباط با Cloudflare Google Proxy ناموفق بود.' . $transport . ($detail !== '' ? '؛ ' . $detail : ''));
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


/**
 * Send several independent Google API calls concurrently through the Worker.
 * Each upstream request still passes the Worker allowlist and shared gateway auth.
 */
function cms_google_proxy_multi_request(array $requests, string $accessToken = '', int $concurrency = 5): array
{
    if (!$requests) return [];
    $config = cms_cloudflare_settings_read();
    $worker = rtrim((string)($config['worker_url'] ?? ''), '/');
    $key = (string)($config['telegram_gateway_key'] ?? '');
    if ($worker === '' || $key === '') {
        throw new RuntimeException('اتصال Google Proxy کامل نیست؛ آدرس Worker و کلید مشترک Gateway را در تنظیمات اتصالات وارد کنید.');
    }
    if (!function_exists('curl_multi_init')) {
        $results = [];
        foreach ($requests as $id => $request) {
            try {
                $results[$id] = cms_google_proxy_request(
                    (string)($request['url'] ?? ''),
                    (string)($request['method'] ?? 'GET'),
                    is_array($request['body'] ?? null) ? $request['body'] : null,
                    $accessToken
                );
            } catch (Throwable $e) {
                $results[$id] = ['_error' => mb_substr($e->getMessage(), 0, 500)];
            }
        }
        return $results;
    }

    // Keep outbound pressure on shared hosting bounded; reports must not
    // open a large burst of simultaneous connections to the Worker.
    $concurrency = max(1, min(4, $concurrency));
    $results = [];
    foreach (array_chunk($requests, $concurrency, true) as $batch) {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($batch as $id => $request) {
            $url = (string)($request['url'] ?? '');
            $method = strtoupper((string)($request['method'] ?? (isset($request['body']) ? 'POST' : 'GET')));
            $parts = parse_url($url);
            $allowed = ['www.googleapis.com', 'analyticsadmin.googleapis.com', 'analyticsdata.googleapis.com', 'searchconsole.googleapis.com'];
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || (int)($parts['port'] ?? 443) !== 443 ||
                isset($parts['user']) || isset($parts['pass']) || !in_array(strtolower((string)($parts['host'] ?? '')), $allowed, true) ||
                !in_array($method, ['GET', 'POST'], true)) {
                $results[$id] = ['_error' => 'نشانی یا روش درخواست گروهی Google معتبر نیست.'];
                continue;
            }
            $payload = ['url' => $url, 'method' => $method, 'access_token' => $accessToken];
            if ($method === 'POST') $payload['body'] = is_array($request['body'] ?? null) ? $request['body'] : [];
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $ch = curl_init($worker . '/google-proxy');
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 90, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Gateway-Key: ' . $key],
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$id] = $ch;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running && $status === CURLM_OK) {
                $selected = curl_multi_select($multi, 0.5);
                if ($selected === -1) usleep(1000);
            }
        } while ($running && $status === CURLM_OK);

        foreach ($handles as $id => $ch) {
            $raw = curl_multi_getcontent($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            $envelope = is_string($raw) ? json_decode($raw, true) : null;
            if ($http === 0 || $error !== '') {
                // Some hosting/libcurl combinations complete multi handles without
                // receiving an HTTP response. Retry through the proven single path
                // so the report gets a useful transport error or a valid response.
                try {
                    $results[$id] = cms_google_proxy_request(
                        (string)($batch[$id]['url'] ?? ''),
                        (string)($batch[$id]['method'] ?? (isset($batch[$id]['body']) ? 'POST' : 'GET')),
                        is_array($batch[$id]['body'] ?? null) ? $batch[$id]['body'] : null,
                        $accessToken
                    );
                } catch (Throwable $retryError) {
                    $detail = $retryError->getMessage();
                    if ($detail === '') $detail = $error !== '' ? $error : ('HTTP ' . $http);
                    $results[$id] = ['_error' => 'Cloudflare Google Proxy (تلاش مجدد تک‌درخواستی): ' . mb_substr($detail, 0, 400)];
                }
            } elseif ($http !== 200 || !is_array($envelope) || !is_string($envelope['body'] ?? null)) {
                $detail = $error !== '' ? $error : ('HTTP ' . $http);
                $results[$id] = ['_error' => 'Cloudflare Google Proxy: ' . mb_substr($detail, 0, 350)];
            } else {
                $data = json_decode($envelope['body'], true);
                if (!is_array($data)) $results[$id] = ['_error' => 'پاسخ Google API از طریق Cloudflare JSON معتبر نیست.'];
                elseif ((int)($envelope['status'] ?? 0) < 200 || (int)($envelope['status'] ?? 0) >= 300) {
                    $message = (string)($data['error']['message'] ?? $data['error_description'] ?? 'Google API request failed.');
                    $results[$id] = ['_error' => 'Google API: ' . $message . ' [HTTP ' . (int)$envelope['status'] . ']'];
                } else $results[$id] = $data;
            }
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
    }
    return $results;
}
