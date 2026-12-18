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
        'sitemap_enabled' => true,
        'updated_at' => null,
    ];
}

function cms_seo_site_url_validate(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (strlen($value) > 2048 || preg_match('/[\\x00-\\x20\\x7f]/', $value) === 1 || str_contains($value, chr(92))) {
        throw new InvalidArgumentException('نشانی canonical سایت معتبر نیست.');
    }
    $parts = parse_url($value);
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || !is_string($parts['host'] ?? null) || $parts['host'] === ''
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || (isset($parts['port']) && (int) $parts['port'] !== 443)
        || filter_var($value, FILTER_VALIDATE_URL) === false) {
        throw new InvalidArgumentException('نشانی canonical باید یک URL معتبر HTTPS بدون اطلاعات ورود، query یا fragment باشد.');
    }
    $host = strtolower((string) $parts['host']);
    if (!filter_var($host, FILTER_VALIDATE_IP) && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        throw new InvalidArgumentException('نام دامنه canonical معتبر نیست.');
    }
    $path = (string) ($parts['path'] ?? '');
    if ($path !== '' && $path[0] !== '/') {
        throw new InvalidArgumentException('مسیر پایه canonical معتبر نیست.');
    }
    $decoded = rawurldecode($path);
    if (preg_match('/[\\x00-\\x20\\x7f]/', $decoded) === 1 || str_contains($decoded, chr(92))) {
        throw new InvalidArgumentException('مسیر پایه canonical معتبر نیست.');
    }
    foreach (explode('/', $decoded) as $segment) {
        if ($segment === '.' || $segment === '..') {
            throw new InvalidArgumentException('مسیر پایه canonical نمی‌تواند شامل پیمایش مسیر باشد.');
        }
    }
    $path = rtrim($path, '/');
    return 'https://' . $host . $path;
}

function cms_seo_settings_get(): array
{
    $defaults = cms_seo_settings_defaults();
    $path = cms_seo_settings_path();
    if (is_link($path)) {
        throw new RuntimeException('فایل تنظیمات سئو معتبر نیست.');
    }
    if (!is_file($path)) {
        return $defaults;
    }
    $size = @filesize($path);
    if (!is_int($size) || $size < 2 || $size > 32768 || !is_readable($path)) {
        throw new RuntimeException('اندازه یا دسترسی فایل تنظیمات سئو معتبر نیست.');
    }
    $raw = file_get_contents($path);
    $saved = is_string($raw) ? json_decode($raw, true, 16) : null;
    if (!is_array($saved) || array_is_list($saved) || (int) ($saved['schema'] ?? 0) !== 1) {
        throw new RuntimeException('ساختار تنظیمات سئو معتبر نیست.');
    }
    $settings = $defaults;
    $settings['site_url'] = cms_seo_site_url_validate(is_string($saved['site_url'] ?? null) ? $saved['site_url'] : '');
    $settings['title_template'] = is_string($saved['title_template'] ?? null) ? (string) $saved['title_template'] : $defaults['title_template'];
    $settings['default_description'] = is_string($saved['default_description'] ?? null) ? (string) $saved['default_description'] : '';
    $settings['robots'] = in_array($saved['robots'] ?? null, ['index,follow', 'noindex,nofollow'], true) ? $saved['robots'] : $defaults['robots'];
    $settings['sitemap_enabled'] = ($saved['sitemap_enabled'] ?? true) === true;
    $settings['updated_at'] = is_string($saved['updated_at'] ?? null) ? $saved['updated_at'] : null;
    return $settings;
}

function cms_seo_settings_save(array $input): array
{
    foreach (['site_url', 'title_template', 'default_description', 'robots'] as $field) {
        if (array_key_exists($field, $input) && !is_string($input[$field])) {
            throw new InvalidArgumentException('یکی از تنظیمات سئو معتبر نیست.');
        }
    }
    $siteUrl = cms_seo_site_url_validate((string) ($input['site_url'] ?? ''));
    $template = trim((string) ($input['title_template'] ?? '{title} | {site}'));
    $description = trim((string) ($input['default_description'] ?? ''));
    $robots = (string) ($input['robots'] ?? 'index,follow');
    if ($template === '' || strlen($template) > 160 || preg_match('//u', $template) !== 1
        || !str_contains($template, '{title}')
        || preg_match('/\\{(?!title\\}|site\\})[^}]*\\}/', $template) === 1
        || preg_match('/[<>\\x00-\\x1f\\x7f]/', $template) === 1) {
        throw new InvalidArgumentException('الگوی عنوان باید شامل {title} باشد و فقط از متن و جای‌نگهدارهای {title} و {site} استفاده کند.');
    }
    if (strlen($description) > 1000 || preg_match('//u', $description) !== 1
        || preg_match('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/', $description) === 1) {
        throw new InvalidArgumentException('توضیح پیش‌فرض سئو معتبر نیست.');
    }
    if (!in_array($robots, ['index,follow', 'noindex,nofollow'], true)) {
        throw new InvalidArgumentException('وضعیت Robots معتبر نیست.');
    }
    $settings = [
        'schema' => 1,
        'site_url' => $siteUrl,
        'title_template' => $template,
        'default_description' => $description,
        'robots' => $robots,
        'sitemap_enabled' => ($input['sitemap_enabled'] ?? '') === '1',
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
    if (!is_resource($handle)) {
        throw new RuntimeException('فایل موقت تنظیمات سئو ساخته نشد.');
    }
    try {
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) {
            throw new RuntimeException('مجوز فایل موقت سئو تنظیم نشد.');
        }
        $length = strlen($json);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($handle, substr($json, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('ذخیره تنظیمات سئو کامل نشد.');
            }
            $offset += $written;
        }
        if (!fflush($handle) || (function_exists('fsync') && !@fsync($handle))) {
            throw new RuntimeException('همگام‌سازی تنظیمات سئو ناموفق بود.');
        }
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
    if (PHP_OS_FAMILY !== 'Windows' && !@chmod($path, 0600)) {
        throw new RuntimeException('مجوز فایل تنظیمات سئو تنظیم نشد.');
    }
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
    if (!in_array($type, ['page', 'article'], true) || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $slug) !== 1) {
        return '';
    }
    return $base . '/' . $type . '/' . rawurlencode($slug);
}

function cms_seo_sitemap_xml(PDO $pdo, array $settings): string
{
    $base = rtrim((string) ($settings['site_url'] ?? ''), '/');
    if ($base === '' || empty($settings['sitemap_enabled'])) {
        throw new RuntimeException('برای تولید Sitemap، نشانی canonical و فعال‌بودن Sitemap لازم است.');
    }
    $siteSettings = function_exists('cms_settings_repository_get') ? cms_settings_repository_get($pdo) : [];
    $homepageId = (int) ($siteSettings['homepage_page_id'] ?? 0);
    $urls = [
        ['loc' => $base . '/', 'lastmod' => null],
        ['loc' => $base . '/blog', 'lastmod' => null],
    ];
    $statement = $pdo->query(
        "SELECT id, content_type, slug, COALESCE(updated_at, published_at) AS last_modified
         FROM content_items
         WHERE status = 'published'
         ORDER BY published_at DESC, id DESC
         LIMIT 49999"
    );
    $contentRows = $statement->fetchAll(PDO::FETCH_ASSOC);
    if (count($contentRows) > 49998) {
        throw new RuntimeException('تعداد URLها از سقف یک Sitemap بیشتر است و به Sitemap Index نیاز دارد.');
    }
    foreach ($contentRows as $row) {
        $type = ($row['content_type'] ?? '') === 'article' ? 'article' : 'page';
        if ($type === 'page' && $homepageId > 0 && (int) $row['id'] === $homepageId) {
            continue;
        }
        $slug = (string) ($row['slug'] ?? '');
        if (preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $slug) !== 1) {
            continue;
        }
        $lastmod = null;
        if (is_string($row['last_modified'] ?? null) && $row['last_modified'] !== '') {
            $timestamp = strtotime($row['last_modified']);
            if ($timestamp !== false) {
                $lastmod = gmdate('Y-m-d', $timestamp);
            }
        }
        $urls[] = ['loc' => cms_seo_canonical_url($settings, $type, $slug), 'lastmod' => $lastmod];
    }
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($urls as $url) {
        if (!is_string($url['loc'] ?? null) || $url['loc'] === '') continue;
        $xml .= '<url><loc>' . htmlspecialchars($url['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>';
        if (is_string($url['lastmod'] ?? null)) {
            $xml .= '<lastmod>' . htmlspecialchars($url['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</lastmod>';
        }
        $xml .= '</url>' . "\n";
    }
    $xml .= '</urlset>' . "\n";
    if (strlen($xml) > 52428800) {
        throw new RuntimeException('حجم Sitemap از سقف استاندارد ۵۰ مگابایت بیشتر است.');
    }
    return $xml;
}

function cms_seo_robots_text(array $settings): string
{
    $basePath = (string) (parse_url((string) ($settings['site_url'] ?? ''), PHP_URL_PATH) ?: '');
    $basePath = rtrim($basePath, '/');
    $lines = ['User-agent: *'];
    foreach (['admin/', 'app/', 'storage/', 'private/', 'modules/', 'install/', 'api/', 'index.php', 'static.php', 'search.php'] as $path) {
        $lines[] = 'Disallow: ' . $basePath . '/' . $path;
    }
    if (!empty($settings['sitemap_enabled']) && !empty($settings['site_url'])) {
        $lines[] = 'Sitemap: ' . rtrim((string) $settings['site_url'], '/') . '/sitemap.xml';
    }
    return implode("\n", $lines) . "\n";
}
