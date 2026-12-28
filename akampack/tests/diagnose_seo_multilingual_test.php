<?php
declare(strict_types=1);

$scriptPath = dirname(__DIR__, 2) . '/Tools/akam/diagnose_seo_multilingual.php';
$source = file_get_contents($scriptPath);
if (!is_string($source)) {
    throw new RuntimeException('Read-only local SEO/multilingual diagnostic script is missing.');
}
try {
    token_get_all($source, TOKEN_PARSE);
} catch (ParseError $error) {
    throw new RuntimeException('Local diagnostic PHP syntax is invalid: ' . $error->getMessage(), 0, $error);
}
$required = [
    "define('CMS_SKIP_MODULE_BOOT', true)",
    "cms_content_json_load(",
    '\$contentTree = is_array($document[\'content\'] ?? null)',
    '\$featured = is_array($contentTree[\'featured_image\'] ?? null)',
    "cms_seo_source_metadata_hash(",
    "cms_seo_content_category(",
    "editor-audits",
    "outbox/multilingual/",
    "deliveries/multilingual/",
    "revision_replacement_order_ids",
    "replacement_orders",
    "'remote_github_checks_performed' => false",
];
foreach ($required as $needle) {
    if (!str_contains($source, $needle)) {
        throw new RuntimeException('Local diagnostic is missing required evidence: ' . $needle);
    }
}
$forbidden = [
    'cms_order_chatgpt_import_multilingual(',
    'cms_order_chatgpt_publish_queued(',
    'cms_order_chatgpt_github_write(',
    'cms_order_chatgpt_github_read_if_exists(',
    'cms_content_json_save(',
    'cms_order_chatgpt_update_local_order(',
];
foreach ($forbidden as $needle) {
    if (str_contains($source, $needle)) {
        throw new RuntimeException('Local diagnostic must remain read-only and offline: ' . $needle);
    }
}
echo "Read-only local SEO and multilingual diagnostic contract passed.\n";
