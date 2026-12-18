<?php
declare(strict_types=1);

/**
 * Sanitize the archived SEO report fragment before storage or rendering.
 * Returns null when a safe parse cannot be completed.
 */
function seo_report_sanitize_html(string $html): ?string
{
    if (!class_exists(DOMDocument::class) || strlen($html) > 2000000
        || strpos($html, 'id="gsc-report-data"') === false) {
        return null;
    }

    $previousLibxmlState = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<!doctype html><html><head><meta charset="UTF-8"></head><body><div id="seo-safe-root">' . $html . '</div></body></html>';
        if (!$document->loadHTML($wrapped, LIBXML_NONET | LIBXML_HTML_NODEFDTD)) {
            return null;
        }

        $xpath = new DOMXPath($document);
        $root = $xpath->query('//*[@id="seo-safe-root"]')->item(0);
        if (!$root instanceof DOMElement) {
            return null;
        }

        $allowedTags = ['div','section','span','small','strong','em','b','i','p','h1','h2','h3','h4','h5','h6','table','thead','tbody','tfoot','tr','th','td','ul','ol','li','br','hr','a'];
        $allowedAttributes = ['class','id','role','aria-label','aria-labelledby','dir','colspan','rowspan','scope'];
        $sanitizeNode = function (DOMNode $parent) use (&$sanitizeNode, $allowedTags, $allowedAttributes): void {
            for ($child = $parent->firstChild; $child !== null;) {
                $next = $child->nextSibling;
                if ($child instanceof DOMElement) {
                    $tag = strtolower($child->tagName);
                    if (!in_array($tag, $allowedTags, true)) {
                        $parent->removeChild($child);
                        $child = $next;
                        continue;
                    }
                    foreach (iterator_to_array($child->attributes) as $attribute) {
                        $name = strtolower($attribute->name);
                        if (!in_array($name, $allowedAttributes, true)) {
                            $child->removeAttributeNode($attribute);
                        } elseif ($name === 'id' && !preg_match('/^[a-zA-Z][a-zA-Z0-9_:\\-.]*$/', $attribute->value)) {
                            $child->removeAttribute($attribute->name);
                        } elseif ($name === 'class' && !preg_match('/^[a-zA-Z0-9 _-]*$/', $attribute->value)) {
                            $child->removeAttribute($attribute->name);
                        } elseif ($name === 'dir' && !in_array(strtolower($attribute->value), ['ltr','rtl','auto'], true)) {
                            $child->removeAttribute($attribute->name);
                        } elseif (in_array($name, ['colspan','rowspan'], true)
                            && (!ctype_digit($attribute->value) || (int)$attribute->value < 1 || (int)$attribute->value > 100)) {
                            $child->removeAttribute($attribute->name);
                        }
                    }
                    $sanitizeNode($child);
                } elseif ($child instanceof DOMComment || !($child instanceof DOMText)) {
                    $parent->removeChild($child);
                }
                $child = $next;
            }
        };

        $sanitizeNode($root);
        $safeHtml = '';
        foreach ($root->childNodes as $child) {
            $safeHtml .= $document->saveHTML($child);
        }
        return strpos($safeHtml, 'id="gsc-report-data"') !== false ? $safeHtml : null;
    } catch (Throwable $e) {
        error_log('[SEO report HTML sanitizer] ' . $e->getMessage());
        return null;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previousLibxmlState);
    }
}
