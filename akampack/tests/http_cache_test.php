<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/http_cache.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('HTTP cache contract failed: ' . $message);
};

$etag = '"' . str_repeat('a', 64) . '"';
$other = '"' . str_repeat('b', 64) . '"';
$assert(cms_http_etag_matches_if_none_match($etag, $etag), 'strong validator matches');
$assert(cms_http_etag_matches_if_none_match('W/' . $etag, $etag), 'weak validator matches for GET/HEAD revalidation');
$assert(cms_http_etag_matches_if_none_match($etag, 'W/' . $etag), 'weak server validator matches a strong client validator');
$assert(cms_http_etag_matches_if_none_match($other . ', W/' . $etag, $etag), 'a matching validator in a list matches');
$assert(cms_http_etag_matches_if_none_match('*', $etag), 'wildcard validator matches an existing representation');
$assert(!cms_http_etag_matches_if_none_match($other, $etag), 'different representation does not match');
$assert(!cms_http_etag_matches_if_none_match('not-an-etag', $etag), 'malformed validator does not match');
$assert(!cms_http_etag_matches_if_none_match($etag, 'not-a-sha256-etag'), 'invalid server validator is rejected');
$assert(!cms_http_etag_matches_if_none_match(str_repeat('x', 8193), $etag), 'oversized request validator is rejected');

fwrite(STDOUT, 'HTTP cache contract tests passed (' . $assertions . " assertions).\\n");
