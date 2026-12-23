<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/content_renderer.php';

$cases = [
    '/eraee/img/final.mp4' => true,
    '/akampack/media/video.mp4' => true,
    'https://cdn.example.com/video.mp4' => true,
    'javascript:alert(1)' => false,
    'data:video/mp4;base64,AAAA' => false,
    '//cdn.example.com/video.mp4' => false,
    '/eraee/../private/video.mp4' => false,
    '/eraee/%2e%2e/private/video.mp4' => false,
    '/eraee/%2f%2fevil/video.mp4' => false,
    '/eraee/%252f%252fevil/video.mp4' => false,
];

foreach ($cases as $url => $expected) {
    $actual = cms_content_render_image_url_is_valid($url);
    if ($actual !== $expected) {
        fwrite(STDERR, sprintf("Unexpected validation result for %s: expected %s, got %s\n", $url, $expected ? 'valid' : 'invalid', $actual ? 'valid' : 'invalid'));
        exit(1);
    }
}

echo "Content renderer media URL validation passed.\n";
