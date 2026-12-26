<?php
declare(strict_types=1);

$temporaryRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-revisions-test-' . bin2hex(random_bytes(6));
$jsonDirectory = $temporaryRoot . DIRECTORY_SEPARATOR . 'json';
if (!mkdir($temporaryRoot, 0700) || !mkdir($jsonDirectory, 0700)) {
    throw new RuntimeException('Could not create revision test directory.');
}
define('CMS_JSON_PATH', $jsonDirectory);
require_once dirname(__DIR__) . '/app/content_revisions.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('Revision history test failed: ' . $message);
};
try {
    for ($version = 1; $version <= 5; $version++) {
        $assert(cms_content_revisions_push('page', 'page-public-id', ['title' => 'نسخه ' . $version, 'document' => ['body' => 'نسخه ' . $version]]),
            'snapshot ' . $version . ' is stored');
    }
    $items = cms_content_revisions_list('page', 'page-public-id');
    $assert(count($items) === 4, 'only four revisions are retained');
    $assert($items[0]['title'] === 'نسخه 5' && $items[3]['title'] === 'نسخه 2', 'four retained revisions are newest-first');
    $snapshot = cms_content_revisions_get('page', 'page-public-id', $items[0]['revision_id']);
    $assert(($snapshot['title'] ?? null) === 'نسخه 5', 'selected revision returns its full snapshot');
    $assert(cms_content_revisions_list('article', 'page-public-id') === [], 'revision keys are isolated by content type');
    $invalidRejected = false;
    try { cms_content_revisions_list('unknown', 'page-public-id'); } catch (InvalidArgumentException) { $invalidRejected = true; }
    $assert($invalidRejected, 'unknown revision types are rejected');
    $missingRejected = cms_content_revisions_get('page', 'page-public-id', str_repeat('f', 24)) === null;
    $assert($missingRejected, 'unknown revision identifiers return no snapshot');
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporaryRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) { $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname()); }
    @rmdir($temporaryRoot);
}
echo 'Revision history tests: ' . $assertions . " assertions passed.\n";
