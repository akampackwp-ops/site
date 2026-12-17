<?php
declare(strict_types=1);

$usersSource = file_get_contents(dirname(__DIR__) . '/admin/users.php');
$roleEditSource = file_get_contents(dirname(__DIR__) . '/admin/user-edit.php');
if (!is_string($usersSource) || !is_string($roleEditSource)) {
    throw new RuntimeException('Unable to read user-management routes.');
}

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$usersRoleLock = strpos($usersSource, 'SELECT id FROM roles WHERE slug = :slug FOR UPDATE');
$usersTargetLock = strpos($usersSource, 'FROM users u WHERE u.id = :id FOR UPDATE');
$roleEditRoleLock = strpos($roleEditSource, 'SELECT id FROM roles WHERE slug = :slug FOR UPDATE');
$roleEditTargetLock = strpos($roleEditSource, 'SELECT id, status FROM users WHERE id = :id FOR UPDATE');

$assert($usersRoleLock !== false, 'Account status route must lock the super-admin role.');
$assert($usersTargetLock !== false, 'Account status route must lock the target account.');
$assert($usersRoleLock !== false && $usersTargetLock !== false && $usersRoleLock < $usersTargetLock, 'Account status route must use role-before-account lock order.');
$assert($roleEditRoleLock !== false, 'Role edit route must lock the super-admin role.');
$assert($roleEditTargetLock !== false, 'Role edit route must lock the target account.');
$assert($roleEditRoleLock !== false && $roleEditTargetLock !== false && $roleEditRoleLock < $roleEditTargetLock, 'Role edit route must use role-before-account lock order.');
$assert(
    strpos($usersSource, 'count($activeAdmins) <= 1') !== false
        && strpos($roleEditSource, 'count($activeAdmins->fetchAll(PDO::FETCH_COLUMN)) <= 1') !== false,
    'Both routes must retain the last-active-super-admin guard.'
);

echo 'User role concurrency source checks passed (' . $assertions . " assertions).\\n";
