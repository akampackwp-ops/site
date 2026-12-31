<?php
declare(strict_types=1);

/** Private, site-wide SEO configuration. Content-specific SEO remains in content_items. */
function cms_seo_storage_directory(): string
{
    if (!defined('CMS_PRIVATE_PATH') || !is_dir(CMS_PRIVATE_PATH) || is_link(CMS_PRIVATE_PATH)) {
        throw new RuntimeException('فضای خصوصی سئو در دسترس نیست.');
    }
    $directory = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'seo';
    if (is_link($directory)) {
        throw new RuntimeException('مسیر تنظیمات سئو معتبر نیست.');
    }
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت فضای خصوصی سئو ناموفق بود.');
    }
    $real = realpath($directory);
    if ($real === false || is_link($directory) || !is_dir($real) || !is_readable($real) || !is_writable($real)) {
        throw new RuntimeException('فضای خصوصی سئو امن یا قابل‌نوشتن نیست.');
    }
    if (PHP_OS_FAMILY !== 'Windows' && !@chmod($real, 0700)) {
        throw new RuntimeException('مجوز فضای خصوصی سئو تنظیم نشد.');
    }
    $documentRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($documentRoot !== false) {
        $base = rtrim(str_replace(chr(92), '/', $documentRoot), '/');
        $path = str_replace(chr(92), '/', $real);
        if (PHP_OS_FAMILY === 'Windows') {
            $base = strtolower($base);
            $path = strtolower($path);
        }
        if ($path === $base || str_starts_with($path, $base . '/')) {
            throw new RuntimeException('تنظیمات سئو باید خارج از DocumentRoot ذخیره شوند.');
        }
    }
    return $real;
}

function cms_seo_settings_path(): string
{
    return cms_seo_storage_directory() . DIRECTORY_SEPARATOR . 'settings.json';
}

function cms_seo_settings_defaults(): array
{
    return [
        'schema' => 1,
        'site_url' => '',
        'title_template' => '{title} | {site}',
        'default_description' => '',
        'robots' => 'index,follow',
        'discourage_search_engines' => false,
        'sitemap_enabled' => true,
        'updated_at' => null,
    ];
}

function cms_seo_host_is_nonproduction(string $host): bool
{
    $host = strtolower(trim($host, ".[]"));
    if ($host === '' || in_array($host, ['localhost', 'localhost.localdomain'], true)
        || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')
        || str_ends_with($host, '.test') || str_ends_with($host, '.invalid')
        || preg_match('/\\A(?:dev|development|stage|staging|test|testing|preview)(?:[-.]|$)/', $host) === 1) {
        return true;
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
    return false;
}

/** Derive the canonical origin from the current virtual host, never from an unchecked URL field. */
function cms_seo_detect_request_site_url(): string
{
    $hostHeader = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $serverName = strtolower(trim((string) ($_SERVER['SERVER_NAME'] ?? ''), ".[]"));
    if ($hostHeader === '' || $serverName === '') return '';
    $parts = parse_url('http://' . $hostHeader);
    if (!is_array($parts) || !is_string($parts['host'] ?? null)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query'])
        || isset($parts['fragment']) || (isset($parts['path']) && $parts['path'] !== '')) {
        return '';
    }
    $host = strtolower(trim((string) $parts['host'], ".[]"));
    if ($host === '' || $host !== $serverName) return '';
    if (filter_var($host, FILTER_VALIDATE_IP) === false
        && !cms_seo_host_is_nonproduction($host)
        && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) return '';
    $local = cms_seo_host_is_nonproduction($host);
    $scheme = $local ? 'http' : 'https';
    $port = isset($parts['port']) ? (int) $parts['port'] : null;
    if ($port !== null && ($port < 1 || $port > 65535)) return '';
    $portSuffix = $local && $port !== null && !(($scheme === 'http' && $port === 80)) ? ':' . $port : '';
    $basePath = defined('CMS_BASE_PATH') ? rtrim((string) CMS_BASE_PATH, '/') : '';
    if ($basePath !== '' && ($basePath[0] !== '/' || str_contains($basePath, '..'))) return '';
    $hostForUrl = str_contains($host, ':') ? '[' . $host . ']' : $host;
    return $scheme . '://' . $hostForUrl . $portSuffix . $basePath;
}

function cms_seo_site_url_validate(string $value): string
{
    $value = trim($value);
    if ($value === '') return '';
    if (strlen($value) > 2048 || preg_match('/[\\x00-\\x20\\x7f]/', $value) === 1 || str_contains($value, chr(92))) {
        throw new InvalidArgumentException('نشانی canonical سایت معتبر نیست.');
    }
    $parts = parse_url($value);
    if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || !is_string($parts['host'] ?? null) || $parts['host'] === ''
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535))
        || filter_var($value, FILTER_VALIDATE_URL) === false) {
        throw new InvalidArgumentException('نشانی canonical سایت معتبر نیست.');
    }
    $host = strtolower(trim((string) $parts['host'], '[]'));
    if (!filter_var($host, FILTER_VALIDATE_IP) && !cms_seo_host_is_nonproduction($host)
        && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        throw new InvalidArgumentException('نام دامنه canonical معتبر نیست.');
    }
    $scheme = strtolower((string) $parts['scheme']);
    if ($scheme === 'http' && !cms_seo_host_is_nonproduction($host)) {
        throw new InvalidArgumentException('نشانی HTTP فقط برای محیط محلی یا آزمایشی مجاز است.');
    }
    $path = (string) ($parts['path'] ?? '');
    if ($path !== '' && $path[0] !== '/') throw new InvalidArgumentException('مسیر پایه canonical معتبر نیست.');
    $decoded = rawurldecode($path);
    if (preg_match('/[\\x00-\\x20\\x7f]/', $decoded) === 1 || str_contains($decoded, chr(92))) {
        throw new InvalidArgumentException('مسیر پایه canonical معتبر نیست.');
    }
    foreach (explode('/', $decoded) as $segment) {
        if ($segment === '.' || $segment === '..') throw new InvalidArgumentException('مسیر پایه canonical نمی‌تواند شامل پیمایش مسیر باشد.');
    }
    $path = rtrim($path, '/');
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    return $scheme . '://' . (str_contains($host, ':') ? '[' . $host . ']' : $host) . $port . $path;
}

function cms_seo_static_noindex_marker_sync(bool $enabled): void
{
    $cmsRoot = realpath(dirname(__DIR__));
    $publishedPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'published';
    if ($cmsRoot === false) throw new RuntimeException('ریشه سامانه برای تنظیم noindex معتبر نیست.');
    if (is_link($publishedPath)) throw new RuntimeException('مسیر خروجی ایستا نمی‌تواند symlink باشد.');
    if (!is_dir($publishedPath)) return;
    $publishedRoot = realpath($publishedPath);
    if ($publishedRoot === false || !is_dir($publishedRoot)) return;
    $rootPrefix = rtrim(str_replace(chr(92), '/', $cmsRoot), '/') . '/';
    $publishedNormalized = str_replace(chr(92), '/', $publishedRoot);
    if (!str_starts_with($publishedNormalized . '/', $rootPrefix)) {
        throw new RuntimeException('مسیر خروجی ایستای سئو خارج از ریشه مجاز است.');
    }

    $marker = $publishedRoot . DIRECTORY_SEPARATOR . '.seo-noindex';
    if (is_link($marker) || (file_exists($marker) && !is_file($marker))) {
        throw new RuntimeException('نشانگر محدودسازی ایندکس معتبر نیست.');
    }
    if (!$enabled) {
        if (is_file($marker) && !@unlink($marker)) {
            throw new RuntimeException('غیرفعال‌کردن نشانگر noindex خروجی ایستا ناموفق بود.');
        }
        return;
    }
    if (is_file($marker)) return;

    $temporary = $marker . '.tmp.' . bin2hex(random_bytes(8));
    $handle = @fopen($temporary, 'x+b');
    if (!is_resource($handle)) throw new RuntimeException('نشانگر noindex خروجی ایستا ساخته نشد.');
    try {
        $payload = "noindex,nofollow\n";
        if (fwrite($handle, $payload) !== strlen($payload) || !fflush($handle)) {
            throw new RuntimeException('نوشتن نشانگر noindex خروجی ایستا کامل نشد.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0644)) {
            throw new RuntimeException('مجوز نشانگر noindex خروجی ایستا تنظیم نشد.');
        }
    } catch (Throwable $exception) {
        fclose($handle);
        @unlink($temporary);
        throw $exception;
    }
    fclose($handle);
    if (!@rename($temporary, $marker)) {
        @unlink($temporary);
        throw new RuntimeException('فعال‌سازی نشانگر noindex خروجی ایستا ناموفق بود.');
    }
}

function cms_seo_settings_get(): array
{
    $defaults = cms_seo_settings_defaults();
    $path = cms_seo_settings_path();
    if (is_link($path)) throw new RuntimeException('فایل تنظیمات سئو معتبر نیست.');
    $settings = $defaults;
    if (is_file($path)) {
        $size = @filesize($path);
        if (!is_int($size) || $size < 2 || $size > 32768 || !is_readable($path)) {
            throw new RuntimeException('اندازه یا دسترسی فایل تنظیمات سئو معتبر نیست.');
        }
        $raw = file_get_contents($path);
        $saved = is_string($raw) ? json_decode($raw, true, 16) : null;
        if (!is_array($saved) || array_is_list($saved) || (int) ($saved['schema'] ?? 0) !== 1) {
            throw new RuntimeException('ساختار تنظیمات سئو معتبر نیست.');
        }
        $settings['site_url'] = cms_seo_site_url_validate(is_string($saved['site_url'] ?? null) ? $saved['site_url'] : '');
        $settings['default_description'] = '';
        $settings['discourage_search_engines'] = ($saved['discourage_search_engines'] ?? false) === true;
        $settings['updated_at'] = is_string($saved['updated_at'] ?? null) ? $saved['updated_at'] : null;
    }

    // SEO identity and policy are derived from the site's own identity and runtime.
    $settings['title_template'] = '{title} | {site}';
    $settings['default_description'] = '';
    $settings['robots'] = 'index,follow';
    $settings['sitemap_enabled'] = empty($settings['discourage_search_engines']);

    $detectedUrl = cms_seo_detect_request_site_url();
    if ($detectedUrl !== '') {
        $detectedUrl = cms_seo_site_url_validate($detectedUrl);
        if ($settings['site_url'] !== $detectedUrl) {
            $settings = cms_seo_settings_save([
                'site_url' => $detectedUrl,
                'discourage_search_engines' => !empty($settings['discourage_search_engines']) ? '1' : '0',
            ]);
        } else {
            $settings['site_url'] = $detectedUrl;
        }
    }
    cms_seo_static_noindex_marker_sync(!empty($settings['discourage_search_engines']));
    return $settings;
}

function cms_seo_settings_save(array $input): array
{
    $siteUrlInput = $input['site_url'] ?? '';
    if (!is_string($siteUrlInput)) throw new InvalidArgumentException('نشانی سایت معتبر نیست.');
    $siteUrl = cms_seo_site_url_validate($siteUrlInput);
    $settings = [
        'schema' => 1,
        'site_url' => $siteUrl,
        'title_template' => '{title} | {site}',
        'default_description' => '',
        'robots' => 'index,follow',
        'discourage_search_engines' => in_array((string) ($input['discourage_search_engines'] ?? '0'), ['1', 'true', 'on'], true),
        'sitemap_enabled' => !in_array((string) ($input['discourage_search_engines'] ?? '0'), ['1', 'true', 'on'], true),
        'updated_at' => gmdate(DATE_ATOM),
    ];
    $path = cms_seo_settings_path();
    $directory = dirname($path);
    if (is_link($directory) || is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new RuntimeException('مسیر فایل تنظیمات سئو امن نیست.');
    }
    $json = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    $temporary = $path . '.tmp.' . bin2hex(random_bytes(12));
    $handle = @fopen($temporary, 'x+b');
    if (!is_resource($handle)) throw new RuntimeException('فایل موقت سئو ساخته نشد.');
    try {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) throw new RuntimeException('مجوز فایل موقت سئو تنظیم نشد.');
        $length = strlen($json);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($handle, substr($json, $offset));
            if (!is_int($written) || $written < 1) throw new RuntimeException('ذخیره تنظیمات سئو کامل نشد.');
            $offset += $written;
        }
        if (!fflush($handle) || (function_exists('fsync') && !@fsync($handle))) throw new RuntimeException('همگام‌سازی تنظیمات سئو ناموفق بود.');
    } catch (Throwable $exception) {
        fclose($handle);
        @unlink($temporary);
        throw $exception;
    }
    fclose($handle);
    if (!@rename($temporary, $path)) {
        @unlink($temporary);
        throw new RuntimeException('انتشار اتمیک تنظیمات سئو ناموفق بود.');
    }
    if (PHP_OS_FAMILY !== 'Windows' && !@chmod($path, 0600)) throw new RuntimeException('مجوز فایل تنظیمات سئو تنظیم نشد.');
    cms_seo_static_noindex_marker_sync(!empty($settings['discourage_search_engines']));
    return $settings;
}

function cms_seo_title(string $title, string $siteName, array $settings): string
{
    $template = (string) ($settings['title_template'] ?? '{title} | {site}');
    $result = str_replace(['{title}', '{site}'], [$title, $siteName], $template);
    return trim(preg_replace('/\\s+/u', ' ', $result) ?? $result);
}

function cms_seo_canonical_url(array $settings, string $type = 'home', string $slug = ''): string
{
    $base = rtrim((string) ($settings['site_url'] ?? ''), '/');
    if ($base === '') {
        return '';
    }
    if ($type === 'home' || $type === 'homepage') {
        return $base . '/';
    }
    if (!in_array($type, ['page', 'article'], true) || preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $slug) !== 1) {
        return '';
    }
    $path = $type === 'article' ? '/article/' . rawurlencode($slug) . '/' : '/' . rawurlencode($slug) . '/';
    return $base . $path;
}

function cms_seo_sitemap_xml(PDO $pdo, array $settings, string $map = 'index', int $page = 1): string
{
    if (!empty($settings['discourage_search_engines'])) {
        throw new RuntimeException('نقشه سایت هنگام غیرفعال‌بودن ایندکس موتورهای جست‌وجو منتشر نمی‌شود.');
    }
    $base = rtrim((string) ($settings['site_url'] ?? ''), '/');
    if ($base === '') {
        throw new RuntimeException('برای تولید Sitemap، نشانی canonical و فعال‌بودن Sitemap لازم است.');
    }
    if (!in_array($map, ['index', 'post', 'page', 'category'], true)) {
        throw new InvalidArgumentException('نوع نقشه سایت معتبر نیست.');
    }
    if ($page < 1 || $page > 100000) {
        throw new InvalidArgumentException('شماره بخش نقشه سایت معتبر نیست.');
    }

    $siteSettings = function_exists('cms_settings_repository_get') ? cms_settings_repository_get($pdo) : [];
    $homepageId = (int) ($siteSettings['homepage_page_id'] ?? 0);
    $blogHomepageId = (int) ($siteSettings['blog_homepage_page_id'] ?? 0);
    $xmlHeader = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $stylesheet = '<?xml-stylesheet type="text/xsl" href="' .
        htmlspecialchars($base . '/main-sitemap.xsl', ENT_XML1 | ENT_QUOTES, 'UTF-8') . '"?>' . "\n";

    $formatDate = static function (mixed $value): ?string {
        if (!is_string($value) || trim($value) === '') return null;
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
            return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s+00:00');
        } catch (Throwable $exception) {
            return null;
        }
    };
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

    // Include only published, equivalence-verified translations of published source entries.
    $translationGroups = [];
    $localePrefixes = [];
    $localeRobots = [];
    $multilingualReady = false;
    $sourceDefaultRobots = 'index,follow';
    try {
        $languages = $pdo->query("SELECT locale, url_prefix, robots FROM mod_multilingual_languages WHERE is_enabled = 1")->fetchAll(PDO::FETCH_ASSOC);
        $translationRows = $pdo->query(
            "SELECT e.source_content_id, e.locale, e.content_type, e.slug,
                    COALESCE(e.updated_at, e.published_at) AS last_modified, l.url_prefix,
                    COALESCE(e.robots, l.robots) AS robots
             FROM mod_multilingual_entries e
             INNER JOIN content_items source ON source.public_id = e.source_content_id
                AND source.content_type = e.content_type AND source.status = 'published'
             INNER JOIN mod_multilingual_languages l ON l.locale = e.locale AND l.is_enabled = 1
             WHERE e.status = 'published' AND e.equivalence_verified = 1
                AND COALESCE(e.robots, l.robots) NOT LIKE 'noindex%'
             ORDER BY e.source_content_id, e.locale"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($languages as $language) {
            $localePrefixes[(string) $language['locale']] = (string) $language['url_prefix'];
            $localeRobots[(string) $language['locale']] = (string) ($language['robots'] ?? 'index,follow');
        }
        $sourceRobotsValue = $pdo->query("SELECT robots FROM mod_multilingual_languages WHERE locale = 'fa' AND is_source = 1 LIMIT 1")->fetchColumn();
        if (is_string($sourceRobotsValue)) $sourceDefaultRobots = $sourceRobotsValue;
        foreach ($translationRows as $translation) {
            $type = (string) $translation['content_type'];
            $slug = (string) $translation['slug'];
            if (!in_array($type, ['page', 'article'], true)
                || preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $slug) !== 1) continue;
            $prefix = (string) $translation['url_prefix'];
            $path = ($prefix !== '' ? rawurlencode($prefix) . '/' : '')
                . ($type === 'article' ? 'article/' : '') . rawurlencode($slug) . '/';
            $translationGroups[(string) $translation['source_content_id']][$type][(string) $translation['locale']] = [
                'loc' => $base . '/' . $path,
                'last_modified' => $translation['last_modified'] ?? null,
                'robots' => $translation['robots'] ?? 'index,follow',
            ];
        }
        $multilingualReady = true;
    } catch (Throwable $exception) {
        // The multilingual module is optional; missing tables leave core sitemaps unchanged.
    }
    $makeAlternates = static function (array $versions): array {
        if (isset($versions['fa'])) $versions['x-default'] = $versions['fa'];
        return $versions;
    };
    $translationIndexableExists = $multilingualReady
        ? " OR EXISTS (
            SELECT 1 FROM mod_multilingual_entries sitemap_translation
            INNER JOIN mod_multilingual_languages sitemap_language
                ON sitemap_language.locale = sitemap_translation.locale AND sitemap_language.is_enabled = 1
            WHERE sitemap_translation.source_content_id = ci.public_id
              AND sitemap_translation.content_type = ci.content_type
              AND sitemap_translation.status = 'published'
              AND sitemap_translation.equivalence_verified = 1
              AND COALESCE(sitemap_translation.robots, sitemap_language.robots) NOT LIKE 'noindex%'
        )"
        : '';
    // Reserve room for every enabled locale's translated URL in each child sitemap.
    $sourceBatchSize = max(1, intdiv(45000, max(1, count($localePrefixes) + 1)));
    $sourceOffset = ($page - 1) * $sourceBatchSize;

    $imageUrlsForDocument = static function (array $document) use ($base, $pdo): array {
        $found = [];
        $baseParts = parse_url($base);
        $baseOrigin = is_array($baseParts)
            ? strtolower((string) ($baseParts['scheme'] ?? 'https')) . '://' . (string) ($baseParts['host'] ?? '')
                . (isset($baseParts['port']) ? ':' . (int) $baseParts['port'] : '')
            : $base;
        $basePath = is_array($baseParts) ? rtrim((string) ($baseParts['path'] ?? ''), '/') : '';
        $mediaLookup = $pdo->prepare('SELECT mime_type FROM media_items WHERE public_id = :public_id LIMIT 1');
        $visit = static function (mixed $value, string $key = '') use (&$visit, &$found, $base, $baseOrigin, $basePath, $mediaLookup): void {
            if (is_array($value)) {
                foreach ($value as $childKey => $child) {
                    $visit($child, is_string($childKey) ? strtolower($childKey) : '');
                }
                return;
            }
            if (!is_string($value) || !in_array($key, ['image', 'images', 'src', 'image_url', 'url'], true)) return;
            $candidate = trim($value);
            if ($candidate === '' || strlen($candidate) > 2048
                || preg_match('/[\x00-\x20\x7f]/', $candidate) === 1) return;
            if (str_starts_with($candidate, '//')) {
                $candidate = 'https:' . $candidate;
            } elseif (str_starts_with($candidate, '/')) {
                $alreadyBasePath = $basePath !== ''
                    && ($candidate === $basePath || str_starts_with($candidate, $basePath . '/'));
                $candidate = ($alreadyBasePath ? $baseOrigin : $base) . $candidate;
            }
            $parts = parse_url($candidate);
            if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return;
            $path = strtolower((string) ($parts['path'] ?? ''));
            $isImage = preg_match('/\.(?:jpe?g|png|gif|webp|avif|svg)(?:$)/i', $path) === 1
                || str_contains($path, '/media/') || str_contains($path, '/uploads/');
            if (!$isImage && basename($path) === 'media.php') {
                parse_str((string) ($parts['query'] ?? ''), $query);
                $mediaId = is_string($query['id'] ?? null) ? $query['id'] : '';
                if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $mediaId) !== 1) return;
                $mediaLookup->execute(['public_id' => $mediaId]);
                $mime = $mediaLookup->fetchColumn();
                $isImage = in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true);
                if ($isImage) $candidate = $base . '/media.php?id=' . rawurlencode($mediaId);
            }
            if (!$isImage) return;
            $found[$candidate] = true;
        };
        $visit($document['content'] ?? []);
        return array_slice(array_keys($found), 0, 100);
    };

    $renderUrlset = static function (array $rows, string $kind) use (
        $pdo, $base, $xmlHeader, $stylesheet, $formatDate, $escape, $imageUrlsForDocument
    ): string {
        $xml = $xmlHeader . $stylesheet;
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml"';
        if ($kind !== 'category') {
            $xml .= ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"';
        }
        $xml .= '>' . "\n";
        $imageScans = 0;
        $urlCount = 0;
        $xmlBytes = strlen($xml);
        foreach ($rows as $row) {
            $loc = (string) ($row['loc'] ?? '');
            if ($loc === '') continue;
            $urlCount++;
            if ($urlCount > 50000) {
                throw new RuntimeException('تعداد نشانی‌های نقشه سایت از سقف استاندارد ۵۰٬۰۰۰ عبور کرد؛ این نقشه باید به چند فایل تقسیم شود.');
            }
            $urlXml = "  <url>\n    <loc>" . $escape($loc) . "</loc>\n";
            $lastmod = $formatDate($row['last_modified'] ?? null);
            if ($lastmod !== null) $urlXml .= '    <lastmod>' . $lastmod . "</lastmod>\n";
            foreach (($row['alternates'] ?? []) as $alternateLocale => $alternateUrl) {
                if (!is_string($alternateUrl) || $alternateUrl === '') continue;
                $urlXml .= '    <xhtml:link rel="alternate" hreflang="' . $escape((string) $alternateLocale)
                    . '" href="' . $escape($alternateUrl) . '"/>'. "\n";
            }

            if ($kind !== 'category' && $imageScans < 1000
                && is_string($row['public_id'] ?? null)
                && preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $row['public_id']) === 1
                && function_exists('cms_content_json_load')) {
                $imageScans++;
                try {
                    $source = cms_content_json_load($kind === 'post' ? 'article' : 'page', (string) $row['public_id']);
                    foreach (array_slice($imageUrlsForDocument($source['document']), 0, 3) as $imageUrl) {
                        $urlXml .= "    <image:image><image:loc>" . $escape($imageUrl) . "</image:loc></image:image>\n";
                    }
                } catch (Throwable $exception) {
                    // A missing or unreadable optional source must not remove its public URL.
                }
            }
            $urlXml .= "  </url>\n";
            $xmlBytes += strlen($urlXml);
            if ($xmlBytes > 45 * 1024 * 1024) {
                throw new RuntimeException('اندازه نقشه سایت از سقف امن ۴۵ مگابایت عبور کرد؛ این نقشه باید به چند فایل تقسیم شود.');
            }
            $xml .= $urlXml;
        }
        $xml .= "</urlset>\n";
        return $xml;
    };

    $publishedContentLastmod = static function (string $contentType) use ($pdo, $multilingualReady, $sourceDefaultRobots): mixed {
        $sourceQuery = "SELECT COALESCE(updated_at, published_at) AS last_modified
            FROM content_items WHERE content_type = " . $pdo->quote($contentType) . " AND status = 'published' AND COALESCE(robots, " . $pdo->quote($sourceDefaultRobots) . ") NOT LIKE 'noindex%'";
        if (!$multilingualReady) {
            $statement = $pdo->query('SELECT MAX(last_modified) FROM (' . $sourceQuery . ') published_dates');
            return $statement->fetchColumn();
        }
        $translatedQuery = "SELECT COALESCE(e.updated_at, e.published_at) AS last_modified
            FROM mod_multilingual_entries e
            INNER JOIN mod_multilingual_languages l
                ON l.locale = e.locale AND l.is_enabled = 1
            INNER JOIN content_items source
                ON source.public_id = e.source_content_id
               AND source.content_type = e.content_type AND source.status = 'published'
            WHERE e.content_type = " . $pdo->quote($contentType) . "
              AND e.status = 'published' AND e.equivalence_verified = 1
              AND COALESCE(e.robots, l.robots) NOT LIKE 'noindex%'";
        $statement = $pdo->query(
            'SELECT MAX(last_modified) FROM (' . $sourceQuery . ' UNION ALL ' . $translatedQuery . ') published_dates'
        );
        return $statement->fetchColumn();
    };

    if ($map === 'index') {
        $groups = [];
        $postLastmod = $publishedContentLastmod('article');
        $pageLastmod = $publishedContentLastmod('page');
        $sourceRobotsSql = $pdo->quote($sourceDefaultRobots);
        $postCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM content_items ci
             WHERE ci.content_type = 'article' AND ci.status = 'published'
               AND (COALESCE(ci.robots, " . $sourceRobotsSql . ") NOT LIKE 'noindex%'" . $translationIndexableExists . ")"
        )->fetchColumn();
        $pageCountStatement = $pdo->prepare(
            "SELECT COUNT(*) FROM content_items ci
             WHERE ci.content_type = 'page' AND ci.status = 'published'
               AND (COALESCE(ci.robots, " . $sourceRobotsSql . ") NOT LIKE 'noindex%'" . $translationIndexableExists . ")
               AND (:home_check = 0 OR ci.id <> :home_id)"
        );
        $pageCountStatement->execute(['home_check' => $homepageId, 'home_id' => $homepageId]);
        $blogPublicId = null;
        if ($blogHomepageId > 0) {
            $blogSource = $pdo->prepare("SELECT public_id FROM content_items WHERE id = :id AND content_type = 'page' AND status = 'published' LIMIT 1");
            $blogSource->execute(['id' => $blogHomepageId]);
            $blogPublicId = $blogSource->fetchColumn();
            if (!is_string($blogPublicId) || $blogPublicId === '') $blogPublicId = null;
        }
        $homeRootCount = 0;
        $homePublicIdForCount = null;
        $homeSourceRobotsForCount = $sourceDefaultRobots;
        if ($homepageId > 0) {
            $homeSourceForCount = $pdo->prepare(
                "SELECT public_id, robots FROM content_items
                 WHERE id = :id AND content_type = 'page' AND status = 'published' LIMIT 1"
            );
            $homeSourceForCount->execute(['id' => $homepageId]);
            $homeSourceRowForCount = $homeSourceForCount->fetch(PDO::FETCH_ASSOC);
            if (is_array($homeSourceRowForCount)) {
                $homePublicIdForCount = $homeSourceRowForCount['public_id'] ?? null;
                if (is_string($homeSourceRowForCount['robots'] ?? null)) {
                    $homeSourceRobotsForCount = (string) $homeSourceRowForCount['robots'];
                }
            }
        }
        if (str_starts_with($homeSourceRobotsForCount, 'index,')) $homeRootCount++;
        if ($multilingualReady) {
            foreach ($localePrefixes as $locale => $prefix) {
                if ($locale === 'fa' || $prefix === '') continue;
                // Selected homepage translations already carry their effective
                // entry-or-locale robots policy in translationGroups.
                $hasIndexableHomepage = $homepageId <= 0
                    ? str_starts_with($localeRobots[$locale] ?? 'index,follow', 'index,')
                    : (is_string($homePublicIdForCount)
                        && isset($translationGroups[$homePublicIdForCount]['page'][$locale]));
                if ($hasIndexableHomepage) $homeRootCount++;
            }
        }
        $archiveRootCount = 0;
        if ($blogHomepageId <= 0 || !is_string($blogPublicId)) {
            if (str_starts_with($sourceDefaultRobots, 'index,')) $archiveRootCount++;
            if ($multilingualReady) {
                foreach ($localePrefixes as $locale => $prefix) {
                    if ($locale !== 'fa' && $prefix !== ''
                        && str_starts_with($localeRobots[$locale] ?? 'index,follow', 'index,')) $archiveRootCount++;
                }
            }
        } elseif ($multilingualReady) {
            foreach ($localePrefixes as $locale => $prefix) {
                if ($locale !== 'fa' && $prefix !== ''
                    && str_starts_with($localeRobots[$locale] ?? 'index,follow', 'index,')
                    && !isset($translationGroups[$blogPublicId]['page'][$locale])) $archiveRootCount++;
            }
        }
        $pageCount = (int) $pageCountStatement->fetchColumn() + $homeRootCount + $archiveRootCount;
        $groups[] = ['name' => 'post', 'count' => $postCount, 'lastmod' => $postLastmod];
        $groups[] = ['name' => 'page', 'count' => $pageCount, 'lastmod' => $pageLastmod];
        $categoryLastmod = null;
        $categoryReady = function_exists('cms_content_category_schema_ready')
            ? cms_content_category_schema_ready($pdo)
            : false;
        if ($categoryReady) {
            $categoryLastmodQuery = "SELECT COALESCE(i.updated_at, i.published_at) AS last_modified
                FROM content_categories c
                INNER JOIN content_item_categories ic ON ic.category_id = c.id
                INNER JOIN content_items i ON i.id = ic.content_item_id
                WHERE i.content_type = 'article' AND i.status = 'published'
                  AND COALESCE(i.robots, " . $pdo->quote($sourceDefaultRobots) . ") NOT LIKE 'noindex%'";
            if ($multilingualReady) {
                $categoryLastmodQuery .= " UNION ALL
                    SELECT COALESCE(e.updated_at, e.published_at) AS last_modified
                    FROM mod_multilingual_categories mc
                    INNER JOIN content_categories source_category ON source_category.id = mc.source_category_id
                    INNER JOIN mod_multilingual_languages l
                        ON l.locale = mc.locale AND l.is_enabled = 1
                    INNER JOIN mod_multilingual_entries e
                        ON e.category_id = mc.id AND e.content_type = 'article'
                       AND e.status = 'published' AND e.equivalence_verified = 1
                    INNER JOIN content_items source
                        ON source.public_id = e.source_content_id AND source.status = 'published'
                    WHERE source.content_type = 'article'
                      AND COALESCE(e.robots, l.robots) NOT LIKE 'noindex%'";
            }
            $categoryLastmod = $pdo->query(
                'SELECT MAX(last_modified) FROM (' . $categoryLastmodQuery . ') category_dates'
            )->fetchColumn();
        }
        $categoryCount = 0;
        if ($categoryReady) {
            $categoryCount = (int) $pdo->query("SELECT COUNT(DISTINCT c.id) FROM content_categories c INNER JOIN content_item_categories ic ON ic.category_id = c.id INNER JOIN content_items ci ON ci.id = ic.content_item_id WHERE ci.content_type = 'article' AND ci.status = 'published'
                AND (COALESCE(ci.robots, " . $pdo->quote($sourceDefaultRobots) . ") NOT LIKE 'noindex%'" . $translationIndexableExists . ")")->fetchColumn();
        }
        $groups[] = ['name' => 'category', 'count' => $categoryCount, 'lastmod' => $categoryLastmod];

        $xml = $xmlHeader . $stylesheet . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($groups as $group) {
            $parts = max(1, (int) ceil($group['count'] / $sourceBatchSize));
            for ($part = 1; $part <= $parts; $part++) {
                $suffix = $part === 1 ? '' : '-' . $part;
                $loc = $base . '/' . $group['name'] . '-sitemap' . $suffix . '.xml';
                $xml .= "  <sitemap>\n    <loc>" . $escape($loc) . "</loc>\n";
                $lastmod = $formatDate($group['lastmod']);
                if ($lastmod !== null) $xml .= '    <lastmod>' . $lastmod . "</lastmod>\n";
                $xml .= "  </sitemap>\n";
            }
        }
        return $xml . "</sitemapindex>\n";
    }

    if ($map === 'post') {
        $statement = $pdo->query(
            "SELECT ci.id, ci.public_id, ci.slug, ci.robots, COALESCE(ci.updated_at, ci.published_at) AS last_modified
             FROM content_items ci WHERE ci.content_type = 'article' AND ci.status = 'published'
               AND (COALESCE(ci.robots, " . $pdo->quote($sourceDefaultRobots) . ") NOT LIKE 'noindex%'" . $translationIndexableExists . ")
             ORDER BY ci.published_at DESC, ci.id DESC LIMIT " . $sourceBatchSize . " OFFSET " . $sourceOffset
        );
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slug = (string) ($row['slug'] ?? '');
            if (preg_match('/\A[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\z/uD', $slug) !== 1) continue;
            $row['loc'] = $base . '/article/' . rawurlencode($slug) . '/';
            $versions = [];
            $sourceIndexable = str_starts_with(is_string($row['robots'] ?? null) ? (string) $row['robots'] : $sourceDefaultRobots, 'index,');
            if ($sourceIndexable) $versions['fa'] = $row['loc'];
            foreach ($translationGroups[(string) $row['public_id']]['article'] ?? [] as $locale => $translation) {
                $versions[$locale] = $translation['loc'];
            }
            if ($versions === []) continue;
            $alternates = $makeAlternates($versions);
            if ($sourceIndexable) { $row['alternates'] = $alternates; $rows[] = $row; }
            foreach ($translationGroups[(string) $row['public_id']]['article'] ?? [] as $translation) {
                $rows[] = ['loc' => $translation['loc'], 'last_modified' => $translation['last_modified'], 'alternates' => $alternates];
            }
        }
        return $renderUrlset($rows, 'post');
    }

    if ($map === 'page') {
        $statement = $pdo->prepare(
            "SELECT ci.id, ci.public_id, ci.slug, ci.robots, COALESCE(ci.updated_at, ci.published_at) AS last_modified
             FROM content_items ci WHERE ci.content_type = 'page' AND ci.status = 'published'
             AND (:homepage_id_check = 0 OR ci.id <> :homepage_id_exclude)
             AND (COALESCE(ci.robots, " . $pdo->quote($sourceDefaultRobots) . ") NOT LIKE 'noindex%'" . $translationIndexableExists . ")
             ORDER BY ci.published_at DESC, ci.id DESC LIMIT " . $sourceBatchSize . " OFFSET " . $sourceOffset
        );
        $statement->execute([
            'homepage_id_check' => $homepageId,
            'homepage_id_exclude' => $homepageId,
        ]);
        $rows = [];
        $homeLastmod = null;
        $homePublicId = null;
        if ($homepageId > 0) {
            $home = $pdo->prepare("SELECT public_id, updated_at, robots FROM content_items WHERE id = :id AND content_type = 'page' AND status = 'published'");
            $home->execute(['id' => $homepageId]);
            $homeRow = $home->fetch(PDO::FETCH_ASSOC);
            $homeLastmod = is_array($homeRow) ? ($homeRow['updated_at'] ?? null) : null;
            $homePublicId = is_array($homeRow) ? ($homeRow['public_id'] ?? null) : null;
        $homeSourceRobots = is_array($homeRow) && is_string($homeRow['robots'] ?? null) ? (string) $homeRow['robots'] : $sourceDefaultRobots;
        }
        $blogPublicId = null;
        if ($blogHomepageId > 0) {
            $blog = $pdo->prepare("SELECT public_id FROM content_items WHERE id = :id AND content_type = 'page' AND status = 'published'");
            $blog->execute(['id' => $blogHomepageId]);
            $blogPublicId = $blog->fetchColumn();
            if (!is_string($blogPublicId) || $blogPublicId === '') $blogPublicId = null;
        }
        $homeVersions = str_starts_with($homeSourceRobots ?? $sourceDefaultRobots, 'index,') ? ['fa' => $base . '/'] : [];
        $homeRootUrls = $homeVersions;
        if ($multilingualReady) {
            foreach ($localePrefixes as $locale => $prefix) {
                if ($locale === 'fa' || $prefix === '') continue;
                $localeHomeUrl = $base . '/' . rawurlencode($prefix) . '/';
                $hasVerifiedHomepage = $homepageId <= 0
                    ? str_starts_with($localeRobots[$locale] ?? 'index,follow', 'index,')
                    : (is_string($homePublicId) && isset($translationGroups[$homePublicId]['page'][$locale]));
                // A selected homepage with no verified locale translation resolves to 404 at /{prefix}/.
                // Do not publish that non-existent URL in the sitemap.
                if ($hasVerifiedHomepage) {
                    $homeRootUrls[$locale] = $localeHomeUrl;
                    $homeVersions[$locale] = $localeHomeUrl;
                }
            }
        }
        $homeAlternates = $makeAlternates($homeVersions);
        $archiveRootUrls = [];
        $archiveAlternates = [];
        if ($blogHomepageId <= 0 || !is_string($blogPublicId)) {
            if (str_starts_with($sourceDefaultRobots, 'index,')) $archiveRootUrls['fa'] = $base . '/blog/';
            if ($multilingualReady) {
                foreach ($localePrefixes as $locale => $prefix) {
                    if ($locale === 'fa' || $prefix === ''
                        || !str_starts_with($localeRobots[$locale] ?? 'index,follow', 'index,')) continue;
                    $archiveRootUrls[$locale] = $base . '/' . rawurlencode($prefix) . '/blog/';
                }
            }
            $archiveAlternates = $makeAlternates($archiveRootUrls);
        } elseif ($multilingualReady) {
            foreach ($localePrefixes as $locale => $prefix) {
                if ($locale === 'fa' || $prefix === ''
                    || !str_starts_with($localeRobots[$locale] ?? 'index,follow', 'index,')
                    || isset($translationGroups[$blogPublicId]['page'][$locale])) continue;
                $archiveRootUrls[$locale] = $base . '/' . rawurlencode($prefix) . '/blog/';
            }
        }
        $archiveLastmod = $archiveRootUrls !== []
            ? $publishedContentLastmod('article')
            : null;
        $rows = [];
        if ($page === 1) {
            foreach ($homeRootUrls as $homeLocale => $homeUrl) {
                $homeTranslation = $homeLocale !== 'fa' && is_string($homePublicId)
                    ? ($translationGroups[$homePublicId]['page'][$homeLocale] ?? null) : null;
                $hasVerifiedHomepage = $homepageId <= 0 || $homeLocale === 'fa'
                    || is_array($homeTranslation);
                $rows[] = [
                    'loc' => $homeUrl,
                    'last_modified' => $homeLocale === 'fa'
                        ? $homeLastmod : (is_array($homeTranslation) ? ($homeTranslation['last_modified'] ?? null) : null),
                    'public_id' => $homePublicId ?? null,
                    'alternates' => $hasVerifiedHomepage ? $homeAlternates : [],
                ];
            }
            foreach ($archiveRootUrls as $archiveUrl) {
                $rows[] = [
                    'loc' => $archiveUrl,
                    'last_modified' => $archiveLastmod,
                    'public_id' => null,
                    'alternates' => $archiveAlternates,
                ];
            }
        }
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slug = (string) ($row['slug'] ?? '');
            if (preg_match('/\A[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\z/uD', $slug) !== 1) continue;
            $row['loc'] = $base . '/' . rawurlencode($slug) . '/';
            $versions = [];
            $sourceIndexable = str_starts_with(is_string($row['robots'] ?? null) ? (string) $row['robots'] : $sourceDefaultRobots, 'index,');
            if ($sourceIndexable) $versions['fa'] = $row['loc'];
            foreach ($translationGroups[(string) $row['public_id']]['page'] ?? [] as $locale => $translation) {
                $versions[$locale] = $translation['loc'];
            }
            if ($versions === []) continue;
            $alternates = $makeAlternates($versions);
            if ($sourceIndexable) { $row['alternates'] = $alternates; $rows[] = $row; }
            foreach ($translationGroups[(string) $row['public_id']]['page'] ?? [] as $translation) {
                $rows[] = ['loc' => $translation['loc'], 'last_modified' => $translation['last_modified'], 'alternates' => $alternates];
            }
        }
        return $renderUrlset($rows, 'page');
    }

    if (!function_exists('cms_content_category_schema_ready') || !cms_content_category_schema_ready($pdo)) {
        return $xmlHeader . $stylesheet . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></urlset>' . "\n";
    }
    $statement = $pdo->query(
        "SELECT c.id, c.slug, MAX(COALESCE(ci.updated_at, ci.published_at)) AS last_modified
         FROM content_categories c
         INNER JOIN content_item_categories ic ON ic.category_id = c.id
         INNER JOIN content_items ci ON ci.id = ic.content_item_id
         WHERE ci.content_type = 'article' AND ci.status = 'published'
           AND (COALESCE(ci.robots, " . $pdo->quote($sourceDefaultRobots) . ") NOT LIKE 'noindex%'" . $translationIndexableExists . ")
         GROUP BY c.id, c.slug
         ORDER BY c.name ASC, c.id ASC LIMIT " . $sourceBatchSize . " OFFSET " . $sourceOffset
    );
    $rows = [];
    $categoryVersions = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $slug = (string) ($row['slug'] ?? '');
        if (preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1) continue;
        $row['loc'] = $base . '/blog/category/' . rawurlencode($slug) . '/';
        $categoryVersions[(string) $row['id']]['fa'] = $row['loc'];
        $rows[] = $row;
    }
    if ($multilingualReady) {
        try {
            $translatedCategories = $pdo->query(
                "SELECT mc.source_category_id, mc.locale, mc.slug,
                        MAX(COALESCE(e.updated_at, e.published_at)) AS last_modified,
                        l.url_prefix
                 FROM mod_multilingual_categories mc
                 INNER JOIN mod_multilingual_languages l
                    ON l.locale = mc.locale AND l.is_enabled = 1
                 INNER JOIN mod_multilingual_entries e
                    ON e.category_id = mc.id AND e.content_type = 'article'
                   AND e.status = 'published' AND e.equivalence_verified = 1
                   AND COALESCE(e.robots, l.robots) NOT LIKE 'noindex%'
                 INNER JOIN content_items source
                    ON source.public_id = e.source_content_id AND source.status = 'published'
                 WHERE mc.source_category_id IS NOT NULL
                 GROUP BY mc.source_category_id, mc.locale, mc.slug, l.url_prefix
                 ORDER BY mc.source_category_id, mc.locale"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($translatedCategories as $category) {
                $sourceCategoryId = (string) $category['source_category_id'];
                $slug = (string) $category['slug'];
                $prefix = (string) $category['url_prefix'];
                if (!isset($categoryVersions[$sourceCategoryId])
                    || preg_match('/\A[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\z/uD', $slug) !== 1) continue;
                $loc = $base . '/' . rawurlencode($prefix) . '/blog/category/' . rawurlencode($slug) . '/';
                $categoryVersions[$sourceCategoryId][(string) $category['locale']] = $loc;
                $rows[] = [
                    'loc' => $loc,
                    'last_modified' => $category['last_modified'] ?? null,
                    'alternates' => [],
                ];
            }
            foreach ($rows as &$categoryRow) {
                foreach ($categoryVersions as $versions) {
                    if (in_array((string) ($categoryRow['loc'] ?? ''), $versions, true)) {
                        $categoryRow['alternates'] = $makeAlternates($versions);
                        break;
                    }
                }
            }
            unset($categoryRow);
        } catch (Throwable $exception) {
            // A missing multilingual taxonomy table must not break core category sitemaps.
        }
    }
    return $renderUrlset($rows, 'category');
}

function cms_seo_sitemap_xsl(): string
{
    return <<<'XSL'
<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0"
 xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
 xmlns:sitemap="http://www.sitemaps.org/schemas/sitemap/0.9"
 xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"
 exclude-result-prefixes="sitemap image">
 <xsl:output method="html" encoding="UTF-8" indent="yes"/>
 <xsl:template match="/">
 <html lang="fa" dir="rtl"><head><meta charset="UTF-8"/><meta name="viewport" content="width=device-width, initial-scale=1"/>
 <title>نقشه سایت</title><style>
 *{box-sizing:border-box}body{margin:0;background:#f3f6f8;color:#253342;font:14px/1.8 Tahoma,Arial,sans-serif}
 .wrap{max-width:1100px;margin:48px auto;padding:0 20px}.head{background:#17384b;color:#fff;padding:26px 30px;border-radius:12px 12px 0 0}
 h1{font-size:23px;margin:0 0 5px}.head p{margin:0;color:#d4e2e9}.panel{background:#fff;border:1px solid #e1e8ed;border-top:0;border-radius:0 0 12px 12px;overflow:hidden}
 .meta{padding:15px 22px;color:#667785;border-bottom:1px solid #e7edf1}table{width:100%;border-collapse:collapse}th,td{text-align:right;padding:13px 20px;border-bottom:1px solid #edf1f4}
 th{background:#f8fafb;color:#526473;font-weight:600}tr:last-child td{border-bottom:0}a{color:#176b91;text-decoration:none;overflow-wrap:anywhere}a:hover{text-decoration:underline}
 .count{white-space:nowrap;color:#71818d}.foot{padding:14px 22px;color:#82909a;font-size:12px}
 </style></head><body><main class="wrap"><header class="head"><h1>نقشه سایت</h1><p>فهرست نشانی‌های قابل بررسی برای موتورهای جست‌وجو</p></header><section class="panel">
 <div class="meta"><xsl:choose><xsl:when test="sitemap:sitemapindex">فهرست نقشه‌های فرعی سایت</xsl:when><xsl:otherwise>نشانی‌های ثبت‌شده در این نقشه</xsl:otherwise></xsl:choose></div>
 <table><thead><tr><th>نشانی</th><th>آخرین تغییر</th></tr></thead><tbody>
 <xsl:for-each select="sitemap:sitemapindex/sitemap:sitemap"><tr><td><a><xsl:attribute name="href"><xsl:value-of select="sitemap:loc"/></xsl:attribute><xsl:value-of select="sitemap:loc"/></a></td><td><xsl:value-of select="sitemap:lastmod"/></td></tr></xsl:for-each>
 <xsl:for-each select="sitemap:urlset/sitemap:url"><tr><td><a><xsl:attribute name="href"><xsl:value-of select="sitemap:loc"/></xsl:attribute><xsl:value-of select="sitemap:loc"/></a><xsl:for-each select="image:image"><div><a><xsl:attribute name="href"><xsl:value-of select="image:loc"/></xsl:attribute><xsl:value-of select="image:loc"/></a></div></xsl:for-each></td><td><xsl:value-of select="sitemap:lastmod"/></td></tr></xsl:for-each>
 </tbody></table><div class="foot">XML Sitemap</div></section></main></body></html>
 </xsl:template></xsl:stylesheet>
XSL;
}

function cms_seo_robots_directive(array $settings): string
{
    $url = (string) ($settings['site_url'] ?? '');
    $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');
    if (!empty($settings['discourage_search_engines'])) return 'noindex,nofollow';
    if ($host !== '' && cms_seo_host_is_nonproduction($host)) return 'noindex,nofollow';
    return 'index,follow';
}

function cms_seo_robots_text(array $settings): string
{
    $url = (string) ($settings['site_url'] ?? '');
    $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');
    if ($host !== '' && cms_seo_host_is_nonproduction($host)) {
        return "User-agent: *\nDisallow: /\n";
    }
    $basePath = rtrim((string) (parse_url($url, PHP_URL_PATH) ?: ''), '/');
    $lines = ['User-agent: *'];
    foreach (['admin/', 'app/', 'storage/', 'private/', 'modules/', 'install/', 'api/', 'index.php', 'static.php', 'search.php'] as $path) {
        $lines[] = 'Disallow: ' . $basePath . '/' . $path;
    }
    // Public pages must remain crawlable so crawlers can read their noindex directives.
    // Do not advertise a sitemap while site-wide indexing is discouraged.
    if (empty($settings['discourage_search_engines']) && $url !== '') {
        $lines[] = 'Sitemap: ' . rtrim($url, '/') . '/sitemap_index.xml';
    }
    return implode("\n", $lines) . "\n";
}


/**
 * Core-owned Google/SEO report snapshot. This is intentionally independent
 * from optional Google Reports and Content Studio modules.
 */
function cms_seo_report_default(): array
{
    return [
        'schema_version' => 1,
        'source' => 'google_reports',
        'available' => false,
        'report_count' => 0,
        'retention_limit' => 5,
        'reports' => [],
        'seo_keyword_analysis' => [
            'schema_version' => 1, 'source' => 'google_search_console',
            'available' => false, 'snapshot_id' => '', 'report_created_at' => '',
            'period' => [], 'query_rows_received' => 0, 'keywords_analyzed' => 0,
            'query_rows_truncated' => false, 'high_priority_count' => 0,
            'medium_priority_count' => 0, 'page_rows_available' => 0,
            'page_query_rows_received' => 0, 'page_query_rows_analyzed' => 0,
            'page_query_rows_truncated' => false, 'page_query_rows' => [],
            'page_query_error' => '', 'keywords' => [],
            'limitations' => ['گزارش معتبر سئو هنوز ثبت نشده است.'],
        ],
        'message' => 'گزارش معتبر سئو هنوز ثبت نشده است.',
    ];
}

function cms_seo_report_path(): string
{
    return cms_seo_storage_directory() . DIRECTORY_SEPARATOR . 'google-report.json';
}

function cms_seo_report_validate(array $report): array
{
    if (($report['schema_version'] ?? null) !== 1
        || ($report['source'] ?? null) !== 'google_reports'
        || ($report['available'] ?? null) !== true
        || !is_array($report['reports'] ?? null) || !array_is_list($report['reports'])
        || count($report['reports']) < 1 || count($report['reports']) > 5
        || !is_array($report['seo_keyword_analysis'] ?? null)) {
        throw new InvalidArgumentException('ساختار گزارش سئوی دریافتی معتبر نیست.');
    }
    $seenSnapshotIds = [];
    foreach ($report['reports'] as $index => $reportEntry) {
        if (!is_array($reportEntry) || !is_string($reportEntry['snapshot_id'] ?? null)
            || preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D', $reportEntry['snapshot_id']) !== 1
            || !is_array($reportEntry['period'] ?? null)
            || isset($seenSnapshotIds[$reportEntry['snapshot_id']])) {
            throw new InvalidArgumentException('یکی از گزارش‌های آرشیو سئو معتبر نیست.');
        }
        $seenSnapshotIds[$reportEntry['snapshot_id']] = true;
        if ($index === 0 && ($reportEntry['is_latest'] ?? null) !== true) {
            throw new InvalidArgumentException('گزارش نخست باید جدیدترین گزارش سئو باشد.');
        }
        if ($index > 0 && ($reportEntry['is_latest'] ?? null) !== false) {
            throw new InvalidArgumentException('گزارش‌های مقایسه‌ای نباید به‌عنوان گزارش جاری علامت‌گذاری شوند.');
        }
    }
    if (isset($report['site_id']) && (!defined('CMS_SITE_ID') || !is_string($report['site_id']) || !hash_equals(CMS_SITE_ID, $report['site_id']))) {
        throw new InvalidArgumentException('مالکیت گزارش سئو با نصب جاری مطابقت ندارد.');
    }
    $analysis = $report['seo_keyword_analysis'];
    if (($analysis['source'] ?? null) !== 'google_search_console'
        || !in_array(($analysis['available'] ?? null), [true, false], true)
        || !is_string($analysis['snapshot_id'] ?? null)
        || preg_match('/\\Asnap-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\\z/D', $analysis['snapshot_id']) !== 1
        || !is_array($analysis['keywords'] ?? null) || !array_is_list($analysis['keywords'])
        || count($analysis['keywords']) > 5000) {
        throw new InvalidArgumentException('فهرست کلیدواژه‌های گزارش سئو معتبر نیست.');
    }
    foreach ($analysis['keywords'] as $keyword) {
        if (!is_array($keyword) || !is_string($keyword['query'] ?? null)
            || trim($keyword['query']) === '' || strlen($keyword['query']) > 1000
            || !in_array($keyword['status'] ?? '', ['opportunity', 'improve', 'good', 'monitor'], true)
            || !in_array($keyword['priority'] ?? '', ['high', 'medium', 'low'], true)) {
            throw new InvalidArgumentException('یکی از ردیف‌های کلیدواژه گزارش سئو معتبر نیست.');
        }
    }
    $primaryId = (string) ($report['primary_report_id'] ?? ($report['reports'][0]['snapshot_id'] ?? ''));
    if ($primaryId === '' || $primaryId !== (string) ($report['reports'][0]['snapshot_id'] ?? '')
        || $primaryId !== (string) $analysis['snapshot_id']) {
        throw new InvalidArgumentException('شناسه گزارش اصلی و فهرست کلیدواژه‌ها با یکدیگر مطابقت ندارند.');
    }
    $report['report_count'] = count($report['reports']);
    $report['retention_limit'] = 5;
    if (!is_string($report['stored_at'] ?? null) || trim($report['stored_at']) === '') $report['stored_at'] = gmdate(DATE_ATOM);
    $encoded = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($encoded) > 900000) {
        throw new InvalidArgumentException('حجم گزارش سئو از سقف مجاز بیشتر است.');
    }
    return $report;
}

function cms_seo_report_store(array $report): array
{
    $report['site_id'] = defined('CMS_SITE_ID') ? CMS_SITE_ID : '';
    $report = cms_seo_report_validate($report);
    $path = cms_seo_report_path();
    $directory = dirname($path);
    $lockPath = $directory . DIRECTORY_SEPARATOR . 'google-report.lock';
    if (is_link($path) || is_link($lockPath)) throw new RuntimeException('مسیر ذخیره گزارش سئو معتبر نیست.');
    $lock = @fopen($lockPath, 'c+b');
    if (!is_resource($lock)) throw new RuntimeException('قفل ذخیره گزارش سئو در دسترس نیست.');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('قفل ذخیره گزارش سئو دریافت نشد.');
        if (is_file($path)) {
            $currentReport = cms_seo_report_get();
            $currentDate = (string) ($currentReport['primary_report_created_at'] ?? '');
            $incomingDate = (string) ($report['primary_report_created_at'] ?? '');
            if (!empty($currentReport['available']) && $currentDate !== '' && $incomingDate !== '' && strcmp($currentDate, $incomingDate) > 0) {
                throw new RuntimeException('گزارش قدیمی‌تر اجازه جایگزینی گزارش جدیدتر سئو را ندارد.');
            }
        }
        $json = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(6));
        $written = @file_put_contents($temporary, $json, LOCK_EX);
        if (!is_int($written) || $written !== strlen($json)) {
            @unlink($temporary);
            throw new RuntimeException('نوشتن گزارش جدید سئو کامل نشد.');
        }
        if (PHP_OS_FAMILY !== 'Windows') @chmod($temporary, 0600);
        if (is_file($path)) {
            $backup = $path . '.previous';
            if (is_link($backup)) { @unlink($temporary); throw new RuntimeException('نسخه پشتیبان گزارش سئو معتبر نیست.'); }
            if (is_file($backup)) @unlink($backup);
            if (!@rename($path, $backup)) { @unlink($temporary); throw new RuntimeException('حفظ گزارش قبلی سئو ممکن نشد.'); }
            if (!@rename($temporary, $path)) {
                @rename($backup, $path);
                @unlink($temporary);
                throw new RuntimeException('جایگزینی گزارش سئو ناموفق بود؛ نسخه قبلی حفظ شد.');
            }
            @unlink($backup);
        } elseif (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('ثبت گزارش سئو ناموفق بود.');
        }
        return $report;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_seo_report_get(): array
{
    $path = cms_seo_report_path();
    if (is_link($path)) throw new RuntimeException('فایل گزارش سئو معتبر نیست.');
    if (!is_file($path)) return cms_seo_report_default();
    $size = @filesize($path);
    if (!is_int($size) || $size < 2 || $size > 900000 || !is_readable($path)) {
        throw new RuntimeException('اندازه یا دسترسی فایل گزارش سئو معتبر نیست.');
    }
    $raw = file_get_contents($path);
    $saved = is_string($raw) ? json_decode($raw, true, 64) : null;
    if (!is_array($saved)) throw new RuntimeException('خواندن گزارش ذخیره‌شده سئو ناموفق بود.');
    return cms_seo_report_validate($saved);
}

function cms_seo_report_get_safe(): array
{
    try {
        return cms_seo_report_get();
    } catch (Throwable $reportReadError) {
        error_log('Core SEO report read failed: ' . get_class($reportReadError));
        return cms_seo_report_default();
    }
}

function cms_seo_report_github_path(): string
{
    return 'sites/' . CMS_SITE_ID . '/seo/reports/current.json';
}

function cms_seo_report_github_read(): array
{
    require_once __DIR__ . '/github.php';
    $remote = cms_github_workspace_request('GET', cms_seo_report_github_path());
    if ($remote === []) return [];
    $encoded = $remote['content'] ?? null;
    if (!is_string($encoded) || ($remote['encoding'] ?? '') !== 'base64') {
        throw new RuntimeException('محتوای گزارش سئو در GitHub قابل خواندن نیست.');
    }
    $json = base64_decode(preg_replace('/\\s+/', '', $encoded) ?? '', true);
    if (!is_string($json) || strlen($json) > 900000) throw new RuntimeException('داده گزارش سئو در GitHub معتبر نیست.');
    $report = json_decode($json, true, 64);
    if (!is_array($report)) throw new RuntimeException('ساختار گزارش سئو در GitHub معتبر نیست.');
    return cms_seo_report_validate($report);
}

function cms_seo_report_fingerprint(array $report): string
{
    unset($report['stored_at']);
    return hash('sha256', json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

function cms_seo_report_publish_to_github(): array
{
    require_once __DIR__ . '/github.php';
    $local = cms_seo_report_get();
    if (empty($local['available'])) return ['status' => 'empty'];
    $remote = cms_seo_report_github_read();
    if ($remote !== []) {
        $localDate = (string) ($local['primary_report_created_at'] ?? '');
        $remoteDate = (string) ($remote['primary_report_created_at'] ?? '');
        if ($remoteDate !== '' && $localDate !== '' && strcmp($remoteDate, $localDate) > 0) {
            return ['status' => 'remote_newer', 'snapshot_id' => (string) ($remote['primary_report_id'] ?? '')];
        }
        if (cms_seo_report_fingerprint($remote) === cms_seo_report_fingerprint($local)) {
            return ['status' => 'already_current', 'snapshot_id' => (string) $local['primary_report_id']];
        }
        $localStoredAt = (string) ($local['stored_at'] ?? '');
        $remoteStoredAt = (string) ($remote['stored_at'] ?? '');
        if ($remoteStoredAt !== '' && $localStoredAt !== '' && strcmp($remoteStoredAt, $localStoredAt) > 0) {
            return ['status' => 'remote_newer', 'snapshot_id' => (string) ($remote['primary_report_id'] ?? '')];
        }
    }
    $path = cms_seo_report_github_path();
    $existing = cms_github_workspace_request('GET', $path);
    $payload = [
        'message' => 'Sync core SEO report ' . (string) $local['primary_report_id'],
        'content' => base64_encode(json_encode($local, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)),
    ];
    if (is_string($existing['sha'] ?? null) && preg_match('/\\A[a-f0-9]{40}\\z/D', $existing['sha']) === 1) $payload['sha'] = $existing['sha'];
    $result = cms_github_workspace_request('PUT', $path, $payload);
    return ['status' => 'published', 'snapshot_id' => (string) $local['primary_report_id'], 'commit' => (string) ($result['commit']['sha'] ?? '')];
}

function cms_seo_report_pull_from_github(): array
{
    $remote = cms_seo_report_github_read();
    if ($remote === []) return ['status' => 'not_found'];
    $local = cms_seo_report_get();
    if (!empty($local['available'])) {
        $localDate = (string) ($local['primary_report_created_at'] ?? '');
        $remoteDate = (string) ($remote['primary_report_created_at'] ?? '');
        if ($localDate !== '' && $remoteDate !== '' && strcmp($localDate, $remoteDate) > 0) return ['status' => 'local_newer'];
        if (cms_seo_report_fingerprint($local) === cms_seo_report_fingerprint($remote)) return ['status' => 'already_current'];
        $localStoredAt = (string) ($local['stored_at'] ?? '');
        $remoteStoredAt = (string) ($remote['stored_at'] ?? '');
        if ($localStoredAt !== '' && $remoteStoredAt !== '' && strcmp($localStoredAt, $remoteStoredAt) > 0) return ['status' => 'local_newer'];
    }
    cms_seo_report_store($remote);
    return ['status' => 'imported', 'snapshot_id' => (string) $remote['primary_report_id']];
}
