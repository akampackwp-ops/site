<?php
declare(strict_types=1);

require_once __DIR__ . '/content_repository.php';

/**
 * Decode a bounded JSON object for the private content repository.
 * Object/list identity is checked before conversion to PHP arrays.
 */
function cms_content_admin_decode_source(mixed $source): array
{
    if (!is_string($source) || $source === '' || strlen($source) > 5242880
        || preg_match('//u', $source) !== 1) {
        throw new InvalidArgumentException('Content JSON source is missing, invalid or oversized.');
    }

    try {
        $decoded = json_decode($source, false, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new InvalidArgumentException('Content JSON syntax is invalid.', 0, $exception);
    }
    if (!$decoded instanceof stdClass || get_object_vars($decoded) === []) {
        throw new InvalidArgumentException('Content source root must be a non-empty JSON object.');
    }

    $convert = static function (mixed $value) use (&$convert): mixed {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            $result = [];
            foreach ($properties as $key => $child) {
                $result[$key] = $convert($child);
            }
            return $result;
        }
        if (is_array($value)) {
            return array_map($convert, $value);
        }
        return $value;
    };

    $document = $convert($decoded);
    if (!is_array($document) || $document === [] || array_is_list($document)) {
        throw new InvalidArgumentException('Content source object keys are not supported.');
    }
    $nodes = 0;
    if (!cms_content_json_validate_value($document, 0, $nodes)) {
        throw new InvalidArgumentException('Content JSON contains unsupported or oversized values.');
    }
    if (isset($document['sections'])
        && (!is_array($document['sections']) || !array_is_list($document['sections']))) {
        throw new InvalidArgumentException('Content sections must be an ordered JSON array.');
    }

    return $document;
}


/**
 * Store a short-lived, allowlisted content-management notice in the authenticated
 * session. User input is never accepted as a notice code or display text.
 */
function cms_content_admin_flash_set(array &$session, string $code, ?int $now = null): void
{
    if (!in_array($code, ['created', 'updated'], true)) {
        throw new InvalidArgumentException('Content notice code is not allowed.');
    }
    $session['cms_content_notice'] = [
        'code' => $code,
        'expires_at' => ($now ?? time()) + 120,
    ];
}

/**
 * Consume the one-time notice. Invalid, expired and malformed values are erased.
 */
function cms_content_admin_flash_take(array &$session, ?int $now = null): ?string
{
    $notice = $session['cms_content_notice'] ?? null;
    unset($session['cms_content_notice']);
    if (!is_array($notice)
        || !isset($notice['code'], $notice['expires_at'])
        || !is_string($notice['code'])
        || !in_array($notice['code'], ['created', 'updated'], true)
        || !is_int($notice['expires_at'])
        || $notice['expires_at'] <= ($now ?? time())) {
        return null;
    }
    return $notice['code'];
}
