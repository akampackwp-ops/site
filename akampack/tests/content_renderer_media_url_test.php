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
        fwrite(STDERR, sprintf("Unexpected validation result for %s: expected %s, got %s\\n", $url, $expected ? 'valid' : 'invalid', $actual ? 'valid' : 'invalid'));
        exit(1);
    }
}

if (class_exists(DOMDocument::class)) {
    $safeTrigger = cms_content_render_sanitize_html('<button type="button" data-video-src="/akampack/media/video.mp4">پخش ویدئو</button>');
    if (!str_contains($safeTrigger, 'data-video-src="/akampack/media/video.mp4"')) {
        fwrite(STDERR, "A valid local video trigger was removed by HTML sanitization.\\n");
        exit(1);
    }

    $unsafeTrigger = cms_content_render_sanitize_html('<button type="button" data-video-src="javascript:alert(1)">پخش ویدئو</button>');
    if (str_contains($unsafeTrigger, 'data-video-src=')) {
        fwrite(STDERR, "An unsafe video trigger survived HTML sanitization.\\n");
        exit(1);
    }

    $safePlayer = cms_content_render_sanitize_html(
        '<video controls preload="metadata" poster="/akampack/media/poster.jpg">'
        . '<source src="/akampack/media/video.mp4" type="video/mp4">'
        . '</video>'
    );
    if (!str_contains($safePlayer, '<video')
        || !str_contains($safePlayer, 'controls')
        || !str_contains($safePlayer, '<source')
        || !str_contains($safePlayer, 'src="/akampack/media/video.mp4"')
        || !str_contains($safePlayer, 'type="video/mp4"')) {
        fwrite(STDERR, "A safe video player and its supported source must survive sanitization.\\n");
        exit(1);
    }

    $unsafePlayer = cms_content_render_sanitize_html(
        '<video controls onerror="alert(1)">'
        . '<source src="javascript:alert(1)" type="video/mp4">'
        . '<source src="/akampack/media/video.mp4" type="application/javascript">'
        . '</video>'
    );
    if (str_contains($unsafePlayer, 'onerror=')
        || str_contains($unsafePlayer, 'javascript:')
        || str_contains($unsafePlayer, 'application/javascript')) {
        fwrite(STDERR, "Unsafe video attributes or source types survived sanitization.\\n");
        exit(1);
    }
}

echo "Content renderer media URL validation passed.\\n";
