<?php
declare(strict_types=1);

/**
 * Convert a Gregorian date to the Solar Hijri calendar.
 */
function cms_content_admin_gregorian_to_jalali(int $gy, int $gm, int $gd): array
{
    $monthDays = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    $jy = $gy > 1600 ? 979 : 0;
    $gy -= $gy > 1600 ? 1600 : 621;
    $gy2 = $gm > 2 ? $gy + 1 : $gy;
    $days = 365 * $gy
        + intdiv($gy2 + 3, 4)
        - intdiv($gy2 + 99, 100)
        + intdiv($gy2 + 399, 400)
        - 80 + $gd + $monthDays[$gm - 1];
    $jy += 33 * intdiv($days, 12053);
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
 * Convert a Solar Hijri date to Gregorian and reject invalid calendar days.
 */
function cms_content_admin_jalali_to_gregorian(int $jy, int $jm, int $jd): array
{
    if ($jy < 1200 || $jy > 1600 || $jm < 1 || $jm > 12 || $jd < 1 || $jd > 31) {
        throw new InvalidArgumentException('تاریخ شمسی معتبر نیست.');
    }
    $year = $jy + 1595;
    $days = -355668 + (365 * $year) + (intdiv($year, 33) * 8)
        + intdiv(($year % 33) + 3, 4) + $jd;
    $days += $jm < 7 ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186;

    $gy = 400 * intdiv($days, 146097);
    $days %= 146097;
    if ($days > 36524) {
        $gy += 100 * intdiv(--$days, 36524);
        $days %= 36524;
        if ($days >= 365) {
            $days++;
        }
    }
    $gy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $gy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }
    $gd = $days + 1;
    $monthLengths = [
        31,
        (($gy % 4 === 0 && $gy % 100 !== 0) || $gy % 400 === 0) ? 29 : 28,
        31, 30, 31, 30, 31, 31, 30, 31, 30, 31,
    ];
    $gm = 1;
    foreach ($monthLengths as $length) {
        if ($gd <= $length) {
            break;
        }
        $gd -= $length;
        $gm++;
    }
    [$checkYear, $checkMonth, $checkDay] = cms_content_admin_gregorian_to_jalali($gy, $gm, $gd);
    if ($checkYear !== $jy || $checkMonth !== $jm || $checkDay !== $jd) {
        throw new InvalidArgumentException('روز واردشده در تقویم شمسی وجود ندارد.');
    }
    return [$gy, $gm, $gd];
}

/** Format a UTC database timestamp as a Persian Solar Hijri date and Tehran time. */
function cms_content_admin_tehran_datetime(mixed $value): string
{
    if (!is_string($value) || trim($value) === '') {
        return '—';
    }
    try {
        $date = (new DateTimeImmutable($value, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('Asia/Tehran'));
        [$year, $month, $day] = cms_content_admin_gregorian_to_jalali(
            (int) $date->format('Y'),
            (int) $date->format('n'),
            (int) $date->format('j')
        );
        $formatted = sprintf('%04d/%02d/%02d  |  %s', $year, $month, $day, $date->format('H:i'));
        return strtr($formatted, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    } catch (Throwable) {
        return '—';
    }
}

/** Format a UTC publication timestamp for an editable Tehran-local Solar Hijri field. */
function cms_content_admin_tehran_datetime_input(mixed $value): string
{
    $date = is_string($value) && trim($value) !== ''
        ? new DateTimeImmutable($value, new DateTimeZone('UTC'))
        : new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $date = $date->setTimezone(new DateTimeZone('Asia/Tehran'));
    [$year, $month, $day] = cms_content_admin_gregorian_to_jalali(
        (int) $date->format('Y'),
        (int) $date->format('n'),
        (int) $date->format('j')
    );
    $formatted = sprintf('%04d/%02d/%02d %s', $year, $month, $day, $date->format('H:i'));
    return strtr($formatted, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
}

/** Parse a Persian or Latin Solar Hijri date/time and return a UTC SQL timestamp. */
function cms_content_admin_jalali_datetime_to_utc(mixed $value): string
{
    if (!is_string($value) || strlen($value) > 40 || preg_match('//u', $value) !== 1) {
        throw new InvalidArgumentException('تاریخ و ساعت شمسی معتبر نیست.');
    }
    $digits = strtr(trim($value), [
        '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
        '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
    ]);
    if (preg_match('/\\A([0-9]{4})\\/([0-9]{2})\\/([0-9]{2})\\s+([0-9]{2}):([0-9]{2})\\z/D', $digits, $matches) !== 1) {
        throw new InvalidArgumentException('تاریخ را به شکل سال/ماه/روز ساعت:دقیقه وارد کنید.');
    }
    $year = (int) $matches[1];
    $month = (int) $matches[2];
    $day = (int) $matches[3];
    $hour = (int) $matches[4];
    $minute = (int) $matches[5];
    if ($hour > 23 || $minute > 59) {
        throw new InvalidArgumentException('ساعت یا دقیقه معتبر نیست.');
    }
    [$gy, $gm, $gd] = cms_content_admin_jalali_to_gregorian($year, $month, $day);
    $local = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i',
        sprintf('%04d-%02d-%02d %02d:%02d', $gy, $gm, $gd, $hour, $minute),
        new DateTimeZone('Asia/Tehran')
    );
    $errors = DateTimeImmutable::getLastErrors();
    if ($local === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
        throw new InvalidArgumentException('تاریخ و ساعت شمسی معتبر نیست.');
    }
    return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

require_once __DIR__ . '/content_repository.php';
require_once __DIR__ . '/content_renderer.php';

/** Stop article administration safely until the registered category migration is applied. */
function cms_content_admin_require_category_schema(PDO $pdo, array $actor): void
{
    if (cms_content_category_schema_ready($pdo)) return;

    http_response_code(503);
    $adminUser = $actor;
    $activeSection = 'articles';
    $adminTitle = 'دسته‌بندی مقالات';
    ?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>نیاز به به‌روزرسانی دیتابیس</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin.css')) ?>">
</head>
<body>
<?php require dirname(__DIR__) . '/admin/layout-start.php'; ?>
<main>
<section class="empty" role="alert">
<h1>به‌روزرسانی دیتابیس برای دسته‌بندی مقالات</h1>
<p>جدول‌های دسته‌بندی در دیتابیس فعلی وجود ندارند. برای جلوگیری از خطای SQL، این بخش تا اجرای مهاجرت دیتابیس غیرفعال است؛ هیچ اطلاعاتی حذف نمی‌شود.</p>
<p>ابتدا در CMD ویندوز، اجرای آزمایشی را انجام بده:</p>
<pre dir="ltr">C:\xampp\php\php.exe C:\xampp\htdocs\akampack\bin\migrate.php</pre>
<p>اگر مهاجرت 018 در فهرست Pending بود و خطایی گزارش نشد، آن را اجرا کن:</p>
<pre dir="ltr">C:\xampp\php\php.exe C:\xampp\htdocs\akampack\bin\migrate.php --apply</pre>
<p>پس از اجرای موفق، صفحه را تازه‌سازی کن.</p>
<p>اگر مهاجرت 018 در فهرست Pending نبود یا اجرای آزمایشی خطا داد، خروجی CMD را بفرست؛ SQL را دستی اجرا نکن.</p>
</section>
</main>
<?php require dirname(__DIR__) . '/admin/layout-end.php'; ?>
</body>
</html><?php
    exit;
}

/**
 * Decode a bounded JSON object for the private content repository.
 * Object/list identity is checked before conversion to PHP arrays.
 */
function cms_content_admin_decode_source(mixed $source): array
{
    if (!is_string($source) || $source === '' || strlen($source) > 5242880
        || preg_match('//u', $source) !== 1) {
        throw new InvalidArgumentException('Content JSON source is missing, invalid or oversized.');
    }

    try {
        $decoded = json_decode($source, false, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new InvalidArgumentException('Content JSON syntax is invalid.', 0, $exception);
    }
    if (!$decoded instanceof stdClass || get_object_vars($decoded) === []) {
        throw new InvalidArgumentException('Content source root must be a non-empty JSON object.');
    }

    if (property_exists($decoded, 'sections') && !is_array($decoded->sections)) {
        throw new InvalidArgumentException('Content sections must be an ordered JSON array.');
    }

    $convert = static function (mixed $value) use (&$convert): mixed {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            $result = [];
            foreach ($properties as $key => $child) {
                $result[$key] = $convert($child);
            }
            return $result;
        }
        if (is_array($value)) {
            return array_map($convert, $value);
        }
        return $value;
    };

    $document = $convert($decoded);
    if (!is_array($document) || $document === [] || array_is_list($document)) {
        throw new InvalidArgumentException('Content source object keys are not supported.');
    }

    if (array_key_exists('template_assets', $document)
        && !in_array($document['template_assets'], [null, 'akampack-home'], true)) {
        throw new InvalidArgumentException('Trusted content asset profile is not supported.');
    }
    $nodes = 0;
    if (!cms_content_json_validate_value($document, 0, $nodes)) {
        throw new InvalidArgumentException('Content JSON contains unsupported or oversized values.');
    }
    if (array_key_exists('featured_image', $document) && $document['featured_image'] !== null) {
        $featured = $document['featured_image'];
        if (!is_array($featured) || array_is_list($featured)
            || array_diff(array_keys($featured), ['id', 'url', 'alt_text']) !== []
            || !is_string($featured['id'] ?? null)
            || preg_match('/\\A[0-9A-HJKMNP-TV-Z]{26}\\z/D', $featured['id']) !== 1
            || !is_string($featured['url'] ?? null)
            || !is_string($featured['alt_text'] ?? null)
            || strlen($featured['alt_text']) > 500
            || preg_match('//u', $featured['alt_text']) !== 1) {
            throw new InvalidArgumentException('Featured image metadata is invalid.');
        }
        $basePath = rtrim(defined('CMS_BASE_PATH') ? CMS_BASE_PATH : '', '/');
        $expectedUrl = $basePath . '/media.php?id=' . rawurlencode($featured['id']);
        // Older content may still carry the former /akampack installation prefix.
        // Accept only that exact legacy route, then canonicalize it in memory so
        // the next successful save persists the current installation URL.
        $legacyUrl = $basePath === '' ? '/akampack' . $expectedUrl : '';
        if ($featured['url'] !== $expectedUrl && ($legacyUrl === '' || $featured['url'] !== $legacyUrl)) {
            throw new InvalidArgumentException('Featured image URL does not match its media identifier.');
        }
        $document['featured_image']['url'] = $expectedUrl;
    }

    if (array_key_exists('sections', $document)
        && (!is_array($document['sections']) || !array_is_list($document['sections']))) {
        throw new InvalidArgumentException('Content sections must be an ordered JSON array.');
    }


    if (isset($document['sections'])) {
        if (!is_array($document['sections']) || !array_is_list($document['sections']) || count($document['sections']) > 50) {
            throw new InvalidArgumentException('Content sections must be an ordered list of at most 50 sections.');
        }
        $allowedSectionKeys = ['type', 'eyebrow', 'heading', 'body', 'image_url', 'image_alt', 'image_caption', 'video_url', 'video_poster', 'image_position', 'palette', 'items', 'columns', 'html'];
        foreach ($document['sections'] as $section) {
            if (!is_array($section) || array_is_list($section) || !isset($section['type'])
                || !is_string($section['type']) || !in_array($section['type'], ['hero', 'text', 'image_text', 'cards', 'html'], true)
                || array_diff(array_keys($section), $allowedSectionKeys) !== []) {
                throw new InvalidArgumentException('Content section structure is not supported.');
            }
            if ($section['type'] === 'html') {
                if (!isset($section['html']) || !is_string($section['html']) || $section['html'] === ''
                    || strlen($section['html']) > 1048576 || preg_match('//u', $section['html']) !== 1) {
                    throw new InvalidArgumentException('HTML section source is missing, invalid or oversized.');
                }
                if (array_diff(array_keys($section), ['type', 'html']) !== []) {
                    throw new InvalidArgumentException('HTML sections cannot contain structured section fields.');
                }
                continue;
            }
            if (array_key_exists('html', $section)) {
                throw new InvalidArgumentException('HTML source is only supported by HTML sections.');
            }
            foreach (['eyebrow' => 120, 'heading' => 360, 'body' => 20000, 'image_url' => 2048, 'image_alt' => 500, 'image_caption' => 1000, 'video_url' => 2048, 'video_poster' => 2048] as $field => $limit) {
                if (array_key_exists($field, $section) && (!is_string($section[$field])
                    || strlen($section[$field]) > $limit || preg_match('//u', $section[$field]) !== 1)) {
                    throw new InvalidArgumentException('Content section text is invalid or oversized.');
                }
            }
            if (isset($section['palette']) && (!is_string($section['palette']) || !in_array($section['palette'], ['light', 'muted', 'dark'], true))) {
                throw new InvalidArgumentException('Content section palette is not supported.');
            }
            if (isset($section['image_position']) && (!is_string($section['image_position']) || !in_array($section['image_position'], ['left', 'right'], true))) {
                throw new InvalidArgumentException('Content section image position is not supported.');
            }
            if (!empty($section['image_url'])) {
                $imageUrl = $section['image_url'];
                if (!is_string($imageUrl) || !cms_content_render_image_url_is_valid($imageUrl)) {
                    throw new InvalidArgumentException('Content image URL must be a local path or HTTPS URL.');
                }
            }
            foreach (['video_url', 'video_poster'] as $mediaField) {
                if (!empty($section[$mediaField])
                    && !cms_content_render_image_url_is_valid($section[$mediaField])) {
                    throw new InvalidArgumentException('Content video and poster URLs must be local paths or HTTPS URLs.');
                }
            }
            $hasVideo = !empty($section['video_url']);
            $hasPoster = !empty($section['video_poster']);
            $hasImage = !empty($section['image_url']);
            $hasCaption = !empty($section['image_caption']);
            if ($hasPoster && !$hasVideo) {
                throw new InvalidArgumentException('A video poster requires a video URL.');
            }
            if ($hasVideo && $hasImage) {
                throw new InvalidArgumentException('A section cannot contain both image and video media.');
            }
            if (!in_array($section['type'], ['hero', 'image_text'], true)
                && ($hasVideo || $hasPoster || $hasImage || $hasCaption)) {
                throw new InvalidArgumentException('Section media is only supported by hero and image-text sections.');
            }
            if (isset($section['image_caption']) && $section['image_caption'] !== '' && ($section['type'] !== 'image_text' || empty($section['image_url']))) {
                throw new InvalidArgumentException('Image captions require an image-text section with an image URL.');
            }
            if ($section['type'] !== 'cards' && array_key_exists('items', $section)) {
                throw new InvalidArgumentException('Card items are only supported by card sections.');
            }
            if ($section['type'] !== 'cards' && array_key_exists('columns', $section)) {
                throw new InvalidArgumentException('Card columns are only supported by card sections.');
            }
            if ($section['type'] === 'cards') {
                if (isset($section['columns']) && (!is_int($section['columns']) || !in_array($section['columns'], [2, 3, 4], true))) {
                    throw new InvalidArgumentException('Card column count is not supported.');
                }
                $items = $section['items'] ?? null;
                if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 6) {
                    throw new InvalidArgumentException('Card sections require one to six ordered items.');
                }
                foreach ($items as $item) {
                    if (!is_array($item) || array_is_list($item) || array_diff(array_keys($item), ['title', 'body']) !== []
                        || !isset($item['title'], $item['body']) || !is_string($item['title']) || !is_string($item['body'])
                        || strlen($item['title']) > 240 || strlen($item['body']) > 3000
                        || preg_match('//u', $item['title']) !== 1 || preg_match('//u', $item['body']) !== 1) {
                        throw new InvalidArgumentException('Card item text is invalid or oversized.');
                    }
                }
            }
        }
    }

    return $document;
}


/**
 * Ensure a featured image references an existing image record, not a video or arbitrary identifier.
 */
/**
 * Validate local section media against the media library record and its stored MIME type.
 * External HTTPS media remains supported; local paths must resolve to a registered media item.
 */
function cms_content_admin_validate_section_media(PDO $pdo, array $document): void
{
    $basePath = defined('CMS_BASE_PATH') ? rtrim((string) CMS_BASE_PATH, '/') : '';
    $publicPrefix = $basePath . '/media/';
    $legacyPath = $basePath . '/media.php';
    $lookupByName = $pdo->prepare(
        'SELECT mime_type FROM media_items WHERE stored_name = :stored_name LIMIT 1'
    );
    $lookupById = $pdo->prepare(
        'SELECT mime_type FROM media_items WHERE public_id = :public_id LIMIT 1'
    );

    foreach (($document['sections'] ?? []) as $section) {
        foreach ([
            'video_url' => ['video/mp4', 'video/webm'],
            'video_poster' => ['image/jpeg', 'image/png', 'image/webp'],
        ] as $field => $allowedMimeTypes) {
            $url = $section[$field] ?? '';
            if ($url === '') {
                continue;
            }
            if (!is_string($url)) {
                throw new InvalidArgumentException('Section media URL must be a string.');
            }

            $parts = parse_url($url);
            if (!is_array($parts)) {
                throw new InvalidArgumentException('Section media URL is malformed.');
            }
            if (isset($parts['scheme'])) {
                if (strtolower((string) $parts['scheme']) !== 'https'
                    || isset($parts['user'])
                    || isset($parts['pass'])) {
                    throw new InvalidArgumentException('External section media must use HTTPS.');
                }
                continue;
            }

            $mimeType = false;
            $path = (string) ($parts['path'] ?? '');
            if (str_starts_with($path, $publicPrefix)
                && !isset($parts['query'])
                && !isset($parts['fragment'])) {
                $encodedName = substr($path, strlen($publicPrefix));
                $storedName = rawurldecode($encodedName);
                if ($storedName === ''
                    || str_contains($storedName, '/')
                    || str_contains($storedName, '\\')
                    || str_contains($storedName, "\\0")
                    || $storedName === '.'
                    || $storedName === '..'
                    || rawurlencode($storedName) !== $encodedName) {
                    throw new InvalidArgumentException('Section media path is invalid.');
                }
                $lookupByName->execute(['stored_name' => $storedName]);
                $mimeType = $lookupByName->fetchColumn();
            } elseif ($path === $legacyPath && isset($parts['query']) && !isset($parts['fragment'])) {
                parse_str((string) $parts['query'], $query);
                if (count($query) !== 1 || !is_string($query['id'] ?? null) || $query['id'] === '') {
                    throw new InvalidArgumentException('Legacy section media identifier is invalid.');
                }
                $lookupById->execute(['public_id' => $query['id']]);
                $mimeType = $lookupById->fetchColumn();
            } else {
                throw new InvalidArgumentException('Local section media must reference the public media library.');
            }

            if (!is_string($mimeType) || !in_array($mimeType, $allowedMimeTypes, true)) {
                throw new InvalidArgumentException(
                    $field === 'video_url'
                        ? 'Section video must reference an existing MP4 or WebM media record.'
                        : 'Section poster must reference an existing JPEG, PNG or WebP media record.'
                );
            }
        }
    }
}

function cms_content_admin_validate_featured_image(PDO $pdo, array $document): void
{
    $featured = $document['featured_image'] ?? null;
    if ($featured === null) {
        return;
    }
    if (!is_array($featured) || !is_string($featured['id'] ?? null)) {
        throw new InvalidArgumentException('Featured image metadata is invalid.');
    }

    $statement = $pdo->prepare(
        'SELECT mime_type FROM media_items WHERE public_id = :public_id LIMIT 1'
    );
    $statement->execute(['public_id' => $featured['id']]);
    $mimeType = $statement->fetchColumn();
    if (!is_string($mimeType) || !in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        throw new InvalidArgumentException('Featured image must reference an existing image media record.');
    }
}


/**
 * Store a short-lived, allowlisted content-management notice in the authenticated
 * session. User input is never accepted as a notice code or display text.
 */
function cms_content_admin_flash_set(array &$session, string $code, ?int $now = null): void
{
    if (!in_array($code, ['created', 'updated', 'archived', 'restored', 'published', 'unpublished', 'deleted', 'bulk_completed', 'bulk_partial'], true)) {
        throw new InvalidArgumentException('Content notice code is not allowed.');
    }
    $session['cms_content_notice'] = [
        'code' => $code,
        'expires_at' => ($now ?? time()) + 120,
    ];
}

/**
 * Consume the one-time notice. Invalid, expired and malformed values are erased.
 */
function cms_content_admin_flash_take(array &$session, ?int $now = null): ?string
{
    $notice = $session['cms_content_notice'] ?? null;
    unset($session['cms_content_notice']);
    if (!is_array($notice)
        || !isset($notice['code'], $notice['expires_at'])
        || !is_string($notice['code'])
        || !in_array($notice['code'], ['created', 'updated', 'archived', 'restored', 'published', 'unpublished', 'deleted', 'bulk_completed', 'bulk_partial'], true)
        || !is_int($notice['expires_at'])
        || $notice['expires_at'] <= ($now ?? time())) {
        return null;
    }
    return $notice['code'];
}
