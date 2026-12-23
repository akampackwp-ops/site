<?php
declare(strict_types=1);

$usersSource = file_get_contents(dirname(__DIR__) . '/admin/users.php');
$roleEditSource = file_get_contents(dirname(__DIR__) . '/admin/user-edit.php');
$rolesSource = file_get_contents(dirname(__DIR__) . '/admin/roles.php');
$rolesSchema = file_get_contents(dirname(__DIR__) . '/database/migrations/002_create_roles.sql');
if (!is_string($usersSource) || !is_string($roleEditSource) || !is_string($rolesSource) || !is_string($rolesSchema)) {
    throw new RuntimeException('Unable to read user and role management routes.');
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

$actorPermissionLock = strpos($roleEditSource, 'INNER JOIN role_permissions rp ON rp.role_id = ur.role_id');
$actorPermissionDenied = strpos($roleEditSource, 'مجوز مدیریت نقش‌ها دیگر برای این حساب فعال نیست.');
$actorRoleCheck = strpos($roleEditSource, 'SELECT 1 FROM user_roles WHERE user_id = :user_id AND role_id = :role_id FOR UPDATE');
$targetRoleRead = strpos($roleEditSource, '$currentQuery->execute([\'id\' => $userId]);');
$grantGuard = strpos($roleEditSource, 'if ($submittedSuperAdmin && !$targetHasSuperAdmin)');
$preserveGuard = strpos($roleEditSource, 'if ($targetHasSuperAdmin)');
$roleOptionsFilter = strpos($roleEditSource, "WHERE slug <> 'super_admin'");
$assert($actorPermissionLock !== false, 'Role edit route must revalidate roles.manage inside the transaction.');
$assert($actorPermissionDenied !== false && $actorPermissionLock !== false && $actorPermissionDenied > $actorPermissionLock, 'Role edit route must reject a revoked role-management permission.');
$assert($actorPermissionLock !== false && $roleEditTargetLock !== false && $actorPermissionLock < $roleEditTargetLock, 'Actor permission must be revalidated before target account locking.');
$assert($actorRoleCheck !== false, 'Role edit route must recheck the acting administrator role inside the transaction.');
$assert($roleEditRoleLock !== false && $actorRoleCheck !== false && $roleEditRoleLock < $actorRoleCheck, 'Super-admin role row must be locked before checking the actor assignment.');
$assert($actorRoleCheck !== false && $roleEditTargetLock !== false && $actorRoleCheck < $roleEditTargetLock, 'Actor role assignment must be checked before target account locking.');
$assert($grantGuard !== false, 'A non-super-admin role manager must not be able to grant super-admin.');
$assert($preserveGuard !== false, 'A non-super-admin role manager must not remove an existing super-admin assignment.');
$assert($roleOptionsFilter !== false, 'Super-admin role must be hidden from non-super-admin role managers.');

$assert(strpos($rolesSource, 'mb_strlen($name, \'UTF-8\') > 120') !== false, 'Role names must be limited to the database character length.');
$assert(strpos($rolesSource, "preg_match('//u', \$name) !== 1") !== false, 'Role names must be valid UTF-8 before character counting.');
$assert(strpos($rolesSchema, 'name VARCHAR(120) NOT NULL') !== false && strpos($rolesSource, 'name="name" maxlength="120"') !== false, 'Role name validation and form limit must match the VARCHAR(120) schema.');
$rolesPermissionLocks = preg_match_all('/\$actorPermissionLock = \$pdo->prepare\(/', $rolesSource);
$rolesPermissionDenied = substr_count($rolesSource, 'Role-management permission was revoked.');
$rolesCreateGuard = strpos($rolesSource, 'if ($actorPermissionLock->fetchColumn() === false)');
$rolesSaveGuard = strrpos($rolesSource, 'if ($actorPermissionLock->fetchColumn() === false)');
$rolesCreateMutation = strpos($rolesSource, 'INSERT INTO roles');
$rolesSaveMutation = strpos($rolesSource, 'DELETE FROM role_permissions');
$assert($rolesPermissionLocks === 2, 'Both role creation and role permission updates must revalidate roles.manage inside their transactions.');
$assert($rolesPermissionDenied === 2, 'Both role-management transactions must reject a revoked permission.');
$assert($rolesCreateGuard !== false && $rolesSaveGuard !== false, 'Both role-management transactions must contain a permission-denial guard.');
$assert(substr_count($rolesSource, 'LIMIT 1 FOR UPDATE') === 2, 'Both role-management permission checks must lock the authority rows.');
$assert(substr_count($rolesSource, "u.status = 'active'") === 2, 'Both role-management permission checks must require an active actor account.');
$rolesCreateTransaction = strpos($rolesSource, '$pdo->beginTransaction();');
$rolesCreatePermissionLock = strpos($rolesSource, '$actorPermissionLock = $pdo->prepare(');
$rolesCreateRoleInsert = strpos($rolesSource, 'INSERT INTO roles');
$assert($rolesCreateTransaction !== false && $rolesCreatePermissionLock !== false && $rolesCreateTransaction < $rolesCreatePermissionLock, 'Role creation must revalidate authority after opening its transaction.');
$assert($rolesCreatePermissionLock !== false && $rolesCreateRoleInsert !== false && $rolesCreatePermissionLock < $rolesCreateRoleInsert, 'Role creation must lock actor authority before inserting the new role.');
$assert($rolesCreateGuard !== false && $rolesCreateMutation !== false && $rolesCreateGuard < $rolesCreateMutation, 'Role creation must revalidate authority before inserting the role.');
$assert($rolesSaveGuard !== false && $rolesSaveMutation !== false && $rolesSaveGuard < $rolesSaveMutation, 'Role permission replacement must revalidate authority before deleting existing permissions.');
$rolesSaveTargetLock = strpos($rolesSource, 'SELECT id, slug, is_system FROM roles WHERE id = :id FOR UPDATE');
$rolesSavePermissionLock = strrpos($rolesSource, '$actorPermissionLock = $pdo->prepare(');
$assert($rolesSaveTargetLock !== false && $rolesSavePermissionLock !== false && $rolesSaveTargetLock < $rolesSavePermissionLock, 'Role permission updates must lock the target role before locking actor authority rows.');
$rolesSaveTransaction = strrpos($rolesSource, '$pdo->beginTransaction();');
$rolesSaveMutation = strpos($rolesSource, 'DELETE FROM role_permissions');
$assert($rolesSaveTransaction !== false && $rolesSaveTargetLock !== false && $rolesSaveTransaction < $rolesSaveTargetLock, 'Role permission update must acquire its target-role lock inside the transaction.');
$assert($rolesSavePermissionLock !== false && $rolesSaveMutation !== false && $rolesSavePermissionLock < $rolesSaveMutation, 'Role permission update must revalidate actor authority before replacing permission rows.');



$createUsersPermissionLock = strpos($usersSource, "p.slug = 'users.manage'");
$statusUsersPermissionLock = strrpos($usersSource, "p.slug = 'users.manage'");
$editUsersPermissionLock = strpos($roleEditSource, "p.slug = 'users.manage'");
$assert(substr_count($usersSource, "p.slug = 'users.manage'") === 2, 'Account creation and status changes must both revalidate users.manage inside their transactions.');
$assert($createUsersPermissionLock !== false && strpos($usersSource, 'INSERT INTO users (username, password_hash, status)') !== false && $createUsersPermissionLock < strpos($usersSource, 'INSERT INTO users (username, password_hash, status)'), 'Account creation must revalidate users.manage before inserting the account.');
$statusTransaction = strpos($usersSource, "} elseif (\$action === 'status')");
$statusTargetLock = strpos($usersSource, 'FROM users u WHERE u.id = :id FOR UPDATE', $statusTransaction === false ? 0 : $statusTransaction);
$assert($statusUsersPermissionLock !== false && $statusTransaction !== false && $statusUsersPermissionLock > $statusTransaction && $statusTargetLock !== false && $statusUsersPermissionLock < $statusTargetLock, 'Account status changes must revalidate users.manage before locking and mutating the target account.');
$assert($editUsersPermissionLock !== false && strpos($roleEditSource, 'مجوز مدیریت کاربران دیگر برای این حساب فعال نیست.') !== false, 'Role editing must reject a revoked users.manage permission.');
$assert($editUsersPermissionLock !== false && $roleEditTargetLock !== false && $editUsersPermissionLock < $roleEditTargetLock, 'Role editing must revalidate users.manage before locking the target account.');

$roleEditTransaction = strpos($roleEditSource, '$pdo->beginTransaction();');
$roleEditRolePermissionLock = strpos($roleEditSource, '$actorPermissionLock = $pdo->prepare(');
$roleEditUserPermissionLock = strpos($roleEditSource, '$actorUsersPermissionLock = $pdo->prepare(');
$assert($roleEditTransaction !== false && $roleEditRolePermissionLock !== false && $roleEditTransaction < $roleEditRolePermissionLock, 'Role editing must revalidate roles.manage only after its transaction begins.');
$assert($roleEditRolePermissionLock !== false && $roleEditUserPermissionLock !== false && $roleEditRolePermissionLock < $roleEditUserPermissionLock, 'Role editing must revalidate roles.manage before users.manage.');
$assert($roleEditUserPermissionLock !== false && $roleEditTargetLock !== false && $roleEditUserPermissionLock < $roleEditTargetLock, 'Both actor permissions must be checked before the target account is locked.');

$createTransaction = strpos($usersSource, '$pdo->beginTransaction();');
$createUserPermissionLock = strpos($usersSource, '$actorUsersPermissionLock = $pdo->prepare(');
$createPermissionLock = strpos($usersSource, 'INNER JOIN role_permissions rp ON rp.role_id = ur.role_id');
$assert($createTransaction !== false && $createPermissionLock !== false && $createTransaction < $createPermissionLock, 'Account creation must begin its transaction before checking role-assignment authority.');
$assert($createPermissionLock !== false && $createUserPermissionLock !== false && $createPermissionLock < $createUserPermissionLock, 'Account creation must check role-assignment authority before user-management authority.');
$createPermissionDenied = strpos($usersSource, 'Role-management permission was revoked.');
$createInsert = strpos($usersSource, 'INSERT INTO users (username, password_hash, status)');
$assert($createPermissionLock !== false && $createPermissionDenied !== false, 'Account creation must reject role assignment after roles.manage is revoked.');
$assert($createPermissionLock !== false && $createInsert !== false && $createPermissionLock < $createInsert, 'Account creation must revalidate role assignment authority before inserting the account.');
$createPermissionForUpdate = $createPermissionLock === false ? false : strpos($usersSource, 'LIMIT 1 FOR UPDATE', $createPermissionLock);
$createPermissionActive = $createPermissionLock === false ? false : strpos($usersSource, "u.status = 'active'", $createPermissionLock);
$assert($createPermissionForUpdate !== false && $createPermissionActive !== false && $createPermissionForUpdate < $createInsert && $createPermissionActive < $createInsert, 'Account creation must lock the active actor permission assignment before role assignment.');

$csrfCheck = strpos($roleEditSource, 'cms_csrf_valid(');
$databaseConnect = strpos($roleEditSource, '$pdo = cms_auth_db();');
$idValidation = strpos($roleEditSource, 'if (!$userId || $userId < 1)');
$transactionStart = strpos($roleEditSource, '$pdo->beginTransaction();');
$assert($csrfCheck !== false && $databaseConnect !== false && $csrfCheck < $databaseConnect, 'Role edit route must reject invalid CSRF before its role lookup query.');
$assert($idValidation !== false && $databaseConnect !== false && $idValidation < $databaseConnect, 'Role edit route must validate target ID before opening its database connection.');
$assert($transactionStart !== false && $roleEditRoleLock !== false && $transactionStart < $roleEditRoleLock, 'Super-admin role lock must be acquired inside the role update transaction.');
$assert(str_contains($roleEditSource, "\$action === 'roles' && !\$canManageRoles") && str_contains($roleEditSource, "\$canManageSuperAdmin = \$actorSuperAdminQuery->fetchColumn() !== false") && str_contains($roleEditSource, 'if (!$actorCanManageSuperAdmin && $superRoleId !== false)'), 'Role editing requires roles.manage, while only a verified super administrator may grant or revoke the super-admin role.');

echo 'User role concurrency source checks passed (' . $assertions . " assertions).\n";
