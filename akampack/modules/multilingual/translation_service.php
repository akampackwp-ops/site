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


/** Validate and persist an optional target locale. The Persian source locale cannot be disabled. */
function cms_multilingual_save_language(PDO $pdo, array $input): void
{
    $locale = $input['locale'] ?? null;
    $enabled = $input['enabled'] ?? null;
    $native = $input['native_name'] ?? null;
    $english = $input['english_name'] ?? null;
    $direction = $input['direction'] ?? null;
    if (!is_string($locale)
        || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
        || $locale === 'fa-IR'
        || !is_bool($enabled)
        || !is_string($native) || trim($native) === '' || strlen($native) > 100 || preg_match('//u', $native) !== 1
        || !is_string($english) || trim($english) === '' || strlen($english) > 100 || preg_match('//u', $english) !== 1
        || !is_string($direction) || !in_array($direction, ['ltr', 'rtl'], true)) {
        throw new InvalidArgumentException('تنظیمات زبان مقصد معتبر نیست.');
    }
    $statement = $pdo->prepare(
        'INSERT INTO mod_multilingual_languages (locale, native_name, english_name, direction, is_source, is_enabled)
         VALUES (:locale, :native_name, :english_name, :direction, 0, :enabled)
         ON DUPLICATE KEY UPDATE native_name = VALUES(native_name),
            english_name = VALUES(english_name), direction = VALUES(direction),
            is_enabled = VALUES(is_enabled), is_source = 0'
    );
    $statement->execute([
        'locale' => $locale,
        'native_name' => trim($native),
        'english_name' => trim($english),
        'direction' => $direction,
        'enabled' => $enabled ? 1 : 0,
    ]);
}

/** Read the small, shared Persian UI strings and navigation labels that are translated once per site. */
function cms_multilingual_shared_sources(PDO $pdo): array
{
    $sources = [];
    $settings = $pdo->query(
        'SELECT site_name, site_tagline FROM site_settings WHERE id = 1'
    )->fetch(PDO::FETCH_ASSOC);
    if (is_array($settings)) {
        foreach (['site_name' => 'site:footer:site_name', 'site_tagline' => 'site:footer:tagline'] as $field => $key) {
            $value = trim((string) ($settings[$field] ?? ''));
            if ($value !== '') $sources[] = ['key' => $key, 'source' => $value];
        }
    }
    $menuRows = $pdo->query(
        "SELECT m.slug, i.id, i.title
         FROM site_menus m INNER JOIN site_menu_items i ON i.menu_id = m.id
         WHERE m.status = 'published' AND i.status = 'active'
         ORDER BY m.slug, i.sort_order, i.id"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($menuRows as $row) {
        $sources[] = [
            'key' => 'menu:' . $row['slug'] . ':item:' . (int) $row['id'] . ':title',
            'source' => (string) $row['title'],
        ];
    }
    foreach ([
        'nav:menu_toggle' => 'فهرست سایت',
        'blog:published_heading' => 'مطالب منتشرشده',
        'content:article_label' => 'مقاله',
        'content:page_label' => 'برگه',
        'navigation:back_home' => 'بازگشت به صفحه اصلی',
        'content:not_found' => 'صفحه پیدا نشد',
    ] as $key => $value) {
        $sources[] = ['key' => $key, 'source' => $value];
    }
    return $sources;
}

/** Export one translation bundle for all reusable site chrome, including each menu only once. */
function cms_multilingual_export_shared(PDO $pdo, string $targetLocale): array
{
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $targetLocale) !== 1
        || $targetLocale === 'fa-IR') {
        throw new InvalidArgumentException('زبان مقصد معتبر نیست.');
    }
    $segments = [];
    foreach (cms_multilingual_shared_sources($pdo) as $item) {
        $segments[] = [
            'id' => 'sh_' . substr(hash('sha256', $item['key']), 0, 20),
            'key' => $item['key'],
            'source' => $item['source'],
            'source_hash' => hash('sha256', $item['source']),
            'translation' => '',
        ];
    }
    return [
        'format' => 'kaveh-shared-translation-package',
        'schema' => 1,
        'source_locale' => 'fa-IR',
        'target_locale' => $targetLocale,
        'segments' => $segments,
        'instructions' => [
            'Translate each shared segment exactly once for this locale.',
            'Preserve every id, key and source_hash.',
            'These strings are shared by all pages; do not create page-specific copies.',
        ],
    ];
}

/** Import reusable site chrome translations; stale or unknown source strings are rejected. */
function cms_multilingual_import_shared(PDO $pdo, array $package): int
{
    if (($package['format'] ?? null) !== 'kaveh-shared-translation-package'
        || ($package['schema'] ?? null) !== 1
        || ($package['source_locale'] ?? null) !== 'fa-IR'
        || !is_string($package['target_locale'] ?? null)
        || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $package['target_locale']) !== 1
        || $package['target_locale'] === 'fa-IR'
        || !is_array($package['segments'] ?? null)
        || !array_is_list($package['segments'])) {
        throw new InvalidArgumentException('ساختار بسته ترجمه اجزای مشترک معتبر نیست.');
    }
    $locale = $package['target_locale'];
    $enabled = $pdo->prepare('SELECT 1 FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 AND is_source = 0');
    $enabled->execute(['locale' => $locale]);
    if ($enabled->fetchColumn() === false) {
        throw new InvalidArgumentException('زبان مقصد فعال نیست.');
    }
    $current = [];
    foreach (cms_multilingual_shared_sources($pdo) as $item) $current[$item['key']] = $item['source'];
    if (count($package['segments']) !== count($current)) {
        throw new RuntimeException('اجزای مشترک سایت پس از تهیه بسته تغییر کرده‌اند؛ خروجی جدید بگیرید.');
    }
    $upsert = $pdo->prepare(
        "INSERT INTO mod_multilingual_shared (component_key, locale, source_hash, translation, status)
         VALUES (:component_key, :locale, :source_hash, :translation, 'approved')
         ON DUPLICATE KEY UPDATE source_hash = VALUES(source_hash),
            translation = VALUES(translation), status = 'approved'"
    );
    $seen = [];
    foreach ($package['segments'] as $segment) {
        if (!is_array($segment)
            || !is_string($segment['key'] ?? null)
            || !is_string($segment['id'] ?? null)
            || !is_string($segment['source'] ?? null)
            || !is_string($segment['source_hash'] ?? null)
            || !is_string($segment['translation'] ?? null)
            || !isset($current[$segment['key']])
            || isset($seen[$segment['key']])
            || $current[$segment['key']] !== $segment['source']
            || !hash_equals(hash('sha256', $current[$segment['key']]), $segment['source_hash'])
            || $segment['id'] !== 'sh_' . substr(hash('sha256', $segment['key']), 0, 20)
            || trim($segment['translation']) === ''
            || strlen($segment['translation']) > 2000
            || preg_match('//u', $segment['translation']) !== 1) {
            throw new InvalidArgumentException('یک یا چند ترجمه مشترک ناقص، تکراری یا قدیمی است.');
        }
        $seen[$segment['key']] = true;
        $upsert->execute([
            'component_key' => $segment['key'],
            'locale' => $locale,
            'source_hash' => $segment['source_hash'],
            'translation' => trim($segment['translation']),
        ]);
    }
    $queue = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES ('site', 'shared-chrome', :locale, 'shared-translation-updated', 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), updated_at = CURRENT_TIMESTAMP"
    );
    $queue->execute(['locale' => $locale]);
    return count($seen);
}

/** Queue all currently known translations for a safe, bounded background rebuild. */
function cms_multilingual_queue_rebuild(PDO $pdo, bool $force = false): int
{
    $locales = $pdo->query(
        'SELECT locale FROM mod_multilingual_languages WHERE is_enabled = 1 AND is_source = 0'
    )->fetchAll(PDO::FETCH_COLUMN);
    $entries = $pdo->query(
        "SELECT source_content_id, locale, source_hash
         FROM mod_multilingual_entries WHERE status IN ('published','review','draft')"
    )->fetchAll(PDO::FETCH_ASSOC);
    $insert = $pdo->prepare(
        "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
         VALUES (:target_type, :target_key, :locale, :reason, 'pending')
         ON DUPLICATE KEY UPDATE reason = VALUES(reason), updated_at = CURRENT_TIMESTAMP"
    );
    $count = 0;
    foreach ($entries as $entry) {
        if (!in_array($entry['locale'], $locales, true)) continue;
        $source = $pdo->prepare('SELECT source_hash FROM content_items WHERE public_id = :id');
        $source->execute(['id' => $entry['source_content_id']]);
        $currentHash = $source->fetchColumn();
        if ($force || !is_string($currentHash) || !hash_equals((string) $entry['source_hash'], $currentHash)) {
            $insert->execute([
                'target_type' => 'entry',
                'target_key' => $entry['source_content_id'],
                'locale' => $entry['locale'],
                'reason' => $force ? 'forced-rebuild' : 'source-changed',
            ]);
            $count += $insert->rowCount() > 0 ? 1 : 0;
        }
    }
    foreach ($locales as $locale) {
        $insert->execute([
            'target_type' => 'site',
            'target_key' => 'shared-chrome',
            'locale' => $locale,
            'reason' => $force ? 'forced-rebuild' : 'consistency-check',
        ]);
        $count += $insert->rowCount() > 0 ? 1 : 0;
    }
    return $count;
}
