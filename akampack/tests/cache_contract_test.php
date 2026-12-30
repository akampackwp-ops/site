<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$static = (string) file_get_contents($root . '/static.php');
$media = (string) file_get_contents($root . '/media.php');
$mediaHtaccess = (string) file_get_contents($root . '/media/.htaccess');
$settings = (string) file_get_contents($root . '/admin/settings.php');

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('Cache contract failed: ' . $message);
};

$sharedPosition = strpos($static, '$html = str_replace([$headerMarker, $footerMarker]');
$etagPosition = strpos($static, '$etag = \'W/');
$assert(is_int($sharedPosition) && is_int($etagPosition) && $sharedPosition < $etagPosition,
    'static page ETag is calculated only after the current shared header/footer have been composed');

$routeResolverPosition = strpos($static, '$findPublishedArtifactType = static function');
$routeDatabaseFallbackPosition = strpos($static, '$routePdo = cms_db($config)');
$assert(is_int($routeResolverPosition) && is_int($routeDatabaseFallbackPosition)
    && $routeResolverPosition < $routeDatabaseFallbackPosition
    && str_contains($static, "foreach (['page', 'article'] as \$candidateType)")
    && str_contains($static, "is_link(\$candidateFile)")
    && str_contains($static, "str_starts_with(\$normalizedFile, \$rootPrefix)"),
    'published page/article artifacts are resolved from the contained HTML cache before the database compatibility fallback');
$assert(str_contains($static, 'Cache-Control: private, no-store, max-age=0, must-revalidate')
    && str_contains($static, 'Cache-Control: public, max-age=0, must-revalidate'),
    'static HTML separates authenticated admin tools from revalidated public responses');
$assert(str_contains($static, 'cms_http_etag_matches_if_none_match($ifNoneMatch, $etag)')
    && str_contains($static, 'header_remove(\'Content-Length\')'),
    'static HTML supports bounded conditional GET/HEAD revalidation');
$assert(!str_contains($static, "header('Content-Length:"),
    'static HTML leaves response framing to the web server when compression may be active');
$assert(str_contains($media, 'cms_media_http_etag($item, $info)')
    && str_contains($media, 'HTTP_IF_MODIFIED_SINCE')
    && str_contains($media, 'Last-Modified:'),
    'media endpoint uses content-aware validators and Last-Modified fallback');
$assert(str_contains($media, 'strlen($ifNoneMatch) <= 8192'),
    'media conditional request headers are bounded before parsing');
$assert(str_contains($mediaHtaccess, 'Cache-Control "public, max-age=0, must-revalidate"')
    && str_contains($mediaHtaccess, 'X-Content-Type-Options "nosniff"'),
    'direct public media files use explicit revalidation and safe MIME handling');
$assert(str_contains($settings, 'settings.css?v=shared-translations-20261230'),
    'settings cache-busting version changes when the language editor CSS changes');

fwrite(STDOUT, 'Cache contract tests passed (' . $assertions . " assertions).\\n");
