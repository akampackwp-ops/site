<?php
$counter = is_file('C:\\Users\\ali\\AppData\\Local\\Temp\\kaveh-module-test-ff38f6a327ac\\loads.txt') ? (int) file_get_contents('C:\\Users\\ali\\AppData\\Local\\Temp\\kaveh-module-test-ff38f6a327ac\\loads.txt') : 0;
file_put_contents('C:\\Users\\ali\\AppData\\Local\\Temp\\kaveh-module-test-ff38f6a327ac\\loads.txt', (string) ($counter + 1));
$record = static function (string $event) : void {
    file_put_contents('C:\\Users\\ali\\AppData\\Local\\Temp\\kaveh-module-test-ff38f6a327ac\\events.txt', $event . "\n", FILE_APPEND);
};
return [
    'lifecycle' => [
        'install' => static function () use ($record): void { $record('install'); },
        'activate' => static function () use ($record): void { $record('activate'); },
        'deactivate' => static function () use ($record): void { $record('deactivate'); },
        'update' => static function () use ($record): void { $record('update'); },
    ],
    'routes' => ['items.index' => static fn (): string => 'ok'],
    'services' => ['stock' => static fn (): string => 'ready'],
];