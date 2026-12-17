<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/settings_repository.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Settings test failed: ' . $message);
    }
};
$throws = static function (callable $callback): bool {
    try { $callback(); return false; }
    catch (InvalidArgumentException) { return true; }
};

$valid = [
    'site_name' => 'نمونه وب‌سایت',
    'site_tagline' => 'توضیح کوتاه',
    'language' => 'fa',
    'timezone' => 'Europe/Berlin',
    'contact_email' => 'info@example.com',
    'contact_phone' => '+49 30 123456',
];
$clean = cms_settings_validate($valid);
$assert($clean['site_name'] === $valid['site_name'], 'Persian site names are retained');
$assert($clean['language'] === 'fa' && $clean['timezone'] === 'Europe/Berlin', 'language and timezone are validated');
$assert($clean['contact_email'] === 'info@example.com', 'valid contact email is retained');
$assert($clean['contact_phone'] === '+49 30 123456', 'valid phone is retained');
$assert(cms_settings_validate(array_merge($valid, ['primary_menu_slug' => 'primary']))['primary_menu_slug'] === 'primary', 'published menu slug format is accepted');
$assert(cms_settings_validate(array_merge($valid, ['primary_menu_slug' => '']))['primary_menu_slug'] === null, 'empty menu selection disables public navigation');
$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['primary_menu_slug' => '../bad']))), 'invalid menu slug is rejected');

$assert(cms_settings_validate($valid + [])['contact_email'] !== null, 'complete settings are accepted');
$assert(cms_settings_validate(array_merge($valid, ['contact_email' => '', 'contact_phone' => '']))['contact_email'] === null, 'empty contact fields are normalized to null');
$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['site_name' => '']))), 'empty site name is rejected');
$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['site_name' => str_repeat('x', 641)])), 'oversized site name is rejected');
$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['language' => 'xx']))), 'unsupported language is rejected');
$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['timezone' => '../UTC']))), 'invalid timezone is rejected');
$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['contact_email' => 'not-an-email']))), 'invalid email is rejected');
$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['contact_phone' => '123<script>']))), 'unsafe phone characters are rejected');
$assert($throws(static fn () => cms_settings_validate(array_merge($valid, ['site_tagline' => "bad\0value"]))), 'control characters are rejected');

$root = dirname(__DIR__);
$page = file_get_contents($root . '/admin/settings.php');
$dashboard = file_get_contents($root . '/admin/index.php');
$audit = file_get_contents($root . '/app/security_audit.php');
$assert(is_string($page) && str_contains($page, "cms_require_permission('settings.manage')"), 'settings page enforces settings permission');
$assert(str_contains($page, 'cms_csrf_valid') && str_contains($page, 'cms_settings_repository_update') && str_contains($page, 'primary_menu_slug') && str_contains($page, 'cms_menu_repository_list_published'), 'settings update is CSRF-protected and uses repository validation');
$assert(str_contains($dashboard, '/admin/settings.php'), 'dashboard links to the settings page');
$assert(str_contains($audit, 'site_settings_updated'), 'settings updates are included in security audit allowlist');

$authorization = file_get_contents($root . '/app/authorization.php');
$beginAt = strpos($page, '$pdo->beginTransaction();');
$permissionAt = strpos($page, 'cms_authorization_lock_permission($pdo, (int) $actor[\\'id\\'], \\'settings.manage\\')');
$writeAt = strpos($page, 'cms_settings_repository_update($pdo, $_POST, (int) $actor[\'id\'])');
$commitAt = strpos($page, '$pdo->commit();');
$assert(is_string($authorization) && str_contains($authorization, 'function cms_authorization_lock_permission'), 'shared transaction-scoped permission guard exists');
$assert(str_contains($authorization, 'if ($userId < 1 || !$pdo->inTransaction()') && str_contains($authorization, 'LIMIT 1' . PHP_EOL . '         FOR UPDATE'), 'permission guard requires a transaction and performs a locking read');
$assert(is_int($beginAt) && is_int($permissionAt) && is_int($writeAt) && is_int($commitAt)
    && $beginAt < $permissionAt && $permissionAt < $writeAt && $writeAt < $commitAt, 'settings permission is revalidated and locked before the settings write commits');
$assert(str_contains($page, "throw new RuntimeException('Settings-management permission was revoked.')"), 'revoked settings permission aborts the transaction');
$assert(substr_count($page, '$pdo->rollBack();') >= 2, 'settings validation and runtime failures roll back the transaction');

$assert(str_contains(file_get_contents($root . '/app/settings_repository.php'), "status = 'published'"), 'settings repository refuses draft menus as the public primary menu');
echo 'Settings tests passed: ' . $assertions . " assertions\n";
