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


if (class_exists(DOMDocument::class)) {
    $safeHtml = cms_content_render_sanitize_html('<button type="button" data-video-src="/eraee/img/final.mp4">پخش ویدئو</button>');
    if (!str_contains($safeHtml, 'data-video-src="/eraee/img/final.mp4"')) {
        fwrite(STDERR, "A valid local video source was removed by HTML sanitization.\n");
        exit(1);
    }

    $unsafeHtml = cms_content_render_sanitize_html('<button type="button" data-video-src="javascript:alert(1)">پخش ویدئو</button>');
    if (str_contains($unsafeHtml, 'data-video-src=')) {
        fwrite(STDERR, "An unsafe video source survived HTML sanitization.\n");
        exit(1);
    }

    $legacyVideoMarkup = cms_content_render_sanitize_html(
        '<button class="video-play" type="button" data-video-src="/eraee/img/final.mp4">پخش ویدئو</button>'
        . '<div class="lightbox video-popup"><video controls><source src="/eraee/img/old.mp4"></video></div>'
    );
    if (!str_contains($legacyVideoMarkup, 'class="video-play"')
        || !str_contains($legacyVideoMarkup, 'data-video-src="/eraee/img/final.mp4"')
        || str_contains($legacyVideoMarkup, '<video')
        || str_contains($legacyVideoMarkup, '<source')) {
        fwrite(STDERR, "Sanitized video triggers must survive while executable player markup is removed for safe client reconstruction.\\n");
        exit(1);
    }
}

echo "Content renderer media URL validation passed.\n";
