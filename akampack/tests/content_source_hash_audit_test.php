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
$assert(str_contains($source, "WHERE status = 'published'"), 'audit scopes the report to published content');
$assert(str_contains($source, 'cms_content_json_read_path($filePath)'), 'audit hashes exact bytes through the checked read-only file reader');
$assert(str_contains($source, 'hash_equals($expectedHash, $file[\'hash\'])'), 'audit compares the file hash with SQL metadata');
$assert(!str_contains($source, 'cms_content_json_paths('), 'audit does not call the path helper that may create directories or chmod them');
$assert(!preg_match('/\\b(?:INSERT\\s+INTO|UPDATE\\s+[a-z_]+|DELETE\\s+FROM|ALTER\\s+TABLE|DROP\\s+TABLE|CREATE\\s+TABLE)\\b/i', $source), 'audit contains no SQL mutation statements');
$assert(!preg_match('/\\b(?:file_put_contents|fwrite|unlink|rename|mkdir|chmod)\\s*\\(/i', $source), 'audit contains no filesystem mutation calls');

echo "Content source hash audit tests passed: 7 assertions.\n";
