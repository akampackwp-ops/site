<?php
declare(strict_types=1);

/**
 * Shared, server-side renderer for the allowlisted content section schema.
 * This function emits only content markup; the page shell owns document metadata
 * and asset loading. Never pass raw HTML from content JSON into this renderer.
 */
function cms_content_render_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cms_content_render_image_url_is_valid(string $url): bool
{
    if ($url === '' || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
        return false;
    }

    if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || preg_match('/%(?![0-9a-fA-F]{2})/', $path) === 1) {
            return false;
        }
        $decoded = $path;
        for ($decodePass = 0; $decodePass < 8; $decodePass++) {
            $nextDecoded = rawurldecode($decoded);
            if ($nextDecoded === $decoded) {
                break;
            }
            $decoded = $nextDecoded;
        }
        if (rawurldecode($decoded) !== $decoded
            || str_contains($decoded, '\\')
            || preg_match('/[\x00-\x20\x7f]/', $decoded) === 1
            || preg_match('//u', $decoded) !== 1) {
            return false;
        }
        foreach (explode('/', $decoded) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }
        return true;
    }

    try {
        $parts = parse_url($url);
    } catch (ValueError) {
        return false;
    }

    return is_array($parts)
        && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && isset($parts['host']) && $parts['host'] !== ''
        && !isset($parts['user']) && !isset($parts['pass'])
        && !str_contains((string) $parts['host'], '\\');
}

function cms_content_render_sections(array $content, int $maxOutputBytes = 33554432): string
{
    if ($maxOutputBytes < 0) {
        throw new InvalidArgumentException('Rendered content byte limit must not be negative.');
    }
    $sections = $content['sections'] ?? [];
    if (!is_array($sections) || !array_is_list($sections) || count($sections) > 50) {
        throw new InvalidArgumentException('Content sections must be an ordered list of at most fifty items.');
    }

    $allowedTypes = ['hero', 'text', 'image_text', 'cards'];
    $allowedPalettes = ['light', 'muted', 'dark'];
    $allowedKeys = ['type', 'eyebrow', 'heading', 'body', 'image_url', 'image_alt', 'image_caption', 'image_position', 'palette', 'items', 'columns'];
    $html = '';
    $hasPrimaryHeading = false;

    foreach ($sections as $index => $section) {
        if (!is_array($section) || array_is_list($section)
            || !isset($section['type']) || !is_string($section['type'])
            || !in_array($section['type'], $allowedTypes, true)
            || array_diff(array_keys($section), $allowedKeys) !== []) {
            throw new InvalidArgumentException('Unsupported content section structure.');
        }

        foreach (['eyebrow' => 120, 'heading' => 360, 'body' => 20000, 'image_url' => 2048, 'image_alt' => 500, 'image_caption' => 1000] as $field => $limit) {
            if (array_key_exists($field, $section)
                && (!is_string($section[$field]) || strlen($section[$field]) > $limit
                    || preg_match('//u', $section[$field]) !== 1)) {
                throw new InvalidArgumentException('Invalid content section text.');
            }
        }

        $type = $section['type'];
        if (isset($section['image_caption']) && $section['image_caption'] !== '' && ($type !== 'image_text' || empty($section['image_url']))) {
            throw new InvalidArgumentException('Image captions require an image-text section with an image URL.');
        }
        $palette = $section['palette'] ?? 'light';
        $position = $section['image_position'] ?? 'right';
        if (!is_string($palette) || !in_array($palette, $allowedPalettes, true)
            || !is_string($position) || !in_array($position, ['left', 'right'], true)) {
            throw new InvalidArgumentException('Unsupported section presentation option.');
        }

        if ($type !== 'cards' && array_key_exists('items', $section)) {
            throw new InvalidArgumentException('Card items are only supported by card sections.');
        }
        if ($type !== 'cards' && array_key_exists('columns', $section)) {
            throw new InvalidArgumentException('Card columns are only supported by card sections.');
        }
        if ($type === 'cards') {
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

        $eyebrow = (string) ($section['eyebrow'] ?? '');
        $heading = (string) ($section['heading'] ?? '');
        $body = (string) ($section['body'] ?? '');
        $classes = 'content-section content-section--' . $type . ' content-section--' . $palette;
        if ($type === 'image_text') {
            $classes .= ' content-section--image-' . $position;
        }
        if ($type === 'cards') {
            $classes .= ' content-section--columns-' . (int) ($section['columns'] ?? 3);
        }

        $html .= '<section class="' . $classes . '" data-section-type="' . $type . '">';
        $html .= '<div class="content-section__inner">';
        if ($type === 'image_text') {
            $image = (string) ($section['image_url'] ?? '');
            $imageAlt = array_key_exists('image_alt', $section)
                ? (string) $section['image_alt']
                : $heading;
            if ($image !== '') {
                if (!cms_content_render_image_url_is_valid($image)) {
                    throw new InvalidArgumentException('Section image must use a local path or HTTPS URL.');
                }
                $html .= '<figure class="content-section__media"><img src="'
                    . cms_content_render_escape($image) . '" alt="'
                     . cms_content_render_escape($imageAlt) . '" loading="lazy" decoding="async">';
                $caption = (string) ($section['image_caption'] ?? '');
                if ($caption !== '') {
                    $html .= '<figcaption class="content-section__caption">' . cms_content_render_escape($caption) . '</figcaption>';
                }
                $html .= '</figure>';
            }
        }
        $html .= '<div class="content-section__body">';
        if ($eyebrow !== '') {
            $html .= '<p class="content-section__eyebrow">' . cms_content_render_escape($eyebrow) . '</p>';
        }
        if ($heading !== '') {
            $tag = $hasPrimaryHeading ? 'h2' : 'h1';
            $hasPrimaryHeading = true;
            $html .= '<' . $tag . ' class="content-section__heading">' . cms_content_render_escape($heading) . '</' . $tag . '>';
        }
        if ($body !== '') {
            $html .= '<div class="content-section__copy">' . nl2br(cms_content_render_escape($body), false) . '</div>';
        }
        if ($type === 'cards') {
            $html .= '<div class="content-section__cards">';
            foreach ($section['items'] as $item) {
                $html .= '<article class="content-section__card"><h3>' . cms_content_render_escape($item['title']) . '</h3>';
                if ($item['body'] !== '') {
                    $html .= '<p>' . nl2br(cms_content_render_escape($item['body']), false) . '</p>';
                }
                $html .= '</article>';
            }
            $html .= '</div>';
        }
        $html .= '</div></div></section>';
        if (strlen($html) > $maxOutputBytes) {
            throw new LengthException('Rendered content exceeds the configured byte limit.');
        }
    }

    return $html;
}

/** Render a complete content body using the same section contract as public pages. */
function cms_content_render_document(array $content): string
{
    $title = isset($content['title']) && is_string($content['title']) ? $content['title'] : '';
    $sections = $content['sections'] ?? null;
    if (!is_array($sections) || $sections === []) {
        // Legacy source documents remain readable without interpreting arbitrary HTML.
        $legacyBody = $content['body'] ?? '';
        if (!is_string($legacyBody)) {
            throw new InvalidArgumentException('Legacy content body must be text.');
        }
        $sections = [[
            'type' => 'text',
            'heading' => $title,
            'body' => $legacyBody,
            'palette' => 'light',
        ]];
    }
    return cms_content_render_sections(['sections' => $sections]);
}
