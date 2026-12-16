<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/content_admin.php';

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Content admin input test failed: ' . $label);
    }
};
$throws = static function (callable $callback, string $label) use ($assert): void {
    try {
        $callback();
    } catch (Throwable) {
        return;
    }
    $assert(false, $label);
};

$document = cms_content_admin_decode_source('{"title":"عنوان فارسی","sections":[{"type":"text","text":"سلام"}]}');
$assert($document['title'] === 'عنوان فارسی', 'Persian object decoded');
$assert(array_is_list($document['sections']), 'JSON sections remain an ordered list');
$assert($document['sections'][0]['text'] === 'سلام', 'nested object decoded');
$throws(static fn () => cms_content_admin_decode_source('[]'), 'JSON root array rejected');
$throws(static fn () => cms_content_admin_decode_source('{}'), 'empty JSON object rejected');
$throws(static fn () => cms_content_admin_decode_source('{"title":'), 'malformed JSON rejected');
$throws(static fn () => cms_content_admin_decode_source(str_repeat('x', 5242881)), 'oversized JSON rejected');
$throws(static fn () => cms_content_admin_decode_source('{"sections":{}}'), 'sections object rejected');
$throws(static fn () => cms_content_admin_decode_source('{"title":"bad"}' . "\xFF"), 'invalid UTF-8 rejected');

echo "Content admin input tests passed (10 assertions).\n";
