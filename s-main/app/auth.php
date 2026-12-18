<?php
declare(strict_types=1);

/** Create the small authentication/profile schema needed by the local MVP. */
function auth_ensure_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(120) NOT NULL,
        email VARCHAR(190) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        role VARCHAR(20) NOT NULL DEFAULT 'user',
        status VARCHAR(20) NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_users_email (email),
        KEY idx_users_role_status (role, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_login_rate_limits (
        ip_hash CHAR(64) NOT NULL,
        attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        window_started_at DATETIME NOT NULL,
        blocked_until DATETIME NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (ip_hash),
        KEY idx_auth_login_rate_limits_updated (updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS business_profiles (
        user_id BIGINT UNSIGNED NOT NULL,
        company_name VARCHAR(190) NOT NULL DEFAULT '',
        website_url VARCHAR(500) NOT NULL DEFAULT '',
        business_description MEDIUMTEXT NULL,
        products_services MEDIUMTEXT NULL,
        target_audience MEDIUMTEXT NULL,
        seo_keywords MEDIUMTEXT NULL,
        monthly_article_count SMALLINT UNSIGNED NOT NULL DEFAULT 60,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id),
        CONSTRAINT fk_business_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function auth_current_user(PDO $pdo): ?array
{
    $userId = filter_var($_SESSION['auth_user_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$userId || $userId < 1) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT id, name, email, role, status FROM users WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $userId]);
    $user = $stmt->fetch();

    if (!$user || $user['status'] !== 'active') {
        unset($_SESSION['auth_user_id']);
        return null;
    }

    return $user;
}

function auth_login_rate_limit_key(): ?string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) return null;
    return hash('sha256', strtolower(trim($ip)));
}

function auth_login_is_rate_limited(PDO $pdo): bool
{
    $key = auth_login_rate_limit_key();
    if ($key === null) return false;
    $stmt = $pdo->prepare('SELECT blocked_until IS NOT NULL AND blocked_until > NOW() FROM auth_login_rate_limits WHERE ip_hash = :key LIMIT 1');
    $stmt->execute(['key' => $key]);
    return (bool) $stmt->fetchColumn();
}

function auth_login_record_failure(PDO $pdo): void
{
    $key = auth_login_rate_limit_key();
    if ($key === null) return;
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare('INSERT IGNORE INTO auth_login_rate_limits (ip_hash, attempts, window_started_at) VALUES (:key, 0, NOW())');
        $insert->execute(['key' => $key]);
        $select = $pdo->prepare('SELECT attempts, window_started_at FROM auth_login_rate_limits WHERE ip_hash = :key FOR UPDATE');
        $select->execute(['key' => $key]);
        $row = $select->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Login rate-limit row could not be locked.');
        $startedAt = strtotime((string) $row['window_started_at']);
        $attempts = ($startedAt === false || $startedAt < time() - 900) ? 0 : (int) $row['attempts'];
        $attempts++;
        $update = $pdo->prepare('UPDATE auth_login_rate_limits SET attempts = :attempts, window_started_at = IF(:reset_window = 1, NOW(), window_started_at), blocked_until = IF(:blocked = 1, DATE_ADD(NOW(), INTERVAL 15 MINUTE), NULL), updated_at = NOW() WHERE ip_hash = :key');
        $update->execute([
            'attempts' => $attempts,
            'reset_window' => $attempts === 1 ? 1 : 0,
            'blocked' => $attempts >= 20 ? 1 : 0,
            'key' => $key,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function auth_login_clear_failures(PDO $pdo): void
{
    $key = auth_login_rate_limit_key();
    if ($key === null) return;
    $stmt = $pdo->prepare('DELETE FROM auth_login_rate_limits WHERE ip_hash = :key');
    $stmt->execute(['key' => $key]);
}

function auth_login(PDO $pdo, string $email, string $password): bool
{
    $stmt = $pdo->prepare('SELECT id, password_hash, status FROM users WHERE email = :email LIMIT 1');
    $stmt->execute(['email' => mb_strtolower(trim($email), 'UTF-8')]);
    $user = $stmt->fetch();

    if (!$user || $user['status'] !== 'active' || !password_verify($password, $user['password_hash'])) {
        return false;
    }

    session_regenerate_id(true);
    $_SESSION['auth_user_id'] = (int) $user['id'];
    return true;
}

function auth_logout(): void
{
    $_SESSION = [];
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $cookieParams = session_get_cookie_params();
    if (ini_get('session.use_cookies')) {
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => (string)($cookieParams['path'] ?? '/'),
            'domain' => (string)($cookieParams['domain'] ?? ''),
            'secure' => (bool)($cookieParams['secure'] ?? false),
            'httponly' => (bool)($cookieParams['httponly'] ?? true),
            'samesite' => (string)($cookieParams['samesite'] ?? 'Lax'),
        ]);
    }

    session_unset();
    session_destroy();
}

function auth_redirect_for_user(array $user): never
{
    if (($user['role'] ?? '') === 'admin') {
        header('Location: index.php?module=dashboard');
    } else {
        header('Location: index.php?module=wordpress-publishing');
    }
    exit;
}
