<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $contents = file_get_contents($path);
    if (!is_string($contents)) {
        throw new RuntimeException('Could not read content admin route: ' . $relative);
    }
    return $contents;
};
$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Content admin route contract failed: ' . $label);
    }
};

$list = $read('admin/content.php');
$contentAdmin = $read('app/content_admin.php');
$create = $read('admin/content-create.php');
$edit = $read('admin/content-edit.php');
$auditWriter = $read('app/security_audit.php');
$auditPage = $read('admin/audit.php');
$dashboard = $read('admin/index.php');

$assert(str_contains($list, "cms_require_permission('content.manage')"), 'list route checks content permission');
$assert(str_contains($create, "cms_require_permission('content.manage')"), 'create route checks content permission');
$assert(str_contains($edit, "cms_require_permission('content.manage')"), 'edit route checks content permission');
$assert(str_contains($create, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'create route validates CSRF');
$assert(str_contains($edit, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'edit route validates CSRF');
$assert(str_contains($create, 'cms_content_repository_create_draft(cms_auth_db(), (int) $actor[\'id\']'), 'author comes from authenticated session');
$assert(str_contains($edit, 'cms_content_repository_update_draft($pdo, $id, $postedHash'), 'edit route uses optimistic repository update');
$assert(!str_contains($list, 'source_json_path') && !str_contains($list, 'source_document'), 'list route does not expose private source');
$assert(str_contains($auditWriter, '\'content_draft_created\'') && str_contains($auditWriter, '\'content_draft_updated\''), 'audit writer allow-lists content events');
$assert(str_contains($auditPage, '\'content_draft_created\'') && str_contains($auditPage, '\'content_draft_updated\''), 'audit page labels content events');
$assert(str_contains($dashboard, "'/admin/content.php'"), 'dashboard links to content management');
$assert(str_contains($list, "(\$_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'"), 'HEAD requests do not consume flash notices');
$assert(str_contains($list, "cms_content_admin_flash_take(\$_SESSION)"), 'GET list consumes one-time flash notice');
$assert(str_contains($list, "require_once dirname(__DIR__) . '/app/content_admin.php';"), 'list route loads notice helper');
$assert(str_contains($contentAdmin, "\$notice['expires_at'] <= (\$now ?? time())"), 'flash expires at exact TTL boundary');

echo "Content admin route contract tests passed (15 assertions).\n";
