<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/section_reconciliation.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('Section reconciliation test failed: ' . $message);
};

$extracted = cms_multilingual_extract_section_records(
    '<!doctype html><html lang="fa"><body><main>'
    . '<section data-page-section-id="sec-one"><h2>بخش اول</h2></section>'
    . '<div data-page-section-id="sec-two" class="custom"><p>بخش دوم</p></div>'
    . '</main></body></html>'
);
$assert(count($extracted) === 2
    && $extracted[0]['id'] === 'sec-one'
    && $extracted[1]['id'] === 'sec-two'
    && hash_equals(hash('sha256', $extracted[0]['html']), $extracted[0]['source_hash']),
    'rendered Persian HTML extracts stable top-level section IDs and exact fingerprints');

$wrappedExtracted = cms_multilingual_extract_section_records(
    '<!doctype html><html lang="fa"><body><main><article class="public-content">'
    . '<section data-page-section-id="wrapped-one"><h2>سکشن داخل پوسته</h2></section>'
    . '<div data-page-section-id="wrapped-two"><p>سکشن دوم</p></div>'
    . '</article></main></body></html>'
);
$assert(count($wrappedExtracted) === 2
    && array_column($wrappedExtracted, 'id') === ['wrapped-one', 'wrapped-two'],
    'real rendered page documents extract sections inside the public-content article wrapper');
$missingIdentityRejected = false;
try {
    cms_multilingual_extract_section_records('<html><body><main><section>بدون شناسه</section></main></body></html>');
} catch (DomainException) {
    $missingIdentityRejected = true;
}
$assert($missingIdentityRejected, 'pages with missing section identities are rejected instead of guessed');
$duplicateIdentityRejected = false;
try {
    cms_multilingual_extract_section_records('<html><body><main><section data-page-section-id="same">A</section><div data-page-section-id="same">B</div></main></body></html>');
} catch (DomainException) {
    $duplicateIdentityRejected = true;
}
$assert($duplicateIdentityRejected, 'duplicate section identities are rejected');
$heroSourceHtml = '<section id="hero" data-page-section-id="sec-hero">منبع ثابت</section>';
$aboutOldSourceHtml = '<section id="about" data-page-section-id="sec-about">متن قدیمی</section>';
$aboutNewSourceHtml = '<section id="about" data-page-section-id="sec-about">متن جدید فارسی</section>';
$contactSourceHtml = '<section id="contact" data-page-section-id="sec-contact">بخش تازه</section>';
$oldHash = hash('sha256', $heroSourceHtml);
$changedOldHash = hash('sha256', $aboutOldSourceHtml);
$changedNewHash = hash('sha256', $aboutNewSourceHtml);
$newHash = hash('sha256', $contactSourceHtml);
$result = cms_multilingual_reconcile_section_records(
    [
        ['id' => 'sec-hero', 'html' => $heroSourceHtml, 'source_hash' => $oldHash],
        ['id' => 'sec-about', 'html' => $aboutNewSourceHtml, 'source_hash' => $changedNewHash],
        ['id' => 'sec-contact', 'html' => $contactSourceHtml, 'source_hash' => $newHash],
    ],
    [
        ['id' => 'sec-hero', 'html' => '<section id="hero" data-page-section-id="sec-hero">Translated hero</section>'],
        ['id' => 'sec-about', 'html' => '<section id="about" data-page-section-id="sec-about">Old translation</section>'],
        ['id' => 'sec-deleted', 'html' => '<section id="deleted">Old removed section</section>'],
    ],
    [
        'sec-hero' => $oldHash,
        'sec-about' => $changedOldHash,
        'sec-deleted' => hash('sha256', 'deleted source'),
    ]
);
$assert($result['sections'][0]['html'] === '<section id="hero" data-page-section-id="sec-hero">Translated hero</section>'
    && $result['sections'][0]['status'] === 'approved',
    'unchanged source section preserves its approved target translation');
$assert($result['sections'][1]['html'] === $aboutNewSourceHtml
    && $result['sections'][1]['status'] === 'pending',
    'changed source section is regenerated from Persian instead of retaining stale translation');
$assert($result['sections'][2]['html'] === $contactSourceHtml
    && $result['sections'][2]['status'] === 'pending',
    'new section is added as pending Persian source');
$assert($result['pending_section_ids'] === ['sec-about', 'sec-contact'],
    'pending section IDs are reported in source order');
$assert($result['preserved_section_ids'] === ['sec-hero'],
    'only exact source-fingerprint matches are reported as preserved');
$assert(!in_array('sec-deleted', array_column($result['sections'], 'id'), true),
    'sections removed from the source are not resurrected from old target HTML');
$draftHtml = cms_multilingual_replace_main_sections_for_draft(
    '<!doctype html><html lang="en"><head><title>Translated page</title></head><body>'
    . '<header>Shared header</header><main><article class="public-content"><section data-page-section-id="old">Old section</section></article></main>'
    . '<footer>Shared footer</footer></body></html>',
    $result['sections'],
    'en'
);
$decodedDraftHtml = html_entity_decode($draftHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8');
$assert(str_contains($draftHtml, '<header>Shared header</header>')
    && str_contains($draftHtml, '<article class="public-content">')
    && str_contains($draftHtml, '</article></main>')
    && str_contains($draftHtml, '<footer>Shared footer</footer>')
    && str_contains($draftHtml, 'lang="en"')
    && str_contains($draftHtml, 'dir="ltr"')
    && str_contains($draftHtml, 'Translated hero')
    && str_contains($decodedDraftHtml, 'متن جدید فارسی')
    && !str_contains($draftHtml, 'Old section'),
    'private draft replaces only main sections, keeps the shell, and marks changed sections with Persian source');
$draftSections = cms_multilingual_extract_section_records($draftHtml);
$assert(count($draftSections) === 3
    && array_column($draftSections, 'id') === ['sec-hero', 'sec-about', 'sec-contact'],
    'generated draft contains the exact reconciled section order and stable identities');

$duplicateRejected = false;
try {
    cms_multilingual_reconcile_section_records([
        ['id' => 'same', 'html' => '<section>A</section>', 'source_hash' => $oldHash],
        ['id' => 'same', 'html' => '<section>B</section>', 'source_hash' => $oldHash],
    ], [], []);
} catch (InvalidArgumentException) {
    $duplicateRejected = true;
}
$assert($duplicateRejected, 'duplicate source section IDs are rejected');

$badMemoryRejected = false;
try {
    cms_multilingual_reconcile_section_records([], [], ['bad/id' => $oldHash]);
} catch (InvalidArgumentException) {
    $badMemoryRejected = true;
}
$assert($badMemoryRejected, 'unsafe memory keys are rejected');

fwrite(STDOUT, 'Section reconciliation tests passed (' . $assertions . " assertions).\n");
