<?php
declare(strict_types=1);

$themeRoot = dirname(__DIR__, 2) . '/theme';
$catalogPath = $themeRoot . '/sections/library.json';
$sourcePath = $themeRoot . '/elem.html';
$homeManifestPath = $themeRoot . '/sections/home.json';
$homeHtmlPath = $themeRoot . '/home.html';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Section library test failed: ' . $message);
    }
};

$catalog = json_decode((string) file_get_contents($catalogPath), true, 32, JSON_THROW_ON_ERROR);
$sourceHtml = (string) file_get_contents($sourcePath);
$homeManifest = json_decode((string) file_get_contents($homeManifestPath), true, 32, JSON_THROW_ON_ERROR);
$homeHtml = (string) file_get_contents($homeHtmlPath);

$assert(is_array($catalog) && isset($catalog['sections']) && is_array($catalog['sections']), 'section catalog JSON is readable');
$assert(count($catalog['sections']) === 44, 'catalog contains all 44 extracted sections');

preg_match_all('/\\bclass=["\\']([^"\\']+)["\\']/i', $sourceHtml, $classMatches);
$classSets = array_map(
    static fn (string $value): array => preg_split('/\\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [],
    $classMatches[1] ?? []
);

$ids = [];
foreach ($catalog['sections'] as $index => $entry) {
    $id = $entry['id'] ?? null;
    $sourceClass = $entry['source_class'] ?? null;
    $assert(is_string($id) && preg_match('/\\Asection-[0-9]{2}\\z/D', $id) === 1, 'catalog entry has a stable section identifier');
    $assert(!isset($ids[$id]), 'catalog section identifiers are unique');
    $ids[$id] = true;
    $assert(($entry['source_file'] ?? null) === 'elem.html', 'catalog points to the existing elem.html source');
    $assert(($entry['source_index'] ?? null) === $index, 'catalog source indexes preserve section order');
    $assert(is_string($sourceClass) && trim($sourceClass) !== '', 'catalog entry has source classes');
    $tokens = preg_split('/\\s+/', trim((string) $sourceClass), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $assert(($entry['source_selector'] ?? null) === '.' . implode('.', $tokens), 'catalog selector is derived from the source classes');
    $found = false;
    foreach ($classSets as $classes) {
        if ($tokens !== [] && array_diff($tokens, $classes) === []) {
            $found = true;
            break;
        }
    }
    $assert($found, 'catalog source classes exist in elem.html');
    $assert(($entry['preview'] ?? null) === 'previews.svg#' . $id, 'catalog retains a stable preview reference for the future sprite');
}

$assert(is_array($homeManifest) && isset($homeManifest['sections']) && is_array($homeManifest['sections']), 'Home manifest JSON is readable');
$assert(count($homeManifest['sections']) === 10, 'Home manifest lists its ten editable page sections');
foreach ($homeManifest['sections'] as $entry) {
    $id = $entry['id'] ?? '';
    $selector = $entry['source_selector'] ?? '';
    $assert(is_string($id) && str_contains($homeHtml, 'data-page-section-id="' . $id . '"'), 'Home manifest selector exists in approved Home HTML');
    $assert($selector === '[data-page-section-id="' . $id . '"]', 'Home manifest uses a stable page-specific selector');
}

echo "OK: section catalog — 44 source mappings and 10 Home selectors; preview sprite remains a separate pending asset.\\n";
