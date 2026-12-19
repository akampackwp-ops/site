<?php
declare(strict_types=1);

if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/settings_repository.php';
require_once __DIR__ . '/app/seo.php';
require_once __DIR__ . '/app/content_json.php';
require_once __DIR__ . '/app/content_repository.php';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    http_response_code(503);
    exit;
}
try {
    $settings = cms_seo_settings_get();
    // Only loopback development hosts may be used as a temporary canonical URL.
    if (trim((string) ($settings['site_url'] ?? '')) === '') {
        $hostHeader = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
        if (preg_match('/\A(?:localhost|127\.0\.0\.1|\[::1\])(?::([0-9]{1,5}))?\z/D', $hostHeader, $hostMatch) === 1) {
            $port = isset($hostMatch[1]) ? (int) $hostMatch[1] : null;
            if ($port === null || ($port >= 1 && $port <= 65535)) {
                $settings['site_url'] = 'http://' . $hostHeader . rtrim((string) CMS_BASE_PATH, '/');
            }
        }
    }
    $map = $_GET['map'] ?? 'index';
    if (!is_string($map) || !in_array($map, ['index', 'post', 'page', 'category', 'xsl'], true)) {
        http_response_code(404);
        exit;
    }
    if ($map === 'xsl') {
        header('Content-Type: application/xslt+xml; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=86400');
        $output = cms_seo_sitemap_xsl();
    } else {
        $pdo = cms_db($config);
        $output = cms_seo_sitemap_xml($pdo, $settings, $map);
        header('Content-Type: application/xml; charset=utf-8');
        header('Cache-Control: public, max-age=1800');
    }
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . (string) strlen($output));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') echo $output;
} catch (Throwable $exception) {
    error_log('Sitemap response failed: ' . get_class($exception));
    http_response_code(503);
    header('Content-Type: application/xml; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo '<?xml version="1.0" encoding="UTF-8"?><error>SEO sitemap is not configured.</error>';
    }
}
