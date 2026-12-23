<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/audit_record.php';

$labels = [
    'login_success' => 'ورود موفق',
    'user_created' => 'ساخت کاربر',
];

$auditPage = file_get_contents(dirname(__DIR__) . '/admin/audit.php');
$writer = file_get_contents(dirname(__DIR__) . '/app/security_audit.php');
if (!is_string($auditPage) || !is_string($writer)) {
    throw new RuntimeException('Could not inspect audit event registration.');
}
$recentEvents = [
    'media_upload_success',
    'media_alt_updated',
    'content_published_updated',
    'content_status_changed_to_draft',
    'content_deleted',
    'content_bulk_action',
    'media_deleted',
    'media_management_csrf_rejected',
    'menu_management_csrf_rejected',
    'menu_created',
    'menu_status_changed',
    'menu_item_created',
    'menu_item_updated',
    'menu_item_deleted',
    'menu_deleted',
    'menu_html_and_appearance_updated',
    'settings_management_csrf_rejected',
    'site_settings_updated',
];
foreach ($recentEvents as $event) {
    if (!str_contains($writer, "'" . $event . "'")
        || !str_contains($auditPage, "'" . $event . "' =>")) {
        throw new RuntimeException('Audit event is not visible in the admin log: ' . $event);
    }
}

$writerStart = strpos($writer, '$allowedEvents = [');
$pageStart = strpos($auditPage, '$eventLabels = [');
if ($writerStart === false || $pageStart === false) {
    throw new RuntimeException('Audit event registries could not be located.');
}
$writerEnd = strpos($writer, '];', $writerStart);
$pageEnd = strpos($auditPage, '];', $pageStart);
if ($writerEnd === false || $pageEnd === false) {
    throw new RuntimeException('Audit event registries are incomplete.');
}
$writerRegistry = substr($writer, $writerStart, $writerEnd - $writerStart);
$pageRegistry = substr($auditPage, $pageStart, $pageEnd - $pageStart);
preg_match_all("/'([a-z][a-z0-9_]*)'/", $writerRegistry, $writerMatches);
preg_match_all("/'([a-z][a-z0-9_]*)'\\s*=>/", $pageRegistry, $pageMatches);
$writerEvents = $writerMatches[1] ?? [];
$pageEvents = $pageMatches[1] ?? [];
$sortedWriterEvents = $writerEvents;
$sortedPageEvents = $pageEvents;
sort($sortedWriterEvents);
sort($sortedPageEvents);
if (count($writerEvents) !== count(array_unique($writerEvents))
    || count($pageEvents) !== count(array_unique($pageEvents))
    || $sortedWriterEvents !== $sortedPageEvents) {
    throw new RuntimeException('Audit writer events and admin labels must match exactly without duplicates.');
}
$validReference = str_repeat('a', 64);
$valid = [
    'time' => '2026-12-17T10:20:30Z',
    'event' => 'login_success',
    'user_ref' => $validReference,
    'ip_ref' => str_repeat('b', 64),
];

$cases = [
    ['valid complete record', $valid, '2026-12', true],
    ['valid null references', array_replace($valid, ['user_ref' => null, 'ip_ref' => null]), '2026-12', true],
    ['valid leap day', array_replace($valid, ['time' => '2024-02-29T00:00:00Z']), '2024-02', true],
    ['wrong selected month', $valid, '2026-11', false],
    ['unknown event', array_replace($valid, ['event' => 'unknown']), '2026-12', false],
    ['missing event', array_diff_key($valid, ['event' => true]), '2026-12', false],
    ['missing user reference', array_diff_key($valid, ['user_ref' => true]), '2026-12', false],
    ['unexpected field', $valid + ['extra' => 'value'], '2026-12', false],
    ['invalid month selector', $valid, '2026-13', false],
    ['invalid month in timestamp', array_replace($valid, ['time' => '2026-13-01T00:00:00Z']), '2026-13', false],
    ['impossible calendar date', array_replace($valid, ['time' => '2026-02-30T00:00:00Z']), '2026-02', false],
    ['non leap day', array_replace($valid, ['time' => '2025-02-29T00:00:00Z']), '2025-02', false],
    ['missing zero padding', array_replace($valid, ['time' => '2026-2-01T00:00:00Z']), '2026-02', false],
    ['timezone offset', array_replace($valid, ['time' => '2026-12-17T10:20:30+00:00']), '2026-12', false],
    ['fractional seconds', array_replace($valid, ['time' => '2026-12-17T10:20:30.000Z']), '2026-12', false],
    ['array timestamp', array_replace($valid, ['time' => ['2026-12-17']]), '2026-12', false],
    ['null byte timestamp', array_replace($valid, ['time' => "2026-12-17T10:20:30Z\0"]), '2026-12', false],
    ['uppercase digest', array_replace($valid, ['user_ref' => str_repeat('A', 64)]), '2026-12', false],
    ['short digest', array_replace($valid, ['user_ref' => 'abc']), '2026-12', false],
    ['array digest', array_replace($valid, ['ip_ref' => [$validReference]]), '2026-12', false],
    ['integer digest', array_replace($valid, ['ip_ref' => 123]), '2026-12', false],
    ['null reference allowed', array_replace($valid, ['user_ref' => null, 'ip_ref' => null]), '2026-12', true],
    ['noncanonical selected month', $valid, '02026-12', false],

    ['empty record', [], '2026-12', false],
    ['scalar record', 'not-an-object', '2026-12', false],
    ['too few schema fields', array_diff_key($valid, ['ip_ref' => true]), '2026-12', false],
    ['empty event name', array_replace($valid, ['event' => '']), '2026-12', false],
    ['empty user digest', array_replace($valid, ['user_ref' => '']), '2026-12', false],
    ['invalid IP digest characters', array_replace($valid, ['ip_ref' => str_repeat('g', 64)]), '2026-12', false],
    ['hour outside range', array_replace($valid, ['time' => '2026-12-17T24:00:00Z']), '2026-12', false],
    ['minute outside range', array_replace($valid, ['time' => '2026-12-17T10:60:00Z']), '2026-12', false],
    ['second outside range', array_replace($valid, ['time' => '2026-12-17T10:20:60Z']), '2026-12', false],
    ['timestamp with trailing whitespace', array_replace($valid, ['time' => '2026-12-17T10:20:30Z ']), '2026-12', false],
];

foreach ($cases as [$label, $record, $month, $expected]) {
    $actual = cms_audit_record_normalize($record, $labels, $month);
    if (($actual !== null) !== $expected) {
        throw new RuntimeException('Audit record test failed: ' . $label);
    }
    if ($actual !== null
        && ($actual['event'] !== $labels[$record['event']]
            || $actual['time'] !== $record['time'])) {
        throw new RuntimeException('Audit record normalization failed: ' . $label);
    }
}


$cleanupCases = 0;
$cleanupAssert = static function (bool $condition, string $label) use (&$cleanupCases): void {
    $cleanupCases++;
    if (!$condition) {
        throw new RuntimeException('Audit handle cleanup test failed: ' . $label);
    }
};

$cleanupAssert(cms_audit_record_close_handle(null), 'null handle is harmless');
$cleanupAssert(cms_audit_record_close_handle('not-a-resource'), 'non-resource handle is harmless');

$tempPath = tempnam(sys_get_temp_dir(), 'cms-audit-reader-');
if (!is_string($tempPath)) {
    throw new RuntimeException('Could not create audit cleanup test file.');
}
try {
    $handle = fopen($tempPath, 'c+b');
    if (!is_resource($handle)) {
        throw new RuntimeException('Could not prepare shared audit cleanup handle.');
    }
    if (fwrite($handle, 'preserve-this-record') !== strlen('preserve-this-record') || !fflush($handle)) {
        throw new RuntimeException('Could not prepare audit cleanup file contents.');
    }
    if (!flock($handle, LOCK_SH)) {
        throw new RuntimeException('Could not prepare shared audit cleanup lock.');
    }
    $cleanupAssert(cms_audit_record_close_handle($handle), 'shared lock and file handle close successfully');
    $cleanupAssert(!is_resource($handle), 'successful cleanup closes the original handle');
    $cleanupAssert(file_get_contents($tempPath) === 'preserve-this-record', 'cleanup does not alter audit file contents');

    $exclusiveHandle = fopen($tempPath, 'c+b');
    $exclusiveLock = is_resource($exclusiveHandle) && flock($exclusiveHandle, LOCK_EX);
    $cleanupAssert($exclusiveLock, 'exclusive lock can be acquired after reader cleanup');
    if (is_resource($exclusiveHandle)) {
        cms_audit_record_close_handle($exclusiveHandle);
    }

    $closedHandle = fopen($tempPath, 'rb');
    if (!is_resource($closedHandle)) {
        throw new RuntimeException('Could not prepare already-closed handle test.');
    }
    fclose($closedHandle);
    $cleanupAssert(cms_audit_record_close_handle($closedHandle), 'already-closed handle is harmless');
    $cleanupAssert(cms_audit_record_close_handle($closedHandle), 'repeated cleanup is harmless');
} finally {
    @unlink($tempPath);
}

$memoryHandle = fopen('php://memory', 'r+');
if (!is_resource($memoryHandle)) {
    throw new RuntimeException('Could not prepare non-lockable stream test.');
}
$memoryCleanupResult = cms_audit_record_close_handle($memoryHandle);
$cleanupAssert(!is_resource($memoryHandle), 'handle closes even when stream unlock is unsupported');
$cleanupAssert(is_bool($memoryCleanupResult), 'cleanup reports its unlock and close result explicitly');

echo 'Audit record tests passed (' . count($cases) . ' normalization cases, ' . $cleanupCases . " cleanup assertions).\n";
