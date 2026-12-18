<?php
declare(strict_types=1);

/**
 * Tenant-scoped, versioned processing cache.
 * Identical inputs and processor versions reuse completed results.
 * Different process keys keep dependent processing stages independent.
 */
final class KnowledgeProcessingStore
{
    private const LEASE_MINUTES = 10;

    public static function ensureSchema(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS knowledge_processing_history (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            site_key CHAR(64) NOT NULL,
            process_key VARCHAR(80) NOT NULL,
            source_hash CHAR(64) NOT NULL,
            source_version INT UNSIGNED NOT NULL,
            processor_version VARCHAR(40) NOT NULL,
            model_name VARCHAR(100) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'processing',
            source_meta LONGTEXT NULL,
            result_json LONGTEXT NULL,
            error_message TEXT NULL,
            lease_until DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_processing_version (user_id, site_key, process_key, source_hash, processor_version),
            KEY idx_processing_latest (user_id, site_key, process_key, id),
            KEY idx_processing_status (status, lease_until)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Serialize only identical tenant/process lanes; unrelated users remain concurrent.
        $pdo->exec("CREATE TABLE IF NOT EXISTS knowledge_processing_locks (
            user_id BIGINT UNSIGNED NOT NULL,
            site_key CHAR(64) NOT NULL,
            process_key VARCHAR(80) NOT NULL,
            touched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, site_key, process_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public static function fingerprint($value): string
    {
        $normalize = function ($item) use (&$normalize) {
            if (!is_array($item)) return $item;
            if (array_keys($item) === range(0, count($item) - 1)) {
                return array_map($normalize, $item);
            }
            ksort($item, SORT_STRING);
            foreach ($item as $key => $child) $item[$key] = $normalize($child);
            return $item;
        };
        return hash('sha256', json_encode($normalize($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Compare current inputs with the latest recorded version for this processing stage.
     * This detects changed source data and outdated processing logic without running AI.
     */
    public static function needsProcessing(PDO $pdo, int $userId, string $siteKey, string $processKey, $source, string $processorVersion): array
    {
        self::ensureSchema($pdo);
        $hash = self::fingerprint($source);
        $q = $pdo->prepare("SELECT id, source_hash, source_version, processor_version, status, created_at, completed_at
            FROM knowledge_processing_history
            WHERE user_id=:uid AND site_key=:site AND process_key=:process
            ORDER BY id DESC LIMIT 1");
        $q->execute(['uid'=>$userId,'site'=>$siteKey,'process'=>$processKey]);
        $latest = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($latest)) return ['stale'=>true,'reason'=>'never_processed','current_hash'=>$hash,'latest'=>null];
        if (!hash_equals((string)$latest['source_hash'], $hash)) return ['stale'=>true,'reason'=>'source_changed','current_hash'=>$hash,'latest'=>$latest];
        if ((string)$latest['processor_version'] !== $processorVersion) return ['stale'=>true,'reason'=>'processor_changed','current_hash'=>$hash,'latest'=>$latest];
        if ((string)$latest['status'] !== 'completed') return ['stale'=>true,'reason'=>'incomplete_processing','current_hash'=>$hash,'latest'=>$latest];
        return ['stale'=>false,'reason'=>'up_to_date','current_hash'=>$hash,'latest'=>$latest];
    }

    /** Return a bounded, tenant-scoped processing history for diagnostics and future UI. */
    public static function history(PDO $pdo, int $userId, string $siteKey, string $processKey, int $limit = 20): array
    {
        self::ensureSchema($pdo);
        $limit = max(1, min(100, $limit));
        $q = $pdo->prepare("SELECT id, process_key, source_hash, source_version, processor_version,
            model_name, status, source_meta, error_message, created_at, completed_at
            FROM knowledge_processing_history
            WHERE user_id=:uid AND site_key=:site AND process_key=:process
            ORDER BY id DESC LIMIT " . $limit);
        $q->execute(['uid'=>$userId,'site'=>$siteKey,'process'=>$processKey]);
        return $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function begin(PDO $pdo, int $userId, string $siteKey, string $processKey, $source, string $processorVersion, string $modelName = '', array $sourceMeta = []): array
    {
        if ($userId < 1 || !preg_match('/^[a-f0-9]{64}$/', $siteKey)) throw new InvalidArgumentException('شناسه کاربر یا سایت معتبر نیست.');
        if (!preg_match('/^[a-z0-9_.-]{2,80}$/i', $processKey)) throw new InvalidArgumentException('کلید پردازش معتبر نیست.');

        self::ensureSchema($pdo);
        $hash = self::fingerprint($source);
        $meta = json_encode($sourceMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $pdo->beginTransaction();
        try {
            $lane = $pdo->prepare("INSERT IGNORE INTO knowledge_processing_locks (user_id,site_key,process_key) VALUES (:uid,:site,:process)");
            $lane->execute(['uid'=>$userId,'site'=>$siteKey,'process'=>$processKey]);
            $laneLock = $pdo->prepare("SELECT user_id FROM knowledge_processing_locks WHERE user_id=:uid AND site_key=:site AND process_key=:process FOR UPDATE");
            $laneLock->execute(['uid'=>$userId,'site'=>$siteKey,'process'=>$processKey]);
            $laneLock->fetchColumn();

            // Reuse an exact completed result before checking the lane-wide lease.
            // A different input being processed must not block a safe cache hit.
            $q = $pdo->prepare("SELECT * FROM knowledge_processing_history
                WHERE user_id=:uid AND site_key=:site AND process_key=:process
                AND source_hash=:hash AND processor_version=:processor LIMIT 1 FOR UPDATE");
            $q->execute(['uid'=>$userId,'site'=>$siteKey,'process'=>$processKey,'hash'=>$hash,'processor'=>$processorVersion]);
            $row = $q->fetch(PDO::FETCH_ASSOC);

            if (is_array($row) && $row['status'] === 'completed') {
                $pdo->commit();
                $result = json_decode((string)$row['result_json'], true);
                return ['status'=>'cached','run_id'=>(int)$row['id'],'source_version'=>(int)$row['source_version'],'result'=>is_array($result)?$result:null];
            }
            if (is_array($row) && $row['status'] === 'processing' && !empty($row['lease_until']) && strtotime((string)$row['lease_until']) > time()) {
                $pdo->commit();
                return ['status'=>'busy','run_id'=>(int)$row['id'],'source_version'=>(int)$row['source_version']];
            }

            // Serialize new or retry work within this tenant/process lane.
            $active = $pdo->prepare("SELECT id,source_version FROM knowledge_processing_history
                WHERE user_id=:uid AND site_key=:site AND process_key=:process
                AND status='processing' AND lease_until IS NOT NULL AND lease_until > NOW()
                ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $active->execute(['uid'=>$userId,'site'=>$siteKey,'process'=>$processKey]);
            $activeRow = $active->fetch(PDO::FETCH_ASSOC);
            if (is_array($activeRow)) {
                $pdo->commit();
                return ['status'=>'busy','run_id'=>(int)$activeRow['id'],'source_version'=>(int)$activeRow['source_version']];
            }

            if (is_array($row)) {
                $runId = (int)$row['id'];
                // Fence stale workers whenever an expired/failed job is retried.
                $version = (int)$row['source_version'] + 1;
                $u = $pdo->prepare("UPDATE knowledge_processing_history SET source_version=:version, status='processing', model_name=:model, source_meta=:meta, result_json=NULL, error_message=NULL, lease_until=DATE_ADD(NOW(), INTERVAL " . self::LEASE_MINUTES . " MINUTE), completed_at=NULL WHERE id=:id");
                $u->execute(['version'=>$version,'model'=>$modelName,'meta'=>$meta,'id'=>$runId]);
            } else {
                $v = $pdo->prepare("SELECT COALESCE(MAX(source_version),0)+1 FROM knowledge_processing_history WHERE user_id=:uid AND site_key=:site AND process_key=:process");
                $v->execute(['uid'=>$userId,'site'=>$siteKey,'process'=>$processKey]);
                $version = max(1,(int)$v->fetchColumn());
                $i = $pdo->prepare("INSERT INTO knowledge_processing_history
                    (user_id,site_key,process_key,source_hash,source_version,processor_version,model_name,status,source_meta,lease_until)
                    VALUES (:uid,:site,:process,:hash,:version,:processor,:model,'processing',:meta,DATE_ADD(NOW(), INTERVAL " . self::LEASE_MINUTES . " MINUTE))");
                $i->execute(['uid'=>$userId,'site'=>$siteKey,'process'=>$processKey,'hash'=>$hash,'version'=>$version,'processor'=>$processorVersion,'model'=>$modelName,'meta'=>$meta]);
                $runId = (int)$pdo->lastInsertId();
            }
            $pdo->commit();
            return ['status'=>'started','run_id'=>$runId,'source_version'=>$version,'source_hash'=>$hash];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Remove cached source-derived content when a tenant deletes its source document.
     * All versions are removed for the exact tenant, site, process and content hash.
     */
    public static function deleteSource(PDO $pdo, int $userId, string $siteKey, string $processKey, string $sourceHash): void
    {
        if ($userId < 1 || !preg_match('/^[a-f0-9]{64}$/', $siteKey)
            || !preg_match('/^[a-z0-9_.-]{2,80}$/i', $processKey)
            || !preg_match('/^[a-f0-9]{64}$/', $sourceHash)) {
            throw new InvalidArgumentException('شناسه منبع برای حذف امن معتبر نیست.');
        }
        self::ensureSchema($pdo);
        $pdo->beginTransaction();
        try {
            // Use the same tenant/process lane mutex as begin() so a new cache
            // entry cannot race with source deletion.
            $lane = $pdo->prepare('INSERT IGNORE INTO knowledge_processing_locks (user_id,site_key,process_key) VALUES (:uid,:site,:process)');
            $lane->execute(['uid'=>$userId,'site'=>$siteKey,'process'=>$processKey]);
            $lock = $pdo->prepare('SELECT user_id FROM knowledge_processing_locks WHERE user_id=:uid AND site_key=:site AND process_key=:process FOR UPDATE');
            $lock->execute(['uid'=>$userId,'site'=>$siteKey,'process'=>$processKey]);
            $lock->fetchColumn();
            $q = $pdo->prepare('DELETE FROM knowledge_processing_history WHERE user_id=:uid AND site_key=:site AND process_key=:process AND source_hash=:hash');
            $q->execute(['uid'=>$userId,'site'=>$siteKey,'process'=>$processKey,'hash'=>$sourceHash]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public static function complete(PDO $pdo, int $runId, int $sourceVersion, array $result): void
    {
        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $q = $pdo->prepare("UPDATE knowledge_processing_history SET status='completed',result_json=:result,error_message=NULL,lease_until=NULL,completed_at=NOW() WHERE id=:id AND source_version=:version AND status='processing' AND lease_until > NOW()");
        $q->execute(['result'=>$json,'id'=>$runId,'version'=>$sourceVersion]);
        if ($q->rowCount() !== 1) throw new RuntimeException('ثبت نتیجه پردازش انجام نشد.');
    }

    public static function fail(PDO $pdo, int $runId, int $sourceVersion, string $error): void
    {
        $q = $pdo->prepare("UPDATE knowledge_processing_history SET status='failed',error_message=:error,lease_until=NULL WHERE id=:id AND source_version=:version AND status='processing'");
        $q->execute(['error'=>mb_substr($error,0,4000,'UTF-8'),'id'=>$runId,'version'=>$sourceVersion]);
    }
}
