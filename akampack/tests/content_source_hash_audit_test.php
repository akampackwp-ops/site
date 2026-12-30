<?php
declare(strict_types=1);

$scriptPath = dirname(__DIR__) . '/bin/audit_content_source_hashes.php';
$source = file_get_contents($scriptPath);
if (!is_string($source)) {
    throw new RuntimeException('Could not read the content source hash audit script.');
}
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Content source hash audit test failed: ' . $message);
    }
};

$assert(str_contains($source, "if (PHP_SAPI !== 'cli')"), 'audit is CLI-only and cannot be invoked over HTTP');
$adminPath = dirname(__DIR__) . '/admin/content-integrity.php';
$adminSource = file_get_contents($adminPath);
if (!is_string($adminSource)) {
    throw new RuntimeException('Could not read the admin content integrity page.');
}
$assert(str_contains($adminSource, "cms_require_permission('settings.manage')"), 'admin report requires settings management permission');
$layoutSource = file_get_contents(dirname(__DIR__) . '/admin/layout-start.php');
if (!is_string($layoutSource)) {
    throw new RuntimeException('Could not read the admin navigation layout.');
}
$assert(str_contains($layoutSource, "'url' => '/admin/content-integrity.php'") && str_contains($layoutSource, "'permission' => 'settings.manage'"), 'admin navigation exposes the report only under settings management permission');
$assert(str_contains($adminSource, "['GET', 'HEAD']"), 'admin report is read-only and rejects mutation request methods');
$assert(str_contains($adminSource, 'cms_content_json_read_path($filePath)'), 'admin report hashes exact bytes through the safe read-only reader');
$assert(str_contains($adminSource, "WHERE status = 'published'"), 'admin report checks published content only');
$assert(str_contains($adminSource, 'substr($dbHash, 0, 16)'), 'admin report limits displayed hashes to a short prefix');
$assert(!preg_match('/\\b(?:INSERT\\s+INTO|UPDATE\\s+[a-z_]+|DELETE\\s+FROM|ALTER\\s+TABLE|DROP\\s+TABLE|CREATE\\s+TABLE)\\b/i', $adminSource), 'admin report contains no SQL mutation statements');
$assert(!preg_match('/\\b(?:file_put_contents|fwrite|unlink|rename|mkdir|chmod)\\s*\\(/i', $adminSource), 'admin report contains no filesystem mutation calls');
$assert(str_contains($source, "WHERE status = 'published'"), 'audit scopes the report to published content');
$assert(str_contains($source, 'cms_content_json_read_path($filePath)'), 'audit hashes exact bytes through the checked read-only file reader');
$assert(str_contains($source, 'hash_equals($expectedHash, $file[\'hash\'])'), 'audit compares the file hash with SQL metadata');
$assert(!str_contains($source, 'cms_content_json_paths('), 'audit does not call the path helper that may create directories or chmod them');
$assert(!preg_match('/\\b(?:INSERT\\s+INTO|UPDATE\\s+[a-z_]+|DELETE\\s+FROM|ALTER\\s+TABLE|DROP\\s+TABLE|CREATE\\s+TABLE)\\b/i', $source), 'audit contains no SQL mutation statements');
$assert(!preg_match('/\\b(?:file_put_contents|fwrite|unlink|rename|mkdir|chmod)\\s*\\(/i', $source), 'audit contains no filesystem mutation calls');

echo "Content source hash audit tests passed: 15 assertions.\n";
