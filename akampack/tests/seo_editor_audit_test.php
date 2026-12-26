<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../seo/editor_audit.php');
$editorJs = file_get_contents(__DIR__ . '/../admin/assets/seo-audit.js');
$saveEndpoint = file_get_contents(__DIR__ . '/../admin/seo-audit-save.php');
if (!is_string($editorJs)) throw new RuntimeException('SEO editor JavaScript could not be read.');
if (!is_string($saveEndpoint)) throw new RuntimeException('SEO editor audit endpoint could not be read.');
if (!is_string($source)) {
    throw new RuntimeException('SEO editor audit source could not be read.');
}
$checks = [
    'UTF-8 keyword validation' => "preg_match('//u', \$keyword) !== 1",
    'Unicode character splitting' => "preg_split('//u', \$keyword, -1, PREG_SPLIT_NO_EMPTY)",
    'character-safe truncation' => "array_slice(\$keywordCharacters, 0, 255)",
    'normalized keyword persistence' => "'keyword' => \$keyword,",
    'audit endpoint loads metadata fingerprint dependency' => str_contains($saveEndpoint, "'/seo/package_service.php'"),
    'page audit accepts every page-only finding emitted by the editor' => str_contains($source, "'slug_alignment'") && str_contains($source, "'keyword_page_title_alignment'") && str_contains($source, "'keyword_seo_title_alignment'") && str_contains($source, "'keyword_meta_alignment'") && str_contains($source, "'featured_image_alt_alignment'") && str_contains($source, "'featured_image_alt_quality'") && str_contains($source, "'featured_image_alt_generic'") && str_contains($source, "'featured_image_alt_redundant'") && str_contains($source, "'featured_image_alt_stuffing'") && !str_contains($source, "'image_alt_missing'") ,
    'legacy byte truncation removed' => !str_contains($source, "substr((string) \$report['keyword'], 0, 255)"),
    'editor internal links compare normalized origin including scheme and effective port' => str_contains($editorJs, 'return linkUrl.origin===baseUrl.origin;') && !str_contains($editorJs, 'linkHost===siteHost'),
];
foreach ($checks as $label => $needle) {
    $passed = is_bool($needle) ? $needle : str_contains($source, $needle);
    if (!$passed) {
        throw new RuntimeException('SEO editor audit regression: ' . $label);
    }
}
echo "SEO editor audit UTF-8 keyword checks passed.\n";
