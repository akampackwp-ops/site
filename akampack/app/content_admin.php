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
