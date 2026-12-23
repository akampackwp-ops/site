<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/content_json.php';
require_once dirname(__DIR__, 2) . '/app/seo.php';

/**
 * Read-only, site-wide SEO audit. It never writes content or follows external URLs.
 * External reachability is deliberately reported as unverified: network checks
 * belong in a separately rate-limited worker, not an admin page request.
 */
function cms_seo_audit_text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen(preg_replace('/[\x80-\xBF]/', '', $value) ?? $value);
}

function cms_seo_audit_words(string $value): array
{
    $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = preg_replace('/[\x{200c}\x{200f}\x{200e}]/u', ' ', $value) ?? $value;
    preg_match_all('/[\p{L}\p{N}]+/u', $value, $matches);
    return $matches[0] ?? [];
}

/** Normalize Persian/Arabic text and return conservative topic tokens; this is not search-volume data. */
function cms_seo_audit_topic_tokens(string $value): array
{
    $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = strtr($value, [
        'ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ۀ' => 'ه', 'ة' => 'ه',
        'ـ' => '', '‌' => ' ', '‍' => ' ', '٠' => '0', '١' => '1', '٢' => '2',
        '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7',
        '٨' => '8', '٩' => '9', '۰' => '0', '۱' => '1', '۲' => '2',
        '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7',
        '۸' => '8', '۹' => '9',
    ]);
    $value = preg_replace('/[\\x{064B}-\\x{065F}\\x{0670}]/u', '', $value) ?? $value;
    $stopWords = [
        'از','به','با','در','برای','که','این','آن','را','و','یا','تا','یک','های',
        'است','شود','می','روی','بر','هم','اما','اگر','چه','چگونه','کرد','کردن',
        'دارد','دارای','شده','ترین','تر','همه','هر','بین','پس','نیز',
    ];
    $tokens = array_values(array_filter(
        cms_seo_audit_words($value),
        static fn(string $word): bool => cms_seo_audit_text_length($word) > 2
            && !in_array($word, $stopWords, true)
    ));
    return array_values(array_unique($tokens));
}

/** Jaccard similarity over normalized topic tokens; the score is a suggestion only. */
function cms_seo_audit_topic_similarity(array $left, array $right): float
{
    $left = array_values(array_unique(array_filter($left, 'is_string')));
    $right = array_values(array_unique(array_filter($right, 'is_string')));
    if ($left === [] || $right === []) return 0.0;
    $shared = count(array_intersect($left, $right));
    $union = count(array_unique(array_merge($left, $right)));
    return $union > 0 ? round($shared / $union, 3) : 0.0;
}

function cms_seo_audit_url(string $value, string $siteUrl): ?array
{
    $value = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f]/', $value)) return null;
    if (str_starts_with($value, '#') || preg_match('/\A(?:mailto|tel|javascript|data):/i', $value)) return null;
    $base = parse_url($siteUrl);
    if (!is_array($base) || empty($base['host'])) return null;
    $baseScheme = strtolower((string) ($base['scheme'] ?? 'https'));
    $baseHostForOrigin = (string) $base['host'];
    $originHost = str_contains($baseHostForOrigin, ':') && !str_starts_with($baseHostForOrigin, '[')
        ? '[' . $baseHostForOrigin . ']'
        : $baseHostForOrigin;
    $origin = $baseScheme . '://' . $originHost
        . (isset($base['port']) ? ':' . (int) $base['port'] : '');
    if (str_starts_with($value, '//')) $value = $baseScheme . ':' . $value;
    elseif (str_starts_with($value, '/')) $value = $origin . $value;
    elseif (!preg_match('/\\Ahttps?:\\/\\//i', $value)) return null;
    $parts = parse_url($value);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) return null;
    if ((isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535))
        || (isset($base['port']) && ((int) $base['port'] < 1 || (int) $base['port'] > 65535))) return null;
    $host = strtolower(rtrim((string)$parts['host'], '.'));
    $baseHost = strtolower(rtrim((string)$base['host'], '.'));
    $scheme = strtolower((string) $parts['scheme']);
    $baseScheme = strtolower((string) ($base['scheme'] ?? 'https'));
    $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    $basePort = (int) ($base['port'] ?? ($baseScheme === 'https' ? 443 : 80));
    $path = '/' . ltrim((string)($parts['path'] ?? '/'), '/');
    $path = preg_replace('#/+#', '/', $path) ?? $path;
    return [
        'url' => $value,
        'host' => $host,
        'path' => rawurldecode($path),
        'internal' => $host === $baseHost && $scheme === $baseScheme && $port === $basePort,
        'secure' => $scheme === 'https',
    ];
}

function cms_seo_audit_extract(array $value, string $siteUrl): array
{
    $result = ['links' => [], 'images' => [], 'text' => [], 'headings' => [], 'paragraphs' => []];
    $visit = static function (mixed $node, string $key = '', int $depth = 0) use (&$visit, &$result, $siteUrl): void {
        if ($depth > 24) return;
        if (is_array($node)) {
            $imageSource = is_string($node['src'] ?? null) ? $node['src'] : (is_string($node['image_url'] ?? null) ? $node['image_url'] : '');
            if ($imageSource !== '') {
                $imageUrl = cms_seo_audit_url($imageSource, $siteUrl);
                if ($imageUrl !== null) {
                    $result['images'][] = [
                        'url' => $imageUrl['url'],
                        'alt' => trim((string)($node['alt'] ?? $node['alt_text'] ?? $node['image_alt'] ?? '')),
                    ];
                }
            }
            foreach ($node as $childKey => $child) {
                if ($imageSource !== '' && in_array($childKey, ['src', 'image_url', 'alt', 'alt_text', 'image_alt'], true)) continue;
                $visit($child, is_string($childKey) ? strtolower($childKey) : '', $depth + 1);
            }
            return;
        }
        if (!is_string($node) || trim($node) === '') return;
        $raw = trim($node);
        if (in_array($key, ['href', 'link', 'url', 'permalink'], true)) {
            $url = cms_seo_audit_url($raw, $siteUrl);
            if ($url !== null) $result['links'][] = $url;
        }
        if (in_array($key, ['src', 'image_url', 'image', 'file_url'], true)) {
            $url = cms_seo_audit_url($raw, $siteUrl);
            if ($url !== null && (str_contains($key, 'image') || preg_match('/\.(?:jpe?g|png|gif|webp|avif|svg)(?:[?#].*)?$/i', $raw))) {
                $result['images'][] = ['url' => $url['url'], 'alt' => ''];
            }
        }
        if (class_exists(DOMDocument::class) && preg_match('/<(?:a|img|h[1-6]|p|div|section|figure|li)\b/i', $raw)) {
            $previous = libxml_use_internal_errors(true);
            $dom = new DOMDocument('1.0', 'UTF-8');
            $html = '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $raw . '</body></html>';
            if (@$dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                $xpath = new DOMXPath($dom);
                foreach ($xpath->query('//a[@href]') ?: [] as $a) {
                    $url = cms_seo_audit_url((string)$a->getAttribute('href'), $siteUrl);
                    if ($url !== null) $result['links'][] = $url + ['anchor' => trim($a->textContent)];
                }
                foreach ($xpath->query('//img') ?: [] as $img) {
                    $url = cms_seo_audit_url((string)$img->getAttribute('src'), $siteUrl);
                    if ($url !== null) $result['images'][] = ['url' => $url['url'], 'alt' => trim((string)$img->getAttribute('alt'))];
                }
                foreach ($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6') ?: [] as $heading) {
                    $text = trim($heading->textContent);
                    if ($text !== '') $result['headings'][] = ['level' => (int)substr(strtolower($heading->nodeName), 1), 'text' => $text];
                }
                foreach ($xpath->query('//p') ?: [] as $paragraph) {
                    $text = trim($paragraph->textContent);
                    if ($text !== '') $result['paragraphs'][] = $text;
                }
                $body = $xpath->query('//body')->item(0);
                if ($body) {
                    $text = trim($body->textContent);
                    if ($text !== '') $result['text'][] = $text;
                }
            }
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        } elseif (preg_match('/<(?:a|img|h[1-6]|p)\\b/i', $raw)) {
            if (preg_match_all('/<a\\b[^>]*href=(["\\x27])([^"\\x27]+)["\\x27][^>]*>(.*?)<\\/a>/is', $raw, $anchors, PREG_SET_ORDER)) {
                foreach ($anchors as $anchor) {
                    $url = cms_seo_audit_url((string)$anchor[2], $siteUrl);
                    if ($url !== null) $result['links'][] = $url + ['anchor' => trim(strip_tags((string)$anchor[3]))];
                }
            }
            if (preg_match_all('/<img\\b([^>]*)>/is', $raw, $images, PREG_SET_ORDER)) {
                foreach ($images as $image) {
                    preg_match('/\\bsrc=(["\\x27])([^"\\x27]+)["\\x27]/i', $image[1], $src);
                    preg_match('/\\balt=(["\\x27])([^"\\x27]*)["\\x27]/i', $image[1], $alt);
                    $url = isset($src[1]) ? cms_seo_audit_url((string)$src[2], $siteUrl) : null;
                    if ($url !== null) $result['images'][] = ['url' => $url['url'], 'alt' => trim((string)($alt[2] ?? ''))];
                }
            }
            preg_match_all('/<h([1-6])\\b[^>]*>(.*?)<\\/h\\1>/is', $raw, $headings, PREG_SET_ORDER);
            foreach ($headings as $heading) $result['headings'][] = ['level' => (int)$heading[1], 'text' => trim(strip_tags((string)$heading[2]))];
            preg_match_all('/<p\\b[^>]*>(.*?)<\\/p>/is', $raw, $paragraphs);
            foreach ($paragraphs[1] ?? [] as $paragraph) $result['paragraphs'][] = trim(strip_tags((string)$paragraph));
            $plain = trim(strip_tags($raw));
            if ($plain !== '') $result['text'][] = $plain;
        } elseif (in_array($key, ['text', 'body', 'content', 'description', 'excerpt', 'caption', 'title', 'heading', 'paragraph'], true)) {
            $result['text'][] = $raw;
            if (in_array($key, ['heading', 'title'], true)) $result['headings'][] = ['level' => 0, 'text' => $raw];
            if ($key === 'paragraph') $result['paragraphs'][] = $raw;
        }
        if (in_array($key, ['alt', 'alt_text', 'image_alt', 'alttext'], true)) {
            $last = array_key_last($result['images']);
            if ($last !== null && $result['images'][$last]['alt'] === '') $result['images'][$last]['alt'] = $raw;
        }
    };
    $visit($value);
    return $result;
}

/** Resolve and probe one external HTTP(S) URL without permitting private-network access. */
function cms_seo_external_link_check(string $url, string $siteUrl): array
{
    $parsed = cms_seo_audit_url($url, $siteUrl);
    if ($parsed === null || !empty($parsed['internal'])) return ['url' => $url, 'status' => 'invalid_or_internal'];
    $url = (string) $parsed['url'];
    $parts = parse_url($url);
    $rawHost = strtolower((string) ($parts['host'] ?? ''));
    $host = strtolower(rtrim($rawHost, '.'));
    if ($host === '' || $rawHost !== $host || $host === 'localhost' || str_ends_with($host, '.local') || !str_contains($host, '.')
        || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        return ['url' => $url, 'status' => 'blocked_host'];
    }
    if (!function_exists('curl_init') || !function_exists('dns_get_record')) {
        return ['url' => $url, 'status' => 'not_checked', 'reason' => 'network_checker_unavailable'];
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return ['url' => $url, 'status' => 'blocked_ip_literal'];
    }
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    $addresses = [];
    foreach (is_array($records) ? $records : [] as $record) {
        $ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
        if ($ip === '') continue;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return ['url' => $url, 'status' => 'blocked_private_resolution'];
        }
        $addresses[] = $ip;
    }
    if ($addresses === []) return ['url' => $url, 'status' => 'dns_failed'];
    $port = (int) ($parts['port'] ?? (strtolower((string) ($parts['scheme'] ?? '')) === 'https' ? 443 : 80));
    if ($port < 1 || $port > 65535) return ['url' => $url, 'status' => 'invalid_port'];
    $ip = $addresses[0];
    $resolveIp = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    $handle = curl_init($url);
    if ($handle === false) return ['url' => $url, 'status' => 'not_checked', 'reason' => 'curl_init_failed'];
    curl_setopt_array($handle, [
        CURLOPT_NOBODY => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_USERAGENT => 'Kaveh-SEO-Link-Check/1.0',
        CURLOPT_PROXY => '',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $resolveIp],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($handle);
    $httpCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $errorNumber = curl_errno($handle);
    curl_close($handle);
    if ($response === false) {
        return ['url' => $url, 'status' => 'request_failed', 'error_code' => $errorNumber];
    }
    $status = match (true) {
        $httpCode >= 200 && $httpCode < 400 => 'reachable',
        in_array($httpCode, [404, 410], true) => 'broken',
        in_array($httpCode, [401, 403, 429], true) => 'restricted',
        $httpCode >= 500 => 'server_error',
        $httpCode > 0 => 'http_error',
        default => 'not_checked',
    };
    return ['url' => $url, 'status' => $status, 'http_code' => $httpCode, 'checked_at' => gmdate(DATE_ATOM)];
}

/** Validate a cached link result before allowing it to influence SEO findings. */
function cms_seo_external_link_cache_entry_is_valid(array $cached, string $url, ?int $now = null): bool
{
    $statuses = [
        'invalid_or_internal', 'blocked_host', 'blocked_ip_literal', 'blocked_private_resolution',
        'dns_failed', 'invalid_port', 'not_checked', 'request_failed', 'reachable', 'broken',
        'restricted', 'server_error', 'http_error',
    ];
    if (($cached['url'] ?? null) !== $url || !in_array($cached['status'] ?? null, $statuses, true)) return false;
    $checkedAtValue = $cached['checked_at'] ?? null;
    if (!is_string($checkedAtValue)) return false;
    $checkedAtDate = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP', $checkedAtValue);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if ($checkedAtDate === false
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $checkedAtDate->format('Y-m-d\\TH:i:sP') !== $checkedAtValue) return false;
    $checkedAt = $checkedAtDate->getTimestamp();
    $now ??= time();
    if ($checkedAt > $now + 300 || $checkedAt <= $now - 604800) return false;
    $httpCode = $cached['http_code'] ?? null;
    if ($httpCode !== null && (!is_int($httpCode) || $httpCode < 100 || $httpCode > 599)) return false;
    $errorCode = $cached['error_code'] ?? null;
    if ($errorCode !== null && (!is_int($errorCode) || $errorCode < 1)) return false;
    $httpStatuses = ['reachable', 'broken', 'restricted', 'server_error', 'http_error'];
    if (in_array($cached['status'], $httpStatuses, true) !== ($httpCode !== null)) return false;
    if ($httpCode !== null) {
        $expectedStatus = match (true) {
            $httpCode >= 200 && $httpCode < 400 => 'reachable',
            in_array($httpCode, [404, 410], true) => 'broken',
            in_array($httpCode, [401, 403, 429], true) => 'restricted',
            $httpCode >= 500 => 'server_error',
            default => 'http_error',
        };
        if ($cached['status'] !== $expectedStatus) return false;
    }
    if (($cached['status'] === 'request_failed') !== ($errorCode !== null)) return false;
    return true;
}

/** Return the exact URL representation stored by the link checker for cache matching. */
function cms_seo_external_link_cache_identity(string $url, string $siteUrl): string
{
    $parsed = cms_seo_audit_url($url, $siteUrl);
    return $parsed !== null && empty($parsed['internal']) ? (string) $parsed['url'] : $url;
}

/** Check a bounded set of unique external links with a seven-day private cache. */
function cms_seo_external_link_check_batch(array $urls, string $siteUrl, int $limit = 12): array
{
    if ($limit < 1 || $limit > 30) throw new InvalidArgumentException('محدوده بررسی لینک خارجی معتبر نیست.');
    if (function_exists('cms_order_chatgpt_storage_bootstrap')) cms_order_chatgpt_storage_bootstrap();
    $root = cms_order_chatgpt_private_root() . '/seo/link-cache';
    if (is_link(dirname($root)) || is_link($root)) throw new RuntimeException('مسیر حافظه بررسی لینک خارجی امن نیست.');
    if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) throw new RuntimeException('ساخت حافظه بررسی لینک خارجی ممکن نشد.');
    if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($root, 0700) || ((@fileperms($root) ?: 0) & 0777) !== 0700)) {
        throw new RuntimeException('مجوز حافظه بررسی لینک خارجی امن نشد.');
    }
    $results = [];
    $unique = array_values(array_unique(array_filter($urls, 'is_string')));
    foreach (array_slice($unique, 0, $limit) as $url) {
        $cacheUrl = cms_seo_external_link_cache_identity($url, $siteUrl);
        $cachePath = $root . '/' . hash('sha256', $cacheUrl) . '.json';
        if (is_link($cachePath)) throw new RuntimeException('فایل حافظه لینک خارجی معتبر نیست.');
        if (is_file($cachePath)) {
            try {
                $cached = cms_order_chatgpt_json_read($cachePath);
                if (cms_seo_external_link_cache_entry_is_valid($cached, $cacheUrl)) {
                    $results[] = $cached;
                    continue;
                }
            } catch (Throwable) {}
        }
        $result = cms_seo_external_link_check($url, $siteUrl);
        if (!isset($result['checked_at'])) $result['checked_at'] = gmdate(DATE_ATOM);
        cms_order_chatgpt_json_write($cachePath, $result);
        $results[] = $result;
    }
    foreach (array_slice($unique, $limit) as $url) {
        $results[] = ['url' => $url, 'status' => 'not_checked_limit'];
    }
    return $results;
}

function cms_seo_audit_inventory(PDO $pdo): array
{
    $settings = cms_seo_settings_get();
    $siteUrl = rtrim((string)($settings['site_url'] ?? ''), '/');
    if ($siteUrl === '') throw new RuntimeException('برای ممیزی لینک‌های داخلی، ابتدا نشانی اصلی سایت را در تنظیمات سئو ثبت کنید.');
    $rows = $pdo->query(
        "SELECT public_id, content_type, slug, title, excerpt, status, source_hash, seo_title, seo_description, seo_keyword
         FROM content_items WHERE status = 'published'
         ORDER BY content_type, title, id"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($rows) || count($rows) > 10000) throw new RuntimeException('فهرست محتوای منتشرشده معتبر یا بیش از حد بزرگ است.');
    $items = [];
    $topicTokens = [];
    $byPath = [];
    $unreadable = [];
    foreach ($rows as $row) {
        $id = (string)($row['public_id'] ?? '');
        $type = (string)($row['content_type'] ?? '');
        if (!cms_content_json_id_is_valid($id) || !cms_content_json_type_is_valid($type)) continue;
        $url = cms_seo_canonical_url($settings, $type, (string)($row['slug'] ?? ''));
        if ($url === '') continue;
        try {
            $loaded = cms_content_json_load($type, $id);
            if (!is_string($row['source_hash'] ?? null) || !hash_equals((string)$row['source_hash'], (string)$loaded['hash'])) throw new RuntimeException('source_hash_mismatch');
            $extract = cms_seo_audit_extract($loaded['document']['content'] ?? [], $siteUrl);
        } catch (Throwable $exception) {
            $unreadable[] = ['title' => (string)($row['title'] ?? ''), 'content_id' => $id, 'reason' => 'source_unavailable'];
            $extract = ['links' => [], 'images' => [], 'text' => [], 'headings' => [], 'paragraphs' => []];
        }
        $words = cms_seo_audit_words(implode(' ', $extract['text']));
        $sentences = preg_split('/[.!?؟؛]+\s*/u', implode(' ', $extract['text']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $sentenceLengths = array_map(static fn(string $sentence): int => count(cms_seo_audit_words($sentence)), $sentences);
        $longSentences = count(array_filter($sentenceLengths, static fn(int $length): bool => $length > 25));
        $paragraphLengths = array_map(static fn(string $paragraph): int => count(cms_seo_audit_words($paragraph)), $extract['paragraphs']);
        $item = [
            'content_id' => $id,
            'content_type' => $type,
            'title' => (string)($row['title'] ?? ''),
            'slug' => (string)($row['slug'] ?? ''),
            'url' => $url,
            'seo_title_missing' => trim((string)($row['seo_title'] ?? '')) === '',
            'seo_description_missing' => trim((string)($row['seo_description'] ?? '')) === '',
            'seo_keyword_missing' => trim((string)($row['seo_keyword'] ?? '')) === '',
            'word_count' => count($words),
            'sentence_count' => count($sentences),
            'long_sentences' => $longSentences,
            'average_sentence_words' => count($sentenceLengths) ? round(array_sum($sentenceLengths) / count($sentenceLengths), 1) : 0,
            'long_paragraphs' => count(array_filter($paragraphLengths, static fn(int $length): bool => $length > 120)),
            'headings' => $extract['headings'],
            'images' => $extract['images'],
            'links' => $extract['links'],
            'inbound_internal' => 0,
        ];
        $items[$id] = $item;
        $topicText = implode(' ', [(string)($row['title'] ?? ''), (string)($row['slug'] ?? ''), (string)($row['excerpt'] ?? ''), (string)($row['seo_keyword'] ?? ''), implode(' ', array_column($extract['headings'], 'text'))]);
        $topicTokens[$id] = cms_seo_audit_topic_tokens($topicText);
        $path = (string)(parse_url($url, PHP_URL_PATH) ?: '/');
        $byPath[rtrim(rawurldecode($path), '/') ?: '/'] = $id;
    }
    $external = [];
    $brokenInternal = [];
    foreach ($items as $id => &$item) {
        foreach ($item['links'] as $link) {
            if ($link['internal']) {
                $targetPath = rtrim($link['path'], '/') ?: '/';
                $targetId = $byPath[$targetPath] ?? null;
                if ($targetId !== null) $items[$targetId]['inbound_internal']++;
                else $brokenInternal[] = ['source' => $item['title'], 'url' => $link['url']];
            } else {
                $external[$link['url']] = ['url' => $link['url'], 'host' => $link['host'], 'secure' => $link['secure'], 'reachability' => 'not_checked'];
            }
        }
        foreach ($item['headings'] as $heading) {
            if ($heading['level'] === 1) continue;
        }
    }
    unset($item);
    $linkOpportunities = [];
    $tokenOwners = [];
    $tokenCounts = [];
    foreach ($topicTokens as $contentId => $tokens) {
        $tokenCounts[$contentId] = count($tokens);
        foreach ($tokens as $token) $tokenOwners[$token][] = $contentId;
    }
    foreach ($items as $sourceId => $sourceItem) {
        $sharedCounts = [];
        foreach ($topicTokens[$sourceId] ?? [] as $token) {
            foreach ($tokenOwners[$token] ?? [] as $targetId) {
                if ($targetId !== $sourceId) $sharedCounts[$targetId] = ($sharedCounts[$targetId] ?? 0) + 1;
            }
        }
        $candidates = [];
        foreach ($sharedCounts as $targetId => $sharedCount) {
            if ($sharedCount < 2 || !isset($items[$targetId])) continue;
            $unionCount = ($tokenCounts[$sourceId] ?? 0) + ($tokenCounts[$targetId] ?? 0) - $sharedCount;
            $score = $unionCount > 0 ? round($sharedCount / $unionCount, 3) : 0;
            if ($score < 0.08) continue;
            $sharedTerms = array_values(array_intersect($topicTokens[$sourceId] ?? [], $topicTokens[$targetId] ?? []));
            $candidates[] = [
                'target_id' => $targetId,
                'target_title' => $items[$targetId]['title'],
                'target_url' => $items[$targetId]['url'],
                'shared_terms' => array_slice($sharedTerms, 0, 5),
                'relevance' => $score,
            ];
        }
        usort($candidates, static fn(array $a, array $b): int => $b['relevance'] <=> $a['relevance']);
        foreach (array_slice($candidates, 0, 3) as $candidate) {
            $linkOpportunities[] = ['source_id' => $sourceId, 'source_title' => $sourceItem['title']] + $candidate;
        }
    }
    $issues = [];
    foreach ($items as $item) {
        $headingLevels = array_values(array_filter(array_column($item['headings'], 'level'), static fn(int $level): bool => $level > 0));
        $hasH1 = in_array(1, $headingLevels, true);
        $jumps = false;
        $previous = 0;
        foreach ($headingLevels as $level) {
            if ($previous > 0 && $level > $previous + 1) $jumps = true;
            $previous = $level;
        }
        $missingAlt = count(array_filter($item['images'], static fn(array $image): bool => trim((string)$image['alt']) === ''));
        $weakAlt = count(array_filter($item['images'], static function (array $image): bool {
            $alt = trim((string)($image['alt'] ?? ''));
            if ($alt === '') return false;
            $words = cms_seo_audit_words($alt);
            return count($words) < 2 || count($words) > 20
                || preg_match('/\\A(?:image|photo|picture|تصویر|عکس|عکس محصول|تصویر محصول|بدون عنوان)\\z/iu', $alt) === 1;
        }));
        $h1Count = count(array_filter($headingLevels, static fn(int $level): bool => $level === 1));
        $issues[] = [
            'content_id' => $item['content_id'],
            'title' => $item['title'],
            'url' => $item['url'],
            'orphan' => $item['inbound_internal'] === 0,
            'missing_h1' => !$hasH1,
            'heading_jump' => $jumps,
            'missing_alt' => $missingAlt,
            'weak_alt' => $weakAlt,
            'multiple_h1' => $h1Count > 1,
            'missing_seo_title' => $item['seo_title_missing'],
            'missing_seo_description' => $item['seo_description_missing'],
            'missing_seo_keyword' => $item['seo_keyword_missing'],
            'long_sentences' => $item['long_sentences'],
            'long_paragraphs' => $item['long_paragraphs'],
            'word_count' => $item['word_count'],
            'internal_inbound' => $item['inbound_internal'],
        ];
    }
    return [
        'generated_at' => gmdate(DATE_ATOM),
        'total' => count($items),
        'items' => array_values($items),
        'issues' => $issues,
        'external_links' => array_values($external),
        'link_opportunities' => $linkOpportunities,
        'broken_internal_links' => $brokenInternal,
        'unreadable_sources' => $unreadable,
    ];
}
