<?php
declare(strict_types=1);

$private = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-module-test-' . bin2hex(random_bytes(6));
$security = $private . DIRECTORY_SEPARATOR . 'security';
$modulesRoot = $private . DIRECTORY_SEPARATOR . 'modules';
$fixtureSlug = 'test_fixture_' . bin2hex(random_bytes(6));
$moduleDirectory = $modulesRoot . DIRECTORY_SEPARATOR . $fixtureSlug;
$multilingualDirectory = $modulesRoot . DIRECTORY_SEPARATOR . 'multilingual';
if (!mkdir($security, 0700, true)
    || !mkdir($moduleDirectory, 0700, true)
    || !mkdir($multilingualDirectory, 0700, true)
    || !copy(dirname(__DIR__) . '/modules/multilingual/module.json', $multilingualDirectory . DIRECTORY_SEPARATOR . 'module.json')) {
    throw new RuntimeException('Could not create isolated module test directories.');
}
define('CMS_PRIVATE_PATH', $private);
define('CMS_MODULES_ROOT', $modulesRoot);
define('CMS_INSTALLED', true);
require_once dirname(__DIR__) . '/app/module_manager.php';

$managerSource = file_get_contents(dirname(__DIR__) . '/app/module_manager.php');
if (!is_string($managerSource)
    || !str_contains($managerSource, 'catch (Throwable $exception)')
    || !str_contains($managerSource, 'if (is_file($temporary) && !is_link($temporary))')
    || !str_contains($managerSource, '@unlink($temporary);')
    || !str_contains($managerSource, 'throw $exception;')) {
    throw new RuntimeException('Failed module-state writes must clean their temporary file and preserve the original exception.');
}

$adminSource = file_get_contents(dirname(__DIR__) . '/admin/modules.php');
if (!is_string($adminSource)
    || !str_contains($adminSource, 'oauth_callback')
    || !str_contains($adminSource, "http_response_code(404)")
    || !str_contains($adminSource, "require __DIR__ . '/module.php';")
    || str_contains($adminSource, 'cms_module_update(')
    || str_contains($adminSource, 'name="action" value="update"')) {
    throw new RuntimeException('Legacy module route must remain restricted to the Google OAuth callback and expose no module lifecycle controls.');
}

$counterPath = $private . DIRECTORY_SEPARATOR . 'loads.txt';
$eventsPath = $private . DIRECTORY_SEPARATOR . 'events.txt';
$updateFailurePath = $private . DIRECTORY_SEPARATOR . 'fail-update.txt';
$manifest = [
    'slug' => $fixtureSlug,
    'name' => 'Fixture',
    'version' => '1.0.0',
    'api' => CMS_MODULE_API_VERSION,
    'entry' => 'module.php',
    'routes' => ['items.index'],
    'services' => ['stock'],
    'permissions' => [],
    'tables' => ['mod_' . $fixtureSlug . '_items'],
];
file_put_contents($moduleDirectory . DIRECTORY_SEPARATOR . 'module.json', json_encode($manifest, JSON_THROW_ON_ERROR));
$moduleCode = <<<'MODULE'
<?php
$counter = is_file(__COUNTER_PATH__) ? (int) file_get_contents(__COUNTER_PATH__) : 0;
file_put_contents(__COUNTER_PATH__, (string) ($counter + 1));
$record = static function (string $event) : void {
    file_put_contents(__EVENTS_PATH__, $event . "\n", FILE_APPEND);
};
return [
    'lifecycle' => [
        'install' => static function () use ($record): void { $record('install'); },
        'activate' => static function () use ($record): void { $record('activate'); },
        'deactivate' => static function () use ($record): void { $record('deactivate'); },
        'update' => static function () use ($record): void { $record('update'); if (is_file(__UPDATE_FAILURE_PATH__)) throw new RuntimeException('fixture update failure'); },
    ],
    'routes' => ['items.index' => static fn (): string => 'ok'],
    'services' => ['stock' => static fn (): string => 'ready'],
];
MODULE;
$moduleCode = str_replace(
    ['__COUNTER_PATH__', '__EVENTS_PATH__', '__UPDATE_FAILURE_PATH__'],
    [var_export($counterPath, true), var_export($eventsPath, true), var_export($updateFailurePath, true)],
    $moduleCode
);
file_put_contents($moduleDirectory . DIRECTORY_SEPARATOR . 'module.php', $moduleCode);

try {
    if (!cms_module_slug_valid('inventory') || cms_module_slug_valid('../inventory')) {
        throw new RuntimeException('Module slug validation failed.');
    }

    $statePath = cms_module_state_path();
    file_put_contents($statePath, json_encode([
        'schema' => 1,
        'modules' => [
            $fixtureSlug => [
                'version' => '1.0.0',
                'status' => 'enabled',
                'installed_at' => gmdate('c'),
                'updated_at' => gmdate('c'),
            ],
        ],
    ], JSON_THROW_ON_ERROR));
    $invalidStateRejected = false;
    try {
        cms_module_state_read();
    } catch (RuntimeException $exception) {
        $invalidStateRejected = true;
    } finally {
        if (is_file($statePath) && !is_link($statePath)) unlink($statePath);
    }
    if (!$invalidStateRejected) {
        throw new RuntimeException('Unknown persisted module states must be rejected before bootstrap.');
    }
    $catalog = cms_modules_catalog();
    $multilingual = array_values(array_filter(
        $catalog,
        static fn (array $item): bool => ($item['manifest']['slug'] ?? null) === 'multilingual'
    ));
    if (count($multilingual) !== 1 || ($multilingual[0]['status'] ?? null) !== 'not_installed') {
        throw new RuntimeException('The multilingual manifest must be discoverable without loading its PHP code.');
    }
    cms_module_install($fixtureSlug);
    if ((cms_module_state_read()[$fixtureSlug]['status'] ?? null) !== 'active') {
        throw new RuntimeException('Newly installed module folders must activate the installed package.');
    }
    $loads = (int) file_get_contents($counterPath);
    cms_modules_boot();
    if ((int) file_get_contents($counterPath) <= $loads) {
        throw new RuntimeException('Installed active module code was not loaded during bootstrap.');
    }

    cms_module_activate($fixtureSlug);
    cms_modules_boot();
    if (!is_callable($GLOBALS['cms_module_routes'][$fixtureSlug . '.items.index'] ?? null)
        || ($GLOBALS['cms_module_services'][$fixtureSlug . '.stock'] ?? null) === null
        || ($GLOBALS['cms_module_tables'][$fixtureSlug][0] ?? null) !== 'mod_' . $fixtureSlug . '_items') {
        throw new RuntimeException('Active module registrations were not namespaced and exposed.');
    }

    $beforeDeactivateBoot = (int) file_get_contents($counterPath);
    cms_module_deactivate($fixtureSlug);
    $afterDeactivate = (int) file_get_contents($counterPath);
    cms_modules_boot();
    $afterPackageSync = (int) file_get_contents($counterPath);
    if ($afterDeactivate <= $beforeDeactivateBoot
        || $afterPackageSync <= $afterDeactivate
        || (cms_module_state_read()[$fixtureSlug]['status'] ?? null) !== 'active') {
        throw new RuntimeException('A present module package is reactivated by the next synchronization cycle.');
    }
    if (!str_contains((string) file_get_contents($eventsPath), "install\n")
        || !str_contains((string) file_get_contents($eventsPath), "activate\n")
        || !str_contains((string) file_get_contents($eventsPath), "deactivate\n")) {
        throw new RuntimeException('Module lifecycle callbacks did not run.');
    }

    $manifest['version'] = '1.1.0';
    file_put_contents($moduleDirectory . DIRECTORY_SEPARATOR . 'module.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    file_put_contents($updateFailurePath, 'fail');
    cms_modules_sync();
    if ((cms_module_state_read()[$fixtureSlug]['version'] ?? null) !== '1.0.0'
        || !isset($GLOBALS['cms_module_boot_errors'][$fixtureSlug])) {
        throw new RuntimeException('A failed module update lifecycle must not advance the installed version ledger.');
    }
    cms_modules_boot();
    if (isset($GLOBALS['cms_module_routes'][$fixtureSlug . '.items.index'])
        || !isset($GLOBALS['cms_module_boot_errors'][$fixtureSlug])) {
        throw new RuntimeException('A module with a failed version migration must not register or boot its new code.');
    }
    unlink($updateFailurePath);
    cms_modules_sync();
    if ((cms_module_state_read()[$fixtureSlug]['version'] ?? null) !== '1.1.0') {
        throw new RuntimeException('A failed module update lifecycle must be retryable on the next synchronization.');
    }
    cms_modules_boot();
    if (!is_callable($GLOBALS['cms_module_routes'][$fixtureSlug . '.items.index'] ?? null)) {
        throw new RuntimeException('A module must resume booting after its version migration succeeds.');
    }
    $updateEvents = array_filter(
        preg_split('/\\r\\n|\\n|\\r/', (string) file_get_contents($eventsPath)) ?: [],
        static fn (string $event): bool => $event === 'update'
    );
    if (count($updateEvents) !== 3) {
        throw new RuntimeException('A failed module update must retry on each synchronization and complete once the failure is removed.');
    }
} finally {
    $removeTestTree = static function (string $path) use (&$removeTestTree): void {
        if (is_link($path)) {
            if (is_dir($path) && @rmdir($path)) return;
            if (is_link($path) && !@unlink($path) && is_link($path)) {
                throw new RuntimeException('Could not remove a temporary module-test link.');
            }
            return;
        }
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                $removeTestTree($path . DIRECTORY_SEPARATOR . $entry);
            }
            if (!@rmdir($path) && is_dir($path)) {
                throw new RuntimeException('Could not remove a temporary module-test directory.');
            }
            return;
        }
        if (file_exists($path) && !@unlink($path) && file_exists($path)) {
            throw new RuntimeException('Could not remove a temporary module-test file.');
        }
    };
    $removeTestTree($moduleDirectory);
    $removeTestTree($private);
}

echo "Module manager tests passed.\n";
