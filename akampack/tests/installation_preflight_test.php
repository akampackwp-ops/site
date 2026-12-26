<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/installation_preflight.php';
require_once dirname(__DIR__) . '/app/migration_plan.php';

$assertions = 0;
$assert = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Installation preflight test failed: ' . $label);
    }
};

$assert(cms_installation_site_id_is_valid('7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10'), 'canonical lowercase UUIDv4 site identity is accepted');
$assert(!cms_installation_site_id_is_valid('7f4a2d91-3c6b-1e8a-9d12-6b5c4a3f2e10'), 'non-v4 UUID is rejected');
$assert(!cms_installation_site_id_is_valid('7f4a2d91-3c6b-4e8a-7d12-6b5c4a3f2e10'), 'invalid UUID variant is rejected');
$assert(!cms_installation_site_id_is_valid('7F4A2D91-3C6B-4E8A-9D12-6B5C4A3F2E10'), 'uppercase UUID is rejected by canonical lowercase policy');
$assert(!cms_installation_site_id_is_valid('akampack'), 'site name is not accepted as a site identity');
$assert(!cms_installation_site_id_is_valid(null), 'missing site identity is not a valid UUID');

$validRuntimeConfig = [
    'private_path' => DIRECTORY_SEPARATOR === '\\' ? 'C:\\private\\site' : '/var/private-site',
    'db' => ['host' => '127.0.0.1', 'name' => 'site_db', 'user' => 'site_user', 'password' => 'secret'],
    'site_name' => 'آکام‌پک',
    'site_id' => '7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10',
    'installation_id' => '8a5b3e92-4d7c-4f9b-8e23-7c6d5b4a3f21',
    'brand_reference_folder' => 'client-a/docs-brand',
];
$assert(cms_installation_runtime_config_is_valid($validRuntimeConfig), 'complete and internally consistent runtime config is accepted');
$missingRuntimeConfig = $validRuntimeConfig;
unset($missingRuntimeConfig['site_id']);
$assert(!cms_installation_runtime_config_is_valid($missingRuntimeConfig), 'runtime config missing site identity is rejected');
$missingInstallIdConfig = $validRuntimeConfig;
unset($missingInstallIdConfig['installation_id']);
$assert(!cms_installation_runtime_config_is_valid($missingInstallIdConfig), 'runtime config missing installation identity is rejected');
$sameIdentityConfig = $validRuntimeConfig;
$sameIdentityConfig['installation_id'] = $sameIdentityConfig['site_id'];
$assert(!cms_installation_runtime_config_is_valid($sameIdentityConfig), 'site and installation identities must be independent');
$invalidPrivatePathConfig = $validRuntimeConfig;
$invalidPrivatePathConfig['private_path'] = 'relative/private';
$assert(!cms_installation_runtime_config_is_valid($invalidPrivatePathConfig), 'relative private storage path is rejected');
$missingDatabaseFieldConfig = $validRuntimeConfig;
unset($missingDatabaseFieldConfig['db']['password']);
$assert(!cms_installation_runtime_config_is_valid($missingDatabaseFieldConfig), 'incomplete database credentials are rejected');
$blankDatabaseHostConfig = $validRuntimeConfig;
$blankDatabaseHostConfig['db']['host'] = '  ';
$assert(!cms_installation_runtime_config_is_valid($blankDatabaseHostConfig), 'blank database host is rejected');
$missingBrandRootConfig = $validRuntimeConfig;
unset($missingBrandRootConfig['brand_reference_folder']);
$assert(!cms_installation_runtime_config_is_valid($missingBrandRootConfig), 'missing site brand knowledge root is rejected');
$nonArrayRuntimeConfig = cms_installation_runtime_config_is_valid('not-an-array');
$assert(!$nonArrayRuntimeConfig, 'non-array runtime config is rejected');

$assert(cms_installation_site_name_is_valid('آکام‌پک'), 'Persian site display name is accepted');
$assert(cms_installation_site_name_is_valid('  My Website  '), 'trimmed non-empty display name is accepted');
$assert(!cms_installation_site_name_is_valid(''), 'empty site display name is rejected');
$assert(!cms_installation_site_name_is_valid('   '), 'whitespace-only site display name is rejected');
$assert(!cms_installation_site_name_is_valid(str_repeat('a', 361)), 'oversized site display name is rejected');
$assert(!cms_installation_site_name_is_valid("Invalid\xFF"), 'invalid UTF-8 site display name is rejected');
$assert(!cms_installation_site_name_is_valid("Bad\nName"), 'control characters in site display name are rejected');

$assert(cms_installation_brand_reference_folder_is_valid('your-site/docs-brand'), 'site-relative brand knowledge root is accepted');
$assert(cms_installation_brand_reference_folder_is_valid('client_42/brand.docs'), 'nested portable brand root is accepted');
$assert(!cms_installation_brand_reference_folder_is_valid(''), 'empty brand knowledge root is rejected');
$assert(!cms_installation_brand_reference_folder_is_valid('/var/private/brand'), 'absolute brand knowledge path is rejected');
$assert(!cms_installation_brand_reference_folder_is_valid('../other-site/docs-brand'), 'parent traversal in brand knowledge path is rejected');
$assert(!cms_installation_brand_reference_folder_is_valid('site\\docs-brand'), 'backslash in brand knowledge path is rejected');
$assert(!cms_installation_brand_reference_folder_is_valid('site//docs-brand'), 'empty path segment in brand knowledge path is rejected');
$assert(!cms_installation_brand_reference_folder_is_valid(str_repeat('a', 513)), 'oversized brand knowledge path is rejected');

$identityLock = "site_id=7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10\ninstallation_id=6a3b2c1d-4e5f-4a7b-8c9d-0e1f2a3b4c5d\ninstalled_at=2026-12-24T00:00:00+00:00\n";
$assert(cms_installation_identity_matches_lock('7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10', '6a3b2c1d-4e5f-4a7b-8c9d-0e1f2a3b4c5d', $identityLock), 'private installation marker accepts the original site and installation identities');
$assert(!cms_installation_identity_matches_lock('8f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10', '6a3b2c1d-4e5f-4a7b-8c9d-0e1f2a3b4c5d', $identityLock), 'changing config site identity without changing private marker is rejected');
$assert(!cms_installation_identity_matches_lock('7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10', '7a3b2c1d-4e5f-4a7b-8c9d-0e1f2a3b4c5d', $identityLock), 'changing installation identity while retaining site identity is rejected');
$assert(!cms_installation_identity_matches_lock('7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10', '6a3b2c1d-4e5f-4a7b-8c9d-0e1f2a3b4c5d', "site_id=7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10\ninstalled_at=2026-12-24T00:00:00+00:00\n"), 'legacy marker without installation identity is rejected pending migration');
$assert(!cms_installation_identity_matches_lock('7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10', '6a3b2c1d-4e5f-4a7b-8c9d-0e1f2a3b4c5d', str_replace('installation_id=', 'installation_id=7', $identityLock)), 'tampered private installation marker is rejected');

$generatedSiteIds = [];
$generatedInstallationIds = [];
for ($index = 0; $index < 256; $index++) {
    $generatedSiteId = cms_installation_generate_site_id();
    $assert(cms_installation_site_id_is_valid($generatedSiteId), 'generated site identity is canonical UUIDv4 #' . $index);
    $assert(!isset($generatedSiteIds[$generatedSiteId]), 'generated site identity is unique in the sample #' . $index);
    $generatedSiteIds[$generatedSiteId] = true;
    $generatedInstallationId = cms_installation_generate_installation_id();
    $assert(cms_installation_site_id_is_valid($generatedInstallationId), 'generated installation identity is canonical UUIDv4 #' . $index);
    $assert(!isset($generatedInstallationIds[$generatedInstallationId]), 'generated installation identity is unique in the sample #' . $index);
    $assert($generatedInstallationId !== $generatedSiteId, 'site and installation identities are independently generated #' . $index);
    $generatedInstallationIds[$generatedInstallationId] = true;
}
$failedCheck = static function (array $report, string $label): bool {
    foreach ($report['checks'] as $check) {
        if ($check['label'] === $label && !$check['ok']) {
            return true;
        }
    }
    return false;
};

$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms-install-preflight-' . bin2hex(random_bytes(8));
$documentRoot = $base . DIRECTORY_SEPARATOR . 'htdocs';
$projectRoot = $documentRoot . DIRECTORY_SEPARATOR . 'akampack';
$privateRoot = $base . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'akampack-storage';
if (!mkdir($projectRoot . DIRECTORY_SEPARATOR . 'install', 0700, true)
    || !mkdir($privateRoot, 0700, true)
    || !mkdir($privateRoot . DIRECTORY_SEPARATOR . 'nested', 0700, true)
    || file_put_contents($projectRoot . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'index.php', "<?php\n") === false) {
    throw new RuntimeException('Could not prepare installation preflight fixture.');
}

$options = [
    'project_root' => $projectRoot,
    'document_root' => $documentRoot,
    'private_path' => $privateRoot,
    'php_version_id' => 80500,
    'sapi' => 'cli',
    'extensions' => ['PDO', 'pdo_mysql', 'session', 'json', 'mbstring'],
    'pdo_drivers' => ['mysql'],
];

$removeTestLink = static function (string $path): void {
    if (is_link($path)) {
        if (is_dir($path) && @rmdir($path)) return;
        if (is_link($path) && !@unlink($path) && is_link($path)) {
            throw new RuntimeException('Could not remove temporary test symlink.');
        }
        return;
    }
    if (file_exists($path)) {
        if (!@unlink($path) && (is_link($path) || file_exists($path))) {
            throw new RuntimeException('Could not remove temporary test link.');
        }
    }
};

try {
    $brandRepositoryRoot = $base . DIRECTORY_SEPARATOR . 'repository';
    $brandSiteFolder = $brandRepositoryRoot . DIRECTORY_SEPARATOR . 'client-a' . DIRECTORY_SEPARATOR . 'docs-brand';
    $outsideBrand = $base . DIRECTORY_SEPARATOR . 'outside-brand';
    if (!mkdir($brandSiteFolder, 0700, true)
        || file_put_contents($brandSiteFolder . DIRECTORY_SEPARATOR . 'README.md', "# Brand knowledge\\n") === false) {
        throw new RuntimeException('Could not prepare brand knowledge filesystem fixture.');
    }
    $assert(cms_installation_brand_reference_folder_resolves_safely($brandRepositoryRoot, 'client-a/docs-brand'), 'canonical brand root with a readable README inside repository is accepted');
    $assert(!cms_installation_brand_reference_folder_resolves_safely($brandRepositoryRoot, 'client-a/missing'), 'missing brand directory is rejected');
    mkdir($brandRepositoryRoot . DIRECTORY_SEPARATOR . 'client-a' . DIRECTORY_SEPARATOR . 'empty', 0700);
    $assert(!cms_installation_brand_reference_folder_resolves_safely($brandRepositoryRoot, 'client-a/empty'), 'existing brand directory without README is rejected');
    mkdir($outsideBrand, 0700);
    file_put_contents($outsideBrand . DIRECTORY_SEPARATOR . 'README.md', "# Outside\\n");
    $escapeLink = $brandRepositoryRoot . DIRECTORY_SEPARATOR . 'escape';
    if (@symlink($outsideBrand, $escapeLink)) {
        $assert(!cms_installation_brand_reference_folder_resolves_safely($brandRepositoryRoot, 'escape'), 'symlinked brand root pointing outside repository is rejected');
        $removeTestLink($escapeLink);
    }
    $readmeLinkFolder = $brandRepositoryRoot . DIRECTORY_SEPARATOR . 'client-b' . DIRECTORY_SEPARATOR . 'docs-brand';
    mkdir($readmeLinkFolder, 0700, true);
    if (@symlink($outsideBrand . DIRECTORY_SEPARATOR . 'README.md', $readmeLinkFolder . DIRECTORY_SEPARATOR . 'README.md')) {
        $assert(!cms_installation_brand_reference_folder_resolves_safely($brandRepositoryRoot, 'client-b/docs-brand'), 'symlinked brand README is rejected');
        unlink($readmeLinkFolder . DIRECTORY_SEPARATOR . 'README.md');
    }
    $assert(!cms_installation_brand_reference_folder_resolves_safely($brandRepositoryRoot . DIRECTORY_SEPARATOR . 'missing-root', 'client-a/docs-brand'), 'missing trusted repository root is rejected');

    $report = cms_installation_preflight($options);
    $assert($report['ok'], 'valid fresh-install paths and runtime pass');
    $assert(count($report['checks']) >= 16, 'preflight reports every required category');
    $assert(cms_installation_path_is_within($projectRoot, $documentRoot), 'project nested under DocumentRoot is recognized');
    $assert(cms_installation_path_input_is_valid($projectRoot), 'absolute project path input is accepted');
    $assert(!cms_installation_path_input_is_valid(''), 'empty path input is rejected');
    $assert(!cms_installation_path_input_is_valid('relative/path'), 'relative path input is rejected');
    $assert(!cms_installation_path_input_is_valid("/tmp/private\0suffix"), 'NUL byte in path input is rejected');
    $assert(!cms_installation_path_input_is_valid("/tmp/private\nnext"), 'newline in path input is rejected');
    $assert(!cms_installation_path_input_is_valid("/tmp/private\0"), 'trailing NUL byte is rejected without trimming');
    $assert(!cms_installation_path_input_is_valid("\n/tmp/private"), 'leading newline is rejected without trimming');
    $assert(cms_installation_path_input_is_valid('C:\\xampp\\htdocs', true), 'Windows drive-absolute path is accepted');
    $assert(cms_installation_path_input_is_valid('\\\\server\\share\\htdocs', true), 'complete Windows UNC path is accepted');
    $assert(!cms_installation_path_input_is_valid('/xampp/htdocs', true), 'Windows drive-relative-root path is rejected');
    $assert(!cms_installation_path_input_is_valid('\\\\server', true), 'incomplete Windows UNC path is rejected');
    $assert(!cms_installation_path_input_is_valid('\\\\?\\C:\\xampp', true), 'Windows extended device namespace is rejected');
    $assert(!cms_installation_path_input_is_valid('\\\\.\\PhysicalDrive0', true), 'Windows device namespace is rejected');
    $assert(!cms_installation_path_input_is_valid('C:\\xampp\\folder.\\private', true), 'Windows trailing-dot path component is rejected');
    $assert(!cms_installation_path_input_is_valid('C:\\xampp\\folder \\private', true), 'Windows trailing-space path component is rejected');
    $assert(!cms_installation_path_input_is_valid('C:\\xampp\\CON\\private', true), 'Windows reserved DOS device component is rejected');
    $assert(!cms_installation_path_input_is_valid('C:\\xampp\\NUL.txt', true), 'Windows reserved device names with extensions are rejected');
    $assert(!cms_installation_path_input_is_valid('C:\\xampp\\CON .txt', true), 'Windows reserved device names with spaces before extensions are rejected');
    $assert(!cms_installation_path_input_is_valid('\\\\server\\share\\folder\\NUL.txt', true), 'Windows UNC path components reject reserved device names');
    $assert(cms_installation_path_input_is_valid('\\\\CON\\share\\private', true), 'Windows UNC server names are not treated as DOS device file components');
    $assert(cms_installation_path_input_is_valid('\\\\server\\NUL\\private', true), 'Windows UNC share names are not treated as DOS device file components');

    $assert(!cms_installation_path_input_is_valid('C:\\xampp\\private:stream', true), 'Windows alternate data stream syntax is rejected');
    $assert(!cms_installation_path_input_is_valid('C:\\xampp\\folder\\..\\private', true), 'Windows parent traversal components are rejected');
    $assert(!cms_installation_path_input_is_valid('C:\\xampp\\folder//private', true), 'Windows repeated separators are rejected');
    $assert(cms_installation_path_input_is_valid('C:\\xampp\\private storage', true), 'Windows path components may contain ordinary spaces');
    $assert(cms_installation_path_input_is_valid('C:\\', true), 'Windows drive root syntax remains valid for later root-target rejection');

    $assert(cms_installation_path_input_is_valid('/var/www', false), 'POSIX absolute path is accepted');
    $assert(cms_installation_path_is_within($documentRoot, $documentRoot), 'path equal to DocumentRoot is recognized as inside');
    $assert(!cms_installation_path_is_within($documentRoot . '-backup', $documentRoot), 'path prefix without separator is not treated as inside');
    $assert(cms_installation_path_is_within('C:\\XAMPP\\PRIVATE\\STORE', 'c:\\xampp', true), 'Windows path comparison is case insensitive');
    $assert(cms_installation_path_input_is_valid('C:\\xampp\\private', true), 'valid UTF-8 Windows paths are accepted');
    $assert(!cms_installation_path_input_is_valid("C:\\xampp\\private\\x\xFF", true), 'invalid UTF-8 Windows paths are rejected');
    $assert(!cms_installation_path_is_within('/var/www-backup', '/var/www', false), 'POSIX path containment remains case-sensitive and component-aware');
    if (function_exists('mb_strtolower')) {
        $assert(cms_installation_path_is_within('C:\\XAMPP\\ÄRGER\\PRIVATE', 'c:\\xampp\\ärger', true), 'Windows path comparison folds Unicode case');
        $assert(!cms_installation_path_is_within('C:\\XAMPP\\ÄRGER-OTHER\\PRIVATE', 'c:\\xampp\\ärger', true), 'Unicode case folding preserves component boundaries');
    } else {
        $assert(!cms_installation_path_is_within('D:\\private\\storage', 'C:\\xampp\\htdocs', true), 'Windows containment rejects unknown comparisons when Unicode case folding is unavailable');
    }
    $assert(cms_installation_path_is_root('C:\\', true), 'Windows drive root is rejected as a private storage target');
    $assert(cms_installation_path_is_root('/', false), 'POSIX filesystem root is recognized');
    $assert(!cms_installation_path_has_symlink_component($privateRoot), 'normal absolute private path has no symlink components');
    $assert(cms_installation_directory_permissions_safe($privateRoot), 'private storage with owner-only permissions is accepted');
    if (PHP_OS_FAMILY !== 'Windows') {
        chmod($privateRoot, 0755);
        clearstatcache(true, $privateRoot);
        $assert(!cms_installation_directory_permissions_safe($privateRoot), 'POSIX private storage with group/world permissions is rejected');
        $unsafeReport = cms_installation_preflight($options);
        $assert(!$unsafeReport['ok'] && $failedCheck($unsafeReport, 'Private storage permissions'), 'preflight fails when private root permissions are too broad');
        chmod($privateRoot, 0700);
        clearstatcache(true, $privateRoot);
    }
    $assert(cms_installation_path_has_symlink_component('relative/private-path'), 'relative private paths are rejected');

    $changed = $options;
    $changed['private_path'] = $privateRoot . "\0invalid";
    $report = cms_installation_preflight($changed);
    $assert(!$report['ok'] && $failedCheck($report, 'Private storage directory'), 'NUL byte path is rejected before realpath');

    $changed = $options;
    $changed['php_version_id'] = 80499;
    $report = cms_installation_preflight($changed);
    $assert(!$report['ok'] && $failedCheck($report, 'PHP version'), 'PHP below 8.5 fails');

    $changed = $options;
    $changed['sapi'] = 'apache2handler';
    $report = cms_installation_preflight($changed);
    $assert(!$report['ok'] && $failedCheck($report, 'CLI only'), 'web SAPI is rejected');

    $changed = $options;
    $changed['extensions'] = ['PDO', 'session', 'json', 'mbstring'];
    $report = cms_installation_preflight($changed);
    $assert(!$report['ok'] && $failedCheck($report, 'Extension pdo_mysql'), 'missing PDO MySQL extension fails');

    $changed = $options;
    $changed['pdo_drivers'] = [];
    $report = cms_installation_preflight($changed);
    $assert(!$report['ok'] && $failedCheck($report, 'PDO MySQL driver'), 'missing PDO MySQL driver fails');

    $changed = $options;
    $changed['private_path'] = $projectRoot;
    $report = cms_installation_preflight($changed);
    $assert(!$report['ok'] && $failedCheck($report, 'Private storage isolation'), 'private storage inside DocumentRoot fails');

    $changed = $options;
    $changed['project_root'] = $base . DIRECTORY_SEPARATOR . 'outside-project';
    $report = cms_installation_preflight($changed);
    $assert(!$report['ok'] && $failedCheck($report, 'Project directory'), 'missing project directory fails');

    $changed = $options;
    $changed['private_path'] = $base . DIRECTORY_SEPARATOR . 'missing-private';
    $report = cms_installation_preflight($changed);
    $assert(!$report['ok'] && $failedCheck($report, 'Private storage directory'), 'missing private directory fails');

    $changed = $options;
    $changed['document_root'] = $base . DIRECTORY_SEPARATOR . 'missing-document-root';
    $report = cms_installation_preflight($changed);
    $assert(!$report['ok'] && $failedCheck($report, 'Apache document root'), 'missing DocumentRoot fails');

    $configPath = $projectRoot . DIRECTORY_SEPARATOR . 'config.php';
    file_put_contents($configPath, "<?php return [];\n");
    $report = cms_installation_preflight($options);
    $assert(!$report['ok'] && $failedCheck($report, 'Fresh config destination'), 'existing config is never treated as fresh');
    $removeTestLink($configPath);

    $markerPath = $privateRoot . DIRECTORY_SEPARATOR . 'installed.lock';
    file_put_contents($markerPath, "installed\n");
    $report = cms_installation_preflight($options);
    $assert(!$report['ok'] && $failedCheck($report, 'Fresh installation marker'), 'existing installation marker blocks fresh install');
    unlink($markerPath);

    $jsonPath = $privateRoot . DIRECTORY_SEPARATOR . 'json';
    file_put_contents($jsonPath, 'not a directory');
    $report = cms_installation_preflight($options);
    $assert(!$report['ok'] && $failedCheck($report, 'Private subdirectory json'), 'file at json directory path is rejected');
    unlink($jsonPath);

    mkdir($jsonPath, 0700);
    if (PHP_OS_FAMILY !== 'Windows') {
        chmod($jsonPath, 0755);
        clearstatcache(true, $jsonPath);
        $report = cms_installation_preflight($options);
        $assert(!$report['ok'] && $failedCheck($report, 'Private subdirectory json'), 'existing private subdirectory with broad POSIX permissions is rejected');
        chmod($jsonPath, 0700);
        clearstatcache(true, $jsonPath);
    }
    rmdir($jsonPath);

    $securityPath = $privateRoot . DIRECTORY_SEPARATOR . 'security';
    mkdir($securityPath, 0700);
    if (PHP_OS_FAMILY !== 'Windows') {
        chmod($securityPath, 0755);
        clearstatcache(true, $securityPath);
        $report = cms_installation_preflight($options);
        $assert(!$report['ok'] && $failedCheck($report, 'Private subdirectory security'), 'security subdirectory with broad POSIX permissions is rejected');
        chmod($securityPath, 0700);
        clearstatcache(true, $securityPath);
    }
    rmdir($securityPath);

    unlink($projectRoot . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'index.php');
    $report = cms_installation_preflight($options);
    $assert(!$report['ok'] && $failedCheck($report, 'Browser installer'), 'missing browser installer is rejected');
    file_put_contents($projectRoot . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'index.php', "<?php\n");

    $symlinkPath = $privateRoot . DIRECTORY_SEPARATOR . 'security';
    $symlinkTarget = $base . DIRECTORY_SEPARATOR . 'symlink-target';
    mkdir($symlinkTarget, 0700);
    if (@symlink($symlinkTarget, $symlinkPath)) {
        $report = cms_installation_preflight($options);
        $assert(!$report['ok'] && $failedCheck($report, 'Private subdirectory security'), 'security subdirectory symlink is rejected');
        $removeTestLink($symlinkPath);
    }

    $projectLink = $documentRoot . DIRECTORY_SEPARATOR . 'project-alias';
    if (@symlink($projectRoot, $projectLink)) {
        $changed = $options;
        $changed['project_root'] = $projectLink;
        $report = cms_installation_preflight($changed);
        $assert(!$report['ok'] && $failedCheck($report, 'Project directory'), 'symlinked project root is rejected');
        $removeTestLink($projectLink);
    }

    $documentLink = $base . DIRECTORY_SEPARATOR . 'document-alias';
    if (@symlink($documentRoot, $documentLink)) {
        $changed = $options;
        $changed['document_root'] = $documentLink;
        $report = cms_installation_preflight($changed);
        $assert(!$report['ok'] && $failedCheck($report, 'Apache document root'), 'symlinked DocumentRoot is rejected');
        $removeTestLink($documentLink);
    }

    $privateLink = $base . DIRECTORY_SEPARATOR . 'private-link';
    if (@symlink($privateRoot, $privateLink)) {
        $changed = $options;
        $changed['private_path'] = $privateLink . DIRECTORY_SEPARATOR;
        $report = cms_installation_preflight($changed);
        $assert(!$report['ok'] && $failedCheck($report, 'Private storage directory'), 'private storage symlink is rejected');
        $removeTestLink($privateLink);
    }

    $ancestorLink = $documentRoot . DIRECTORY_SEPARATOR . 'private-alias';
    if (@symlink($privateRoot, $ancestorLink)) {
        $changed = $options;
        $changed['private_path'] = $ancestorLink . DIRECTORY_SEPARATOR . 'nested';
        $report = cms_installation_preflight($changed);
        $assert(!$report['ok'] && $failedCheck($report, 'Private storage directory'), 'symlinked ancestor of private storage is rejected');
        $removeTestLink($ancestorLink);
    }

    $configPath = $projectRoot . DIRECTORY_SEPARATOR . 'config.php';
    if (@symlink($base . DIRECTORY_SEPARATOR . 'missing-target', $configPath)) {
        $report = cms_installation_preflight($options);
        $assert(!$report['ok'] && $failedCheck($report, 'Fresh config destination'), 'dangling config symlink is rejected');
        $removeTestLink($configPath);
    }
} finally {
    $paths = [
        $brandRepositoryRoot . DIRECTORY_SEPARATOR . 'client-a' . DIRECTORY_SEPARATOR . 'docs-brand' . DIRECTORY_SEPARATOR . 'README.md',
        $brandRepositoryRoot . DIRECTORY_SEPARATOR . 'client-a' . DIRECTORY_SEPARATOR . 'empty',
        $brandRepositoryRoot . DIRECTORY_SEPARATOR . 'client-a' . DIRECTORY_SEPARATOR . 'docs-brand',
        $brandRepositoryRoot . DIRECTORY_SEPARATOR . 'client-a',
        $brandRepositoryRoot . DIRECTORY_SEPARATOR . 'client-b' . DIRECTORY_SEPARATOR . 'docs-brand' . DIRECTORY_SEPARATOR . 'README.md',
        $brandRepositoryRoot . DIRECTORY_SEPARATOR . 'client-b' . DIRECTORY_SEPARATOR . 'docs-brand',
        $brandRepositoryRoot . DIRECTORY_SEPARATOR . 'client-b',
        $brandRepositoryRoot . DIRECTORY_SEPARATOR . 'escape',
        $brandRepositoryRoot,
        $outsideBrand . DIRECTORY_SEPARATOR . 'README.md',
        $outsideBrand,
        $privateRoot . DIRECTORY_SEPARATOR . 'json',
        $privateRoot . DIRECTORY_SEPARATOR . 'security',
        $privateRoot . DIRECTORY_SEPARATOR . 'installed.lock',
        $documentRoot . DIRECTORY_SEPARATOR . 'private-alias',
        $documentRoot . DIRECTORY_SEPARATOR . 'project-alias',
        $base . DIRECTORY_SEPARATOR . 'document-alias',
        $privateRoot . DIRECTORY_SEPARATOR . 'nested',
        $projectRoot . DIRECTORY_SEPARATOR . 'config.php',
        $projectRoot . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'index.php',
    ];
    foreach ($paths as $pathToRemove) {
        if (is_link($pathToRemove) || is_file($pathToRemove)) {
            @unlink($pathToRemove);
        } elseif (is_dir($pathToRemove)) {
            @rmdir($pathToRemove);
        }
    }
    @rmdir($projectRoot . DIRECTORY_SEPARATOR . 'install');
    @rmdir($projectRoot);
    @rmdir($documentRoot);
    @rmdir($privateRoot);
    @rmdir(dirname($privateRoot));
    @unlink($base . DIRECTORY_SEPARATOR . 'private-link');
    @rmdir($base . DIRECTORY_SEPARATOR . 'symlink-target');
    @rmdir($base);
}

$helperSource = file_get_contents(dirname(__DIR__) . '/app/installation_preflight.php');
$cliSource = file_get_contents(dirname(__DIR__) . '/install/preflight.php');
$installerSource = file_get_contents(dirname(__DIR__) . '/install/index.php');
$migrationRunnerSource = file_get_contents(dirname(__DIR__) . '/bin/migrate.php');
$bootstrapSource = file_get_contents(dirname(__DIR__) . '/app/bootstrap.php');
$configExampleSource = file_get_contents(dirname(__DIR__) . '/config.example.php');
$htaccessSource = file_get_contents(dirname(__DIR__) . '/.htaccess');
$orderChatgptSource = file_get_contents(dirname(__DIR__) . '/app/order_chatgpt.php');
$assert(is_string($helperSource) && is_string($cliSource) && is_string($installerSource) && is_string($migrationRunnerSource) && is_string($bootstrapSource) && is_string($configExampleSource) && is_string($htaccessSource) && is_string($orderChatgptSource), 'preflight and installation sources are readable for contract checks');
$assert(str_contains($bootstrapSource, 'try {') && str_contains($bootstrapSource, 'catch (Throwable $error)'), 'bootstrap converts config loading failures into a controlled fail-closed response');
$assert(str_contains($bootstrapSource, 'cms_installation_runtime_config_is_valid($config)'), 'bootstrap validates the complete runtime config before using any site values');
$assert(str_contains($helperSource, 'function cms_installation_runtime_config_is_valid') && str_contains($helperSource, "hash_equals(\$config['site_id'], \$config['installation_id'])"), 'shared config validator rejects missing fields and duplicate site/install identities');
$assert(str_contains($bootstrapSource, "define('CMS_SITE_ID', \$config['site_id'])"), 'bootstrap exposes validated site identity as a runtime constant');
$assert(str_contains($configExampleSource, "'site_id' => 'REPLACE-WITH-UUIDV4'"), 'example installation config documents the site identity field');
$assert(str_contains($bootstrapSource, "define('CMS_BRAND_REFERENCE_FOLDER', \$brandReferenceFolder)"), 'bootstrap exposes the validated site-owned brand root');
$assert(str_contains($bootstrapSource, 'cms_installation_brand_reference_folder_resolves_safely($repositoryRoot, $brandReferenceFolder)'), 'bootstrap requires canonical filesystem validation for the brand root');
$assert(str_contains($bootstrapSource, "define('CMS_BRAND_REFERENCE_PATH', \$brandReferenceRealPath)"), 'bootstrap exposes the canonical resolved brand root path');
$assert(str_contains($bootstrapSource, "dirname(\$applicationRoot)"), 'brand root is resolved relative to the trusted repository root');
$assert(str_contains($helperSource, 'function cms_installation_brand_reference_folder_resolves_safely') && str_contains($helperSource, 'is_link($entrypoint)'), 'shared resolver rejects symlinked roots and README entrypoints');
$assert(str_contains($installerSource, "'brand_reference_folder' => \$brandReferenceFolder"), 'fresh installer persists the selected brand knowledge root');
$assert(str_contains($installerSource, 'cms_installation_brand_reference_folder_is_valid($brandReferenceFolder)'), 'fresh installer validates the brand knowledge root');
$assert(str_contains($installerSource, 'name="brand_reference_folder"'), 'fresh installer provides a brand knowledge root input');
$assert(str_contains($orderChatgptSource, 'The active site brand knowledge root is not configured.') && !str_contains($orderChatgptSource, "'akampack/docs-brand'"), 'order packaging fails closed instead of falling back to the AkamPack brand root');
$assert(str_contains($bootstrapSource, "define('CMS_SITE_NAME', trim(\$config['site_name']))"), 'bootstrap exposes display-only site name as CMS_SITE_NAME');
$assert(str_contains($installerSource, 'cms_installation_site_name_is_valid($siteName)'), 'fresh installer uses the shared display-name validator');
$assert(str_contains($installerSource, "'site_name' => \$siteName"), 'fresh installer stores the submitted display name in local config');
$assert(str_contains($configExampleSource, "'site_name' => 'My Website'"), 'example config documents the display-only site name');
$installerDatabaseLock = strpos($installerSource, "GET_LOCK('cms_schema_migrations', 10)");
$installerDatabaseCheck = strpos($installerSource, '$existingTableCount =');
$installerDatabaseRelease = strpos($installerSource, "RELEASE_LOCK('cms_schema_migrations')");
$installerConfigPublish = strpos($installerSource, 'if (!@link($temporaryConfig, $configFile))');
$assert($installerDatabaseLock !== false && $installerDatabaseCheck !== false && $installerDatabaseLock < $installerDatabaseCheck, 'fresh installer acquires the shared database lock before checking or changing schema');
$assert($installerDatabaseRelease !== false && $installerConfigPublish !== false && $installerDatabaseRelease < $installerConfigPublish, 'fresh installer confirms shared database lock release before publishing runtime config');
$assert(str_contains($installerSource, '$databaseLockAcquired = false;') && str_contains($installerSource, 'Database installation lock release was not confirmed.'), 'installer tracks and verifies database lock release during failure cleanup');
$assert(str_contains($migrationRunnerSource, "GET_LOCK('cms_schema_migrations', 10)") && str_contains($migrationRunnerSource, "RELEASE_LOCK('cms_schema_migrations')"), 'CLI migration runner shares the installer database lock');
$assert(str_contains($installerSource, "['019_navigation_appearance', 'site_menus', 'createdSiteMenusTable']"), 'fresh installer registers migration 019');
$assert(str_contains($installerSource, "['020_media_original_filenames', 'media_items', 'createdMediaItemsTable']"), 'fresh installer registers migration 020');
$assert(str_contains($installerSource, "['022_add_media_content_sha256', 'media_items', 'createdMediaItemsTable']"), 'fresh installer registers migration 022');
$mediaDigestMigrationGuard = strpos($installerSource, "if (\$version === '022_add_media_content_sha256')");
$mediaDigestMigrationExecution = $mediaDigestMigrationGuard === false ? false : strpos($installerSource, '$pdo->exec($migrationSql);', $mediaDigestMigrationGuard);
$assert($mediaDigestMigrationGuard !== false && $mediaDigestMigrationExecution !== false && $mediaDigestMigrationGuard < $mediaDigestMigrationExecution
    && str_contains(substr($installerSource, $mediaDigestMigrationGuard, $mediaDigestMigrationExecution - $mediaDigestMigrationGuard), '$createdMediaItemsTable = true;'), 'migration 022 marks media_items for cleanup before ALTER');
$installerMigrationVersions = [];
foreach (cms_migration_load_manifest(dirname(__DIR__)) as $migration) {
    if ($migration['version'] === '001_create_users') {
        continue;
    }
    $version = $migration['version'];
    $installerMigrationVersions[] = $version;
    $assert(str_contains($installerSource, "['" . $version . "',"), 'fresh installer registers manifest migration ' . $version);
}
$additionalMigrationStart = strpos($installerSource, '$additionalMigrations = [');
$additionalMigrationEnd = $additionalMigrationStart === false ? false : strpos($installerSource, '];', $additionalMigrationStart);
$additionalMigrationSource = $additionalMigrationStart !== false && $additionalMigrationEnd !== false
    ? substr($installerSource, $additionalMigrationStart, $additionalMigrationEnd - $additionalMigrationStart)
    : '';
$installerMigrationMatchCount = preg_match_all("/\\['([0-9]{3}_[a-z0-9_]+)',/", $additionalMigrationSource, $installerMigrationMatches);
$assert(
    $installerMigrationMatchCount === count($installerMigrationVersions)
        && ($installerMigrationMatches[1] ?? []) === $installerMigrationVersions,
    'fresh installer migration list exactly matches the ordered manifest'
);
$navigationMigrationGuard = strpos($installerSource, "if (\$version === '019_navigation_appearance')");
$mediaFilenameMigrationGuard = strpos($installerSource, "if (\$version === '020_media_original_filenames')");
$migrationLoop = strpos($installerSource, 'foreach ($additionalMigrations');
$migrationExecution = $migrationLoop === false ? false : strpos($installerSource, '$pdo->exec($migrationSql);', $migrationLoop);
$assert($navigationMigrationGuard !== false && $migrationExecution !== false && $navigationMigrationGuard < $migrationExecution, 'migration 019 marks both affected tables for cleanup before executing SQL');
$navigationCleanupBlock = $navigationMigrationGuard === false || $migrationExecution === false
    ? ''
    : substr($installerSource, $navigationMigrationGuard, $migrationExecution - $navigationMigrationGuard);
$assert(str_contains($navigationCleanupBlock, '$createdSiteMenusTable = true;'), 'migration 019 marks site_menus for cleanup before either ALTER');
$assert(str_contains($navigationCleanupBlock, '$createdSiteSettingsTable = true;'), 'migration 019 marks site_settings for cleanup before either ALTER');
$assert($mediaFilenameMigrationGuard !== false && $migrationExecution !== false && $mediaFilenameMigrationGuard < $migrationExecution, 'migration 020 marks media table for cleanup before executing SQL');
$mediaFilenameCleanupBlock = $mediaFilenameMigrationGuard === false || $migrationExecution === false
    ? ''
    : substr($installerSource, $mediaFilenameMigrationGuard, $migrationExecution - $mediaFilenameMigrationGuard);
$assert(str_contains($mediaFilenameCleanupBlock, '$createdMediaItemsTable = true;'), 'migration 020 marks media_items for cleanup before ALTER');
$assert(str_contains($installerSource, "'media_items' => \$createdMediaItemsTable"), 'installer cleanup removes media_items when migration 020 fails');
$normalizedCliSource = str_replace("\r\n", "\n", $cliSource);
$assert(str_starts_with($normalizedCliSource, "<?php\ndeclare(strict_types=1);\n\nif (PHP_SAPI !== 'cli')"), 'CLI-only guard runs before loading the preflight helper');
$assert(str_contains($htaccessSource, 'RewriteRule ^install/preflight\\.php$ - [F,L,NC]'), 'Apache denies HTTP access to the CLI-only preflight script');
$assert(str_contains($cliSource, "'document-root'") && str_contains($cliSource, "'private-path'"), 'CLI requires explicit document and private paths');
$assert(!str_contains($cliSource, 'db-password') && !str_contains($cliSource, 'password='), 'CLI does not accept or expose database credentials');
$assert(!preg_match('/\b(?:mkdir|fopen|file_put_contents|chmod|unlink|link)\s*\(/', $helperSource), 'preflight helper does not mutate filesystem state');
$assert(str_contains($helperSource, "'pdo_mysql'") && str_contains($helperSource, "'mbstring'"), 'preflight checks database and text-processing extensions');
$assert(str_contains($helperSource, 'cms_installation_path_is_within') && str_contains($helperSource, 'cms_installation_path_is_root'), 'preflight uses explicit canonical path boundary checks');
$assert(str_contains($installerSource, 'cms_installation_path_has_symlink_component($privateInput)'), 'browser installer independently rejects a symlinked private path');
$assert(str_contains($bootstrapSource, 'cms_installation_path_has_symlink_component($config[\'private_path\'])'), 'runtime bootstrap independently rejects a symlinked private path');
$assert(str_contains($bootstrapSource, 'cms_installation_path_is_root($privatePath)'), 'runtime bootstrap rejects a filesystem-root private path');
$assert(str_contains($bootstrapSource, 'cms_installation_path_has_symlink_component($rootConfig)'), 'runtime bootstrap rejects a symlinked root config before requiring it');
$assert(str_contains($bootstrapSource, 'cms_installation_directory_permissions_safe($privatePath)'), 'runtime bootstrap enforces private root directory permissions');
$assert(str_contains($bootstrapSource, "foreach (['json', 'security'] as \$privateDirectoryName)"), 'runtime bootstrap validates both private subdirectories');
$assert(str_contains($bootstrapSource, 'cms_installation_directory_permissions_safe($privateDirectory)'), 'runtime bootstrap enforces private subdirectory permissions');
$assert(str_contains($installerSource, 'cms_installation_directory_permissions_safe($directory)'), 'installer verifies private subdirectory mode after chmod');
$assert(str_contains($helperSource, '&& cms_installation_directory_permissions_safe($directory)'), 'preflight rejects existing private subdirectories with broad permissions');
$assert(str_contains($installerSource, 'chmod($privatePath, 0700)') && str_contains($installerSource, 'cms_installation_directory_permissions_safe($privatePath)'), 'installer tightens and verifies POSIX private root permissions');
$assert(strpos($installerSource, 'cms_installation_path_is_root($privatePath)') < strpos($installerSource, 'chmod($privatePath, 0700)') && strpos($installerSource, 'cms_installation_path_is_within($privatePath, $documentRoot)') < strpos($installerSource, 'chmod($privatePath, 0700)'), 'installer verifies root and shared DocumentRoot isolation before changing permissions');
$assert(strpos($bootstrapSource, 'if (is_link($rootConfig))') < strpos($bootstrapSource, '$config = require $rootConfig;'), 'bootstrap checks config symlink before loading configuration');
$assert(str_contains($helperSource, 'array_key_exists(\'site_id\', $config)') && str_contains($helperSource, 'cms_installation_site_id_is_valid($config[\'site_id\'])'), 'runtime configuration validator rejects a missing site identity');
$assert(str_contains($helperSource, 'cms_installation_site_id_is_valid($config[\'site_id\'])'), 'runtime configuration validator rejects malformed site identity');
$assert(str_contains($bootstrapSource, 'define(\'CMS_SITE_ID\', $config[\'site_id\'])'), 'installed bootstrap publishes the validated site identity as a runtime constant');
$assert(str_contains($bootstrapSource, 'مهاجرت مالکیت‌محور لازم است'), 'legacy installations receive an explicit migration-required failure');
$assert(str_contains($bootstrapSource, 'cms_installation_identity_matches_lock($config[\'site_id\'], $config[\'installation_id\'], $installLockContents)'), 'bootstrap compares both configured identities with the private installation marker');
$assert(str_contains($bootstrapSource, "define('CMS_INSTALLATION_ID', \$config['installation_id'])"), 'bootstrap exposes validated installation identity as a runtime constant');
$assert(str_contains($installerSource, '$installationId = cms_installation_generate_installation_id()'), 'installer generates a fresh installation identity');
$assert(str_contains($installerSource, 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()') && str_contains($installerSource, 'if ($existingTableCount !== 0)'), 'installer refuses a non-empty database before creating schema');
$assert(str_contains($installerSource, 'if (is_link($configFile) || file_exists($configFile))'), 'installer refuses to overwrite an existing copied config.php');
$assert(str_contains($installerSource, "SELECT GET_LOCK('cms_schema_migrations', 10)"), 'installer serializes concurrent installs targeting the same database');
$assert(str_contains($installerSource, '$lockContents = "site_id=" . $siteId . "\\ninstallation_id=" . $installationId'), 'installer records both identities in the private install marker');
$assert(str_contains($configExampleSource, "'installation_id'"), 'example config documents the independent installation identity');
$assert(str_contains($helperSource, "'Private storage permissions'"), 'preflight reports private root permission status');
$assert(str_contains($helperSource, 'function cms_installation_path_has_symlink_component') && str_contains($helperSource, 'Relative paths are rejected'), 'shared helper rejects symlinked path ancestors and relative paths');
$assert(str_contains($helperSource, 'function cms_installation_path_input_is_valid') && str_contains($helperSource, 'trim($path)'), 'shared helper validates path input before filesystem APIs');
$assert(str_contains($helperSource, 'function cms_installation_path_comparison_key') && str_contains($helperSource, 'mb_strtolower($normalized'), 'Windows path comparison uses Unicode-aware case folding');
$assert(str_contains($installerSource, 'cms_installation_path_is_within($privatePath, $documentRoot)'), 'installer uses shared fail-closed path containment');
$assert(str_contains($bootstrapSource, 'cms_installation_path_is_within($privatePath, $documentRoot)'), 'bootstrap uses shared fail-closed path containment');
$assert(!str_contains($installerSource, 'strtolower($privateNormalized)') && !str_contains($bootstrapSource, 'strtolower($privateNormalized)'), 'installer and bootstrap do not use ASCII-only path folding');
$assert(str_contains($helperSource, 'strlen($path) > 4096'), 'shared path validator enforces a byte-bounded input length');
$assert(str_contains($helperSource, 'if ($windows) {') && str_contains($helperSource, '&& cms_installation_windows_path_is_safe($normalized);'), 'shared helper delegates Windows paths to the strict platform parser');
$assert(str_contains($helperSource, 'function cms_installation_windows_path_is_safe') && str_contains($helperSource, 'CONOUT') && str_contains($helperSource, "'//?/'"), 'Windows path helper rejects device namespaces and reserved path components');
$assert(str_contains($installerSource, '$privateInput = $_POST[\'private_path\'];'), 'installer preserves the raw private path until validation');
$assert(str_contains($installerSource, '!cms_installation_path_input_is_valid($privateInput)'), 'installer rejects raw private path control bytes before path resolution');
$assert(str_contains($installerSource, '$privateInputValid ? realpath($privateInput) : false'), 'installer validates path bytes before realpath');
$assert(str_contains($bootstrapSource, '!cms_installation_path_input_is_valid($config[\'private_path\'])'), 'bootstrap validates configured private path bytes');
$assert(strpos($installerSource, '$privateInputValid =') < strpos($installerSource, '$privateInputValid ? realpath($privateInput) : false'), 'installer validates path input before resolving it');
$assert(strpos($bootstrapSource, '!cms_installation_path_input_is_valid($config[\'private_path\'])') < strpos($bootstrapSource, 'realpath($config[\'private_path\'])'), 'bootstrap validates configured private path before resolving it');
$assert(!cms_installation_path_input_is_valid([]), 'non-string path input is rejected without a type error');

$assert(cms_installation_path_input_is_valid('/' . str_repeat('a', 4095), false), '4096-byte absolute path input is accepted by the syntax boundary');
$assert(!cms_installation_path_input_is_valid('/' . str_repeat('a', 4096), false), 'path input longer than 4096 bytes is rejected');
$assert(cms_installation_path_input_is_valid('C:\\' . str_repeat('a', 4093), true), '4096-byte Windows path input is accepted by the syntax boundary');
$assert(!cms_installation_path_input_is_valid('C:\\' . str_repeat('a', 4094), true), 'oversized Windows path input is rejected');


// Exercise the real bootstrap in isolated copied installations; each case runs in a fresh PHP process.
$bootstrapFixtureBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-bootstrap-' . bin2hex(random_bytes(6));
$removeFixture = static function (string $path) use (&$removeFixture): void {
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (new DirectoryIterator($path) as $entry) {
        if (!$entry->isDot()) {
            $removeFixture($entry->getPathname());
        }
    }
    @rmdir($path);
};
$runBootstrapFixture = static function (string $case) use ($bootstrapFixtureBase, $removeFixture): array {
    $base = $bootstrapFixtureBase . DIRECTORY_SEPARATOR . $case;
    $app = $base . DIRECTORY_SEPARATOR . 'akampack';
    $private = $base . DIRECTORY_SEPARATOR . 'private';
    $brand = $base . DIRECTORY_SEPARATOR . 'client-a' . DIRECTORY_SEPARATOR . 'docs-brand';
    foreach ([$app . DIRECTORY_SEPARATOR . 'app', $private . DIRECTORY_SEPARATOR . 'json', $private . DIRECTORY_SEPARATOR . 'security', $brand] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create bootstrap fixture directory: ' . $dir);
        }
        @chmod($dir, 0700);
    }
    if (!copy(dirname(__DIR__) . '/app/bootstrap.php', $app . '/app/bootstrap.php')
        || !copy(dirname(__DIR__) . '/app/installation_preflight.php', $app . '/app/installation_preflight.php')
        || !copy(dirname(__DIR__) . '/app/site_sync.php', $app . '/app/site_sync.php')
        || !copy(dirname(__DIR__) . '/app/site_sync_media.php', $app . '/app/site_sync_media.php')
        || !copy(dirname(__DIR__) . '/app/media_storage.php', $app . '/app/media_storage.php')
        || !copy(dirname(__DIR__) . '/app/media_repository.php', $app . '/app/media_repository.php')
        || !copy(dirname(__DIR__) . '/app/content_json.php', $app . '/app/content_json.php')
        || file_put_contents($brand . '/README.md', "# Fixture brand knowledge\n") === false) {
        throw new RuntimeException('Could not prepare bootstrap fixture files.');
    }
    $siteId = $case === 'copy-two' ? '9b6c4f03-5e8d-4a0c-9f34-8d7e6c5b4a32' : '7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10';
    $installationId = $case === 'copy-two' ? 'ac7d5f14-6e9a-4b1d-8f45-9e8d7c6b5a43' : '8a5b3e92-4d7c-4f9b-8e23-7c6d5b4a3f21';
    $config = [
        'site_name' => 'Fixture Site',
        'site_id' => $siteId,
        'installation_id' => $installationId,
        'brand_reference_folder' => 'client-a/docs-brand',
        'private_path' => $private,
        'db' => ['host' => '127.0.0.1', 'name' => 'fixture_db', 'user' => 'fixture_user', 'password' => 'fixture-secret'],
    ];
    if ($case === 'missing-site-id') {
        unset($config['site_id']);
    } elseif ($case === 'invalid-site-id') {
        $config['site_id'] = 'not-a-uuid';
    } elseif ($case === 'missing-installation-id') {
        unset($config['installation_id']);
    } elseif ($case === 'invalid-installation-id') {
        $config['installation_id'] = 'not-a-uuid';
    }
    if (file_put_contents($app . '/config.php', "<?php\ndeclare(strict_types=1);\nreturn " . var_export($config, true) . ";\n") === false) {
        throw new RuntimeException('Could not write bootstrap fixture config.');
    }
    $lockSiteId = $case === 'tampered-marker' ? '9b6c4f03-5e8d-4a0c-9f34-8d7e6c5b4a32' : $siteId;
    $lockInstallationId = $case === 'tampered-installation-marker' ? 'ac7d5f14-6e9a-4b1d-8f45-9e8d7c6b5a43' : $installationId;
    $lock = "site_id=" . $lockSiteId . "\ninstallation_id=" . $lockInstallationId . "\ninstalled_at=2026-12-24T00:00:00+03:30\n";
    if (file_put_contents($private . DIRECTORY_SEPARATOR . 'installed.lock', $lock) === false) {
        throw new RuntimeException('Could not write bootstrap fixture lock.');
    }
    @chmod($private . DIRECTORY_SEPARATOR . 'installed.lock', 0600);
    $runner = $base . DIRECTORY_SEPARATOR . 'run.php';
    $runnerSource = "<?php\ndefine('CMS_SKIP_MODULE_BOOT', true);\nrequire " . var_export($app . '/app/bootstrap.php', true) . ";\necho json_encode(['installed' => CMS_INSTALLED, 'site_id' => defined('CMS_SITE_ID') ? CMS_SITE_ID : null, 'installation_id' => defined('CMS_INSTALLATION_ID') ? CMS_INSTALLATION_ID : null]);\n";
    if (file_put_contents($runner, $runnerSource) === false) {
        throw new RuntimeException('Could not write bootstrap fixture runner.');
    }
    $pipes = [];
    $process = proc_open([PHP_BINARY, $runner], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start isolated bootstrap process.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $removeFixture($base);
    return ['exit' => $exitCode, 'stdout' => trim((string) $stdout), 'stderr' => trim((string) $stderr)];
};
try {
    $validBootstrap = $runBootstrapFixture('valid');
    $validBootstrapData = json_decode($validBootstrap['stdout'], true);
    $copiedBootstrap = $runBootstrapFixture('copy-two');
    $copiedBootstrapData = json_decode($copiedBootstrap['stdout'], true);
    $assert($validBootstrap['exit'] === 0 && is_array($validBootstrapData)
        && ($validBootstrapData['installed'] ?? false) === true
        && ($validBootstrapData['site_id'] ?? null) === '7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10'
        && ($validBootstrapData['installation_id'] ?? null) === '8a5b3e92-4d7c-4f9b-8e23-7c6d5b4a3f21',
        'real bootstrap accepts valid site and installation identities and publishes runtime constants (' . json_encode($validBootstrap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ')');
    $assert($copiedBootstrap['exit'] === 0 && is_array($copiedBootstrapData)
        && ($copiedBootstrapData['installed'] ?? false) === true
        && ($copiedBootstrapData['site_id'] ?? null) === '9b6c4f03-5e8d-4a0c-9f34-8d7e6c5b4a32'
        && ($copiedBootstrapData['installation_id'] ?? null) === 'ac7d5f14-6e9a-4b1d-8f45-9e8d7c6b5a43'
        && ($copiedBootstrapData['site_id'] ?? null) !== ($validBootstrapData['site_id'] ?? null)
        && ($copiedBootstrapData['installation_id'] ?? null) !== ($validBootstrapData['installation_id'] ?? null),
        'two independent copied-install fixtures bootstrap with distinct site and installation identities');
    foreach (['missing-site-id', 'invalid-site-id', 'missing-installation-id', 'invalid-installation-id', 'tampered-marker', 'tampered-installation-marker'] as $case) {
        $result = $runBootstrapFixture($case);
        $assert($result['exit'] !== 0 && !str_contains($result['stdout'], '"installed":true'),
            'real bootstrap fails closed for ' . $case . ' (' . json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ')');
    }
} finally {
    $removeFixture($bootstrapFixtureBase);
}

$assert(str_contains($bootstrapSource, "if (!cms_installation_identity_matches_lock(\$config['site_id'], \$config['installation_id'], \$installLockContents))"),
    'bootstrap binds both runtime identities to the private immutable installation marker');

echo 'Installation preflight tests passed (' . $assertions . " assertions).\n";
