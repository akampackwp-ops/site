<?php
declare(strict_types=1);

/**
 * Private, versioned JSON source storage for page and article content.
 *
 * The SQL row owns metadata and the current source hash. This service owns
 * only the Persian source document; translated bodies never enter this store.
 */

const CMS_CONTENT_JSON_MAX_BYTES = 5_242_880;
const CMS_CONTENT_JSON_FORMAT = 1;

function cms_content_json_id_is_valid(string $id): bool
{
    return preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $id) === 1;
}

function cms_content_json_type_is_valid(string $type): bool
{
    return in_array($type, ['page', 'article'], true);
}

/** Generate a lexicographically sortable, 128-bit ULID without extensions. */
function cms_content_json_new_id(?int $milliseconds = null): string
{
    $milliseconds ??= (int) floor(microtime(true) * 1000);
    if ($milliseconds < 0 || $milliseconds > 281474976710655) {
        throw new RuntimeException('Content identifier timestamp is out of range.');
    }

    $bytes = pack('Nn', ($milliseconds >> 16) & 0xffffffff, $milliseconds & 0xffff)
        . random_bytes(10);
    $bits = '00';
    for ($i = 0, $length = strlen($bytes); $i < $length; $i++) {
        $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
    }

    $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $id = '';
    for ($i = 0; $i < 26; $i++) {
        $id .= $alphabet[bindec(substr($bits, $i * 5, 5))];
    }
    return $id;
}

/** Reject objects, resources, invalid UTF-8 and unbounded nested structures. */
function cms_content_json_validate_value(mixed $value, int $depth = 0, int &$nodes = 0): bool
{
    if ($depth > 32 || ++$nodes > 100000) {
        return false;
    }
    if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
        return !is_float($value) || is_finite($value);
    }
    if (is_string($value)) {
        return preg_match('//u', $value) === 1 && strlen($value) <= CMS_CONTENT_JSON_MAX_BYTES;
    }
    if (!is_array($value)) {
        return false;
    }
    foreach ($value as $key => $child) {
        if ((!is_int($key) && (!is_string($key) || preg_match('//u', $key) !== 1))
            || !cms_content_json_validate_value($child, $depth + 1, $nodes)) {
            return false;
        }
    }
    return true;
}

/** Resolve only the fixed, type-specific path below the private json root. */
function cms_content_json_paths(string $type, string $id): array
{
    if (!cms_content_json_type_is_valid($type) || !cms_content_json_id_is_valid($id)) {
        throw new InvalidArgumentException('Content type or identifier is invalid.');
    }
    if (!defined('CMS_JSON_PATH') || !defined('CMS_PRIVATE_PATH')) {
        throw new RuntimeException('Private JSON storage is not configured.');
    }

    $root = realpath(CMS_JSON_PATH);
    $private = realpath(CMS_PRIVATE_PATH);
    if ($root === false || $private === false || is_link(CMS_PRIVATE_PATH)
        || is_link(CMS_JSON_PATH) || dirname($root) !== $private || !is_dir($root)) {
        throw new RuntimeException('Private JSON root is missing or unsafe.');
    }

    $folderName = $type === 'page' ? 'pages' : 'articles';
    $folder = $root . DIRECTORY_SEPARATOR . $folderName;
    $revisionFolder = $folder . DIRECTORY_SEPARATOR . 'revisions';
    $lockFolder = $root . DIRECTORY_SEPARATOR . 'locks';
    foreach ([$folder, $revisionFolder, $lockFolder] as $directory) {
        if (is_link($directory)) {
            throw new RuntimeException('A JSON storage directory cannot be a symbolic link.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('A private JSON storage directory could not be created.');
        }
        clearstatcache(true, $directory);
        $info = @lstat($directory);
        $resolved = realpath($directory);
        if (!is_array($info) || (($info['mode'] & 0170000) !== 0040000)
            || $resolved === false || dirname($resolved) !== realpath(dirname($directory))
            || is_link($directory) || !is_readable($directory) || !is_writable($directory)) {
            throw new RuntimeException('A JSON storage directory failed its path or permission check.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($directory, 0700)) {
            throw new RuntimeException('Private JSON directory permissions could not be secured.');
        }
    }

    $base = $folder . DIRECTORY_SEPARATOR . $id . '.json';
    $lock = $lockFolder . DIRECTORY_SEPARATOR . $id . '.lock';
    $revisionBase = $revisionFolder . DIRECTORY_SEPARATOR . $id;
    if (is_link($base) || is_link($lock) || is_link($revisionBase)) {
        throw new RuntimeException('A JSON content path cannot be a symbolic link.');
    }
    return [
        'current' => $base,
        'relative' => $folderName . '/' . $id . '.json',
        'lock' => $lock,
        'revisions' => $revisionBase,
        'revision_directory' => $revisionFolder,
    ];
}

/** Write a new file without following links, then flush and verify its handle. */
function cms_content_json_write_new(string $path, string $bytes): void
{
    if (file_exists($path) || is_link($path)) {
        throw new RuntimeException('A new private JSON file already exists.');
    }
    $handle = @fopen($path, 'x+b');
    if ($handle === false) {
        throw new RuntimeException('A private JSON file could not be created.');
    }
    $before = fstat($handle);
    $pathInfo = @lstat($path);
    try {
        if (!is_array($before) || !is_array($pathInfo)
            || (($before['mode'] & 0170000) !== 0100000)
            || (($pathInfo['mode'] & 0170000) !== 0100000)
            || $before['dev'] !== $pathInfo['dev'] || $before['ino'] !== $pathInfo['ino']
            || is_link($path)) {
            throw new RuntimeException('Private JSON file identity could not be verified.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($path, 0600)) {
            throw new RuntimeException('Private JSON file permissions could not be secured.');
        }
        $length = strlen($bytes);
        $written = 0;
        while ($written < $length) {
            $count = fwrite($handle, substr($bytes, $written));
            if (!is_int($count) || $count < 1) {
                throw new RuntimeException('Private JSON file write was incomplete.');
            }
            $written += $count;
        }
        if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
            throw new RuntimeException('Private JSON file could not be synchronized.');
        }
        $after = fstat($handle);
        if (!is_array($after) || (int) $after['size'] !== $length
            || $after['dev'] !== $before['dev'] || $after['ino'] !== $before['ino']) {
            throw new RuntimeException('Private JSON file size or identity verification failed.');
        }
    } catch (Throwable $exception) {
        fclose($handle);
        @unlink($path);
        throw $exception;
    }
    fclose($handle);
}

/** Open a private lock file only after checking that its handle matches a regular path. */
function cms_content_json_open_lock(string $path)
{
    clearstatcache(true, $path);
    if (is_link($path)) {
        throw new RuntimeException('Content source lock cannot be a symbolic link.');
    }
    $handle = @fopen($path, 'c+b');
    if ($handle === false) {
        throw new RuntimeException('Content source lock could not be opened.');
    }
    $handleInfo = fstat($handle);
    $pathInfo = @lstat($path);
    if (!is_array($handleInfo) || !is_array($pathInfo)
        || (($handleInfo['mode'] & 0170000) !== 0100000)
        || (($pathInfo['mode'] & 0170000) !== 0100000)
        || $handleInfo['dev'] !== $pathInfo['dev']
        || $handleInfo['ino'] !== $pathInfo['ino'] || is_link($path)) {
        fclose($handle);
        throw new RuntimeException('Content source lock identity is invalid.');
    }
    return $handle;
}

/** Read one source file through a checked handle and return bytes plus SHA-256. */
function cms_content_json_read_path(string $path): array
{
    clearstatcache(true, $path);
    if (is_link($path) || !is_file($path)) {
        throw new RuntimeException('The private JSON source is missing or unsafe.');
    }
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('The private JSON source could not be opened.');
    }
    try {
        $before = fstat($handle);
        $pathInfo = @lstat($path);
        if (!is_array($before) || !is_array($pathInfo)
            || (($before['mode'] & 0170000) !== 0100000)
            || $before['dev'] !== $pathInfo['dev'] || $before['ino'] !== $pathInfo['ino']
            || (int) $before['size'] < 1 || (int) $before['size'] > CMS_CONTENT_JSON_MAX_BYTES
            || is_link($path)) {
            throw new RuntimeException('The private JSON source failed its file checks.');
        }
        $bytes = stream_get_contents($handle, CMS_CONTENT_JSON_MAX_BYTES + 1);
        $after = fstat($handle);
        if (!is_string($bytes) || strlen($bytes) !== (int) $before['size']
            || !is_array($after) || $after['dev'] !== $before['dev']
            || $after['ino'] !== $before['ino'] || (int) $after['size'] !== (int) $before['size']) {
            throw new RuntimeException('The private JSON source changed while it was being read.');
        }
    } finally {
        fclose($handle);
    }
    return ['bytes' => $bytes, 'hash' => hash('sha256', $bytes)];
}

/**
 * Load current Persian source. The returned hash is the optimistic concurrency token.
 */
function cms_content_json_load(string $type, string $id): array
{
    $paths = cms_content_json_paths($type, $id);
    $lockHandle = cms_content_json_open_lock($paths['lock']);
    if (!flock($lockHandle, LOCK_SH | LOCK_NB)) {
        fclose($lockHandle);
        throw new RuntimeException('Content source is currently locked.');
    }
    try {
        $lockInfo = fstat($lockHandle);
        $lockPathInfo = @lstat($paths['lock']);
        if (!is_array($lockInfo) || !is_array($lockPathInfo)
            || (($lockInfo['mode'] & 0170000) !== 0100000)
            || $lockInfo['dev'] !== $lockPathInfo['dev']
            || $lockInfo['ino'] !== $lockPathInfo['ino'] || is_link($paths['lock'])) {
            throw new RuntimeException('Content source lock identity is invalid.');
        }
        $file = cms_content_json_read_path($paths['current']);
        $document = json_decode($file['bytes'], true, 32, JSON_THROW_ON_ERROR);
        cms_content_json_validate_document($document, $type, $id);
        return ['document' => $document, 'hash' => $file['hash'], 'relative_path' => $paths['relative']];
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}

/** Validate the persisted envelope and its source-language content tree. */
function cms_content_json_validate_document(mixed $document, string $type, string $id): void
{
    $timestamp = is_array($document) && is_string($document['updated_at'] ?? null)
        ? $document['updated_at']
        : '';
    $timestampHasExpectedShape = preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}\z/D', $timestamp) === 1;
    $updatedAt = $timestampHasExpectedShape
        ? DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:sP', $timestamp)
        : false;
    $dateErrors = DateTimeImmutable::getLastErrors();
    $updatedAtIsValid = $updatedAt instanceof DateTimeImmutable
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
        && $updatedAt->format('Y-m-d\\TH:i:sP') === $timestamp;
    if (!is_array($document) || array_is_list($document)
        || ($document['format'] ?? null) !== CMS_CONTENT_JSON_FORMAT
        || ($document['content_id'] ?? null) !== $id
        || ($document['content_type'] ?? null) !== $type
        || ($document['source_locale'] ?? null) !== 'fa-IR'
        || !is_int($document['revision'] ?? null) || $document['revision'] < 1
        || !$updatedAtIsValid
        || !is_array($document['content'] ?? null) || array_is_list($document['content'])) {
        throw new RuntimeException('The private JSON document envelope is invalid.');
    }
    $nodes = 0;
    if (!cms_content_json_validate_value($document['content'], 0, $nodes)) {
        throw new RuntimeException('The private JSON content tree is invalid or too large.');
    }
    if (array_key_exists('sections', $document['content']) && !is_array($document['content']['sections'])) {
        throw new RuntimeException('The page section collection must be an array.');
    }
    if (array_key_exists('sections', $document['content']) && !array_is_list($document['content']['sections'])) {
        throw new RuntimeException('The page section collection must be an ordered list.');
    }
}

/**
 * Save a new revision and atomically replace current source.
 * Pass null expectedHash only for creation; updates must supply the hash from load().
 */
function cms_content_json_save(
    string $type,
    string $id,
    array $content,
    ?string $expectedHash = null
): array {
    $paths = cms_content_json_paths($type, $id);
    if ($expectedHash !== null && preg_match('/\A[a-f0-9]{64}\z/D', $expectedHash) !== 1) {
        throw new InvalidArgumentException('The expected content hash is invalid.');
    }
    if ($content === [] || array_is_list($content)) {
        throw new InvalidArgumentException('Content must be a non-empty object-like array.');
    }
    $nodes = 0;
    if (!cms_content_json_validate_value($content, 0, $nodes)) {
        throw new InvalidArgumentException('Content contains unsupported or oversized values.');
    }
    if (array_key_exists('sections', $content) && (!is_array($content['sections']) || !array_is_list($content['sections']))) {
        throw new InvalidArgumentException('Sections must be an ordered list.');
    }

    $lockHandle = cms_content_json_open_lock($paths['lock']);
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fclose($lockHandle);
        throw new RuntimeException('Content source is currently locked by another writer.');
    }
    try {
        $lockInfo = fstat($lockHandle);
        $lockPathInfo = @lstat($paths['lock']);
        if (!is_array($lockInfo) || !is_array($lockPathInfo)
            || (($lockInfo['mode'] & 0170000) !== 0100000)
            || $lockInfo['dev'] !== $lockPathInfo['dev']
            || $lockInfo['ino'] !== $lockPathInfo['ino'] || is_link($paths['lock'])) {
            throw new RuntimeException('Content source lock identity is invalid.');
        }

        clearstatcache(true, $paths['current']);
        $exists = file_exists($paths['current']) || is_link($paths['current']);
        if ($exists) {
            if (is_link($paths['current']) || !is_file($paths['current']) || $expectedHash === null) {
                throw new RuntimeException('Content already exists; reload it before saving.');
            }
            $current = cms_content_json_read_path($paths['current']);
            if (!hash_equals($expectedHash, $current['hash'])) {
                throw new RuntimeException('Content changed since it was loaded; reload before saving.');
            }
            $oldDocument = json_decode($current['bytes'], true, 32, JSON_THROW_ON_ERROR);
            cms_content_json_validate_document($oldDocument, $type, $id);
            $revision = $oldDocument['revision'] + 1;
        } else {
            if ($expectedHash !== null) {
                throw new RuntimeException('Content source disappeared; refusing to recreate it.');
            }
            $current = null;
            $revision = 1;
        }

        $document = [
            'format' => CMS_CONTENT_JSON_FORMAT,
            'content_id' => $id,
            'content_type' => $type,
            'source_locale' => 'fa-IR',
            'revision' => $revision,
            'updated_at' => date(DATE_ATOM),
            'content' => $content,
        ];
        cms_content_json_validate_document($document, $type, $id);
        try {
            $bytes = json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Content could not be encoded as valid JSON.', 0, $exception);
        }
        if (strlen($bytes) > CMS_CONTENT_JSON_MAX_BYTES) {
            throw new RuntimeException('Content exceeds the maximum JSON document size.');
        }
        $hash = hash('sha256', $bytes);

        if (!is_dir($paths['revisions'])) {
            if (is_link($paths['revisions']) || !@mkdir($paths['revisions'], 0700)) {
                throw new RuntimeException('The private revision directory could not be created.');
            }
        }
        clearstatcache(true, $paths['revisions']);
        $revisionInfo = @lstat($paths['revisions']);
        $revisionRealPath = realpath($paths['revisions']);
        $revisionParent = realpath($paths['revision_directory']);
        if (!is_array($revisionInfo) || (($revisionInfo['mode'] & 0170000) !== 0040000)
            || $revisionRealPath === false || $revisionParent === false
            || dirname($revisionRealPath) !== $revisionParent || is_link($paths['revisions'])
            || !is_readable($paths['revisions']) || !is_writable($paths['revisions'])) {
            throw new RuntimeException('The private revision directory failed its path or permission check.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($paths['revisions'], 0700)) {
            throw new RuntimeException('Private revision directory permissions could not be secured.');
        }
        $revisionPath = $paths['revisions'] . DIRECTORY_SEPARATOR . sprintf('%010d-%s.json', $revision, $hash);
        if (!file_exists($revisionPath) && !is_link($revisionPath)) {
            cms_content_json_write_new($revisionPath, $bytes);
        } else {
            throw new RuntimeException('The immutable content revision already exists.');
        }

        try {
            $temporary = $paths['current'] . '.tmp-' . bin2hex(random_bytes(12));
            cms_content_json_write_new($temporary, $bytes);
            if (is_link($paths['current'])) {
                @unlink($temporary);
                throw new RuntimeException('The current content path became a symbolic link.');
            }
            if (!@rename($temporary, $paths['current'])) {
                @unlink($temporary);
                throw new RuntimeException('Atomic replacement of the current content file failed.');
            }
            clearstatcache(true, $paths['current']);
            $saved = cms_content_json_read_path($paths['current']);
            if (!hash_equals($hash, $saved['hash'])) {
                throw new RuntimeException('The saved content failed its post-write hash check.');
            }
        } catch (Throwable $exception) {
            // Keep the immutable revision only if it became the current source.
            // Otherwise it is an orphan and would pollute the revision history.
            clearstatcache(true, $paths['current']);
            $currentIsNew = false;
            if (!is_link($paths['current']) && is_file($paths['current'])) {
                try {
                    $afterFailure = cms_content_json_read_path($paths['current']);
                    $currentIsNew = hash_equals($hash, $afterFailure['hash']);
                } catch (Throwable) {
                    // An unreadable current source is not safe evidence to delete a revision.
                }
            }
            if (!$currentIsNew) {
                @unlink($revisionPath);
            }
            throw $exception;
        }
        return [
            'document' => $document,
            'hash' => $hash,
            'revision' => $revision,
            'relative_path' => $paths['relative'],
        ];
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}


/**
 * Permanently remove a content source and every immutable revision.
 * The caller must hold the content's exclusive lock and must have removed
 * the matching SQL row already.
 */
function cms_content_json_purge_locked(array $paths, string $type, string $id, string $expectedHash): void
{
    if (!cms_content_json_type_is_valid($type)
        || !cms_content_json_id_is_valid($id)
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $expectedHash) !== 1
        || !isset($paths['current'], $paths['revisions'], $paths['revision_directory'])) {
        throw new InvalidArgumentException('Content purge parameters are invalid.');
    }

    $currentExists = file_exists($paths['current']) || is_link($paths['current']);
    if (is_link($paths['current'])) {
        throw new RuntimeException('The current content source is unsafe; permanent cleanup was refused.');
    }
    if (!$currentExists && !file_exists($paths['revisions']) && !is_link($paths['revisions'])) {
        return;
    }
    $document = null;
    if ($currentExists) {
        $current = cms_content_json_read_path($paths['current']);
        if (!hash_equals($expectedHash, $current['hash'])) {
            throw new RuntimeException('Content source changed; permanent cleanup was refused.');
        }
        $document = json_decode($current['bytes'], true, 32, JSON_THROW_ON_ERROR);
        cms_content_json_validate_document($document, $type, $id);
    }

    $revisionDirectory = $paths['revisions'];
    if (is_link($revisionDirectory) || !is_dir($revisionDirectory)) {
        throw new RuntimeException('Content revision directory is missing or unsafe.');
    }
    $resolvedRevisionDirectory = realpath($revisionDirectory);
    $expectedParent = realpath($paths['revision_directory']);
    if ($resolvedRevisionDirectory === false || $expectedParent === false
        || dirname($resolvedRevisionDirectory) !== $expectedParent) {
        throw new RuntimeException('Content revision directory escaped its private root.');
    }

    $entries = scandir($revisionDirectory);
    if (!is_array($entries)) {
        throw new RuntimeException('Content revisions could not be enumerated.');
    }
    if (!$currentExists && count($entries) === 2) {
        if (!@rmdir($revisionDirectory)) {
            throw new RuntimeException('The empty content revision directory could not be removed.');
        }
        return;
    }
    $revisionFiles = [];
    $currentRevisionPath = null;
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if (preg_match('/\\A([0-9]{10})-([a-f0-9]{64})\\.json\\z/D', $entry, $matches) !== 1) {
            throw new RuntimeException('Unexpected file found in a content revision directory.');
        }
        $revisionPath = $revisionDirectory . DIRECTORY_SEPARATOR . $entry;
        if (is_link($revisionPath) || !is_file($revisionPath)) {
            throw new RuntimeException('A content revision is missing or unsafe.');
        }
        $revision = cms_content_json_read_path($revisionPath);
        if (!hash_equals($matches[2], $revision['hash'])) {
            throw new RuntimeException('A content revision hash does not match its filename.');
        }
        $revisionDocument = json_decode($revision['bytes'], true, 32, JSON_THROW_ON_ERROR);
        cms_content_json_validate_document($revisionDocument, $type, $id);
        if ($revisionDocument['revision'] !== (int) $matches[1]) {
            throw new RuntimeException('A content revision number does not match its filename.');
        }
        if (hash_equals($expectedHash, $revision['hash'])) {
            if ($document !== null && $revisionDocument['revision'] !== $document['revision']) {
                throw new RuntimeException('The current revision number does not match its source.');
            }
            if ($currentRevisionPath !== null) {
                throw new RuntimeException('Multiple immutable revisions match the current source hash.');
            }
            $currentRevisionPath = $revisionPath;
            $document ??= $revisionDocument;
        }
        $revisionFiles[] = $revisionPath;
    }
    if ($currentRevisionPath === null || $document === null || $revisionFiles === []) {
        throw new RuntimeException('The current immutable content revision could not be verified.');
    }

    // Retain the current immutable revision until the mutable source is gone.
    // If source removal fails, or a retry is needed, the hash-bound revision
    // remains sufficient to resume cleanup safely.
    foreach ($revisionFiles as $revisionPath) {
        if ($revisionPath !== $currentRevisionPath && !@unlink($revisionPath)) {
            throw new RuntimeException('A private content revision could not be removed.');
        }
    }
    if ($currentExists && !@unlink($paths['current'])) {
        throw new RuntimeException('The current private content source could not be removed.');
    }
    if (!@unlink($currentRevisionPath)) {
        throw new RuntimeException('The current immutable content revision could not be removed.');
    }
    if (!@rmdir($revisionDirectory)) {
        throw new RuntimeException('The empty content revision directory could not be removed.');
    }
}


/**
 * Remove a just-created source after its SQL transaction failed.
 * This is intentionally hash-bound and refuses to remove a changed document.
 */
function cms_content_json_discard_created(string $type, string $id, string $expectedHash): void
{
    if (preg_match('/\A[a-f0-9]{64}\z/D', $expectedHash) !== 1) {
        throw new InvalidArgumentException('The cleanup hash is invalid.');
    }
    $paths = cms_content_json_paths($type, $id);
    $lockHandle = cms_content_json_open_lock($paths['lock']);
    if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fclose($lockHandle);
        throw new RuntimeException('Content cleanup is blocked by another operation.');
    }

    try {
        $lockInfo = fstat($lockHandle);
        $lockPathInfo = @lstat($paths['lock']);
        if (!is_array($lockInfo) || !is_array($lockPathInfo)
            || (($lockInfo['mode'] & 0170000) !== 0100000)
            || $lockInfo['dev'] !== $lockPathInfo['dev']
            || $lockInfo['ino'] !== $lockPathInfo['ino'] || is_link($paths['lock'])) {
            throw new RuntimeException('Content cleanup lock identity is invalid.');
        }

        $current = cms_content_json_read_path($paths['current']);
        if (!hash_equals($expectedHash, $current['hash'])) {
            throw new RuntimeException('Content changed after creation; cleanup was refused.');
        }
        $document = json_decode($current['bytes'], true, 32, JSON_THROW_ON_ERROR);
        cms_content_json_validate_document($document, $type, $id);
        $revisionPath = $paths['revisions'] . DIRECTORY_SEPARATOR
            . sprintf('%010d-%s.json', $document['revision'], $expectedHash);
        if (is_link($revisionPath) || !is_file($revisionPath)) {
            throw new RuntimeException('Created content revision is missing or unsafe; cleanup was refused.');
        }
        $revision = cms_content_json_read_path($revisionPath);
        if (!hash_equals($expectedHash, $revision['hash'])) {
            throw new RuntimeException('Created content revision hash does not match; cleanup was refused.');
        }
        if (!@unlink($paths['current'])) {
            throw new RuntimeException('Created current content source could not be removed.');
        }
        if (!@unlink($revisionPath)) {
            throw new RuntimeException('Created content revision could not be safely removed.');
        }
        if (is_dir($paths['revisions'])) {
            $remaining = array_diff(scandir($paths['revisions']) ?: [], ['.', '..']);
            if ($remaining === [] && !@rmdir($paths['revisions'])) {
                throw new RuntimeException('Empty content revision directory could not be removed.');
            }
        }
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}


/**
 * Remove immutable revision history while preserving the current source JSON.
 * Caller must hold the per-content exclusive lock and supply the SQL-owned hash.
 * Every file is validated before the first unlink, so unknown or corrupt files
 * stop the operation without partially deleting a content item's history.
 */
function cms_content_json_purge_history_locked(
    array $paths,
    string $type,
    string $id,
    string $expectedHash
): array {
    if (!cms_content_json_type_is_valid($type)
        || !cms_content_json_id_is_valid($id)
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $expectedHash) !== 1
        || !isset($paths['current'], $paths['revisions'], $paths['revision_directory'])) {
        throw new InvalidArgumentException('Content history cleanup parameters are invalid.');
    }

    $current = cms_content_json_read_path($paths['current']);
    if (!hash_equals($expectedHash, $current['hash'])) {
        throw new RuntimeException('Current content hash differs from SQL; history cleanup was refused.');
    }
    $document = json_decode($current['bytes'], true, 32, JSON_THROW_ON_ERROR);
    cms_content_json_validate_document($document, $type, $id);

    $directory = $paths['revisions'];
    if (is_link($directory) || !is_dir($directory)) {
        throw new RuntimeException('Content revision directory is missing or unsafe.');
    }
    $resolved = realpath($directory);
    $parent = realpath($paths['revision_directory']);
    if ($resolved === false || $parent === false || dirname($resolved) !== $parent) {
        throw new RuntimeException('Content revision directory escaped its private root.');
    }

    $entries = scandir($directory);
    if (!is_array($entries)) {
        throw new RuntimeException('Content revision history could not be enumerated.');
    }

    $files = [];
    $currentRevisionMatches = 0;
    $bytesTotal = 0;
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if (preg_match('/\\A([0-9]{10})-([a-f0-9]{64})\\.json\\z/D', $entry, $matches) !== 1) {
            throw new RuntimeException('Unknown entry in revision directory; cleanup stopped safely.');
        }
        $path = $directory . DIRECTORY_SEPARATOR . $entry;
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('Unsafe revision entry; cleanup stopped safely.');
        }
        $revision = cms_content_json_read_path($path);
        if (!hash_equals($matches[2], $revision['hash'])) {
            throw new RuntimeException('Revision hash mismatch; cleanup stopped safely.');
        }
        $revisionDocument = json_decode($revision['bytes'], true, 32, JSON_THROW_ON_ERROR);
        cms_content_json_validate_document($revisionDocument, $type, $id);
        if ($revisionDocument['revision'] !== (int) $matches[1]) {
            throw new RuntimeException('Revision number mismatch; cleanup stopped safely.');
        }
        if (hash_equals($expectedHash, $revision['hash'])) {
            if ($revisionDocument['revision'] !== $document['revision']) {
                throw new RuntimeException('Current revision metadata mismatch; cleanup stopped safely.');
            }
            $currentRevisionMatches++;
        }
        $files[] = $path;
        $bytesTotal += strlen($revision['bytes']);
    }

    if ($files !== [] && $currentRevisionMatches !== 1) {
        throw new RuntimeException('The immutable copy of the current revision is not uniquely verifiable.');
    }
    if ($files === [] && $document['revision'] > 1) {
        throw new RuntimeException('Revision history is unexpectedly missing; cleanup stopped safely.');
    }

    $deleted = 0;
    foreach ($files as $path) {
        if (!@unlink($path)) {
            throw new RuntimeException('A revision file could not be removed; rerun after inspection.');
        }
        $deleted++;
    }
    return ['deleted_files' => $deleted, 'deleted_bytes' => $bytesTotal];
}
