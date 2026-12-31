<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/installation_diagnostic.php';

$sideEffectPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'akampack-diagnostic-parser-' . bin2hex(random_bytes(8));
$GLOBALS['cms_installation_diagnostic_test_side_effect_path'] = $sideEffectPath;
function cms_installation_diagnostic_test_side_effect(): array
{
    $path = $GLOBALS['cms_installation_diagnostic_test_side_effect_path'];
    file_put_contents($path, 'executed');
    return ['host' => '127.0.0.1'];
}

$assertions = 0;
$assert = static function (bool $condition, string $label) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Installation diagnostic test failed: ' . $label);
    }
};

$configSource = "<?php\ndeclare(strict_types=1);\n\nreturn " . var_export([
    'site_name' => "AkamPack's site",
    'private_path' => '/srv/private/cms storage',
    'windows_path' => 'C:\\xampp\\private storage',
    'db' => [
        'host' => '127.0.0.1',
        'name' => 'cms_db',
        'user' => 'cms_user',
        'password' => "secret\\\\value'quoted",
    ],
], true) . ";\n";
$parsed = cms_installation_diagnostic_parse_config($configSource);
$assert(($parsed['private_path'] ?? null) === '/srv/private/cms storage', 'literal config parser preserves private path');
$assert(($parsed['windows_path'] ?? null) === 'C:\\xampp\\private storage', 'literal config parser preserves Windows path separators');
$assert(($parsed['db']['password'] ?? null) === "secret\\\\value'quoted", 'literal config parser preserves escaped credentials without evaluating PHP');
$assert(($parsed['site_name'] ?? null) === "AkamPack's site", 'literal config parser preserves apostrophes');

$typed = cms_installation_diagnostic_parse_config("<?php\ndeclare(strict_types=1);\nreturn " . var_export([
    'enabled' => true,
    'disabled' => false,
    'optional' => null,
    'attempts' => 3,
    'ratio' => 1.25,
    'nested' => ['first', 'second'],
], true) . ";");
$assert(($typed['enabled'] ?? null) === true, 'literal config parser preserves booleans');
$assert(($typed['disabled'] ?? null) === false, 'literal config parser preserves false');
$assert(array_key_exists('optional', $typed) && $typed['optional'] === null, 'literal config parser preserves null');
$assert(($typed['attempts'] ?? null) === 3 && ($typed['ratio'] ?? null) === 1.25, 'literal config parser preserves numeric values');
$assert(($typed['nested'] ?? null) === ['first', 'second'], 'literal config parser preserves nested numeric arrays');


$rejected = false;
try {
    cms_installation_diagnostic_parse_config("<?php return ['db' => cms_installation_diagnostic_test_side_effect()];");
} catch (RuntimeException) {
    $rejected = true;
}
$assert($rejected, 'function calls in config are rejected');
$sideEffectOccurred = file_exists($sideEffectPath);
if ($sideEffectOccurred) {
    @unlink($sideEffectPath);
}
$assert(!$sideEffectOccurred, 'rejected config function call has no filesystem side effect');

$rejected = false;
try {
    cms_installation_diagnostic_parse_config("<?php return ['private_path' => '/tmp']; file_put_contents('/tmp/diagnostic-test', 'x');");
} catch (RuntimeException) {
    $rejected = true;
}
$assert($rejected, 'trailing executable statements are rejected');

$rejected = false;
try {
    cms_installation_diagnostic_parse_config("<?php file_put_contents('/tmp/diagnostic-prefix-test', 'x'); return array('private_path' => '/tmp');");
} catch (RuntimeException) {
    $rejected = true;
}
$assert($rejected, 'executable statements before config return are rejected');

$runner = file_get_contents(dirname(__DIR__) . '/bin/inspect-installation.php');
$helper = file_get_contents(dirname(__DIR__) . '/app/installation_preflight.php');
$assert(is_string($runner) && is_string($helper), 'diagnostic runner and shared path helper are readable');
$assert(str_starts_with(str_replace("\r\n", "\n", (string) $runner), "<?php\ndeclare(strict_types=1);\n\n/*\n * Read-only"), 'diagnostic runner starts with its strict CLI safety contract');
$assert(str_contains((string) $runner, "if (PHP_SAPI !== 'cli')"), 'diagnostic runner is CLI-only');
$assert(str_contains((string) $runner, "\$markerValid ? 'OK' : 'WARN'") && !str_contains((string) $runner, '$validMarker'), 'valid marker report uses the initialized marker state');
$assert(str_contains((string) $runner, 'SET TRANSACTION READ ONLY'), 'database inspection uses a read-only transaction');
$assert(!str_contains((string) $runner, 'require $configPath')
    && !str_contains((string) $runner, 'include $configPath')
    && !str_contains((string) $runner, 'eval('), 'diagnostic never executes or evaluates config source');
$assert(!preg_match('/\\b(?:INSERT\\s+INTO|UPDATE\\s+|DELETE\\s+FROM|REPLACE\\s+INTO|CREATE\\s+|ALTER\\s+|DROP\\s+|TRUNCATE\\s+)\\b/i', (string) $runner), 'database diagnostic contains no data or schema mutation statements');
$assert(str_contains((string) $runner, 'cms_migration_build_plan($manifest, $rows)'), 'diagnostic validates migration history and checksums');
$assert(str_contains((string) $runner, 'cms_migration_navigation_appearance_schema_state($pdo)'), 'diagnostic inspects migration 019 schema postcondition');
$assert(str_contains((string) $runner, 'cms_migration_media_original_filename_database_state($pdo)'), 'diagnostic inspects migration 020 schema postcondition');
$assert(str_contains((string) $runner, 'cms_migration_content_robots_state($pdo)')
    && str_contains((string) $runner, 'cms_migration_media_content_sha256_database_state($pdo)')
    && str_contains((string) $runner, 'cms_migration_site_favicon_database_state($pdo)'),
    'read-only installation diagnostics inspect migrations 021 through 023, including the media digest and saved favicon schema');
$assert(!str_contains((string) $runner, "GET_LOCK(") && !str_contains((string) $runner, 'RELEASE_LOCK('), 'diagnostic never acquires or releases migration locks');
$assert(!preg_match('/\b(?:mkdir|fopen|file_put_contents|chmod|unlink|link|rename)\s*\(/', (string) $runner), 'diagnostic runner does not mutate filesystem state');
$assert(str_contains((string) $runner, 'was not executed') && str_contains((string) $runner, 'Credentials and SQL values are not printed'), 'diagnostic does not execute config or expose credentials');

echo 'Installation diagnostic tests passed (' . $assertions . " assertions).\n";
