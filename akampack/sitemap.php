<?php
declare(strict_types=1);

if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/settings_repository.php';
require_once __DIR__ . '/app/seo.php';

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
    // Local XAMPP installations often have no public HTTPS canonical URL yet.
    // Permit a request-origin fallback only for loopback development hosts;
    // never derive a production sitemap host from the untrusted Host header.
    if (trim((string) ($settings['site_url'] ?? '')) === '') {
        $hostHeader = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
        if (preg_match('/\\A(?:localhost|127\\.0\\.0\\.1|\\[::1\\])(?::([0-9]{1,5}))?\\z/D', $hostHeader, $hostMatch) === 1) {
            $port = isset($hostMatch[1]) ? (int) $hostMatch[1] : null;
            if ($port === null || ($port >= 1 && $port <= 65535)) {
                $settings['site_url'] = 'http://' . $hostHeader . rtrim((string) CMS_BASE_PATH, '/');
            }
        }
    }
    $pdo = cms_db($config);
    $xml = cms_seo_sitemap_xml($pdo, $settings);
    header('Content-Type: application/xml; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=1800');
    header('Content-Length: ' . (string) strlen($xml));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $xml;
    }
} catch (Throwable $exception) {
    error_log('Sitemap response failed: ' . get_class($exception));
    http_response_code(503);
    header('Content-Type: application/xml; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo '<?xml version="1.0" encoding="UTF-8"?><error>SEO sitemap is not configured.</error>';
    }
}
