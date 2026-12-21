<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$adminCommon = file_get_contents($root . '/admin/assets/admin-common.css');
$contentCss = file_get_contents($root . '/admin/assets/content.css');
$contentRoute = file_get_contents($root . '/admin/content.php');
if (!is_string($adminCommon) || !is_string($contentCss) || !is_string($contentRoute)) {
    throw new RuntimeException('Admin CSS token test could not read its source files.');
}

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Admin CSS token test failed: ' . $message);
    }
};

$tokens = [
    '--admin-ink',
    '--admin-text',
    '--admin-muted',
    '--admin-line',
    '--admin-line-soft',
    '--admin-border',
    '--admin-surface',
    '--admin-canvas',
    '--admin-accent',
    '--admin-accent-link',
    '--admin-accent-soft',
];
foreach ($tokens as $token) {
    $assert(str_contains($adminCommon, $token . ':'), 'shared token is defined: ' . $token);
}
$assert(str_contains($contentCss, 'color:var(--admin-accent-link)') && str_contains($contentCss, 'background:var(--admin-accent-soft)'), 'content navigation uses shared accent tokens');
$assert(str_contains($contentCss, 'border:1px solid var(--admin-line)') && str_contains($contentCss, 'color:var(--admin-muted)'), 'content surfaces and metadata use shared line and muted tokens');
$assert(substr_count($contentCss, '.content-actions{') === 1, 'content action base styles are declared once without losing responsive modifiers');
$commonPosition = strpos($contentRoute, '/admin/assets/admin-common.css');
$contentPosition = strpos($contentRoute, '/admin/assets/content.css');
$assert($commonPosition !== false && $contentPosition !== false && $commonPosition < $contentPosition, 'shared admin tokens load before content component styles');

echo 'Admin CSS token tests passed (' . $assertions . " assertions).\\n";
