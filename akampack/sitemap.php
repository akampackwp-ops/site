<?php
declare(strict_types=1);

if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

try {
    require_once __DIR__ . '/app/bootstrap.php';
    if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
        http_response_code(503);
        exit;
    }

    require_once __DIR__ . '/app/settings_repository.php';
    require_once __DIR__ . '/app/content_json.php';
    require_once __DIR__ . '/app/content_repository.php';
    require_once __DIR__ . '/app/seo.php';

    $map = $_GET['map'] ?? 'index';
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
    if (!is_string($map) || !in_array($map, ['index', 'post', 'page', 'category', 'xsl'], true) || $page === false) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        if ($method !== 'HEAD') echo "نقشه سایت موردنظر پیدا نشد.\n";
        exit;
    }

    $settings = cms_seo_settings_get();
    if (empty($settings['sitemap_enabled'])) {
        http_response_code(404);
        exit;
    }

    if ($map === 'xsl') {
        $body = cms_seo_sitemap_xsl();
        $contentType = 'text/xsl; charset=utf-8';
    } else {
        $pdo = cms_db($config);
        $body = cms_seo_sitemap_xml($pdo, $settings, $map, $page);
        $contentType = 'application/xml; charset=utf-8';
    }

    header('Content-Type: ' . $contentType);
    header('Cache-Control: public, max-age=300, stale-while-revalidate=60');
    header('Content-Length: ' . (string) strlen($body));
    if ($method !== 'HEAD') echo $body;
} catch (Throwable $exception) {
    error_log('Sitemap response failed: ' . get_class($exception));
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    if ($method !== 'HEAD') echo "تولید نقشه سایت موقتاً ممکن نیست.\n";
}
