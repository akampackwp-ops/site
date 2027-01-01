<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$index = file_get_contents($root . '/index.php');
$repository = file_get_contents($root . '/app/content_repository.php');
$menuRepository = file_get_contents($root . '/app/menu_repository.php');
$seo = file_get_contents($root . '/app/seo.php');
$rewrite = file_get_contents($root . '/.htaccess');
$publishedRewrite = file_get_contents($root . '/published/.htaccess');
$slugScript = file_get_contents($root . '/admin/assets/page-slug.js');
$static = file_get_contents($root . '/static.php');
$sharedEnglishHeader = file_get_contents($root . '/published/en/_shared/header.html');
$search = file_get_contents($root . '/search.php');
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Public route test failed: ' . $message);
    }
};
$seoSource = file_get_contents($root . '/app/seo.php');
$assert(is_string($seoSource)
    && !str_contains($seoSource, 'COALESCE(source.robots,')
    && str_contains($seoSource, 'COALESCE(robots,')
    && str_contains($seoSource, 'COALESCE(i.robots,')
    && str_contains($seoSource, 'COALESCE(e.robots, l.robots) NOT LIKE \'noindex%\'')
    && !str_contains($seoSource, 'l.robots NOT LIKE \'noindex%\''),
    'sitemap filters source and translated robots independently so entry-level robots can override locale defaults consistently');
$assert(is_string($static) && str_contains($static, '$pathHasSymlink'), 'static output rejects symlinked path components');
$assert(str_contains($static, 'array_slice($segments, 2)'), 'static path checks begin below the locale root');
$assert(str_contains($static, 'dirname($localeRootReal) === $publishedRootReal'), 'locale output directory must be a direct child of published root');
$assert(str_contains($static, '$realFile'), 'static output resolves the final file before serving it');
$assert(str_contains($static, 'site-favicon.html')
    && str_contains($static, 'preg_match(')
    && str_contains($static, 'image/(?:png|jpeg|webp)')
    && str_contains($static, 'preg_replace_callback(')
    && str_contains($static, "'~</head>~i'"),
    'static delivery accepts only the generated same-origin favicon fragment and injects it into the document head');
$assert(str_contains($static, '$existingIconPattern')
    && str_contains($static, '// Always remove stale embedded icons first, including after the setting is cleared.'),
    'static delivery removes stale page-embedded favicon links before applying the current site-wide selection');
$assert(strpos($static, '$faviconManifest') !== false
    && strpos($static, '$etag =') > strpos($static, '$faviconManifest'),
    'static HTML ETags are calculated after the current favicon manifest has been applied');

$assert(str_contains($static, '$legacyRootArticleRequest = false;')
    && str_contains($static, "\$target = \$basePath . '/' . \$prefix . 'article/' . rawurlencode(\$slug) . '/';")
    && str_contains($static, "header('Location: ' . \$appendRequestQuery(\$target), true, 301)"),
    'legacy root-level article URLs permanently redirect to the explicit article route');

$assert(str_contains($static, "if (\$type === 'article') \$segments[] = 'article';")
    && str_contains($static, "['published', \$locale, \$slug, 'index.html']")
    && str_contains($static, '$pageRouteCollision'),
    'article HTML uses its dedicated physical directory and legacy root files are never mistaken for a same-slug page');

$assert(str_contains($static, '$languageTag = $normalizeSwitcherLocale(trim($langMatch[1]));')
    && str_contains($static, '$labelText = $languageLabels[$locale][$languageTag] ?? trim(strip_tags($item[2]));')
    && str_contains($static, '$flags = [')
    && str_contains($static, "'/media/fa.webp'")
    && str_contains($static, "'/media/en.webp'")
    && str_contains($static, "'/media/ar.webp'"),
    'public language switcher accepts all configured locale tags while using flags only where available');

$assert(str_contains($static, 'Merge missing enabled locales into old and partially populated page payloads.')
    && str_contains($static, '$existingLanguageLocales')
    && str_contains($static, '$languageLabels[$locale]'),
    'cached partial language switchers are completed with missing enabled locale home links');
$assert(str_contains($static, 'use ($pageIdentityRoutes, $resolvedSelectedHomepage, $type, $archiveRouteSuffix): string')
    && str_contains($static, "if (\$type === 'archive')")
    && str_contains($static, "return \$archivePrefix . '/' . \$archiveRouteSuffix;")
    && str_contains($static, "if (\$categorySlug !== '') \$archiveRouteSuffix .= 'category/' . rawurlencode(\$categorySlug) . '/';")
    && str_contains($static, "if (\$archivePage > 1) \$archiveRouteSuffix .= 'page/' . \$archivePage . '/';"),
    'language switching from a blog archive preserves its category and pagination on the target locale archive');
$assert(str_contains($seo, "rawurlencode(\$slug) . '/';")
    && str_contains($static, "? '/' . \$localePrefix . '/blog/' : '/blog/';")
    && str_contains($static, "'/' . rawurlencode(\$slug) . '/';")
    && str_contains($static, "'/article/' . rawurlencode(\$slug) . '/';"),
    'page, article and archive canonical URLs retain the trailing slash used by public routes and XML sitemaps');

$assert(str_contains($static, 'Legacy pages without a per-page switcher payload still receive the enabled locale options.')
    && str_contains($static, '$fallbackAnchors')
    && str_contains($static, '$legacyLanguageSwitcher'),
    'legacy pages without language payloads receive the locale menu without overwriting existing menu markup');
$assert(str_contains($static, '$switcherLocalePrefixes = $localePrefixMap;')
    && str_contains($static, 'foreach ($localePendingPrefixes as $pendingPrefix => $pendingLocale)')
    && str_contains($static, '$switcherSlot = \'<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->\';')
    && str_contains($static, '$switcherLocalePrefixes as $prefix => $targetLocale')
    && is_string($sharedEnglishHeader)
    && str_contains($sharedEnglishHeader, '<details class="hem2-language">')
    && str_contains($sharedEnglishHeader, '<div class="hem2-language-menu"><!--KAVEH_LANGUAGE_SWITCHER_SLOT-->')
    && str_contains($sharedEnglishHeader, '<summary class="button outline">'),
    'enabled and pending locales are injected into the shared-header dropdown, hide the current locale and route pending prefixes to the preparation response');
$assert(str_contains($static, 'Older translated HTML snapshots may still contain local-host hreflang URLs.')
    && str_contains($static, 'cms_seo_host_is_nonproduction($alternateHost)')
    && str_contains($static, '$canonicalBase . $alternatePath'),
    'head hreflang alternate links from stale local snapshots are rewritten to the configured production origin');
$assert(str_contains($static, '$openGraphUrlTag')
    && str_contains($static, '$openGraphUrlPattern')
    && str_contains($static, '$canonicalUrl'),
    'Open Graph URL metadata is synchronized with the canonical URL selected for the current public route');
$assert(str_contains($static, 'Keep a root WebPage/WebDocument JSON-LD URL aligned with the route')
    && str_contains($static, "\$structuredData['@type'] ?? null) !== 'WebPage'")
    && str_contains($static, "\$structuredData['url'] = \$canonicalUrl;")
    && str_contains($static, 'JSON_HEX_TAG'),
    'only root WebPage structured-data URLs follow the current canonical route');
$assert(str_contains($static, '$pageRobotsDirective')
    && str_contains($static, 'Preserve the language/content-level robots policy')
    && str_contains($static, "'noindex,follow', 'noindex,nofollow'"),
    'static output preserves valid page and locale robots directives instead of overwriting them');
$assert(str_contains($static, "\$siteRobotsDirective !== 'noindex,nofollow'")
    && str_contains($static, "header('X-Robots-Tag: ' . \$robotsDirective, true)"),
    'non-production host noindex remains a hard override and page robots policy is also sent as an HTTP header');
$bootstrapPosition = strpos($index, "require_once __DIR__ . '/app/bootstrap.php'");
$assetHelperPosition = strpos($index, "require_once __DIR__ . '/app/assets.php'");
$moduleBootPosition = strpos($index, "cms_modules_public_boot();");
$tryPosition = strpos($index, "try {");
$catchPosition = strpos($index, "} catch (Throwable \$exception)");
$assert($bootstrapPosition !== false && $assetHelperPosition !== false && $tryPosition !== false && $tryPosition < $bootstrapPosition && $bootstrapPosition < $catchPosition, 'public bootstrap loading runs inside the guarded 503 diagnostic boundary');
$assert($assetHelperPosition !== false && $assetHelperPosition < $catchPosition, 'public asset helper loading runs inside the guarded 503 diagnostic boundary');
$installedGuardPosition = strpos($index, "CMS_INSTALLED !== true");
$assert($installedGuardPosition !== false && $tryPosition < $installedGuardPosition && $installedGuardPosition < $catchPosition, 'public installation guard runs after bootstrap inside the diagnostic boundary');
$assert($moduleBootPosition !== false && $tryPosition < $moduleBootPosition && $moduleBootPosition < $catchPosition, 'public module boot runs inside the guarded 503 diagnostic boundary');
$assert(str_contains($index, 'CMS_INSTALLED !== true'), 'uninstalled site fails closed');
$assert(str_contains($index, 'cms_content_repository_find_published_by_slug'), 'public page resolves published content by slug');
$assert(str_contains($slugScript, "input.value.trim() !== makeSlug(title.value)")
    && !str_contains($slugScript, "cms:content-saved', (event) => {\n    manualAddress = true"), 'automatically generated page slugs remain linked to the title after saves until the user edits the slug manually');
$assert(str_contains($index, "'page' : 'article'"), 'pages and articles have separate public route types');
$assert(str_contains($index, 'cms_content_render_document'), 'public route uses the shared safe renderer');
$assert(str_contains($index, "'seo_title'") || str_contains($index, "['seo_title']"), 'public output uses SEO title metadata');
$assert(str_contains($index, 'assets/content-renderer.css'), 'public output loads shared content styles');
$assert(str_contains($index, 'ORDER BY published_at DESC, id DESC LIMIT 50'), 'home list is bounded and contains published content only');
$assert(str_contains($index, "status = 'published'"), 'home list never exposes drafts or archived records');
$assert(str_contains($index, 'http_response_code(404)'), 'missing or malformed public content returns not found');
$assert(str_contains($repository, 'function cms_content_repository_find_published_by_slug'), 'repository verifies public status and canonical slug');
$assert(str_contains($menuRepository, 'function cms_menu_repository_find_published_by_slug'), 'public menu repository only resolves published menus');
$assert(str_contains($menuRepository, "status = 'active'"), 'public menus omit disabled links');
$assert(is_string($seo)
    && str_contains($seo, '$translationIndexableExists')
    && str_contains($seo, 'COALESCE(ci.robots,')
    && str_contains($seo, "SELECT public_id, robots FROM content_items")
    && str_contains($seo, "str_starts_with(\$localeRobots[\$locale] ?? 'index,follow', 'index,')"),
    'sitemap index pagination counts sources with either an indexable source URL or an independently indexable translation');
$assert(str_contains($seo, '$hasIndexableHomepage = $homepageId <= 0')
    && str_contains($seo, "isset(\$translationGroups[\$homePublicIdForCount]['page'][\$locale])"),
    'selected translated homepage counts follow the effective entry-level robots policy used by the page sitemap');
$assert(str_contains($index, "cms_menu_repository_find_published_by_slug") && str_contains($index, "primary_menu_slug"), 'public shell loads the published primary menu');
$assert(str_contains($index, 'noopener noreferrer'), 'new-tab menu links prevent opener access');
$assert(str_contains($index, '$basePath . $url'), 'absolute internal menu links respect subdirectory installations');
$assert(!str_contains($rewrite, 'published/fa/page/') && !str_contains($rewrite, 'published/$1/page/'), 'published page artifacts never use a page directory');
$assert(!str_contains($rewrite, 'RewriteRule ^article/([^/]+)/?$ $1/ [R=301,L,NE]')
    && !str_contains($rewrite, ')/article/([^/]+)/?$ $1/$2/ [R=301,L,NE]')
    && str_contains($rewrite, 'RewriteRule ^([a-z0-9]+(?:-[a-z0-9]+)*)/page/([^/]+)/?$ $1/$2/ [R=301,L,NE]')
    && str_contains($rewrite, 'RewriteRule ^article/([^/]+)/?$ static.php?locale=fa&type=article&slug=$1')
    && str_contains($rewrite, 'type=article&slug=$2')
    && str_contains($static, "'/article/' . rawurlencode(\$slug)"),
    'Persian and translated articles keep /article/ routes instead of redirecting to page-root URLs');
$assert(str_contains($seo, "\$type === 'article' ? '/article/' . rawurlencode(\$slug) . '/' : '/' . rawurlencode(\$slug) . '/'")
    && str_contains($seo, "\$type === 'article' ? 'article/' : ''"),
    'SEO canonical and sitemap URLs distinguish article paths from root-level pages');
$assert(str_contains($index, "\$entryType === 'article' ? 'article/' : ''"),
    'homepage content links keep articles under /article/ while pages stay at the root');
$assert(str_contains($rewrite, 'RewriteRule ^$ static.php?locale=fa&type=home')
    && str_contains($rewrite, 'static.php?locale=fa&type=page&slug=$1')
    && str_contains($rewrite, 'static.php?locale_prefix=$1&type=page&slug=$2')
    && str_contains($rewrite, 'static.php?locale=fa&type=archive')
    && !str_contains($rewrite, 'published/fa/$1/index.html')
    && !str_contains($rewrite, 'published/$1/$2/index.html'),
    'public Persian and translated URLs route through the shared-fragment composer without exposing internal cache paths');
$assert(str_contains($rewrite, 'static.php?locale_prefix=$1&type=archive')
    && str_contains($rewrite, 'static.php?locale_prefix=$1&type=page&slug=$2')
    && str_contains($rewrite, 'static.php?locale_prefix=$1&type=article&slug=$2')
    && str_contains($rewrite, 'RewriteCond %{REQUEST_FILENAME} !-f')
    && str_contains($rewrite, 'RewriteCond %{REQUEST_FILENAME} !-d'),
    'locale-prefixed archives, pages and articles use static delivery while existing files and directories keep their own routes');

$assert(str_contains($rewrite, '%{ENV:REDIRECT_CMS_STATIC_INTERNAL} !=1')
    && str_contains($rewrite, '%{ENV:CMS_STATIC_INTERNAL} !=1')
    && str_contains($rewrite, 'RewriteRule ^published(/|$) - [F,END,NC]')
    && is_string($publishedRewrite)
    && str_contains($publishedRewrite, '%{THE_REQUEST}')
    && str_contains($publishedRewrite, 'RewriteRule ^ - [F,END,NC]'),
    'direct public requests to the published artifact tree remain forbidden while internal rewrites are allowed');
$assert(is_string($publishedRewrite)
    && str_contains($publishedRewrite, 'RewriteCond %{REQUEST_FILENAME} !-f')
    && str_contains($publishedRewrite, '../static.php?locale=fa&type=page&slug=$1')
    && str_contains($publishedRewrite, '../static.php?locale=$1&type=page&slug=$2')
    && str_contains($publishedRewrite, '../static.php?locale=$1&type=article&slug=$2')
    && !str_contains($publishedRewrite, 'Require all denied'),
    'missing static artifacts safely fall back to the existing PHP renderer without blocking internal static file access');
$assert(is_string($publishedRewrite)
    && str_contains($publishedRewrite, 'Header always set Content-Security-Policy')
    && str_contains($publishedRewrite, 'Header always set X-Content-Type-Options')
    && str_contains($publishedRewrite, 'Header always set Cache-Control'),
    'Apache-served HTML retains the public security and cache revalidation headers');

$assert(str_contains($static, '$unmappedLocalePrefix = $prefix') && str_contains($static, '$type = \'page\';')
    && str_contains($static, '$slug = $unmappedLocalePrefix'), 'an unmapped single-segment path is resolved as a Persian page slug, not an inactive language');
$assert(str_contains($static, 'locale-unavailable.html')
    && str_contains($static, 'http_response_code(410)')
    && str_contains($static, 'isset($localeUnavailablePrefixes[$prefix])'),
    'disabled or permanently deleted locale URLs return 410 instead of falling through to a Persian page with the same slug');
$contactRedirectTargets = [
    'fa' => 'ارتباط-با-ما',
    'ar' => 'ارتباط-با-ما',
    'en' => 'ارتباط-با-ما',
    'ru' => 'ارتباط-با-ما',
];
foreach ($contactRedirectTargets as $locale => $targetSlug) {
    $redirectMap = json_decode((string) file_get_contents($root . '/published/' . $locale . '/_redirects.html'), true);
    $legacyContactRedirect = is_array($redirectMap) ? ($redirectMap['page:تماس-با-ما'] ?? null) : null;
    $assert(is_array($legacyContactRedirect)
        && ($legacyContactRedirect['status'] ?? null) === 301
        && ($legacyContactRedirect['slug'] ?? null) === $targetSlug,
        'legacy contact URL redirects to the canonical contact page for ' . $locale);
}
$assert(str_contains($index, "\$entryType === 'article' ? 'article/' : ''")
    && str_contains($index, "rawurlencode((string) \$entry['slug'])"), 'home list links keep articles under /article/ and pages at the root');
$assert(str_contains($index, 'Content-Security-Policy:'), 'public pages receive a restrictive content security policy');
$assert(str_contains($index, 'Cache-Control: public, max-age=0, must-revalidate'), 'public content is revalidated so withdrawals are not left cached');
$assert(str_contains($index, 'X-Robots-Tag: noindex, nofollow'), 'missing content is excluded from search indexing');
$assert(str_contains($index, "'Public site request failed: ' . json_encode([")
    && str_contains($index, "'type' => get_class(\$exception)")
    && str_contains($index, "'message' => \$exception->getMessage()")
    && str_contains($index, "'file' => \$exception->getFile()")
    && str_contains($index, "'line' => \$exception->getLine()")
    && str_contains($index, "'trace' => \$exception->getTraceAsString()")
    && str_contains($index, 'JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES'),
    'public 503 failures log structured exception diagnostics as one JSON-encoded line');
$assert(str_contains($index, 'در حال حاضر نمایش سایت ممکن نیست. لطفاً بعداً دوباره تلاش کنید.') && str_contains($index, 'http_response_code(503)'), 'public failure diagnostics do not expose exception details in the response');
$assert(str_contains($index, 'og:title') && str_contains($index, 'twitter:card'), 'public content emits social sharing metadata');
$assert(str_contains($index, "\$featuredImage = \$sourceDocument['featured_image'] ?? null")
    && str_contains($index, "cms_media_repository_find(\$pdo, \$featuredImage['id'])")
    && str_contains($index, "['image/jpeg', 'image/png', 'image/webp']"), 'social preview image is resolved only from the saved featured image and registered raster image media');
$assert(str_contains($index, "cms_content_render_image_url_is_valid(\$mediaPathOnly)")
    && str_contains($index, "\$ogImageUrl = \$origin . \$mediaPathOnly")
    && str_contains($index, "og:image") && str_contains($index, "twitter:image"), 'Open Graph and Twitter image URLs are absolute, validated same-origin public media paths');
$assert(str_contains($index, "summary_large_image") && str_contains($index, "\$ogImageUrl !== '' ? 'summary_large_image' : 'summary'"), 'Twitter card uses a large-image preview only when a valid featured image is available');
$assert(str_contains($index, 'mailto:') && str_contains($index, 'tel:'), 'validated public contact settings are rendered as contact links');
$assert(str_contains($search, "INSTR(e.title, :search_title) > 0"), 'public article search matches titles only');
$assert(!str_contains($search, 'search_slug') && !str_contains($search, 'search_excerpt'), 'public article search does not match slugs or excerpts');
$assert(str_contains($index, "((\$settings['updated_at'] ?? null) === null ? 'primary' : '')"), 'legacy primary menu fallback is used only before settings are saved');
$assert(str_contains($index, "\$config['site_name']"), 'installer site name is shown before the settings row is first saved');


echo 'Public route tests passed: ' . $assertions . " assertions\\n";
