<?php
declare(strict_types=1);

/**
 * Searches public web results and Wikipedia without requiring a separate search API key.
 * Search results are treated as untrusted; only exact returned HTTP(S) URLs can be linked.
 */
final class ExternalLinkResearch
{
    private int $timeout = 12;

    public function search(string $query): array
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query));
        if ($query === '') return [];

        $results = [];
        $this->searchDuckDuckGo($query, $results);
        $this->searchDuckDuckGo('site:digikala.com ' . $query, $results);
        $this->searchWikipedia($query, 'fa.wikipedia.org', $results);
        $this->searchWikipedia($query, 'en.wikipedia.org', $results);

        $unique = [];
        foreach ($results as $item) {
            $url = trim((string)($item['url'] ?? ''));
            if (!$this->isSafeExternalUrl($url) || !$this->isTrustedSource($url)) continue;
            $key = strtolower(rtrim($url, '/'));
            if (!isset($unique[$key])) $unique[$key] = $item;
            if (count($unique) >= 18) break;
        }
        return array_values($unique);
    }

    private function searchDuckDuckGo(string $query, array &$results): void
    {
        $url = 'https://html.duckduckgo.com/html/?q=' . rawurlencode($query);
        try {
            $html = $this->httpGet($url);
            if ($html === '') return;
            if (preg_match_all('/<a[^>]+class="[^"]*result__a[^"]*"[^>]+href="([^"]+)"[^>]*>(.*?)<\/a>/isu', $html, $matches, PREG_SET_ORDER)) {
                foreach (array_slice($matches, 0, 12) as $match) {
                    $href = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if (strpos($href, '//duckduckgo.com/l/?') !== false) {
                        $parts = parse_url($href);
                        parse_str((string)($parts['query'] ?? ''), $params);
                        $href = (string)($params['uddg'] ?? '');
                    }
                    $title = trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    if ($this->isSafeExternalUrl($href) && $title !== '') {
                        $results[] = ['title' => mb_substr($title, 0, 180, 'UTF-8'), 'url' => $href, 'source' => 'web'];
                    }
                }
            }
        } catch (Throwable $e) {
            // Search is optional; Wikipedia and publication can still proceed.
        }
    }

    private function searchWikipedia(string $query, string $domain, array &$results): void
    {
        $url = 'https://' . $domain . '/w/api.php?' . http_build_query([
            'action' => 'query',
            'list' => 'search',
            'srsearch' => $query,
            'srlimit' => 5,
            'format' => 'json',
        ]);
        try {
            $raw = $this->httpGet($url);
            $data = json_decode($raw, true);
            foreach (($data['query']['search'] ?? []) as $item) {
                $title = trim((string)($item['title'] ?? ''));
                if ($title === '') continue;
                $results[] = [
                    'title' => mb_substr($title, 0, 180, 'UTF-8'),
                    'url' => 'https://' . $domain . '/wiki/' . rawurlencode(str_replace(' ', '_', $title)),
                    'source' => 'wikipedia',
                ];
            }
        } catch (Throwable $e) {
            // Do not interrupt article publishing when a public source is unavailable.
        }
    }

    private function isPublicResolvedIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false || (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff")) return false;
        $flags = (strlen($packed) === 16 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4) | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
    }

    private function httpGet(string $url): string
    {
        if (!function_exists('curl_init')) return '';
        $parts = parse_url($url);
        $rawHost = strtolower((string)($parts['host'] ?? ''));
        if ($rawHost !== rtrim($rawHost, '.')) return '';
        $host = $rawHost;
        $allowedHosts = ['html.duckduckgo.com', 'fa.wikipedia.org', 'en.wikipedia.org'];
        if (!in_array($host, $allowedHosts, true) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') return '';
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $resolve = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
            if ($ip === '') continue;
            if (!$this->isPublicResolvedIp($ip)) return '';
            $resolve[] = $host . ':443:' . (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $ip . ']' : $ip);
        }
        if (!$resolve) return '';
        $maxResponseBytes = 2 * 1024 * 1024;
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_RESOLVE => array_values(array_unique($resolve)),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_USERAGENT => 'SmartMarketingAI/1.0 (automated relevant-source discovery)',
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/json'],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_MAXFILESIZE => $maxResponseBytes,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $maxResponseBytes): int {
                $length = strlen($chunk);
                if (strlen($body) + $length > $maxResponseBytes) return 0;
                $body .= $chunk;
                return $length;
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($ok !== true || $status < 200 || $status >= 300) return '';
        return $body;
    }

    /**
     * Strict allowlist: unknown domains are rejected rather than trusted just
     * because they appeared in search results. This is a trust filter, not a
     * claim that these domains have a particular DA/DR score.
     */
    private function isTrustedSource(string $url): bool
    {
        $host = strtolower(rtrim((string)parse_url($url, PHP_URL_HOST), '.'));
        if ($host === '') return false;

        // Trusted reference, public institutions, established technical media,
        // and major retailers; only link to these when the page is relevant.
        $trustedDomains = [
            'wikipedia.org',
            'britannica.com',
            'who.int',
            'nih.gov',
            'ncbi.nlm.nih.gov',
            'medlineplus.gov',
            'cdc.gov',
            'nasa.gov',
            'noaa.gov',
            'europa.eu',
            'gov.uk',
            'digikala.com',
            'zoomit.ir',
            'digiato.com',
            'isna.ir',
            'irna.ir',
            'tasnimnews.com',
            'mehrnews.com',
            'khanacademy.org',
            'mit.edu',
            'stanford.edu',
            'harvard.edu',
        ];
        foreach ($trustedDomains as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) return true;
        }

        // Public-sector and accredited academic domains are accepted by suffix.
        foreach (['.gov', '.edu', '.gov.ir', '.ac.ir', '.edu.ir'] as $suffix) {
            if (str_ends_with($host, $suffix)) return true;
        }

        return false;
    }

    private function isSafeExternalUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) return false;
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') return false;
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) return false;
        return true;
    }
}
