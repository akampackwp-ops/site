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

function cms_seo_audit_url(string $value, string $siteUrl): ?array
{
    $value = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f]/', $value)) return null;
    if (str_starts_with($value, '#') || preg_match('/\A(?:mailto|tel|javascript|data):/i', $value)) return null;
    $base = parse_url($siteUrl);
    if (!is_array($base) || empty($base['host'])) return null;
    if (str_starts_with($value, '//')) $value = (string)($base['scheme'] ?? 'https') . ':' . $value;
    elseif (str_starts_with($value, '/')) $value = rtrim($siteUrl, '/') . $value;
    elseif (!preg_match('/\Ahttps?:\/\//i', $value)) return null;
    $parts = parse_url($value);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) return null;
    $host = strtolower(rtrim((string)$parts['host'], '.'));
    $baseHost = strtolower(rtrim((string)$base['host'], '.'));
    $path = '/' . ltrim((string)($parts['path'] ?? '/'), '/');
    $path = preg_replace('#/+#', '/', $path) ?? $path;
    return [
        'url' => $value,
        'host' => $host,
        'path' => rawurldecode($path),
        'internal' => $host === $baseHost,
        'secure' => strtolower((string)$parts['scheme']) === 'https',
    ];
}

function cms_seo_audit_extract(array $value, string $siteUrl): array
{
    $result = ['links' => [], 'images' => [], 'text' => [], 'headings' => [], 'paragraphs' => []];
    $visit = static function (mixed $node, string $key = '', int $depth = 0) use (&$visit, &$result, $siteUrl): void {
        if ($depth > 24) return;
        if (is_array($node)) {
            foreach ($node as $childKey => $child) $visit($child, is_string($childKey) ? strtolower($childKey) : '', $depth + 1);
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
        if (preg_match('/<(?:a|img|h[1-6]|p)\b/i', $raw)) {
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

function cms_seo_audit_inventory(PDO $pdo): array
{
    $settings = cms_seo_settings_get();
    $siteUrl = rtrim((string)($settings['site_url'] ?? ''), '/');
    if ($siteUrl === '') throw new RuntimeException('برای ممیزی لینک‌های داخلی، ابتدا نشانی اصلی سایت را در تنظیمات سئو ثبت کنید.');
    $rows = $pdo->query(
        "SELECT public_id, content_type, slug, title, excerpt, status, seo_title, seo_description, seo_keyword
         FROM content_items WHERE status = 'published'
         ORDER BY content_type, title, id"
    )->fetchAll(PDO::FETCH_ASSOC);
    if (!is_array($rows) || count($rows) > 10000) throw new RuntimeException('فهرست محتوای منتشرشده معتبر یا بیش از حد بزرگ است.');
    $items = [];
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
            if (!is_string($row['source_hash'] ?? null) && isset($row['source_hash'])) throw new RuntimeException('Source hash missing.');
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
        $issues[] = [
            'content_id' => $item['content_id'],
            'title' => $item['title'],
            'url' => $item['url'],
            'orphan' => $item['inbound_internal'] === 0,
            'missing_h1' => !$hasH1,
            'heading_jump' => $jumps,
            'missing_alt' => $missingAlt,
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
        'broken_internal_links' => $brokenInternal,
        'unreadable_sources' => $unreadable,
    ];
}
