<?php
declare(strict_types=1);

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-order-site-isolation-' . bin2hex(random_bytes(6));
if (!mkdir($root, 0700, true)) {
    throw new RuntimeException('Could not create isolated order routing test root.');
}
$remove = static function (string $path) use (&$remove): void {
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (new DirectoryIterator($path) as $entry) {
        if (!$entry->isDot()) {
            $remove($entry->getPathname());
        }
    }
    @rmdir($path);
};

$runSite = static function (string $siteId, string $otherSiteId, string $privatePath) use ($root): array {
    $runner = $root . DIRECTORY_SEPARATOR . 'site-' . substr($siteId, 0, 8) . '.php';
    $source = "<?php\ndeclare(strict_types=1);\n"
        . "define('CMS_SITE_ID', " . var_export($siteId, true) . ");\n"
        . "define('CMS_PRIVATE_PATH', " . var_export($privatePath, true) . ");\n"
        . "define('CMS_GITHUB_TEST_TRANSPORT', true);\n"
        . "require " . var_export(dirname(__DIR__) . '/app/order_chatgpt.php', true) . ";\n"
        . "$" . "GLOBALS['cms_github_test_transport'] = static function (" . "$" . "method, " . "$" . "path, " . "$" . "payload): array { return ['method' => " . "$" . "method, 'path' => " . "$" . "path]; };\n"
        . "$" . "paths = [];\n"
        . "foreach (['content_studio' => 'content-studio-1.json', 'google_reports' => 'google-reports-1.json'] as " . "$" . "module => " . "$" . "filename) {\n"
        . "  " . "$" . "package = ['remote_order_filename' => " . "$" . "filename];\n"
        . "  foreach (['orders', 'status', 'deliveries'] as " . "$" . "kind) {\n"
        . "    " . "$" . "path = cms_order_chatgpt_remote_order_path(" . "$" . "module, " . "$" . "kind, 'order-123456', " . "$" . "package);\n"
        . "    " . "$" . "response = cms_github_api_request('akampackwp-ops/site', 'main', 'GET', " . "$" . "path);\n"
        . "    " . "$" . "paths[" . "$" . "module]['" . "' . " . "$" . "kind . '" . "'] = " . "$" . "response['path'];\n"
        . "  }\n"
        . "}\n"
        . "$" . "crossSitePath = 'sites/' . " . var_export($otherSiteId, true) . " . '/order-chatgpt/content_studio/orders/content-studio-1.json';\n"
        . "$" . "crossSiteRejected = false;\n"
        . "try { cms_github_api_request('akampackwp-ops/site', 'main', 'GET', " . "$" . "crossSitePath); } catch (InvalidArgumentException " . "$" . "error) { " . "$" . "crossSiteRejected = true; }\n"
        . "echo json_encode(['site_id' => CMS_SITE_ID, 'private_root' => cms_order_chatgpt_private_root(), 'paths' => " . "$" . "paths, 'owns_self' => cms_order_chatgpt_remote_record_belongs_to_site(['site_id' => CMS_SITE_ID]), 'rejects_other_record' => !cms_order_chatgpt_remote_record_belongs_to_site(['site_id' => " . var_export($otherSiteId, true) . "]), 'rejects_other_path' => " . "$" . "crossSiteRejected], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);\n";
    if (file_put_contents($runner, $source) === false) {
        throw new RuntimeException('Could not write isolated site runner.');
    }
    $pipes = [];
    $process = proc_open([PHP_BINARY, $runner], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start isolated site runner.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0) {
        throw new RuntimeException('Isolated site runner failed: ' . trim((string) $stderr));
    }
    $decoded = json_decode((string) $stdout, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Isolated site runner returned invalid JSON.');
    }
    return $decoded;
};

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Order site isolation test failed: ' . $message);
    }
};

try {
    $siteA = '7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10';
    $siteB = '9b6c4f03-5e8d-4a0c-9f34-8d7e6c5b4a32';
    $first = $runSite($siteA, $siteB, $root . DIRECTORY_SEPARATOR . 'private-a');
    $second = $runSite($siteB, $siteA, $root . DIRECTORY_SEPARATOR . 'private-b');

    $assert(($first['site_id'] ?? null) === $siteA && ($second['site_id'] ?? null) === $siteB, 'each isolated PHP process uses its own immutable site identity');
    $assert(($first['private_root'] ?? null) !== ($second['private_root'] ?? null), 'independent installations resolve to different private order roots');
    foreach (['content_studio', 'google_reports'] as $module) {
        foreach (['orders', 'status', 'deliveries'] as $kind) {
            $pathA = $first['paths'][$module][$kind] ?? null;
            $pathB = $second['paths'][$module][$kind] ?? null;
            $assert(is_string($pathA) && is_string($pathB) && str_starts_with($pathA, 'sites/' . $siteA . '/order-chatgpt/') && str_starts_with($pathB, 'sites/' . $siteB . '/order-chatgpt/'), $module . ' ' . $kind . ' paths are rooted in the matching site namespace');
            $assert($pathA !== $pathB, $module . ' ' . $kind . ' paths cannot collide across sites');
        }
    }
    $assert(($first['owns_self'] ?? false) === true && ($second['owns_self'] ?? false) === true, 'each installation accepts records carrying its own site identity');
    $assert(($first['rejects_other_record'] ?? false) === true && ($second['rejects_other_record'] ?? false) === true, 'each installation rejects records owned by the other site');
    $assert(($first['rejects_other_path'] ?? false) === true && ($second['rejects_other_path'] ?? false) === true, 'GitHub transport rejects cross-site paths in both directions');

    echo 'Order ChatGPT site isolation tests passed (' . $checks . " assertions).\n";
} finally {
    $remove($root);
}
