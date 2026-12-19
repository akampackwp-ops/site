<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

return [
    'lifecycle' => [
        'install' => static function (array $context): void {
            // User-scoped storage is initialized on the authenticated module screen or worker.
        },
        'activate' => static function (array $context): void {
            // Storage is user-scoped and is created after authentication.
        },
        'deactivate' => static function (array $context): void {},
    ],
    'routes' => [],
    'services' => [],
];
