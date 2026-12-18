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

$privateRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms-maintenance-' . bin2hex(random_bytes(8));
if (!mkdir($privateRoot, 0700)) {
    throw new RuntimeException('Could not create isolated maintenance test storage.');
}
define('CMS_PRIVATE_PATH', $privateRoot);
try {
    $backupDirectory = cms_maintenance_backup_directory();
    $assert(is_dir($backupDirectory), 'private backup directory is created');
    $assert(dirname($backupDirectory) === realpath($privateRoot), 'backup directory stays directly below private storage');

    if (class_exists(ZipArchive::class)) {
        $validName = 'backup-20261218-123456-' . str_repeat('a', 32) . '.zip';
        $archive = new ZipArchive();
        $assert($archive->open($backupDirectory . DIRECTORY_SEPARATOR . $validName, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'test backup archive opens');
        $assert($archive->addFromString('database.sql', '-- test dump'), 'test database dump is added');
        $assert($archive->addFromString('backup-manifest.json', '{}'), 'test manifest is added');
        $assert($archive->close(), 'test backup archive closes');
        file_put_contents($backupDirectory . DIRECTORY_SEPARATOR . 'backup-20261218-123456-' . str_repeat('b', 32) . '.tmp', 'not a backup');
        $listed = cms_maintenance_backup_list();
        $assert(count($listed) === 1 && $listed[0]['name'] === $validName, 'backup listing accepts only canonical ZIP names');
    } else {
        $assert(true, 'ZIP extension is optional for isolated non-archive tests');
    }
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($privateRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($privateRoot);
}

echo 'Site maintenance tests passed: ' . $checks . PHP_EOL;
