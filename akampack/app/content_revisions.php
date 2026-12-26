<?php
declare(strict_types=1);

/** Private, per-installation JSON revision storage. Only the four latest snapshots are retained. */
function cms_content_revisions_directory(): string
{
    if (!defined('CMS_JSON_PATH') || !is_string(CMS_JSON_PATH) || !is_dir(CMS_JSON_PATH) || is_link(CMS_JSON_PATH)) {
        throw new RuntimeException('Private revision storage is unavailable.');
    }
    $directory = CMS_JSON_PATH . DIRECTORY_SEPARATOR . 'revisions';
    if (is_link($directory)) throw new RuntimeException('Revision storage path is unsafe.');
    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        throw new RuntimeException('Revision storage directory could not be created.');
    }
    $realBase = realpath(CMS_JSON_PATH);
    $realDirectory = realpath($directory);
    if ($realBase === false || $realDirectory === false
        || !str_starts_with($realDirectory . DIRECTORY_SEPARATOR, rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
        || !is_readable($realDirectory) || !is_writable($realDirectory)) {
        throw new RuntimeException('Revision storage directory failed safety checks.');
    }
    @chmod($realDirectory, 0700);
    return $realDirectory;
}

function cms_content_revisions_key(string $type, string $key): string
{
    if (!in_array($type, ['page','article','menu','footer'], true) || $key === '' || strlen($key) > 190
        || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
        throw new InvalidArgumentException('Revision target is invalid.');
    }
    return hash('sha256', $type . "\0" . $key);
}

function cms_content_revisions_with_lock(string $type, string $key, callable $callback): mixed
{
    $directory = cms_content_revisions_directory();
    $hash = cms_content_revisions_key($type, $key);
    $path = $directory . DIRECTORY_SEPARATOR . $hash . '.json';
    $lockPath = $directory . DIRECTORY_SEPARATOR . $hash . '.lock';
    if (is_link($path) || is_link($lockPath)) throw new RuntimeException('Revision file path is unsafe.');
    $lock = @fopen($lockPath, 'c+b');
    if (!is_resource($lock)) throw new RuntimeException('Revision lock could not be opened.');
    @chmod($lockPath, 0600);
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Revision lock could not be acquired.');
        $entries = [];
        if (is_file($path)) {
            $raw = file_get_contents($path);
            if (!is_string($raw) || strlen($raw) > 25165824) throw new RuntimeException('Revision history file is invalid.');
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || !array_is_list($decoded)) throw new RuntimeException('Revision history structure is invalid.');
            $entries = $decoded;
        }
        return $callback($path, $entries);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_content_revisions_write(string $path, array $entries): void
{
    $json = json_encode(array_slice($entries, -4), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($json) > 25165824) throw new RuntimeException('Revision history exceeds its storage limit.');
    $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
    $handle = @fopen($temporary, 'xb');
    if (!is_resource($handle)) throw new RuntimeException('Revision temporary file could not be created.');
    try {
        @chmod($temporary, 0600);
        $written = 0;
        while ($written < strlen($json)) {
            $count = fwrite($handle, substr($json, $written));
            if (!is_int($count) || $count < 1) throw new RuntimeException('Revision history could not be written.');
            $written += $count;
        }
        if (!fflush($handle)) throw new RuntimeException('Revision history could not be flushed.');
    } finally {
        fclose($handle);
    }
    if (!@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('Revision history could not be committed.');
    }
    @chmod($path, 0600);
}

/** Store the state that existed immediately before a successful save. */
function cms_content_revisions_push(string $type, string $key, array $snapshot): bool
{
    try {
        cms_content_revisions_with_lock($type, $key, static function (string $path, array $entries) use ($snapshot): void {
            $entries[] = [
                'revision_id' => bin2hex(random_bytes(12)),
                'created_at' => date(DATE_ATOM),
                'snapshot' => $snapshot,
            ];
            cms_content_revisions_write($path, array_slice($entries, -4));
        });
        return true;
    } catch (Throwable $exception) {
        error_log('CMS revision history write failed: ' . get_class($exception) . ': ' . $exception->getMessage());
        return false;
    }
}

function cms_content_revisions_list(string $type, string $key): array
{
    return cms_content_revisions_with_lock($type, $key, static function (string $path, array $entries): array {
        $result = [];
        foreach (array_reverse($entries) as $entry) {
            if (!is_array($entry) || !is_string($entry['revision_id'] ?? null)
                || !is_string($entry['created_at'] ?? null) || !is_array($entry['snapshot'] ?? null)) continue;
            $snapshot = $entry['snapshot'];
            $result[] = [
                'revision_id' => $entry['revision_id'],
                'created_at' => $entry['created_at'],
                'title' => is_string($snapshot['title'] ?? null) ? $snapshot['title']
                    : (is_string($snapshot['name'] ?? null) ? $snapshot['name'] : 'نسخه ذخیره‌شده'),
            ];
        }
        return $result;
    });
}

function cms_content_revisions_get(string $type, string $key, string $revisionId): ?array
{
    if (preg_match('/\A[a-f0-9]{24}\z/D', $revisionId) !== 1) throw new InvalidArgumentException('Revision identifier is invalid.');
    return cms_content_revisions_with_lock($type, $key, static function (string $path, array $entries) use ($revisionId): ?array {
        foreach ($entries as $entry) {
            if (is_array($entry) && hash_equals((string) ($entry['revision_id'] ?? ''), $revisionId)
                && is_array($entry['snapshot'] ?? null)) return $entry['snapshot'];
        }
        return null;
    });
}
