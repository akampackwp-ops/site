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

function cms_content_render_html_has_root_element(string $source, string $tag): bool
{
    $tag = strtolower(trim($tag));
    if ($source === '' || strlen($source) > 1048576 || preg_match('//u', $source) !== 1
        || preg_match('/\\A[a-z][a-z0-9-]{0,31}\\z/D', $tag) !== 1
        || !class_exists(DOMDocument::class)) {
        return false;
    }

    $previousErrorMode = libxml_use_internal_errors(true);
    $document = new DOMDocument('1.0', 'UTF-8');
    try {
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="cms-html-root">' . $source . '</div>',
            LIBXML_NONET | LIBXML_HTML_NODEFDTD
        );
        if (!$loaded) return false;
        $root = null;
        foreach ($document->getElementsByTagName('div') as $element) {
            if ($element->getAttribute('id') === 'cms-html-root') {
                $root = $element;
                break;
            }
        }
        if (!($root instanceof DOMElement)) return false;
        foreach ($root->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            if (strtolower($child->tagName) === $tag) return true;
            if (strtolower($child->tagName) !== 'div'
                || $child->getAttribute('data-cms-builder') !== '1') continue;
            foreach ($child->childNodes as $wrappedChild) {
                if ($wrappedChild instanceof DOMElement && strtolower($wrappedChild->tagName) === $tag) return true;
            }
        }
        return false;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorMode);
    }
}

function cms_content_render_html_has_builder_marker(string $source): bool
{
    if ($source === '' || strlen($source) > 1048576 || preg_match('//u', $source) !== 1
        || !class_exists(DOMDocument::class)) {
        return false;
    }

    $previousErrorMode = libxml_use_internal_errors(true);
    $document = new DOMDocument('1.0', 'UTF-8');
    try {
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="cms-builder-detection-root">' . $source . '</div>',
            LIBXML_NONET | LIBXML_HTML_NODEFDTD
        );
        if (!$loaded) return false;
        $root = null;
        foreach ($document->getElementsByTagName('div') as $element) {
            if ($element->getAttribute('id') === 'cms-builder-detection-root') {
                $root = $element;
                break;
            }
        }
        if (!($root instanceof DOMElement)) return false;
        foreach ($document->getElementsByTagName('div') as $element) {
            if ($element->parentNode !== $root) continue;
            if ($element->hasAttribute('data-cms-builder')
                && $element->getAttribute('data-cms-builder') === '1') {
                return true;
            }
        }
        return false;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorMode);
    }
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
            // Encoded path separators can be normalized differently by proxies and servers.
            if (preg_match('/%(?:2f|5c)/i', $decoded) === 1) {
                return false;
            }
            $nextDecoded = rawurldecode($decoded);
            if ($nextDecoded === $decoded) {
                break;
            }
            $decoded = $nextDecoded;
        }
        if (rawurldecode($decoded) !== $decoded
            || str_contains($decoded, '\\')
            || preg_match('/[\x00-\x1f\x7f]/', $decoded) === 1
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

/** Keep only safe inline text color and image crop positioning declarations. */
function cms_content_render_safe_inline_style(mixed $value, bool $allowObjectPosition = false): string
{
    if (!is_string($value) || strlen($value) > 256 || preg_match('//u', $value) !== 1
        || str_contains($value, chr(92)) || preg_match('/[<>]|url\s*\(|expression\s*\(|javascript\s*:/i', $value) === 1) {
        return '';
    }
    $safe = [];
    foreach (explode(';', $value) as $declaration) {
        if (trim($declaration) === '') continue;
        if (preg_match('/\A\s*color\s*:\s*(#[a-f0-9]{3,4}(?:[a-f0-9]{2})?|[a-z]{1,20}|(?:rgb|rgba|hsl|hsla)\([0-9.% ,+\/-]+\))\s*\z/i', $declaration, $matches) === 1) {
            $safe['color'] = 'color:' . strtolower(trim($matches[1]));
            continue;
        }
        if ($allowObjectPosition
            && preg_match('/\A\s*object-position\s*:\s*(.*?)\s*\z/i', $declaration, $matches) === 1) {
            $parts = preg_split('/\s+/', strtolower(trim($matches[1]))) ?: [];
            $validPart = static fn(string $part): bool =>
                in_array($part, ['left', 'center', 'right', 'top', 'bottom'], true)
                || preg_match('/\A(?:100(?:\.0+)?|(?:\d|[1-9]\d)(?:\.\d+)?)%\z/', $part) === 1;
            if (count($parts) >= 1 && count($parts) <= 2
                && !in_array(false, array_map($validPart, $parts), true)) {
                $safe['object-position'] = 'object-position:' . implode(' ', $parts);
            }
        }
    }
    return implode(';', $safe);
}

/** Accept only local form targets or a validated mailto recipient; never external data sinks. */
function cms_content_render_form_action_is_valid(string $value): bool
{
    if ($value === '' || str_contains($value, chr(92)) || preg_match('/[\\x00-\\x20\\x7f]/', $value) === 1
        || str_starts_with($value, '//')) return false;
    if (preg_match('/\\Amailto:([^?\\s]+)\\z/i', $value, $matches) === 1) {
        return filter_var($matches[1], FILTER_VALIDATE_EMAIL) !== false;
    }
    return cms_content_render_image_url_is_valid($value)
        && !preg_match('/\\A[a-z][a-z0-9+.-]*:/i', $value);
}

function cms_content_render_sanitize_html(string $source, bool $preserveBuilderMarker = false): string
{
    // Normalize legacy footer shells before DOM parsing so old database values
    // are corrected on every render path that uses this sanitizer.
    if ($source !== '' && strlen($source) <= 1048576) {
        do {
            $previousSource = $source;
            $source = preg_replace(
                '~<footer\\s+class=(["\\x27])public-footer\\1\\s*>\\s*(<footer\\b[^>]*>.*?</footer>)\\s*</footer>~is',
                '$2',
                $source
            ) ?? $source;
        } while ($source !== $previousSource);
    }
    if ($source === '' || strlen($source) > 1048576 || preg_match('//u', $source) !== 1
        || !class_exists(DOMDocument::class)) {
        throw new InvalidArgumentException('HTML source is invalid, oversized or DOM support is unavailable.');
    }
    $previous = libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    try {
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8"><div id="cms-html-root">' . $source . '</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        if (!$loaded) {
            throw new InvalidArgumentException('HTML source could not be parsed.');
        }
        $root = null;
        foreach ($dom->getElementsByTagName('div') as $candidate) {
            if ($candidate->getAttribute('id') === 'cms-html-root') {
                $root = $candidate;
                break;
            }
        }
        if (!$root instanceof DOMElement) {
            throw new InvalidArgumentException('HTML root could not be found.');
        }
        // The legacy public-footer wrapper is not a real footer. Unwrap it
        // while sanitizing saved custom HTML so only the inner semantic footer remains.
        $legacyWrappers = [];
        foreach ($root->getElementsByTagName('footer') as $footerNode) {
            if (!$footerNode instanceof DOMElement) continue;
            $classes = preg_split('/\\s+/', trim($footerNode->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (!in_array('public-footer', $classes, true)) continue;
            foreach ($footerNode->childNodes as $child) {
                if ($child instanceof DOMElement && strtolower($child->tagName) === 'footer') {
                    $legacyWrappers[] = $footerNode;
                    break;
                }
            }
        }
        foreach ($legacyWrappers as $wrapper) {
            $parent = $wrapper->parentNode;
            if (!$parent) continue;
            while ($wrapper->firstChild) {
                $parent->insertBefore($wrapper->firstChild, $wrapper);
            }
            $parent->removeChild($wrapper);
        }
        $allowed = ['section','div','header','footer','main','article','aside','nav','link','style','button','video','source','svg','path','circle','rect','line','polyline','polygon','ellipse','g','defs','lineargradient','stop','clippath','h1','h2','h3','h4','h5','h6','p','span','strong','b','em','i','u','s','small','blockquote','ul','ol','li','dl','dt','dd','figure','figcaption','picture','img','a','details','summary','br','hr','table','thead','tbody','tfoot','tr','th','td','form','label','input','textarea','select','option'];
        $drop = ['script','iframe','object','embed','meta','base','template','math'];
        $walk = static function (DOMNode $parent) use (&$walk, $allowed, $drop, $root, $preserveBuilderMarker): void {
            for ($node = $parent->firstChild; $node !== null;) {
                $next = $node->nextSibling;
                if ($node instanceof DOMElement) {
                    $tag = strtolower($node->tagName);
                    if ($tag === 'source' && (!($node->parentNode instanceof DOMElement)
                        || strtolower($node->parentNode->tagName) !== 'video'
                        || !in_array(strtolower(trim($node->getAttribute('type'))), ['video/mp4', 'video/webm'], true))) {
                        $parent->removeChild($node);
                    } elseif (in_array($tag, $drop, true)) {
                        $parent->removeChild($node);
                    } elseif (!in_array($tag, $allowed, true)) {
                        $walk($node);
                        while ($node->firstChild) {
                            $parent->insertBefore($node->firstChild, $node);
                        }
                        $parent->removeChild($node);
                    } elseif ($tag === 'style') {
                        $css = preg_replace('~/\*.*?\*/~s', '', $node->textContent);
                        if (!is_string($css) || strlen($node->textContent) > 65536 || str_contains($css, '/*') || str_contains($css, chr(92))
                            || preg_match('~@import|url\\s*\\(|expression\\s*\\(|behavior\\s*:|-moz-binding|javascript\\s*:|data\\s*:~i', $css) === 1) {
                            throw new InvalidArgumentException('HTML section contains unsupported or unsafe CSS.');
                        }
                        $node->textContent = $css;
                        // A style element needs no HTML attributes; discard them
                        // rather than letting event-like attributes bypass the normal filter.
                        while ($node->attributes->length > 0) {
                            $node->removeAttributeNode($node->attributes->item(0));
                        }
                    } elseif ($tag === 'link') {
                        $href = trim($node->getAttribute('href'));
                        $rel = strtolower(trim($node->getAttribute('rel')));
                        if ($rel !== 'stylesheet' || !cms_content_render_image_url_is_valid($href)) {
                            $parent->removeChild($node);
                        } else {
                            // Keep only the stylesheet URL and its presentation media.
                            foreach (iterator_to_array($node->attributes) as $attribute) {
                                if (!in_array(strtolower($attribute->name), ['href', 'rel', 'media'], true)) {
                                    $node->removeAttribute($attribute->name);
                                }
                            }
                        }
                    } else {
                        $remove = [];
                        foreach ($node->attributes as $attribute) {
                            $name = strtolower($attribute->name);
                            $value = trim($attribute->value);
                            $keep = in_array($name, ['class','id','title','alt','width','height','loading','decoding','role','colspan','rowspan','scope','target','type','rel','rx','controls','autoplay','muted','loop','playsinline','preload','poster','viewbox','d','cx','cy','r','x','y','fill','stroke','stroke-width','stroke-linecap','stroke-linejoin','points','transform','xmlns','preserveaspectratio','fill-rule','clip-rule','offset','stop-color','stop-opacity','opacity','disabled','name','value','placeholder','autocomplete','required','rows','cols','minlength','maxlength','pattern','checked','readonly','multiple','selected','min','max','step','accept','size','inputmode','wrap','for','label','method','enctype','action','formaction'], true)
                                || str_starts_with($name, 'aria-')
                                || ($tag === 'details' && $name === 'open')
                                || ($name === 'data-page-section-id'
                                    && preg_match('/\\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}\\z/D', $value) === 1)
                                || (str_starts_with($name, 'data-')
                                    && !in_array($name, ['data-page-section-id', 'data-cms-builder'], true)
                                    && !str_starts_with($name, 'data-builder-'))
                                || ($preserveBuilderMarker && $name === 'data-cms-builder' && $tag === 'div'
                                    && $node->parentNode === $root && $value === '1');
                            if ($name === 'class') {
                                $classes = preg_split('/\\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                                $classes = array_values(array_filter(
                                    $classes,
                                    static fn (string $class): bool => !in_array($class, ['is-builder-selected', 'is-builder-drag-source'], true)
                                ));
                                if ($classes === []) {
                                    $keep = false;
                                } else {
                                    $node->setAttribute('class', implode(' ', $classes));
                                    $keep = true;
                                }
                            }
                            if ($name === 'data-video-src') {
                                // Video sources are consumed by the public interaction script.
                                // Accept only safe local-root paths or validated HTTPS URLs.
                                $keep = $keep && cms_content_render_image_url_is_valid($value);
                            }
                            if (in_array($name, ['action','formaction'], true)) {
                                $keep = cms_content_render_form_action_is_valid($value);
                            }
                            if ($name === 'method') {
                                $keep = in_array(strtolower($value), ['get', 'post'], true);
                            }
                            if ($name === 'enctype') {
                                $keep = in_array(strtolower($value), [
                                    'application/x-www-form-urlencoded', 'multipart/form-data', 'text/plain',
                                ], true);
                            }
                            if (in_array($name, ['href','src','poster'], true)) {
                                $safePath = $value !== '' && !str_contains($value, '\\')
                                    && !preg_match('/[\x00-\x20\x7f]/', $value)
                                    && !str_starts_with($value, '//')
                                    && !preg_match('/\A[a-z][a-z0-9+.-]*:/i', $value);
                                // Reuse the strict URL validator for HTTPS values: a scheme-only check
                                // would also accept credential-bearing or malformed authority components.
                                $safeHttps = cms_content_render_image_url_is_valid($value)
                                    && preg_match('~\Ahttps://~i', $value) === 1;
                                $safeFragment = $name === 'href' && preg_match('/\A#[A-Za-z0-9_.:-]+\z/', $value) === 1;
                                $safeMail = $name === 'href' && preg_match('/\A(?:mailto|tel):[^\s]+\z/i', $value) === 1;
                                $keep = $safePath || $safeHttps || $safeFragment || $safeMail;
                            }
                            // SVG paint attributes accept URL references. Permit only local
                            // fragment references (for example url(#gradient)), never remote
                            // resources or script/data schemes.
                            if (in_array($name, ['fill', 'stroke', 'stop-color'], true)) {
                                $safePaint = preg_match(
                                    '/\\A(?:none|currentColor|transparent|#[a-f0-9]{3,8}|[a-z]{1,20}|url\\(#[A-Za-z0-9_.:-]+\\))\\z/i',
                                    $value
                                ) === 1;
                                $keep = $keep && $safePaint;
                            }
                            if ($name === 'xmlns') {
                                $keep = $keep && $value === 'http://www.w3.org/2000/svg';
                            }
                            if ($name === 'style') {
                                $safeStyle = cms_content_render_safe_inline_style($value, $tag === 'img');
                                if ($safeStyle === '') {
                                    $keep = false;
                                } else {
                                    $node->setAttribute('style', $safeStyle);
                                    $keep = true;
                                }
                            }
                            if (!$keep || str_starts_with($name, 'on') || $name === 'srcset') {
                                $remove[] = $attribute->name;
                            }
                        }
                        foreach ($remove as $name) {
                            $node->removeAttribute($name);
                        }
                        if ($tag === 'a' && $node->hasAttribute('target')) {
                            $target = $node->getAttribute('target');
                            if (!in_array($target, ['_blank','_self','_parent','_top'], true)) {
                                $node->removeAttribute('target');
                            } elseif ($target === '_blank') {
                                $node->setAttribute('rel', 'noopener noreferrer');
                            }
                        }
                        // Legacy contact forms used mailto:, which only opens a mail app.
                        // Route them through the site's server-side contact handler instead.
                        if ($tag === 'form' && preg_match('/\\Amailto:[^?\\s]+\\z/i', $node->getAttribute('action')) === 1) {
                            $node->setAttribute('action', (defined('CMS_BASE_PATH') ? CMS_BASE_PATH : '') . '/contact-submit.php');
                            $node->setAttribute('method', 'post');
                            $node->setAttribute('enctype', 'multipart/form-data');
                        }
                        $walk($node);
                    }
                }
                $node = $next;
            }
        };
        $walk($root);
        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }
        return $output;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

function cms_content_render_html_add_section_id(string $source, string $sectionId): string
{
    if ($source === '' || preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}\z/D', $sectionId) !== 1
        || !class_exists(DOMDocument::class)) {
        return $source;
    }

    $previous = libxml_use_internal_errors(true);
    $document = new DOMDocument('1.0', 'UTF-8');
    try {
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><div id="cms-section-identity-root">' . $source . '</div>',
            LIBXML_NONET | LIBXML_HTML_NODEFDTD
        );
        if (!$loaded) return $source;
        $root = null;
        foreach ($document->getElementsByTagName('div') as $element) {
            if ($element->getAttribute('id') === 'cms-section-identity-root') {
                $root = $element;
                break;
            }
        }
        if (!$root instanceof DOMElement) return $source;

        $target = null;
        foreach ($root->childNodes as $child) {
            if (!$child instanceof DOMElement || in_array(strtolower($child->tagName), ['style', 'link', 'meta', 'title', 'script'], true)) {
                continue;
            }
            if (strtolower($child->tagName) === 'section') {
                $target = $child;
                break;
            }
            if ($target === null) $target = $child;
        }
        if (!$target instanceof DOMElement) return $source;
        $target->setAttribute('data-page-section-id', $sectionId);

        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= $document->saveHTML($child);
        }
        return $output;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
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

    $allowedTypes = ['hero', 'text', 'image_text', 'cards', 'html'];
    $allowedPalettes = ['light', 'muted', 'dark'];
    $allowedKeys = ['type', 'section_id', 'eyebrow', 'heading', 'body', 'image_url', 'image_alt', 'image_caption', 'video_url', 'video_poster', 'image_position', 'palette', 'items', 'columns', 'html'];
    $html = '';
    $hasPrimaryHeading = false;
    $seenSectionIds = [];

    foreach ($sections as $index => $section) {
        if (!is_array($section) || array_is_list($section)
            || !isset($section['type']) || !is_string($section['type'])
            || !in_array($section['type'], $allowedTypes, true)
            || array_diff(array_keys($section), $allowedKeys) !== []) {
            throw new InvalidArgumentException('Unsupported content section structure.');
        }

        $sectionId = $section['section_id'] ?? '';
        if (!is_string($sectionId) || ($sectionId !== '' && preg_match('/\\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,79}\\z/D', $sectionId) !== 1)
            || ($sectionId !== '' && isset($seenSectionIds[$sectionId]))) {
            throw new InvalidArgumentException('Content section identity is invalid or duplicated.');
        }
        if ($sectionId !== '') $seenSectionIds[$sectionId] = true;

        if ($section['type'] === 'html') {
            if (array_diff(array_keys($section), ['type', 'section_id', 'html']) !== [] || !isset($section['html'])
                || !is_string($section['html']) || $section['html'] === '' || strlen($section['html']) > 1048576
                || preg_match('//u', $section['html']) !== 1) {
                throw new InvalidArgumentException('Invalid HTML section source.');
            }
            $renderedHtml = cms_content_render_sanitize_html($section['html']);
            if ($sectionId !== '') $renderedHtml = cms_content_render_html_add_section_id($renderedHtml, $sectionId);
            $html .= $renderedHtml;
            if (strlen($html) > $maxOutputBytes) {
                throw new LengthException('Rendered content exceeds the configured byte limit.');
            }
            continue;
        }
        if (array_key_exists('html', $section)) {
            throw new InvalidArgumentException('HTML source is only supported by HTML sections.');
        }

        foreach (['eyebrow' => 120, 'heading' => 360, 'body' => 20000, 'image_url' => 2048, 'image_alt' => 500, 'image_caption' => 1000, 'video_url' => 2048, 'video_poster' => 2048] as $field => $limit) {
            if (array_key_exists($field, $section)
                && (!is_string($section[$field]) || strlen($section[$field]) > $limit
                    || preg_match('//u', $section[$field]) !== 1)) {
                throw new InvalidArgumentException('Invalid content section text.');
            }
        }

        $type = $section['type'];
        $video = (string) ($section['video_url'] ?? '');
        $poster = (string) ($section['video_poster'] ?? '');
        $image = (string) ($section['image_url'] ?? '');
        $caption = (string) ($section['image_caption'] ?? '');
        if (!in_array($type, ['hero', 'image_text'], true)
            && ($video !== '' || $poster !== '' || $image !== '' || $caption !== '')) {
            throw new InvalidArgumentException('Section media is only supported by hero and image-text sections.');
        }
        if ($poster !== '' && $video === '') {
            throw new InvalidArgumentException('A video poster requires a video URL.');
        }
        if ($video !== '' && $image !== '') {
            throw new InvalidArgumentException('A section cannot contain both image and video media.');
        }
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

        $html .= '<section class="' . $classes . '" data-section-type="' . $type . '"'
            . ($sectionId !== '' ? ' data-page-section-id="' . cms_content_render_escape($sectionId) . '"' : '') . '>';
        $html .= '<div class="content-section__inner">';
        if (in_array($type, ['hero', 'image_text'], true)) {
            $video = (string) ($section['video_url'] ?? '');
            $poster = (string) ($section['video_poster'] ?? '');
            $image = (string) ($section['image_url'] ?? '');
            $imageAlt = array_key_exists('image_alt', $section)
                ? (string) $section['image_alt']
                : $heading;
            if ($video !== '') {
                if (!cms_content_render_image_url_is_valid($video)
                    || ($poster !== '' && !cms_content_render_image_url_is_valid($poster))) {
                    throw new InvalidArgumentException('Section video or poster must use a local path or HTTPS URL.');
                }
                $html .= '<figure class="content-section__media"><video src="'
                    . cms_content_render_escape($video) . '"';
                if ($poster !== '') {
                    $html .= ' poster="' . cms_content_render_escape($poster) . '"';
                }
                $html .= ' controls playsinline preload="metadata"></video></figure>';
            } elseif ($image !== '') {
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
    $rendered = cms_content_render_sections(['sections' => $sections]);
    $templateAssets = $content['template_assets'] ?? null;
    if ($templateAssets !== null && $templateAssets !== 'akampack-home') {
        throw new InvalidArgumentException('Unsupported trusted content asset profile.');
    }
    if ($templateAssets === 'akampack-home') {
        $scriptUrl = function_exists('cms_asset_url')
            ? cms_asset_url('/assets/site.js')
            : (rtrim(defined('CMS_BASE_PATH') ? CMS_BASE_PATH : '', '/') . '/assets/site.js');
        $rendered .= '<script src="' . cms_content_render_escape($scriptUrl) . '" defer></script>';
    }
    return $rendered;
}
