<?php
declare(strict_types=1);

final class UserDataManager
{
    private static function identifier(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new RuntimeException('نام جدول یا ستون دیتابیس معتبر نیست.');
        }
        return chr(96) . $name . chr(96);
    }

    private static function hasSymlinkAncestor(string $path): bool
    {
        $root = rtrim(APP_ROOT, DIRECTORY_SEPARATOR);
        if ($path !== $root && strpos($path, $root . DIRECTORY_SEPARATOR) !== 0) return true;
        $current = $path;
        while ($current !== $root && strpos($current, $root . DIRECTORY_SEPARATOR) === 0) {
            if (is_link($current)) return true;
            $parent = dirname($current);
            if ($parent === $current) return true;
            $current = $parent;
        }
        return is_link($root);
    }

    private static function removeDirectory(string $path, string $allowedParent): bool
    {
        if (!file_exists($path) && !is_link($path)) return true;
        if (self::hasSymlinkAncestor($path) || self::hasSymlinkAncestor($allowedParent)
            || is_link($path) || realpath(dirname($path)) !== realpath($allowedParent)) return false;
        $items = scandir($path);
        if (!is_array($items)) return false;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $child = $path . DIRECTORY_SEPARATOR . $item;
            if (is_link($child)) {
                if (!@unlink($child)) return false;
            } elseif (is_dir($child)) {
                if (!self::removeDirectory($child, $path)) return false;
            } elseif (is_file($child)) {
                if (!@unlink($child)) return false;
            }
        }
        return @rmdir($path);
    }

    private static function userColumns(PDO $pdo): array
    {
        $map = [];
        $stmt = $pdo->query("SELECT C.TABLE_NAME, C.COLUMN_NAME FROM information_schema.COLUMNS C INNER JOIN information_schema.TABLES T ON T.TABLE_SCHEMA = C.TABLE_SCHEMA AND T.TABLE_NAME = C.TABLE_NAME AND T.TABLE_TYPE = 'BASE TABLE' WHERE C.TABLE_SCHEMA = DATABASE() AND C.COLUMN_NAME = 'user_id'");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $table = (string)$row['TABLE_NAME'];
            if ($table !== 'users') $map[$table][] = (string)$row['COLUMN_NAME'];
        }

        $foreign = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'users'");
        foreach ($foreign->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $table = (string)$row['TABLE_NAME'];
            if ($table !== 'users') $map[$table][] = (string)$row['COLUMN_NAME'];
        }

        foreach ($map as $table => $columns) $map[$table] = array_values(array_unique($columns));
        ksort($map);
        return $map;
    }

    private static function deletionOrder(PDO $pdo, array $tables): array
    {
        $children = [];
        $stmt = $pdo->query("SELECT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL");
        $known = array_fill_keys($tables, true);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $child = (string)$row['TABLE_NAME'];
            $parent = (string)$row['REFERENCED_TABLE_NAME'];
            if (isset($known[$child], $known[$parent])) $children[$parent][] = $child;
        }

        $ordered = [];
        $visited = [];
        $visiting = [];
        $visit = function (string $table) use (&$visit, &$ordered, &$visited, &$visiting, $children): void {
            if (isset($visited[$table]) || isset($visiting[$table])) return;
            $visiting[$table] = true;
            foreach (array_unique($children[$table] ?? []) as $child) $visit($child);
            unset($visiting[$table]);
            $visited[$table] = true;
            $ordered[] = $table;
        };
        foreach ($tables as $table) $visit($table);
        return $ordered;
    }

    private static function deleteMatchingRows(PDO $pdo, string $table, array $columns, int $userId): int
    {
        $conditions = [];
        $params = [];
        foreach (array_values($columns) as $i => $column) {
            $placeholder = ':uid' . $i;
            $conditions[] = self::identifier($column) . ' = ' . $placeholder;
            $params[$placeholder] = $userId;
        }
        $stmt = $pdo->prepare('DELETE FROM ' . self::identifier($table) . ' WHERE (' . implode(' OR ', $conditions) . ')');
        foreach ($params as $key => $value) $stmt->bindValue($key, $value, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

    public static function deleteCustomers(PDO $pdo, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn(int $id): bool => $id > 0)));
        if (!$userIds) return ['deleted_users' => 0, 'backups' => [], 'deleted_rows' => [], 'file_cleanup_warnings' => []];

        $users = [];
        $userStmt = $pdo->prepare("SELECT * FROM users WHERE id = :id AND role = 'user' LIMIT 1");
        foreach ($userIds as $id) {
            $userStmt->execute(['id' => $id]);
            $user = $userStmt->fetch(PDO::FETCH_ASSOC);
            if ($user) $users[$id] = $user;
        }
        if (!$users) throw new RuntimeException('هیچ حساب مشتری معتبری برای حذف پیدا نشد.');

        $columns = self::userColumns($pdo);
        $order = self::deletionOrder($pdo, array_keys($columns));
        // Customer deletion is permanent by design: do not create a backup.

        $deletedRows = [];
        $pdo->beginTransaction();
        try {
            foreach (array_keys($users) as $id) {
                foreach ($order as $table) {
                    $count = self::deleteMatchingRows($pdo, $table, $columns[$table], (int)$id);
                    if ($count > 0) $deletedRows[$table] = ($deletedRows[$table] ?? 0) + $count;
                }
                $deleteUser = $pdo->prepare("DELETE FROM users WHERE id = :id AND role = 'user'");
                $deleteUser->execute(['id' => $id]);
                if ($deleteUser->rowCount() !== 1) throw new RuntimeException('حذف یکی از حساب‌ها کامل نشد؛ عملیات دیتابیس لغو شد.');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $warnings = [];
        foreach (array_keys($users) as $id) {
            $targets = [
                APP_ROOT . '/storage/private/user_' . $id => APP_ROOT . '/storage/private',
                APP_ROOT . '/storage/json/user_' . $id => APP_ROOT . '/storage/json',
                APP_ROOT . '/user_uploads/user_' . $id => APP_ROOT . '/user_uploads',
                APP_ROOT . '/storage/knowledge-images/user_' . $id => APP_ROOT . '/storage/knowledge-images',
                APP_ROOT . '/storage/knowledge/user_' . $id => APP_ROOT . '/storage/knowledge',
            ];
            foreach ($targets as $path => $parent) {
                if ((file_exists($path) || is_link($path)) && !self::removeDirectory($path, $parent)) {
                    $warnings[] = 'پاک‌سازی فایل‌های کاربر ' . $id . ' در مسیر ' . basename($parent) . ' کامل نشد.';
                }
            }
            // Permanently remove any legacy deletion snapshots for this customer.
            $backupRoot = APP_ROOT . '/storage/private/user-deletion-backups';
            if (is_dir($backupRoot)) {
                $entries = scandir($backupRoot);
                if (!is_array($entries)) {
                    $warnings[] = 'خواندن پوشه نسخه‌های قدیمی کاربر ' . $id . ' ناموفق بود.';
                } else {
                    foreach ($entries as $entry) {
                        if (!preg_match('/^user-' . preg_quote((string)$id, '/') . '-[0-9]{8}-[0-9]{6}-[a-f0-9]+$/', $entry)) continue;
                        $oldBackup = $backupRoot . DIRECTORY_SEPARATOR . $entry;
                        if (!self::removeDirectory($oldBackup, $backupRoot)) {
                            $warnings[] = 'حذف نسخه پشتیبان قدیمی کاربر ' . $id . ' کامل نشد.';
                        }
                    }
                }
            }
        }

        return [
            'deleted_users' => count($users),
            'backups' => [],
            'deleted_rows' => $deletedRows,
            'file_cleanup_warnings' => $warnings,
        ];
    }
}
