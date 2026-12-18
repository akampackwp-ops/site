<?php
declare(strict_types=1);

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Convert a Gregorian date to the Jalali calendar without requiring ext-intl.
 */
function app_gregorian_to_jalali(int $gy, int $gm, int $gd): array
{
    $gDaysInMonth = [0, 31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    $gy2 = $gm > 2 ? $gy + 1 : $gy;

    $days = 355666
        + (365 * $gy)
        + intdiv($gy2 + 3, 4)
        - intdiv($gy2 + 99, 100)
        + intdiv($gy2 + 399, 400)
        + $gd;

    for ($i = 1; $i < $gm; $i++) {
        $days += $gDaysInMonth[$i];
    }

    $jy = -1595 + (33 * intdiv($days, 12053));
    $days %= 12053;
    $jy += 4 * intdiv($days, 1461);
    $days %= 1461;

    if ($days > 365) {
        $jy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }

    if ($days < 186) {
        $jm = 1 + intdiv($days, 31);
        $jd = 1 + ($days % 31);
    } else {
        $jm = 7 + intdiv($days - 186, 30);
        $jd = 1 + (($days - 186) % 30);
    }

    return [$jy, $jm, $jd];
}

/**
 * Format a database datetime as Jalali date/time with Persian digits.
 * DATETIME values are interpreted as Tehran local time, matching the app database convention.
 */
function app_format_jalali_datetime(?string $value, bool $includeTime = true): string
{
    $value = trim((string) $value);
    if ($value === '' || $value === '0000-00-00 00:00:00' || $value === '0000-00-00') {
        return '—';
    }

    try {
        $timezone = new DateTimeZone('Asia/Tehran');
        $date = new DateTimeImmutable($value, $timezone);
        $date = $date->setTimezone($timezone);
    } catch (Throwable $e) {
        return app_persian_digits($value);
    }

    [$jy, $jm, $jd] = app_gregorian_to_jalali(
        (int) $date->format('Y'),
        (int) $date->format('n'),
        (int) $date->format('j')
    );

    $formatted = sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
    if ($includeTime) {
        $formatted .= ' ' . $date->format('H:i');
    }

    return app_persian_digits($formatted);
}

function app_persian_digits(string $value): string
{
    return strtr($value, [
        '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
        '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
    ]);
}
