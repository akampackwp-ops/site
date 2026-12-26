<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$endpoint = file_get_contents($root . '/admin/content-transfer.php');
$transferUi = file_get_contents($root . '/admin/assets/content-transfer.js');
$transferAdmin = file_get_contents($root . '/app/content_transfer_admin.php');
$historyUi = file_get_contents($root . '/admin/assets/revision-history.js');
$historyRoute = file_get_contents($root . '/admin/revisions.php');
$editor = file_get_contents($root . '/admin/content-edit.php');
$menus = file_get_contents($root . '/admin/menus.php');
$footer = file_get_contents($root . '/admin/footer.php');
foreach ([$endpoint,$transferUi,$transferAdmin,$historyUi,$historyRoute,$editor,$menus,$footer] as $source) {
    if (!is_string($source)) throw new RuntimeException('Could not read revision/transfer source files.');
}
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('Revision/preview integration test failed: ' . $message);
};
$assert(str_contains($endpoint, "['copy','preview']") && !str_contains($endpoint, "['copy','preview','apply']"),
    'persistent transfer apply operation is disabled');
$assert(str_contains($endpoint, "if (\$operation === 'preview')") && str_contains($transferAdmin, 'function cms_admin_transfer_preview_content'),
    'server exposes a read-only content preview path');
$previewStart = strpos($transferAdmin, 'function cms_admin_transfer_preview_content');
$previewEnd = strpos($transferAdmin, '/** Apply a page/article envelope', $previewStart ?: 0);
$previewFunction = is_int($previewStart) && is_int($previewEnd) ? substr($transferAdmin, $previewStart, $previewEnd - $previewStart) : '';
$assert($previewFunction !== '' && !str_contains($previewFunction, 'cms_content_repository_update('),
    'content preview does not invoke repository writes');
$assert(str_contains($transferUi, "'X-Kaveh-Operation': 'preview'") && str_contains($transferUi, 'هنوز ذخیره نشده است')
    && !str_contains($transferUi, 'window.location.reload()'),
    'pasting JSON updates the editor without saving or reloading');
$assert(str_contains($historyRoute, 'cms_content_revisions_get') && str_contains($historyRoute, 'cms_content_revisions_push'),
    'history endpoint supports safe restore and keeps the displaced current version');
$assert(str_contains($historyUi, 'data.items') && str_contains($historyUi, 'revision_id') && str_contains($historyUi, 'بازگردانی'),
    'history dialog lists and restores selected revisions');
$assert(substr_count($editor, 'data-revision-history') === 2,
    'both page and article toolbars contain a history control');
$assert(str_contains($menus, "cms_content_revisions_push('menu'") && str_contains($footer, "cms_content_revisions_push('footer'"),
    'menu and footer saves record previous versions');
echo 'Revision and transfer preview integration tests: ' . $assertions . " assertions passed.\n";
