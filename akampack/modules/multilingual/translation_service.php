<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/content_json.php';

/** Escape one JSON Pointer token according to RFC 6901. */
function cms_multilingual_pointer_token(string $token): string
{
    return str_replace(['~', '/'], ['~0', '~1'], $token);
}

/** Collect only user-facing text fields; structural values and arbitrary HTML are excluded. */
function cms_multilingual_collect_segments(array $value, string $path = ''): array
{
    $translatable = ['title', 'eyebrow', 'heading', 'body', 'image_alt', 'image_caption'];
    $segments = [];
    foreach ($value as $key => $child) {
        $childPath = $path . '/' . cms_multilingual_pointer_token((string) $key);
        if (is_string($child) && in_array((string) $key, $translatable, true) && trim($child) !== '') {
            $segments[] = [
                'id' => 's_' . substr(hash('sha256', $childPath), 0, 20),
                'path' => $childPath,
                'source' => $child,
                'translation' => '',
            ];
        } elseif (is_array($child) && !array_is_list($child)) {
            $segments = array_merge($segments, cms_multilingual_collect_segments($child, $childPath));
        } elseif (is_array($child) && array_is_list($child)) {
            foreach ($child as $index => $item) {
                if (is_array($item)) {
                    $segments = array_merge(
                        $segments,
                        cms_multilingual_collect_segments($item, $childPath . '/' . $index)
                    );
                }
            }
        }
    }
    return $segments;
}

/** Build a portable translation package; this package is an exchange file, not persistent content storage. */
function cms_multilingual_export_package(PDO $pdo, string $sourceContentId, string $targetLocale): array
{
    if (!cms_content_json_id_is_valid($sourceContentId)
        || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $targetLocale) !== 1
        || $targetLocale === 'fa-IR') {
        throw new InvalidArgumentException('شناسه محتوا یا زبان مقصد معتبر نیست.');
    }

    $query = $pdo->prepare(
        'SELECT public_id, content_type, title, excerpt, seo_title, seo_description, status
         FROM content_items WHERE public_id = :public_id LIMIT 1'
    );
    $query->execute(['public_id' => $sourceContentId]);
    $source = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($source)) {
        throw new RuntimeException('محتوای فارسی موردنظر پیدا نشد.');
    }

    $loaded = cms_content_json_load((string) $source['content_type'], $sourceContentId);
    $segments = cms_multilingual_collect_segments($loaded['document']['content']);
    if ($segments === []) {
        throw new RuntimeException('در محتوای انتخاب‌شده رشته قابل‌ترجمه‌ای پیدا نشد.');
    }

    return [
        'format' => 'kaveh-translation-package',
        'schema' => 1,
        'source' => [
            'content_id' => $sourceContentId,
            'content_type' => $source['content_type'],
            'locale' => 'fa-IR',
            'revision' => $loaded['document']['revision'],
            'sha256' => $loaded['hash'],
            'title' => $source['title'],
            'excerpt' => $source['excerpt'],
            'seo_title' => $source['seo_title'],
            'seo_description' => $source['seo_description'],
        ],
        'target' => [
            'locale' => $targetLocale,
            'title' => '',
            'excerpt' => '',
            'slug' => '',
            'category' => '',
            'seo_title' => '',
            'seo_description' => '',
        ],
        'segments' => $segments,
        'instructions' => [
            'Preserve every segment id and path exactly.',
            'Translate only the translation fields and target metadata.',
            'Do not remove placeholders, product codes, measurements or URLs.',
            'Return valid UTF-8 JSON using this same schema.',
        ],
    ];
}

/** Resolve a JSON Pointer against an array and replace its terminal string value. */
function cms_multilingual_pointer_set(array &$document, string $pointer, string $translation): void
{
    if ($pointer === '' || $pointer[0] !== '/') {
        throw new InvalidArgumentException('مسیر قطعه ترجمه معتبر نیست.');
    }
    $tokens = array_map(
        static fn (string $token): string => str_replace(['~1', '~0'], ['/', '~'], $token),
        explode('/', substr($pointer, 1))
    );
    $cursor =& $document;
    foreach ($tokens as $index => $token) {
        if ($index === count($tokens) - 1) {
            if (!array_key_exists($token, $cursor) || !is_string($cursor[$token])) {
                throw new InvalidArgumentException('مسیر قطعه با ساختار منبع مطابقت ندارد.');
            }
            $cursor[$token] = $translation;
            return;
        }
        if (!array_key_exists($token, $cursor) || !is_array($cursor[$token])) {
            throw new InvalidArgumentException('مسیر قطعه با ساختار منبع مطابقت ندارد.');
        }
        $cursor =& $cursor[$token];
    }
}

/** Validate an exchange package against the current source and prepare translated content in memory. */
function cms_multilingual_import_package(PDO $pdo, array $package): array
{
    if (($package['format'] ?? null) !== 'kaveh-translation-package'
        || ($package['schema'] ?? null) !== 1
        || !is_array($package['source'] ?? null)
        || !is_array($package['target'] ?? null)
        || !is_array($package['segments'] ?? null)
        || !array_is_list($package['segments'])) {
        throw new InvalidArgumentException('ساختار فایل تبادل ترجمه معتبر نیست.');
    }

    $source = $package['source'];
    $target = $package['target'];
    $id = $source['content_id'] ?? null;
    $type = $source['content_type'] ?? null;
    $locale = $target['locale'] ?? null;
    if (!is_string($id) || !cms_content_json_id_is_valid($id)
        || !is_string($type) || !cms_content_json_type_is_valid($type)
        || !is_string($locale)
        || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1
        || $locale === 'fa-IR'
        || !is_int($source['revision'] ?? null)
        || !is_string($source['sha256'] ?? null)
        || preg_match('/\A[a-f0-9]{64}\z/D', $source['sha256']) !== 1) {
        throw new InvalidArgumentException('فراداده منبع یا زبان مقصد معتبر نیست.');
    }

    $loaded = cms_content_json_load($type, $id);
    if ($loaded['document']['revision'] !== $source['revision']
        || !hash_equals($loaded['hash'], $source['sha256'])) {
        throw new RuntimeException('منبع فارسی پس از تهیه فایل ترجمه تغییر کرده است؛ خروجی جدید بگیرید.');
    }

    $expected = cms_multilingual_collect_segments($loaded['document']['content']);
    $expectedById = [];
    foreach ($expected as $segment) $expectedById[$segment['id']] = $segment;

    if (count($package['segments']) !== count($expectedById)) {
        throw new InvalidArgumentException('تعداد قطعه‌های فایل ترجمه با نسخه منبع برابر نیست.');
    }

    $seen = [];
    $translated = $loaded['document']['content'];
    foreach ($package['segments'] as $segment) {
        if (!is_array($segment)
            || !is_string($segment['id'] ?? null)
            || !is_string($segment['path'] ?? null)
            || !is_string($segment['translation'] ?? null)
            || !isset($expectedById[$segment['id']])
            || isset($seen[$segment['id']])
            || $expectedById[$segment['id']]['path'] !== $segment['path']
            || $expectedById[$segment['id']]['source'] !== ($segment['source'] ?? null)
            || trim($segment['translation']) === ''
            || strlen($segment['translation']) > 20000
            || preg_match('//u', $segment['translation']) !== 1) {
            throw new InvalidArgumentException('یک یا چند قطعه ترجمه ناقص، تکراری یا دستکاری‌شده است.');
        }
        $seen[$segment['id']] = true;
        cms_multilingual_pointer_set($translated, $segment['path'], $segment['translation']);
    }

    foreach (['title', 'slug'] as $required) {
        if (!is_string($target[$required] ?? null) || trim($target[$required]) === '') {
            throw new InvalidArgumentException('عنوان و نامک زبان مقصد الزامی است.');
        }
    }
    if (preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $target['slug']) !== 1
        || strlen($target['slug']) > 190) {
        throw new InvalidArgumentException('نامک زبان مقصد معتبر نیست.');
    }
    $metadataLimits = [
        'title' => 360,
        'excerpt' => 1000,
        'category' => 190,
        'seo_title' => 360,
        'seo_description' => 500,
    ];
    foreach ($metadataLimits as $field => $limit) {
        if (isset($target[$field]) && (!is_string($target[$field])
            || strlen($target[$field]) > $limit
            || preg_match('//u', $target[$field]) !== 1)) {
            throw new InvalidArgumentException('طول یا قالب فراداده ترجمه معتبر نیست: ' . $field);
        }
    }

    return [
        'source_content_id' => $id,
        'content_type' => $type,
        'locale' => $locale,
        'content' => $translated,
        'metadata' => [
            'title' => trim($target['title']),
            'slug' => $target['slug'],
            'excerpt' => trim((string) ($target['excerpt'] ?? '')),
            'category' => trim((string) ($target['category'] ?? '')),
            'seo_title' => trim((string) ($target['seo_title'] ?? '')),
            'seo_description' => trim((string) ($target['seo_description'] ?? '')),
        ],
        'source_revision' => $loaded['document']['revision'],
        'source_hash' => $loaded['hash'],
    ];
}

/** Return enabled locale definitions without loading any translated HTML. */
function cms_multilingual_languages(PDO $pdo): array
{
    $statement = $pdo->query(
        'SELECT locale, native_name, english_name, direction, is_source
         FROM mod_multilingual_languages WHERE is_enabled = 1 ORDER BY is_source DESC, native_name ASC'
    );
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}
