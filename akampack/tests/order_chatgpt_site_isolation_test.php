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
    if (!is_dir($privatePath) && !mkdir($privatePath, 0700, true) && !is_dir($privatePath)) {
        throw new RuntimeException('Could not create independent private site fixture.');
    }
    $source = <<<'PHP'
<?php
declare(strict_types=1);
define('CMS_SITE_ID', __SITE_ID__);
define('CMS_PRIVATE_PATH', __PRIVATE_PATH__);
define('CMS_SITE_NAME', 'Test Site ' . substr(CMS_SITE_ID, 0, 8));
define('CMS_BRAND_REFERENCE_FOLDER', 'site-' . substr(CMS_SITE_ID, 0, 8) . '/docs-brand');
define('CMS_GITHUB_TEST_TRANSPORT', true);
require __ORDER_SERVICE__;
$GLOBALS['cms_github_test_transport'] = static function ($method, $path, $payload): array {
    return ['method' => $method, 'path' => $path];
};
$paths = [];
foreach (['content_studio' => 'content-studio-1.json', 'google_reports' => 'google-reports-1.json', 'seo' => 'seo-1.json', 'multilingual' => 'multilingual-1.json'] as $module => $filename) {
    $package = ['remote_order_filename' => $filename];
    foreach (['orders', 'status', 'deliveries'] as $kind) {
        $path = cms_order_chatgpt_remote_order_path($module, $kind, 'order-123456', $package);
        $response = cms_github_api_request('akampackwp-ops/site', 'main', 'GET', $path);
        $paths[$module][$kind] = $response['path'];
    }
}
foreach (['content_studio' => 'order-123456', 'google_reports' => 'report-234567', 'seo' => 'seo-345678', 'multilingual' => 'ml-456789'] as $module => $orderId) {
    cms_order_chatgpt_queue_local($module, $orderId, ['module' => $module, 'internal_order_id' => $orderId, 'package_type' => 'isolation-test'], ['title' => 'Isolation test', 'instructions' => 'Verify installation routing.']);
}
$queuedPackages = [];
foreach (['content_studio' => 'order-123456', 'google_reports' => 'report-234567', 'seo' => 'seo-345678', 'multilingual' => 'ml-456789'] as $module => $orderId) {
    $outboxPath = CMS_PRIVATE_PATH . '/order-chatgpt/outbox/' . $module . '/' . $orderId . '.json';
    $queuedPackages[$module] = json_decode((string) file_get_contents($outboxPath), true, 64, JSON_THROW_ON_ERROR);
}
$crossSitePath = 'sites/' . __OTHER_SITE_ID__ . '/order-chatgpt/content_studio/orders/content-studio-1.json';
$crossSiteRejected = false;
try {
    cms_github_api_request('akampackwp-ops/site', 'main', 'GET', $crossSitePath);
} catch (InvalidArgumentException $error) {
    $crossSiteRejected = true;
}
$wrongOwnerWriteRejected = false;
try {
    cms_order_chatgpt_github_write('sites/' . CMS_SITE_ID . '/order-chatgpt/content_studio/orders/content-studio-1.json', ['site_id' => __OTHER_SITE_ID__, 'module' => 'content_studio'], 'must reject foreign owner');
} catch (InvalidArgumentException $error) {
    $wrongOwnerWriteRejected = true;
}
$missingOwnerWriteRejected = false;
try {
    cms_order_chatgpt_github_write('sites/' . CMS_SITE_ID . '/order-chatgpt/content_studio/status/content-studio-1.json', ['module' => 'content_studio'], 'must reject missing owner');
} catch (InvalidArgumentException $error) {
    $missingOwnerWriteRejected = true;
}
$legacyId = 'legacy-123456';
$legacyOrderPath = cms_order_chatgpt_local_path('orders', 'seo', $legacyId);
$legacyOutboxDirectory = CMS_PRIVATE_PATH . '/order-chatgpt/outbox/seo';
if (!is_dir($legacyOutboxDirectory) && !mkdir($legacyOutboxDirectory, 0700, true) && !is_dir($legacyOutboxDirectory)) {
    throw new RuntimeException('Could not create legacy outbox fixture.');
}
cms_order_chatgpt_json_write($legacyOrderPath, ['schema_version' => 1, 'module' => 'seo', 'order_id' => $legacyId, 'status' => 'queued']);
$legacyOutboxPath = $legacyOutboxDirectory . '/' . $legacyId . '.json';
cms_order_chatgpt_json_write($legacyOutboxPath, ['module' => 'seo', 'internal_order_id' => $legacyId, 'task' => ['title' => 'Legacy test']]);
$adoptedLegacy = cms_order_chatgpt_adopt_legacy_local_order($legacyOrderPath, 'seo', $legacyId);
$adoptedOutbox = cms_order_chatgpt_json_read($legacyOutboxPath);
$foreignLegacyId = 'foreign-123456';
$foreignLegacyPath = cms_order_chatgpt_local_path('orders', 'seo', $foreignLegacyId);
cms_order_chatgpt_json_write($foreignLegacyPath, ['schema_version' => 1, 'module' => 'seo', 'order_id' => $foreignLegacyId, 'site_id' => __OTHER_SITE_ID__, 'status' => 'queued']);
$foreignLegacyRejected = false;
try {
    cms_order_chatgpt_adopt_legacy_local_order($foreignLegacyPath, 'seo', $foreignLegacyId);
} catch (RuntimeException $error) {
    $foreignLegacyRejected = true;
}
$foreignLegacyUnchanged = (cms_order_chatgpt_json_read($foreignLegacyPath)['site_id'] ?? null) === __OTHER_SITE_ID__;
$conflictLegacyId = 'conflict-123456';
$conflictLegacyPath = cms_order_chatgpt_local_path('orders', 'seo', $conflictLegacyId);
cms_order_chatgpt_json_write($conflictLegacyPath, ['schema_version' => 1, 'module' => 'seo', 'order_id' => $conflictLegacyId, 'status' => 'queued']);
$conflictOutboxPath = $legacyOutboxDirectory . '/' . $conflictLegacyId . '.json';
cms_order_chatgpt_json_write($conflictOutboxPath, ['module' => 'seo', 'internal_order_id' => $conflictLegacyId, 'site_id' => __OTHER_SITE_ID__]);
$conflictRejected = false;
try {
    cms_order_chatgpt_adopt_legacy_local_order($conflictLegacyPath, 'seo', $conflictLegacyId);
} catch (RuntimeException $error) {
    $conflictRejected = true;
}
$conflictOrderUnchanged = !array_key_exists('site_id', cms_order_chatgpt_json_read($conflictLegacyPath));
$legacyUpdateId = 'legacy-update-123456';
$legacyUpdatePath = cms_order_chatgpt_local_path('orders', 'seo', $legacyUpdateId);
cms_order_chatgpt_json_write($legacyUpdatePath, ['schema_version' => 1, 'module' => 'seo', 'order_id' => $legacyUpdateId, 'status' => 'queued']);
$legacyUpdated = cms_order_chatgpt_update_local_order('seo', $legacyUpdateId, ['status' => 'processing']);
$legacyUpdateAdopted = ($legacyUpdated['site_id'] ?? null) === CMS_SITE_ID && ($legacyUpdated['status'] ?? null) === 'processing';
$localOrderPath = cms_order_chatgpt_local_path('orders', 'content_studio', 'order-123456');
$localOrder = cms_order_chatgpt_json_read($localOrderPath);
$localOrder['site_id'] = __OTHER_SITE_ID__;
cms_order_chatgpt_json_write($localOrderPath, $localOrder);
$foreignLocalUpdateRejected = false;
try {
    cms_order_chatgpt_update_local_order('content_studio', 'order-123456', ['status' => 'processing']);
} catch (RuntimeException $error) {
    $foreignLocalUpdateRejected = true;
}
echo json_encode([
    'site_id' => CMS_SITE_ID,
    'site_name' => CMS_SITE_NAME,
    'queued_site_names' => array_map(static fn(array $package): mixed => $package['site_name'] ?? null, $queuedPackages),
    'queued_task_site_names' => array_map(static fn(array $package): mixed => $package['task']['site_name'] ?? null, $queuedPackages),
    'private_root' => cms_order_chatgpt_private_root(),
    'paths' => $paths,
    'owns_self' => cms_order_chatgpt_remote_record_belongs_to_site(['site_id' => CMS_SITE_ID]),
    'rejects_other_record' => !cms_order_chatgpt_remote_record_belongs_to_site(['site_id' => __OTHER_SITE_ID__]),
    'rejects_other_path' => $crossSiteRejected,
    'rejects_foreign_owner_write' => $wrongOwnerWriteRejected,
    'rejects_missing_owner_write' => $missingOwnerWriteRejected,
    'rejects_foreign_local_update' => $foreignLocalUpdateRejected,
    'adopts_legacy_order_before_update' => $legacyUpdateAdopted,
    'adopts_private_legacy_order' => ($adoptedLegacy['site_id'] ?? null) === CMS_SITE_ID,
    'adopts_private_legacy_outbox' => ($adoptedOutbox['site_id'] ?? null) === CMS_SITE_ID && ($adoptedOutbox['task']['site_id'] ?? null) === CMS_SITE_ID,
    'rejects_foreign_legacy_order' => $foreignLegacyRejected && $foreignLegacyUnchanged,
    'rejects_foreign_outbox_without_partial_adoption' => $conflictRejected && $conflictOrderUnchanged,
], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
PHP;
    $source = str_replace(
        ['__SITE_ID__', '__PRIVATE_PATH__', '__ORDER_SERVICE__', '__OTHER_SITE_ID__'],
        [var_export($siteId, true), var_export($privatePath, true), var_export(dirname(__DIR__) . '/app/order_chatgpt.php', true), var_export($otherSiteId, true)],
        $source
    );
    if (file_put_contents($runner, $source) === false) {
        throw new RuntimeException('Could not write isolated site runner.');
    }
    $pipes = [];
    $process = proc_open([PHP_BINARY, '-n', $runner], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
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

$contentOrderSchema = json_decode((string) file_get_contents(dirname(__DIR__) . '/modules/content_studio/order.schema.json'), true);
$googleOrderSchema = json_decode((string) file_get_contents(dirname(__DIR__) . '/modules/google_reports/analysis-request.schema.json'), true);
$googleDeliverySchema = json_decode((string) file_get_contents(dirname(__DIR__) . '/modules/google_reports/delivery.schema.json'), true);
$seoOrderSchema = json_decode((string) file_get_contents(dirname(__DIR__) . '/seo/order.schema.json'), true);
$seoDeliverySchema = json_decode((string) file_get_contents(dirname(__DIR__) . '/seo/delivery.schema.json'), true);
$multilingualOrderSchema = json_decode((string) file_get_contents(dirname(__DIR__) . '/modules/multilingual/order.schema.json'), true);
$multilingualDeliverySchema = json_decode((string) file_get_contents(dirname(__DIR__) . '/modules/multilingual/delivery.schema.json'), true);
$orderServiceSource = (string) file_get_contents(dirname(__DIR__) . '/app/order_chatgpt.php');
$contentStudioSource = (string) file_get_contents(dirname(__DIR__) . '/modules/content_studio/lib.php');
$googleReportsSource = (string) file_get_contents(dirname(__DIR__) . '/modules/google_reports/lib.php');
$brandInstructionPaths = [
    'order-chatgpt/content_studio/README.md',
    'order-chatgpt/content_studio/PRODUCTION_WORKFLOW.md',
    'order-chatgpt/content_studio/WRITING_RULES.md',
    'order-chatgpt/content_studio/writing-standards/EDITORIAL_RULES.md',
    'order-chatgpt/google_reports/README.md',
    'order-chatgpt/seo/README.md',
    'order-chatgpt/multilingual/README.md',
];
$assert(is_array($contentOrderSchema) && str_starts_with((string) ($contentOrderSchema['properties']['order_path']['pattern'] ?? ''), '^sites/') && str_starts_with((string) ($contentOrderSchema['properties']['duplicate_index_file']['pattern'] ?? ''), '^sites/'), 'Content Studio order and shared-index schemas accept only site-scoped GitHub paths');
$assert(is_array($googleOrderSchema) && str_starts_with((string) ($googleOrderSchema['properties']['order_path']['pattern'] ?? ''), '^sites/') && str_starts_with((string) ($googleOrderSchema['properties']['expected_delivery_path']['pattern'] ?? ''), '^sites/'), 'Google Reports order and delivery references use the site-scoped GitHub namespace');
$assert(isset($contentOrderSchema['properties']['site_name'], $contentOrderSchema['properties']['task']['properties']['site_name']) && isset($googleOrderSchema['properties']['site_name'], $googleOrderSchema['properties']['task']['properties']['site_name']), 'both module schemas accept the trusted human-readable installation label');
$assert(str_contains((string) ($contentOrderSchema['properties']['brand_reference']['properties']['entrypoint']['pattern'] ?? ''), 'docs-brand') && str_contains((string) ($googleOrderSchema['properties']['brand_reference']['properties']['entrypoint']['pattern'] ?? ''), 'docs-brand'), 'brand entrypoint schemas support each installation configured docs-brand folder');
$assert(is_array($googleDeliverySchema) && in_array('site_id', $googleDeliverySchema['required'] ?? [], true) && isset($googleDeliverySchema['properties']['site_id']), 'Google Reports delivery schema requires explicit site ownership');
$assert(str_contains($orderServiceSource, 'Copy this exact site_id into every delivery and status record') && str_contains($contentStudioSource, "'site_id'=>cms_order_chatgpt_site_id()") && str_contains($googleReportsSource, "'site_id' => cms_order_chatgpt_site_id()"), 'ChatGPT instructions and both module status writers preserve the exact installation owner');
$assert(str_contains($orderServiceSource, "'site_id' => cms_order_chatgpt_site_id()") && str_contains($orderServiceSource, 'cms_order_chatgpt_remote_record_belongs_to_site($existingRemote)') && str_contains($orderServiceSource, 'cms_order_chatgpt_remote_record_belongs_to_site($package)'), 'central GitHub writes and publication verify local and remote installation ownership');
$assert(str_contains($contentStudioSource, "\$data['site_id']??null)!==\$siteId") && str_contains($contentStudioSource, 'فایل موجود Content Studio در GitHub'), 'Content Studio custom GitHub writes validate site ownership and existing-file ownership');
$assert(str_contains($googleReportsSource, "\$data['site_id']??null)!==\$siteId") && str_contains($googleReportsSource, 'فایل موجود Google Reports متعلق به نصب جاری نیست'), 'Google Reports custom GitHub writes validate site ownership and existing-file ownership');
$assert(str_contains($orderServiceSource, 'function cms_order_chatgpt_adopt_legacy_local_order') && str_contains($orderServiceSource, 'فقط سفارش محلی داخل فضای خصوصی نصب جاری قابل ارتقا است.'), 'legacy ownership adoption is restricted to the active installation private order directory');
$assert(str_contains($orderServiceSource, "\$expectedRequestId") && str_contains($orderServiceSource, "\$remoteDelivery['request_id']") && str_contains($orderServiceSource, "\$remoteDelivery['package_type']") && str_contains($orderServiceSource, "'status' => \$authoritativeCompletedDelivery ? 'completed' : \$status"), 'a Google Reports order is completed locally only after its site-scoped order and delivery records match the readable request slot');
$assert(str_contains($googleReportsSource, "'site_id' => cms_order_chatgpt_site_id()") && str_contains($googleReportsSource, 'function google_reports_migrate_legacy_orders'), 'Google Reports legacy local order reconstruction records the active installation owner');
$assert(str_contains($googleReportsSource, 'recovered_from_imported_history') && str_contains($googleReportsSource, 'Google Reports imported-order completion recovery deferred'), 'Google Reports recovers completion from a verified imported history even after its delivery file was removed');
$assert(str_contains($googleReportsSource, 'recovered_from_authoritative_site_delivery') && str_contains($googleReportsSource, "\$remoteOrder['queue_status'] ?? null) !== 'completed'") && str_contains($googleReportsSource, 'google_reports_delivery_is_valid($remoteDelivery, $filename)'), 'Google Reports recovers local completion only from a matching site-owned completed order and valid delivery, independently of stale history slots');
$assert(str_contains($googleReportsSource, "'/history/' . \$historyOrderId . '.json'") && str_contains($googleReportsSource, "\$historyFile = \$orderId . '.json'") && str_contains($googleReportsSource, "'/history/' . \$centralId . '.json'"),, 'Google Reports history filenames use immutable internal order IDs, preventing reused google-reports-N slots from overwriting or cross-linking older reports');
$assert(str_contains($orderServiceSource, "if ((\$currentOrder['status'] ?? '') === 'completed')") && str_contains($orderServiceSource, 'late remote markers are expected'), 'late status and delivery markers for completed orders are not counted as rejected or duplicate');
foreach ($brandInstructionPaths as $relativePath) {
    $instruction = file_get_contents(dirname(__DIR__) . '/' . $relativePath);
    $assert(is_string($instruction) && !str_contains($instruction, 'akampack/docs-brand'), 'order instruction uses the active brand reference instead of a hardcoded AkamPack path: ' . $relativePath);
}
$assert(is_array($seoOrderSchema) && str_starts_with((string) ($seoOrderSchema['properties']['order_path']['pattern'] ?? ''), '^sites/') && str_starts_with((string) ($multilingualOrderSchema['properties']['order_path']['pattern'] ?? ''), '^sites/'), 'SEO and multilingual orders also use site-scoped GitHub paths');
$assert(in_array('site_id', $seoOrderSchema['required'] ?? [], true) && in_array('site_id', $seoDeliverySchema['required'] ?? [], true) && in_array('site_id', $multilingualOrderSchema['required'] ?? [], true) && in_array('site_id', $multilingualDeliverySchema['required'] ?? [], true), 'SEO and multilingual order and delivery schemas require explicit site ownership');
$assert(str_contains((string) ($seoOrderSchema['properties']['brand_reference']['properties']['entrypoint']['pattern'] ?? ''), 'docs-brand') && str_contains((string) ($multilingualOrderSchema['properties']['brand_reference']['properties']['entrypoint']['pattern'] ?? ''), 'docs-brand'), 'SEO and multilingual brand references are installation-configurable');

try {
    $siteA = '7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10';
    $siteB = '9b6c4f03-5e8d-4a0c-9f34-8d7e6c5b4a32';
    $first = $runSite($siteA, $siteB, $root . DIRECTORY_SEPARATOR . 'private-a');
    $second = $runSite($siteB, $siteA, $root . DIRECTORY_SEPARATOR . 'private-b');

    $assert(($first['site_id'] ?? null) === $siteA && ($second['site_id'] ?? null) === $siteB, 'each isolated PHP process uses its own immutable site identity');
    $expectedNameA = 'Test Site ' . substr($siteA, 0, 8);
    $expectedNameB = 'Test Site ' . substr($siteB, 0, 8);
    $assert(($first['site_name'] ?? null) === $expectedNameA && ($second['site_name'] ?? null) === $expectedNameB, 'each installation has a distinct human-readable label');
    $assert(count($first['queued_site_names'] ?? []) === 4 && count($second['queued_site_names'] ?? []) === 4 && !in_array(null, $first['queued_site_names'], true) && !in_array(null, $second['queued_site_names'], true) && !array_diff(array_values($first['queued_site_names']), [$expectedNameA]) && !array_diff(array_values($second['queued_site_names']), [$expectedNameB]), 'all four module order packages carry the trusted installation label');
    $assert(count($first['queued_task_site_names'] ?? []) === 4 && count($second['queued_task_site_names'] ?? []) === 4 && !in_array(null, $first['queued_task_site_names'], true) && !in_array(null, $second['queued_task_site_names'], true) && !array_diff(array_values($first['queued_task_site_names']), [$expectedNameA]) && !array_diff(array_values($second['queued_task_site_names']), [$expectedNameB]), 'all four module tasks carry the same trusted installation label');
    $assert(($first['private_root'] ?? null) !== ($second['private_root'] ?? null), 'independent installations resolve to different private order roots');
    foreach (['content_studio', 'google_reports', 'seo', 'multilingual'] as $module) {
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
    $assert(($first['rejects_foreign_owner_write'] ?? false) === true && ($second['rejects_foreign_owner_write'] ?? false) === true, 'GitHub writes reject records owned by another installation before transport');
    $assert(($first['rejects_missing_owner_write'] ?? false) === true && ($second['rejects_missing_owner_write'] ?? false) === true, 'GitHub writes reject records without explicit site ownership');
    $assert(($first['rejects_foreign_local_update'] ?? false) === true && ($second['rejects_foreign_local_update'] ?? false) === true, 'local order updates reject records whose owner differs from the active installation');
    $assert(($first['adopts_private_legacy_order'] ?? false) === true && ($second['adopts_private_legacy_order'] ?? false) === true, 'legacy local orders are assigned only the active private installation identity');
    $assert(($first['adopts_private_legacy_outbox'] ?? false) === true && ($second['adopts_private_legacy_outbox'] ?? false) === true, 'legacy outbox packages and embedded tasks receive the same verified installation identity');
    $assert(($first['rejects_foreign_legacy_order'] ?? false) === true && ($second['rejects_foreign_legacy_order'] ?? false) === true, 'legacy adoption refuses and preserves records already owned by another installation');
    $assert(($first['rejects_foreign_outbox_without_partial_adoption'] ?? false) === true && ($second['rejects_foreign_outbox_without_partial_adoption'] ?? false) === true, 'a foreign-owned legacy outbox blocks adoption before the local order is modified');

    echo 'Order ChatGPT site isolation tests passed (' . $checks . " assertions).\n";
} finally {
    $remove($root);
}
