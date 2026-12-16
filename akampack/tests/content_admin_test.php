<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/content_admin.php';

$tests = 0;
$assert = static function (bool $condition, string $message) use (&$tests): void {
    $tests++;
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $message);
    }
};
$throws = static function (callable $callback, string $message) use ($assert): void {
    try {
        $callback();
    } catch (InvalidArgumentException) {
        $assert(true, $message);
        return;
    }
    $assert(false, $message);
};

$session = [];
cms_content_admin_flash_set($session, 'created', 1000);
$assert(isset($session['cms_content_notice']), 'flash notice stored in session');
$assert(cms_content_admin_flash_take($session, 1001) === 'created', 'valid flash notice consumed');
$assert(!isset($session['cms_content_notice']), 'consumed notice erased');

cms_content_admin_flash_set($session, 'updated', 1000);
$assert(cms_content_admin_flash_take($session, 1120) === null, 'notice expires at exact expiry boundary');
$assert(cms_content_admin_flash_take($session, 1121) === null, 'expired notice rejected');
$assert(!isset($session['cms_content_notice']), 'expired notice erased');

$session['cms_content_notice'] = ['code' => 'created', 'expires_at' => '2000'];
$assert(cms_content_admin_flash_take($session, 1001) === null, 'malformed expiry rejected');
$assert(!isset($session['cms_content_notice']), 'malformed notice erased');

$session['cms_content_notice'] = ['code' => 'arbitrary', 'expires_at' => 2000];
$assert(cms_content_admin_flash_take($session, 1001) === null, 'unknown notice code rejected');
$assert(!isset($session['cms_content_notice']), 'unknown notice erased');

$throws(static fn () => cms_content_admin_flash_set($session, 'html:<script>', 1000), 'untrusted notice code rejected');
$assert(cms_content_admin_flash_take($session, 1001) === null, 'missing notice returns null');

echo 'OK: ' . $tests . " assertions\\n";
