<?php
declare(strict_types=1);

/**
 * Normalize a database/session authentication version.
 *
 * Only positive integer values and their canonical decimal string form are
 * accepted. Invalid, zero, negative, fractional and non-scalar values fail
 * closed.
 */
function cms_auth_version_normalize(mixed $value): ?int
{
    if (!is_int($value) && !is_string($value)) {
        return null;
    }
    if (is_string($value) && preg_match('/\\A[1-9][0-9]*\\z/D', $value) !== 1) {
        return null;
    }

    $version = filter_var($value, FILTER_VALIDATE_INT);
    if ($version === false || $version < 1) {
        return null;
    }

    return $version;
}

/**
 * Compare the account version with the version captured by the session.
 */
function cms_auth_version_matches(mixed $accountVersion, mixed $sessionVersion): bool
{
    $account = cms_auth_version_normalize($accountVersion);
    $session = cms_auth_version_normalize($sessionVersion);

    return $account !== null && $session !== null && $account === $session;
}
