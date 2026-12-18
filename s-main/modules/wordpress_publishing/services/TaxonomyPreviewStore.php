
<?php

final class TaxonomyPreviewStore
{
    private PDO $pdo;
    private int $userId;

    public function __construct(PDO $pdo, int $userId)
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('A valid user ID is required.');
        }
        $this->pdo = $pdo;
        $this->userId = $userId;
        $this->ensureTenantSchema();
    }

    private function ensureTenantSchema(): void
    {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS sma_taxonomy_previews (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NULL,
            token CHAR(64) NOT NULL,
            preview_json LONGTEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_taxonomy_preview_token (token),
            KEY idx_taxonomy_preview_user (user_id, status, expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $column = $this->pdo->query("SHOW COLUMNS FROM sma_taxonomy_previews LIKE 'user_id'")->fetch(PDO::FETCH_ASSOC);
        if (!$column) {
            $this->pdo->exec("ALTER TABLE sma_taxonomy_previews ADD COLUMN user_id BIGINT UNSIGNED NULL AFTER id");
        }
        $index = $this->pdo->query("SHOW INDEX FROM sma_taxonomy_previews WHERE Key_name = 'idx_taxonomy_preview_user'")->fetch(PDO::FETCH_ASSOC);
        if (!$index) {
            $this->pdo->exec("ALTER TABLE sma_taxonomy_previews ADD KEY idx_taxonomy_preview_user (user_id, status, expires_at)");
        }
    }

    public function save(array $preview, int $ttlMinutes = 30): string
    {
        if (
            empty($preview['success']) ||
            !isset($preview['categories'], $preview['tags']) ||
            !is_array($preview['categories']) ||
            !is_array($preview['tags'])
        ) {
            throw new InvalidArgumentException('Invalid taxonomy preview.');
        }

        if (
            count($preview['categories']) > 2 ||
            count($preview['tags']) > 3
        ) {
            throw new InvalidArgumentException('Taxonomy limits exceeded.');
        }

        $token = bin2hex(random_bytes(32));
        $ttlMinutes = max(1, min($ttlMinutes, 60));

        $sql = "INSERT INTO sma_taxonomy_previews
                    (user_id, token, preview_json, status, expires_at)
                VALUES
                    (:user_id, :token, :preview_json, 'pending',
                     DATE_ADD(NOW(), INTERVAL :ttl MINUTE))";

        $previewJson = json_encode(
            $preview,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_THROW_ON_ERROR
        );
        if (strlen($previewJson) > 65536) {
            throw new InvalidArgumentException('Taxonomy preview payload is too large.');
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':user_id', $this->userId, PDO::PARAM_INT);
        $stmt->bindValue(':token', $token, PDO::PARAM_STR);
        $stmt->bindValue(':preview_json', $previewJson, PDO::PARAM_STR);
        $stmt->bindValue(':ttl', $ttlMinutes, PDO::PARAM_INT);
        $stmt->execute();

        return $token;
    }

    public function getPending(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            "SELECT preview_json
             FROM sma_taxonomy_previews
             WHERE user_id = :user_id
               AND token = :token
               AND status = 'pending'
               AND expires_at > NOW()
             LIMIT 1"
        );

        $stmt->execute(['user_id' => $this->userId, 'token' => $token]);
        $row = $stmt->fetch();

        if (!$row) {
            return null;
        }

        $rawPreview = (string)($row['preview_json'] ?? '');
        if ($rawPreview === '' || strlen($rawPreview) > 65536) {
            return null;
        }
        $preview = json_decode($rawPreview, true);

        return is_array($preview) ? $preview : null;
    }
    
    
public function consume(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }

    $this->pdo->beginTransaction();

    try {
        $stmt = $this->pdo->prepare(
            "SELECT id, preview_json
             FROM sma_taxonomy_previews
             WHERE user_id = :user_id
               AND token = :token
               AND status = 'pending'
               AND expires_at > NOW()
             LIMIT 1
             FOR UPDATE"
        );

        $stmt->execute(['user_id' => $this->userId, 'token' => $token]);
        $row = $stmt->fetch();

        if (!$row) {
            $this->pdo->commit();
            return null;
        }

        $rawPreview = (string)($row['preview_json'] ?? '');
        $preview = $rawPreview !== '' && strlen($rawPreview) <= 65536
            ? json_decode($rawPreview, true)
            : null;

        if (
            !is_array($preview) ||
            empty($preview['success']) ||
            !isset($preview['categories'], $preview['tags']) ||
            !is_array($preview['categories']) ||
            !is_array($preview['tags']) ||
            count($preview['categories']) > 2 ||
            count($preview['tags']) > 3
        ) {
            throw new RuntimeException('Stored preview is invalid.');
        }

        $update = $this->pdo->prepare(
            "UPDATE sma_taxonomy_previews
             SET status = 'used', used_at = NOW()
             WHERE id = :id AND user_id = :user_id AND status = 'pending'"
        );

        $update->execute(['id' => $row['id'], 'user_id' => $this->userId]);

        if ($update->rowCount() !== 1) {
            $this->pdo->rollBack();
            return null;
        }

        $this->pdo->commit();

        return $preview;
    } catch (Throwable $e) {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        throw $e;
    }
}

    
}
