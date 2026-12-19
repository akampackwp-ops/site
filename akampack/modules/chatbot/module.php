<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';
return [
    'lifecycle' => [
        'install' => static function (array $context): void { chatbot_storage_bootstrap(); chatbot_tables_install(); },
        'activate' => static function (array $context): void { chatbot_storage_bootstrap(); },
        'deactivate' => static function (array $context): void {},
        'update' => static function (array $context): void { chatbot_storage_bootstrap(); chatbot_tables_install(); },
    ],
    'routes' => [],
    'services' => ['chatbot' => static function (): array { return ['version' => CHATBOT_VERSION]; }],
];
