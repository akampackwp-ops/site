<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

return [
    'lifecycle' => [
        'install' => static function (array $context): void {
            google_reports_storage_bootstrap();
        },
        'activate' => static function (array $context): void {
            google_reports_storage_bootstrap();
        },
        'deactivate' => static function (array $context): void {},
    ],
    'routes' => [],
    'services' => [],
];
