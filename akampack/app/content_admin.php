<?php
declare(strict_types=1);

require_once __DIR__ . '/content_repository.php';
require_once __DIR__ . '/content_renderer.php';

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
    if (array_key_exists('sections', $document)
        && (!is_array($document['sections']) || !array_is_list($document['sections']))) {
        throw new InvalidArgumentException('Content sections must be an ordered JSON array.');
    }


    if (isset($document['sections'])) {
        if (!is_array($document['sections']) || !array_is_list($document['sections']) || count($document['sections']) > 50) {
            throw new InvalidArgumentException('Content sections must be an ordered list of at most 50 sections.');
        }
        $allowedSectionKeys = ['type', 'eyebrow', 'heading', 'body', 'image_url', 'image_alt', 'image_caption', 'image_position', 'palette', 'items', 'columns', 'html'];
        foreach ($document['sections'] as $section) {
            if (!is_array($section) || array_is_list($section) || !isset($section['type'])
                || !is_string($section['type']) || !in_array($section['type'], ['hero', 'text', 'image_text', 'cards', 'html'], true)
                || array_diff(array_keys($section), $allowedSectionKeys) !== []) {
                throw new InvalidArgumentException('Content section structure is not supported.');
            }
            if ($section['type'] === 'html') {
                if (!isset($section['html']) || !is_string($section['html']) || $section['html'] === ''
                    || strlen($section['html']) > 1048576 || preg_match('//u', $section['html']) !== 1) {
                    throw new InvalidArgumentException('HTML section source is missing, invalid or oversized.');
                }
                if (array_diff(array_keys($section), ['type', 'html']) !== []) {
                    throw new InvalidArgumentException('HTML sections cannot contain structured section fields.');
                }
                continue;
            }
            if (array_key_exists('html', $section)) {
                throw new InvalidArgumentException('HTML source is only supported by HTML sections.');
            }
            foreach (['eyebrow' => 120, 'heading' => 360, 'body' => 20000, 'image_url' => 2048, 'image_alt' => 500, 'image_caption' => 1000] as $field => $limit) {
                if (array_key_exists($field, $section) && (!is_string($section[$field])
                    || strlen($section[$field]) > $limit || preg_match('//u', $section[$field]) !== 1)) {
                    throw new InvalidArgumentException('Content section text is invalid or oversized.');
                }
            }
            if (isset($section['palette']) && (!is_string($section['palette']) || !in_array($section['palette'], ['light', 'muted', 'dark'], true))) {
                throw new InvalidArgumentException('Content section palette is not supported.');
            }
            if (isset($section['image_position']) && (!is_string($section['image_position']) || !in_array($section['image_position'], ['left', 'right'], true))) {
                throw new InvalidArgumentException('Content section image position is not supported.');
            }
            if (!empty($section['image_url'])) {
                $imageUrl = $section['image_url'];
                if (!is_string($imageUrl) || !cms_content_render_image_url_is_valid($imageUrl)) {
                    throw new InvalidArgumentException('Content image URL must be a local path or HTTPS URL.');
                }
            }
            if (isset($section['image_caption']) && $section['image_caption'] !== '' && ($section['type'] !== 'image_text' || empty($section['image_url']))) {
                throw new InvalidArgumentException('Image captions require an image-text section with an image URL.');
            }
            if ($section['type'] !== 'cards' && array_key_exists('items', $section)) {
                throw new InvalidArgumentException('Card items are only supported by card sections.');
            }
            if ($section['type'] !== 'cards' && array_key_exists('columns', $section)) {
                throw new InvalidArgumentException('Card columns are only supported by card sections.');
            }
            if ($section['type'] === 'cards') {
                if (isset($section['columns']) && (!is_int($section['columns']) || !in_array($section['columns'], [2, 3, 4], true))) {
                    throw new InvalidArgumentException('Card column count is not supported.');
                }
                $items = $section['items'] ?? null;
                if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 6) {
                    throw new InvalidArgumentException('Card sections require one to six ordered items.');
                }
                foreach ($items as $item) {
                    if (!is_array($item) || array_is_list($item) || array_diff(array_keys($item), ['title', 'body']) !== []
                        || !isset($item['title'], $item['body']) || !is_string($item['title']) || !is_string($item['body'])
                        || strlen($item['title']) > 240 || strlen($item['body']) > 3000
                        || preg_match('//u', $item['title']) !== 1 || preg_match('//u', $item['body']) !== 1) {
                        throw new InvalidArgumentException('Card item text is invalid or oversized.');
                    }
                }
            }
        }
    }

    return $document;
}


/**
 * Store a short-lived, allowlisted content-management notice in the authenticated
 * session. User input is never accepted as a notice code or display text.
 */
function cms_content_admin_flash_set(array &$session, string $code, ?int $now = null): void
{
    if (!in_array($code, ['created', 'updated', 'archived', 'restored', 'published', 'deleted', 'bulk_completed', 'bulk_partial'], true)) {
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
        || !in_array($notice['code'], ['created', 'updated', 'archived', 'restored', 'published'], true)
        || !is_int($notice['expires_at'])
        || $notice['expires_at'] <= ($now ?? time())) {
        return null;
    }
    return $notice['code'];
}
