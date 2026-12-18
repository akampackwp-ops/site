<?php
declare(strict_types=1);

require_once __DIR__ . '/content_json.php';

/** Ensure the backup directory is a real, private directory below private storage. */
function cms_maintenance_backup_directory(): string
{
    if (!defined('CMS_PRIVATE_PATH')) {
        throw new RuntimeException('Private storage is unavailable.');
    }
    $private = realpath(CMS_PRIVATE_PATH);
    if ($private === false || is_link(CMS_PRIVATE_PATH)) {
        throw new RuntimeException('Private storage failed its safety check.');
    }
    $directory = $private . DIRECTORY_SEPARATOR . 'backups';
    if (is_link($directory)) {
        throw new RuntimeException('Backup directory cannot be a symbolic link.');
    }
    if (!is_dir($directory) && !@mkdir($directory, 0700)) {
        throw new RuntimeException('Private backup directory could not be created.');
    }
    $resolved = realpath($directory);
    if ($resolved === false || dirname($resolved) !== $private
        || !is_readable($resolved) || !is_writable($resolved)) {
        throw new RuntimeException('Private backup directory failed its path or permission check.');
    }
    if (PHP_OS_FAMILY !== 'Windows' && !@chmod($resolved, 0700)) {
        throw new RuntimeException('Backup directory permissions could not be secured.');
    }
    return $resolved;
}

/** Quote a MySQL identifier obtained from metadata, never from user input. */
function cms_maintenance_quote_identifier(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

/** Write a complete SQL dump without placing database credentials in the archive. */
function cms_maintenance_write_database_dump(PDO $pdo, string $path): void
{
    $handle = @fopen($path, 'x+b');
    if ($handle === false) {
        throw new RuntimeException('Temporary database dump could not be created.');
    }
    $write = static function ($handle, string $line): void {
        $length = strlen($line);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($handle, substr($line, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('Database dump write was incomplete.');
            }
            $offset += $written;
        }
    };
    $snapshotStarted = false;
    try {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Database backup requires an idle connection.');
        }
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $snapshotStarted = true;
        $write($handle, "-- Complete CMS database backup\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'')->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $tableRow) {
            $table = (string) ($tableRow[0] ?? '');
            if ($table === '' || str_contains($table, "\0")) {
                throw new RuntimeException('Database returned an invalid table name.');
            }
            $quoted = cms_maintenance_quote_identifier($table);
            $create = $pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(PDO::FETCH_NUM);
            if (!is_array($create) || !is_string($create[1] ?? null)) {
                throw new RuntimeException('A database table definition could not be read.');
            }
            $write($handle, "\n-- Table: " . $table . "\nDROP TABLE IF EXISTS " . $quoted . ";\n" . $create[1] . ";\n");
            $statement = $pdo->query('SELECT * FROM ' . $quoted);
            $columns = [];
            for ($i = 0; $i < $statement->columnCount(); $i++) {
                $meta = $statement->getColumnMeta($i);
                $columns[] = cms_maintenance_quote_identifier((string) ($meta['name'] ?? ('column_' . $i)));
            }
            $columnSql = implode(', ', $columns);
            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                $values = [];
                foreach ($row as $value) {
                    if ($value === null) {
                        $values[] = 'NULL';
                    } else {
                        $quotedValue = $pdo->quote((string) $value, PDO::PARAM_STR);
                        if (!is_string($quotedValue)) {
                            throw new RuntimeException('A database value could not be safely quoted.');
                        }
                        $values[] = $quotedValue;
                    }
                }
                $write($handle, 'INSERT INTO ' . $quoted . ' (' . $columnSql . ') VALUES (' . implode(', ', $values) . ");\n");
            }
            $statement->closeCursor();
        }
        $write($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
        $pdo->commit();
        $snapshotStarted = false;
        if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
            throw new RuntimeException('Database dump could not be synchronized.');
        }
    } catch (Throwable $exception) {
        if ($snapshotStarted && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fclose($handle);
        @unlink($path);
        throw $exception;
    }
    fclose($handle);
    if (!is_file($path) || (int) filesize($path) < 64) {
        @unlink($path);
        throw new RuntimeException('Database dump verification failed.');
    }
}

/** Build one ZIP containing application files, private storage and the SQL dump. */
function cms_maintenance_backup_create(PDO $pdo): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('افزونه ZIP در PHP فعال نیست؛ بکاپ ساخته نشد.');
    }
    $root = realpath(dirname(__DIR__));
    $private = realpath(CMS_PRIVATE_PATH);
    $backupDirectory = cms_maintenance_backup_directory();
    if ($root === false || $private === false
        || cms_installation_path_is_within($backupDirectory, $root)
        || cms_installation_path_is_within($backupDirectory, $private) === false) {
        throw new RuntimeException('Backup source or destination paths failed validation.');
    }
    $lockPath = $backupDirectory . DIRECTORY_SEPARATOR . '.backup.lock';
    if (is_link($lockPath)) {
        throw new RuntimeException('Backup lock cannot be a symbolic link.');
    }
    $lock = @fopen($lockPath, 'c+b');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) fclose($lock);
        throw new RuntimeException('یک عملیات پشتیبان‌گیری دیگر در حال اجراست.');
    }

    $token = bin2hex(random_bytes(16));
    $temporaryZip = $backupDirectory . DIRECTORY_SEPARATOR . '.building-' . $token . '.zip';
    $temporarySql = $backupDirectory . DIRECTORY_SEPARATOR . '.database-' . $token . '.sql';
    $finalName = 'backup-' . gmdate('Ymd-His') . '-' . $token . '.zip';
    $finalPath = $backupDirectory . DIRECTORY_SEPARATOR . $finalName;
    try {
        $free = @disk_free_space($backupDirectory);
        if (is_float($free) && $free < 16 * 1024 * 1024) {
            throw new RuntimeException('فضای خالی دیسک برای ساخت بکاپ کافی نیست.');
        }
        cms_maintenance_write_database_dump($pdo, $temporarySql);
        $zip = new ZipArchive();
        if ($zip->open($temporaryZip, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('فایل فشرده پشتیبان ایجاد نشد.');
        }
        $zipOpen = true;
        try {
        $addTree = static function (ZipArchive $zip, string $source, string $prefix, ?string $excludeRoot = null): void {
            $directoryIterator = new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS);
            $filtered = new RecursiveCallbackFilterIterator(
                $directoryIterator,
                static function (SplFileInfo $item) use ($excludeRoot): bool {
                    $path = $item->getPathname();
                    if ($excludeRoot !== null && !is_link($path)) {
                        $resolved = realpath($path);
                        if ($resolved !== false && ($resolved === $excludeRoot
                            || cms_installation_path_is_within($resolved, $excludeRoot))) {
                            return false;
                        }
                    }
                    return true;
                }
            );
            $iterator = new RecursiveIteratorIterator($filtered, RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $item) {
                $path = $item->getPathname();
                if (is_link($path)) {
                    throw new RuntimeException('Symlink found in backup source; backup stopped safely.');
                }
                $resolved = realpath($path);
                if ($resolved === false || !cms_installation_path_is_within($resolved, $source)) {
                    throw new RuntimeException('A backup source path escaped its approved root.');
                }
                if ($excludeRoot !== null && ($resolved === $excludeRoot
                    || cms_installation_path_is_within($resolved, $excludeRoot))) {
                    continue;
                }
                $relative = ltrim(substr($path, strlen($source)), DIRECTORY_SEPARATOR);
                if ($item->isDir()) {
                    $zip->addEmptyDir($prefix . str_replace(DIRECTORY_SEPARATOR, '/', $relative) . '/');
                } elseif ($item->isFile()) {
                    if (!$zip->addFile($path, $prefix . str_replace(DIRECTORY_SEPARATOR, '/', $relative))) {
                        throw new RuntimeException('A site file could not be added to the backup.');
                    }
                } else {
                    throw new RuntimeException('Unsupported filesystem entry in backup source.');
                }
            }
        };
        $addTree($zip, $root, 'site/');
        $addTree($zip, $private, 'private/', $backupDirectory);
        if (!$zip->addFile($temporarySql, 'database.sql')) {
            $zip->close();
            $zipOpen = false;
            throw new RuntimeException('Database dump could not be added to the backup.');
        }
        $manifest = [
            'format' => 1,
            'created_at' => gmdate(DATE_ATOM),
            'application' => basename($root),
            'database_tables' => (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchColumn(),
            'contents' => ['site_files', 'private_storage_except_backups', 'database.sql'],
        ];
        if (!$zip->addFromString('backup-manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))) {
            $zip->close();
            $zipOpen = false;
            throw new RuntimeException('Backup manifest could not be added.');
        }
        $closed = $zip->close();
        $zipOpen = false;
        if (!$closed || !is_file($temporaryZip) || (int) filesize($temporaryZip) < 1024) {
            throw new RuntimeException('Backup archive did not pass its completion check.');
        }
        $verify = new ZipArchive();
        if ($verify->open($temporaryZip, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Backup archive integrity check failed.');
        }
        $hasDatabase = $verify->locateName('database.sql') !== false;
        $hasManifest = $verify->locateName('backup-manifest.json') !== false;
        $verify->close();
        if (!$hasDatabase || !$hasManifest || !@rename($temporaryZip, $finalPath)) {
            throw new RuntimeException('Backup finalization failed.');
        }
        @chmod($finalPath, 0600);
        return ['name' => $finalName, 'size' => (int) filesize($finalPath), 'created_at' => gmdate(DATE_ATOM)];
        } catch (Throwable $exception) {
            if ($zipOpen) {
                $zip->close();
            }
            throw $exception;
        }
    } finally {
        @unlink($temporarySql);
        @unlink($temporaryZip);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** List only complete, strictly named ZIP archives from private backup storage. */
function cms_maintenance_backup_list(): array
{
    $directory = cms_maintenance_backup_directory();
    $items = [];
    foreach (new DirectoryIterator($directory) as $entry) {
        if (!$entry->isFile() || $entry->isLink()
            || preg_match('/\Abackup-[0-9]{8}-[0-9]{6}-[a-f0-9]{32}\.zip\z/D', $entry->getFilename()) !== 1) {
            continue;
        }
        $items[] = [
            'name' => $entry->getFilename(),
            'size' => $entry->getSize(),
            'modified' => gmdate(DATE_ATOM, $entry->getMTime()),
        ];
    }
    usort($items, static fn (array $a, array $b): int => strcmp($b['name'], $a['name']));
    return $items;
}

/** Optimize all base tables in the active schema; no rows or tables are deleted. */
function cms_maintenance_database_optimize(PDO $pdo): array
{
    $tables = $pdo->query(
        "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
         ORDER BY TABLE_NAME"
    )->fetchAll(PDO::FETCH_ASSOC);
    $results = [];
    foreach ($tables as $table) {
        $name = (string) ($table['TABLE_NAME'] ?? '');
        if ($name === '' || str_contains($name, "\0")) {
            continue;
        }
        $engine = strtoupper((string) ($table['ENGINE'] ?? ''));
        if (!in_array($engine, ['INNODB', 'MYISAM', 'ARIA'], true)) {
            $results[] = ['table' => $name, 'status' => 'skipped', 'message' => 'موتور جدول پشتیبانی نمی‌شود.'];
            continue;
        }
        try {
            $checkRows = $pdo->query('CHECK TABLE ' . cms_maintenance_quote_identifier($name))->fetchAll(PDO::FETCH_ASSOC);
            $checkErrors = array_values(array_filter(
                $checkRows,
                static fn (array $row): bool => ($row['Msg_type'] ?? '') === 'error'
            ));
            if ($checkErrors !== []) {
                $results[] = ['table' => $name, 'status' => 'error', 'message' => 'بررسی سلامت جدول خطا گزارش کرد؛ بهینه‌سازی این جدول رد شد.'];
                continue;
            }
            $rows = $pdo->query('OPTIMIZE TABLE ' . cms_maintenance_quote_identifier($name))->fetchAll(PDO::FETCH_ASSOC);
            $status = 'error';
            $message = 'بهینه‌سازی تأیید نشد.';
            foreach ($rows as $row) {
                if (($row['Msg_type'] ?? '') === 'status') {
                    $message = (string) ($row['Msg_text'] ?? '');
                    $status = strtolower($message) === 'ok' || str_contains(strtolower($message), 'already up to date')
                        ? 'ok' : 'warning';
                } elseif (($row['Msg_type'] ?? '') === 'error') {
                    $message = (string) ($row['Msg_text'] ?? '');
                }
            }
            $results[] = ['table' => $name, 'status' => $status, 'message' => 'بررسی سلامت انجام شد؛ ' . $message];
        } catch (Throwable $exception) {
            $results[] = ['table' => $name, 'status' => 'error', 'message' => 'خطای بررسی یا بهینه‌سازی جدول.'];
            error_log('CMS database maintenance failed for ' . $name . ': ' . $exception->getMessage());
        }
    }
    return $results;
}

/** Delete revision copies for every content row while preserving each current JSON source. */
function cms_maintenance_purge_all_revisions(PDO $pdo, int $actorId): array
{
    if ($actorId < 1 || !function_exists('cms_authorization_lock_permission')) {
        throw new RuntimeException('Permission validation is unavailable.');
    }
    $rows = $pdo->query(
        'SELECT id, public_id, content_type, source_hash FROM content_items ORDER BY id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);
    $summary = ['processed' => 0, 'deleted_files' => 0, 'deleted_bytes' => 0, 'skipped' => 0, 'remaining' => 0, 'errors' => []];
    foreach ($rows as $rowIndex => $row) {
        $type = (string) $row['content_type'];
        $id = (string) $row['public_id'];
        try {
            $pdo->beginTransaction();
            if (!cms_authorization_lock_permission($pdo, $actorId, 'settings.manage')) {
                throw new RuntimeException('Permission was revoked.');
            }
            $check = $pdo->prepare('SELECT source_hash FROM content_items WHERE id = :id AND public_id = :public_id FOR UPDATE');
            $check->execute(['id' => (int) $row['id'], 'public_id' => $id]);
            $currentHash = $check->fetchColumn();
            if (!is_string($currentHash) || !hash_equals((string) $row['source_hash'], $currentHash)) {
                throw new RuntimeException('Content metadata changed; retry after reviewing this item.');
            }
            $paths = cms_content_json_paths($type, $id);
            $lock = cms_content_json_open_lock($paths['lock']);
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                $pdo->rollBack();
                $summary['skipped']++;
                continue;
            }
            try {
                // Commit the permission recheck and row lock before irreversible filesystem
                // deletion. The per-content exclusive file lock remains held, so source
                // writers cannot race the cleanup; a failed DB commit leaves every revision
                // file untouched.
                $pdo->commit();
                $result = cms_content_json_purge_history_locked($paths, $type, $id, $currentHash);
                $summary['processed']++;
                $summary['deleted_files'] += $result['deleted_files'];
                $summary['deleted_bytes'] += $result['deleted_bytes'];
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $summary['errors'][] = ['title' => (string) ($row['id']), 'message' => $exception->getMessage()];
            if (count($summary['errors']) >= 25) {
                $summary['remaining'] = count($rows) - $rowIndex - 1;
                break;
            }
        }
    }
    return $summary;
}
