<?php
declare(strict_types=1);

$usersSource = file_get_contents(dirname(__DIR__) . '/admin/users.php');
$roleEditSource = file_get_contents(dirname(__DIR__) . '/admin/user-edit.php');
if (!is_string($usersSource) || !is_string($roleEditSource)) {
    throw new RuntimeException('Unable to read user-management routes.');
}

$usersRoleLock = strpos($usersSource, "SELECT id FROM roles WHERE slug = :slug FOR UPDATE");
$usersTargetLock = strpos($usersSource, "FROM users u WHERE u.id = :id FOR UPDATE");
$roleEditRoleLock = strpos($roleEditSource, "SELECT id FROM roles WHERE slug = :slug FOR UPDATE");
$roleEditTargetLock = strpos($roleEditSource, "SELECT id, status FROM users WHERE id = :id FOR UPDATE");

if ($usersRoleLock === false || $usersTargetLock === false || $usersRoleLock >= $usersTargetLock) {
    throw new RuntimeException('Account status changes must lock the super-admin role before the target account.');
}
if ($roleEditRoleLock === false || $roleEditTargetLock === false || $roleEditRoleLock >= $roleEditTargetLock) {
    throw new RuntimeException('Role edits must lock the super-admin role before the target account.');
}
if (strpos($usersSource, "count($activeAdmins) <= 1") === false
    || strpos($roleEditSource, "count($activeAdmins->fetchAll(PDO::FETCH_COLUMN)) <= 1") === false) {
    throw new RuntimeException('Both routes must retain the last-active-super-admin guard.');
}

echo "User role concurrency source checks passed (5 assertions).\\n";
