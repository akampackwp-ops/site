<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/helpers.php';
require_once dirname(__DIR__, 2) . '/app/security.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function prepared_preference_json(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
try {
    if (!$pdo instanceof PDO) prepared_preference_json(503, ['success' => false, 'message' => 'دیتابیس در دسترس نیست.']);
    auth_ensure_schema($pdo);
    $user = auth_current_user($pdo);
    if (!$user || ($user['role'] ?? '') === 'admin') prepared_preference_json(403, ['success' => false, 'message' => 'دسترسی مجاز نیست.']);

    $pdo->exec("CREATE TABLE IF NOT EXISTS user_message_preferences (
        user_id BIGINT UNSIGNED NOT NULL,
        daily_messages_enabled TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id),
        CONSTRAINT fk_user_message_preferences_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $userId = (int)$user['id'];
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        $stmt = $pdo->prepare('SELECT daily_messages_enabled FROM user_message_preferences WHERE user_id = :uid LIMIT 1');
        $stmt->execute(['uid' => $userId]);
        prepared_preference_json(200, ['success' => true, 'enabled' => (bool)$stmt->fetchColumn()]);
    }
    $csrfToken = $_POST['csrf_token'] ?? null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($csrfToken) || !csrf_is_valid($csrfToken)) {
        prepared_preference_json(400, ['success' => false, 'message' => 'درخواست معتبر نیست.']);
    }
    $enabled = ($_POST['enabled'] ?? '') === '1' ? 1 : 0;
    $stmt = $pdo->prepare("INSERT INTO user_message_preferences (user_id, daily_messages_enabled)
        VALUES (:uid, :enabled)
        ON DUPLICATE KEY UPDATE daily_messages_enabled = VALUES(daily_messages_enabled), updated_at = CURRENT_TIMESTAMP");
    $stmt->execute(['uid' => $userId, 'enabled' => $enabled]);
    prepared_preference_json(200, ['success' => true, 'enabled' => (bool)$enabled, 'message' => 'ترجیح شما ذخیره شد.']);
} catch (Throwable $e) {
    error_log('[Prepared message preference] ' . $e->getMessage());
    prepared_preference_json(500, ['success' => false, 'message' => 'ذخیره تنظیمات انجام نشد.']);
}
