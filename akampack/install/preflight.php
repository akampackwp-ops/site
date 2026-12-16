<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/installation_preflight.php';

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (!is_string($argument) || !str_contains($argument, '=') || !str_starts_with($argument, '--')) {
        fwrite(STDERR, "Invalid argument. Use --document-root=PATH and --private-path=PATH.\n");
        exit(2);
    }
    [$name, $value] = explode('=', substr($argument, 2), 2);
    if (!in_array($name, ['document-root', 'private-path'], true)
        || $value === ''
        || array_key_exists($name, $options)) {
        fwrite(STDERR, "Invalid or duplicate argument: --" . $name . "\n");
        exit(2);
    }
    $options[$name] = $value;
}

if (!isset($options['document-root'], $options['private-path'])) {
    fwrite(STDERR, "Usage: php install/preflight.php --document-root=PATH --private-path=PATH\n");
    exit(2);
}

$pdoDrivers = class_exists(PDO::class) ? PDO::getAvailableDrivers() : [];
$report = cms_installation_preflight([
    'project_root' => dirname(__DIR__),
    'document_root' => $options['document-root'],
    'private_path' => $options['private-path'],
    'php_version_id' => PHP_VERSION_ID,
    'sapi' => PHP_SAPI,
    'extensions' => get_loaded_extensions(),
    'pdo_drivers' => $pdoDrivers,
]);

foreach ($report['checks'] as $check) {
    $status = $check['ok'] ? '[OK]   ' : '[FAIL] ';
    fwrite(STDOUT, $status . $check['label'] . ': ' . $check['detail'] . "\n");
}

if (!$report['ok']) {
    fwrite(STDERR, "\nPreflight failed. Resolve the failed checks before opening /install/.\n");
    exit(1);
}

fwrite(STDOUT, "\nPreflight passed. Open the installer in your browser only after confirming Apache and MariaDB are running.\n");
exit(0);
