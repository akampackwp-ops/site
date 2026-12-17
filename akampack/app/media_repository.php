<?php
declare(strict_types=1);

require_once __DIR__ . '/media_storage.php';

function cms_media_new_public_id(): string
{
    $milliseconds = (int) floor(microtime(true) * 1000);
    $bytes = pack('Nn', ($milliseconds >> 16) & 0xffffffff, $milliseconds & 0xffff) . random_bytes(10);
    $bits = '00';
    for ($i = 0; $i < strlen($bytes); $i++) {
        $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
    }
    $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    $id = '';
    for ($i = 0; $i < 26; $i++) {
        $id .= $alphabet[bindec(substr($bits, $i * 5, 5))];
    }
    return $id;
}

function cms_media_public_id_is_valid(string $id): bool
{
    return preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $id) === 1;
}

const CMS_MEDIA_ALT_MAX_BYTES = 500;

/** Validate accessible alternative text before storing it. */
function cms_media_alt_text_validate(mixed $value): string
{
    if (!is_string($value) || preg_match('//u', $value) !== 1
        || strlen($value) > CMS_MEDIA_ALT_MAX_BYTES
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
        throw new InvalidArgumentException('متن جایگزین تصویر معتبر نیست.');
    }
    return trim($value);
}

/** Store a verified upload and its metadata; compensate the file if SQL insert fails. */
function cms_media_repository_create(PDO $pdo, int $authorId, array $upload, string $altText = ''): array
{
    if ($authorId < 1 || $pdo->inTransaction()) {
        throw new InvalidArgumentException('شناسه کاربر یا وضعیت تراکنش معتبر نیست.');
    }
    $altText = cms_media_alt_text_validate($altText);
    $stored = cms_media_store_upload($upload);
    $publicId = cms_media_new_public_id();
    $commitAttempted = false;

    try {
        $pdo->beginTransaction();
        $statement = $pdo->prepare(
            'INSERT INTO media_items
                (public_id, stored_name, original_name, mime_type, file_size, width, height, alt_text, visibility, created_by)
             VALUES
                (:public_id, :stored_name, :original_name, :mime_type, :file_size, :width, :height, :alt_text, :visibility, :created_by)'
        );
        $statement->execute([
            'public_id' => $publicId,
            'stored_name' => $stored['stored_name'],
            'original_name' => $stored['original_name'],
            'mime_type' => $stored['mime_type'],
            'file_size' => $stored['file_size'],
            'width' => $stored['width'],
            'height' => $stored['height'],
            'alt_text' => $altText,
            'visibility' => 'public',
            'created_by' => $authorId,
        ]);
        $databaseId = (int) $pdo->lastInsertId();
        $commitAttempted = true;
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // A failed commit may have reached the server; preserve the file for reconciliation.
        if (!$commitAttempted) {
            try {
                cms_media_delete_stored_file($stored['stored_name']);
            } catch (Throwable $cleanupException) {
                error_log('Media upload compensation failed: ' . $cleanupException->getMessage());
            }
        }
        throw $exception;
    }

    return [
        'id' => $databaseId,
        'public_id' => $publicId,
        'original_name' => $stored['original_name'],
        'mime_type' => $stored['mime_type'],
        'file_size' => $stored['file_size'],
        'width' => $stored['width'],
        'height' => $stored['height'],
        'alt_text' => $altText,
        'created_by' => $authorId,
    ];
}

/** Fetch one media record using its public identifier. */
function cms_media_repository_find(PDO $pdo, string $publicId): ?array
{
    if (!cms_media_public_id_is_valid($publicId)) {
        return null;
    }
    $statement = $pdo->prepare(
        'SELECT id, public_id, stored_name, original_name, mime_type, file_size,
                width, height, alt_text, visibility, created_by, created_at
         FROM media_items WHERE public_id = :public_id LIMIT 1'
    );
    $statement->execute(['public_id' => $publicId]);
    $item = $statement->fetch();
    return is_array($item) ? $item : null;
}

/** Explicitly change whether an image may be delivered without an admin session. */
function cms_media_repository_update_visibility(PDO $pdo, string $publicId, mixed $visibility): bool
{
    if (!cms_media_public_id_is_valid($publicId)
        || !is_string($visibility)
        || !in_array($visibility, ['private', 'public'], true)) {
        throw new InvalidArgumentException('وضعیت انتشار رسانه معتبر نیست.');
    }
    $statement = $pdo->prepare(
        'UPDATE media_items SET visibility = :visibility WHERE public_id = :public_id'
    );
    $statement->execute(['visibility' => $visibility, 'public_id' => $publicId]);
    if ($statement->rowCount() > 0) {
        return true;
    }
    $exists = $pdo->prepare('SELECT 1 FROM media_items WHERE public_id = :public_id LIMIT 1');
    $exists->execute(['public_id' => $publicId]);
    return $exists->fetchColumn() !== false;
}

/** Validate bounded library filters before building a parameterized query. */
function cms_media_repository_filters(mixed $search, mixed $mimeType, mixed $visibility = ''): array
{
    if (!is_string($search) || !is_string($mimeType) || !is_string($visibility)
        || preg_match('//u', $search) !== 1
        || preg_match('/[\\x00-\\x1F\\x7F]/', $search) === 1
        || strlen($search) > 200
        || !in_array($mimeType, ['', 'image/jpeg', 'image/png', 'image/webp'], true)
        || !in_array($visibility, ['', 'private', 'public'], true)) {
        throw new InvalidArgumentException('فیلترهای کتابخانه رسانه معتبر نیستند.');
    }
    return ['search' => trim($search), 'mime_type' => $mimeType, 'visibility' => $visibility];
}

/** Build only fixed, allow-listed WHERE clauses for media search and MIME filtering. */
function cms_media_repository_where(array $filters): array
{
    $filters = cms_media_repository_filters($filters['search'] ?? '', $filters['mime_type'] ?? '', $filters['visibility'] ?? '');
    $conditions = [];
    $parameters = [];
    if ($filters['search'] !== '') {
        $conditions[] = '(original_name LIKE :search_name OR alt_text LIKE :search_alt)';
        $term = '%' . $filters['search'] . '%';
        $parameters['search_name'] = $term;
        $parameters['search_alt'] = $term;
    }
    if ($filters['mime_type'] !== '') {
        $conditions[] = 'mime_type = :mime_type';
        $parameters['mime_type'] = $filters['mime_type'];
    }
    if ($filters['visibility'] !== '') {
        $conditions[] = 'visibility = :visibility';
        $parameters['visibility'] = $filters['visibility'];
    }
    return [
        'sql' => $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions),
        'parameters' => $parameters,
        'filters' => $filters,
    ];
}

/** Count matching media records for accurate bounded pagination. */
function cms_media_repository_count(PDO $pdo, array $filters = []): int
{
    $where = cms_media_repository_where($filters);
    $statement = $pdo->prepare('SELECT COUNT(*) FROM media_items' . $where['sql']);
    $statement->execute($where['parameters']);
    return (int) $statement->fetchColumn();
}

/** List media newest first with bounded pagination and parameterized filters. */
function cms_media_repository_list(PDO $pdo, int $page = 1, int $perPage = 48, array $filters = []): array
{
    if ($page < 1 || $page > 100000 || $perPage < 1 || $perPage > 100) {
        throw new InvalidArgumentException('صفحه‌بندی کتابخانه رسانه معتبر نیست.');
    }
    $where = cms_media_repository_where($filters);
    $offset = ($page - 1) * $perPage;
    $statement = $pdo->prepare(
        'SELECT public_id, original_name, mime_type, file_size, width, height, alt_text, visibility, created_at
         FROM media_items' . $where['sql'] . ' ORDER BY id DESC LIMIT :limit OFFSET :offset'
    );
    foreach ($where['parameters'] as $name => $value) {
        $statement->bindValue(':' . $name, $value, PDO::PARAM_STR);
    }
    $statement->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll();
}

/** Update only the accessible text field; the stored file identity is immutable. */
function cms_media_repository_update_alt(PDO $pdo, string $publicId, string $altText): bool
{
    if (!cms_media_public_id_is_valid($publicId)) {
        throw new InvalidArgumentException('شناسه رسانه معتبر نیست.');
    }
    $altText = cms_media_alt_text_validate($altText);
    $statement = $pdo->prepare(
        'UPDATE media_items SET alt_text = :alt_text WHERE public_id = :public_id'
    );
    $statement->execute(['alt_text' => $altText, 'public_id' => $publicId]);
    return $statement->rowCount() === 1 || cms_media_repository_find($pdo, $publicId) !== null;
}

/** Remove metadata first; a failed physical unlink is logged for later cleanup. */
function cms_media_repository_delete(PDO $pdo, string $publicId): bool
{
    if ($pdo->inTransaction() || !cms_media_public_id_is_valid($publicId)) {
        throw new InvalidArgumentException('شناسه رسانه یا وضعیت تراکنش معتبر نیست.');
    }
    $item = cms_media_repository_find($pdo, $publicId);
    if ($item === null) {
        return false;
    }
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('DELETE FROM media_items WHERE public_id = :public_id');
        $statement->execute(['public_id' => $publicId]);
        if ($statement->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    try {
        if (!cms_media_delete_stored_file((string) $item['stored_name'])) {
            error_log('Media file cleanup failed for record ' . (int) $item['id']);
        }
    } catch (Throwable $exception) {
        error_log('Media file cleanup failed for record ' . (int) $item['id']);
    }
    return true;
}
