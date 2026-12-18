<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/content_json.php';

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms-content-json-' . bin2hex(random_bytes(8));
$jsonRoot = $root . DIRECTORY_SEPARATOR . 'json';
if (!mkdir($root, 0700) || !mkdir($jsonRoot, 0700)) {
    throw new RuntimeException('Could not create isolated content JSON test storage.');
}
define('CMS_PRIVATE_PATH', $root);
define('CMS_JSON_PATH', $jsonRoot);

$tests = 0;
$assert = static function (bool $condition, string $label) use (&$tests): void {
    $tests++;

    if (!$condition) {
        throw new RuntimeException('Content JSON test failed: ' . $label);
    }
};
$throws = static function (callable $callback, string $label) use ($assert): void {
    try {
        $callback();
    } catch (Throwable) {
        $assert(true, $label);
        return;
    }
    $assert(false, $label);
};
try {
    $id = cms_content_json_new_id(1760000000000);
    $assert(cms_content_json_id_is_valid($id), 'generated ULID format');
    $assert(strlen($id) === 26, 'ULID length');
    $laterId = cms_content_json_new_id(1760000000001);
    $assert(strcmp($id, $laterId) < 0, 'ULID ordering follows timestamp');
    $assert(cms_content_json_id_is_valid(cms_content_json_new_id(281474976710655)), 'maximum ULID timestamp accepted');
    $throws(static fn () => cms_content_json_new_id(-1), 'negative ULID timestamp rejected');
    $throws(static fn () => cms_content_json_new_id(281474976710656), 'overflow ULID timestamp rejected');
    $assert(!cms_content_json_id_is_valid('../etc/passwd'), 'path traversal ID rejected');
    $assert(cms_content_json_type_is_valid('page'), 'page type accepted');
    $assert(cms_content_json_type_is_valid('article'), 'article type accepted');
    $assert(!cms_content_json_type_is_valid('user'), 'unknown type rejected');

    $initial = [
        'title' => 'صفحه آزمایشی',
        'sections' => [
            ['id' => 'section-one', 'type' => 'hero', 'data' => ['heading' => 'سلام']],
        ],
    ];
    $created = cms_content_json_save('page', $id, $initial);
    $assert($created['revision'] === 1, 'first revision is one');
    $assert($created['relative_path'] === 'pages/' . $id . '.json', 'canonical relative source path');
    $assert(preg_match('/\A[a-f0-9]{64}\z/D', $created['hash']) === 1, 'source hash generated');
    $loaded = cms_content_json_load('page', $id);
    $assert($loaded['hash'] === $created['hash'], 'loaded hash matches create hash');
    $assert($loaded['document']['content']['title'] === 'صفحه آزمایشی', 'Persian content round trip');
    $assert($loaded['document']['source_locale'] === 'fa-IR', 'source locale is Persian');
    $assert($loaded['document']['revision'] === 1, 'loaded revision');
    $assert($loaded['relative_path'] === $created['relative_path'], 'loaded relative path is stable');

    $updated = cms_content_json_save('page', $id, ['title' => 'ویرایش دوم'], $loaded['hash']);
    $assert($updated['revision'] === 2, 'revision increments');
    $assert($updated['hash'] !== $loaded['hash'], 'hash changes after update');
    $current = cms_content_json_load('page', $id);
    $assert($current['document']['content']['title'] === 'ویرایش دوم', 'current document replaced');
    $assert($current['document']['revision'] === 2, 'current revision is two');
    $invalidTimestampDocument = $current['document'];
    $invalidTimestampDocument['updated_at'] = '2026-99-99T99:99:99+99:99';
    $throws(
        static fn () => cms_content_json_validate_document($invalidTimestampDocument, 'page', $id),
        'invalid calendar timestamp rejected'
    );
    $invalidTimestampDocument['updated_at'] = "2026-01-01T00:00:00+00:00\0";
    $throws(
        static fn () => cms_content_json_validate_document($invalidTimestampDocument, 'page', $id),
        'timestamp containing null byte rejected'
    );
    $assert(is_file($jsonRoot . '/pages/revisions/' . $id . '/0000000001-' . $loaded['hash'] . '.json'), 'immutable first revision exists');
    $assert(is_file($jsonRoot . '/pages/revisions/' . $id . '/0000000002-' . $updated['hash'] . '.json'), 'immutable second revision exists');

    $purgeId = cms_content_json_new_id();
    $purgeCreated = cms_content_json_save('page', $purgeId, ['title' => 'صفحه برای پاک‌سازی']);
    $purgeUpdated = cms_content_json_save('page', $purgeId, ['title' => 'نسخه نهایی'], $purgeCreated['hash']);
    $purgePaths = cms_content_json_paths('page', $purgeId);
    $purgeLock = fopen($purgePaths['lock'], 'c+b');
    $assert(is_resource($purgeLock) && flock($purgeLock, LOCK_EX | LOCK_NB), 'purge test holds the required exclusive content lock');
    try {
        $assert(@unlink($purgePaths['current']), 'simulate interruption after current source removal');
        cms_content_json_purge_locked($purgePaths, 'page', $purgeId, $purgeUpdated['hash']);
        $assert(!file_exists($purgePaths['current']) && !file_exists($purgePaths['revisions']), 'purge resumes from the immutable current revision after source removal');
        cms_content_json_purge_locked($purgePaths, 'page', $purgeId, $purgeUpdated['hash']);
        $assert(!file_exists($purgePaths['revisions']), 'completed purge is safe to retry');
        mkdir($purgePaths['revisions'], 0700);
        cms_content_json_purge_locked($purgePaths, 'page', $purgeId, $purgeUpdated['hash']);
        $assert(!file_exists($purgePaths['revisions']), 'purge removes an empty revision directory left by an interrupted final cleanup');
    } finally {
        flock($purgeLock, LOCK_UN);
        fclose($purgeLock);
    }
    $historyId = cms_content_json_new_id();
    $historyOne = cms_content_json_save('article', $historyId, ['title' => 'نسخه اول']);
    $historyTwo = cms_content_json_save('article', $historyId, ['title' => 'نسخه دوم'], $historyOne['hash']);
    $historyThree = cms_content_json_save('article', $historyId, ['title' => 'نسخه جاری'], $historyTwo['hash']);
    $historyPaths = cms_content_json_paths('article', $historyId);
    $historyLock = cms_content_json_open_lock($historyPaths['lock']);
    $assert(flock($historyLock, LOCK_EX | LOCK_NB), 'history purge obtains exclusive content lock');
    try {
        $historyResult = cms_content_json_purge_history_locked($historyPaths, 'article', $historyId, $historyThree['hash']);
        $assert($historyResult['deleted_files'] === 3, 'history purge removes every immutable revision');
        $assert($historyResult['deleted_bytes'] > 0, 'history purge reports removed bytes');
        $assert(is_file($historyPaths['current']), 'history purge preserves current source JSON');
        $historyCurrent = cms_content_json_read_path($historyPaths['current']);
        $assert($historyCurrent['hash'] === $historyThree['hash'], 'history purge preserves the SQL-bound current hash');
        $assert(count(array_diff(scandir($historyPaths['revisions']) ?: [], ['.', '..'])) === 0, 'history purge leaves no immutable revision copies');
        $historyRetry = cms_content_json_purge_history_locked($historyPaths, 'article', $historyId, $historyThree['hash']);
        $assert($historyRetry['deleted_files'] === 0, 'history purge is safe to retry');
    } finally {
        flock($historyLock, LOCK_UN);
        fclose($historyLock);
    }

    $unsafeHistoryId = cms_content_json_new_id();
    $unsafeHistoryOne = cms_content_json_save('page', $unsafeHistoryId, ['title' => 'safe one']);
    $unsafeHistoryTwo = cms_content_json_save('page', $unsafeHistoryId, ['title' => 'safe two'], $unsafeHistoryOne['hash']);
    $unsafeHistoryPaths = cms_content_json_paths('page', $unsafeHistoryId);
    $unsafeHistoryLock = cms_content_json_open_lock($unsafeHistoryPaths['lock']);
    $assert(flock($unsafeHistoryLock, LOCK_EX | LOCK_NB), 'mismatch test obtains exclusive content lock');
    try {
        $throws(
            static fn () => cms_content_json_purge_history_locked(
                $unsafeHistoryPaths,
                'page',
                $unsafeHistoryId,
                str_repeat('0', 64)
            ),
            'history purge rejects a SQL/current hash mismatch'
        );
        $assert(is_file($unsafeHistoryPaths['current']), 'hash mismatch preserves current source');
        $assert(count(array_diff(scandir($unsafeHistoryPaths['revisions']) ?: [], ['.', '..'])) === 2, 'hash mismatch preserves all revision files');
    } finally {
        flock($unsafeHistoryLock, LOCK_UN);
        fclose($unsafeHistoryLock);
    }

    $lockPath = $jsonRoot . '/locks/' . $id . '.lock';
    $heldLock = fopen($lockPath, 'c+b');
    $assert(is_resource($heldLock) && flock($heldLock, LOCK_EX | LOCK_NB), 'test writer lock acquired');
    $throws(static fn () => cms_content_json_load('page', $id), 'reader rejected while writer lock is held');
    flock($heldLock, LOCK_UN);
    fclose($heldLock);

    $throws(static fn () => cms_content_json_save('page', $id, ['title' => 'stale'], $loaded['hash']), 'stale writer rejected');
    $throws(static fn () => cms_content_json_save('page', $id, ['title' => 'duplicate']), 'create over existing file rejected');
    $throws(static fn () => cms_content_json_load('article', $id), 'page source is not readable through article path');
    $throws(static fn () => cms_content_json_save('page', cms_content_json_new_id(), ['sections' => ['not-a-list-key' => []]]), 'associative sections rejected');
    $throws(static fn () => cms_content_json_save('page', cms_content_json_new_id(), ['sections' => null]), 'explicitly null sections rejected');
    $throws(static fn () => cms_content_json_save('page', cms_content_json_new_id(), ['bad' => new stdClass()]), 'object values rejected');
    $throws(static fn () => cms_content_json_save('page', cms_content_json_new_id(), ['bad' => fopen('php://memory', 'r')]), 'resource values rejected');
    $throws(static fn () => cms_content_json_save('page', cms_content_json_new_id(), []), 'empty content rejected');
    $throws(static fn () => cms_content_json_save('page', cms_content_json_new_id(), ['bad' => INF]), 'non-finite float rejected');
    $throws(
        static fn () => cms_content_json_save('page', cms_content_json_new_id(), ['bad' => "\xB1\x31"]),
        'invalid UTF-8 content rejected'
    );
    $invalidKeyContent = ["\xB1" => 'value'];
    $throws(
        static fn () => cms_content_json_save('page', cms_content_json_new_id(), $invalidKeyContent),
        'invalid UTF-8 object key rejected'
    );
    $nodeHeavyContent = ['items' => range(1, 100001)];
    $throws(
        static fn () => cms_content_json_save('page', cms_content_json_new_id(), $nodeHeavyContent),
        'excessive content node count rejected'
    );
    $deepValue = 'leaf';
    for ($depth = 0; $depth < 34; $depth++) {
        $deepValue = ['nested' => $deepValue];
    }
    $throws(
        static fn () => cms_content_json_save('page', cms_content_json_new_id(), ['deep' => $deepValue]),
        'excessive content nesting rejected'
    );
    $oversizedId = cms_content_json_new_id();
    $throws(
        static fn () => cms_content_json_save('page', $oversizedId, ['body' => str_repeat('x', CMS_CONTENT_JSON_MAX_BYTES)]),
        'document envelope size limit enforced'
    );
    $assert(!is_file($jsonRoot . '/pages/' . $oversizedId . '.json'), 'oversized document is not persisted');
    $throws(static fn () => cms_content_json_save('page', $id, ['title' => 'bad hash'], 'bad'), 'malformed concurrency hash rejected');

    $articleId = cms_content_json_new_id();
    $article = cms_content_json_save('article', $articleId, ['title' => 'مقاله']);
    $articleLoaded = cms_content_json_load('article', $articleId);
    $assert($articleLoaded['hash'] === $article['hash'], 'article storage path works');
    $assert(!is_file($jsonRoot . '/pages/' . $articleId . '.json'), 'article not written under pages');

    $discardId = cms_content_json_new_id();
    $discardedSource = cms_content_json_save('page', $discardId, ['title' => 'rollback']);
    $throws(
        static fn () => cms_content_json_discard_created('page', $discardId, str_repeat('0', 64)),
        'cleanup refuses a mismatched current hash'
    );
    $assert(is_file($jsonRoot . '/pages/' . $discardId . '.json'), 'mismatched cleanup preserves current source');
    cms_content_json_discard_created('page', $discardId, $discardedSource['hash']);
    $assert(!is_file($jsonRoot . '/pages/' . $discardId . '.json'), 'matching cleanup removes current source');
    $assert(!is_file($jsonRoot . '/pages/revisions/' . $discardId . '/' . sprintf('%010d-%s.json', 1, $discardedSource['hash'])), 'matching cleanup removes created revision');

    $missingRevisionId = cms_content_json_new_id();
    $missingRevisionSource = cms_content_json_save('page', $missingRevisionId, ['title' => 'missing revision']);
    $missingRevisionPath = $jsonRoot . '/pages/revisions/' . $missingRevisionId . '/'
        . sprintf('%010d-%s.json', 1, $missingRevisionSource['hash']);
    unlink($missingRevisionPath);
    $throws(
        static fn () => cms_content_json_discard_created('page', $missingRevisionId, $missingRevisionSource['hash']),
        'cleanup refuses when immutable revision is missing'
    );
    $assert(is_file($jsonRoot . '/pages/' . $missingRevisionId . '.json'), 'missing revision cleanup preserves current source');

    if (PHP_OS_FAMILY !== 'Windows' && function_exists('symlink')) {
        $revisionDirectoryId = cms_content_json_new_id();
        $revisionDirectorySource = cms_content_json_save('page', $revisionDirectoryId, ['title' => 'revision directory link']);
        $revisionDirectoryPath = $jsonRoot . '/pages/revisions/' . $revisionDirectoryId;
        $revisionDirectoryBackup = $root . '/revision-directory-backup';
        $revisionDirectoryTarget = $root . '/revision-directory-target';
        mkdir($revisionDirectoryTarget, 0700);
        file_put_contents($revisionDirectoryTarget . '/sentinel', 'outside revision directory');
        if (rename($revisionDirectoryPath, $revisionDirectoryBackup)) {
            if (symlink($revisionDirectoryTarget, $revisionDirectoryPath)) {
                $throws(
                    static fn () => cms_content_json_load('page', $revisionDirectoryId),
                    'reader rejects symbolic per-content revision directory'
                );
                $throws(
                    static fn () => cms_content_json_save('page', $revisionDirectoryId, ['title' => 'must not write'], $revisionDirectorySource['hash']),
                    'writer rejects symbolic per-content revision directory'
                );
                $assert(
                    file_get_contents($revisionDirectoryTarget . '/sentinel') === 'outside revision directory',
                    'symbolic per-content revision directory target remains unchanged'
                );
                unlink($revisionDirectoryPath);
            }
            if (!rename($revisionDirectoryBackup, $revisionDirectoryPath)) {
                throw new RuntimeException('Could not restore per-content revision directory.');
            }
        }
    }

    if (PHP_OS_FAMILY !== 'Windows' && function_exists('symlink')) {
        $revisionLinkId = cms_content_json_new_id();
        $revisionLinkSource = cms_content_json_save('page', $revisionLinkId, ['title' => 'revision link']);
        $revisionLinkPath = $jsonRoot . '/pages/revisions/' . $revisionLinkId . '/'
            . sprintf('%010d-%s.json', 1, $revisionLinkSource['hash']);
        $revisionLinkTarget = $root . '/revision-link-target';
        file_put_contents($revisionLinkTarget, 'outside revision');
        unlink($revisionLinkPath);
        if (symlink($revisionLinkTarget, $revisionLinkPath)) {
            $throws(
                static fn () => cms_content_json_discard_created('page', $revisionLinkId, $revisionLinkSource['hash']),
                'cleanup rejects symbolic link immutable revision'
            );
            $assert(
                file_get_contents($revisionLinkTarget) === 'outside revision',
                'symbolic immutable revision target remains unchanged'
            );
            $assert(
                is_file($jsonRoot . '/pages/' . $revisionLinkId . '.json'),
                'symbolic immutable revision preserves current source'
            );
            unlink($revisionLinkPath);
        } else {
            file_put_contents(
                $revisionLinkPath,
                file_get_contents($revisionLinkTarget)
            );
        }
    }

    if (PHP_OS_FAMILY !== 'Windows' && function_exists('symlink')) {
        $lockPath = $jsonRoot . '/locks/' . $id . '.lock';
        $lockTarget = $root . '/lock-target';
        file_put_contents($lockTarget, 'not a lock');
        unlink($lockPath);
        if (symlink($lockTarget, $lockPath)) {
            $throws(static fn () => cms_content_json_load('page', $id), 'reader rejects symbolic link lock');
            $throws(
                static fn () => cms_content_json_save('page', $id, ['title' => 'must not write'], $updated['hash']),
                'writer rejects symbolic link lock'
            );
            $throws(
                static fn () => cms_content_json_discard_created('page', $id, $updated['hash']),
                'cleanup rejects symbolic link lock'
            );
            $assert(file_get_contents($lockTarget) === 'not a lock', 'symbolic link target remains unchanged');
            $assert(is_file($jsonRoot . '/pages/' . $id . '.json'), 'symbolic link lock preserves source');
            unlink($lockPath);
        }
    }

    if (PHP_OS_FAMILY !== 'Windows' && function_exists('symlink')) {
        foreach ([
            $jsonRoot . '/pages',
            $jsonRoot . '/pages/revisions',
            $jsonRoot . '/locks',
        ] as $directoryIndex => $directoryPath) {
            $outsideDirectory = $root . '/outside-directory-' . $directoryIndex;
            $backupDirectory = $root . '/directory-backup-' . $directoryIndex;
            mkdir($outsideDirectory, 0700);
            file_put_contents($outsideDirectory . '/sentinel', 'outside storage');
            if (rename($directoryPath, $backupDirectory)) {
                if (symlink($outsideDirectory, $directoryPath)) {
                    $throws(
                        static fn () => cms_content_json_load('page', $id),
                        'reader rejects symbolic link storage directory ' . $directoryIndex
                    );
                    $throws(
                        static fn () => cms_content_json_save('page', $id, ['title' => 'must not write'], $updated['hash']),
                        'writer rejects symbolic link storage directory ' . $directoryIndex
                    );
                    $assert(
                        file_get_contents($outsideDirectory . '/sentinel') === 'outside storage',
                        'symbolic storage directory target remains unchanged ' . $directoryIndex
                    );
                    unlink($directoryPath);
                }
                if (!rename($backupDirectory, $directoryPath)) {
                    throw new RuntimeException('Could not restore isolated JSON storage directory.');
                }
            }
        }
    }

    $currentPath = $jsonRoot . '/pages/' . $id . '.json';
    $bytes = file_get_contents($currentPath);
    $invalidDocument = $current['document'];
    $invalidDocument['content']['sections'] = null;
    file_put_contents($currentPath, json_encode($invalidDocument, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $throws(static fn () => cms_content_json_load('page', $id), 'persisted null sections rejected on load');
    $invalidTimestampDocument = $current['document'];
    $invalidTimestampDocument['updated_at'] = '2026-02-30T25:61:61+00:00';
    file_put_contents(
        $currentPath,
        json_encode($invalidTimestampDocument, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
    );
    $throws(static fn () => cms_content_json_load('page', $id), 'persisted invalid timestamp rejected on load');
    file_put_contents($currentPath, '{"broken":');
    $throws(static fn () => cms_content_json_load('page', $id), 'corrupt JSON rejected');
    file_put_contents($currentPath, $bytes);
    $assert(hash('sha256', file_get_contents($currentPath)) === $updated['hash'], 'restored source hash');
    if (PHP_OS_FAMILY !== 'Windows' && function_exists('symlink')) {
        $currentTarget = $root . '/current-target';
        file_put_contents($currentTarget, 'not a content source');
        unlink($currentPath);
        if (symlink($currentTarget, $currentPath)) {
            $throws(static fn () => cms_content_json_load('page', $id), 'reader rejects symbolic link current source');
            $throws(
                static fn () => cms_content_json_save('page', $id, ['title' => 'must not write'], $updated['hash']),
                'writer rejects symbolic link current source'
            );
            $assert(file_get_contents($currentTarget) === 'not a content source', 'symbolic current target remains unchanged');
            unlink($currentPath);
            file_put_contents($currentPath, $bytes);
            $assert(hash('sha256', file_get_contents($currentPath)) === $updated['hash'], 'current source restored after symlink test');
        } else {
            file_put_contents($currentPath, $bytes);
        }
    }

    if (PHP_OS_FAMILY !== 'Windows' && function_exists('symlink')) {
        $relocatedRoot = $root . '-relocated';
        if (rename($root, $relocatedRoot)) {
            if (symlink($relocatedRoot, $root)) {
                $throws(
                    static fn () => cms_content_json_load('page', $id),
                    'private storage parent symbolic link rejected'
                );
                unlink($root);
            }
            if (!rename($relocatedRoot, $root)) {
                throw new RuntimeException('Could not restore isolated content JSON test storage.');
            }
        }
    }

    echo 'Content JSON tests passed (' . $tests . " assertions).\n";
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($root);
}
