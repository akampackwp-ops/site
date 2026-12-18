<?php

declare(strict_types=1);

final class JobQueue
{
    private $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $this->ensureTenantSchema();
    }

    private function ensureTenantSchema(): void
    {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS jobs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NULL,
            site_id BIGINT UNSIGNED NULL,
            queue_name VARCHAR(32) NOT NULL DEFAULT 'generation',
            job_type VARCHAR(100) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            payload_json LONGTEXT NOT NULL,
            result_json LONGTEXT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 3,
            priority SMALLINT NOT NULL DEFAULT 0,
            idempotency_key VARCHAR(190) NULL,
            scheduled_at DATETIME NOT NULL,
            locked_at DATETIME NULL,
            lock_token CHAR(64) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            started_at DATETIME NULL,
            finished_at DATETIME NULL,
            last_error TEXT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_jobs_idempotency (user_id, idempotency_key),
            KEY idx_jobs_queue (queue_name, status, scheduled_at),
            KEY idx_jobs_stale (status, locked_at),
            KEY idx_jobs_site (site_id, created_at),
            KEY idx_jobs_user (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $lockTokenColumn = $this->pdo->query("SHOW COLUMNS FROM jobs LIKE 'lock_token'")->fetch(PDO::FETCH_ASSOC);
        if (!$lockTokenColumn) {
            try {
                $this->pdo->exec("ALTER TABLE jobs ADD COLUMN lock_token CHAR(64) NULL AFTER locked_at");
            } catch (PDOException $migrationError) {
                // Another request may have completed the same additive migration.
                $lockTokenColumn = $this->pdo->query("SHOW COLUMNS FROM jobs LIKE 'lock_token'")->fetch(PDO::FETCH_ASSOC);
                if (!$lockTokenColumn) {
                    throw $migrationError;
                }
            }
        }
        $column = $this->pdo->query("SHOW COLUMNS FROM jobs LIKE 'user_id'")->fetch(PDO::FETCH_ASSOC);
        if (!$column) {
            $this->pdo->exec("ALTER TABLE jobs ADD COLUMN user_id BIGINT UNSIGNED NULL AFTER id");
        }
        $oldUnique = $this->pdo->query("SHOW INDEX FROM jobs WHERE Key_name = 'uq_jobs_idempotency'")->fetchAll(PDO::FETCH_ASSOC);
        if (count($oldUnique) === 1 && ($oldUnique[0]['Column_name'] ?? '') === 'idempotency_key') {
            $this->pdo->exec("ALTER TABLE jobs DROP INDEX uq_jobs_idempotency, ADD UNIQUE KEY uq_jobs_idempotency (user_id, idempotency_key)");
        }
        $index = $this->pdo->query("SHOW INDEX FROM jobs WHERE Key_name = 'idx_jobs_user'")->fetch(PDO::FETCH_ASSOC);
        if (!$index) {
            $this->pdo->exec("ALTER TABLE jobs ADD KEY idx_jobs_user (user_id, created_at)");
        }
    }

    /**
     * Add a job to the queue.
     */
    public function enqueue(
        string $queueName,
        string $jobType,
        array $payload,
        ?string $idempotencyKey = null,
        int $priority = 0,
        ?string $scheduledAt = null,
        int $maxAttempts = 5,
        ?int $siteId = null,
        ?int $userId = null
    ): int {
        $queueName = trim($queueName);
        $jobType = trim($jobType);

        if ($queueName === '' || strlen($queueName) > 32 || $jobType === '' || strlen($jobType) > 100) {
            throw new InvalidArgumentException('Queue name or job type is invalid or too long.');
        }
        if ($idempotencyKey !== null && strlen($idempotencyKey) > 190) {
            throw new InvalidArgumentException('Idempotency key is too long.');
        }
        if ($priority < -32768 || $priority > 32767) {
            throw new InvalidArgumentException('Priority is outside the supported range.');
        }
        if (($userId !== null && $userId < 1) || ($siteId !== null && $siteId < 1)) {
            throw new InvalidArgumentException('Tenant identifiers must be positive.');
        }

        if ($maxAttempts < 1 || $maxAttempts > 255) {
            throw new InvalidArgumentException(
                'maxAttempts must be between 1 and 255.'
            );
        }

        $scheduledAt ??= date('Y-m-d H:i:s');
        $payloadJson = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        if (strlen($payloadJson) > 1024 * 1024) {
            throw new InvalidArgumentException('Job payload exceeds the one-megabyte limit.');
        }

        $sql = "
            INSERT INTO jobs (
                user_id, site_id, queue_name, job_type, status,
                payload_json, attempts, max_attempts, priority,
                idempotency_key, scheduled_at, created_at, updated_at
            ) VALUES (
                :user_id, :site_id, :queue_name, :job_type, 'pending',
                :payload_json, 0, :max_attempts, :priority,
                :idempotency_key, :scheduled_at, NOW(), NOW()
            )
        ";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                'user_id' => $userId,
                'site_id' => $siteId,
                'queue_name' => $queueName,
                'job_type' => $jobType,
                'payload_json' => $payloadJson,
                'max_attempts' => $maxAttempts,
                'priority' => $priority,
                'idempotency_key' => $idempotencyKey,
                'scheduled_at' => $scheduledAt,
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            // If the idempotency key already exists, return its job ID.
            if ($idempotencyKey !== null && $this->isDuplicateKey($e)) {
                $stmt = $this->pdo->prepare(
                    'SELECT id FROM jobs WHERE idempotency_key = :key AND (user_id <=> :user_id) LIMIT 1'
                );
                $stmt->execute(['key' => $idempotencyKey, 'user_id' => $userId]);
                $existingId = $stmt->fetchColumn();

                if ($existingId !== false) {
                    return (int) $existingId;
                }
            }

            throw $e;
        }
    }

    /**
     * Acquire a database-wide worker mutex so only one generation job runs
     * at a time, even when multiple cron/CLI workers start concurrently.
     */
    public function acquireWorkerLock(): bool
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $lockName = 'content_worker_' . substr(hash('sha256', $database), 0, 32);
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 0)');
        $stmt->execute(['lock_name' => $lockName]);
        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * Release the worker mutex held by this database connection.
     */
    public function releaseWorkerLock(): void
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $lockName = 'content_worker_' . substr(hash('sha256', $database), 0, 32);
        $stmt = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $stmt->execute(['lock_name' => $lockName]);
    }

    /**
     * Atomically claim one due job.
     * Returns null if no job is available.
     */
    public function claimNext(string $queueName): ?array
    {
        $this->pdo->beginTransaction();

        try {
            $stmt = $this->pdo->prepare("
                SELECT id
                FROM jobs
                WHERE queue_name = :queue_name
                  AND status = 'pending'
                  AND scheduled_at <= NOW()
                  AND attempts < max_attempts
                ORDER BY priority DESC, scheduled_at ASC, id ASC
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute(['queue_name' => $queueName]);
            $id = $stmt->fetchColumn();

            if ($id === false) {
                $this->pdo->commit();
                return null;
            }

            $lockToken = bin2hex(random_bytes(32));
            $update = $this->pdo->prepare("
                UPDATE jobs
                SET status = 'processing',
                    attempts = attempts + 1,
                    locked_at = NOW(),
                    lock_token = :lock_token,
                    started_at = NOW(),
                    updated_at = NOW()
                WHERE id = :id
                  AND status = 'pending'
            ");

            $update->execute(['id' => $id, 'lock_token' => $lockToken]);

            if ($update->rowCount() !== 1) {
                $this->pdo->commit();
                return null;
            }

            $jobStmt = $this->pdo->prepare(
                'SELECT * FROM jobs WHERE id = :id LIMIT 1'
            );
            $jobStmt->execute(['id' => $id]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC);

            $this->pdo->commit();

            if (!$job) {
                return null;
            }

            $job['payload'] = json_decode(
                $job['payload_json'],
                true
            ) ?? [];

            return $job;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Mark a job as successfully completed.
     */
    public function complete(int $jobId, string $lockToken, array $result = []): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $lockToken)) {
            throw new InvalidArgumentException('Invalid job ownership token.');
        }
        $resultJson = json_encode(
            $result,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        if (strlen($resultJson) > 1024 * 1024) {
            throw new InvalidArgumentException('Job result exceeds the one-megabyte limit.');
        }

        $stmt = $this->pdo->prepare("
            UPDATE jobs
            SET status = 'success',
                result_json = :result_json,
                last_error = NULL,
                locked_at = NULL,
                lock_token = NULL,
                finished_at = NOW(),
                updated_at = NOW()
            WHERE id = :id
              AND status = 'processing'
              AND lock_token = :lock_token
        ");

        $stmt->execute([
            'result_json' => $resultJson,
            'id' => $jobId,
            'lock_token' => $lockToken,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Record a failure and either retry or stop retrying.
     */
    public function fail(int $jobId, string $lockToken, string $error): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $lockToken)) {
            throw new InvalidArgumentException('Invalid job ownership token.');
        }
        $stmt = $this->pdo->prepare("
            UPDATE jobs
            SET status = CASE
                    WHEN attempts < max_attempts THEN 'pending'
                    ELSE 'failed'
                END,
                last_error = :error,
                locked_at = NULL,
                lock_token = NULL,
                scheduled_at = CASE
                    WHEN attempts < max_attempts
                    THEN DATE_ADD(
                        NOW(),
                        INTERVAL CASE
                            WHEN attempts <= 1 THEN 2
                            WHEN attempts = 2 THEN 4
                            WHEN attempts = 3 THEN 8
                            ELSE 15
                        END SECOND
                    )
                    ELSE scheduled_at
                END,
                finished_at = CASE
                    WHEN attempts >= max_attempts THEN NOW()
                    ELSE NULL
                END,
                updated_at = NOW()
            WHERE id = :id
              AND status = 'processing'
              AND lock_token = :lock_token
        ");

        $stmt->execute([
            'error' => mb_strcut($error, 0, 60000, 'UTF-8'),
            'id' => $jobId,
            'lock_token' => $lockToken,
        ]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Recover jobs left processing after a worker crash.
     */
 
public function recoverStale($timeoutMinutes = 15, ?string $queueName = null)
{
    $timeoutMinutes = max(1, min((int) $timeoutMinutes, 1440));
    if ($queueName !== null) {
        $queueName = trim($queueName);
        if ($queueName === '' || strlen($queueName) > 32) {
            throw new InvalidArgumentException('Invalid queue name for stale-job recovery.');
        }
    }

    $sql = "
        UPDATE jobs
        SET
            status = CASE
                WHEN attempts < max_attempts THEN 'pending'
                ELSE 'failed'
            END,
            last_error = 'Recovered after processing timeout',
            locked_at = NULL,
            lock_token = NULL,
            scheduled_at = CASE
                WHEN attempts < max_attempts THEN NOW()
                ELSE scheduled_at
            END,
            finished_at = CASE
                WHEN attempts >= max_attempts THEN NOW()
                ELSE NULL
            END,
            updated_at = NOW()
        WHERE status = 'processing'
          AND locked_at IS NOT NULL
          AND locked_at < DATE_SUB(NOW(), INTERVAL " . $timeoutMinutes . " MINUTE)";
    if ($queueName !== null) {
        $sql .= " AND queue_name = :queue_name";
    }

    $stmt = $this->pdo->prepare($sql);
    $params = $queueName === null ? [] : ['queue_name' => $queueName];
    $stmt->execute($params);

    return $stmt->rowCount();
}


    /**
     * Get a job by ID.
     */
    public function get(int $jobId, ?int $userId = null): ?array
    {
        $sql = 'SELECT * FROM jobs WHERE id = :id';
        if ($userId !== null) {
            $sql .= ' AND user_id = :user_id';
        } else {
            $sql .= ' AND user_id IS NULL';
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $params = ['id' => $jobId];
        if ($userId !== null) $params['user_id'] = $userId;
        $stmt->execute($params);

        $job = $stmt->fetch(PDO::FETCH_ASSOC);

        return $job ?: null;
    }

    /**
     * List jobs, optionally filtered by status.
     */
    public function listJobs(
        ?string $status = null,
        int $limit = 50,
        ?int $userId = null
    ): array {
        $limit = max(1, min($limit, 200));

        if ($status !== null) {
            $allowed = [
                'pending', 'processing', 'success',
                'failed', 'review'
            ];

            if (!in_array($status, $allowed, true)) {
                throw new InvalidArgumentException('Invalid job status.');
            }

            $userCondition = $userId === null ? 'user_id IS NULL' : 'user_id = :user_id';
            $stmt = $this->pdo->prepare("
                SELECT * FROM jobs
                WHERE status = :status
                  AND {$userCondition}
                ORDER BY priority DESC, created_at DESC
                LIMIT {$limit}
            ");
            $params = ['status' => $status];
            if ($userId !== null) $params['user_id'] = $userId;
            $stmt->execute($params);
        } else {
            $userCondition = $userId === null ? 'user_id IS NULL' : 'user_id = :user_id';
            $stmt = $this->pdo->prepare("
                SELECT * FROM jobs
                WHERE {$userCondition}
                ORDER BY priority DESC, created_at DESC
                LIMIT {$limit}
            ");
            $params = [];
            if ($userId !== null) $params['user_id'] = $userId;
            $stmt->execute($params);
        }

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function isDuplicateKey(PDOException $e): bool
    {
        return isset($e->errorInfo[1])
            && (int) $e->errorInfo[1] === 1062;
    }
}
