<?php
declare(strict_types=1);

/**
 * In-memory validation primitives for portable page/article transfer files.
 * This module performs no filesystem, SQL, session, or network operations.
 */

const CMS_CONTENT_TRANSFER_FORMAT = 'kaveh-content-transfer';
const CMS_CONTENT_TRANSFER_VERSION = 1;
const CMS_CONTENT_TRANSFER_MAX_BYTES = 5_242_880;
const CMS_CONTENT_TRANSFER_MAX_NODES = 100000;
const CMS_CONTENT_TRANSFER_MAX_DEPTH = 32;
const CMS_CONTENT_TRANSFER_MAX_ERRORS = 100;

/** Build a bounded, stable Persian validation issue. */
function cms_content_transfer_issue(string $code, string $path, string $message, string $action): array
{
    return ['code' => $code, 'path' => $path, 'message' => $message, 'action' => $action];
}

/** Render a safe copyable report; no submitted values or internal paths are echoed. */
function cms_content_transfer_error_report(array $errors, int $additional = 0): string
{
    $lines = ['درون‌ریزی انجام نشد؛ محتوای قبلی بدون تغییر باقی ماند.'];
    foreach (array_slice($errors, 0, CMS_CONTENT_TRANSFER_MAX_ERRORS) as $error) {
        if (!is_array($error)) continue;
        $lines[] = '';
        $lines[] = 'کد خطا: ' . (string) ($error['code'] ?? 'schema.invalid');
        $lines[] = 'مسیر فایل: ' . (string) ($error['path'] ?? '$');
        $lines[] = 'شرح: ' . (string) ($error['message'] ?? 'ساختار فایل معتبر نیست.');
        $lines[] = 'اقدام پیشنهادی: ' . (string) ($error['action'] ?? 'فایل را اصلاح و دوباره بررسی کنید.');
    }
    if ($additional > 0) {
        $lines[] = '';
        $lines[] = 'تعداد خطاهای نمایش‌داده‌نشده: ' . $additional;
    }
    return implode("\n", $lines);
}

/** Check object keys without coercing JSON objects into arrays. */
function cms_content_transfer_object_keys(stdClass $value): array
{
    return array_keys(get_object_vars($value));
}

/** Validate generic decoded JSON limits, including finite numbers and UTF-8. */
function cms_content_transfer_walk(mixed $value, string $path, int $depth, int &$nodes, array &$errors): void
{
    if ($depth > CMS_CONTENT_TRANSFER_MAX_DEPTH) {
        $errors[] = cms_content_transfer_issue('json.depth_limit', $path, 'عمق ساختار JSON از ۳۲ سطح بیشتر است.', 'ساختار تو‌در‌تو را ساده‌تر کنید.');
        return;
    }
    $nodes++;
    if ($nodes > CMS_CONTENT_TRANSFER_MAX_NODES) {
        $errors[] = cms_content_transfer_issue('json.node_limit', $path, 'تعداد مقادیر JSON از ۱۰۰٬۰۰۰ مورد بیشتر است.', 'بخش‌های اضافی فایل را حذف و ساختار را دوباره بررسی کنید.');
        return;
    }
    if (is_string($value)) {
        if (preg_match('//u', $value) !== 1) {
            $errors[] = cms_content_transfer_issue('json.invalid_utf8', $path, 'متن این فیلد UTF-8 معتبر نیست.', 'فایل را با کدگذاری UTF-8 ذخیره کنید.');
        } elseif (strlen($value) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
            $errors[] = cms_content_transfer_issue('schema.limit', $path, 'اندازه متن این فیلد از حد مجاز بیشتر است.', 'مقدار این فیلد را کوتاه‌تر کنید.');
        }
        return;
    }
    if (is_float($value) && !is_finite($value)) {
        $errors[] = cms_content_transfer_issue('schema.unsupported_value', $path, 'عدد نامتناهی یا نامعتبر در فایل وجود دارد.', 'مقدار عددی را اصلاح کنید.');
        return;
    }
    if ($value instanceof stdClass) {
        foreach (get_object_vars($value) as $key => $child) {
            $childPath = $path . '.' . $key;
            cms_content_transfer_walk($child, $childPath, $depth + 1, $nodes, $errors);
            if (count($errors) >= CMS_CONTENT_TRANSFER_MAX_ERRORS) return;
        }
    } elseif (is_array($value)) {
        foreach ($value as $index => $child) {
            cms_content_transfer_walk($child, $path . '[' . $index . ']', $depth + 1, $nodes, $errors);
            if (count($errors) >= CMS_CONTENT_TRANSFER_MAX_ERRORS) return;
        }
    } elseif (!is_null($value) && !is_bool($value) && !is_int($value) && !is_float($value)) {
        $errors[] = cms_content_transfer_issue('schema.unsupported_value', $path, 'نوع داده این مقدار پشتیبانی نمی‌شود.', 'مقدار را به یکی از انواع استاندارد JSON تبدیل کنید.');
    }
}

/** Validate an explicit-offset ISO-8601 timestamp without accepting date overflow. */
function cms_content_transfer_timestamp_is_valid(mixed $value): bool
{
    if (!is_string($value)
        || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})\z/D', $value) !== 1) {
        return false;
    }
    try {
        $date = new DateTimeImmutable($value);
        return $date->format('Y-m-d\TH:i:sP') === substr($value, 0, 19) . (str_ends_with($value, 'Z') ? '+00:00' : substr($value, -6));
    } catch (Throwable) {
        return false;
    }
}

/** Validate required and unknown keys for a JSON object. */
function cms_content_transfer_check_keys(stdClass $object, array $required, array $allowed, string $path, array &$errors): void
{
    $keys = cms_content_transfer_object_keys($object);
    foreach ($required as $key) {
        if (!property_exists($object, $key)) {
            $errors[] = cms_content_transfer_issue('schema.required', $path . '.' . $key, 'فیلد الزامی در فایل وجود ندارد.', 'فیلد را مطابق قالب انتقال اضافه کنید.');
        }
    }
    foreach ($keys as $key) {
        if (!in_array($key, $allowed, true)) {
            $errors[] = cms_content_transfer_issue('schema.unknown_key', $path . '.' . $key, 'این فیلد در نسخه اول قالب انتقال پشتیبانی نمی‌شود.', 'فیلد ناشناخته را حذف کنید یا از قالب معتبر نسخه اول استفاده کنید.');
        }
    }
}

/** Count Unicode code points without requiring mbstring. */
function cms_content_transfer_unicode_length(string $value): int
{
    if (function_exists('mb_strlen')) return mb_strlen($value, 'UTF-8');
    $count = preg_match_all('/./us', $value);
    return $count === false ? PHP_INT_MAX : $count;
}

/** Validate the type-specific payload's outer structure and metadata bounds. */
function cms_content_transfer_validate_payload(stdClass $payload, string $type, array &$errors): void
{
    $required = $type === 'page'
        ? ['metadata', 'document', 'html']
        : ['metadata', 'document', 'html', 'categories'];
    cms_content_transfer_check_keys($payload, $required, $required, 'content', $errors);

    if (!(($payload->metadata ?? null) instanceof stdClass)) {
        $errors[] = cms_content_transfer_issue('schema.type', 'content.metadata', 'اطلاعات metadata باید یک شیء JSON باشد.', 'ساختار metadata را به شکل شیء JSON اصلاح کنید.');
    } else {
        $metaRequired = $type === 'article'
            ? ['title', 'slug', 'excerpt', 'seo_keyword', 'seo_title', 'seo_description', 'robots', 'published_at']
            : ['title', 'slug', 'excerpt', 'seo_keyword', 'seo_title', 'seo_description', 'robots'];
        cms_content_transfer_check_keys($payload->metadata, $metaRequired, $metaRequired, 'content.metadata', $errors);
        $limits = ['title' => 360, 'slug' => 190, 'excerpt' => 65535, 'seo_keyword' => 255, 'seo_title' => 360, 'seo_description' => 500];
        foreach ($limits as $field => $limit) {
            if (!property_exists($payload->metadata, $field)) continue;
            $value = $payload->metadata->{$field};
            if (!is_string($value) || ($field === 'excerpt' ? strlen($value) > $limit : (preg_match('//u', $value) !== 1 || cms_content_transfer_unicode_length($value) > $limit))) {
                $errors[] = cms_content_transfer_issue('schema.limit', 'content.metadata.' . $field, 'نوع یا طول این فیلد با محدودیت قالب سازگار نیست.', 'مقدار فیلد را اصلاح و در محدوده مجاز نگه دارید.');
            }
        }
        if (property_exists($payload->metadata, 'title')
            && (!is_string($payload->metadata->title) || trim($payload->metadata->title) === '')) {
            $errors[] = cms_content_transfer_issue('schema.limit', 'content.metadata.title', 'عنوان محتوا نمی‌تواند خالی باشد.', 'عنوان برگه یا مقاله را وارد کنید.');
        }
        if (property_exists($payload->metadata, 'slug')
            && (!is_string($payload->metadata->slug)
                || preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $payload->metadata->slug) !== 1)) {
            $errors[] = cms_content_transfer_issue('schema.unsupported_value', 'content.metadata.slug', 'ساختار نشانی یکتا (slug) معتبر نیست.', 'از حروف و اعداد و خط تیره بین واژه‌ها استفاده کنید.');
        }
        if (property_exists($payload->metadata, 'robots')
            && $payload->metadata->robots !== null
            && !in_array($payload->metadata->robots, ['index,follow', 'index,nofollow', 'noindex,follow', 'noindex,nofollow'], true)) {
            $errors[] = cms_content_transfer_issue('schema.unsupported_value', 'content.metadata.robots', 'مقدار robots پشتیبانی نمی‌شود.', 'یکی از مقادیر مجاز robots را انتخاب کنید یا null بفرستید.');
        }
        if ($type === 'article' && property_exists($payload->metadata, 'published_at')
            && $payload->metadata->published_at !== null
            && !cms_content_transfer_timestamp_is_valid($payload->metadata->published_at)) {
            $errors[] = cms_content_transfer_issue('schema.type', 'content.metadata.published_at', 'تاریخ انتشار باید زمان ISO 8601 همراه منطقه زمانی یا null باشد.', 'تاریخ را با منطقه زمانی صریح وارد کنید.');
        }
    }

    if (!(($payload->document ?? null) instanceof stdClass) || cms_content_transfer_object_keys($payload->document) === []) {
        $errors[] = cms_content_transfer_issue('schema.type', 'content.document', 'سند محتوا باید یک شیء JSON غیرخالی باشد.', 'سند ساختاریافته محتوا را بدون تبدیل به آرایه یا متن ارسال کنید.');
    } else {
        if (property_exists($payload->document, 'sections')) {
            if (!is_array($payload->document->sections) || !array_is_list($payload->document->sections)) {
                $errors[] = cms_content_transfer_issue('schema.type', 'content.document.sections', 'فهرست بخش‌ها باید آرایه مرتب JSON باشد.', 'sections را به شکل آرایه مرتب ارسال کنید.');
            } elseif (count($payload->document->sections) > 50) {
                $errors[] = cms_content_transfer_issue('schema.limit', 'content.document.sections', 'تعداد بخش‌های محتوا از ۵۰ مورد بیشتر است.', 'تعداد بخش‌ها را به ۵۰ مورد یا کمتر کاهش دهید.');
            } else {
                foreach ($payload->document->sections as $index => $section) {
                    if ($section instanceof stdClass && ($section->type ?? null) === 'html') {
                        if (!is_string($section->html ?? null) || $section->html === '' || strlen($section->html) > 1_048_576) {
                            $errors[] = cms_content_transfer_issue('html.invalid_source', 'content.document.sections[' . $index . '].html', 'HTML این بخش خالی، نامعتبر یا بزرگ‌تر از یک مگابایت است.', 'منبع HTML را اصلاح و در محدوده یک مگابایت نگه دارید.');
                        }
                    }
                }
            }
        }
    }

    if (!is_string($payload->html ?? null) || strlen($payload->html) > CMS_CONTENT_TRANSFER_MAX_BYTES || preg_match('//u', is_string($payload->html ?? null) ? $payload->html : '') !== 1) {
        $errors[] = cms_content_transfer_issue('schema.type', 'content.html', 'نسخه HTML باید متن UTF-8 معتبر و در محدوده پنج مگابایت باشد.', 'HTML محتوای اصلی را اصلاح کنید.');
    }

    if ($type === 'article') {
        if (!is_array($payload->categories ?? null) || !array_is_list($payload->categories)) {
            $errors[] = cms_content_transfer_issue('schema.type', 'content.categories', 'دسته‌بندی‌های مقاله باید آرایه JSON باشند.', 'categories را به شکل آرایه ارسال کنید؛ برای خالی بودن از آرایه خالی استفاده کنید.');
        } else {
            $seenCategorySlugs = [];
            foreach ($payload->categories as $index => $category) {
                $path = 'content.categories[' . $index . ']';
                if (!$category instanceof stdClass) {
                    $errors[] = cms_content_transfer_issue('schema.type', $path, 'هر دسته‌بندی باید یک شیء JSON باشد.', 'هر عضو آرایه را با name، slug و description ارسال کنید.');
                    continue;
                }
                cms_content_transfer_check_keys($category, ['name', 'slug', 'description'], ['name', 'slug', 'description'], $path, $errors);
                foreach (['name', 'slug', 'description'] as $field) {
                    if (property_exists($category, $field) && !is_string($category->{$field})) {
                        $errors[] = cms_content_transfer_issue('schema.type', $path . '.' . $field, 'مقدار این فیلد باید متن باشد.', 'مقدار را به رشته UTF-8 تبدیل کنید.');
                    }
                }
                if (is_string($category->name ?? null) && trim($category->name) === '') {
                    $errors[] = cms_content_transfer_issue('schema.limit', $path . '.name', 'نام دسته‌بندی نمی‌تواند خالی باشد.', 'نام دقیق دسته‌بندی را وارد کنید.');
                }
                if (is_string($category->slug ?? null)) {
                    if (preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $category->slug) !== 1) {
                        $errors[] = cms_content_transfer_issue('schema.unsupported_value', $path . '.slug', 'ساختار slug دسته‌بندی معتبر نیست.', 'slug معتبر با حروف، اعداد و خط تیره وارد کنید.');
                    }
                    if (isset($seenCategorySlugs[$category->slug])) {
                        $errors[] = cms_content_transfer_issue('category.duplicate', $path . '.slug', 'این دسته‌بندی در فایل تکرار شده است.', 'هر دسته‌بندی را فقط یک‌بار در فایل قرار دهید.');
                    }
                    $seenCategorySlugs[$category->slug] = true;
                }
            }
        }
    }
}

/**
 * Parse and validate one complete transfer file entirely in memory.
 * Returns a normalized envelope only when the complete structural validation passes.
 */
function cms_content_transfer_validate_json(string $json, string $expectedType): array
{
    $errors = [];
    if (!in_array($expectedType, ['page', 'article'], true)) {
        $errors[] = cms_content_transfer_issue('target.type_mismatch', '$.content_type', 'نوع محتوای مقصد معتبر نیست.', 'صفحه یا مقاله مقصد را دوباره باز کنید.');
        return ['ok' => false, 'envelope' => null, 'errors' => $errors, 'report' => cms_content_transfer_error_report($errors)];
    }
    if ($json === '') {
        $errors[] = cms_content_transfer_issue('upload.missing', '$', 'فایل انتقال خالی است.', 'یک فایل JSON معتبر انتخاب کنید.');
    } elseif (strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        $errors[] = cms_content_transfer_issue('upload.too_large', '$', 'حجم فایل از پنج مگابایت بیشتر است.', 'فایل را کوچک‌تر کنید و دوباره تلاش کنید.');
    } elseif (preg_match('//u', $json) !== 1) {
        $errors[] = cms_content_transfer_issue('json.invalid_utf8', '$', 'فایل با کدگذاری UTF-8 معتبر نیست.', 'فایل را با کدگذاری UTF-8 ذخیره کنید.');
    } else {
        $decodeSucceeded = false;
        $decoded = null;
        try {
            $decoded = json_decode($json, false, CMS_CONTENT_TRANSFER_MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            $decodeSucceeded = true;
        } catch (JsonException $exception) {
            $code = $exception->getCode() === JSON_ERROR_DEPTH ? 'json.depth_limit' : 'json.malformed';
            $message = $code === 'json.depth_limit'
                ? 'عمق ساختار JSON از ۳۲ سطح بیشتر است.'
                : 'ساختار JSON خراب یا نامعتبر است.';
            $action = $code === 'json.depth_limit'
                ? 'ساختار تو‌در‌تو را تا حداکثر ۳۲ سطح کاهش دهید.'
                : 'نحو JSON و جداکننده‌ها و کوتیشن‌های فایل را بررسی کنید.';
            $errors[] = cms_content_transfer_issue($code, '
            $nodes = 0;
            cms_content_transfer_walk($decoded, '$', 0, $nodes, $errors);
            cms_content_transfer_check_keys($decoded, ['format', 'format_version', 'content_type', 'exported_at', 'content'], ['format', 'format_version', 'content_type', 'exported_at', 'content'], '$', $errors);
            if (($decoded->format ?? null) !== CMS_CONTENT_TRANSFER_FORMAT) {
                $errors[] = cms_content_transfer_issue('envelope.format', '$.format', 'شناسه قالب انتقال ناشناخته است.', 'فایل را با قالب رسمی Kaveh Content Transfer تولید کنید.');
            }
            if (($decoded->format_version ?? null) !== CMS_CONTENT_TRANSFER_VERSION) {
                $errors[] = cms_content_transfer_issue('envelope.version', '$.format_version', 'نسخه قالب انتقال پشتیبانی نمی‌شود.', 'فایل را با نسخه اول قالب انتقال خروجی بگیرید.');
            }
            if (!in_array($decoded->content_type ?? null, ['page', 'article'], true)) {
                $errors[] = cms_content_transfer_issue('envelope.content_type', '$.content_type', 'نوع محتوای فایل باید page یا article باشد.', 'نوع فایل خروجی را بررسی کنید.');
            } elseif ($decoded->content_type !== $expectedType) {
                $errors[] = cms_content_transfer_issue('envelope.content_type', '$.content_type', 'نوع محتوای فایل با ویرایشگر مقصد یکسان نیست.', 'فایل برگه را در ویرایشگر برگه و فایل مقاله را در ویرایشگر مقاله وارد کنید.');
            }
            if (!cms_content_transfer_timestamp_is_valid($decoded->exported_at ?? null)) {
                $errors[] = cms_content_transfer_issue('envelope.timestamp', '$.exported_at', 'زمان خروجی باید ISO 8601 معتبر و دارای منطقه زمانی صریح باشد.', 'زمان خروجی را با منطقه زمانی مانند +03:30 ثبت کنید.');
            }
            if (!$decoded->content instanceof stdClass || cms_content_transfer_object_keys($decoded->content) === []) {
                $errors[] = cms_content_transfer_issue('schema.type', '$.content', 'بخش content باید یک شیء JSON غیرخالی باشد.', 'داده‌های قابل‌انتقال را در یک شیء content قرار دهید.');
            } elseif (in_array($decoded->content_type ?? null, ['page', 'article'], true)
                && $decoded->content_type === $expectedType) {
                cms_content_transfer_validate_payload($decoded->content, $expectedType, $errors);
            }
        }
    }

    $errors = array_slice($errors, 0, CMS_CONTENT_TRANSFER_MAX_ERRORS);
    return [
        'ok' => $errors === [],
        'envelope' => $errors === [] ? $decoded : null,
        'errors' => $errors,
        'report' => $errors === [] ? '' : cms_content_transfer_error_report($errors),
    ];
}
, $message, $action);
        }
        if ($decodeSucceeded && !$decoded instanceof stdClass) {
            $errors[] = cms_content_transfer_issue('json.root_type', '
            $nodes = 0;
            cms_content_transfer_walk($decoded, '$', 0, $nodes, $errors);
            cms_content_transfer_check_keys($decoded, ['format', 'format_version', 'content_type', 'exported_at', 'content'], ['format', 'format_version', 'content_type', 'exported_at', 'content'], '$', $errors);
            if (($decoded->format ?? null) !== CMS_CONTENT_TRANSFER_FORMAT) {
                $errors[] = cms_content_transfer_issue('envelope.format', '$.format', 'شناسه قالب انتقال ناشناخته است.', 'فایل را با قالب رسمی Kaveh Content Transfer تولید کنید.');
            }
            if (($decoded->format_version ?? null) !== CMS_CONTENT_TRANSFER_VERSION) {
                $errors[] = cms_content_transfer_issue('envelope.version', '$.format_version', 'نسخه قالب انتقال پشتیبانی نمی‌شود.', 'فایل را با نسخه اول قالب انتقال خروجی بگیرید.');
            }
            if (!in_array($decoded->content_type ?? null, ['page', 'article'], true)) {
                $errors[] = cms_content_transfer_issue('envelope.content_type', '$.content_type', 'نوع محتوای فایل باید page یا article باشد.', 'نوع فایل خروجی را بررسی کنید.');
            } elseif ($decoded->content_type !== $expectedType) {
                $errors[] = cms_content_transfer_issue('envelope.content_type', '$.content_type', 'نوع محتوای فایل با ویرایشگر مقصد یکسان نیست.', 'فایل برگه را در ویرایشگر برگه و فایل مقاله را در ویرایشگر مقاله وارد کنید.');
            }
            if (!cms_content_transfer_timestamp_is_valid($decoded->exported_at ?? null)) {
                $errors[] = cms_content_transfer_issue('envelope.timestamp', '$.exported_at', 'زمان خروجی باید ISO 8601 معتبر و دارای منطقه زمانی صریح باشد.', 'زمان خروجی را با منطقه زمانی مانند +03:30 ثبت کنید.');
            }
            if (!$decoded->content instanceof stdClass || cms_content_transfer_object_keys($decoded->content) === []) {
                $errors[] = cms_content_transfer_issue('schema.type', '$.content', 'بخش content باید یک شیء JSON غیرخالی باشد.', 'داده‌های قابل‌انتقال را در یک شیء content قرار دهید.');
            } elseif (in_array($decoded->content_type ?? null, ['page', 'article'], true)
                && $decoded->content_type === $expectedType) {
                cms_content_transfer_validate_payload($decoded->content, $expectedType, $errors);
            }
        }
    }

    $errors = array_slice($errors, 0, CMS_CONTENT_TRANSFER_MAX_ERRORS);
    return [
        'ok' => $errors === [],
        'envelope' => $errors === [] ? $decoded : null,
        'errors' => $errors,
        'report' => $errors === [] ? '' : cms_content_transfer_error_report($errors),
    ];
}
, 'ریشه فایل باید یک شیء JSON باشد، نه آرایه یا مقدار منفرد.', 'ساختار فایل را با یک شیء JSON آغاز کنید.');
        } elseif ($decoded instanceof stdClass) {
            $nodes = 0;
            cms_content_transfer_walk($decoded, '$', 0, $nodes, $errors);
            cms_content_transfer_check_keys($decoded, ['format', 'format_version', 'content_type', 'exported_at', 'content'], ['format', 'format_version', 'content_type', 'exported_at', 'content'], '$', $errors);
            if (($decoded->format ?? null) !== CMS_CONTENT_TRANSFER_FORMAT) {
                $errors[] = cms_content_transfer_issue('envelope.format', '$.format', 'شناسه قالب انتقال ناشناخته است.', 'فایل را با قالب رسمی Kaveh Content Transfer تولید کنید.');
            }
            if (($decoded->format_version ?? null) !== CMS_CONTENT_TRANSFER_VERSION) {
                $errors[] = cms_content_transfer_issue('envelope.version', '$.format_version', 'نسخه قالب انتقال پشتیبانی نمی‌شود.', 'فایل را با نسخه اول قالب انتقال خروجی بگیرید.');
            }
            if (!in_array($decoded->content_type ?? null, ['page', 'article'], true)) {
                $errors[] = cms_content_transfer_issue('envelope.content_type', '$.content_type', 'نوع محتوای فایل باید page یا article باشد.', 'نوع فایل خروجی را بررسی کنید.');
            } elseif ($decoded->content_type !== $expectedType) {
                $errors[] = cms_content_transfer_issue('envelope.content_type', '$.content_type', 'نوع محتوای فایل با ویرایشگر مقصد یکسان نیست.', 'فایل برگه را در ویرایشگر برگه و فایل مقاله را در ویرایشگر مقاله وارد کنید.');
            }
            if (!cms_content_transfer_timestamp_is_valid($decoded->exported_at ?? null)) {
                $errors[] = cms_content_transfer_issue('envelope.timestamp', '$.exported_at', 'زمان خروجی باید ISO 8601 معتبر و دارای منطقه زمانی صریح باشد.', 'زمان خروجی را با منطقه زمانی مانند +03:30 ثبت کنید.');
            }
            if (!$decoded->content instanceof stdClass || cms_content_transfer_object_keys($decoded->content) === []) {
                $errors[] = cms_content_transfer_issue('schema.type', '$.content', 'بخش content باید یک شیء JSON غیرخالی باشد.', 'داده‌های قابل‌انتقال را در یک شیء content قرار دهید.');
            } elseif (in_array($decoded->content_type ?? null, ['page', 'article'], true)
                && $decoded->content_type === $expectedType) {
                cms_content_transfer_validate_payload($decoded->content, $expectedType, $errors);
            }
        }
    }

    $errors = array_slice($errors, 0, CMS_CONTENT_TRANSFER_MAX_ERRORS);
    return [
        'ok' => $errors === [],
        'envelope' => $errors === [] ? $decoded : null,
        'errors' => $errors,
        'report' => $errors === [] ? '' : cms_content_transfer_error_report($errors),
    ];
}
