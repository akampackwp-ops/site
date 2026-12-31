<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/contact-submit.php');
if (!is_string($source)) {
    throw new RuntimeException('Unable to read contact form endpoint.');
}

$checks = [
    'regional locale tags are accepted' => strpos($source, "[a-z]{2,3}(?:-[a-z0-9]{2,8})*") !== false,
    'regional locale tags are reduced to their primary language for messages' => strpos($source, "explode('-', \$locale, 2)[0]") !== false,
    'Persian remains the fallback locale' => strpos($source, "\$locale = 'fa';") !== false,
    'Persian response messages exist' => strpos($source, "'fa' => [") !== false,
    'English response messages exist' => strpos($source, "'en' => [") !== false,
    'Arabic response messages exist' => strpos($source, "'ar' => [") !== false,
    'French response messages exist' => strpos($source, "'fr' => [") !== false,
    'Russian response messages exist' => strpos($source, "'ru' => [") !== false,
    'Turkish response messages exist' => strpos($source, "'tr' => [") !== false,
    'Chinese response messages exist' => strpos($source, "'zh' => [") !== false,
];

foreach ($checks as $label => $passed) {
    if (!$passed) {
        throw new RuntimeException('Contact form locale contract failed: ' . $label);
    }
}

echo 'Contact form locale source checks passed (' . count($checks) . " assertions).\\n";
