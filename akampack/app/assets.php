<?php
declare(strict_types=1);

require_once __DIR__ . '/version.php';

/**
 * Build a same-site CSS/JavaScript URL using an explicit asset version when supplied,
 * otherwise fall back to the single CMS release version.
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
    $query['v'] = isset($query['v']) && is_string($query['v']) && $query['v'] !== ''
        ? $query['v']
        : CMS_VERSION;
    $url = CMS_BASE_PATH . $cleanPath;
    return $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Resolve the public theme directory, which is a sibling of the CMS install.
 * The CMS may live in the document root or in a nested directory.
 */
function cms_theme_base_url(): string
{
    $cmsBasePath = trim(str_replace('\\', '/', (string) CMS_BASE_PATH), '/');
    if ($cmsBasePath === '') {
        return '/theme/';
    }
    $parentPath = dirname('/' . $cmsBasePath);
    return $parentPath === '/' || $parentPath === '.'
        ? '/theme/'
        : rtrim($parentPath, '/') . '/theme/';
}

/**
 * Rebase legacy absolute URLs that were saved while the CMS lived at /akampack.
 * Only same-site URL attributes are touched; external URLs, fragments, text,
 * markup structure and all other HTML bytes remain unchanged.
 */
function cms_public_html_rebase_legacy_paths(string $html, ?string $basePath = null): string
{
    $basePath = $basePath ?? (defined('CMS_BASE_PATH') ? (string) CMS_BASE_PATH : '');
    $basePath = '/' . trim(str_replace('\\', '/', $basePath), '/');
    if ($basePath === '/') $basePath = '';

    $result = preg_replace_callback(
        '~(?P<prefix>\\b(?:href|src|poster|action|data-src|data-video-src)\\s*=\\s*)(?P<quote>["\\x27])/akampack(?=[/?#])~i',
        static fn (array $matches): string => $matches['prefix'] . $matches['quote'] . $basePath,
        $html
    );

    $result = preg_replace_callback(
        '~(?P<prefix>url\\(\\s*["\\x27]?)/akampack(?=[/?#])~i',
        static fn (array $matches): string => $matches['prefix'] . $basePath,
        is_string($result) ? $result : $html
    );

    return is_string($result) ? $result : $html;
}

/**
 * Refresh local CSS/JavaScript references inside generated HTML.
 * This also updates already-published documents when the CMS release changes.
 */
function cms_asset_version_html(string $html): string
{
    $result = preg_replace_callback(
        '~(?P<prefix>\b(?:href|src)\s*=\s*)(?P<quote>["\'])(?P<url>(?:/|(?:\.\./))*(?:akampack/)?assets/[A-Za-z0-9._/-]+\.(?:css|js)(?:\?[^"\']*)?)(?P=quote)~i',
        static function (array $matches): string {
            $parts = parse_url($matches['url']);
            $assetMarker = is_array($parts) && isset($parts['path']) ? strpos($parts['path'], 'assets/') : false;
            $assetTail = $assetMarker === false ? '' : substr($parts['path'], $assetMarker + strlen('assets/'));
            if ($parts === false || !isset($parts['path']) || $assetMarker === false
                || $assetTail === '' || str_contains($assetTail, '..')) {
                return $matches[0];
            }

            // Version published files by their actual bytes, not only by the CMS release.
            // This refreshes cached static pages whenever one public asset changes.
            $assetRoot = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets');
            $assetPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets'
                . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $assetTail);
            $assetReal = !is_link($assetPath) && is_file($assetPath) && is_readable($assetPath)
                ? realpath($assetPath) : false;
            $assetVersion = CMS_VERSION;
            if ($assetRoot !== false && $assetReal !== false
                && str_starts_with(
                    rtrim(str_replace('\\', '/', $assetReal), '/') . '/',
                    rtrim(str_replace('\\', '/', $assetRoot), '/') . '/'
                )) {
                $assetHash = hash_file('sha256', $assetReal);
                if (is_string($assetHash)) {
                    $assetVersion .= '-' . substr($assetHash, 0, 16);
                }
            }

            $query = [];
            if (isset($parts['query'])) {
                parse_str($parts['query'], $query);
            }
            unset($query['v']);
            $query['v'] = $assetVersion;
            $urlPath = rtrim((string) CMS_BASE_PATH, '/') . '/assets/' . $assetTail;
            $url = $urlPath . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            return $matches['prefix'] . $matches['quote']
                . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . $matches['quote'];
        },
        $html
    );

    return is_string($result) ? $result : $html;
}
