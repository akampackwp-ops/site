<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';

$source = [
    'title' => 'عنوان فارسی',
    'sections' => [
        [
            'type' => 'hero',
            'heading' => 'سرعنوان',
            'body' => 'متن اصلی',
            'palette' => 'dark',
        ],
        [
            'type' => 'image_text',
            'image_alt' => 'توضیح تصویر',
            'image_caption' => 'زیرنویس',
            'image_url' => '/media/example.webp',
        ],
    ],
];

$segments = cms_multilingual_collect_segments($source);
if (count($segments) !== 5) {
    throw new RuntimeException('Expected five user-facing translation segments.');
}
$ids = array_column($segments, 'id');
if (count(array_unique($ids)) !== count($ids)) {
    throw new RuntimeException('Translation segment identifiers must be unique.');
}
foreach ($segments as $segment) {
    if (!str_starts_with($segment['path'], '/')) {
        throw new RuntimeException('Every translation segment must have a JSON Pointer path.');
    }
}

$translated = $source;
cms_multilingual_pointer_set($translated, '/sections/0/heading', 'Translated heading');
cms_multilingual_pointer_set($translated, '/sections/1/image_alt', 'Translated image description');
if ($translated['sections'][0]['heading'] !== 'Translated heading'
    || $translated['sections'][1]['image_alt'] !== 'Translated image description'
    || $translated['sections'][0]['palette'] !== 'dark'
    || $translated['sections'][1]['image_url'] !== '/media/example.webp') {
    throw new RuntimeException('Translation replacement changed structure or non-text fields.');
}

$rejected = false;
try {
    cms_multilingual_pointer_set($translated, '/sections/0/palette', 'light');
} catch (InvalidArgumentException) {
    $rejected = true;
}
if (!$rejected) {
    throw new RuntimeException('Non-translatable structural fields must not be replaceable.');
}

echo "Multilingual translation tests passed.\n";
