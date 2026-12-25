<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/version.php';
require_once dirname(__DIR__) . '/app/system_updates.php';

$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('System update test failed: ' . $label);
};
$throws = static function (callable $callback): bool {
    try { $callback(); return false; } catch (Throwable) { return true; }
};

$assert(cms_update_package_sizes_validate(['small' => 1024, 'medium' => 2048]) === 3072, 'package size validator returns the expanded byte total');
$assert($throws(static fn () => cms_update_package_sizes_validate(array_fill(0, 16, CMS_UPDATE_PACKAGE_MAX_FILE_BYTES))),
    'package creation rejects aggregate expanded size above the import limit');
$assert($throws(static fn () => cms_update_package_sizes_validate(['app/core.php' => 1024], 52428801)),
    'package creation rejects compressed ZIP size above the 50 MB upload limit');
$assert(cms_update_path_is_managed('app/bootstrap.php'), 'core PHP is transferable');
$assert(cms_update_path_is_managed('modules/chatbot/module.json'), 'module manifest is transferable');
$assert(cms_update_path_is_managed('modules/.htaccess'), 'nested runtime access rules are transferable');
$assert(cms_update_path_is_managed('modules/content_studio/order.schema.json'), 'runtime JSON schemas are transferable as code contracts');
$assert(cms_update_path_is_managed('modules/chatbot/prompts/company-assistant.txt'), 'module runtime prompts are transferable');
$assert(!cms_update_path_is_managed('modules/chatbot/defaults/knowledge/public/moarefi-panter.txt'), 'site-specific default knowledge is excluded');
$assert(!cms_update_path_is_managed('modules/test_fixture_b35265342b65/module.json'), 'test fixture modules are excluded');
$assert(cms_update_path_is_managed('admin/assets/settings.css'), 'admin styles are transferable');
$assert(!cms_update_path_is_managed('.user.ini'), 'per-install PHP runtime configuration is excluded');
$assert(!cms_update_path_is_managed('app/CON.php'), 'Windows reserved device names are excluded');
$assert(!cms_update_path_is_managed('app/trailing. /core.php'), 'Windows trailing dot and space segments are excluded');
$assert($throws(static fn () => cms_update_package_paths_validate(['app/Core.php', 'app/core.php'])), 'case-insensitive file path collisions are rejected');
$assert($throws(static fn () => cms_update_package_paths_validate(['app/node.php', 'app/node.php/child.php'])), 'file and directory prefix collisions are rejected');
$assert($throws(static fn () => cms_update_package_paths_validate(['app/core.php'], ['app/CORE.php'])), 'case-insensitive update/delete collisions are rejected');
foreach ([
    'config.php', 'private/config.json', 'app/storage/state.json', 'modules/chatbot/storage/data.json',
    'modules/chatbot/tests/module_test.php', 'media/photo.jpg', 'published/page.html',
    'order-chatgpt/orders.json', '../outside.php', '/absolute.php', 'app/../config.php',
    'modules/chatbot/data/content.json', 'admin/assets/logo.png',
] as $blocked) {
    $assert(!cms_update_path_is_managed($blocked), 'site data, images, tests and traversal are excluded: ' . $blocked);
}

if (!class_exists(ZipArchive::class)) {
    echo 'System update tests passed: ' . $checks . ' assertions (ZIP integration skipped: extension unavailable)' . PHP_EOL;
    exit(0);
}

$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-update-test-' . bin2hex(random_bytes(8));
$source = $base . DIRECTORY_SEPARATOR . 'source';
$target = $base . DIRECTORY_SEPARATOR . 'target';
$privateSource = $base . DIRECTORY_SEPARATOR . 'private-source';
$privateTarget = $base . DIRECTORY_SEPARATOR . 'private-target';
foreach ([$source, $target, $privateSource, $privateTarget] as $directory) {
    if (!mkdir($directory, 0700, true)) throw new RuntimeException('Could not create update test fixture.');
}
try {
    foreach ([$source, $target] as $root) {
        mkdir($root . '/app', 0700);
        mkdir($root . '/modules/demo', 0700, true);
        mkdir($root . '/media', 0700);
        file_put_contents($root . '/media/site-photo.jpg', 'site-specific-photo');
        file_put_contents($root . '/app/core.php', 'old-core');
        file_put_contents($root . '/modules/demo/module.json', '{"slug":"demo"}');
        file_put_contents($root . '/modules/demo/schema.schema.json', '{"type":"object"}');
        file_put_contents($root . '/modules/demo/module.php', 'old-module');
        file_put_contents($root . '/modules/.htaccess', 'Deny from all');
        file_put_contents($root . '/.user.ini', 'upload_max_filesize=8M');
        file_put_contents($root . '/app/site-data.json', '{"site":"unique"}');
    }
    file_put_contents($source . '/app/obsolete.php', 'obsolete');
    file_put_contents($target . '/app/target-only.php', 'target-only-custom-code');
    file_put_contents($target . '/app/site-data.json', '{"site":"target-data"}');
    file_put_contents($target . '/media/site-photo.jpg', 'target-photo');

    $first = cms_update_release_create('نسخه آزمایشی اول', $source, $privateSource);
    $assert(is_file($privateSource . '/updates/releases/' . $first['file_name']), 'release ZIP is stored outside the web root');
    $assert(cms_update_current_version($privateSource)['name'] === 'نسخه آزمایشی اول', 'source installation version changes after release creation');
    $listedReleases = cms_update_release_list($privateSource);
    $assert(($listedReleases[0]['version_name'] ?? '') === 'نسخه آزمایشی اول', 'release history exposes its display name');
    $package1 = $privateSource . '/updates/releases/' . $first['file_name'];
    $packageZip = new ZipArchive();
    $assert($packageZip->open($package1) === true, 'created package can be inspected');
    $assert($packageZip->locateName('files/modules/demo/module.json') !== false, 'module runtime manifest is packaged');
    $assert($packageZip->locateName('files/modules/demo/schema.schema.json') !== false, 'runtime schema contract is packaged');
    $assert($packageZip->locateName('files/modules/.htaccess') !== false, 'nested web access rules are packaged');
    $assert($packageZip->locateName('files/app/site-data.json') === false, 'site JSON is not packaged');
    $assert($packageZip->locateName('files/media/site-photo.jpg') === false, 'media files are not packaged');
    $assert($packageZip->locateName('files/.user.ini') === false, 'site PHP runtime settings are not packaged');
    $packageZip->close();
    $import1 = cms_update_package_import($package1, $target, $privateTarget);
    $assert($import1['version_id'] === $first['version_id'], 'target imports exact package version');
    $targetStateAfterImport = cms_update_json_read($privateTarget . '/updates/current.json');
    $rollbackDirectory = (string) ($targetStateAfterImport['rollback_directory'] ?? '');
    $rollbackPath = $privateTarget . '/updates/rollback/' . $rollbackDirectory;
    $assert($rollbackDirectory !== '' && is_dir($rollbackPath), 'pre-update code backup is retained in the private rollback workspace');
    $assert(file_get_contents($rollbackPath . '/app/core.php') === 'old-core', 'rollback backup contains the original core before replacement');
    $assert(!file_exists($rollbackPath . '/app/site-data.json') && !file_exists($rollbackPath . '/media/site-photo.jpg'),
        'rollback backup excludes site-specific JSON and media as well as the update package');
    $assert(file_get_contents($target . '/app/core.php') === 'old-core', 'managed core file is installed');
    $assert(file_get_contents($target . '/app/site-data.json') === '{"site":"target-data"}', 'target JSON site data is preserved');
    $assert(file_get_contents($target . '/media/site-photo.jpg') === 'target-photo', 'target media is preserved');
    $assert(file_get_contents($target . '/app/target-only.php') === 'target-only-custom-code', 'unlisted target-specific code is preserved');
    $assert(cms_update_current_version($privateTarget)['version'] === $first['version_id'], 'target system version is updated');

    file_put_contents($source . '/app/core.php', 'new-core');
    unlink($source . '/app/obsolete.php');
    file_put_contents($source . '/app/new-core.php', 'new-file');
    $second = cms_update_release_create('نسخه آزمایشی دوم', $source, $privateSource);
    $package2 = $privateSource . '/updates/releases/' . $second['file_name'];
    $zip = new ZipArchive();
    $assert($zip->open($package2) === true, 'second release ZIP opens');
    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
    $zip->close();
    $assert(in_array('app/obsolete.php', $manifest['deleted_files'] ?? [], true), 'release manifest declares removed source code');
    $import2 = cms_update_package_import($package2, $target, $privateTarget);
    $assert($import2['files_deleted'] === 1 && !file_exists($target . '/app/obsolete.php'), 'only explicitly declared removed code is deleted');
    $assert(file_get_contents($target . '/app/core.php') === 'new-core', 'changed code is replaced');
    $assert(file_get_contents($target . '/app/new-core.php') === 'new-file', 'new code is installed');
    $assert(file_get_contents($target . '/app/site-data.json') === '{"site":"target-data"}', 'site JSON survives second update');
    $assert(file_get_contents($target . '/media/site-photo.jpg') === 'target-photo', 'media survives second update');
    $assert(cms_update_current_version($privateTarget)['name'] === 'نسخه آزمایشی دوم', 'version label is updated after import');
    $assert($throws(static fn () => cms_update_package_import($package2, $target, $privateTarget)),
        'replaying an incremental package against a newer installed version is rejected by base-version compatibility');
    $assert(file_get_contents($target . '/app/core.php') === 'new-core'
        && cms_update_current_version($privateTarget)['version'] === $second['version_id'],
        'base-version mismatch leaves destination code and version unchanged');
    $targetBaseline = json_decode((string) file_get_contents($privateTarget . '/updates/last-release.json'), true);
    $assert(isset($targetBaseline['files']['app/new-core.php']), 'imported package becomes the next release baseline');
    cms_update_remove_managed_file($target, 'app/not-present.php');
    $assert(true, 'missing deleted code paths are harmless');

    file_put_contents($source . '/app/a-before-blocker.php', 'new-before-blocker');
    file_put_contents($source . '/app/z-blocker.php', 'new-blocker-file');
    $third = cms_update_release_create('نسخه آزمایشی سوم', $source, $privateSource);
    $package3 = $privateSource . '/updates/releases/' . $third['file_name'];
    mkdir($target . '/app/z-blocker.php', 0700);
    $assert($throws(static fn () => cms_update_package_import($package3, $target, $privateTarget)), 'mid-apply filesystem conflict aborts the import');
    $assert(!file_exists($target . '/app/a-before-blocker.php'), 'partially copied new code is removed during rollback');
    $assert(file_get_contents($target . '/app/core.php') === 'new-core', 'previous code is restored after mid-apply failure');
    $assert(cms_update_current_version($privateTarget)['version'] === $second['version_id'], 'failed import does not advance destination version');
    $rollbackBaseline = json_decode((string) file_get_contents($privateTarget . '/updates/last-release.json'), true);
    $assert(($rollbackBaseline['version_id'] ?? '') === $second['version_id'], 'failed import preserves destination release baseline');
    $assert(file_get_contents($target . '/app/target-only.php') === 'target-only-custom-code', 'rollback preserves target-specific code');

    $recoveryTarget = $base . DIRECTORY_SEPARATOR . 'recovery-target';
    $privateRecovery = $base . DIRECTORY_SEPARATOR . 'private-recovery';
    mkdir($recoveryTarget . '/app', 0700, true);
    mkdir($privateRecovery, 0700, true);
    file_put_contents($recoveryTarget . '/app/core.php', 'recovery-original-core');
    file_put_contents($recoveryTarget . '/app/target-only.php', 'recovery-target-only');
    $recoveryWorkspace = cms_update_workspace($privateRecovery);
    $recoveryState = [
        'version_id' => $second['version_id'],
        'version_name' => 'نسخه قبل از توقف',
        'created_at' => gmdate(DATE_ATOM),
        'managed_files' => ['app/core.php', 'app/target-only.php'],
    ];
    cms_update_json_write($recoveryWorkspace['state'], $recoveryState);
    cms_update_json_write($recoveryWorkspace['baseline'], [
        'version_id' => $second['version_id'],
        'files' => ['app/core.php' => ['sha256' => hash('sha256', 'recovery-original-core'), 'size' => strlen('recovery-original-core')]],
    ]);
    $recoverySnapshots = cms_update_metadata_snapshot([$recoveryWorkspace['baseline'], $recoveryWorkspace['state']]);
    $recoveryInventory = cms_update_inventory($recoveryTarget);
    $recoveryBackupName = $second['version_id'] . '-abcdef';
    $recoveryBackup = $recoveryWorkspace['rollback'] . DIRECTORY_SEPARATOR . $recoveryBackupName;
    mkdir($recoveryBackup, 0700);
    cms_update_copy_inventory_to_directory($recoveryTarget, $recoveryInventory, $recoveryBackup);
    cms_update_json_write($recoveryWorkspace['recovery'], [
        'schema' => 1,
        'application_root' => realpath($recoveryTarget),
        'backup_directory' => $recoveryBackupName,
        'old_inventory' => $recoveryInventory,
        'metadata_snapshots' => $recoverySnapshots,
    ]);
    file_put_contents($recoveryTarget . '/app/core.php', 'partially-installed-core');
    file_put_contents($recoveryTarget . '/app/partial.php', 'left-by-crashed-process');
    cms_update_json_write($recoveryWorkspace['state'], [
        'version_id' => $third['version_id'],
        'version_name' => 'نسخه نیمه نصب شده',
    ]);
    $recoveredImport = cms_update_package_import($package3, $recoveryTarget, $privateRecovery);
    $assert($recoveredImport['version_id'] === $third['version_id'],
        'next import recovers an interrupted transaction before applying the next compatible release');
    $assert(file_get_contents($recoveryTarget . '/app/core.php') === 'new-core',
        'interrupted import restores the old code before the next release is applied');
    $assert(!file_exists($recoveryTarget . '/app/partial.php'),
        'interrupted import removes files left by the crashed process');
    $assert(file_get_contents($recoveryTarget . '/app/target-only.php') === 'recovery-target-only',
        'interrupted import recovery preserves target-only managed code');
    $assert(!file_exists($recoveryWorkspace['recovery']),
        'recovery journal is removed after successful recovery and subsequent installation');
    $assert(cms_update_current_version($privateRecovery)['version'] === $third['version_id'],
        'recovered installation advances only to the fully applied release');

    $corruptTarget = $base . DIRECTORY_SEPARATOR . 'corrupt-recovery-target';
    $privateCorrupt = $base . DIRECTORY_SEPARATOR . 'private-corrupt-recovery';
    mkdir($corruptTarget . '/app', 0700, true);
    mkdir($privateCorrupt, 0700, true);
    file_put_contents($corruptTarget . '/app/core.php', 'trusted-original');
    $corruptWorkspace = cms_update_workspace($privateCorrupt);
    cms_update_json_write($corruptWorkspace['state'], ['version_id' => $first['version_id'], 'version_name' => 'trusted']);
    cms_update_json_write($corruptWorkspace['baseline'], ['version_id' => $first['version_id'], 'files' => []]);
    $corruptSnapshots = cms_update_metadata_snapshot([$corruptWorkspace['baseline'], $corruptWorkspace['state']]);
    $corruptInventory = cms_update_inventory($corruptTarget);
    $corruptBackupName = $first['version_id'] . '-123abc';
    $corruptBackup = $corruptWorkspace['rollback'] . DIRECTORY_SEPARATOR . $corruptBackupName;
    mkdir($corruptBackup, 0700);
    cms_update_copy_inventory_to_directory($corruptTarget, $corruptInventory, $corruptBackup);
    cms_update_json_write($corruptWorkspace['recovery'], [
        'schema' => 1,
        'application_root' => realpath($corruptTarget),
        'backup_directory' => $corruptBackupName,
        'old_inventory' => $corruptInventory,
        'metadata_snapshots' => $corruptSnapshots,
    ]);
    file_put_contents($corruptBackup . '/app/core.php', 'tampered-backup');
    file_put_contents($corruptTarget . '/app/core.php', 'partially-updated-target');
    $assert($throws(static fn () => cms_update_recover_interrupted_import($corruptTarget, $corruptWorkspace)),
        'recovery refuses a backup whose content hash does not match the journal');
    $assert(file_get_contents($corruptTarget . '/app/core.php') === 'partially-updated-target',
        'failed recovery does not overwrite target code with an untrusted backup');
    $assert(is_file($corruptWorkspace['recovery']),
        'failed recovery retains its journal for safe operator intervention');

    $externalBackup = $base . DIRECTORY_SEPARATOR . 'external-backup';
    mkdir($externalBackup, 0700);
    file_put_contents($externalBackup . '/core.php', 'trusted-original');
    @unlink($corruptBackup . '/app/core.php');
    @rmdir($corruptBackup . '/app');
    if (@symlink($externalBackup, $corruptBackup . '/app')) {
        $assert($throws(static fn () => cms_update_recover_interrupted_import($corruptTarget, $corruptWorkspace)),
            'recovery rejects a backup file reached through a symlinked parent directory');
        $assert(file_get_contents($corruptTarget . '/app/core.php') === 'partially-updated-target',
            'symlinked backup rejection leaves the partially updated target untouched');
        @unlink($corruptBackup . '/app');
    }
    @unlink($externalBackup . '/core.php');
    @rmdir($externalBackup);

    $badCollision = $base . DIRECTORY_SEPARATOR . 'bad-collision.zip';
    $collisionZip = new ZipArchive();
    $collisionZip->open($badCollision, ZipArchive::CREATE);
    $collisionManifest = [
        'schema' => CMS_UPDATE_PACKAGE_SCHEMA,
        'product' => 'kaveh-cms',
        'version_id' => '20261225-120000-aabbccdd',
        'version_name' => 'تعارض مسیر',
        'files' => ['app/core.php' => hash('sha256', 'one')],
        'deleted_files' => ['app/CORE.php'],
    ];
    $collisionZip->addFromString('manifest.json', json_encode($collisionManifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $collisionZip->addFromString('files/app/core.php', 'one');
    $collisionZip->close();
    $assert($throws(static fn () => cms_update_package_import($badCollision, $target, $privateTarget)), 'package with case-insensitive update/delete collision is rejected before install');
    $assert(file_get_contents($target . '/app/core.php') === 'new-core', 'path-collision rejection leaves installed code unchanged');

    $bad = $base . DIRECTORY_SEPARATOR . 'bad.zip';
    $badZip = new ZipArchive();
    $badZip->open($bad, ZipArchive::CREATE);
    $badZip->addFromString('manifest.json', '{"schema":1,"product":"other"}');
    $badZip->close();
    $assert($throws(static fn () => cms_update_package_import($bad, $target, $privateTarget)), 'foreign or malformed package is rejected');
    $assert(file_get_contents($target . '/app/core.php') === 'new-core', 'rejected package leaves installed code unchanged');

    $guardTarget = $base . DIRECTORY_SEPARATOR . 'metadata-guard-target';
    $privateGuard = $base . DIRECTORY_SEPARATOR . 'metadata-guard-private';
    mkdir($guardTarget . '/app', 0700, true);
    mkdir($privateGuard, 0700, true);
    file_put_contents($guardTarget . '/app/core.php', 'guard-original');
    mkdir($privateGuard . '/updates', 0700, true);
    mkdir($privateGuard . '/updates/current.json', 0700);
    $guardBaseline = '{"version_id":"guard-baseline","files":{"app/core.php":"sentinel"}}';
    file_put_contents($privateGuard . '/updates/last-release.json', $guardBaseline);
    $assert($throws(static fn () => cms_update_release_create('نسخه با وضعیت خراب', $source, $privateGuard)),
        'release creation refuses an invalid updater state target before publishing a ZIP');
    $assert(file_get_contents($privateGuard . '/updates/last-release.json') === $guardBaseline
        && glob($privateGuard . '/updates/releases/*.zip') === [],
        'failed release creation preserves the exact baseline and publishes no partial package');
    $assert($throws(static fn () => cms_update_package_import($package2, $guardTarget, $privateGuard)),
        'import refuses a non-file updater state target before applying package code');
    $assert(file_get_contents($privateGuard . '/updates/last-release.json') === $guardBaseline,
        'preflight metadata rejection preserves the exact previous release baseline');
    $assert(file_get_contents($guardTarget . '/app/core.php') === 'guard-original',
        'preflight metadata rejection leaves destination code untouched');

    $corruptTarget = $base . DIRECTORY_SEPARATOR . 'corrupt-state-target';
    $privateCorrupt = $base . DIRECTORY_SEPARATOR . 'corrupt-state-private';
    mkdir($corruptTarget . '/app', 0700, true);
    mkdir($privateCorrupt . '/updates', 0700, true);
    file_put_contents($corruptTarget . '/app/core.php', 'corrupt-state-original');
    file_put_contents($privateCorrupt . '/updates/current.json', '{invalid-json');
    $assert($throws(static fn () => cms_update_package_import($package1, $corruptTarget, $privateCorrupt)),
        'import fails closed when an existing installed-version state file is malformed');
    $assert(file_get_contents($corruptTarget . '/app/core.php') === 'corrupt-state-original',
        'malformed installed-version state never permits package code changes');
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($base);
}
echo 'System update tests passed: ' . $checks . ' assertions' . PHP_EOL;
