<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/helpers.php';
require_once __DIR__ . '/app/security.php';
require_once __DIR__ . '/app/auth.php';

function backup_fail(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

if (!$pdo instanceof PDO) {
    backup_fail(500, 'اتصال دیتابیس برقرار نیست.');
}

auth_ensure_schema($pdo);
$user = auth_current_user($pdo);
if (!$user || ($user['role'] ?? '') !== 'admin') {
    backup_fail(403, 'دسترسی غیرمجاز است.');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    backup_fail(405, 'درخواست نامعتبر است.');
}

$token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
if (!csrf_is_valid($token)) {
    backup_fail(403, 'نشست فرم منقضی شده است؛ صفحه را تازه‌سازی کنید.');
}

if (!class_exists(ZipArchive::class)) {
    backup_fail(500, 'افزونه ZipArchive روی PHP فعال نیست.');
}

$root = realpath(__DIR__);
if ($root === false) {
    backup_fail(500, 'مسیر پروژه شناسایی نشد.');
}

$backupId = date('Ymd_His') . '_' . bin2hex(random_bytes(16));
$zipPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'kaveh_backup_' . $backupId . '.zip';
$sqlPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'kaveh_database_' . $backupId . '.sql';
$zip = new ZipArchive();
$opened = false;
$previousUmask = umask(0077);

try {
    $sql = fopen($sqlPath, 'x+b');
    if ($sql === false) {
        throw new RuntimeException('ساخت فایل خروجی دیتابیس ناموفق بود.');
    }
    if (!chmod($sqlPath, 0600)) {
        fclose($sql);
        throw new RuntimeException('تنظیم مجوز امن فایل دیتابیس ناموفق بود.');
    }

    $writeSql = static function (string $line) use ($sql): void {
        $data = $line . "\n";
        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($sql, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('نوشتن کامل فایل دیتابیس ناموفق بود.');
            }
            $offset += $written;
        }
    };

    $dbConfig = require __DIR__ . '/config/database.php';
    $databaseName = (string)($dbConfig['database'] ?? '');
    $writeSql('-- Kaveh AI database backup');
    $writeSql('-- Created at: ' . date(DATE_ATOM));
    $safeDatabase = str_replace('`', '``', $databaseName);
    $writeSql('CREATE DATABASE IF NOT EXISTS `' . $safeDatabase . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;');
    $writeSql('USE `' . $safeDatabase . '`;');
    $writeSql('SET NAMES utf8mb4;');
    $writeSql('SET FOREIGN_KEY_CHECKS=0;');
    $writeSql('SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";');
    $writeSql('');

    $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
    $baseTables = [];
    $views = [];
    foreach ($tables as $entry) {
        if (($entry[1] ?? '') === 'VIEW') {
            $views[] = (string)$entry[0];
        } else {
            $baseTables[] = (string)$entry[0];
        }
    }

    foreach ($baseTables as $table) {
        $safeTable = str_replace('`', '``', $table);
        $createRows = $pdo->query('SHOW CREATE TABLE `' . $safeTable . '`')->fetch(PDO::FETCH_ASSOC);
        $createSql = (string)($createRows['Create Table'] ?? $createRows['Create View'] ?? '');
        if ($createSql === '') {
            throw new RuntimeException('ساختار جدول ' . $table . ' خوانده نشد.');
        }

        $writeSql('DROP TABLE IF EXISTS `' . $safeTable . '`;');
        $writeSql($createSql . ';');
        $writeSql('');

        $columnsInfo = $pdo->query('SHOW FULL COLUMNS FROM `' . $safeTable . '`')->fetchAll(PDO::FETCH_ASSOC);
        $binaryColumns = [];
        foreach ($columnsInfo as $columnInfo) {
            $type = strtolower((string)($columnInfo['Type'] ?? ''));
            if (preg_match('/^(binary|varbinary|tinyblob|blob|mediumblob|longblob|bit)/', $type)) {
                $binaryColumns[(string)$columnInfo['Field']] = true;
            }
        }

        $columnNames = array_map(static fn(array $column): string => (string)$column['Field'], $columnsInfo);
        if (!$columnNames) {
            continue;
        }
        $quotedColumns = array_map(static fn(string $name): string => '`' . str_replace('`', '``', $name) . '`', $columnNames);
        $select = $pdo->query('SELECT * FROM `' . $safeTable . '`');
        while ($row = $select->fetch(PDO::FETCH_ASSOC)) {
            $values = [];
            foreach ($columnNames as $columnName) {
                $value = $row[$columnName] ?? null;
                if ($value === null) {
                    $values[] = 'NULL';
                } elseif (isset($binaryColumns[$columnName])) {
                    $values[] = '0x' . bin2hex((string)$value);
                } else {
                    $quoted = $pdo->quote((string)$value);
                    if ($quoted === false) {
                        throw new RuntimeException('مقدار یکی از رکوردهای دیتابیس قابل خروجی گرفتن نیست.');
                    }
                    $values[] = $quoted;
                }
            }
            $writeSql('INSERT INTO `' . $safeTable . '` (' . implode(', ', $quotedColumns) . ') VALUES (' . implode(', ', $values) . ');');
        }
        $writeSql('');
    }

    foreach ($views as $view) {
        $safeView = str_replace('`', '``', $view);
        $createRows = $pdo->query('SHOW CREATE VIEW `' . $safeView . '`')->fetch(PDO::FETCH_ASSOC);
        $createSql = (string)($createRows['Create View'] ?? '');
        if ($createSql !== '') {
            $writeSql('DROP VIEW IF EXISTS `' . $safeView . '`;');
            $writeSql($createSql . ';');
            $writeSql('');
        }
    }

    $triggers = $pdo->query('SHOW TRIGGERS')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($triggers as $trigger) {
        $triggerName = (string)($trigger['Trigger'] ?? '');
        if ($triggerName === '') {
            continue;
        }
        $safeTrigger = str_replace('`', '``', $triggerName);
        $triggerDefinition = $pdo->query('SHOW CREATE TRIGGER `' . $safeTrigger . '`')->fetch(PDO::FETCH_ASSOC);
        $triggerSql = (string)($triggerDefinition['SQL Original Statement'] ?? $triggerDefinition['Create Trigger'] ?? '');
        if ($triggerSql !== '') {
            $writeSql('DROP TRIGGER IF EXISTS `' . $safeTrigger . '`;');
            $writeSql($triggerSql . ';');
            $writeSql('');
        }
    }

    $writeSql('SET FOREIGN_KEY_CHECKS=1;');
    fclose($sql);

    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('ساخت فایل ZIP ناموفق بود.');
    }
    $opened = true;
    if (!chmod($zipPath, 0600)) {
        throw new RuntimeException('تنظیم مجوز امن فایل ZIP ناموفق بود.');
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $fileInfo) {
        $path = $fileInfo->getPathname();
        $relative = substr($path, strlen($root) + 1);
        $parts = explode(DIRECTORY_SEPARATOR, $relative);

        // Git metadata is not part of the deployed application and can make backups unnecessarily large.
        if (($parts[0] ?? '') === '.git' || $fileInfo->isLink()) {
            continue;
        }
        if ($fileInfo->isDir()) {
            $zip->addEmptyDir(str_replace(DIRECTORY_SEPARATOR, '/', $relative));
            continue;
        }
        if ($fileInfo->isFile() && !$zip->addFile($path, str_replace(DIRECTORY_SEPARATOR, '/', $relative))) {
            throw new RuntimeException('افزودن فایل به ZIP ناموفق بود: ' . $relative);
        }
    }

    if (!$zip->addFile($sqlPath, 'database/database.sql')) {
        throw new RuntimeException('افزودن خروجی دیتابیس به ZIP ناموفق بود.');
    }

    $zip->setArchiveComment('Kaveh AI full project and database backup');
    if (!$zip->close()) {
        $opened = false;
        throw new RuntimeException('نهایی‌سازی فایل ZIP ناموفق بود.');
    }
    $opened = false;

    if (!is_file($zipPath) || filesize($zipPath) === 0) {
        throw new RuntimeException('فایل بکاپ ساخته نشد.');
    }

    $downloadName = 'kaveh-ai-backup-' . date('Y-m-d_H-i-s') . '.zip';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
    header('Content-Length: ' . (string)filesize($zipPath));
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    readfile($zipPath);
} catch (Throwable $e) {
    error_log('[Full backup] ' . $e->getMessage());
    if ($opened) {
        $zip->close();
    }
    if (is_file($sqlPath)) {
        @unlink($sqlPath);
    }
    if (is_file($zipPath)) {
        @unlink($zipPath);
    }
    backup_fail(500, 'ساخت بکاپ کامل انجام نشد. تنظیمات PHP و فضای دیسک را بررسی کنید.');
} finally {
    umask($previousUmask);
    if (is_file($sqlPath)) {
        @unlink($sqlPath);
    }
    if (is_file($zipPath)) {
        @unlink($zipPath);
    }
}
