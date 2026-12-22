<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2) . '/theme/sections';
$catalogPath = $root . '/library.json';
$htmlPath = $root . '/library.html';
$svgPath = $root . '/previews.svg';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Section library test failed: ' . $message);
    }
};
$catalog = json_decode((string) file_get_contents($catalogPath), true, 32, JSON_THROW_ON_ERROR);
$html = (string) file_get_contents($htmlPath);
$svg = (string) file_get_contents($svgPath);
$assert(is_array($catalog) && isset($catalog['sections']) && is_array($catalog['sections']), 'catalog JSON is readable');
$assert(count($catalog['sections']) === 44, 'catalog contains all 44 extracted sections');

preg_match_all('/<symbol id="([^"]+)"/i', $svg, $symbolMatches);
$symbolIds = $symbolMatches[1] ?? [];

$homeManifest = json_decode((string) file_get_contents(dirname($root) . '/sections/home.json'), true, 32, JSON_THROW_ON_ERROR);
$homeHtml = (string) file_get_contents(dirname($root) . '/home.html');
$assert(isset($homeManifest['sections']) && count($homeManifest['sections']) === 10, 'Home manifest lists its ten editable page sections');
foreach ($homeManifest['sections'] as $entry) {
    $id = $entry['id'] ?? '';
    $selector = $entry['source_selector'] ?? '';
    $assert(is_string($id) && str_contains($homeHtml, 'data-page-section-id="' . $id . '"'), 'Home manifest selector exists in approved Home HTML');
    $assert($selector === '[data-page-section-id="' . $id . '"]', 'Home manifest uses a stable, page-specific selector');
    $assert(($entry['preview'] ?? null) === 'previews.svg#' . $id, 'Home manifest maps to its dedicated SVG preview');
    $assert(in_array($id, $symbolIds, true), 'Home section preview symbol exists');
}

preg_match_all('/<template data-section-template="([^"]+)">([\\s\\S]*?)<\\/template>/i', $html, $templateMatches, PREG_SET_ORDER);
$templateIds = array_column($templateMatches, 1);
$assert(count($templateMatches) === 44, 'HTML source contains 44 inert templates');
$assert(count($symbolIds) === 54, 'SVG sprite contains 44 library and 10 Home symbols');
$assert(count(array_unique($templateIds)) === 44, 'template identifiers are unique');
$assert(count(array_unique($symbolIds)) === 54, 'SVG symbol identifiers are unique');

$byTemplate = [];
foreach ($templateMatches as $match) {
    $byTemplate[$match[1]] = $match[2];
    $assert(str_contains($match[2], 'data-section-id="' . $match[1] . '"'), 'template and section stable identifiers match');
    $assert(preg_match('/<script\\b|<iframe\\b|\\son[a-z]+\\s*=/i', $match[2]) !== 1, 'source template contains no script, iframe or inline event handler');
}
foreach ($catalog['sections'] as $entry) {
    $id = $entry['id'] ?? '';
    $assert(is_string($id) && isset($byTemplate[$id]), 'catalog entry maps to an HTML template');
    $assert(in_array($id, $symbolIds, true), 'catalog entry maps to an SVG preview');
    $assert(($entry['source_file'] ?? null) === 'library.html', 'catalog points to extracted HTML source');
    $assert(($entry['preview'] ?? null) === 'previews.svg#' . $id, 'catalog points to its matching SVG symbol');
}

echo "OK: section library — 44 templates, 54 previews, 10 Home sections\n";
