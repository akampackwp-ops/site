<?php
declare(strict_types=1);

/**
 * Validate and normalize one private JSONL audit record for display.
 *
 * The reader accepts only the exact schema emitted by the audit writer.
 * Unknown keys and malformed references are rejected rather than rendered.
 *
 * @param array<string, string> $eventLabels
 * @return array{time:string,event:string,user_ref:string,ip_ref:string}|null
 */
function cms_audit_record_normalize(mixed $record, array $eventLabels, string $selectedMonth): ?array
{
    if (preg_match('/\\A[0-9]{4}-(0[1-9]|1[0-2])\\z/D', $selectedMonth) !== 1
        || !is_array($record)
        || count($record) !== 4
        || !array_key_exists('time', $record)
        || !array_key_exists('event', $record)
        || !array_key_exists('user_ref', $record)
        || !array_key_exists('ip_ref', $record)
        || !is_string($record['time'])
        || !is_string($record['event'])
        || !array_key_exists($record['event'], $eventLabels)) {
        return null;
    }

    if (preg_match('/\\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\\z/D', $record['time']) !== 1
        || substr($record['time'], 0, 7) !== $selectedMonth) {
        return null;
    }

    try {
        $timestamp = DateTimeImmutable::createFromFormat(
            '!Y-m-d\\TH:i:s\\Z',
            $record['time'],
            new DateTimeZone('UTC')
        );
        $dateErrors = DateTimeImmutable::getLastErrors();
    } catch (Throwable) {
        return null;
    }
    if (!$timestamp instanceof DateTimeImmutable
        || ($dateErrors !== false
            && ($dateErrors['warning_count'] !== 0 || $dateErrors['error_count'] !== 0))
        || $timestamp->format('Y-m-d\\TH:i:s\\Z') !== $record['time']) {
        return null;
    }

    foreach (['user_ref', 'ip_ref'] as $referenceKey) {
        $reference = $record[$referenceKey];
        if ($reference !== null
            && (!is_string($reference)
                || preg_match('/\\A[a-f0-9]{64}\\z/D', $reference) !== 1)) {
            return null;
        }
    }

    return [
        'time' => $record['time'],
        'event' => $eventLabels[$record['event']],
        'user_ref' => $record['user_ref'] ?? '—',
        'ip_ref' => $record['ip_ref'] ?? '—',
    ];
}


/**
 * Best-effort release of a shared audit reader handle.
 *
 * @param resource $handle
 */
function cms_audit_record_close_handle($handle): bool
{
    if (!is_resource($handle)) {
        return true;
    }

    $unlocked = false;
    try {
        $unlocked = @flock($handle, LOCK_UN);
    } catch (Throwable) {
        $unlocked = false;
    }

    $closed = false;
    try {
        $closed = @fclose($handle);
    } catch (Throwable) {
        $closed = false;
    }

    return $unlocked && $closed;
}
