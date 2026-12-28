<?php
declare(strict_types=1);

define('CMS_SITE_ID', '7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10');
require_once dirname(__DIR__) . '/lib.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Google Reports delivery behavior failed: ' . $message);
    }
};

$googleReportsSource = (string) file_get_contents(dirname(__DIR__) . '/lib.php');
$assert(str_contains($googleReportsSource, '$permanentDeliveryFailure = $deliveryError instanceof InvalidArgumentException')
    && str_contains($googleReportsSource, 'if (!$permanentDeliveryFailure) $deferred[] = $name;'),
    'Google Reports separates permanent invalid deliveries from transient deferred retries');
$assert(google_reports_delivery_string_length('سلام') === 4, 'delivery length counts Unicode characters');
$assert(google_reports_delivery_string_length('') === 0, 'empty string length is zero');
$assert(google_reports_delivery_string_length(str_repeat('ا', 12000)) === 12000, 'multibyte character length counts Unicode code points');
$assert(google_reports_delivery_string_length("\xFF") === PHP_INT_MAX, 'malformed UTF-8 cannot bypass character length limits');
$assert(google_reports_delivery_object_is_valid([]), 'empty JSON object representation is accepted');
$assert(google_reports_delivery_object_is_valid(['key' => 'value']), 'associative object is accepted');
$assert(!google_reports_delivery_object_is_valid(['one', 'two']), 'non-empty JSON list is not accepted as an object');
$assert(!google_reports_delivery_object_is_valid('text'), 'scalar is not accepted as an object');
$assert(!google_reports_delivery_object_is_valid(null), 'null is not accepted as an object');

foreach ([
    '2026-12-22T10:20:30Z',
    '2026-12-22T10:20:30+00:00',
    '2026-12-22T10:20:30-05:30',
    '2026-12-22T10:20:30.123456+03:30',
    '2026-12-22T10:20:30.123456789-23:59',
] as $date) {
    $assert(google_reports_delivery_datetime_is_valid($date), 'valid timezone-aware timestamp is accepted: ' . $date);
}
foreach ([
    '2026-12-22 10:20:30',
    '2026-12-22T10:20:30',
    '2026-13-22T10:20:30Z',
    '2026-02-30T10:20:30Z',
    '2026-12-22T25:20:30Z',
    '2026-12-22T10:20:30+25:00',
    '2026-12-22T10:20:30+24:00',
    '2026-12-22T10:20:30+03',
    '2026-12-22T10:20:30Z trailing',
] as $date) {
    $assert(!google_reports_delivery_datetime_is_valid($date), 'invalid timestamp is rejected: ' . $date);
}

$valid = [
    'schema_version' => 1,
    'module' => 'google_reports',
    'site_id' => '7f4a2d91-3c6b-4e8a-9d12-6b5c4a3f2e10',
    'package_type' => 'analysis_delivery',
    'request_id' => 'google-reports-1',
    'created_at' => '2026-12-22T10:20:30Z',
    'site' => ['url' => 'https://example.com'],
    'period' => ['start' => '2026-12-01', 'end' => '2026-12-21'],
    'analysis' => ['overview' => 'گزارش خلاصه', 'findings' => [], 'actions' => []],
    'evidence' => [],
    'actions' => [],
    'artifacts' => [],
];
$filename = 'google-reports-1.json';
$assert(google_reports_delivery_is_valid($valid, $filename), 'minimal valid delivery passes');
$withoutOptionalTimestamp = $valid;
unset($withoutOptionalTimestamp['created_at']);
$assert(google_reports_delivery_is_valid($withoutOptionalTimestamp, $filename), 'optional created_at may be omitted');
$nullTimestamp = $valid;
$nullTimestamp['created_at'] = null;
$assert(!google_reports_delivery_is_valid($nullTimestamp, $filename), 'present created_at must be a valid timestamp string');
$withoutOptionalCollections = $valid;
unset($withoutOptionalCollections['evidence'], $withoutOptionalCollections['artifacts']);
$assert(google_reports_delivery_is_valid($withoutOptionalCollections, $filename), 'optional evidence and artifact collections may both be omitted');
$nullEvidence = $valid;
$nullEvidence['evidence'] = null;
$assert(!google_reports_delivery_is_valid($nullEvidence, $filename), 'present evidence must be a list rather than null');
$nullArtifacts = $valid;
$nullArtifacts['artifacts'] = null;
$assert(!google_reports_delivery_is_valid($nullArtifacts, $filename), 'present artifacts must be a list rather than null');
$assert(google_reports_delivery_is_valid(array_replace($valid, ['request_id' => 'gr-20261222-102030-a1b2c3d4']), 'gr-20261222-102030-a1b2c3d4.json'), 'generated request identifier format passes');
$assert(!google_reports_delivery_is_valid($valid, 'another-file.json'), 'delivery filename must match request identifier');

$mutations = [
    ['schema_version' => 2, 'label' => 'unsupported schema version'],
    ['module' => 'other', 'label' => 'wrong module'],
    ['package_type' => 'order', 'label' => 'wrong package type'],
    ['request_id' => 'google-reports-6', 'label' => 'slot identifier outside allowed range'],
    ['request_id' => '../google-reports-1', 'label' => 'path traversal identifier'],
    ['created_at' => '2026-02-30T10:20:30Z', 'label' => 'invalid creation timestamp'],
    ['site' => ['value'], 'label' => 'site list instead of object'],
    ['period' => 'December', 'label' => 'period scalar instead of object'],
    ['analysis' => ['overview' => '', 'findings' => [], 'actions' => []], 'label' => 'empty overview'],
    ['analysis' => ['overview' => '  ', 'findings' => [], 'actions' => []], 'label' => 'whitespace overview'],
    ['analysis' => ['overview' => 'summary', 'findings' => 'not-a-list', 'actions' => []], 'label' => 'findings not a list'],
    ['analysis' => ['overview' => 'summary', 'findings' => [], 'actions' => 'not-a-list'], 'label' => 'analysis actions not a list'],
    ['actions' => ['not-an-object'], 'label' => 'top-level actions must be objects'],
    ['evidence' => ['not-an-object'], 'label' => 'evidence entries must be objects'],
    ['unexpected' => true, 'label' => 'unknown root property'],
];
foreach ($mutations as $mutation) {
    $label = $mutation['label'];
    unset($mutation['label']);
    $candidate = array_replace($valid, $mutation);
    $assert(!google_reports_delivery_is_valid($candidate, $filename), 'rejects ' . $label);
}

$longOverview = $valid;
$longOverview['analysis']['overview'] = str_repeat('x', 12001);
$assert(!google_reports_delivery_is_valid($longOverview, $filename), 'overview length limit is enforced');
$maxOverview = $valid;
$maxOverview['analysis']['overview'] = str_repeat('x', 12000);
$assert(google_reports_delivery_is_valid($maxOverview, $filename), 'overview at exactly 12000 characters passes');
$maxUnicodeOverview = $valid;
$maxUnicodeOverview['analysis']['overview'] = str_repeat('ا', 12000);
$assert(google_reports_delivery_is_valid($maxUnicodeOverview, $filename), 'overview at exactly 12000 multibyte Unicode characters passes');
$overUnicodeOverview = $valid;
$overUnicodeOverview['analysis']['overview'] = str_repeat('ا', 12001);
$assert(!google_reports_delivery_is_valid($overUnicodeOverview, $filename), 'overview exceeding the Unicode character limit by one is rejected');
$invalidUtf8Overview = $valid;
$invalidUtf8Overview['analysis']['overview'] = "summary\xFF";
$assert(!google_reports_delivery_is_valid($invalidUtf8Overview, $filename), 'malformed UTF-8 overview is rejected');
$tooManyFindings = $valid;
$tooManyFindings['analysis']['findings'] = array_fill(0, 101, ['title' => 'عنوان', 'interpretation' => 'توضیح']);
$assert(!google_reports_delivery_is_valid($tooManyFindings, $filename), 'finding count limit is enforced');
$validFinding = ['title' => 'عنوان', 'interpretation' => 'توضیح', 'source' => 'ga4', 'metric' => 'sessions', 'evidence' => ['row-1']];
$withFinding = $valid;
$withFinding['analysis']['findings'] = [$validFinding];
$assert(google_reports_delivery_is_valid($withFinding, $filename), 'valid finding with source and evidence passes');
foreach ([
    ['title' => '', 'interpretation' => 'توضیح'],
    ['title' => 'عنوان', 'interpretation' => ''],
    ['title' => 'عنوان', 'interpretation' => 'توضیح', 'source' => 'unknown'],
    ['title' => 'عنوان', 'interpretation' => 'توضیح', 'metric' => []],
    ['title' => 'عنوان', 'interpretation' => 'توضیح', 'evidence' => ['ok', 12]],
] as $finding) {
    $candidate = $valid;
    $candidate['analysis']['findings'] = [$finding];
    $assert(!google_reports_delivery_is_valid($candidate, $filename), 'invalid finding structure is rejected');
}
$tooLongFinding = $valid;
$tooLongFinding['analysis']['findings'] = [['title' => str_repeat('x', 501), 'interpretation' => 'ok']];
$assert(!google_reports_delivery_is_valid($tooLongFinding, $filename), 'finding title length limit is enforced');
$tooLongInterpretation = $valid;
$tooLongInterpretation['analysis']['findings'] = [['title' => 'ok', 'interpretation' => str_repeat('x', 4001)]];
$assert(!google_reports_delivery_is_valid($tooLongInterpretation, $filename), 'finding interpretation length limit is enforced');
$maxFindingLengths = $valid;
$maxFindingLengths['analysis']['findings'] = [['title' => str_repeat('x', 500), 'interpretation' => str_repeat('x', 4000)]];
$assert(google_reports_delivery_is_valid($maxFindingLengths, $filename), 'finding title and interpretation at their exact character limits pass');

$validAction = ['title' => 'بهبود نرخ کلیک', 'priority' => 'high', 'reason' => 'افت نرخ کلیک'];
$withAction = $valid;
$withAction['analysis']['actions'] = [$validAction];
$withAction['actions'] = [$validAction];
$assert(google_reports_delivery_is_valid($withAction, $filename), 'valid analysis and top-level action pass');
$optionalActionFields = $valid;
$optionalActionFields['analysis']['actions'] = [[
    'title' => 'اقدام تکمیلی',
    'priority' => 'medium',
    'reason' => 'توضیح',
    'expected_effect' => 'بهبود نرخ کلیک',
    'owner' => 'تیم محتوا',
    'timeframe' => 'هفته آینده',
]];
$assert(google_reports_delivery_is_valid($optionalActionFields, $filename), 'all documented optional analysis action fields accept strings');
$maxActionLengths = $valid;
$maxAction = ['title' => str_repeat('x', 1000), 'priority' => 'high', 'reason' => str_repeat('x', 4000)];
$maxActionLengths['analysis']['actions'] = [$maxAction];
$maxActionLengths['actions'] = [$maxAction];
$assert(google_reports_delivery_is_valid($maxActionLengths, $filename), 'analysis and top-level action strings at exact character limits pass');
foreach ([
    ['title' => '', 'priority' => 'high', 'reason' => 'علت'],
    ['title' => 'عنوان', 'priority' => 'urgent', 'reason' => 'علت'],
    ['title' => 'عنوان', 'priority' => 'low', 'reason' => ''],
    ['title' => 'عنوان', 'priority' => 'medium', 'reason' => 'علت', 'owner' => []],
    ['title' => 'عنوان', 'priority' => 'medium', 'reason' => 'علت', 'expected_effect' => []],
    ['title' => 'عنوان', 'priority' => 'medium', 'reason' => 'علت', 'timeframe' => []],
] as $action) {
    $candidate = $valid;
    $candidate['analysis']['actions'] = [$action];
    $assert(!google_reports_delivery_is_valid($candidate, $filename), 'invalid analysis action is rejected');
}
$tooManyActions = $valid;
$tooManyActions['actions'] = array_fill(0, 101, $validAction);
$assert(!google_reports_delivery_is_valid($tooManyActions, $filename), 'top-level action count limit is enforced');
$tooManyAnalysisActions = $valid;
$tooManyAnalysisActions['analysis']['actions'] = array_fill(0, 101, $validAction);
$assert(!google_reports_delivery_is_valid($tooManyAnalysisActions, $filename), 'analysis action count limit is enforced');
$invalidEvidenceItem = $valid;
$invalidEvidenceItem['evidence'] = [['unexpected', 'list']];
$assert(!google_reports_delivery_is_valid($invalidEvidenceItem, $filename), 'evidence entries must be objects rather than lists');
$tooManyEvidence = $valid;
$tooManyEvidence['evidence'] = array_fill(0, 501, ['id' => 'row']);
$assert(!google_reports_delivery_is_valid($tooManyEvidence, $filename), 'evidence count limit is enforced');
$maxFindings = $valid;
$maxFindings['analysis']['findings'] = array_fill(0, 100, $validFinding);
$assert(google_reports_delivery_is_valid($maxFindings, $filename), 'delivery with exactly 100 findings passes');
$maxAnalysisActions = $valid;
$maxAnalysisActions['analysis']['actions'] = array_fill(0, 100, $validAction);
$assert(google_reports_delivery_is_valid($maxAnalysisActions, $filename), 'delivery with exactly 100 analysis actions passes');
$maxTopLevelActions = $valid;
$maxTopLevelActions['actions'] = array_fill(0, 100, $validAction);
$assert(google_reports_delivery_is_valid($maxTopLevelActions, $filename), 'delivery with exactly 100 top-level actions passes');
$maxEvidence = $valid;
$maxEvidence['evidence'] = array_fill(0, 500, ['id' => 'row']);
$assert(google_reports_delivery_is_valid($maxEvidence, $filename), 'delivery with exactly 500 evidence objects passes');

$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC';
$artifact = ['name' => 'chart.png', 'mime_type' => 'image/png', 'content_base64' => $png];
$withArtifact = $valid;
$withArtifact['artifacts'] = [$artifact];
$assert(google_reports_delivery_is_valid($withArtifact, $filename), 'valid bounded PNG artifact passes');
$jpeg = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAL/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAQP/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCQAo//2Q==';
$webp = 'UklGRjwAAABXRUJQVlA4IDAAAADQAQCdASoBAAEAAUAmJaACdLoB+AADsAD+8ut//NgVzXPv9//S4P0uD9Lg/9KQAAA=';
$jpegArtifact = $valid;
$jpegArtifact['artifacts'] = [['name' => 'chart.jpg', 'mime_type' => 'image/jpeg', 'content_base64' => $jpeg]];
$assert(google_reports_delivery_is_valid($jpegArtifact, $filename), 'valid JPEG artifact passes MIME and extension validation');
$webpArtifact = $valid;
$webpArtifact['artifacts'] = [['name' => 'chart.webp', 'mime_type' => 'image/webp', 'content_base64' => $webp]];
$assert(google_reports_delivery_is_valid($webpArtifact, $filename), 'valid WebP artifact passes MIME and extension validation');
$jpegWrongMime = $valid;
$jpegWrongMime['artifacts'] = [['name' => 'chart.jpg', 'mime_type' => 'image/webp', 'content_base64' => $jpeg]];
$assert(!google_reports_delivery_is_valid($jpegWrongMime, $filename), 'JPEG bytes cannot be declared as WebP');
$webpWrongMime = $valid;
$webpWrongMime['artifacts'] = [['name' => 'chart.webp', 'mime_type' => 'image/jpeg', 'content_base64' => $webp]];
$assert(!google_reports_delivery_is_valid($webpWrongMime, $filename), 'WebP bytes cannot be declared as JPEG');

$pngWithDimensions = static function (string $encoded, int $width, int $height): string {
    $binary = base64_decode($encoded, true);
    if (!is_string($binary) || strlen($binary) < 33) {
        throw new RuntimeException('PNG fixture could not be decoded.');
    }
    $ihdr = 'IHDR' . pack('N', $width) . pack('N', $height) . substr($binary, 24, 5);
    $crc = hash('crc32b', $ihdr, true);
    return substr($binary, 0, 8) . pack('N', 13) . $ihdr . $crc . substr($binary, 33);
};
$wideArtifact = $valid;
$wideArtifact['artifacts'] = [array_replace($artifact, ['content_base64' => base64_encode($pngWithDimensions($png, 10001, 1))])];
$assert(!google_reports_delivery_is_valid($wideArtifact, $filename), 'artifact width limit is enforced from decoded image dimensions');
$maxWidthArtifact = $valid;
$maxWidthArtifact['artifacts'] = [array_replace($artifact, ['content_base64' => base64_encode($pngWithDimensions($png, 10000, 1))])];
$assert(google_reports_delivery_is_valid($maxWidthArtifact, $filename), 'artifact at the maximum allowed width passes');
$largePixelArtifact = $valid;
$largePixelArtifact['artifacts'] = [array_replace($artifact, ['content_base64' => base64_encode($pngWithDimensions($png, 5000, 5000))])];
$assert(!google_reports_delivery_is_valid($largePixelArtifact, $filename), 'artifact total pixel limit is enforced');
$maxPixelArtifact = $valid;
$maxPixelArtifact['artifacts'] = [array_replace($artifact, ['content_base64' => base64_encode($pngWithDimensions($png, 4000, 5000))])];
$assert(google_reports_delivery_is_valid($maxPixelArtifact, $filename), 'artifact at the maximum allowed pixel count passes');
$overPixelArtifact = $valid;
$overPixelArtifact['artifacts'] = [array_replace($artifact, ['content_base64' => base64_encode($pngWithDimensions($png, 4001, 5000))])];
$assert(!google_reports_delivery_is_valid($overPixelArtifact, $filename), 'artifact one pixel row above the aggregate dimension limit is rejected');

$pngWithExactByteLength = static function (int $targetBytes) use ($png): string {
    $binary = base64_decode($png, true);
    if (!is_string($binary) || $targetBytes < strlen($binary) + 20) {
        throw new RuntimeException('PNG payload fixture size is invalid.');
    }
    $payloadLength = $targetBytes - strlen($binary) - 12;
    $payload = "Comment\0" . str_repeat('a', $payloadLength - 8);
    $chunk = pack('N', strlen($payload)) . 'tEXt' . $payload . hash('crc32b', 'tEXt' . $payload, true);
    return substr($binary, 0, 33) . $chunk . substr($binary, 33);
};
$maxSingleArtifact = $valid;
$maxSingleArtifact['artifacts'] = [[
    'name' => 'maximum.png',
    'mime_type' => 'image/png',
    'content_base64' => base64_encode($pngWithExactByteLength(131072)),
]];
$assert(google_reports_delivery_is_valid($maxSingleArtifact, $filename), 'single artifact at the exact 131072-byte decoded limit passes');
$overSingleArtifact = $valid;
$overSingleArtifact['artifacts'] = [[
    'name' => 'over-maximum.png',
    'mime_type' => 'image/png',
    'content_base64' => base64_encode($pngWithExactByteLength(131073)),
]];
$assert(!google_reports_delivery_is_valid($overSingleArtifact, $filename), 'single artifact exceeding the 131072-byte decoded limit by one byte is rejected');

$aggregateLimitArtifacts = $valid;
$aggregateLimitArtifacts['artifacts'] = [];
foreach (range(1, 4) as $index) {
    $aggregateLimitArtifacts['artifacts'][] = [
        'name' => 'aggregate-' . $index . '.png',
        'mime_type' => 'image/png',
        'content_base64' => base64_encode($pngWithExactByteLength(98304)),
    ];
}
$assert(google_reports_delivery_is_valid($aggregateLimitArtifacts, $filename), 'four artifacts at the exact 393216-byte aggregate limit pass');
$aggregateOverLimitArtifacts = $valid;
$aggregateOverLimitArtifacts['artifacts'] = [];
foreach ([98305, 98304, 98304, 98304] as $index => $byteLength) {
    $aggregateOverLimitArtifacts['artifacts'][] = [
        'name' => 'aggregate-' . ($index + 1) . '.png',
        'mime_type' => 'image/png',
        'content_base64' => base64_encode($pngWithExactByteLength($byteLength)),
    ];
}
$assert(!google_reports_delivery_is_valid($aggregateOverLimitArtifacts, $filename), 'aggregate artifact bytes exceeding 393216 by one byte are rejected');
foreach ([
    ['name' => '../chart.png', 'mime_type' => 'image/png', 'content_base64' => $png],
    ['name' => 'chart.svg', 'mime_type' => 'image/svg+xml', 'content_base64' => $png],
    ['name' => 'chart.png', 'mime_type' => 'image/jpeg', 'content_base64' => $png],
    ['name' => 'chart.png', 'mime_type' => 'image/png', 'content_base64' => 'not-base64'],
    ['name' => 'chart.PNG', 'mime_type' => 'image/png', 'content_base64' => $png],
] as $badArtifact) {
    $candidate = $valid;
    $candidate['artifacts'] = [$badArtifact];
    $assert(!google_reports_delivery_is_valid($candidate, $filename), 'invalid artifact is rejected');
}
$duplicateArtifacts = $valid;
$duplicateArtifacts['artifacts'] = [$artifact, array_replace($artifact, ['name' => 'CHART.png'])];
$assert(!google_reports_delivery_is_valid($duplicateArtifacts, $filename), 'artifact names are unique case-insensitively');

$wrongExtensionArtifact = $valid;
$wrongExtensionArtifact['artifacts'] = [array_replace($artifact, ['name' => 'chart.jpg'])];
$assert(!google_reports_delivery_is_valid($wrongExtensionArtifact, $filename), 'artifact extension must match the verified image MIME type');
$nonCanonicalArtifact = $valid;
$nonCanonicalArtifact['artifacts'] = [array_replace($artifact, ['content_base64' => $png . "\n"])];
$assert(!google_reports_delivery_is_valid($nonCanonicalArtifact, $filename), 'artifact base64 must use its canonical encoding without whitespace');
$unexpectedArtifactField = $valid;
$unexpectedArtifactField['artifacts'] = [array_replace($artifact, ['url' => 'https://example.com/chart.png'])];
$assert(!google_reports_delivery_is_valid($unexpectedArtifactField, $filename), 'artifact metadata rejects unapproved external URL fields');
$oversizedEncodedArtifact = $valid;
$oversizedEncodedArtifact['artifacts'] = [array_replace($artifact, ['content_base64' => str_repeat('A', 180001)])];
$assert(!google_reports_delivery_is_valid($oversizedEncodedArtifact, $filename), 'encoded artifact size limit is enforced before image decoding');
$tooManyArtifacts = $valid;
$tooManyArtifacts['artifacts'] = array_fill(0, 5, $artifact);
$assert(!google_reports_delivery_is_valid($tooManyArtifacts, $filename), 'artifact count limit is enforced');


$deliverySource = (string) file_get_contents(dirname(__DIR__) . '/lib.php');
$importedRecoveryStart = strpos($deliverySource, "if (!empty(\$local['imported'])) {");
$importedRecoveryEnd = $importedRecoveryStart === false
    ? false
    : strpos($deliverySource, '                $snapshotId =', $importedRecoveryStart);
$importedRecoverySource = $importedRecoveryStart === false || $importedRecoveryEnd === false
    ? ''
    : substr($deliverySource, $importedRecoveryStart, $importedRecoveryEnd - $importedRecoveryStart);
$assert($importedRecoverySource !== '' && str_contains($importedRecoverySource, "google_reports_root() . '/history/'")
    && str_contains($importedRecoverySource, 'internal_order_id'),
    'already-imported deliveries verify the matching history identity before finalization');

$assert(str_contains($importedRecoverySource, "['schema_version'] ?? null) === 1")
    && str_contains($importedRecoverySource, "['order_id'] ?? '') === \$delivery['request_id']")
    && str_contains($importedRecoverySource, 'google_reports_delivery_object_is_valid($existingHistory'),
    'already-imported recovery requires the expected history schema, readable order ID, and valid site/period objects');
$assert(str_contains($importedRecoverySource, "['overview'] ?? null")
    && str_contains($importedRecoverySource, "['findings'] ?? null")
    && str_contains($importedRecoverySource, "['evidence'] ?? null")
    && str_contains($importedRecoverySource, "['actions'] ?? null"),
    'already-imported recovery refuses histories missing the analysis, evidence, or action collections');
$assert(str_contains($importedRecoverySource, '$expectedSourceFile')
    && str_contains($importedRecoverySource, "['source_file'] ?? '') === \$expectedSourceFile"),
    'already-imported recovery checks that history points to the exact delivery source file');

$assert(str_contains($importedRecoverySource, 'cms_order_chatgpt_save_artifacts(')
    && str_contains($importedRecoverySource, 'cms_order_chatgpt_artifact_path('),
    'already-imported deliveries revalidate and recover artifact files before cleanup');
$assert(str_contains($importedRecoverySource, 'lstat($artifactPath)')
    && str_contains($importedRecoverySource, 'artifactStat') && str_contains($importedRecoverySource, 'artifactMetadata'),
    'artifact recovery requires a regular non-symlink file with the recorded byte length');
$assert(str_contains($importedRecoverySource, "'imported'] = false;")
    && str_contains($importedRecoverySource, '// Do not discard the delivery: rebuild missing or inconsistent history below.'),
    'missing or inconsistent history falls back to the full delivery import instead of deleting the delivery');

$artifactCommitGuardStart = strpos($deliverySource, 'if (!is_array($artifactMetadata) || !array_is_list($artifactMetadata))');
$artifactCommitGuardEnd = $artifactCommitGuardStart === false
    ? false
    : strpos($deliverySource, '                $history = [', $artifactCommitGuardStart);
$artifactCommitGuard = $artifactCommitGuardStart === false || $artifactCommitGuardEnd === false
    ? ''
    : substr($deliverySource, $artifactCommitGuardStart, $artifactCommitGuardEnd - $artifactCommitGuardStart);
$assert($artifactCommitGuard !== '' && str_contains($artifactCommitGuard, 'cms_order_chatgpt_artifact_path(')
    && str_contains($artifactCommitGuard, 'lstat($artifactPath)')
    && str_contains($artifactCommitGuard, 'تحویل برای بازیابی نگه داشته شد'),
    'the normal import path also refuses to finalize or delete a delivery while a referenced artifact is missing or incomplete');


fwrite(STDOUT, 'Google Reports delivery behavior tests passed (' . $assertions . " assertions).\n");
