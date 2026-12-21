<?php
declare(strict_types=1);

$schemaPath = dirname(__DIR__) . '/order.schema.json';
$schema = json_decode((string) file_get_contents($schemaPath), true, 64, JSON_THROW_ON_ERROR);
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$assert(($schema['properties']['module']['const'] ?? null) === 'multilingual', 'schema identifies multilingual orders');
$assert(in_array('brand_reference', $schema['required'] ?? [], true), 'root brand reference is required');
$assert(in_array('brand_reference', $schema['properties']['task']['required'] ?? [], true), 'task brand reference is required');
$assert(($schema['properties']['brand_reference']['properties']['entrypoint']['const'] ?? null) === 'akampack/docs-brand/README.md', 'root brand entrypoint is the site-specific documentation');
$assert(($schema['properties']['task']['properties']['brand_reference']['properties']['entrypoint']['const'] ?? null) === 'akampack/docs-brand/README.md', 'task brand entrypoint is the site-specific documentation');
$assert(isset($schema['properties']['bundle']['properties']['content_packages'], $schema['properties']['bundle']['properties']['shared_packages']), 'translation order preserves both content and shared-string packages');

fwrite(STDOUT, "PASS: {$assertions} multilingual order schema assertions\n");
