<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
cms_require_permission('content.manage');

$directory = dirname(__DIR__, 2) . '/theme/fonts/lucide-icons-1.75.0/icons';
if (!is_dir($directory) || !is_readable($directory)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'کتابخانه آیکون‌ها در دسترس نیست.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$files = glob($directory . '/*.svg', GLOB_NOSORT);
$icons = [];
if (is_array($files)) {
    foreach ($files as $file) {
        $name = basename($file, '.svg');
        if (!preg_match('/\A[a-z0-9-]{1,80}\z/D', $name) || !is_file($file) || !is_readable($file)) {
            continue;
        }
        $icons[] = [
            'name' => $name,
            'url' => (CMS_BASE_PATH === '' ? '/theme/' : rtrim(dirname(CMS_BASE_PATH), '/') . '/theme/') . 'fonts/lucide-icons-1.75.0/icons/' . rawurlencode($name) . '.svg',
        ];
    }
}
usort($icons, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
echo json_encode(['icons' => $icons], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
