<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/content_renderer.php';

$rendererSource = file_get_contents(dirname(__DIR__) . '/app/content_renderer.php');
if (!is_string($rendererSource)) throw new RuntimeException('Content renderer source could not be read.');
$checks = 0;
$assert = static function (bool $ok, string $message) use (&$checks): void {
    $checks++;
    if (!$ok) {
        throw new RuntimeException('Content renderer test failed: ' . $message);
    }
};
$assert(str_contains($rendererSource, 'function cms_content_render_html_has_root_element('), 'renderer exposes safe top-level semantic element detection');
$assert(str_contains($rendererSource, 'LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD'),
    'HTML sanitizer disables network access while parsing untrusted markup');
$assert(str_contains($rendererSource, 'bool $preserveBuilderMarker = false')
    && str_contains($rendererSource, '$node->parentNode === $root && $value === \'1\''),
    'only an explicitly preserved top-level builder wrapper may retain its reserved marker');
if (class_exists(DOMDocument::class)) {
    $builderHtml = '<div data-cms-builder="1"><section><p>Menu</p></section></div>';
    $defaultClean = cms_content_render_sanitize_html($builderHtml);
    $sharedClean = cms_content_render_sanitize_html($builderHtml, true);
    $assert(!str_contains($defaultClean, 'data-cms-builder'), 'default HTML sanitization strips reserved builder markers');
    $assert(str_contains($sharedClean, '<div data-cms-builder="1">'), 'shared chrome sanitization preserves the trusted top-level builder wrapper');
    $stableSectionHtml = cms_content_render_sanitize_html('<section data-page-section-id="home-hero" class="hero"><h1>عنوان</h1></section>');
    $assert(str_contains($stableSectionHtml, 'data-page-section-id="home-hero"'), 'validated stable section identity survives public HTML sanitization');
    $invalidSectionIdentity = cms_content_render_sanitize_html('<section data-page-section-id="../escape" class="hero">عنوان</section>');
    $assert(!str_contains($invalidSectionIdentity, 'data-page-section-id'), 'unsafe section identity values are removed during HTML sanitization');
    $nestedMarkerClean = cms_content_render_sanitize_html('<div><section data-cms-builder="1">Nested</section></div>', true);
    $assert(!str_contains($nestedMarkerClean, 'data-cms-builder'), 'shared chrome sanitization still strips nested or non-wrapper builder markers');
    $nestedDivMarkerClean = cms_content_render_sanitize_html('<div><div data-cms-builder="1">Nested</div></div>', true);
    $assert(!str_contains($nestedDivMarkerClean, 'data-cms-builder'), 'shared chrome sanitization strips a builder marker from a nested div');
    $customFooter = cms_content_render_sanitize_html('<footer id="contact" class="site-footer contact is-builder-selected"><img src="img/logo.webp" alt=""><p>متن</p></footer>', true);
    $assert(str_starts_with($customFooter, '<footer id="contact" class="site-footer contact">'), 'footer sanitization preserves the semantic footer root and removes the transient selection class');
    $assert(str_contains($customFooter, 'src="img/logo.webp" alt=""'), 'footer sanitization preserves the exact relative image path and intentionally empty alt text');
    $assert(!str_contains($customFooter, 'is-builder-selected') && !str_contains($customFooter, 'is-builder-drag-source'), 'footer sanitization never persists transient builder selection classes');
    $assert(cms_content_render_html_has_root_element($customFooter, 'footer'), 'custom footer root detection recognizes a top-level footer element');
    $contactFormHtml = '<section class="message contact-root back-dark2" data-section-id="section-23"><div class="wrap"><div class="message-grid"><div class="message-photo"><img src="/media/per8.webp" alt="مدیر فروش آکام‌پک"></div><form class="contact-form" action="mailto:info@akampack.com" method="post" enctype="text/plain"><label>نام و نام خانوادگی <input type="text" name="نام و نام خانوادگی" autocomplete="name" required="" placeholder="نام شما"></label><label>شماره همراه <input name="شماره همراه" type="tel" autocomplete="tel" required="" placeholder="شماره تماس"></label><label>موضوع درخواست<select name="موضوع"><option>مشاوره و اطلاعات محصول</option><option>همکاری تجاری</option></select></label><label>ایمیل<input name="ایمیل" type="email" autocomplete="email" placeholder="ایمیل شما"></label><label class="wide">متن پیام <textarea name="متن پیام" rows="4" required="" placeholder="پیام شما..."></textarea></label><div class="submit"><button type="submit">ارسال درخواست <b>↗</b></button></div></form></div></div></section>';
    $cleanContactForm = cms_content_render_sanitize_html($contactFormHtml);
    foreach (['<form class="contact-form" action="/contact-submit.php" method="post" enctype="multipart/form-data">', '<label>نام و نام خانوادگی', 'name="نام و نام خانوادگی"', 'autocomplete="name"', 'placeholder="نام شما"', 'required', '<select name="موضوع">', '<option>مشاوره و اطلاعات محصول</option>', '<textarea name="متن پیام"', 'rows="4"', 'placeholder="پیام شما..."', '<button type="submit">'] as $formFragment) {
        $assert(str_contains($cleanContactForm, $formFragment), 'contact form sanitizer preserves authored form structure and attributes: ' . $formFragment);
    }
    $assert(!str_contains($cleanContactForm, 'is-builder-selected') && !str_contains($cleanContactForm, 'onclick='), 'contact form sanitizer still strips transient builder classes and executable event attributes');
    $safeTargets = cms_content_render_sanitize_html('<a href="https://example.test/blank" target="_blank">blank</a><a href="/self" target="_self">self</a><a href="/parent" target="_parent">parent</a><a href="/top" target="_top">top</a><a href="/bad" target="_evil">bad</a>');
    $assert(str_contains($safeTargets, 'target="_blank" rel="noopener noreferrer"') && str_contains($safeTargets, 'target="_self"') && str_contains($safeTargets, 'target="_parent"') && str_contains($safeTargets, 'target="_top"') && !str_contains($safeTargets, 'target="_evil"'), 'HTML sanitizer preserves the four safe link targets and protects blank links');
    $assert(str_contains($rendererSource, "contact-submit.php") && str_contains($rendererSource, "setAttribute('enctype', 'multipart/form-data')"), 'legacy mailto contact forms are routed to the server handler with a PHP-readable encoding');
    $assert(!cms_content_render_form_action_is_valid('javascript:alert(1)')
        && !cms_content_render_form_action_is_valid('https://external.example/collect')
        && !cms_content_render_form_action_is_valid('//external.example/collect')
        && cms_content_render_form_action_is_valid('mailto:info@akampack.com')
        && cms_content_render_form_action_is_valid('/contact/submit.php'),
        'form actions allow validated mailto and local paths while rejecting script and external data sinks');

    $assert(!cms_content_render_html_has_root_element('<div><footer>Nested</footer></div>', 'footer'), 'custom footer root detection rejects a nested footer element');

    $assert(cms_content_render_html_has_builder_marker('<div data-cms-builder="1"><section>Chrome</section></div>'), 'builder asset detection accepts an exact top-level builder wrapper');
    $assert(!cms_content_render_html_has_builder_marker('<div><div data-cms-builder="1">Nested</div></div>'), 'builder asset detection rejects nested marker attributes');
}
$throws = static function (callable $call, string $message) use ($assert): void {
    try { $call(); } catch (InvalidArgumentException) { $assert(true, $message); return; }
    $assert(false, $message);
};
$throwsLength = static function (callable $call, string $message) use ($assert): void {
    try { $call(); } catch (LengthException) { $assert(true, $message); return; }
    $assert(false, $message);
};

$rendered = cms_content_render_document(['title' => 'عنوان', 'sections' => [
    ['type' => 'hero', 'eyebrow' => 'معرفی', 'heading' => 'سلام', 'body' => "خط اول\nخط دوم", 'palette' => 'dark'],
    ['type' => 'image_text', 'heading' => 'تصویر', 'image_url' => '/media/a.webp', 'image_position' => 'left', 'palette' => 'muted'],
]]);
$assert(str_contains($rendered, 'content-section--hero content-section--dark'), 'hero palette is reflected in shared markup');
$assert(str_contains($rendered, '<h1 class="content-section__heading">سلام</h1>'), 'hero heading uses h1');
$assert(str_contains($rendered, 'content-section--image-left'), 'image position is reflected in shared markup');
$assert(str_contains($rendered, 'loading="lazy" decoding="async"'), 'section images are lazy decoded');

$stableStructuredSection = cms_content_render_sections(['sections' => [['type' => 'hero', 'section_id' => 'sec-home-hero', 'heading' => 'معرفی']]]);
$assert(str_contains($stableStructuredSection, 'data-page-section-id="sec-home-hero"'), 'structured page sections publish their persisted stable identity');
$stableCustomHtmlSection = cms_content_render_sections(['sections' => [[
    'type' => 'html',
    'section_id' => 'sec-custom-contact',
    'html' => '<div class="custom-contact"><section><h2>تماس</h2></section></div>',
]]]);
$assert(str_contains($stableCustomHtmlSection, 'data-page-section-id="sec-custom-contact"')
    && str_contains($stableCustomHtmlSection, 'class="custom-contact"'),
    'custom HTML sections publish their persisted identity on the stable root without replacing the custom markup');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'text', 'section_id' => '../invalid']]]), 'renderer rejects unsafe section identities');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'text', 'section_id' => 'same-id'], ['type' => 'text', 'section_id' => 'same-id']]]), 'renderer rejects duplicate section identities within one content document');

$heroImage = cms_content_render_sections(['sections' => [['type' => 'hero', 'heading' => 'معرفی', 'image_url' => '/media/hero.webp', 'image_alt' => 'تصویر معرفی']]]);
$assert(str_contains($heroImage, '<img src="/media/hero.webp" alt="تصویر معرفی"'), 'hero sections render their selected image');
$altRendered = cms_content_render_sections(['sections' => [['type' => 'image_text', 'heading' => 'عنوان', 'image_url' => '/media/a.webp', 'image_alt' => 'نمای نزدیک محصول']]]);
$assert(str_contains($altRendered, 'alt="نمای نزدیک محصول"'), 'renderer outputs the explicit image alternative text');
$emptyAltRendered = cms_content_render_sections(['sections' => [['type' => 'image_text', 'heading' => 'عنوان', 'image_url' => '/media/a.webp', 'image_alt' => '']]]);
$assert(str_contains($emptyAltRendered, 'alt=""'), 'renderer preserves intentionally empty alternative text for decorative images');
$legacyAltRendered = cms_content_render_sections(['sections' => [['type' => 'image_text', 'heading' => 'عنوان قدیمی', 'image_url' => '/media/a.webp']]]);
$assert(str_contains($legacyAltRendered, 'alt="عنوان قدیمی"'), 'legacy image sections fall back to their heading when alternative text is absent');
$escapedAltRendered = cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/a.webp', 'image_alt' => '" onerror="alert(1)']]]);
$assert(str_contains($escapedAltRendered, 'alt="&quot; onerror=&quot;alert(1)"'), 'image alternative text is escaped in the HTML attribute');
$captionRendered = cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/a.webp', 'image_caption' => 'نمای محصول']]]);
$assert(str_contains($captionRendered, '<figcaption class="content-section__caption">نمای محصول</figcaption>'), 'renderer emits a semantic figcaption when caption text is present');
$zeroCaptionRendered = cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/a.webp', 'image_caption' => '0']]]);
$assert(str_contains($zeroCaptionRendered, '<figcaption class="content-section__caption">0</figcaption>'), 'renderer preserves a numeric-looking non-empty caption');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_caption' => 'بدون تصویر']]]), 'renderer rejects captions without an image URL');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'text', 'image_url' => '/media/a.webp', 'image_caption' => 'زیرنویس']]]), 'renderer rejects captions on non-image sections');
$escapedCaption = cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/a.webp', 'image_caption' => '<script>alert(1)</script>']]]);
$assert(str_contains($escapedCaption, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($escapedCaption, '<figcaption class="content-section__caption"><script>'), 'renderer escapes image captions as text');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_caption' => str_repeat('x', 1001)]]]), 'renderer rejects image captions beyond 1000 bytes');
$assert(str_contains($rendered, 'خط اول<br>') && str_contains($rendered, 'خط دوم'), 'plain text newlines are rendered safely');
$escaped = cms_content_render_document(['title' => '<script>alert(1)</script>', 'body' => '<img src=x onerror=alert(1)>']);
$assert(!str_contains($escaped, '<script>') && !str_contains($escaped, '<img src=x'), 'legacy body and title are escaped as text');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'video']]]), 'unknown section types rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'text', 'palette' => 'neon']]]), 'unknown palettes rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => 'javascript:alert(1)']]]), 'executable image schemes rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '//cdn.example/image.webp']]]), 'protocol-relative image URLs rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/../private/file.webp']]]), 'local image path traversal rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/%2e%2e/private/file.webp']]]), 'percent-encoded local image traversal rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/%252e%252e/private/file.webp']]]), 'multiply encoded local image traversal rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/%2e%2e%2fprivate/file.webp']]]), 'encoded slash cannot conceal a decoded traversal segment');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/%252e%252e%252fprivate/file.webp']]]), 'multiply encoded slash cannot conceal a decoded traversal segment');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/file%3f/../private/file.webp?cache=1']]]), 'encoded query delimiter cannot hide local path traversal');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/%5cprivate/file.webp']]]), 'percent-encoded local backslashes rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/bad%escape.webp']]]), 'malformed percent escapes in local paths rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => '/media/%FF.webp']]]), 'non-UTF8 decoded local paths rejected');

$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => 'https://example.com\\\\@evil.test/image.webp']]]), 'backslashes in HTTPS image URLs rejected');
$assert(cms_content_render_image_url_is_valid('HTTPS://example.com/image.webp'), 'HTTPS scheme matching is case-insensitive');
$assert(!cms_content_render_image_url_is_valid("https://example.com/image.webp\x7f"), 'DEL control bytes in image URLs rejected');

$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => 'https://user:pass@example.com/image.webp']]]), 'credential-bearing HTTPS image URLs rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_url' => "/media/bad\\\\image.webp"]]]), 'backslashes in local image paths rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'image_position' => 'center']]]), 'unsupported image positions rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'text', 'heading' => "\xB1"]]]), 'invalid UTF-8 section text rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'text', 'heading' => str_repeat('x', 361)]]]), 'oversized section heading rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'text', 'unexpected' => 'value']]]), 'unknown section keys rejected');
$throws(static fn () => cms_content_render_sections(['sections' => ['not-an-object']]), 'non-object section entries rejected');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'image_text', 'heading' => 'تصویر', 'image_url' => 'https://example.com/image.webp?x=" onerror="alert(1)']]]), 'raw quotes in image URLs are rejected before HTML rendering');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'text', 'palette' => '']]]), 'empty palette values rejected');
$throws(static fn () => cms_content_render_sections(['sections' => array_fill(0, 51, ['type' => 'text'])]), 'more than fifty sections rejected');
$throwsLength(static fn () => cms_content_render_sections(['sections' => [['type' => 'text', 'body' => str_repeat('x', 20000)]]], 128), 'rendered section output is rejected when it exceeds the configured byte ceiling');
$assert(strlen(cms_content_render_sections(['sections' => [['type' => 'text', 'body' => 'short']]], 4096)) <= 4096, 'renderer accepts output within the configured byte ceiling');
$multiHeading = cms_content_render_document(['sections' => [
    ['type' => 'text', 'heading' => 'عنوان نخست'],
    ['type' => 'hero', 'heading' => 'عنوان دوم'],
    ['type' => 'hero', 'heading' => 'عنوان سوم'],
]]);
$assert(substr_count($multiHeading, '<h1 ') === 1, 'a content document renders exactly one primary heading');
$assert(str_contains($multiHeading, '<h1 class="content-section__heading">عنوان نخست</h1>'), 'the first non-empty heading is the document primary heading regardless of section type');
$assert(str_contains($multiHeading, '<h2 class="content-section__heading">عنوان سوم</h2>'), 'later hero headings use the secondary heading level');

$cardsRendered = cms_content_render_sections(['sections' => [['type' => 'cards', 'heading' => 'ویژگی‌ها', 'items' => [['title' => 'کیفیت', 'body' => 'کنترل‌شده'], ['title' => 'تولید', 'body' => 'پیوسته']]]]]);
$assert(str_contains($cardsRendered, 'content-section__cards') && str_contains($cardsRendered, '<h3>کیفیت</h3>') && str_contains($cardsRendered, '<p>پیوسته</p>'), 'renderer emits accessible semantic card markup');
$escapedCards = cms_content_render_sections(['sections' => [['type' => 'cards', 'items' => [['title' => '<script>', 'body' => '<img onerror=alert(1)>']]]]]);
$assert(str_contains($escapedCards, '&lt;script&gt;') && str_contains($escapedCards, '&lt;img onerror=alert(1)&gt;') && !str_contains($escapedCards, '<script>'), 'renderer escapes card content as text');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'cards', 'items' => []]]]), 'renderer rejects empty card collections');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'cards', 'items' => array_fill(0, 7, ['title' => 'عنوان', 'body' => 'متن'])]]]), 'renderer rejects more than six cards');
$throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'cards', 'items' => [['title' => 'عنوان']]]]]), 'renderer rejects incomplete card item objects');

if (class_exists(DOMDocument::class)) {
    
    $stableHtmlSection = cms_content_render_sections(['sections' => [['type' => 'html', 'section_id' => 'sec-custom-html', 'html' => '<style>.hero{color:red}</style><section class="hero"><h2>عنوان</h2></section>']]]);
    $assert(str_contains($stableHtmlSection, '<section class="hero" data-page-section-id="sec-custom-html">'), 'HTML section identity is attached to its section root without adding a layout wrapper');

    $safeHtml = cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<section class="hero"><h2>عنوان</h2><script>alert(1)</script><img src="javascript:alert(1)" onerror="alert(1)"></section>']]]);
    $assert(str_contains($safeHtml, 'class="hero"') && str_contains($safeHtml, '<h2>عنوان</h2>'), 'HTML section preserves safe structure and classes');
    $sectionMarkerHtml = cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<section data-page-section-id="home-hero" data-custom="keep"><div data-page-section-id="nested-hero"><h2>عنوان</h2></div></section>']]]);
    $assert(str_contains($sectionMarkerHtml, 'data-page-section-id="home-hero"') && str_contains($sectionMarkerHtml, 'data-page-section-id="nested-hero"') && str_contains($sectionMarkerHtml, 'data-custom="keep"'), 'public HTML renderer preserves validated section identities and other safe data attributes');
    $spoofedBuilderMarker = cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<div data-cms-builder="1" data-custom="keep"><p>مقاله</p></div>']]]);
    $assert(!str_contains($spoofedBuilderMarker, 'data-cms-builder') && str_contains($spoofedBuilderMarker, 'data-custom="keep"'), 'user HTML cannot forge the trusted page builder asset marker');
    $assert(!cms_content_render_html_has_builder_marker($spoofedBuilderMarker), 'sanitized article HTML cannot activate page builder assets');
    $assert(!str_contains($safeHtml, '<script>') && !str_contains($safeHtml, 'onerror') && !str_contains($safeHtml, 'javascript:'), 'HTML section removes scripts, event handlers and unsafe URLs');
    $coloredText = cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<p><span style="color:#1a2b3c;font-weight:bold">متن رنگی</span></p>']]]);
    $assert(str_contains($coloredText, 'style="color:#1a2b3c"') && !str_contains($coloredText, 'font-weight'), 'article HTML keeps only a safe text color declaration');
    $positionedPortraits = cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<figure><img src="/media/ceo1.webp" alt="تصویر مدیر مجموعه" style="object-position:30% 50%"></figure><img src="/media/ceo2.webp" alt="" style="object-position:70% 50%;color:#123456"><p style="object-position:50% 50%">متن</p>']]]);
    $assert(str_contains($positionedPortraits, 'style="object-position:30% 50%"')
        && str_contains($positionedPortraits, 'style="object-position:70% 50%;color:#123456"')
        && !str_contains($positionedPortraits, 'object-position:50% 50%'), 'public HTML renderer preserves safe object-position only on images');
    $invalidImagePosition = cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<img src="/media/ceo1.webp" style="object-position:150% 50%">']]]);
    $assert(!str_contains($invalidImagePosition, 'object-position'), 'public HTML renderer rejects out-of-range image crop positions');
    $unsafeInlineStyle = cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<p><span style="color:#fff;background:url(https://evil.test/a)">متن</span></p>']]]);
    $assert(!str_contains($unsafeInlineStyle, 'style=') && str_contains($unsafeInlineStyle, 'متن'), 'article HTML removes unsafe inline CSS while preserving text');
    $heroVideo = cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<section id="top" class="hero top"><video class="hero-media" autoplay muted loop playsinline preload="auto"><source src="/akampack/media/header.mp4" type="video/mp4"></video><a href="/akampack/#about">درباره</a></section>']]]);
    $assert(str_contains($heroVideo, '<video') && str_contains($heroVideo, '<source')
        && str_contains($heroVideo, 'src="/akampack/media/header.mp4"')
        && str_contains($heroVideo, 'href="/akampack/#about"')
        && !str_contains($heroVideo, '/eraee/img/header.mp4'), 'safe home hero video source and installation-local links survive HTML rendering unchanged');
    $faqHtml = cms_content_render_sanitize_html('<section class="faq"><div class="faq-list"><details open=""><summary>فیلم شیرینگ برای چه محصولاتی مناسب است؟</summary><p>پاسخ نخست</p></details><details><summary>تفاوت فیلم‌ها چیست؟</summary><p>پاسخ دوم</p></details></div></section>');
    $assert(substr_count($faqHtml, '<details') === 2 && substr_count($faqHtml, '<summary') === 2
        && str_contains($faqHtml, '<details open') && str_contains($faqHtml, '<summary>فیلم شیرینگ برای چه محصولاتی مناسب است؟</summary>')
        && str_contains($faqHtml, '<p>پاسخ نخست</p>'), 'FAQ sanitizer preserves details, summary, open state and answer structure');
    $orphanSource = cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<section><source src="/akampack/media/header.mp4" type="video/mp4"><p>متن</p></section>']]]);
    $assert(!str_contains($orphanSource, '<source'), 'video source elements outside a video are removed');
    $styledHtml = cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<section class="hero"><style>.hero{color:#123}</style><h2>عنوان</h2></section>']]]);
    $assert(str_contains($styledHtml, '<style>.hero{color:#123}</style>'), 'HTML section preserves safe embedded CSS');
    $commentedCss = cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<section><style>.x{color:red;/* safe note */background:white}</style></section>']]]);
    $assert(str_contains($commentedCss, '<style>.x{color:red;background:white}</style>'), 'HTML section strips harmless CSS comments while preserving safe styles');
    $throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<section><style>.x{background:url(https://evil.test/a)}</style></section>']]]), 'HTML section rejects CSS external resource loading');
    $throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<section><style>.x{background:u/**/rl(https://evil.test/a)}</style></section>']]]), 'HTML section rejects comment-obfuscated CSS resource functions');
    $throws(static fn () => cms_content_render_sections(['sections' => [['type' => 'html', 'html' => '<section><style>.x{background:u\\72l(https://evil.test/a)}</style></section>']]]), 'HTML section rejects escaped CSS resource functions');
}


$homeProfile = cms_content_render_document([
    'template_assets' => 'akampack-home',
    'sections' => [['type' => 'html', 'html' => '<section class="hero"><h1>صفحه اصلی</h1><script>alert(1)</script></section>']],
]);
$assert(str_contains($homeProfile, 'class="hero"') && str_contains($homeProfile, '<script src="/assets/site.js" defer></script>'), 'Home profile adds only the fixed first-party interaction script after sanitized sections');
$assert(!str_contains($homeProfile, 'alert(1)'), 'Home profile does not preserve scripts embedded in imported HTML');
$throws(static fn () => cms_content_render_document([
    'template_assets' => 'https://example.com/evil.js',
    'sections' => [['type' => 'text', 'body' => 'متن']],
]), 'document renderer rejects arbitrary trusted asset URLs');

echo 'OK: ' . $checks . " assertions\n";
