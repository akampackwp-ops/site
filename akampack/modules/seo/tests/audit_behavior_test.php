<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/audit_service.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('SEO audit behavior failed: ' . $message);
    }
};
$throws = static function (callable $callback, string $message) use ($assert): void {
    try {
        $callback();
    } catch (Throwable) {
        $assert(true, $message);
        return;
    }
    $assert(false, $message);
};

$assert(cms_seo_audit_text_length('سلام') === 4, 'Persian text length counts Unicode characters');
$assert(cms_seo_audit_words('<p>سلام&nbsp;World 123</p>') === ['سلام', 'World', '123'], 'word extraction strips HTML and decodes entities');
$assert(cms_seo_audit_words('') === [], 'empty text has no words');
$assert(cms_seo_audit_topic_tokens('كلمات كليدی فیلم شیرینگ') === cms_seo_audit_topic_tokens('کلمات کلیدی فیلم شیرینگ'), 'Arabic Yeh and Kaf normalize to Persian forms');
$assert(cms_seo_audit_topic_tokens('از به و در برای') === [], 'Persian stop words are excluded');
$assert(cms_seo_audit_topic_tokens('فیلم فیلم فیلم') === ['فیلم'], 'topic tokens are unique');
$assert(cms_seo_audit_topic_tokens('<b>فیلم</b>') === ['فیلم'], 'topic extraction strips markup');
$assert(cms_seo_audit_topic_similarity(['a', 'b'], ['b', 'c']) === 0.333, 'topic similarity uses Jaccard intersection over union');
$assert(cms_seo_audit_topic_similarity(['a', 'a'], ['a']) === 1.0, 'topic similarity removes duplicate tokens');
$assert(cms_seo_audit_topic_similarity([], ['a']) === 0.0, 'empty topic sets have zero similarity');
$assert(cms_seo_audit_topic_similarity([1, 'a'], ['a', null]) === 1.0, 'topic similarity ignores non-string values');

$site = 'https://www.example.com:8443/cms/';
$internal = cms_seo_audit_url('/articles/example', $site);
$assert(is_array($internal) && $internal['internal'] === true, 'root-relative URLs resolve to the site origin');
$assert(($internal['host'] ?? null) === 'www.example.com' && ($internal['path'] ?? null) === '/articles/example', 'relative URL host and path are normalized');
$assert((cms_seo_audit_url('https://www.example.com:8443/next', $site)['internal'] ?? false) === true, 'same host, scheme and port are internal');
$assert((cms_seo_audit_url('https://www.example.com/next', $site)['internal'] ?? true) === false, 'different effective port is external');
$assert((cms_seo_audit_url('http://www.example.com:8443/next', $site)['internal'] ?? true) === false, 'different scheme is external');
$assert((cms_seo_audit_url('//outside.example/path', $site)['internal'] ?? true) === false, 'protocol-relative external URL is resolved and classified external');
$assert(cms_seo_audit_url('javascript:alert(1)', $site) === null, 'script URLs are rejected');
$assert(cms_seo_audit_url('mailto:test@example.com', $site) === null, 'mailto URLs are not treated as crawlable links');
$assert(cms_seo_audit_url('https://user:secret@outside.example/path', $site) === null, 'credential-bearing URLs are rejected');
$assert(cms_seo_audit_url('https://outside.example/a b', $site) === null, 'URLs containing whitespace are rejected');
$assert(cms_seo_audit_url('https://outside.example:70000/path', $site) === null, 'out-of-range ports are rejected');
$assert(cms_seo_audit_url(str_repeat('x', 2049), $site) === null, 'oversized URLs are rejected');
$assert(cms_seo_audit_url('#section', $site) === null, 'fragment-only links are not treated as destinations');

$extracted = cms_seo_audit_extract([
    'title' => 'عنوان صفحه',
    'body' => '<h1>عنوان اصلی</h1><p>متن پاراگراف</p><a href="/articles/related">مقاله مرتبط</a><img src="/media/photo.webp" alt="تصویر محصول">',
    'image' => ['image_url' => 'https://cdn.example/photo.webp', 'image_alt' => 'تصویر بیرونی'],
], 'https://www.example.com');
$assert(count($extracted['headings']) >= 2, 'SEO extraction includes structured and HTML headings');
$assert(count($extracted['paragraphs']) === 1 && $extracted['paragraphs'][0] === 'متن پاراگراف', 'HTML paragraph text is extracted');
$assert(count($extracted['links']) === 1 && ($extracted['links'][0]['internal'] ?? false), 'internal HTML links are extracted and classified');
$assert(count($extracted['images']) === 2, 'structured and HTML images are extracted');
$assert(in_array('تصویر محصول', array_column($extracted['images'], 'alt'), true), 'HTML image alt text is retained');
$assert(in_array('تصویر بیرونی', array_column($extracted['images'], 'alt'), true), 'structured image alt text is retained');

$now = 1800000000;
$checkedAt = gmdate('Y-m-d\\TH:i:sP', $now - 60);
$validCache = ['url' => 'https://outside.example/', 'status' => 'reachable', 'http_code' => 200, 'checked_at' => $checkedAt];
$assert(cms_seo_external_link_cache_entry_is_valid($validCache, $validCache['url'], $now), 'recent consistent reachable cache entry is accepted');
$assert(!cms_seo_external_link_cache_entry_is_valid($validCache, 'https://other.example/', $now), 'cache entry cannot be reused for another URL');
$stale = $validCache;
$stale['checked_at'] = gmdate('Y-m-d\\TH:i:sP', $now - 604801);
$assert(!cms_seo_external_link_cache_entry_is_valid($stale, $stale['url'], $now), 'cache entries older than seven days expire');
$future = $validCache;
$future['checked_at'] = gmdate('Y-m-d\\TH:i:sP', $now + 301);
$assert(!cms_seo_external_link_cache_entry_is_valid($future, $future['url'], $now), 'cache timestamps too far in the future are rejected');
$wrongStatus = $validCache;
$wrongStatus['status'] = 'broken';
$assert(!cms_seo_external_link_cache_entry_is_valid($wrongStatus, $wrongStatus['url'], $now), 'HTTP code and status must agree');
$missingCode = $validCache;
unset($missingCode['http_code']);
$assert(!cms_seo_external_link_cache_entry_is_valid($missingCode, $missingCode['url'], $now), 'reachable cache entries require an HTTP code');
$badCode = $validCache;
$badCode['http_code'] = 700;
$assert(!cms_seo_external_link_cache_entry_is_valid($badCode, $badCode['url'], $now), 'out-of-range HTTP codes are rejected');
$requestFailed = ['url' => 'https://outside.example/', 'status' => 'request_failed', 'error_code' => 28, 'checked_at' => $checkedAt];
$assert(cms_seo_external_link_cache_entry_is_valid($requestFailed, $requestFailed['url'], $now), 'request failure cache entry requires and accepts an error code');
$missingError = $requestFailed;
unset($missingError['error_code']);
$assert(!cms_seo_external_link_cache_entry_is_valid($missingError, $missingError['url'], $now), 'request failure cache entry without error code is rejected');
$throws(static function (): void {
    cms_seo_external_link_check_batch([], 'https://example.com', 0);
}, 'external link check batch rejects a zero limit');

fwrite(STDOUT, 'SEO audit behavior tests passed (' . $assertions . " assertions).\\n");
