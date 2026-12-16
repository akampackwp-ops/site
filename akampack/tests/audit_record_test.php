<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/audit_record.php';

$labels = [
    'login_success' => 'ورود موفق',
    'user_created' => 'ساخت کاربر',
];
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

echo 'Audit record tests passed (' . count($cases) . " cases).\n";
