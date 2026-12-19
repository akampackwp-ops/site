<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

return [
    'lifecycle' => [
        'install' => static function (array $context): void {
            // Site-wide private storage is initialized by the authorized module screen or CLI worker.
        },
        'activate' => static function (array $context): void {
            // The shared site store is created only after the module is activated and accessed.
        },
        'deactivate' => static function (array $context): void {},
    ],
    'routes' => [],
    'services' => [],
];
