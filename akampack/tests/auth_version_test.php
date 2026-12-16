<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth_version.php';

$normalizationCases = [
    ['positive integer', 1, 1],
    ['positive decimal string', '42', 42],
    ['large positive integer', 2147483647, 2147483647],
    ['zero integer', 0, null],
    ['zero string', '0', null],
    ['negative integer', -1, null],
    ['negative string', '-2', null],
    ['fractional number', 1.5, null],
    ['fractional string', '1.0', null],
    ['leading zero string', '07', null],
    ['signed positive string', '+7', null],
    ['whitespace string', ' 7', null],
    ['exponent string', '7e0', null],
    ['unsigned integer overflow', '18446744073709551615', null],
    ['empty string', '', null],
    ['null', null, null],
    ['array', [1], null],
    ['boolean', true, null],
];

foreach ($normalizationCases as [$label, $input, $expected]) {
    $actual = cms_auth_version_normalize($input);
    if ($actual !== $expected) {
        throw new RuntimeException('Normalization test failed: ' . $label);
    }
}

$matchingCases = [
    ['same integer versions', 7, 7, true],
    ['integer and database string', 7, '7', true],
    ['different versions', 7, 8, false],
    ['missing account version', null, 7, false],
    ['missing session version', 7, null, false],
    ['zero session version', 7, 0, false],
    ['negative account version', -1, 7, false],
    ['array session version', 7, [7], false],
];

foreach ($matchingCases as [$label, $account, $session, $expected]) {
    $actual = cms_auth_version_matches($account, $session);
    if ($actual !== $expected) {
        throw new RuntimeException('Comparison test failed: ' . $label);
    }
}

echo 'Authentication version tests passed (' .
    (count($normalizationCases) + count($matchingCases)) . " cases).\n";
