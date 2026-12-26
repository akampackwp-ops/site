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

function cms_content_transfer_media_url_is_safe(string $url): bool
{
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) return false;
    if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || preg_match('/%(?![0-9a-f]{2})/i', $path) === 1) return false;
        $decoded = $path;
        for ($i = 0; $i < 8; $i++) { $next = rawurldecode($decoded); if ($next === $decoded) break; $decoded = $next; }
        if (rawurldecode($decoded) !== $decoded || preg_match('/[\x00-\x1f\x7f\\\\]/', $decoded) === 1 || preg_match('//u', $decoded) !== 1) return false;
        foreach (explode('/', $decoded) as $segment) if ($segment === '.' || $segment === '..') return false;
        return true;
    }
    try { $parts = parse_url($url); } catch (ValueError) { return false; }
    return is_array($parts) && strtolower((string)($parts['scheme'] ?? '')) === 'https'
        && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
}

/** Validate the strict, installation-independent media descriptor used in transfer files. */
function cms_content_transfer_validate_media_descriptor(stdClass $media, string $expectedRole, string $path, array &$errors): void
{
    cms_content_transfer_check_keys($media, ['sha256','mime_type','byte_size','filename','alt_text','role'],
        ['sha256','mime_type','byte_size','filename','alt_text','role'], $path, $errors);
    if (!is_string($media->sha256 ?? null) || preg_match('/\\A[a-f0-9]{64}\\z/D', $media->sha256) !== 1)
        $errors[] = cms_content_transfer_issue('media.digest_invalid', $path . '.sha256', 'هش SHA-256 رسانه معتبر نیست.', 'هش را از فایل واقعی رسانه تولید کنید.');
    $mime = $media->mime_type ?? null;
    $limits = ['image/jpeg'=>10_485_760,'image/png'=>10_485_760,'image/webp'=>10_485_760,'video/mp4'=>104_857_600,'video/webm'=>104_857_600];
    if (!is_string($mime) || !isset($limits[$mime]))
        $errors[] = cms_content_transfer_issue('media.mime_invalid', $path . '.mime_type', 'نوع MIME رسانه پشتیبانی نمی‌شود.', 'از JPEG، PNG، WebP، MP4 یا WebM استفاده کنید.');
    if (!is_int($media->byte_size ?? null) || $media->byte_size < 1 || (isset($limits[$mime]) && $media->byte_size > $limits[$mime]))
        $errors[] = cms_content_transfer_issue('media.size_invalid', $path . '.byte_size', 'اندازه رسانه معتبر یا در محدوده مجاز نیست.', 'اندازه واقعی فایل را بررسی کنید.');
    if (!is_string($media->filename ?? null) || $media->filename === '' || strlen($media->filename) > 255
        || preg_match('//u', is_string($media->filename ?? null) ? $media->filename : '') !== 1
        || preg_match('/[\\x00-\\x1f\\x7f\\\\\\/]/u', is_string($media->filename ?? null) ? $media->filename : '') === 1
        || in_array($media->filename ?? null, ['.','..'], true))
        $errors[] = cms_content_transfer_issue('media.filename_invalid', $path . '.filename', 'نام نمایشی رسانه معتبر نیست.', 'نام فایل را بدون مسیر پوشه وارد کنید.');
    if (!is_string($media->alt_text ?? null) || preg_match('//u', is_string($media->alt_text ?? null) ? $media->alt_text : '') !== 1 || strlen($media->alt_text ?? '') > 500)
        $errors[] = cms_content_transfer_issue('media.alt_invalid', $path . '.alt_text', 'متن جایگزین رسانه معتبر نیست.', 'متن جایگزین را تا ۵۰۰ بایت نگه دارید.');
    if (($media->role ?? null) !== $expectedRole)
        $errors[] = cms_content_transfer_issue('media.role_mismatch', $path . '.role', 'نقش رسانه با محل استفاده آن یکسان نیست.', 'نقش رسانه را مطابق محل استفاده تنظیم کنید.');
    if (is_string($mime) && (($expectedRole === 'video' && !str_starts_with($mime, 'video/'))
        || (in_array($expectedRole, ['featured_image','section_image','video_poster'], true) && !str_starts_with($mime, 'image/'))))
        $errors[] = cms_content_transfer_issue('media.role_mismatch', $path . '.mime_type', 'نوع فایل با نقش رسانه سازگار نیست.', 'برای تصویر، فایل تصویری و برای ویدئو، فایل ویدئویی انتخاب کنید.');
}

/** Validate the complete current builder schema while preserving every accepted value verbatim. */
function cms_content_transfer_validate_document(stdClass $document, array &$errors): void
{
    cms_content_transfer_check_keys($document, [], ['title','body','sections','featured_image','template_assets'], 'content.document', $errors);
    if (property_exists($document, 'title') && (!is_string($document->title) || preg_match('//u',$document->title)!==1 || cms_content_transfer_unicode_length($document->title)>360))
        $errors[] = cms_content_transfer_issue('schema.limit','content.document.title','عنوان سند باید متن UTF-8 و حداکثر ۳۶۰ نویسه باشد.','عنوان سند را اصلاح کنید.');
    if (property_exists($document, 'body') && (!is_string($document->body) || preg_match('//u',$document->body)!==1 || strlen($document->body)>CMS_CONTENT_TRANSFER_MAX_BYTES))
        $errors[] = cms_content_transfer_issue('schema.limit','content.document.body','متن قدیمی سند باید UTF-8 معتبر و حداکثر پنج مگابایت باشد.','متن سند را اصلاح کنید.');
    if (property_exists($document, 'template_assets') && $document->template_assets !== null && $document->template_assets !== 'akampack-home')
        $errors[] = cms_content_transfer_issue('schema.unsupported_value','content.document.template_assets','دارایی قالب ناشناخته قابل انتقال نیست.','دارایی وابسته به قالب مبدأ را حذف کنید.');

    if (property_exists($document, 'featured_image') && $document->featured_image !== null) {
        if (!$document->featured_image instanceof stdClass) {
            $errors[] = cms_content_transfer_issue('schema.type', 'content.document.featured_image', 'تصویر شاخص باید شناسه قابل‌حمل رسانه باشد.', 'ساختار تصویر شاخص را با Descriptor نسخه اول جایگزین کنید.');
        } else {
            cms_content_transfer_validate_media_descriptor($document->featured_image, 'featured_image', 'content.document.featured_image', $errors);
        }
    }
    if (!property_exists($document, 'sections') || !is_array($document->sections) || !array_is_list($document->sections)) return;
    $types = ['hero', 'text', 'image_text', 'cards', 'html'];
    $keys = ['type','eyebrow','heading','body','image_url','image_alt','image_caption','video_url','video_poster','image_position','palette','items','columns','html'];
    foreach ($document->sections as $i => $section) {
        $p = 'content.document.sections[' . $i . ']';
        if (!$section instanceof stdClass) { $errors[] = cms_content_transfer_issue('schema.type', $p, 'هر بخش باید یک شیء JSON باشد.', 'ساختار بخش را اصلاح کنید.'); continue; }
        if (!is_string($section->type ?? null) || !in_array($section->type, $types, true)) { $errors[] = cms_content_transfer_issue('schema.unsupported_value', $p . '.type', 'نوع بخش پشتیبانی نمی‌شود.', 'از hero، text، image_text، cards یا html استفاده کنید.'); continue; }
        cms_content_transfer_check_keys($section, ['type'], $keys, $p, $errors);
        if ($section->type === 'html') {
            cms_content_transfer_check_keys($section, ['type','html'], ['type','html'], $p, $errors);
            if (!is_string($section->html ?? null) || $section->html === '' || strlen($section->html) > 1_048_576 || preg_match('//u', is_string($section->html ?? null) ? $section->html : '') !== 1)
                $errors[] = cms_content_transfer_issue('html.invalid_source', $p . '.html', 'HTML باید UTF-8 معتبر، غیرخالی و حداکثر یک مگابایت باشد.', 'HTML اصلی را بدون تغییر ساختاری اصلاح کنید.');
            elseif (preg_match('/<(?:img|video|audio|source|picture|image|iframe)\\b|url\\s*\\(/i', $section->html) === 1)
                $errors[] = cms_content_transfer_issue('media.html_embedded_unsupported', $p . '.html', 'رسانه داخل HTML سفارشی بدون تغییر HTML قابل تبدیل به شناسه قابل‌حمل نیست.', 'رسانه را در بخش تصویری یا ویدئویی سازنده محتوا قرار دهید؛ HTML اصلی تغییر داده نمی‌شود.');
            continue;
        }
        $limits = ['eyebrow'=>120,'heading'=>360,'body'=>20000,'image_alt'=>500,'image_caption'=>1000];
        foreach ($limits as $field => $limit) if (property_exists($section, $field) && (!is_string($section->{$field}) || preg_match('//u', $section->{$field}) !== 1 || strlen($section->{$field}) > $limit))
            $errors[] = cms_content_transfer_issue('schema.limit', $p . '.' . $field, 'نوع یا اندازه فیلد با محدودیت سازنده محتوا سازگار نیست.', 'مقدار فیلد را اصلاح کنید.');
        foreach (['image_url' => 'section_image', 'video_url' => 'video', 'video_poster' => 'video_poster'] as $field => $role) {
            $value = property_exists($section, $field) ? $section->{$field} : '';
            if ($value === '') continue;
            if (!$value instanceof stdClass) {
                $errors[] = cms_content_transfer_issue('media.descriptor_required', $p . '.' . $field, 'رسانه باید با شناسه قابل‌حمل SHA-256 مشخص شود.', 'فایل خروجی را با قالب انتقال نسخه اول تولید کنید.');
            } else {
                cms_content_transfer_validate_media_descriptor($value, $role, $p . '.' . $field, $errors);
            }
        }
        if (!in_array($section->type, ['hero','image_text'], true)) foreach (['image_url','video_url','video_poster','image_caption'] as $field)
            if (($section->{$field} ?? '') !== '') $errors[] = cms_content_transfer_issue('schema.unsupported_value', $p . '.' . $field, 'این نوع بخش از فیلد رسانه پشتیبانی نمی‌کند.', 'فیلد رسانه را حذف کنید.');
        if (($section->video_poster ?? '') !== '' && ($section->video_url ?? '') === '') $errors[] = cms_content_transfer_issue('schema.unsupported_value', $p . '.video_poster', 'کاور بدون ویدئو مجاز نیست.', 'ویدئو را مشخص کنید یا کاور را حذف کنید.');
        if (($section->image_caption ?? '') !== '' && ($section->type !== 'image_text' || ($section->image_url ?? '') === '')) $errors[] = cms_content_transfer_issue('schema.unsupported_value', $p . '.image_caption', 'زیرنویس فقط برای تصویر بخش تصویر و متن مجاز است.', 'تصویر را اضافه یا زیرنویس را حذف کنید.');
        if (property_exists($section, 'palette') && !in_array($section->palette, ['light','muted','dark'], true)) $errors[] = cms_content_transfer_issue('schema.unsupported_value', $p . '.palette', 'رنگ زمینه پشتیبانی نمی‌شود.', 'از light، muted یا dark استفاده کنید.');
        if (property_exists($section, 'image_position') && !in_array($section->image_position, ['left','right'], true)) $errors[] = cms_content_transfer_issue('schema.unsupported_value', $p . '.image_position', 'جایگاه تصویر پشتیبانی نمی‌شود.', 'از left یا right استفاده کنید.');
        if ($section->type === 'cards') {
            if (!is_array($section->items ?? null) || !array_is_list($section->items) || count($section->items) < 1 || count($section->items) > 6) $errors[] = cms_content_transfer_issue('schema.limit', $p . '.items', 'بخش کارت‌ها باید بین یک تا شش کارت داشته باشد.', 'تعداد کارت‌ها را اصلاح کنید.');
            else foreach ($section->items as $n => $item) {
                $ip = $p . '.items[' . $n . ']';
                if (!$item instanceof stdClass) { $errors[] = cms_content_transfer_issue('schema.type', $ip, 'هر کارت باید شیء JSON باشد.', 'کارت را با title و body ارسال کنید.'); continue; }
                cms_content_transfer_check_keys($item, ['title','body'], ['title','body'], $ip, $errors);
                foreach (['title'=>240,'body'=>3000] as $field=>$limit) if (!is_string($item->{$field} ?? null) || preg_match('//u', is_string($item->{$field} ?? null) ? $item->{$field} : '') !== 1 || strlen($item->{$field} ?? '') > $limit)
                    $errors[] = cms_content_transfer_issue('schema.limit', $ip . '.' . $field, 'متن کارت نامعتبر یا بیش از حد مجاز است.', 'متن کارت را اصلاح کنید.');
            }
            if (property_exists($section, 'columns') && !in_array($section->columns, [2,3,4], true)) $errors[] = cms_content_transfer_issue('schema.unsupported_value', $p . '.columns', 'تعداد ستون پشتیبانی نمی‌شود.', 'از ۲، ۳ یا ۴ استفاده کنید.');
        } elseif (property_exists($section, 'items') || property_exists($section, 'columns')) $errors[] = cms_content_transfer_issue('schema.unknown_key', $p . '.items', 'تنظیمات کارت فقط برای بخش cards مجاز است.', 'فیلدهای کارت را حذف کنید.');
    }
}

/**
 * Convert local source media references into portable descriptors.
 * The input is copied by PHP value semantics; HTML source and all non-media fields remain untouched.
 */
function cms_content_transfer_export_document(PDO $pdo, array $document): array
{
    if (array_key_exists('featured_image', $document) && $document['featured_image'] !== null) {
        $image = $document['featured_image'];
        if (!is_array($image) || array_is_list($image)
            || !is_string($image['id'] ?? null) || !is_string($image['alt_text'] ?? null)
            || !is_string($image['url'] ?? null)) {
            throw new CmsMediaTransferResolutionException('media.source_reference_invalid', 'content.document.featured_image', 'ساختار تصویر شاخص مبدأ معتبر نیست.');
        }
        $descriptor = cms_media_repository_export_transfer_media(
            $pdo, $image['id'], $image['alt_text'], 'featured_image', 'content.document.featured_image'
        );
        $urlDescriptor = cms_media_repository_export_transfer_media_from_url(
            $pdo, $image['url'], $image['alt_text'], 'featured_image', 'content.document.featured_image.url'
        );
        if (!hash_equals($descriptor['sha256'], $urlDescriptor['sha256'])
            || $descriptor['mime_type'] !== $urlDescriptor['mime_type']
            || $descriptor['byte_size'] !== $urlDescriptor['byte_size']) {
            throw new CmsMediaTransferResolutionException('media.source_reference_mismatch', 'content.document.featured_image', 'شناسه و نشانی تصویر شاخص به یک فایل رسانه واحد اشاره نمی‌کنند.');
        }
        $document['featured_image'] = $descriptor;
    }

    if (array_key_exists('sections', $document)) {
        if (!is_array($document['sections']) || !array_is_list($document['sections'])) {
            throw new CmsMediaTransferResolutionException('media.source_document_invalid', 'content.document.sections', 'ساختار بخش‌های سند برای خروجی رسانه معتبر نیست.');
        }
        foreach ($document['sections'] as $index => $section) {
            $basePath = 'content.document.sections[' . $index . ']';
            if (!is_array($section) || array_is_list($section)) {
                throw new CmsMediaTransferResolutionException('media.source_document_invalid', $basePath, 'ساختار بخش سند برای خروجی رسانه معتبر نیست.');
            }
            foreach (['image_url' => ['section_image', (string) ($section['image_alt'] ?? '')],
                      'video_url' => ['video', ''],
                      'video_poster' => ['video_poster', '']] as $field => [$role, $altText]) {
                $url = $section[$field] ?? '';
                if ($url === '') continue;
                if (!is_string($url)) {
                    throw new CmsMediaTransferResolutionException('media.source_reference_invalid', $basePath . '.' . $field, 'نشانی رسانه مبدأ باید متن باشد.');
                }
                $section[$field] = cms_media_repository_export_transfer_media_from_url(
                    $pdo, $url, $altText, $role, $basePath . '.' . $field
                );
            }
            $document['sections'][$index] = $section;
        }
    }
    return $document;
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
        cms_content_transfer_validate_document($payload->document, $errors);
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

/** Render a copyable Persian report for a rejected export without exposing internals. */
function cms_content_transfer_export_error_report(array $errors): string
{
    $lines = ['ساخت فایل خروجی انجام نشد؛ محتوای سایت بدون تغییر باقی ماند.'];
    foreach (array_slice($errors, 0, CMS_CONTENT_TRANSFER_MAX_ERRORS) as $error) {
        if (!is_array($error)) continue;
        $lines[] = '';
        $lines[] = 'کد خطا: ' . (string) ($error['code'] ?? 'export.invalid');
        $lines[] = 'مسیر محتوا: ' . (string) ($error['path'] ?? '
final class CmsContentTransferExportException extends RuntimeException
{
    public function __construct(
        public readonly array $errors,
        string $message
    ) {
        parent::__construct($message);
    }
}

/** Build a single, complete v1 transfer JSON document from a repository-loaded item. */
function cms_content_transfer_build_envelope(
    PDO $pdo,
    array $item,
    ?DateTimeImmutable $exportedAt = null
): string {
    $fail = static function (string $code, string $path, string $message, string $action): never {
        $issue = cms_content_transfer_issue($code, $path, $message, $action);
        throw new CmsContentTransferExportException([$issue], $message . ' مسیر: ' . $path);
    };

    $type = $item['content_type'] ?? null;
    if (!in_array($type, ['page', 'article'], true)) {
        $fail('source.content_type_invalid', 'content_type', 'نوع محتوای مبدأ معتبر نیست.', 'برگه یا مقاله را از فهرست محتوای همان بخش انتخاب کنید.');
    }
    if (!is_array($item['source_document'] ?? null)
        || !is_array($item['source_document']['content'] ?? null)
        || $item['source_document']['content'] === []
        || array_is_list($item['source_document']['content'])) {
        $fail('source.document_invalid', 'content.document', 'سند ذخیره‌شده محتوا قابل خروجی‌گیری نیست.', 'سند را در ویرایشگر بازبینی و پس از رفع خطا دوباره خروجی بگیرید.');
    }
    foreach (['title','slug'] as $field) {
        if (!is_string($item[$field] ?? null)) {
            $fail('source.metadata_invalid', 'content.metadata.' . $field, 'اطلاعات اصلی محتوا معتبر نیست.', 'اطلاعات محتوا را در ویرایشگر بررسی کنید.');
        }
    }

    if (!is_string($item['excerpt'] ?? null)) {
        $fail('source.metadata_invalid', 'content.metadata.excerpt', 'خلاصه ذخیره‌شده محتوا معتبر نیست.', 'خلاصه را در ویرایشگر بررسی کنید.');
    }
    foreach (['seo_keyword','seo_title','seo_description'] as $field) {
        if (($item[$field] ?? null) !== null && !is_string($item[$field])) {
            $fail('source.metadata_invalid', 'content.metadata.' . $field, 'اطلاعات سئوی ذخیره‌شده معتبر نیست.', 'اطلاعات سئو را در ویرایشگر بررسی کنید.');
        }
    }
    if (($item['robots'] ?? null) !== null && !is_string($item['robots'])) {
        $fail('source.metadata_invalid', 'content.metadata.robots', 'تنظیم robots ذخیره‌شده معتبر نیست.', 'تنظیم robots را در ویرایشگر بررسی کنید.');
    }
    $metadata = [
        'title' => $item['title'],
        'slug' => $item['slug'],
        'excerpt' => $item['excerpt'],
        'seo_keyword' => is_string($item['seo_keyword'] ?? null) ? $item['seo_keyword'] : '',
        'seo_title' => is_string($item['seo_title'] ?? null) ? $item['seo_title'] : '',
        'seo_description' => is_string($item['seo_description'] ?? null) ? $item['seo_description'] : '',
        'robots' => is_string($item['robots'] ?? null) ? $item['robots'] : null,
    ];

    if ($type === 'article') {
        $publishedAt = $item['published_at'] ?? null;
        if ($publishedAt === null || $publishedAt === '') {
            $metadata['published_at'] = null;
        } elseif (is_string($publishedAt)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $publishedAt, new DateTimeZone('UTC'));
            $dateErrors = DateTimeImmutable::getLastErrors();
            if ($date === false
                || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
                || $date->format('Y-m-d H:i:s') !== $publishedAt) {
                $fail('source.published_at_invalid', 'content.metadata.published_at', 'تاریخ انتشار ذخیره‌شده مقاله معتبر نیست.', 'تاریخ انتشار را در ویرایشگر بررسی کنید.');
            }
            $metadata['published_at'] = $date->format('Y-m-d\\TH:i:s\\Z');
        } else {
            $fail('source.published_at_invalid', 'content.metadata.published_at', 'نوع تاریخ انتشار مقاله معتبر نیست.', 'تاریخ انتشار را در ویرایشگر بررسی کنید.');
        }
    }

    $sourceDocument = $item['source_document']['content'];
    try {
        $portableDocument = cms_content_transfer_export_document($pdo, $sourceDocument);
    } catch (CmsMediaTransferResolutionException $exception) {
        $fail($exception->errorCode, $exception->jsonPath, $exception->getMessage(), 'رسانه مبدأ را در کتابخانه رسانه بررسی کنید؛ فایل خروجی بدون رسانه ناسازگار ساخته نمی‌شود.');
    } catch (Throwable $exception) {
        $fail('source.document_export_failed', 'content.document', 'ساختار سند یا رسانه‌های آن قابل خروجی‌گیری امن نیست.', 'سند و رسانه‌های استفاده‌شده را در ویرایشگر بررسی کنید.');
    }

    // Render a body-only review snapshot with portable placeholders, never source-local media URLs.
    $renderDocument = $sourceDocument;
    unset($renderDocument['template_assets']);
    foreach (($portableDocument['sections'] ?? []) as $index => $section) {
        if (!is_array($section)) continue;
        foreach (['image_url', 'video_url', 'video_poster'] as $field) {
            $descriptor = $section[$field] ?? null;
            if (is_array($descriptor) && is_string($descriptor['sha256'] ?? null)) {
                $renderDocument['sections'][$index][$field] = '/__kaveh-transfer-media/' . $descriptor['sha256'];
            }
        }
    }
    try {
        if (!function_exists('cms_content_render_document')) {
            throw new RuntimeException('Content renderer is unavailable.');
        }
        $html = cms_content_render_document($renderDocument);
    } catch (Throwable $exception) {
        $fail('source.html_render_failed', 'content.html', 'نسخه نمایشی HTML از سند مبدأ تولید نشد.', 'ساختار بخش‌ها و HTML سفارشی را بررسی کنید.');
    }

    $content = [
        'metadata' => $metadata,
        'document' => $portableDocument,
        'html' => $html,
    ];
    if ($type === 'article') {
        $contentId = (int) ($item['id'] ?? 0);
        if ($contentId < 1) {
            $fail('source.article_identity_invalid', 'content.categories', 'شناسه داخلی مقاله مبدأ برای خواندن دسته‌بندی‌ها معتبر نیست.', 'مقاله را دوباره از فهرست مقالات باز کنید.');
        }
        try {
            $statement = $pdo->prepare(
                'SELECT category.name, category.slug, COALESCE(category.description, \'\') AS description
                 FROM content_item_categories AS relation
                 INNER JOIN content_categories AS category ON category.id = relation.category_id
                 WHERE relation.content_item_id = :content_id
                 ORDER BY category.id ASC'
            );
            $statement->execute(['content_id' => $contentId]);
            $content['categories'] = array_map(
                static fn (array $category): array => [
                    'name' => (string) $category['name'],
                    'slug' => (string) $category['slug'],
                    'description' => (string) $category['description'],
                ],
                $statement->fetchAll(PDO::FETCH_ASSOC)
            );
        } catch (Throwable $exception) {
            $fail('source.categories_unavailable', 'content.categories', 'دسته‌بندی‌های مقاله از پایگاه داده خوانده نشدند.', 'ساختار دسته‌بندی‌های مقاله را بررسی کنید و دوباره خروجی بگیرید.');
        }
    }

    $timestamp = $exportedAt ?? new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
    $envelope = [
        'format' => CMS_CONTENT_TRANSFER_FORMAT,
        'format_version' => CMS_CONTENT_TRANSFER_VERSION,
        'content_type' => $type,
        'exported_at' => $timestamp->format(DATE_ATOM),
        'content' => $content,
    ];

    try {
        $json = json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    } catch (JsonException $exception) {
        $fail('export.json_encode_failed', '
 * Returns a normalized envelope only when the complete structural validation passes.
 */
function cms_content_transfer_validate_json(string $json, string $expectedType): array
{
    $errors = [];
    $decoded = null;

    if (!in_array($expectedType, ['page', 'article'], true)) {
        $errors[] = cms_content_transfer_issue('target.type_mismatch', '$.content_type', 'نوع محتوای مقصد معتبر نیست.', 'صفحه یا مقاله مقصد را دوباره باز کنید.');
    } elseif ($json === '') {
        $errors[] = cms_content_transfer_issue('upload.missing', '$', 'فایل انتقال خالی است.', 'یک فایل JSON معتبر انتخاب کنید.');
    } elseif (strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        $errors[] = cms_content_transfer_issue('upload.too_large', '$', 'حجم فایل از پنج مگابایت بیشتر است.', 'فایل را کوچک‌تر کنید و دوباره تلاش کنید.');
    } elseif (preg_match('//u', $json) !== 1) {
        $errors[] = cms_content_transfer_issue('json.invalid_utf8', '$', 'فایل با کدگذاری UTF-8 معتبر نیست.', 'فایل را با کدگذاری UTF-8 ذخیره کنید.');
    } else {
        $decodeSucceeded = false;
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
            $errors[] = cms_content_transfer_issue($code, '$', $message, $action);
        }

        if ($decodeSucceeded && !$decoded instanceof stdClass) {
            $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه فایل باید یک شیء JSON باشد، نه آرایه یا مقدار منفرد.', 'ساختار فایل را با یک شیء JSON آغاز کنید.');
        } elseif ($decoded instanceof stdClass) {
            $nodes = 0;
            cms_content_transfer_walk($decoded, '$', 0, $nodes, $errors);
            cms_content_transfer_check_keys(
                $decoded,
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                '$',
                $errors
            );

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
            if (!(($decoded->content ?? null) instanceof stdClass) || cms_content_transfer_object_keys($decoded->content) === []) {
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
, 'تبدیل محتوای مبدأ به فایل JSON ناموفق بود.', 'متن‌های دارای نویسه نامعتبر را در محتوا بررسی کنید.');
    }
    if (strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        $fail('export.too_large', '
 * Returns a normalized envelope only when the complete structural validation passes.
 */
function cms_content_transfer_validate_json(string $json, string $expectedType): array
{
    $errors = [];
    $decoded = null;

    if (!in_array($expectedType, ['page', 'article'], true)) {
        $errors[] = cms_content_transfer_issue('target.type_mismatch', '$.content_type', 'نوع محتوای مقصد معتبر نیست.', 'صفحه یا مقاله مقصد را دوباره باز کنید.');
    } elseif ($json === '') {
        $errors[] = cms_content_transfer_issue('upload.missing', '$', 'فایل انتقال خالی است.', 'یک فایل JSON معتبر انتخاب کنید.');
    } elseif (strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        $errors[] = cms_content_transfer_issue('upload.too_large', '$', 'حجم فایل از پنج مگابایت بیشتر است.', 'فایل را کوچک‌تر کنید و دوباره تلاش کنید.');
    } elseif (preg_match('//u', $json) !== 1) {
        $errors[] = cms_content_transfer_issue('json.invalid_utf8', '$', 'فایل با کدگذاری UTF-8 معتبر نیست.', 'فایل را با کدگذاری UTF-8 ذخیره کنید.');
    } else {
        $decodeSucceeded = false;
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
            $errors[] = cms_content_transfer_issue($code, '$', $message, $action);
        }

        if ($decodeSucceeded && !$decoded instanceof stdClass) {
            $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه فایل باید یک شیء JSON باشد، نه آرایه یا مقدار منفرد.', 'ساختار فایل را با یک شیء JSON آغاز کنید.');
        } elseif ($decoded instanceof stdClass) {
            $nodes = 0;
            cms_content_transfer_walk($decoded, '$', 0, $nodes, $errors);
            cms_content_transfer_check_keys(
                $decoded,
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                '$',
                $errors
            );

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
            if (!(($decoded->content ?? null) instanceof stdClass) || cms_content_transfer_object_keys($decoded->content) === []) {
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
, 'حجم فایل خروجی از پنج مگابایت بیشتر است.', 'حجم HTML یا محتوای متنی را کاهش دهید؛ فایل‌های رسانه‌ای داخل JSON ذخیره نمی‌شوند.');
    }

    $validated = cms_content_transfer_validate_json($json, $type);
    if (!$validated['ok']) {
        $errors = $validated['errors'];
        throw new CmsContentTransferExportException($errors, 'محتوای مبدأ با قالب انتقال نسخه اول سازگار نیست: ' . cms_content_transfer_error_report($errors, (int) ($validated['additional_errors'] ?? 0)));
    }
    return $json;
}

/**
 * Parse and validate one complete transfer file entirely in memory.
 * Returns a normalized envelope only when the complete structural validation passes.
 */
function cms_content_transfer_validate_json(string $json, string $expectedType): array
{
    $errors = [];
    $decoded = null;

    if (!in_array($expectedType, ['page', 'article'], true)) {
        $errors[] = cms_content_transfer_issue('target.type_mismatch', '$.content_type', 'نوع محتوای مقصد معتبر نیست.', 'صفحه یا مقاله مقصد را دوباره باز کنید.');
    } elseif ($json === '') {
        $errors[] = cms_content_transfer_issue('upload.missing', '$', 'فایل انتقال خالی است.', 'یک فایل JSON معتبر انتخاب کنید.');
    } elseif (strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        $errors[] = cms_content_transfer_issue('upload.too_large', '$', 'حجم فایل از پنج مگابایت بیشتر است.', 'فایل را کوچک‌تر کنید و دوباره تلاش کنید.');
    } elseif (preg_match('//u', $json) !== 1) {
        $errors[] = cms_content_transfer_issue('json.invalid_utf8', '$', 'فایل با کدگذاری UTF-8 معتبر نیست.', 'فایل را با کدگذاری UTF-8 ذخیره کنید.');
    } else {
        $decodeSucceeded = false;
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
            $errors[] = cms_content_transfer_issue($code, '$', $message, $action);
        }

        if ($decodeSucceeded && !$decoded instanceof stdClass) {
            $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه فایل باید یک شیء JSON باشد، نه آرایه یا مقدار منفرد.', 'ساختار فایل را با یک شیء JSON آغاز کنید.');
        } elseif ($decoded instanceof stdClass) {
            $nodes = 0;
            cms_content_transfer_walk($decoded, '$', 0, $nodes, $errors);
            cms_content_transfer_check_keys(
                $decoded,
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                '$',
                $errors
            );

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
            if (!(($decoded->content ?? null) instanceof stdClass) || cms_content_transfer_object_keys($decoded->content) === []) {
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
);
        $lines[] = 'شرح: ' . (string) ($error['message'] ?? 'اطلاعات مبدأ قابل خروجی‌گیری نیست.');
        $lines[] = 'اقدام پیشنهادی: ' . (string) ($error['action'] ?? 'محتوا را بررسی کنید و دوباره خروجی بگیرید.');
    }
    return implode("\n", $lines);
}

/** A source-side export failure with a stable code and exact JSON path. */
final class CmsContentTransferExportException extends RuntimeException
{
    public function __construct(
        public readonly array $errors,
        string $message
    ) {
        parent::__construct($message);
    }
}

/** Build a single, complete v1 transfer JSON document from a repository-loaded item. */
function cms_content_transfer_build_envelope(
    PDO $pdo,
    array $item,
    ?DateTimeImmutable $exportedAt = null
): string {
    $fail = static function (string $code, string $path, string $message, string $action): never {
        $issue = cms_content_transfer_issue($code, $path, $message, $action);
        throw new CmsContentTransferExportException([$issue], $message . ' مسیر: ' . $path);
    };

    $type = $item['content_type'] ?? null;
    if (!in_array($type, ['page', 'article'], true)) {
        $fail('source.content_type_invalid', 'content_type', 'نوع محتوای مبدأ معتبر نیست.', 'برگه یا مقاله را از فهرست محتوای همان بخش انتخاب کنید.');
    }
    if (!is_array($item['source_document'] ?? null)
        || !is_array($item['source_document']['content'] ?? null)
        || $item['source_document']['content'] === []
        || array_is_list($item['source_document']['content'])) {
        $fail('source.document_invalid', 'content.document', 'سند ذخیره‌شده محتوا قابل خروجی‌گیری نیست.', 'سند را در ویرایشگر بازبینی و پس از رفع خطا دوباره خروجی بگیرید.');
    }
    foreach (['title','slug'] as $field) {
        if (!is_string($item[$field] ?? null)) {
            $fail('source.metadata_invalid', 'content.metadata.' . $field, 'اطلاعات اصلی محتوا معتبر نیست.', 'اطلاعات محتوا را در ویرایشگر بررسی کنید.');
        }
    }

    if (!is_string($item['excerpt'] ?? null)) {
        $fail('source.metadata_invalid', 'content.metadata.excerpt', 'خلاصه ذخیره‌شده محتوا معتبر نیست.', 'خلاصه را در ویرایشگر بررسی کنید.');
    }
    foreach (['seo_keyword','seo_title','seo_description'] as $field) {
        if (($item[$field] ?? null) !== null && !is_string($item[$field])) {
            $fail('source.metadata_invalid', 'content.metadata.' . $field, 'اطلاعات سئوی ذخیره‌شده معتبر نیست.', 'اطلاعات سئو را در ویرایشگر بررسی کنید.');
        }
    }
    if (($item['robots'] ?? null) !== null && !is_string($item['robots'])) {
        $fail('source.metadata_invalid', 'content.metadata.robots', 'تنظیم robots ذخیره‌شده معتبر نیست.', 'تنظیم robots را در ویرایشگر بررسی کنید.');
    }
    $metadata = [
        'title' => $item['title'],
        'slug' => $item['slug'],
        'excerpt' => $item['excerpt'],
        'seo_keyword' => is_string($item['seo_keyword'] ?? null) ? $item['seo_keyword'] : '',
        'seo_title' => is_string($item['seo_title'] ?? null) ? $item['seo_title'] : '',
        'seo_description' => is_string($item['seo_description'] ?? null) ? $item['seo_description'] : '',
        'robots' => is_string($item['robots'] ?? null) ? $item['robots'] : null,
    ];

    if ($type === 'article') {
        $publishedAt = $item['published_at'] ?? null;
        if ($publishedAt === null || $publishedAt === '') {
            $metadata['published_at'] = null;
        } elseif (is_string($publishedAt)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $publishedAt, new DateTimeZone('UTC'));
            $dateErrors = DateTimeImmutable::getLastErrors();
            if ($date === false
                || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
                || $date->format('Y-m-d H:i:s') !== $publishedAt) {
                $fail('source.published_at_invalid', 'content.metadata.published_at', 'تاریخ انتشار ذخیره‌شده مقاله معتبر نیست.', 'تاریخ انتشار را در ویرایشگر بررسی کنید.');
            }
            $metadata['published_at'] = $date->format('Y-m-d\\TH:i:s\\Z');
        } else {
            $fail('source.published_at_invalid', 'content.metadata.published_at', 'نوع تاریخ انتشار مقاله معتبر نیست.', 'تاریخ انتشار را در ویرایشگر بررسی کنید.');
        }
    }

    $sourceDocument = $item['source_document']['content'];
    try {
        $portableDocument = cms_content_transfer_export_document($pdo, $sourceDocument);
    } catch (CmsMediaTransferResolutionException $exception) {
        $fail($exception->errorCode, $exception->jsonPath, $exception->getMessage(), 'رسانه مبدأ را در کتابخانه رسانه بررسی کنید؛ فایل خروجی بدون رسانه ناسازگار ساخته نمی‌شود.');
    } catch (Throwable $exception) {
        $fail('source.document_export_failed', 'content.document', 'ساختار سند یا رسانه‌های آن قابل خروجی‌گیری امن نیست.', 'سند و رسانه‌های استفاده‌شده را در ویرایشگر بررسی کنید.');
    }

    // Render a body-only review snapshot with portable placeholders, never source-local media URLs.
    $renderDocument = $sourceDocument;
    unset($renderDocument['template_assets']);
    foreach (($portableDocument['sections'] ?? []) as $index => $section) {
        if (!is_array($section)) continue;
        foreach (['image_url', 'video_url', 'video_poster'] as $field) {
            $descriptor = $section[$field] ?? null;
            if (is_array($descriptor) && is_string($descriptor['sha256'] ?? null)) {
                $renderDocument['sections'][$index][$field] = '/__kaveh-transfer-media/' . $descriptor['sha256'];
            }
        }
    }
    try {
        if (!function_exists('cms_content_render_document')) {
            throw new RuntimeException('Content renderer is unavailable.');
        }
        $html = cms_content_render_document($renderDocument);
    } catch (Throwable $exception) {
        $fail('source.html_render_failed', 'content.html', 'نسخه نمایشی HTML از سند مبدأ تولید نشد.', 'ساختار بخش‌ها و HTML سفارشی را بررسی کنید.');
    }

    $content = [
        'metadata' => $metadata,
        'document' => $portableDocument,
        'html' => $html,
    ];
    if ($type === 'article') {
        $contentId = (int) ($item['id'] ?? 0);
        if ($contentId < 1) {
            $fail('source.article_identity_invalid', 'content.categories', 'شناسه داخلی مقاله مبدأ برای خواندن دسته‌بندی‌ها معتبر نیست.', 'مقاله را دوباره از فهرست مقالات باز کنید.');
        }
        try {
            $statement = $pdo->prepare(
                'SELECT category.name, category.slug, COALESCE(category.description, \'\') AS description
                 FROM content_item_categories AS relation
                 INNER JOIN content_categories AS category ON category.id = relation.category_id
                 WHERE relation.content_item_id = :content_id
                 ORDER BY category.id ASC'
            );
            $statement->execute(['content_id' => $contentId]);
            $content['categories'] = array_map(
                static fn (array $category): array => [
                    'name' => (string) $category['name'],
                    'slug' => (string) $category['slug'],
                    'description' => (string) $category['description'],
                ],
                $statement->fetchAll(PDO::FETCH_ASSOC)
            );
        } catch (Throwable $exception) {
            $fail('source.categories_unavailable', 'content.categories', 'دسته‌بندی‌های مقاله از پایگاه داده خوانده نشدند.', 'ساختار دسته‌بندی‌های مقاله را بررسی کنید و دوباره خروجی بگیرید.');
        }
    }

    $timestamp = $exportedAt ?? new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
    $envelope = [
        'format' => CMS_CONTENT_TRANSFER_FORMAT,
        'format_version' => CMS_CONTENT_TRANSFER_VERSION,
        'content_type' => $type,
        'exported_at' => $timestamp->format(DATE_ATOM),
        'content' => $content,
    ];

    try {
        $json = json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    } catch (JsonException $exception) {
        $fail('export.json_encode_failed', '
 * Returns a normalized envelope only when the complete structural validation passes.
 */
function cms_content_transfer_validate_json(string $json, string $expectedType): array
{
    $errors = [];
    $decoded = null;

    if (!in_array($expectedType, ['page', 'article'], true)) {
        $errors[] = cms_content_transfer_issue('target.type_mismatch', '$.content_type', 'نوع محتوای مقصد معتبر نیست.', 'صفحه یا مقاله مقصد را دوباره باز کنید.');
    } elseif ($json === '') {
        $errors[] = cms_content_transfer_issue('upload.missing', '$', 'فایل انتقال خالی است.', 'یک فایل JSON معتبر انتخاب کنید.');
    } elseif (strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        $errors[] = cms_content_transfer_issue('upload.too_large', '$', 'حجم فایل از پنج مگابایت بیشتر است.', 'فایل را کوچک‌تر کنید و دوباره تلاش کنید.');
    } elseif (preg_match('//u', $json) !== 1) {
        $errors[] = cms_content_transfer_issue('json.invalid_utf8', '$', 'فایل با کدگذاری UTF-8 معتبر نیست.', 'فایل را با کدگذاری UTF-8 ذخیره کنید.');
    } else {
        $decodeSucceeded = false;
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
            $errors[] = cms_content_transfer_issue($code, '$', $message, $action);
        }

        if ($decodeSucceeded && !$decoded instanceof stdClass) {
            $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه فایل باید یک شیء JSON باشد، نه آرایه یا مقدار منفرد.', 'ساختار فایل را با یک شیء JSON آغاز کنید.');
        } elseif ($decoded instanceof stdClass) {
            $nodes = 0;
            cms_content_transfer_walk($decoded, '$', 0, $nodes, $errors);
            cms_content_transfer_check_keys(
                $decoded,
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                '$',
                $errors
            );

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
            if (!(($decoded->content ?? null) instanceof stdClass) || cms_content_transfer_object_keys($decoded->content) === []) {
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
, 'تبدیل محتوای مبدأ به فایل JSON ناموفق بود.', 'متن‌های دارای نویسه نامعتبر را در محتوا بررسی کنید.');
    }
    if (strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        $fail('export.too_large', '
 * Returns a normalized envelope only when the complete structural validation passes.
 */
function cms_content_transfer_validate_json(string $json, string $expectedType): array
{
    $errors = [];
    $decoded = null;

    if (!in_array($expectedType, ['page', 'article'], true)) {
        $errors[] = cms_content_transfer_issue('target.type_mismatch', '$.content_type', 'نوع محتوای مقصد معتبر نیست.', 'صفحه یا مقاله مقصد را دوباره باز کنید.');
    } elseif ($json === '') {
        $errors[] = cms_content_transfer_issue('upload.missing', '$', 'فایل انتقال خالی است.', 'یک فایل JSON معتبر انتخاب کنید.');
    } elseif (strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        $errors[] = cms_content_transfer_issue('upload.too_large', '$', 'حجم فایل از پنج مگابایت بیشتر است.', 'فایل را کوچک‌تر کنید و دوباره تلاش کنید.');
    } elseif (preg_match('//u', $json) !== 1) {
        $errors[] = cms_content_transfer_issue('json.invalid_utf8', '$', 'فایل با کدگذاری UTF-8 معتبر نیست.', 'فایل را با کدگذاری UTF-8 ذخیره کنید.');
    } else {
        $decodeSucceeded = false;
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
            $errors[] = cms_content_transfer_issue($code, '$', $message, $action);
        }

        if ($decodeSucceeded && !$decoded instanceof stdClass) {
            $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه فایل باید یک شیء JSON باشد، نه آرایه یا مقدار منفرد.', 'ساختار فایل را با یک شیء JSON آغاز کنید.');
        } elseif ($decoded instanceof stdClass) {
            $nodes = 0;
            cms_content_transfer_walk($decoded, '$', 0, $nodes, $errors);
            cms_content_transfer_check_keys(
                $decoded,
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                '$',
                $errors
            );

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
            if (!(($decoded->content ?? null) instanceof stdClass) || cms_content_transfer_object_keys($decoded->content) === []) {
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
, 'حجم فایل خروجی از پنج مگابایت بیشتر است.', 'حجم HTML یا محتوای متنی را کاهش دهید؛ فایل‌های رسانه‌ای داخل JSON ذخیره نمی‌شوند.');
    }

    $validated = cms_content_transfer_validate_json($json, $type);
    if (!$validated['ok']) {
        $errors = $validated['errors'];
        throw new CmsContentTransferExportException($errors, 'محتوای مبدأ با قالب انتقال نسخه اول سازگار نیست: ' . cms_content_transfer_error_report($errors, (int) ($validated['additional_errors'] ?? 0)));
    }
    return $json;
}

/**
 * Parse and validate one complete transfer file entirely in memory.
 * Returns a normalized envelope only when the complete structural validation passes.
 */
function cms_content_transfer_validate_json(string $json, string $expectedType): array
{
    $errors = [];
    $decoded = null;

    if (!in_array($expectedType, ['page', 'article'], true)) {
        $errors[] = cms_content_transfer_issue('target.type_mismatch', '$.content_type', 'نوع محتوای مقصد معتبر نیست.', 'صفحه یا مقاله مقصد را دوباره باز کنید.');
    } elseif ($json === '') {
        $errors[] = cms_content_transfer_issue('upload.missing', '$', 'فایل انتقال خالی است.', 'یک فایل JSON معتبر انتخاب کنید.');
    } elseif (strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        $errors[] = cms_content_transfer_issue('upload.too_large', '$', 'حجم فایل از پنج مگابایت بیشتر است.', 'فایل را کوچک‌تر کنید و دوباره تلاش کنید.');
    } elseif (preg_match('//u', $json) !== 1) {
        $errors[] = cms_content_transfer_issue('json.invalid_utf8', '$', 'فایل با کدگذاری UTF-8 معتبر نیست.', 'فایل را با کدگذاری UTF-8 ذخیره کنید.');
    } else {
        $decodeSucceeded = false;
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
            $errors[] = cms_content_transfer_issue($code, '$', $message, $action);
        }

        if ($decodeSucceeded && !$decoded instanceof stdClass) {
            $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه فایل باید یک شیء JSON باشد، نه آرایه یا مقدار منفرد.', 'ساختار فایل را با یک شیء JSON آغاز کنید.');
        } elseif ($decoded instanceof stdClass) {
            $nodes = 0;
            cms_content_transfer_walk($decoded, '$', 0, $nodes, $errors);
            cms_content_transfer_check_keys(
                $decoded,
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                ['format', 'format_version', 'content_type', 'exported_at', 'content'],
                '$',
                $errors
            );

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
            if (!(($decoded->content ?? null) instanceof stdClass) || cms_content_transfer_object_keys($decoded->content) === []) {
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
