<?php
declare(strict_types=1);

/**
 * Compare a bounded If-None-Match header against this application's SHA-256 ETag.
 * Weak validators are valid for GET/HEAD revalidation. Unknown or malformed tags
 * are ignored; the caller must never use this helper for private responses.
 */
function cms_http_etag_matches_if_none_match(string $header, string $etag): bool
{
    $serverTag = str_starts_with($etag, 'W/') ? substr($etag, 2) : $etag;
    if (strlen($header) > 8192
        || preg_match('/\\A"[a-f0-9]{64}"\\z/D', $serverTag) !== 1) {
        return false;
    }

    foreach (explode(',', $header) as $candidate) {
        $candidate = trim($candidate);
        if ($candidate === '*') return true;
        if (str_starts_with($candidate, 'W/')) {
            $candidate = substr($candidate, 2);
        }
        if (preg_match('/\\A"[a-f0-9]{64}"\\z/D', $candidate) === 1
            && hash_equals($serverTag, $candidate)) {
            return true;
        }
    }
    return false;
}
