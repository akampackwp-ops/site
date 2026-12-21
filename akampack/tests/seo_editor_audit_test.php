<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../modules/seo/editor_audit.php');
if (!is_string($source)) {
    throw new RuntimeException('SEO editor audit source could not be read.');
}
$checks = [
    'UTF-8 keyword validation' => "preg_match('//u', \$keyword) !== 1",
    'Unicode character splitting' => "preg_split('//u', \$keyword, -1, PREG_SPLIT_NO_EMPTY)",
    'character-safe truncation' => "array_slice(\$keywordCharacters, 0, 255)",
    'normalized keyword persistence' => "'keyword' => \$keyword,",
    'legacy byte truncation removed' => !str_contains($source, "substr((string) \$report['keyword'], 0, 255)"),
];
foreach ($checks as $label => $needle) {
    $passed = is_bool($needle) ? $needle : str_contains($source, $needle);
    if (!$passed) {
        throw new RuntimeException('SEO editor audit regression: ' . $label);
    }
}
echo "SEO editor audit UTF-8 keyword checks passed.\n";
