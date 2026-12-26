<?php
declare(strict_types=1);

require_once __DIR__ . '/content_transfer.php';
require_once __DIR__ . '/content_renderer.php';
require_once __DIR__ . '/media_storage.php';
require_once __DIR__ . '/media_repository.php';

/** Render a copyable Persian report for a rejected export without exposing internals. */
function cms_content_transfer_export_error_report(array $errors): string
{
    $lines = ['ساخت فایل خروجی انجام نشد؛ محتوای سایت بدون تغییر باقی ماند.'];
    foreach (array_slice($errors, 0, CMS_CONTENT_TRANSFER_MAX_ERRORS) as $error) {
        if (!is_array($error)) continue;
        $lines[] = '';
        $lines[] = 'کد خطا: ' . (string) ($error['code'] ?? 'export.invalid');
        $lines[] = 'مسیر محتوا: ' . (string) ($error['path'] ?? '$');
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

/**
 * Build a complete v1 transfer JSON string from an item already integrity-checked
 * by cms_content_repository_find(). This function is read-only and writes no files.
 */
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
    if (($item['excerpt'] ?? null) !== null && !is_string($item['excerpt'])) {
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
        'excerpt' => is_string($item['excerpt'] ?? null) ? $item['excerpt'] : '',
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
        error_log('CMS content transfer document export failed: ' . get_class($exception) . ': ' . $exception->getMessage());
        $fail('source.document_export_failed', 'content.document', 'ساختار سند یا رسانه‌های آن قابل خروجی‌گیری امن نیست.', 'گزارش خطای PHP را برای تشخیص علت بررسی کنید.');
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
        $fail('export.json_encode_failed', '$', 'تبدیل محتوای مبدأ به فایل JSON ناموفق بود.', 'متن‌های دارای نویسه نامعتبر را در محتوا بررسی کنید.');
    }
    if (strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES) {
        $fail('export.too_large', '$', 'حجم فایل خروجی از پنج مگابایت بیشتر است.', 'حجم HTML یا محتوای متنی را کاهش دهید؛ فایل‌های رسانه‌ای داخل JSON ذخیره نمی‌شوند.');
    }

    $validated = cms_content_transfer_validate_json($json, $type);
    if (!$validated['ok']) {
        $errors = $validated['errors'];
        throw new CmsContentTransferExportException($errors, cms_content_transfer_export_error_report($errors));
    }
    return $json;
}
