<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/seo.php';

$GLOBALS['kaveh_sitemap_test_settings'] = ['homepage_page_id' => 1, 'blog_homepage_page_id' => 0];
function cms_settings_repository_get(PDO $pdo): array
{
    return $GLOBALS['kaveh_sitemap_test_settings'];
}

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('Sitemap runtime test failed: ' . $message);
};

$globalNoindexSettings = ['site_url' => 'https://example.com', 'discourage_search_engines' => true];
$assert(cms_seo_canonical_url(['site_url' => 'https://example.test'], 'page', 'film-polyethylene') === 'https://example.test/film-polyethylene/', 'published pages keep root-level canonical URLs');
$assert(cms_seo_canonical_url(['site_url' => 'https://example.test'], 'article', 'film-polyethylene') === 'https://example.test/article/film-polyethylene/', 'published articles keep the explicit /article/ canonical route');
$assert(cms_seo_robots_directive($globalNoindexSettings) === 'noindex,nofollow', 'global search visibility setting forces noindex,nofollow');
$noindexRobotsText = cms_seo_robots_text($globalNoindexSettings);
$assert(str_starts_with($noindexRobotsText, "User-agent: *\n")
    && !preg_match('/^Disallow: \/$/m', $noindexRobotsText)
    && !str_contains($noindexRobotsText, 'Sitemap:'),
    'global noindex keeps public pages crawlable, blocks private routes only, and omits the sitemap');

$publishedHtaccess = (string) file_get_contents(dirname(__DIR__, 2) . '/published/.htaccess');
$assert(str_contains($publishedHtaccess, 'RewriteCond %1/.seo-noindex -f')
    && str_contains($publishedHtaccess, 'Header always set X-Robots-Tag "noindex, nofollow" env=CMS_SEO_NOINDEX'),
    'Apache adds noindex headers to prebuilt HTML while the global visibility marker exists');
$assert(str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/app/seo.php'), 'cms_seo_static_noindex_marker_sync(!empty($settings[\'discourage_search_engines\']))'),
    'saving and reading SEO settings synchronize the static-output noindex marker');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "Sitemap runtime tests skipped: PDO SQLite is unavailable.\n";
    exit(0);
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$sitemapBlocked = false;
try {
    cms_seo_sitemap_xml($pdo, $globalNoindexSettings, 'index');
} catch (RuntimeException) {
    $sitemapBlocked = true;
}
$assert($sitemapBlocked, 'global search visibility setting prevents sitemap XML generation');
$pdo->exec("CREATE TABLE content_items (
    id INTEGER PRIMARY KEY, public_id TEXT NOT NULL, content_type TEXT NOT NULL,
    status TEXT NOT NULL, slug TEXT NOT NULL, updated_at TEXT, published_at TEXT, robots TEXT NULL DEFAULT NULL
)");
$pdo->exec("CREATE TABLE mod_multilingual_languages (
    locale TEXT NOT NULL, url_prefix TEXT NOT NULL, is_enabled INTEGER NOT NULL, robots TEXT NOT NULL, is_source INTEGER NOT NULL DEFAULT 0
)");
$pdo->exec("CREATE TABLE mod_multilingual_entries (
    source_content_id TEXT NOT NULL, locale TEXT NOT NULL, content_type TEXT NOT NULL,
    slug TEXT NOT NULL, status TEXT NOT NULL, equivalence_verified INTEGER NOT NULL,
    updated_at TEXT, published_at TEXT, robots TEXT NULL DEFAULT NULL
)");
$pdo->exec("INSERT INTO mod_multilingual_languages (locale, url_prefix, is_enabled, robots, is_source) VALUES
    ('fa', '', 1, 'index,follow', 1),
    ('en', 'en', 1, 'index,follow', 0),
    ('ar', 'ar', 1, 'index,follow', 0)");
$pdo->exec("INSERT INTO content_items (id, public_id, content_type, status, slug, updated_at, published_at) VALUES
    (1, 'source-home', 'page', 'published', 'home-persian', '2026-12-25 10:00:00', '2026-12-01 10:00:00'),
    (2, 'source-other', 'page', 'published', 'other-persian', '2026-12-25 10:00:00', '2026-12-01 10:00:00')");
$pdo->exec("INSERT INTO mod_multilingual_entries (source_content_id, locale, content_type, slug, status, equivalence_verified, updated_at, published_at) VALUES
    ('source-home', 'en', 'page', 'home-english', 'published', 1, '2026-12-25 11:00:00', '2026-12-02 10:00:00'),
    ('source-home', 'ar', 'page', 'home-arabic', 'published', 0, '2026-12-25 11:00:00', '2026-12-02 10:00:00'),
    ('source-other', 'en', 'page', 'other-english', 'published', 1, '2026-12-25 11:00:00', '2026-12-02 10:00:00')");

$xml = cms_seo_sitemap_xml($pdo, ['site_url' => 'https://example.test'], 'page');
$assert(str_contains($xml, '<loc>https://example.test/</loc>'), 'selected Persian homepage is listed at the domain root');
$assert(str_contains($xml, '<loc>https://example.test/en/</loc>'), 'verified English homepage is listed at the English locale root');
$assert(!str_contains($xml, '<loc>https://example.test/ar/</loc>'), 'untranslated Arabic locale root is excluded because its selected homepage route returns 404');
$assert(!str_contains($xml, 'https://example.test/home-persian/'), 'selected homepage is not duplicated at its ordinary Persian page slug');
$assert(!str_contains($xml, 'https://example.test/en/home-english/'), 'translated homepage is not duplicated at its independent translated slug');
$assert(!str_contains($xml, 'https://example.test/ar/home-arabic/'), 'unverified homepage translation is never published in the sitemap');
$assert(str_contains($xml, 'hreflang="fa" href="https://example.test/"')
    && str_contains($xml, 'hreflang="en" href="https://example.test/en/"'), 'verified homepage roots have reciprocal locale alternates');
$assert(!preg_match('~<loc>https://example\\.test/ar/</loc>~', $xml),
    'an untranslated locale root is not emitted as a non-existent sitemap URL');
$assert(str_contains($xml, '<loc>https://example.test/other-persian/</loc>')
    && str_contains($xml, '<loc>https://example.test/en/other-english/</loc>'), 'ordinary page and independently named translation are both included');

$pdo->exec("INSERT INTO content_items (id, public_id, content_type, status, slug, updated_at, published_at) VALUES
    (19999, 'source-article', 'article', 'published', 'source-article', '2026-12-25 10:00:00', '2026-12-01 10:00:00')");
$pdo->exec("INSERT INTO mod_multilingual_entries (source_content_id, locale, content_type, slug, status, equivalence_verified, updated_at, published_at) VALUES
    ('source-article', 'en', 'article', 'translated-article', 'published', 1, '2026-12-25 11:00:00', '2026-12-02 10:00:00')");
$postXml = cms_seo_sitemap_xml($pdo, ['site_url' => 'https://example.test'], 'post');
$assert(str_contains($postXml, '<loc>https://example.test/article/source-article/</loc>')
    && str_contains($postXml, '<loc>https://example.test/en/article/translated-article/</loc>'),
    'source and translated article sitemap entries retain /article/ in their public paths');
$GLOBALS['kaveh_sitemap_test_settings'] = ['homepage_page_id' => 1, 'blog_homepage_page_id' => 2];
$blogSelectedXml = cms_seo_sitemap_xml($pdo, ['site_url' => 'https://example.test'], 'page');
$assert(str_contains($blogSelectedXml, '<loc>https://example.test/other-persian/</loc>')
    && str_contains($blogSelectedXml, '<loc>https://example.test/en/other-english/</loc>'),
    'selected blog landing page is listed as a normal page with its verified translated slug');
$assert(!str_contains($blogSelectedXml, '<loc>https://example.test/blog/</loc>')
    && !str_contains($blogSelectedXml, '<loc>https://example.test/en/blog/</loc>'),
    'archive aliases that redirect to a selected blog landing page are not listed as canonical sitemap URLs');
$assert(str_contains($blogSelectedXml, '<loc>https://example.test/ar/blog/</loc>'),
    'an untranslated locale keeps its own article archive URL when the selected blog page has no verified translation');
$assert(preg_match('~<url>\\s*<loc>https://example\\.test/ar/blog/</loc>(.*?)</url>~s', $blogSelectedXml, $untranslatedArchive) === 1
    && !str_contains($untranslatedArchive[1], 'hreflang='),
    'an untranslated locale archive is not falsely marked as equivalent to the selected blog landing page');
$GLOBALS['kaveh_sitemap_test_settings'] = ['homepage_page_id' => 1, 'blog_homepage_page_id' => 0];


$insert = $pdo->prepare("INSERT INTO content_items (id, public_id, content_type, status, slug, updated_at, published_at) VALUES (:id, :public_id, 'page', 'published', :slug, '2026-12-25 10:00:00', '2026-12-01 10:00:00')");
for ($id = 3; $id <= 11246; $id++) {
    $insert->execute(['id' => $id, 'public_id' => 'source-' . $id, 'slug' => 'page-' . $id]);
}
$boundaryIndex = cms_seo_sitemap_xml($pdo, ['site_url' => 'https://example.test'], 'index');
$assert(str_contains($boundaryIndex, 'https://example.test/page-sitemap.xml')
    && !str_contains($boundaryIndex, 'https://example.test/page-sitemap-2.xml'),
    'sitemap index does not create an empty second chunk for an unverified locale homepage');

for ($id = 11247; $id <= 11252; $id++) {
    $insert->execute(['id' => $id, 'public_id' => 'source-' . $id, 'slug' => 'page-' . $id]);
}
$index = cms_seo_sitemap_xml($pdo, ['site_url' => 'https://example.test'], 'index');
$assert(str_contains($index, 'https://example.test/page-sitemap.xml'), 'sitemap index publishes the first page chunk');
$assert(str_contains($index, 'https://example.test/page-sitemap-2.xml'), 'sitemap index publishes a second page chunk when the source count exceeds the locale-aware limit');

$secondPage = cms_seo_sitemap_xml($pdo, ['site_url' => 'https://example.test'], 'page', 2);
$assert(str_contains($secondPage, '<loc>https://example.test/other-persian/</loc>'), 'the second sitemap chunk begins after the exact locale-aware source batch');
$assert(!str_contains($secondPage, '<loc>https://example.test/page-3/</loc>'), 'the second sitemap chunk does not repeat the preceding page');
$assert(!str_contains($secondPage, '<loc>https://example.test/page-11252/</loc>'), 'the second sitemap chunk respects its bounded source range');

$pdo->exec("INSERT INTO content_items (id, public_id, content_type, status, slug, updated_at, published_at, robots) VALUES
    (20001, 'source-hidden', 'page', 'published', 'hidden-source', '2026-12-25 10:00:00', '2026-12-01 10:00:00', 'noindex,follow'),
    (20002, 'source-indexable', 'page', 'published', 'indexable-source', '2026-12-25 10:00:00', '2026-12-01 10:00:00', NULL)");
$pdo->exec("INSERT INTO mod_multilingual_entries (source_content_id, locale, content_type, slug, status, equivalence_verified, updated_at, published_at, robots) VALUES
    ('source-hidden', 'en', 'page', 'hidden-english', 'published', 1, '2026-12-25 11:00:00', '2026-12-02 10:00:00', 'index,follow'),
    ('source-hidden', 'ar', 'page', 'hidden-arabic', 'published', 1, '2026-12-25 11:00:00', '2026-12-02 10:00:00', 'noindex,follow'),
    ('source-indexable', 'en', 'page', 'indexable-english', 'published', 1, '2026-12-25 11:00:00', '2026-12-02 10:00:00', 'noindex,follow')");
$robotsSitemap = cms_seo_sitemap_xml($pdo, ['site_url' => 'https://example.test'], 'page');
$assert(!str_contains($robotsSitemap, 'https://example.test/hidden-source/')
    && str_contains($robotsSitemap, 'https://example.test/en/hidden-english/')
    && !str_contains($robotsSitemap, 'https://example.test/ar/hidden-arabic/'),
    'a source noindex override excludes only the source URL while an independently indexable translation remains listed');
$assert(str_contains($robotsSitemap, 'https://example.test/indexable-source/')
    && !str_contains($robotsSitemap, 'https://example.test/en/indexable-english/'),
    'a translated noindex override excludes its URL while preserving the indexable source page');
$assert(!str_contains($robotsSitemap, 'hreflang="en" href="https://example.test/en/indexable-english/"')
    && !str_contains($robotsSitemap, 'hreflang="ar" href="https://example.test/ar/hidden-arabic/"'),
    'noindex variants are omitted from reciprocal hreflang sets');



$pdo->exec("INSERT INTO content_items (id, public_id, content_type, status, slug, updated_at, published_at) VALUES
    (20000, 'source-archive-article', 'article', 'published', 'archive-article', '2026-12-25 10:00:00', '2026-12-01 10:00:00')");
$pdo->exec("INSERT INTO mod_multilingual_entries (source_content_id, locale, content_type, slug, status, equivalence_verified, updated_at, published_at) VALUES
    ('source-archive-article', 'en', 'article', 'archive-article-en', 'published', 1, '2026-12-25 12:00:00', '2026-12-02 10:00:00')");
$archiveLastmodSitemap = cms_seo_sitemap_xml($pdo, ['site_url' => 'https://example.test'], 'page');
$assert(preg_match('~<loc>https://example\\.test/blog/</loc>\\s*<lastmod>2026-12-25T12:00:00\\+00:00</lastmod>~', $archiveLastmodSitemap) === 1,
    'virtual article archive sitemap lastmod includes the newest published translated article update');

$throws = static function (callable $callback): bool {
    try { $callback(); return false; } catch (InvalidArgumentException) { return true; }
};
$assert($throws(static fn () => cms_seo_sitemap_xml($pdo, ['site_url' => 'https://example.test'], 'page', 0)), 'page zero is rejected');
$assert($throws(static fn () => cms_seo_sitemap_xml($pdo, ['site_url' => 'https://example.test'], 'page', 100001)), 'out-of-range page numbers are rejected');

echo 'Sitemap runtime tests passed: ' . $checks . ' assertions' . PHP_EOL;
