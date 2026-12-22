<?php
declare(strict_types=1);

/**
 * Small, dependency-free Cloudflare REST API client.
 *
 * Pass the API token from the CMS private secret store at call time.
 * Never place tokens in this file, source control, or browser-side code.
 */

const CMS_CLOUDFLARE_API_BASE = 'https://api.cloudflare.com/client/v4/';
const CMS_CLOUDFLARE_MAX_RESPONSE_BYTES = 5242880;

function cms_cloudflare_api_request(
    string $token,
    string $method,
    string $endpoint,
    ?array $payload = null,
    array $query = []
): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL extension is required for Cloudflare API requests.');
    }
    if ($token === '' || strlen($token) > 4096 || preg_match('/[\r\n]/', $token)) {
        throw new InvalidArgumentException('Cloudflare API token is missing or invalid.');
    }

    $method = strtoupper(trim($method));
    if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        throw new InvalidArgumentException('Unsupported Cloudflare API method.');
    }

    $endpoint = ltrim(trim($endpoint), '/');
    if (
        $endpoint === '' ||
        str_contains($endpoint, '..') ||
        preg_match('/[\x00-\x20\x7f]/', $endpoint) ||
        preg_match('#^[a-z][a-z0-9+.-]*:#i', $endpoint) ||
        str_starts_with($endpoint, '//')
    ) {
        throw new InvalidArgumentException('Cloudflare API endpoint is invalid.');
    }

    foreach ($query as $key => $value) {
        if (!is_string($key) || $key === '' || (!is_scalar($value) && $value !== null)) {
            throw new InvalidArgumentException('Cloudflare API query parameters are invalid.');
        }
    }

    $url = CMS_CLOUDFLARE_API_BASE . $endpoint;
    if ($query !== []) {
        $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    $body = '';
    $headers = [
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
    ];
    if ($payload !== null) {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $headers[] = 'Content-Type: application/json';
    }

    $response = '';
    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('Could not initialize Cloudflare API request.');
    }

    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$response): int {
            if (strlen($response) + strlen($chunk) > CMS_CLOUDFLARE_MAX_RESPONSE_BYTES) {
                return 0;
            }
            $response .= $chunk;
            return strlen($chunk);
        },
    ];
    if ($payload !== null) {
        $options[CURLOPT_POSTFIELDS] = $body;
    }

    curl_setopt_array($handle, $options);
    $ok = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $error = curl_error($handle);
    curl_close($handle);

    if ($ok !== true) {
        throw new RuntimeException(
            $error !== '' ? 'Cloudflare API transport error: ' . $error : 'Cloudflare API request failed.'
        );
    }

    try {
        $decoded = json_decode($response, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('Cloudflare API returned invalid JSON.', 0, $exception);
    }
    if (!is_array($decoded)) {
        throw new RuntimeException('Cloudflare API returned an unexpected response.');
    }

    if ($status < 200 || $status >= 300 || ($decoded['success'] ?? false) !== true) {
        $messages = [];
        foreach (($decoded['errors'] ?? []) as $item) {
            if (is_array($item) && isset($item['message']) && is_string($item['message'])) {
                $messages[] = $item['message'];
            }
        }
        $detail = $messages !== [] ? implode('; ', $messages) : 'HTTP ' . $status;
        throw new RuntimeException('Cloudflare API error: ' . $detail);
    }

    return $decoded;
}
