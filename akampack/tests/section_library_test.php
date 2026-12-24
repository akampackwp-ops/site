<?php
declare(strict_types=1);

$themeRoot = dirname(__DIR__, 2) . '/theme';
$elementPath = $themeRoot . '/elem.html';
$homePath = $themeRoot . '/home.html';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException('Theme section regression test failed: ' . $message);
    }
};

$elements = (string) file_get_contents($elementPath);
$home = (string) file_get_contents($homePath);
preg_match_all('/<section\\b/i', $elements, $elementSections);
preg_match_all('/data-section-id="(section-[0-9]{2})"/', $elements, $elementIds);
preg_match_all('/<section\\b/i', $home, $homeSections);
preg_match_all('/data-page-section-id="([a-z0-9-]+)"/', $home, $homeIds);

$assert(count($elementSections[0]) === 44, 'element library retains all 44 authored sections');
$assert(count($elementIds[1]) === 44 && count(array_unique($elementIds[1])) === 44, 'element library section identifiers are present and unique');
$assert($elementIds[1] === array_map(static fn (int $number): string => sprintf('section-%02d', $number), range(1, 44)), 'element library section identifiers preserve document order');
$assert(count($homeSections[0]) === 10, 'Home retains its ten authored page sections');
$assert(count($homeIds[1]) === 10 && count(array_unique($homeIds[1])) === 10, 'Home page section identifiers are present and unique');
$assert($homeIds[1] === ['home-hero', 'home-features', 'home-products', 'home-process', 'home-markets', 'home-industries', 'home-about', 'home-events', 'home-brands', 'home-certificates'], 'Home section identifiers preserve the approved page order');

echo 'Theme section regression tests passed: 44 element sections and 10 Home sections.\\n';
