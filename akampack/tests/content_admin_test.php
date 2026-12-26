<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/content_admin.php';

$tests = 0;
$assert = static function (bool $condition, string $message) use (&$tests): void {
    $tests++;
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $message);
    }
};
$throws = static function (callable $callback, string $message) use ($assert): void {
    try {
        $callback();
    } catch (InvalidArgumentException) {
        $assert(true, $message);
        return;
    }
    $assert(false, $message);
};

$session = [];
cms_content_admin_flash_set($session, 'created', 1000);
$assert(isset($session['cms_content_notice']), 'flash notice stored in session');
$assert(cms_content_admin_flash_take($session, 1001) === 'created', 'valid flash notice consumed');
$assert(!isset($session['cms_content_notice']), 'consumed notice erased');
foreach (['archived', 'restored', 'published', 'unpublished', 'updated'] as $noticeCode) {
    cms_content_admin_flash_set($session, $noticeCode, 1000);
    $assert(cms_content_admin_flash_take($session, 1001) === $noticeCode, $noticeCode . ' flash notice can be consumed');
}


cms_content_admin_flash_set($session, 'updated', 1000);
$assert(cms_content_admin_flash_take($session, 1120) === null, 'notice expires at exact expiry boundary');
$assert(cms_content_admin_flash_take($session, 1121) === null, 'expired notice rejected');
$assert(!isset($session['cms_content_notice']), 'expired notice erased');

$session['cms_content_notice'] = ['code' => 'created', 'expires_at' => '2000'];
$assert(cms_content_admin_flash_take($session, 1001) === null, 'malformed expiry rejected');
$assert(!isset($session['cms_content_notice']), 'malformed notice erased');

$session['cms_content_notice'] = ['code' => 'arbitrary', 'expires_at' => 2000];
$assert(cms_content_admin_flash_take($session, 1001) === null, 'unknown notice code rejected');
$assert(!isset($session['cms_content_notice']), 'unknown notice erased');

$throws(static fn () => cms_content_admin_flash_set($session, 'html:<script>', 1000), 'untrusted notice code rejected');
$assert(cms_content_admin_flash_take($session, 1001) === null, 'missing notice returns null');


$builderDocument = cms_content_admin_decode_source('{"title":"صفحه نمونه","sections":[{"type":"hero","heading":"سلام","body":"متن","palette":"dark"},{"type":"image_text","heading":"تصویر","image_url":"/media/sample.webp","image_position":"left"}]}');
$assert(count($builderDocument['sections']) === 2, 'builder accepts ordered supported sections');
$assert($builderDocument['sections'][1]['image_position'] === 'left', 'builder preserves image position option');

$featuredId = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
$featuredUrl = '/media.php?id=' . $featuredId;
$featuredSource = json_encode([
    'featured_image' => ['id' => $featuredId, 'url' => $featuredUrl, 'alt_text' => 'تصویر شاخص'],
    'sections' => [],
], JSON_THROW_ON_ERROR);
$featuredDocument = cms_content_admin_decode_source($featuredSource);
$legacyFeaturedSource = json_encode([
    'featured_image' => ['id' => $featuredId, 'url' => '/akampack/media.php?id=' . $featuredId, 'alt_text' => 'تصویر شاخص'],
    'sections' => [],
], JSON_THROW_ON_ERROR);
$legacyFeaturedDocument = cms_content_admin_decode_source($legacyFeaturedSource);
$assert($legacyFeaturedDocument['featured_image']['url'] === $featuredUrl, 'legacy /akampack featured image URL is accepted and canonicalized for a root installation');
$throws(static fn () => cms_content_admin_decode_source(json_encode([
    'featured_image' => ['id' => $featuredId, 'url' => '/other/media.php?id=' . $featuredId, 'alt_text' => 'تصویر شاخص'],
    'sections' => [],
], JSON_THROW_ON_ERROR)), 'featured image rejects unrelated path prefixes');
$mediaPdo = new PDO('sqlite::memory:');
$mediaPdo->exec("CREATE TABLE media_items (public_id TEXT PRIMARY KEY, stored_name TEXT NOT NULL DEFAULT '', mime_type TEXT NOT NULL)");
$mediaInsert = $mediaPdo->prepare('INSERT INTO media_items (public_id, mime_type) VALUES (:id, :mime)');
$mediaInsert->execute(['id' => $featuredId, 'mime' => 'image/webp']);
cms_content_admin_validate_featured_image($mediaPdo, $featuredDocument);
$assert(true, 'featured image validator accepts an existing supported image record');
$mediaPdo->exec("UPDATE media_items SET mime_type = 'video/mp4' WHERE public_id = '" . $featuredId . "'");
$throws(static fn () => cms_content_admin_validate_featured_image($mediaPdo, $featuredDocument), 'featured image validator rejects video records');
$videoMediaInsert = $mediaPdo->prepare('INSERT INTO media_items (public_id, stored_name, mime_type) VALUES (:id, :name, :mime)');
$videoMediaInsert->execute(['id' => '01ARZ3NDEKTSV4RRFFQ69G5FAA', 'name' => 'intro.mp4', 'mime' => 'video/mp4']);
$videoMediaInsert->execute(['id' => '01ARZ3NDEKTSV4RRFFQ69G5FAB', 'name' => 'poster.webp', 'mime' => 'image/webp']);
$videoMediaDocument = cms_content_admin_decode_source('{"sections":[{"type":"hero","video_url":"/media/intro.mp4","video_poster":"/media/poster.webp"}]}');
cms_content_admin_validate_section_media($mediaPdo, $videoMediaDocument);
$assert(true, 'section video and poster must match existing library records and their MIME types');
$legacyVideoDocument = cms_content_admin_decode_source('{"sections":[{"type":"hero","video_url":"/media.php?id=01ARZ3NDEKTSV4RRFFQ69G5FAA"}]}');
cms_content_admin_validate_section_media($mediaPdo, $legacyVideoDocument);
$assert(true, 'legacy media.php video URLs must resolve and validate their stored MIME type');
$throws(static fn () => cms_content_admin_validate_section_media($mediaPdo, cms_content_admin_decode_source('{"sections":[{"type":"hero","video_url":"/media/../intro.mp4"}]}')), 'section video rejects traversal paths');

$throws(static fn () => cms_content_admin_validate_section_media($mediaPdo, cms_content_admin_decode_source('{"sections":[{"type":"hero","video_url":"/media/poster.webp"}]}')), 'section video rejects an image media record');
$throws(static fn () => cms_content_admin_validate_section_media($mediaPdo, cms_content_admin_decode_source('{"sections":[{"type":"hero","video_url":"/media/missing.mp4"}]}')), 'section video rejects an unregistered local file');
$throws(static fn () => cms_content_admin_validate_section_media($mediaPdo, cms_content_admin_decode_source('{"sections":[{"type":"hero","video_url":"/media/intro.mp4","video_poster":"/media/intro.mp4"}]}')), 'section poster rejects a video media record');
$throws(static fn () => cms_content_admin_validate_section_media($mediaPdo, cms_content_admin_decode_source('{"sections":[{"type":"hero","video_url":"/uploads/intro.mp4"}]}')), 'section video rejects local paths outside the media library');
cms_content_admin_validate_section_media($mediaPdo, cms_content_admin_decode_source('{"sections":[{"type":"hero","video_url":"https://cdn.example.test/intro.mp4","video_poster":"https://cdn.example.test/poster.webp"}]}'));
$assert(true, 'section media continues to allow HTTPS external video and poster URLs');
$mediaPdo->exec('DELETE FROM media_items');
$throws(static fn () => cms_content_admin_validate_featured_image($mediaPdo, $featuredDocument), 'featured image validator rejects missing media records');
cms_content_admin_validate_featured_image($mediaPdo, ['featured_image' => null]);
$assert(true, 'featured image validator accepts content without a featured image');

$videoDocument = cms_content_admin_decode_source('{"sections":[{"type":"hero","video_url":"/media/intro.mp4","video_poster":"/media/poster.webp"}]}');
$assert($videoDocument['sections'][0]['video_url'] === '/media/intro.mp4' && $videoDocument['sections'][0]['video_poster'] === '/media/poster.webp', 'builder accepts and preserves video URL and poster fields');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"hero","video_poster":"/media/poster.webp"}]}'), 'admin decoder rejects a video poster without a video URL');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"hero","image_url":"/media/a.webp","video_url":"/media/intro.mp4"}]}'), 'admin decoder rejects simultaneous image and video media');

$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"text","video_url":"/media/intro.mp4"}]}'), 'admin decoder rejects video media on unsupported section types');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"cards","image_url":"/media/card.webp","items":[{"title":"عنوان","body":"متن"}]}]}'), 'admin decoder rejects image media on unsupported card sections');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"hero","image_caption":"توضیح"}]}'), 'admin decoder rejects image caption without an image');

$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"hero","video_url":"javascript:alert(1)"}]}'), 'builder rejects executable video URL schemes');
$altDocument = cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"/media/sample.webp","image_alt":"نمای نزدیک محصول"}]}');
$assert($altDocument['sections'][0]['image_alt'] === 'نمای نزدیک محصول', 'admin decoder preserves explicit image alternative text');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_caption":"نمای محصول"}]}'), 'admin decoder rejects captions without an image URL');
$zeroCaptionDocument = cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"/media/a.webp","image_caption":"0"}]}');
$assert($zeroCaptionDocument['sections'][0]['image_caption'] === '0', 'admin decoder preserves numeric-looking non-empty caption text');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_caption":"زیرنویس بدون تصویر"}]}'), 'admin decoder rejects captions without an image URL');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"text","image_url":"/media/a.webp","image_caption":"زیرنویس"}]}'), 'admin decoder rejects captions on non-image sections');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_caption":false}]}'), 'admin decoder rejects non-string image captions');
$throws(static fn () => cms_content_admin_decode_source(json_encode(['sections' => [['type' => 'image_text', 'image_caption' => str_repeat('x', 1001)]]], JSON_THROW_ON_ERROR)), 'admin decoder rejects image captions beyond 1000 UTF-8 bytes');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_alt":12}]}'), 'admin decoder rejects non-string image alternative text');
$throws(static fn () => cms_content_admin_decode_source(json_encode(['sections' => [['type' => 'image_text', 'image_alt' => str_repeat('x', 501)]]], JSON_THROW_ON_ERROR)), 'admin decoder rejects image alternative text beyond 500 UTF-8 bytes');
$throws(static fn () => cms_content_admin_decode_source('{"sections":null}'), 'builder rejects an explicitly null sections collection');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"unknown"}]}'), 'builder rejects unknown section types');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"text","palette":"rainbow"}]}'), 'builder rejects unknown palette values');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"javascript:alert(1)"}]}'), 'builder rejects executable image URL schemes');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"//evil.example/image.png"}]}'), 'builder rejects protocol-relative image URLs');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"/media/../private/image.webp"}]}'), 'builder rejects local image path traversal');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"/media/%2e%2e/private/image.webp"}]}'), 'builder rejects encoded local image path traversal');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"/media/%252e%252e/private/image.webp"}]}'), 'builder rejects multiply encoded local image path traversal');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"/media/%2e%2e%2fprivate/image.webp"}]}'), 'admin rejects traversal concealed by an encoded slash');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"/media/%252e%252e%252fprivate/image.webp"}]}'), 'admin rejects traversal concealed by a multiply encoded slash');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"/media/file%3f/../private/image.webp?cache=1"}]}'), 'builder rejects traversal hidden after encoded query delimiter');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"/media/%5cprivate/image.webp"}]}'), 'builder rejects encoded local backslashes');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"/media/bad%escape.webp"}]}'), 'admin rejects malformed percent escapes in local image paths');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"image_text","image_url":"/media/%FF.webp"}]}'), 'admin rejects non-UTF8 decoded local image paths');
$assert(cms_content_render_image_url_is_valid('/media/my%20image.webp'), 'shared URL policy accepts safe encoded local filenames');
$unsafeImage = ['sections' => [['type' => 'image_text', 'image_url' => '/media\\image.png']]];
$throws(static fn () => cms_content_admin_decode_source(json_encode($unsafeImage, JSON_THROW_ON_ERROR)), 'builder rejects backslashes in local image paths');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"text","unexpected":"value"}]}'), 'builder rejects unknown section properties');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"text","heading":12}]}'), 'builder rejects non-string section text');
$tooMany = ['sections' => array_fill(0, 51, ['type' => 'text'])];
$throws(static fn () => cms_content_admin_decode_source(json_encode($tooMany, JSON_THROW_ON_ERROR)), 'builder rejects more than fifty sections');

$assert(cms_content_admin_decode_source('{"sections":[{"type":"cards","heading":"ویژگی‌ها","items":[{"title":"کیفیت","body":"کنترل‌شده"},{"title":"تولید","body":"پیوسته"}]}]}')['sections'][0]['items'][1]['title'] === 'تولید', 'admin decoder accepts and preserves reusable card items');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"cards","items":[]}]}'), 'admin decoder rejects empty card collections');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"cards","items":[{"title":"عنوان","body":"متن","extra":"ناشناخته"}]}]}'), 'admin decoder rejects unknown card item properties');
$throws(static fn () => cms_content_admin_decode_source('{"sections":[{"type":"cards","items":[{"title":12,"body":"متن"}]}]}'), 'admin decoder rejects non-string card titles');
$throws(static fn () => cms_content_admin_decode_source(json_encode(['sections' => [['type' => 'cards', 'items' => [['title' => 'عنوان', 'body' => str_repeat('x', 3001)]]]]], JSON_THROW_ON_ERROR)), 'admin decoder rejects oversized card descriptions');
$throws(static fn () => cms_content_admin_decode_source(json_encode(['sections' => [['type' => 'cards', 'items' => array_fill(0, 7, ['title' => 'عنوان', 'body' => 'متن'])]]], JSON_THROW_ON_ERROR)), 'admin decoder rejects more than six cards');

$throws(static fn () => cms_content_admin_decode_source('{"title":"x","sections":[{"type":"html","html":""}]}'), 'empty imported HTML sections are rejected');
$assert(cms_content_admin_decode_source('{"title":"x","sections":[{"type":"html","html":"<section><h2>عنوان</h2></section>"}]}')['sections'][0]['type'] === 'html', 'imported HTML sections are accepted by the private content schema');

echo 'OK: ' . $tests . " assertions\n";
