<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/site_maintenance.php';

$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('Site maintenance test failed: ' . $label);
    }
};

$assert(cms_maintenance_quote_identifier('content_items') === '`content_items`', 'simple table identifier is quoted');
$assert(cms_maintenance_quote_identifier('odd`table') === '`odd``table`', 'embedded identifier quote is escaped');
$assert(cms_maintenance_quote_identifier('') === '``', 'empty identifier remains safely quoted');
$assert(cms_maintenance_quote_identifier('select') === '`select`', 'reserved keyword is quoted as an identifier');
echo 'Site maintenance tests passed: ' . $checks . PHP_EOL;
