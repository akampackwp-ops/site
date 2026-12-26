<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

function cms_user_has_permission(int $userId, string $permission): bool
{
    if ($userId < 1 || preg_match('/\\A[a-z][a-z0-9_.-]{1,99}\\z/D', $permission) !== 1) {
        return false;
    }

    $statement = cms_auth_db()->prepare(
        'SELECT 1
         FROM user_roles ur
         INNER JOIN role_permissions rp ON rp.role_id = ur.role_id
         INNER JOIN permissions p ON p.id = rp.permission_id
         INNER JOIN users u ON u.id = ur.user_id
         WHERE ur.user_id = :user_id
           AND u.status = \'active\'
           AND p.slug = :permission
         LIMIT 1'
    );
    $statement->execute([
        'user_id' => $userId,
        'permission' => $permission,
    ]);

    return $statement->fetchColumn() !== false;
}

function cms_require_permission(string $permission): array
{
    $user = cms_require_login();
    if (!cms_user_has_permission((int) $user['id'], $permission)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit('اجازه دسترسی به این بخش را ندارید.');
    }

    return $user;
}

/**
 * Revalidate and lock an actor's permission inside the caller's mutation transaction.
 * This is a locking read so concurrent permission revocation cannot slip between
 * the route-level check and the protected write.
 */
function cms_authorization_lock_permission(PDO $pdo, int $userId, string $permission): bool
{
    if ($userId < 1 || !$pdo->inTransaction()
        || preg_match('/\\A[a-z][a-z0-9_.-]{1,99}\\z/D', $permission) !== 1) {
        return false;
    }

    $sql = 'SELECT u.id
        FROM users u
        INNER JOIN user_roles ur ON ur.user_id = u.id
        INNER JOIN role_permissions rp ON rp.role_id = ur.role_id
        INNER JOIN permissions p ON p.id = rp.permission_id
        WHERE u.id = :user_id
          AND u.status = \'active\'
          AND p.slug = :permission
        LIMIT 1';
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $sql .= ' FOR UPDATE';
    $statement = $pdo->prepare($sql);
    $statement->execute(['user_id' => $userId, 'permission' => $permission]);
    return $statement->fetchColumn() !== false;
}

