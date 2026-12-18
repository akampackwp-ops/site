<?php
declare(strict_types=1);

require_once __DIR__ . '/version.php';

/**
 * Build a same-site CSS/JavaScript URL using the single CMS release version.
 * The version is deliberately not overridden by per-file ad-hoc query strings.
 */
function cms_asset_url(string $path): string
{
    $path = trim($path);
    if ($path === '' || str_starts_with($path, '//') || preg_match('/[\r\n]/', $path) === 1
        || preg_match('/\Ahttps?:/i', $path) === 1) {
        throw new InvalidArgumentException('CMS asset path must be a local path.');
    }
    $parts = parse_url($path);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) {
        throw new InvalidArgumentException('CMS asset URL is invalid.');
    }
    $cleanPath = $parts['path'] ?? '';
    if ($cleanPath === '' || str_contains($cleanPath, '..')) {
        throw new InvalidArgumentException('CMS asset path is invalid.');
    }
    $query = [];
    if (isset($parts['query'])) {
        parse_str($parts['query'], $query);
    }
    unset($query['v']);
    $query['v'] = CMS_VERSION;
    $url = CMS_BASE_PATH . $cleanPath;
    return $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}
