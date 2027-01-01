<?php
declare(strict_types=1);

/*
 * Serve prebuilt HTML using the validated core installation context without
 * loading the general module runtime. Published pages use root-level slugs while
 * articles keep their explicit /article/ route; HTML and shared chrome are read
 * from the published cache.
 * Explicit public module entrypoints may add their declared public UI.
 */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/http_cache.php';
if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    http_response_code(503);
    exit('سامانه نصب نشده یا فضای خصوصی آن در دسترس نیست.');
}
require_once __DIR__ . '/app/assets.php';
require_once __DIR__ . '/app/module_manager.php';
$hasPublicModuleEntrypoints = cms_modules_public_boot();
require_once __DIR__ . '/app/seo.php';
require_once __DIR__ . '/app/redirects.php';
$redirectResponse = cms_redirect_dispatch_request();
if (is_array($redirectResponse)) {
    header('Location: ' . $redirectResponse['location'], true, $redirectResponse['status']);
    exit;
}
$appendRequestQuery = static function (string $target): string {
    $query = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
    return is_string($query) && $query !== '' ? $target . '?' . $query : $target;
};
require_once __DIR__ . '/app/auth.php';
require_once __DIR__ . '/app/authorization.php';
$staticAdminUser = cms_current_user();
$showStaticAdminTools = is_array($staticAdminUser)
    && cms_user_has_permission((int) $staticAdminUser['id'], 'content.manage');

$root = realpath(__DIR__);
$published = __DIR__ . DIRECTORY_SEPARATOR . 'published';
$marker = $published . DIRECTORY_SEPARATOR . '.multilingual-active';
$moduleActive = $root !== false && !is_link($published) && !is_link($marker)
    && is_file($marker) && is_readable($marker)
    && trim((string) @file_get_contents($marker)) === 'active';

$locale = $_GET['locale'] ?? 'fa';
$localePrefixMap = [];
$mapFile = $published . DIRECTORY_SEPARATOR . 'locale-map.html';
if ($moduleActive && !is_link($mapFile) && is_file($mapFile)
    && filesize($mapFile) <= 1_048_576 && is_readable($mapFile)) {
    $mapRaw = file_get_contents($mapFile);
    $decodedMap = is_string($mapRaw) ? json_decode($mapRaw, true) : null;
    if (is_array($decodedMap)) $localePrefixMap = $decodedMap;
}
$localePrefixRedirects = [];
$redirectMapFile = $published . DIRECTORY_SEPARATOR . 'locale-redirects.html';
if ($moduleActive && !is_link($redirectMapFile) && is_file($redirectMapFile)
    && filesize($redirectMapFile) <= 1_048_576 && is_readable($redirectMapFile)) {
    $redirectMapRaw = file_get_contents($redirectMapFile);
    $decodedRedirectMap = is_string($redirectMapRaw) ? json_decode($redirectMapRaw, true) : null;
    if (is_array($decodedRedirectMap)) $localePrefixRedirects = $decodedRedirectMap;
}
$localePendingPrefixes = [];
$pendingMapFile = $published . DIRECTORY_SEPARATOR . 'locale-pending.html';
if ($moduleActive && !is_link($pendingMapFile) && is_file($pendingMapFile)
    && filesize($pendingMapFile) <= 1_048_576 && is_readable($pendingMapFile)) {
    $pendingMapRaw = file_get_contents($pendingMapFile);
    $decodedPendingMap = is_string($pendingMapRaw) ? json_decode($pendingMapRaw, true) : null;
    if (is_array($decodedPendingMap)) $localePendingPrefixes = $decodedPendingMap;
}
$localeUnavailablePrefixes = [];
$unavailableMapFile = $published . DIRECTORY_SEPARATOR . 'locale-unavailable.html';
if ($moduleActive && !is_link($unavailableMapFile) && is_file($unavailableMapFile)
    && filesize($unavailableMapFile) <= 1_048_576 && is_readable($unavailableMapFile)) {
    $unavailableMapRaw = file_get_contents($unavailableMapFile);
    $decodedUnavailableMap = is_string($unavailableMapRaw) ? json_decode($unavailableMapRaw, true) : null;
    if (is_array($decodedUnavailableMap)) $localeUnavailablePrefixes = $decodedUnavailableMap;
}
$prefixRedirectTarget = null;
$legacyLocaleRoute = false;
$unmappedLocalePrefix = null;
if (isset($_GET['locale_prefix'])) {
    $prefix = $_GET['locale_prefix'];
    if (!is_string($prefix) || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $prefix) !== 1) {
        http_response_code(404);
        exit('زبان موردنظر فعال نیست.');
    }
    if (isset($localePendingPrefixes[$prefix])) {
        http_response_code(503);
        header('Retry-After: 60', true);
        header('Cache-Control: no-store, max-age=0, must-revalidate', true);
        exit('این زبان در حال آماده‌سازی است. لطفاً کمی بعد دوباره تلاش کنید.');
    } elseif (is_string($localePrefixMap[$prefix] ?? null)) {
        $locale = $localePrefixMap[$prefix];
    } elseif (is_string($localePrefixRedirects[$prefix] ?? null)
        && preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $localePrefixRedirects[$prefix]) === 1
        && is_string($localePrefixMap[$localePrefixRedirects[$prefix]] ?? null)) {
        $prefixRedirectTarget = $localePrefixRedirects[$prefix];
        $locale = $localePrefixMap[$prefixRedirectTarget];
    } elseif (isset($localeUnavailablePrefixes[$prefix])) {
        http_response_code(410);
        header('X-Robots-Tag: noindex, nofollow', true);
        header('Cache-Control: public, max-age=0, must-revalidate', true);
        exit('این مسیر زبان دیگر فعال نیست.');
    } elseif (in_array($prefix, $localePrefixMap, true)) {
        // A lowercase locale code may be shadowed by the generic prefix rewrite.
        $locale = $prefix;
        $legacyLocaleRoute = true;
    } else {
        // A single-segment URL is also a valid Persian page slug. Only a
        // prefix present in the published locale map may claim it as a language.
        $unmappedLocalePrefix = $prefix;
        $locale = 'fa';
    }
}
$type = $_GET['type'] ?? 'home';
$slug = $_GET['slug'] ?? '';
if (is_string($unmappedLocalePrefix)) {
    if ($type !== 'home' || $slug !== '') {
        http_response_code(404);
        exit('زبان موردنظر فعال نیست.');
    }
    $type = 'page';
    $slug = $unmappedLocalePrefix;
}
$archivePageValue = $_GET['archive_page'] ?? '1';
$categorySlug = $_GET['category_slug'] ?? '';
if (!is_string($archivePageValue) || preg_match('/\\A[1-9][0-9]{0,5}\\z/D', $archivePageValue) !== 1
    || !is_string($categorySlug)
    || ($categorySlug !== '' && (strlen($categorySlug) > 190
        || preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $categorySlug) !== 1))
    || (($archivePageValue !== '1' || $categorySlug !== '') && $type !== 'archive')) {
    http_response_code(404);
    exit('آرشیو موردنظر پیدا نشد.');
}
$archivePage = (int) $archivePageValue;
$archiveRouteSuffix = 'blog/';
if ($categorySlug !== '') $archiveRouteSuffix .= 'category/' . rawurlencode($categorySlug) . '/';
if ($archivePage > 1) $archiveRouteSuffix .= 'page/' . $archivePage . '/';
try {
    $seoSettings = cms_seo_settings_get();
} catch (Throwable $seoException) {
    error_log('Static SEO settings unavailable: ' . get_class($seoException));
    $seoSettings = cms_seo_settings_defaults();
}
if (!is_string($locale)
    || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
    || !is_string($type) || !in_array($type, ['home', 'archive', 'page', 'article'], true)
    || !is_string($slug)) {
    http_response_code(400);
    exit('مسیر خروجی معتبر نیست.');
}
// Resolve translated page/article slug aliases before the authoritative route map;
// otherwise a renamed slug would be rejected as a missing route before its 301 is read.
if ($moduleActive && in_array($type, ['page', 'article'], true)
    && preg_match('/\\A[\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*\\z/uD', $slug) === 1) {
    $slugRedirectFile = $published . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . '_redirects.html';
    if (!is_link($slugRedirectFile) && is_file($slugRedirectFile)
        && filesize($slugRedirectFile) <= 1_048_576 && is_readable($slugRedirectFile)) {
        $slugRedirectRaw = file_get_contents($slugRedirectFile);
        $slugRedirects = is_string($slugRedirectRaw) ? json_decode($slugRedirectRaw, true) : null;
        if (is_array($slugRedirects) && !array_is_list($slugRedirects)) {
            $redirectTypes = $type === 'article' ? ['article'] : ['page', 'article'];
            foreach ($redirectTypes as $redirectType) {
                $slugRedirect = $slugRedirects[$redirectType . ':' . $slug] ?? null;
                if (!is_array($slugRedirect)) continue;
                $redirectStatus = $slugRedirect['status'] ?? null;
                if ($redirectStatus === 410) {
                    http_response_code(410);
                    header('X-Robots-Tag: noindex, nofollow', true);
                    header('Cache-Control: public, max-age=0, must-revalidate', true);
                    exit('این مسیر دیگر منتشر نمی‌شود.');
                }
                $redirectSlug = $slugRedirect['slug'] ?? null;
                if (!in_array($redirectStatus, [301, 302], true)
                    || !is_string($redirectSlug)
                    || preg_match('/\\A[\\p{L}\\p{M}\\p{N}\\x{200C}]+(?:-[\\p{L}\\p{M}\\p{N}\\x{200C}]+)*\\z/uD', $redirectSlug) !== 1
                    || $redirectSlug === $slug) {
                    continue;
                }
                $redirectPrefix = '';
                foreach ($localePrefixMap as $candidatePrefix => $candidateLocale) {
                    if ($candidateLocale === $locale) {
                        $redirectPrefix = (string) $candidatePrefix;
                        break;
                    }
                }
                $redirectBasePath = str_replace('\\\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/static.php')));
                $redirectBasePath = $redirectBasePath === '/' || $redirectBasePath === '.'
                    ? '' : rtrim($redirectBasePath, '/');
                $redirectTarget = $redirectBasePath . '/'
                    . ($redirectPrefix !== '' ? $redirectPrefix . '/' : '')
                    . ($redirectType === 'article' ? 'article/' : '')
                    . rawurlencode($redirectSlug) . '/';
                header('Location: ' . $appendRequestQuery($redirectTarget), true, (int) $redirectStatus);
                exit;
            }
        }
    }
}
// Root-level page slugs resolve from the route manifest. Articles retain their
// explicit /article/ route; old root-level article URLs are redirected below.
$legacyRootArticleRequest = false;
if ($type === 'page' && preg_match('/\A[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\z/uD', $slug) === 1) {
    $routeMapFile = $published . DIRECTORY_SEPARATOR . 'locale-route-map.html';
    $routeMapExists = $moduleActive && file_exists($routeMapFile);
    if (is_link($routeMapFile) || ($routeMapExists && !is_file($routeMapFile))
        || ($routeMapExists && (filesize($routeMapFile) > 8_388_608 || !is_readable($routeMapFile)))) {
        http_response_code(503);
        header('Cache-Control: no-store, max-age=0, must-revalidate');
        exit('نقشه نوع مسیرها امن یا قابل خواندن نیست.');
    }
    if ($routeMapExists) {
        $routeMapRaw = file_get_contents($routeMapFile);
        $routeMap = is_string($routeMapRaw) ? json_decode($routeMapRaw, true) : null;
        $routeMapSchema = is_array($routeMap) ? ($routeMap['schema'] ?? null) : null;
        if (!is_array($routeMap) || !in_array($routeMapSchema, [1, 2], true)
            || !is_array($routeMap['routes'] ?? null)
            || ($routeMapSchema === 2 && !is_array($routeMap['legacy_articles'] ?? null))) {
            http_response_code(503);
            header('Cache-Control: no-store, max-age=0, must-revalidate');
            exit('نقشه نوع مسیرها معتبر نیست؛ بازسازی خروجی لازم است.');
        }
        $localeRoutes = $routeMap['routes'][$locale] ?? [];
        if (!is_array($localeRoutes)) {
            http_response_code(503);
            header('Cache-Control: no-store, max-age=0, must-revalidate');
            exit('نقشه نوع مسیر زبان معتبر نیست.');
        }
        $mappedType = $localeRoutes[$slug] ?? null;
        if ($routeMapSchema === 1) {
            // Older manifests mixed pages and articles in one root namespace.
            // Keep them readable during deployment and redirect legacy articles.
            if ($mappedType === null) {
                http_response_code(404);
                header('Cache-Control: no-store, max-age=0, must-revalidate');
                exit('صفحه منتشرشده‌ای با این نشانی پیدا نشد.');
            }
            if (!is_string($mappedType) || !in_array($mappedType, ['page', 'article'], true)) {
                http_response_code(503);
                header('Cache-Control: no-store, max-age=0, must-revalidate');
                exit('نوع مسیر ثبت‌شده معتبر نیست.');
            }
            if ($mappedType === 'article') {
                $legacyRootArticleRequest = true;
                $type = 'article';
            }
        } else {
            $localeLegacyArticles = $routeMap['legacy_articles'][$locale] ?? [];
            if (!is_array($localeLegacyArticles)) {
                http_response_code(503);
                header('Cache-Control: no-store, max-age=0, must-revalidate');
                exit('نقشه مقاله‌های قدیمی زبان معتبر نیست.');
            }
            if ($mappedType === 'page') {
                $type = 'page';
            } elseif ($mappedType !== null) {
                http_response_code(503);
                header('Cache-Control: no-store, max-age=0, must-revalidate');
                exit('نوع مسیر برگه ثبت‌شده معتبر نیست.');
            } elseif (($localeLegacyArticles[$slug] ?? null) === true) {
                $legacyRootArticleRequest = true;
                $type = 'article';
            } else {
                // A generated manifest is authoritative: an absent slug is not a
                // published page and must never fall through to a stale HTML file.
                http_response_code(404);
                header('Cache-Control: no-store, max-age=0, must-revalidate');
                exit('صفحه منتشرشده‌ای با این نشانی پیدا نشد.');
            }
        }
    } else {
        require_once __DIR__ . '/app/content_repository.php';
        $routePdo = cms_db($config);
        if ($locale === 'fa') {
            $publishedPage = cms_content_repository_find_published_by_slug($routePdo, 'page', $slug);
            if ($publishedPage === null
                && cms_content_repository_find_published_by_slug($routePdo, 'article', $slug) !== null) {
                $legacyRootArticleRequest = true;
                $type = 'article';
            }
        } elseif ($moduleActive) {
            $publishedPage = $routePdo->prepare(
                "SELECT 1 FROM mod_multilingual_entries WHERE locale = :locale AND content_type = 'page' AND slug = :slug AND status = 'published' LIMIT 1"
            );
            $publishedPage->execute(['locale' => $locale, 'slug' => $slug]);
            if ($publishedPage->fetchColumn() === false) {
                $publishedArticle = $routePdo->prepare(
                    "SELECT 1 FROM mod_multilingual_entries WHERE locale = :locale AND content_type = 'article' AND slug = :slug AND status = 'published' LIMIT 1"
                );
                $publishedArticle->execute(['locale' => $locale, 'slug' => $slug]);
                if ($publishedArticle->fetchColumn() !== false) {
                    $legacyRootArticleRequest = true;
                    $type = 'article';
                }
            }
        }
    }
}

if ($legacyRootArticleRequest) {
    $prefix = '';
    if ($locale !== 'fa') {
        $mappedPrefix = array_search($locale, $localePrefixMap, true);
        if (!is_string($mappedPrefix) || $mappedPrefix === '') {
            http_response_code(404);
            exit('زبان موردنظر فعال نیست.');
        }
        $prefix = $mappedPrefix . '/';
    }
    $basePath = defined('CMS_BASE_PATH') ? rtrim((string) CMS_BASE_PATH, '/') : '';
    $target = $basePath . '/' . $prefix . 'article/' . rawurlencode($slug) . '/';
    header('Location: ' . $appendRequestQuery($target), true, 301);
    exit;
}

if ($type === 'page' && ($_GET['legacy_page_route'] ?? '') === '1') {
    if (preg_match('/\A[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\z/uD', $slug) !== 1) {
        http_response_code(404);
        exit('صفحه پیدا نشد.');
    }
    $basePath = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/static.php')));
    $basePath = $basePath === '/' || $basePath === '.' ? '' : rtrim($basePath, '/');
    $prefix = '';
    if ($locale !== 'fa') {
        foreach ($localePrefixMap as $candidatePrefix => $candidateLocale) {
            if ($candidateLocale === $locale) { $prefix = (string) $candidatePrefix; break; }
        }
        if ($prefix === '') {
            http_response_code(404);
            exit('زبان موردنظر فعال نیست.');
        }
    }
    $target = $basePath . '/' . ($prefix !== '' ? $prefix . '/' : '') . rawurlencode($slug) . '/';
    $target = $appendRequestQuery($target);
    header('Location: ' . $target, true, 301);
    exit;
}

if (is_string($prefixRedirectTarget) && $prefixRedirectTarget !== '') {
    if (($type === 'page' || $type === 'article')
        && preg_match('/\A[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\z/uD', $slug) !== 1) {
        http_response_code(404);
        exit('صفحه پیدا نشد.');
    }
    // Combine a simultaneous locale-prefix and slug change into one redirect hop.
    $prefixRedirectStatus = 301;
    if ($type === 'page' || $type === 'article') {
        $slugRedirectFile = $published . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . '_redirects.html';
        if (!is_link($slugRedirectFile) && is_file($slugRedirectFile)
            && filesize($slugRedirectFile) <= 1_048_576 && is_readable($slugRedirectFile)) {
            $slugRedirectRaw = file_get_contents($slugRedirectFile);
            $slugRedirects = is_string($slugRedirectRaw) ? json_decode($slugRedirectRaw, true) : null;
            $slugRedirect = is_array($slugRedirects) ? ($slugRedirects[$type . ':' . $slug] ?? null) : null;
            if (is_array($slugRedirect) && ($slugRedirect['status'] ?? null) === 410) {
                http_response_code(410);
                header('X-Robots-Tag: noindex, nofollow', true);
                exit('این محتوا دیگر منتشر نمی‌شود.');
            }
            if (is_array($slugRedirect) && in_array($slugRedirect['status'] ?? null, [301, 302], true)
                && is_string($slugRedirect['slug'] ?? null)
                && preg_match('/\A[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\z/uD', $slugRedirect['slug']) === 1) {
                $slug = $slugRedirect['slug'];
                $prefixRedirectStatus = (int) $slugRedirect['status'];
            }
        }
    }
    $basePath = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/static.php')));
    $basePath = $basePath === '/' || $basePath === '.' ? '' : rtrim($basePath, '/');
    if ($type === 'home') {
        $target = $basePath . '/' . $prefixRedirectTarget . '/';
    } elseif ($type === 'archive') {
        $target = $basePath . '/' . $prefixRedirectTarget . '/' . $archiveRouteSuffix;
    } else {
        $target = $basePath . '/' . $prefixRedirectTarget . '/'
            . rawurlencode($slug) . '/';
    }
    $target = $appendRequestQuery($target);
    header('Location: ' . $target, true, $prefixRedirectStatus);
    exit;
}

if ($locale !== 'fa'
    && (!$moduleActive || !in_array($locale, $localePrefixMap, true))) {
    http_response_code(404);
    exit('خروجی زبان مقصد فعال نیست.');
}

if ($moduleActive && $locale !== 'fa' && ($legacyLocaleRoute || !isset($_GET['locale_prefix']))) {
    $currentPrefix = '';
    foreach ($localePrefixMap as $candidatePrefix => $candidateLocale) {
        if ($candidateLocale === $locale) { $currentPrefix = (string) $candidatePrefix; break; }
    }
    if ($currentPrefix !== '') {
        $basePath = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/static.php')));
        $basePath = $basePath === '/' || $basePath === '.' ? '' : rtrim($basePath, '/');
        $redirectStatus = 301;
        if ($type === 'page' || $type === 'article') {
            $slugRedirectFile = $published . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . '_redirects.html';
            if (!is_link($slugRedirectFile) && is_file($slugRedirectFile)
                && filesize($slugRedirectFile) <= 1_048_576 && is_readable($slugRedirectFile)) {
                $slugRedirectRaw = file_get_contents($slugRedirectFile);
                $slugRedirects = is_string($slugRedirectRaw) ? json_decode($slugRedirectRaw, true) : null;
                $slugRedirect = is_array($slugRedirects) ? ($slugRedirects[$type . ':' . $slug] ?? null) : null;
                if (is_array($slugRedirect) && ($slugRedirect['status'] ?? null) === 410) {
                    http_response_code(410);
                    header('X-Robots-Tag: noindex, nofollow', true);
                    exit('این محتوا دیگر منتشر نمی‌شود.');
                }
                if (is_array($slugRedirect) && in_array($slugRedirect['status'] ?? null, [301, 302], true)
                    && is_string($slugRedirect['slug'] ?? null)
                    && preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $slugRedirect['slug']) === 1) {
                    $slug = $slugRedirect['slug'];
                    $redirectStatus = (int) $slugRedirect['status'];
                }
            }
        }
        if ($type === 'home') {
            $target = $basePath . '/' . $currentPrefix . '/';
        } elseif ($type === 'archive') {
            $target = $basePath . '/' . $currentPrefix . '/' . $archiveRouteSuffix;
        } else {
            $target = $basePath . '/' . $currentPrefix . '/'
                . rawurlencode($slug) . '/';
        }
        $target = $appendRequestQuery($target);
        header('Location: ' . $target, true, $redirectStatus);
        exit;
    }
}

if ($moduleActive && ($type === 'page' || $type === 'article')
    && preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $slug) === 1) {
    $redirectFile = $root !== false
        ? $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . '_redirects.html'
        : '';
    $redirectDirectory = $root !== false
        ? $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $locale
        : '';
    $publishedRootForRedirect = is_dir($published) && !is_link($published) ? realpath($published) : false;
    $redirectDirectoryReal = $redirectDirectory !== '' && !is_link($redirectDirectory)
        ? realpath($redirectDirectory) : false;
    $redirectSafe = $publishedRootForRedirect !== false && $redirectDirectoryReal !== false
        && str_starts_with(
            rtrim(str_replace('\\', '/', $redirectDirectoryReal), '/') . '/',
            rtrim(str_replace('\\', '/', $publishedRootForRedirect), '/') . '/'
        );
    if ($redirectFile !== '' && $redirectSafe && !is_link($redirectFile) && is_file($redirectFile)
        && filesize($redirectFile) <= 1_048_576) {
        $redirectReal = realpath($redirectFile);
        if ($redirectReal === false || !str_starts_with(
            rtrim(str_replace('\\', '/', $redirectReal), '/') . '/',
            rtrim(str_replace('\\', '/', $redirectDirectoryReal), '/') . '/'
        )) {
            http_response_code(404);
            exit('صفحه پیدا نشد.');
        }
        $redirectRaw = file_get_contents($redirectReal);
        $redirectMap = is_string($redirectRaw) ? json_decode($redirectRaw, true) : null;
        $redirect = is_array($redirectMap) ? ($redirectMap[$type . ':' . $slug] ?? null) : null;
        if (is_array($redirect) && (int) ($redirect['status'] ?? 0) === 410) {
            http_response_code(410);
            header('X-Robots-Tag: noindex, nofollow', true);
            exit('این نشانی دیگر وجود ندارد.');
        }
        if (is_array($redirect) && in_array((int) ($redirect['status'] ?? 0), [301, 302], true)
            && is_string($redirect['slug'] ?? null)
            && preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $redirect['slug']) === 1
            && $redirect['slug'] !== $slug) {
            $basePath = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/static.php')));
            $basePath = $basePath === '/' || $basePath === '.' ? '' : rtrim($basePath, '/');
            $prefix = '';
            if ($locale !== 'fa') {
                foreach ($localePrefixMap as $candidatePrefix => $candidateLocale) {
                    if ($candidateLocale === $locale) { $prefix = (string) $candidatePrefix; break; }
                }
                if ($prefix === '') {
                    http_response_code(404);
                    exit('زبان موردنظر فعال نیست.');
                }
            }
            $encodedRedirectSlug = rawurlencode((string) $redirect['slug']);
            $target = $prefix === ''
                ? ($type === 'page'
                    ? $basePath . '/' . $encodedRedirectSlug . '/'
                    : $basePath . '/' . $encodedRedirectSlug . '/')
                : $basePath . '/' . $prefix . '/'
                    . ($type === 'article' ? 'article/' : '') . $encodedRedirectSlug . '/';
            $target = $appendRequestQuery($target);
            header('Location: ' . $target, true, (int) $redirect['status']);
            exit;
        }
    }
}

// Resolve the selected homepage from a generated map; static page requests stay database-free.
$resolvedSelectedHomepage = false;
if ($type === 'home' && $moduleActive) {
    $homeMapFile = $published . DIRECTORY_SEPARATOR . 'locale-home-map.html';
    if (is_link($homeMapFile) || !is_file($homeMapFile)
        || filesize($homeMapFile) > 65536 || !is_readable($homeMapFile)) {
        http_response_code(503);
        exit('نقشه صفحه اصلی چندزبانه در دسترس نیست؛ بازسازی خروجی لازم است.');
    }
    $homeMapRaw = file_get_contents($homeMapFile);
    $homeMap = is_string($homeMapRaw) ? json_decode($homeMapRaw, true) : null;
    if (!is_array($homeMap) || ($homeMap['schema'] ?? null) !== 1
        || !is_bool($homeMap['selected'] ?? null) || !is_array($homeMap['locales'] ?? null)) {
        http_response_code(503);
        exit('نقشه صفحه اصلی چندزبانه معتبر نیست.');
    }
    if ($homeMap['selected']) {
        $landingSlug = $homeMap['locales'][$locale] ?? null;
        if (!is_string($landingSlug)
            || preg_match('/\A[\p{L}\p{M}\p{N}\x{200C}]+(?:-[\p{L}\p{M}\p{N}\x{200C}]+)*\z/uD', $landingSlug) !== 1
            || strlen($landingSlug) > 190) {
            http_response_code(404);
            exit('برای این زبان صفحه اصلی ترجمه‌شده و تأییدشده‌ای وجود ندارد.');
        }
        $type = 'page';
        $slug = $landingSlug;
        $resolvedSelectedHomepage = true;
    }
} elseif ($type === 'archive' && $archivePage === 1 && $categorySlug === '') {
    $homeMapFile = $published . DIRECTORY_SEPARATOR . 'locale-home-map.html';
    $homeMapExists = is_file($homeMapFile);
    if (is_link($homeMapFile) || (file_exists($homeMapFile) && !$homeMapExists)
        || ($homeMapExists && (filesize($homeMapFile) > 65536 || !is_readable($homeMapFile)))
        || (!$homeMapExists && $moduleActive)) {
        http_response_code(503);
        exit('نقشه مسیرهای چندزبانه در دسترس نیست؛ بازسازی خروجی لازم است.');
    }
    $homeMapRaw = $homeMapExists ? file_get_contents($homeMapFile) : false;
    $homeMap = is_string($homeMapRaw)
        ? json_decode($homeMapRaw, true)
        : ['schema' => 1, 'blog_selected' => false, 'blog_locales' => [], 'blog_is_homepage' => false];
    if (!is_array($homeMap) || ($homeMap['schema'] ?? null) !== 1
        || !is_bool($homeMap['blog_selected'] ?? false)
        || !is_array($homeMap['blog_locales'] ?? [])
        || !is_bool($homeMap['blog_is_homepage'] ?? false)) {
        http_response_code(503);
        exit('نقشه مسیرهای چندزبانه معتبر نیست.');
    }
    if (($homeMap['blog_selected'] ?? false) === true) {
        $landingSlug = ($homeMap['blog_locales'] ?? [])[$locale] ?? null;
        if (is_string($landingSlug)
            && preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $landingSlug) === 1
            && strlen($landingSlug) <= 190) {
            $basePath = str_replace('\\\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/static.php')));
            $basePath = $basePath === '/' || $basePath === '.' ? '' : rtrim($basePath, '/');
            $prefix = '';
            if ($locale !== 'fa') {
                $mappedPrefix = array_search($locale, $localePrefixMap, true);
                if (!is_string($mappedPrefix) || $mappedPrefix === '') {
                    http_response_code(404);
                    exit('زبان موردنظر فعال نیست.');
                }
                $prefix = $mappedPrefix;
            }
            $sameAsSiteHomepage = ($homeMap['blog_is_homepage'] ?? false) === true;
            $target = $basePath . '/' . ($prefix !== '' ? $prefix . '/' : '')
                . ($sameAsSiteHomepage ? '' : rawurlencode($landingSlug) . '/');
            $target = $appendRequestQuery($target);
            header('Location: ' . $target, true, 302);
            exit;
        }
        // Missing or unverified locale landing translations keep the locale archive;
        // they never fall back to another language or the site's homepage.
    }
}
$segments = ['published', $locale];
if ($type === 'archive') {
    $segments[] = 'blog';
    if ($categorySlug !== '') {
        $segments[] = 'category';
        $segments[] = $categorySlug;
    }
    if ($archivePage > 1) {
        $segments[] = 'page';
        $segments[] = (string) $archivePage;
    }
    $segments[] = 'index.html';
} elseif ($type === 'page' || $type === 'article') {
    if (preg_match('/\\A[\\p{L}\\p{N}]+(?:-[\\p{L}\\p{N}]+)*\\z/uD', $slug) !== 1 || strlen($slug) > 190) {
        http_response_code(404);
        exit('صفحه پیدا نشد.');
    }
    // Pages use the locale root; articles use a separate physical directory
    // so a page and an article may safely share the same slug.
    if ($type === 'article') $segments[] = 'article';
    $segments[] = $slug;
    $segments[] = 'index.html';
} else {
    $segments[] = 'index.html';
}

$localeRootPath = $root !== false
    ? $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $locale
    : '';
$path = $root !== false ? $root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments) : '';
// Read legacy output locations only when the canonical artifact is absent.
// Legacy article files at the locale root are ambiguous when a page shares the slug;
// the route manifest prevents serving that page HTML for the article URL.
if ($root !== false) {
    $legacySegments = null;
    if ($type === 'page') {
        $legacySegments = ['published', $locale, 'page', $slug, 'index.html'];
    } elseif ($type === 'article') {
        $routeMapFile = $published . DIRECTORY_SEPARATOR . 'locale-route-map.html';
        $routeMapData = null;
        if (!is_link($routeMapFile) && is_file($routeMapFile)
            && filesize($routeMapFile) <= 8_388_608 && is_readable($routeMapFile)) {
            $routeMapRaw = file_get_contents($routeMapFile);
            $decodedRouteMap = is_string($routeMapRaw) ? json_decode($routeMapRaw, true) : null;
            if (is_array($decodedRouteMap)) $routeMapData = $decodedRouteMap;
        }
        $pageRouteCollision = is_array($routeMapData)
            && (($routeMapData['routes'][$locale][$slug] ?? null) === 'page');
        if (!$pageRouteCollision && is_array($routeMapData)) {
            $legacySegments = ['published', $locale, $slug, 'index.html'];
        }
    } elseif ($type === 'archive' && $locale !== 'fa') {
        $legacySegments = ['published', $locale, 'articles'];
        if ($categorySlug !== '') $legacySegments[] = 'category';
        if ($categorySlug !== '') $legacySegments[] = $categorySlug;
        if ($archivePage > 1) $legacySegments[] = 'page';
        if ($archivePage > 1) $legacySegments[] = (string) $archivePage;
        $legacySegments[] = 'index.html';
    }
    if (is_array($legacySegments)) {
        $legacyFile = $root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $legacySegments);
        if (!is_file($path) && !is_link($legacyFile) && is_file($legacyFile)) {
            $segments = $legacySegments;
            $path = $legacyFile;
        }
    }
}
$pathHasSymlink = false;
if ($path !== '' && $localeRootPath !== '') {
    $checkedPath = $localeRootPath;
    $pathHasSymlink = is_link($checkedPath);
    foreach (array_slice($segments, 2) as $segment) {
        $checkedPath .= DIRECTORY_SEPARATOR . $segment;
        $pathHasSymlink = $pathHasSymlink || is_link($checkedPath);
    }
}
$localeRootReal = $localeRootPath !== '' && !$pathHasSymlink && is_dir($localeRootPath)
    ? realpath($localeRootPath) : false;
$publishedRootReal = $published !== '' && !is_link($published) ? realpath($published) : false;
$realFile = $path !== '' && !$pathHasSymlink && is_file($path) ? realpath($path) : false;
$localeRootSafe = $localeRootReal !== false && $publishedRootReal !== false
    && dirname($localeRootReal) === $publishedRootReal;
$canServe = $moduleActive && $root !== false && $localeRootSafe && $realFile !== false
    && str_starts_with(
        rtrim(str_replace('\\', '/', $realFile), '/') . '/',
        rtrim(str_replace('\\', '/', $localeRootReal), '/') . '/'
    )
    && is_readable($realFile) && filesize($realFile) <= 33_554_432;

if ($canServe) {
    $html = file_get_contents($realFile);
    if (!is_string($html) || strlen($html) > 33_554_432) {
        http_response_code(503);
        exit('خروجی سایت در دسترس نیست.');
    }
    // Apply the current media-library favicon to every static page at delivery
    // time. Existing translated HTML can therefore receive favicon updates
    // without rewriting or retranslating its content.
    $iconQuote = '["' . chr(39) . ']';
    $existingIconPattern = '~<link\\b(?=[^>]*\\brel\\s*=\\s*' . $iconQuote
        . '(?:shortcut\\s+)?icon' . $iconQuote . ')[^>]*>\\s*~i';
    // Always remove stale embedded icons first, including after the setting is cleared.
    $html = preg_replace($existingIconPattern, '', $html) ?? $html;
    $faviconManifest = $published . DIRECTORY_SEPARATOR . 'site-favicon.html';
    if (!is_link($faviconManifest) && is_file($faviconManifest)
        && filesize($faviconManifest) <= 8192 && is_readable($faviconManifest)) {
        $faviconLink = file_get_contents($faviconManifest);
        if (is_string($faviconLink)
            && preg_match('~\\A<link rel="icon" href="/[^"<>]+" type="image/(?:png|jpeg|webp)">\\z~D', $faviconLink) === 1) {
            $html = preg_replace_callback(
                '~</head>~i',
                static fn (array $match): string => $faviconLink . $match[0],
                $html,
                1
            ) ?? $html;
        }
    }
    // Existing cached documents contain an older snapshot of shared chrome.
    // Always replace that snapshot at delivery time from the locale's shared fragments.
    $html = str_replace('<!--KAVEH_SHARED_CHROME_INLINE-->', '', $html);
    $headerMarker = '<!--KAVEH_SHARED_HEADER-->';
    $footerMarker = '<!--KAVEH_SHARED_FOOTER-->';
    $localeDirectory = $root . DIRECTORY_SEPARATOR . 'published' . DIRECTORY_SEPARATOR . $locale;
    $sharedDirectory = $localeDirectory . DIRECTORY_SEPARATOR . '_shared';
    $headerPath = $sharedDirectory . DIRECTORY_SEPARATOR . 'header.html';
    $footerPath = $sharedDirectory . DIRECTORY_SEPARATOR . 'footer.html';
    $publishedRoot = realpath($published);
    $sharedReal = !is_link($localeDirectory) && !is_link($sharedDirectory) && is_dir($sharedDirectory)
        ? realpath($sharedDirectory) : false;
    $sharedSafe = $publishedRoot !== false && $sharedReal !== false
        && str_starts_with(
            rtrim(str_replace('\\', '/', $sharedReal), '/') . '/',
            rtrim(str_replace('\\', '/', $publishedRoot), '/') . '/'
        );
    $sharedHeader = $sharedSafe && !is_link($headerPath)
        && is_file($headerPath) && is_readable($headerPath) && filesize($headerPath) <= 1_048_576
        ? file_get_contents($headerPath) : false;
    $sharedFooter = $sharedSafe && !is_link($footerPath)
        && is_file($footerPath) && is_readable($footerPath) && filesize($footerPath) <= 1_048_576
        ? file_get_contents($footerPath) : false;
    // Active locales waiting for translation remain visible in the switcher,
    // while the router safely answers their root routes with the preparation page.
    $switcherLocalePrefixes = $localePrefixMap;
    foreach ($localePendingPrefixes as $pendingPrefix => $pendingLocale) {
        if (is_string($pendingPrefix) && is_string($pendingLocale)
            && preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $pendingPrefix) === 1
            && preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $pendingLocale) === 1
            && !isset($switcherLocalePrefixes[$pendingPrefix])) {
            $switcherLocalePrefixes[$pendingPrefix] = $pendingLocale;
        }
    }
    // Move the page-specific language links into the shared primary-navigation slot.
    $switcherPayloadStart = '<!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_START-->';
    $switcherPayloadEnd = '<!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_END-->';
    $languageSwitcher = '';
    $switcherStart = strpos($html, $switcherPayloadStart);
    $switcherEnd = $switcherStart === false ? false : strpos($html, $switcherPayloadEnd, $switcherStart + strlen($switcherPayloadStart));
    if ($switcherStart !== false && $switcherEnd !== false && is_string($sharedHeader)) {
        $switcherContentStart = $switcherStart + strlen($switcherPayloadStart);
        $languageSwitcher = substr($html, $switcherContentStart, $switcherEnd - $switcherContentStart);
        $normalizeSwitcherLocale = static function (string $tag): string {
            if (strcasecmp(trim($tag), 'fa-IR') === 0) return 'fa';
            if (strcasecmp(trim($tag), 'ru-RU') === 0) return 'ru';
            return trim($tag);
        };
        $enabledSwitcherLocales = ['fa' => true];
        if ($moduleActive) {
            foreach ($switcherLocalePrefixes as $enabledLocale) {
                if (is_string($enabledLocale)) {
                    $enabledSwitcherLocales[$normalizeSwitcherLocale($enabledLocale)] = true;
                }
            }
        }
        $currentSwitcherLocale = $normalizeSwitcherLocale($locale);
        $languageLabels = [];
        // Keep only enabled destinations and hide the active locale, including legacy aliases.
        $languageSwitcher = preg_replace_callback(
            '~<li\\b[^>]*>.*?</li>~is',
            static function (array $item) use ($currentSwitcherLocale, $normalizeSwitcherLocale, $enabledSwitcherLocales): string {
                if (preg_match('~\\bhreflang=["\\x27]([^"\\x27]+)["\\x27]~i', $item[0], $match) === 1) {
                    $targetLocale = $normalizeSwitcherLocale((string) $match[1]);
                    if (!isset($enabledSwitcherLocales[$targetLocale]) || hash_equals($currentSwitcherLocale, $targetLocale)) {
                        return '';
                    }
                }
                return $item[0];
            },
            $languageSwitcher
        ) ?? $languageSwitcher;

        // Merge missing enabled locales into old and partially populated page payloads.
        // This keeps the language picker complete even when the translated page itself
        // has not yet been rebuilt for the latest locale list.
        if ($moduleActive && $publishedRoot !== false) {
            $existingLanguageLocales = [];
            if (preg_match_all('~\\bhreflang=["\\x27]([^"\\x27]+)["\\x27]~i', $languageSwitcher, $existingMatches)) {
                foreach ($existingMatches[1] as $existingLocale) {
                    $normalizedExistingLocale = $normalizeSwitcherLocale((string) $existingLocale);
                    $existingLanguageLocales[$normalizedExistingLocale] = true;
                }
            }
            $fallbackLinks = [];
            $pageSourceIdentity = '';
            if (preg_match('~<html\\b[^>]*\\bdata-cms-source-id=["\\x27]([A-Z0-9]{26})["\\x27]~i', $html, $pageIdentityMatch) === 1) {
                $pageSourceIdentity = strtoupper($pageIdentityMatch[1]);
            }
            $pageIdentityRoutes = [];
            $pageIdentityMap = null;
            $pageIdentityMapFile = $published . DIRECTORY_SEPARATOR . 'locale-page-map.html';
            if (!is_link($pageIdentityMapFile) && is_file($pageIdentityMapFile)
                && filesize($pageIdentityMapFile) <= 8_388_608 && is_readable($pageIdentityMapFile)) {
                $pageIdentityMapRaw = file_get_contents($pageIdentityMapFile);
                $decodedPageIdentityMap = is_string($pageIdentityMapRaw) ? json_decode($pageIdentityMapRaw, true) : null;
                if (is_array($decodedPageIdentityMap) && ($decodedPageIdentityMap['schema'] ?? null) === 1
                    && is_array($decodedPageIdentityMap['pages'] ?? null)) {
                    $pageIdentityMap = $decodedPageIdentityMap;
                }
            }
            if ($pageSourceIdentity === '' && is_array($pageIdentityMap)) {
                $currentLocaleRelative = is_string($realFile) && is_string($localeRootReal)
                    ? str_replace(DIRECTORY_SEPARATOR, '/', substr($realFile, strlen($localeRootReal) + 1)) : '';
                foreach ($pageIdentityMap['pages'] as $candidateIdentity => $candidateRoutes) {
                    if (is_string($candidateIdentity) && preg_match('/\\A[A-Z0-9]{26}\\z/D', $candidateIdentity) === 1
                        && is_array($candidateRoutes) && ($candidateRoutes[$locale] ?? null) === $currentLocaleRelative) {
                        $pageSourceIdentity = $candidateIdentity;
                        break;
                    }
                }
            }
            if ($pageSourceIdentity !== '' && is_array($pageIdentityMap)
                && is_array($pageIdentityMap['pages'][$pageSourceIdentity] ?? null)) {
                $pageIdentityRoutes = $pageIdentityMap['pages'][$pageSourceIdentity];
            }
            $resolveLocalePageHref = static function (string $targetLocale, string $targetPrefix) use ($pageIdentityRoutes, $resolvedSelectedHomepage, $type, $archiveRouteSuffix): string {
                // Preserve archive category and pagination when switching locales.
                if ($type === 'archive') {
                    $archivePrefix = $targetPrefix === '' ? '' : '/' . rawurlencode($targetPrefix);
                    return $archivePrefix . '/' . $archiveRouteSuffix;
                }
                if ($resolvedSelectedHomepage) {
                    return $targetPrefix === '' ? '/' : '/' . rawurlencode($targetPrefix) . '/';
                }
                $relative = $pageIdentityRoutes[$targetLocale] ?? null;
                if (!is_string($relative)
                    || preg_match('~\\A(?:[\\p{L}\\p{M}\\p{N}\\x{200C}_-]+/)*index\\.html\\z~uD', $relative) !== 1) {
                    return $targetPrefix === '' ? '/' : '/' . rawurlencode($targetPrefix) . '/';
                }
                $segments = explode('/', $relative);
                array_pop($segments);
                $encoded = array_map('rawurlencode', $segments);
                $prefixPath = $targetPrefix === '' ? '' : '/' . rawurlencode($targetPrefix);
                $routePath = implode('/', $encoded);
                return $prefixPath . '/' . ($routePath !== '' ? $routePath . '/' : '');
            };
            // Existing builder links may still point to a locale homepage. Rewrite
            // each known hreflang anchor to the matching published page identity.
            $languageSwitcher = preg_replace_callback(
                '~<a\\b([^>]*)>~i',
                static function (array $match) use ($normalizeSwitcherLocale, $resolveLocalePageHref, $switcherLocalePrefixes): string {
                    $attributes = $match[1];
                    if (preg_match('~\\bhreflang=["\\x27]([^"\\x27]+)["\\x27]~i', $attributes, $languageMatch) !== 1) {
                        return $match[0];
                    }
                    $targetLocale = $normalizeSwitcherLocale((string) $languageMatch[1]);
                    $targetPrefix = $targetLocale === 'fa' ? '' : array_search($targetLocale, $switcherLocalePrefixes, true);
                    if (!is_string($targetPrefix)) return $match[0];
                    $targetHref = htmlspecialchars(
                        $resolveLocalePageHref($targetLocale, $targetPrefix),
                        ENT_QUOTES | ENT_SUBSTITUTE,
                        'UTF-8'
                    );
                    $nextAttributes = preg_replace(
                        '~\\bhref\\s*=\\s*(["\\x27])[^"\\x27]*\\1~i',
                        'href="' . $targetHref . '"',
                        $attributes,
                        1
                    );
                    return '<a' . (is_string($nextAttributes) ? $nextAttributes : $attributes) . '>';
                },
                $languageSwitcher
            ) ?? $languageSwitcher;
            $languageLabels = [
                'fa' => [
                    'fa' => 'فارسی', 'en' => 'انگلیسی', 'ar' => 'عربی',
                    'fr-FR' => 'فرانسوی', 'ru' => 'روسی', 'zh-CN' => 'چینی', 'tr-TR' => 'ترکی',
                ],
                'en' => [
                    'fa' => 'Persian', 'en' => 'English', 'ar' => 'Arabic',
                    'fr-FR' => 'French', 'ru' => 'Russian', 'zh-CN' => 'Chinese', 'tr-TR' => 'Turkish',
                ],
                'ar' => [
                    'fa' => 'الفارسية', 'en' => 'الإنجليزية', 'ar' => 'العربية',
                    'fr-FR' => 'الفرنسية', 'ru' => 'الروسية', 'zh-CN' => 'الصينية', 'tr-TR' => 'التركية',
                ],
                'ru' => [
                    'fa' => 'Персидский', 'en' => 'Английский', 'ar' => 'Арабский',
                    'fr-FR' => 'Французский', 'ru' => 'Русский', 'zh-CN' => 'Китайский', 'tr-TR' => 'Турецкий',
                ],
                'fr-FR' => [
                    'fa' => 'Persan', 'en' => 'Anglais', 'ar' => 'Arabe',
                    'fr-FR' => 'Français', 'ru' => 'Russe', 'zh-CN' => 'Chinois', 'tr-TR' => 'Turc',
                ],
                'tr-TR' => [
                    'fa' => 'Farsça', 'en' => 'İngilizce', 'ar' => 'Arapça',
                    'fr-FR' => 'Fransızca', 'ru' => 'Rusça', 'zh-CN' => 'Çince', 'tr-TR' => 'Türkçe',
                ],
                'zh-CN' => [
                    'fa' => '波斯语', 'en' => '英语', 'ar' => '阿拉伯语',
                    'fr-FR' => '法语', 'ru' => '俄语', 'zh-CN' => '中文', 'tr-TR' => '土耳其语',
                ],
            ];
            if ($locale !== 'fa' && !isset($existingLanguageLocales['fa'])) {
                $fallbackLinks[] = '<li><a href="' . htmlspecialchars($resolveLocalePageHref('fa', ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" hreflang="fa">'
                    . htmlspecialchars($languageLabels[$locale]['fa'] ?? 'Persian', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . '</a></li>';
            }
            foreach ($switcherLocalePrefixes as $prefix => $targetLocale) {
                if (!is_string($prefix) || !is_string($targetLocale)
                    || $normalizeSwitcherLocale($targetLocale) === $currentSwitcherLocale
                    || isset($existingLanguageLocales[$normalizeSwitcherLocale($targetLocale)])
                    || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $prefix) !== 1
                    || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $targetLocale) !== 1) {
                    continue;
                }
                $label = $languageLabels[$locale][$targetLocale] ?? strtoupper($targetLocale);
                $targetHref = $resolveLocalePageHref($targetLocale, $prefix);
                $fallbackLinks[] = '<li><a href="' . htmlspecialchars($targetHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . '" hreflang="' . htmlspecialchars($targetLocale, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                    . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a></li>';
            }
            if ($fallbackLinks !== []) {
                $fallbackMarkup = implode('', $fallbackLinks);
                if (preg_match('~</ul\\s*>~i', $languageSwitcher) === 1) {
                    $languageSwitcher = preg_replace(
                        '~</ul\\s*>~i',
                        $fallbackMarkup . '</ul>',
                        $languageSwitcher,
                        1
                    ) ?? $languageSwitcher;
                } else {
                    $languageSwitcher = '<ul class="public-language-switcher" aria-label="Language">'
                        . $languageSwitcher . $fallbackMarkup . '</ul>';
                }
            }
        }

        // Render the original home2 language-menu design. Links remain real anchors
        // so each language option navigates reliably without a separate JavaScript handler.
        $languageSwitcher = preg_replace_callback(
            '~<li\\b[^>]*>\\s*<a\\b([^>]*)>(.*?)</a>\\s*</li>~is',
            static function (array $item) use ($locale, $languageLabels, $normalizeSwitcherLocale): string {
                $attributes = $item[1];
                if (preg_match('~\\bhref=["\\x27]([^"\\x27]+)["\\x27]~i', $attributes, $hrefMatch) !== 1
                    || preg_match('~\\bhreflang=["\\x27]([^"\\x27]+)["\\x27]~i', $attributes, $langMatch) !== 1) {
                    return '';
                }
                $href = html_entity_decode($hrefMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $languageTag = $normalizeSwitcherLocale(trim($langMatch[1]));
                if (preg_match('~\\A[a-z]{2,3}(?:-[A-Za-z0-9]+)*\\z~iD', $languageTag) !== 1
                    || preg_match('~\\A/(?!/)~', $href) !== 1) {
                    return '';
                }
                $language = strtolower(substr($languageTag, 0, 2));
                // The page builder has already localized this language name
                // into the current page language; preserve it beside the flag.
                $flags = ['fa' => '/media/fa.webp', 'en' => '/media/en.webp', 'ar' => '/media/ar.webp'];
                $labelText = $languageLabels[$locale][$languageTag] ?? trim(strip_tags($item[2]));
                if ($labelText === '') {
                    $fallbackNames = [
                        'fa' => 'Persian', 'en' => 'English', 'ar' => 'Arabic',
                        'ru' => 'Russian', 'fr' => 'French', 'tr' => 'Turkish', 'zh' => 'Chinese',
                    ];
                    $labelText = $fallbackNames[$language] ?? strtoupper($languageTag);
                }
                $safeHref = htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $safeLanguage = htmlspecialchars($languageTag, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $flag = isset($flags[$language])
                    ? '<img src="' . $flags[$language] . '" alt="" width="24" height="17">'
                    : '';
                return '<a class="hem2-language-option" href="' . $safeHref . '" lang="' . $safeLanguage . '">'
                    . $flag . htmlspecialchars($labelText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
            },
            $languageSwitcher
        ) ?? '';
        $languageSwitcher = preg_replace('~</?(?:ul|nav)\\b[^>]*>~i', '', $languageSwitcher) ?? $languageSwitcher;
        // The payload path must render the same expandable control as the legacy fallback.
        // Previously it emitted only the option anchors, leaving them permanently visible.
        if (trim($languageSwitcher) !== '') {
            $currentLanguageLabel = $languageLabels[$locale][$currentSwitcherLocale]
                ?? ($languageLabels[$locale][substr($currentSwitcherLocale, 0, 2)] ?? strtoupper($currentSwitcherLocale));
            $currentLanguageFlags = ['fa' => '/media/fa.webp', 'en' => '/media/en.webp', 'ar' => '/media/ar.webp'];
            $currentLanguageCode = strtolower(substr($currentSwitcherLocale, 0, 2));
            $currentLanguageFlag = isset($currentLanguageFlags[$currentLanguageCode])
                ? '<img src="' . $currentLanguageFlags[$currentLanguageCode] . '" alt="" width="24" height="17">'
                : '';
            $switcherAriaLabels = [
                'fa' => 'انتخاب زبان سایت',
                'en' => 'Choose site language',
                'ar' => 'اختيار لغة الموقع',
                'ru' => 'Выбрать язык сайта',
            ];
            $switcherAriaLabel = $switcherAriaLabels[$currentSwitcherLocale] ?? 'Choose site language';
            $languageSwitcher = '<div class="hem2-actions"><details class="hem2-language">'
                . '<summary class="button outline" aria-label="' . htmlspecialchars($switcherAriaLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . $currentLanguageFlag . '<span>' . htmlspecialchars($currentLanguageLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</span><b aria-hidden="true">⌄</b></summary><div class="hem2-language-menu">'
                . $languageSwitcher . '</div></details></div>';
        }

        $html = str_replace('{{KAVEH_LANGUAGE_SWITCHER}}', $languageSwitcher, $html);
        $switcherSlot = '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->';
        if (str_contains($sharedHeader, $switcherSlot)) {
            if ($languageSwitcher !== '') {
                $sharedHeader = str_replace($switcherSlot, $languageSwitcher, $sharedHeader);
            } else {
                // Do not show an empty language control when no alternate is published.
                $sharedHeader = preg_replace(
                    '~<div\\s+class=["\\x27]hem2-actions["\\x27]>.*?</details>\\s*</div>~is',
                    '',
                    $sharedHeader,
                    1
                ) ?? $sharedHeader;
                $sharedHeader = preg_replace(
                    '~<details\\s+class=["\\x27](?:hem2-language|public-language-dropdown)["\\x27]>.*?</details>~is',
                    '',
                    $sharedHeader
                ) ?? $sharedHeader;
            }
        } else {
            // Complete shared headers own their closing tag; inject the per-page links before it.
            $legacyHeaderClose = strripos($sharedHeader, '</header>');
            if ($legacyHeaderClose !== false) {
                $sharedHeader = substr_replace($sharedHeader, $languageSwitcher, $legacyHeaderClose, 0);
            }
        }
        $removeEnd = $switcherEnd + strlen($switcherPayloadEnd);
        if (str_contains($sharedHeader, '</header>')
            && preg_match('/\A\s*<\/header>/i', substr($html, $removeEnd), $legacyClose) === 1) {
            $removeEnd += strlen($legacyClose[0]);
        }
        $html = substr_replace($html, '', $switcherStart, $removeEnd - $switcherStart);
    }
    // Legacy pages without a per-page switcher payload still receive the enabled locale options.
    if ($languageSwitcher === '' && $moduleActive && $publishedRoot !== false) {
        $fallbackLabels = [
            'fa' => ['fa' => 'فارسی', 'en' => 'انگلیسی', 'ar' => 'عربی', 'fr-FR' => 'فرانسوی', 'ru' => 'روسی', 'zh-CN' => 'چینی', 'tr-TR' => 'ترکی'],
            'en' => ['fa' => 'Persian', 'en' => 'English', 'ar' => 'Arabic', 'fr-FR' => 'French', 'ru' => 'Russian', 'zh-CN' => 'Chinese', 'tr-TR' => 'Turkish'],
            'ar' => ['fa' => 'الفارسية', 'en' => 'الإنجليزية', 'ar' => 'العربية', 'fr-FR' => 'الفرنسية', 'ru' => 'الروسية', 'zh-CN' => 'الصينية', 'tr-TR' => 'التركية'],
            'ru' => ['fa' => 'Персидский', 'en' => 'Английский', 'ar' => 'Арабский', 'fr-FR' => 'Французский', 'ru' => 'Русский', 'zh-CN' => 'Китайский', 'tr-TR' => 'Турецкий'],
            'fr-FR' => ['fa' => 'Persan', 'en' => 'Anglais', 'ar' => 'Arabe', 'fr-FR' => 'Français', 'ru' => 'Russe', 'zh-CN' => 'Chinois', 'tr-TR' => 'Turc'],
            'tr-TR' => ['fa' => 'Farsça', 'en' => 'İngilizce', 'ar' => 'Arapça', 'fr-FR' => 'Fransızca', 'ru' => 'Rusça', 'zh-CN' => 'Çince', 'tr-TR' => 'Türkçe'],
            'zh-CN' => ['fa' => '波斯语', 'en' => '英语', 'ar' => '阿拉伯语', 'fr-FR' => '法语', 'ru' => '俄语', 'zh-CN' => '中文', 'tr-TR' => '土耳其语'],
        ];
        $fallbackFlags = ['fa' => '/media/fa.webp', 'en' => '/media/en.webp', 'ar' => '/media/ar.webp'];
        $normalizeFallbackLocale = static function (string $tag): string {
            if (strcasecmp(trim($tag), 'fa-IR') === 0) return 'fa';
            if (strcasecmp(trim($tag), 'ru-RU') === 0) return 'ru';
            return trim($tag);
        };
        $currentFallbackLocale = $normalizeFallbackLocale($locale);
        $pageSourceIdentity = '';
        if (preg_match('~<html\\b[^>]*\\bdata-cms-source-id=["\\x27]([A-Z0-9]{26})["\\x27]~i', $html, $pageIdentityMatch) === 1) {
            $pageSourceIdentity = strtoupper($pageIdentityMatch[1]);
        }
        $pageIdentityRoutes = [];
        $pageIdentityMap = null;
        $pageIdentityMapFile = $published . DIRECTORY_SEPARATOR . 'locale-page-map.html';
        if (!is_link($pageIdentityMapFile) && is_file($pageIdentityMapFile)
            && filesize($pageIdentityMapFile) <= 8_388_608 && is_readable($pageIdentityMapFile)) {
            $pageIdentityMapRaw = file_get_contents($pageIdentityMapFile);
            $decodedPageIdentityMap = is_string($pageIdentityMapRaw) ? json_decode($pageIdentityMapRaw, true) : null;
            if (is_array($decodedPageIdentityMap) && ($decodedPageIdentityMap['schema'] ?? null) === 1
                && is_array($decodedPageIdentityMap['pages'] ?? null)) {
                $pageIdentityMap = $decodedPageIdentityMap;
            }
        }
        if ($pageSourceIdentity === '' && is_array($pageIdentityMap)) {
            $currentLocaleRelative = is_string($realFile) && is_string($localeRootReal)
                ? str_replace(DIRECTORY_SEPARATOR, '/', substr($realFile, strlen($localeRootReal) + 1)) : '';
            foreach ($pageIdentityMap['pages'] as $candidateIdentity => $candidateRoutes) {
                if (is_string($candidateIdentity) && preg_match('/\\A[A-Z0-9]{26}\\z/D', $candidateIdentity) === 1
                    && is_array($candidateRoutes) && ($candidateRoutes[$locale] ?? null) === $currentLocaleRelative) {
                    $pageSourceIdentity = $candidateIdentity;
                    break;
                }
            }
        }
        if ($pageSourceIdentity !== '' && is_array($pageIdentityMap)
            && is_array($pageIdentityMap['pages'][$pageSourceIdentity] ?? null)) {
            $pageIdentityRoutes = $pageIdentityMap['pages'][$pageSourceIdentity];
        }
        $resolveFallbackHref = static function (string $targetLocale, string $fallbackHref) use ($pageIdentityRoutes, $resolvedSelectedHomepage): string {
            if ($resolvedSelectedHomepage) {
                $prefixPath = rtrim($fallbackHref, '/');
                return $prefixPath . '/';
            }
            $relative = $pageIdentityRoutes[$targetLocale] ?? null;
            if (!is_string($relative)
                || preg_match('~\\A(?:[\\p{L}\\p{M}\\p{N}\\x{200C}_-]+/)*index\\.html\\z~uD', $relative) !== 1) {
                return $fallbackHref;
            }
            $segments = explode('/', $relative);
            array_pop($segments);
            $routePath = implode('/', array_map('rawurlencode', $segments));
            $prefixPath = rtrim($fallbackHref, '/');
            return $prefixPath . '/' . ($routePath !== '' ? $routePath . '/' : '');
        };
        $fallbackAnchors = [];
        $appendFallback = static function (string $targetLocale, string $href) use ($locale, $currentFallbackLocale, $normalizeFallbackLocale, $fallbackLabels, $fallbackFlags): string {
            if ($normalizeFallbackLocale($targetLocale) === $currentFallbackLocale || preg_match('~\\A/(?!/)~', $href) !== 1) return '';
            $language = strtolower(substr($targetLocale, 0, 2));
            $label = $fallbackLabels[$locale][$targetLocale] ?? strtoupper($targetLocale);
            $flag = isset($fallbackFlags[$language])
                ? '<img src="' . $fallbackFlags[$language] . '" alt="" width="24" height="17">'
                : '';
            return '<a class="hem2-language-option" href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '" lang="' . htmlspecialchars($targetLocale, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . $flag . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
        };
        if ($currentFallbackLocale !== 'fa') {
            $faAnchor = $appendFallback('fa', $resolveFallbackHref('fa', '/'));
            if ($faAnchor !== '') $fallbackAnchors[] = $faAnchor;
        }
        foreach ($switcherLocalePrefixes as $prefix => $targetLocale) {
            if (!is_string($prefix) || !is_string($targetLocale)
                || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $prefix) !== 1
                || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $targetLocale) !== 1) {
                continue;
            }
            $anchor = $appendFallback($targetLocale, $resolveFallbackHref($targetLocale, '/' . $prefix . '/'));
            if ($anchor !== '') $fallbackAnchors[] = $anchor;
        }
        if ($fallbackAnchors !== []) {
            $currentLabel = $fallbackLabels[$currentFallbackLocale][$currentFallbackLocale]
                ?? strtoupper($currentFallbackLocale);
            $currentFlag = isset($fallbackFlags[$currentFallbackLocale])
                ? '<img src="' . $fallbackFlags[$currentFallbackLocale] . '" alt="" width="24" height="17">'
                : '';
            $switcherAriaLabels = [
                'fa' => 'تغییر زبان',
                'en' => 'Change language',
                'ar' => 'تغيير اللغة',
                'ru' => 'Сменить язык',
                'fr-FR' => 'Changer de langue',
                'tr-TR' => 'Dili değiştir',
                'zh-CN' => '切换语言',
            ];
            $switcherAriaLabel = $switcherAriaLabels[$currentFallbackLocale] ?? 'Change language';
            $languageSwitcher = '<details class="hem2-language"><summary aria-label="'
                . htmlspecialchars($switcherAriaLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . $currentFlag . '<span>' . htmlspecialchars($currentLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</span><b aria-hidden="true">⌄</b></summary><div class="hem2-language-menu">'
                . implode('', $fallbackAnchors) . '</div></details>';
        } else {
            $languageSwitcher = '';
        }
        if ($languageSwitcher !== '' && is_string($sharedHeader)) {
            $switcherSlot = '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->';
            if (str_contains($sharedHeader, $switcherSlot)) {
                $sharedHeader = str_replace($switcherSlot, $languageSwitcher, $sharedHeader);
            } else {
                $legacyHeaderClose = strripos($sharedHeader, '</header>');
                if ($legacyHeaderClose !== false) {
                    $sharedHeader = substr_replace($sharedHeader, $languageSwitcher, $legacyHeaderClose, 0);
                }
            }
        }
    }
    // A page-builder token is a slot for the same approved per-page links used by the shared header.
    // If no alternate language is published, remove the token rather than exposing it as text.
    $html = str_replace('{{KAVEH_LANGUAGE_SWITCHER}}', $languageSwitcher, $html);
    // Remove the obsolete public-footer shell from legacy shared fragments.
    if (is_string($sharedFooter)) {
        $sharedFooter = preg_replace(
            '/<footer\\s+class=["\\x27]public-footer["\\x27]\\s*>\\s*(<footer\\b[^>]*>.*?<\\/footer>)\\s*<\\/footer>/is',
            '$1',
            $sharedFooter
        ) ?? $sharedFooter;
    }
    // Also normalize already-rendered page HTML, regardless of delivery path.
    $html = preg_replace(
        '/<footer\\s+class=["\\x27]public-footer["\\x27]\\s*>\\s*(<footer\\b[^>]*>.*?<\\/footer>)\\s*<\\/footer>/is',
        '$1',
        $html
    ) ?? $html;
    $hasMarkers = str_contains($html, $headerMarker) || str_contains($html, $footerMarker);
    if ($hasMarkers) {
        if (!is_string($sharedHeader) || !is_string($sharedFooter) || !$sharedSafe) {
            http_response_code(503);
            exit('اجزای مشترک زبان در دسترس نیستند.');
        }
        $html = str_replace([$headerMarker, $footerMarker], [$sharedHeader, $sharedFooter], $html);
    } elseif (is_string($sharedHeader) && is_string($sharedFooter)) {
        // Upgrade legacy cached pages without rewriting their files. Replace the
        // complete page-builder wrapper when it matches the shared component shape;
        // fall back to the first semantic header for older theme-specific markup.
        $legacyHeaderPattern = '/<div\\s+data-cms-builder=["\\x27]1["\\x27]>\\s*<div>\\s*<div>\\s*<header\\b.*?<\\/header>\\s*<\\/div>\\s*<\\/div>\\s*<\\/div>/is';
        if (preg_match($legacyHeaderPattern, $html, $oldHeader) !== 1) {
            $legacyHeaderPattern = '/<header\\b[^>]*>.*?<\\/header>/is';
            preg_match($legacyHeaderPattern, $html, $oldHeader);
        }
        if (isset($oldHeader[0])) {
            $legacyLanguageSwitcher = '';
            if (preg_match('/<nav class="public-language-switcher"[^>]*>.*?<\\/nav>/is', $oldHeader[0], $switcher) === 1) {
                $legacyLanguageSwitcher = $switcher[0];
            }
            if ($legacyLanguageSwitcher !== '' && $languageSwitcher === '') {
                $languageSwitcher = $legacyLanguageSwitcher;
            }
            $replacementHeader = $sharedHeader;
            if ($languageSwitcher !== '') {
                $replacementHeader = str_contains($replacementHeader, '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->')
                    ? str_replace('<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->', $languageSwitcher, $replacementHeader)
                    : (strripos($replacementHeader, '</header>') !== false
                        ? substr_replace($replacementHeader, $languageSwitcher, strripos($replacementHeader, '</header>'), 0)
                        : $replacementHeader . $languageSwitcher);
            } else {
                $replacementHeader = str_replace('<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->', '', $replacementHeader);
            }
            $html = preg_replace($legacyHeaderPattern, $replacementHeader, $html, 1) ?? $html;
        }
        // Legacy builder output wraps its footer in a single builder container.
        // Replace that container too, avoiding nested duplicate builder wrappers.
        $legacyFooterPattern = '/<div\\s+data-cms-builder=["\\x27]1["\\x27]>\\s*<footer\\b.*?<\\/footer>\\s*<\\/div>/is';
        if (preg_match($legacyFooterPattern, $html) === 1) {
            $html = preg_replace($legacyFooterPattern, (string) $sharedFooter, $html, 1) ?? $html;
        } else {
            $nestedFooterPattern = '/<footer\\b[^>]*>\\s*(<footer\\b[^>]*>.*?<\\/footer>)\\s*<\\/footer>/s';
            if (preg_match($nestedFooterPattern, $html) === 1) {
                $html = preg_replace($nestedFooterPattern, (string) $sharedFooter, $html, 1) ?? $html;
            } else {
                $html = preg_replace('/<footer\\b(?=[^>]*\\bclass=["\\x27][^"\\x27]*\\bfooter\\b)[^>]*>.*?<\\/footer>/s', (string) $sharedFooter, $html, 1) ?? $html;
            }
        }
    }
    $canonicalBase = rtrim((string) ($seoSettings['site_url'] ?? ''), '/');
    // Older translated HTML snapshots may still contain local-host hreflang URLs.
    // Rewrite only non-production alternate-link hosts to the configured canonical
    // origin; leave ordinary external alternates and relative links untouched.
    $canonicalHost = parse_url($canonicalBase, PHP_URL_HOST);
    if ($canonicalBase !== '' && is_string($canonicalHost)
        && !cms_seo_host_is_nonproduction($canonicalHost)) {
        $html = preg_replace_callback(
            '~<link\\b(?=[^>]*\\brel\\s*=\\s*(["\\x27])alternate\\1)[^>]*>~i',
            static function (array $match) use ($canonicalBase): string {
                if (preg_match('~\\bhref\\s*=\\s*(["\\x27])([^"\\x27]+)\\1~i', $match[0], $hrefMatch) !== 1) {
                    return $match[0];
                }
                $href = html_entity_decode($hrefMatch[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $parts = parse_url($href);
                $alternateHost = is_array($parts) ? ($parts['host'] ?? null) : null;
                $alternatePath = is_array($parts) ? ($parts['path'] ?? null) : null;
                if (!is_string($alternateHost) || !cms_seo_host_is_nonproduction($alternateHost)
                    || !is_string($alternatePath) || $alternatePath === '' || $alternatePath[0] !== '/') {
                    return $match[0];
                }
                $canonicalHref = $canonicalBase . $alternatePath;
                $safeHref = htmlspecialchars($canonicalHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $updated = preg_replace(
                    '~(\\bhref\\s*=\\s*)(["\\x27])[^"\\x27]+\\2~i',
                    '$1"' . $safeHref . '"',
                    $match[0],
                    1
                );
                return is_string($updated) ? $updated : $match[0];
            },
            $html
        ) ?? $html;
    }
    $quoteSet = '["' . chr(39) . ']';
    if ($canonicalBase !== '') {
        $localePrefix = '';
        if ($locale !== 'fa') {
            $mappedPrefix = array_search($locale, $localePrefixMap, true);
            $localePrefix = is_string($mappedPrefix) ? $mappedPrefix : $locale;
        }
        if ($type === 'home' || $resolvedSelectedHomepage) {
            $canonicalPath = $localePrefix !== '' ? '/' . $localePrefix . '/' : '/';
        } elseif ($type === 'archive') {
            $canonicalPath = $localePrefix !== '' ? '/' . $localePrefix . '/blog/' : '/blog/';
            if ($categorySlug !== '') $canonicalPath .= 'category/' . rawurlencode($categorySlug) . '/';
            if ($archivePage > 1) $canonicalPath .= 'page/' . $archivePage . '/';
        } elseif ($type === 'page') {
            $canonicalPath = $localePrefix !== ''
                ? '/' . $localePrefix . '/' . rawurlencode($slug) . '/'
                : '/' . rawurlencode($slug) . '/';
            // A selected homepage is also reachable through its content slug; retain its root canonical.
            $canonicalRootPath = rtrim((string) (parse_url($canonicalBase, PHP_URL_PATH) ?: ''), '/')
                . '/' . ($localePrefix !== '' ? $localePrefix . '/' : '');
            if (preg_match('~<link\\b[^>]*rel=' . $quoteSet . 'canonical' . $quoteSet
                . '[^>]*href=' . $quoteSet . '([^"\\x27]+)' . $quoteSet . '[^>]*>~i', $html, $existingCanonical) === 1) {
                $existingCanonicalPath = parse_url(
                    html_entity_decode($existingCanonical[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    PHP_URL_PATH
                );
                if (is_string($existingCanonicalPath)
                    && rtrim($existingCanonicalPath, '/') === rtrim($canonicalRootPath, '/')) {
                    $canonicalPath = $localePrefix !== '' ? '/' . $localePrefix . '/' : '/';
                }
            }
        } else {
            $canonicalPath = $localePrefix !== ''
                ? '/' . $localePrefix . '/article/' . rawurlencode($slug) . '/'
                : '/article/' . rawurlencode($slug) . '/';
        }
        $canonicalUrl = $canonicalBase . $canonicalPath;
        $canonicalPattern = '~<link\b[^>]*rel=' . $quoteSet . 'canonical' . $quoteSet . '[^>]*>~i';
        $canonicalTag = '<link rel="canonical" href="' . htmlspecialchars($canonicalUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        if (preg_match($canonicalPattern, $html) === 1) {
            $html = preg_replace_callback($canonicalPattern, static fn (array $matches): string => $canonicalTag, $html, 1) ?? $html;
        } else {
            $html = preg_replace_callback('~</head>~i', static fn (array $matches): string => $canonicalTag . '</head>', $html, 1) ?? $html;
        }

        // Open Graph must identify the same public URL as the canonical link.
        // Published snapshots may retain a previous production or local origin.
        $openGraphUrlTag = '<meta property="og:url" content="'
            . htmlspecialchars($canonicalUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
        $openGraphUrlPattern = '~<meta\\b(?=[^>]*\\bproperty\\s*=\\s*(["\\x27])og:url\\1)[^>]*>~i';
        if (preg_match($openGraphUrlPattern, $html) === 1) {
            $html = preg_replace_callback(
                $openGraphUrlPattern,
                static fn (array $matches): string => $openGraphUrlTag,
                $html,
                1
            ) ?? $html;
        } else {
            $html = preg_replace_callback(
                '~</head>~i',
                static fn (array $matches): string => $openGraphUrlTag . '</head>',
                $html,
                1
            ) ?? $html;
        }

        // Keep a root WebPage/WebDocument JSON-LD URL aligned with the route
        // canonical while leaving nested image and organization URLs unchanged.
        $html = preg_replace_callback(
            '~(<script\\b(?=[^>]*\\btype\\s*=\\s*(["\\x27])application/ld\\+json\\2)[^>]*>)(.*?)(</script>)~is',
            static function (array $matches) use ($canonicalUrl): string {
                $structuredData = json_decode($matches[3], true);
                if (!is_array($structuredData) || array_is_list($structuredData)
                    || ($structuredData['@type'] ?? null) !== 'WebPage'
                    || !isset($structuredData['url']) || !is_string($structuredData['url'])) {
                    return $matches[0];
                }
                $structuredData['url'] = $canonicalUrl;
                $encoded = json_encode(
                    $structuredData,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                        | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                );
                return is_string($encoded)
                    ? $matches[1] . $encoded . $matches[4]
                    : $matches[0];
            },
            $html
        ) ?? $html;
    }
    $defaultDescription = trim((string) ($seoSettings['default_description'] ?? ''));
    if ($defaultDescription !== '') {
        $descriptionPattern = '~<meta\\b[^>]*name=' . $quoteSet . 'description' . $quoteSet . '[^>]*>~i';
        if (preg_match($descriptionPattern, $html) !== 1) {
            $descriptionTag = '<meta name="description" content="' . htmlspecialchars($defaultDescription, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
            $html = preg_replace_callback('~</head>~i', static fn (array $matches): string => $descriptionTag . '</head>', $html, 1) ?? $html;
        }
    }
    $siteRobotsDirective = cms_seo_robots_directive($seoSettings);
    $quoteSet = '["' . chr(39) . ']';
    $robotsPattern = '~<meta\b[^>]*name=' . $quoteSet . 'robots' . $quoteSet . '[^>]*>~i';
    $robotsDirective = $siteRobotsDirective;
    if (preg_match($robotsPattern, $html, $existingRobotsTag) === 1
        && preg_match('~\bcontent\s*=\s*(["' . chr(39) . '])(.*?)\1~i', $existingRobotsTag[0], $existingRobotsContent) === 1) {
        $pageRobotsDirective = strtolower(trim(html_entity_decode(
            $existingRobotsContent[2],
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        )));
        if ($siteRobotsDirective !== 'noindex,nofollow'
            && in_array($pageRobotsDirective, ['index,follow', 'index,nofollow', 'noindex,follow', 'noindex,nofollow'], true)) {
            // Preserve the language/content-level robots policy. A non-production
            // host still overrides every page and forces noindex,nofollow.
            $robotsDirective = $pageRobotsDirective;
        }
    }
    $robotsTag = '<meta name="robots" content="' . htmlspecialchars($robotsDirective, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
    if (preg_match($robotsPattern, $html) === 1) {
        $html = preg_replace_callback($robotsPattern, static fn (array $matches): string => $robotsTag, $html, 1) ?? $html;
    } else {
        $html = preg_replace_callback('~</head>~i', static fn (array $matches): string => $robotsTag . '</head>', $html, 1) ?? $html;
    }
    if ($robotsDirective !== 'index,follow') {
        header('X-Robots-Tag: ' . $robotsDirective, true);
    }
    // Collapse any legacy footer wrapper around a semantic footer.
    $html = preg_replace(
        '/<footer\\b[^>]*>\\s*(<footer\\b[^>]*>.*?<\\/footer>)\\s*<\\/footer>/s',
        '$1',
        $html
    ) ?? $html;
    if ($showStaticAdminTools) {
        $adminTools = '<details class="public-admin-tools" dir="rtl"><summary aria-label="ابزارهای مدیریت" title="ابزارهای مدیریت"><span aria-hidden="true"></span></summary><div class="public-admin-tools-menu"><a href="'
            . htmlspecialchars(CMS_BASE_PATH . '/admin/', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '">داشبورد</a>';
        if (in_array($type, ['page', 'article'], true) && $slug !== '') {
            $editUrl = CMS_BASE_PATH . '/admin/'
                . ($type === 'article' ? 'article-edit.php' : 'page-edit.php')
                . '?slug=' . rawurlencode($slug) . '&content_type=' . rawurlencode($type);
            $adminTools .= '<a href="' . htmlspecialchars($editUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '">ویرایش صفحه</a>';
        }
        $adminTools .= '</div></details>';
        $html = preg_replace_callback('~<body\\b[^>]*>~i', static fn(array $m): string => $m[0] . $adminTools, $html, 1) ?? $html;
    }
    $html = cms_public_html_rebase_legacy_paths($html);
    $html = cms_asset_version_html($html);
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Frame-Options: SAMEORIGIN');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' https: data:; style-src 'self' 'unsafe-inline'; font-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
    header('Content-Type: text/html; charset=utf-8');
    // Authenticated admin tooling must never be stored by a shared cache.
    header($showStaticAdminTools
        ? 'Cache-Control: private, no-store, max-age=0, must-revalidate'
        : 'Cache-Control: public, max-age=0, must-revalidate');
    // Validate public revalidation only after page HTML and shared fragments
    // have been composed. This makes the validator cover the actual response,
    // including the current shared header/footer and locale switcher.
    if (!$showStaticAdminTools) {
        // A weak validator remains correct if Apache/PHP applies gzip or Brotli
        // after this script has generated the representation.
        $etag = 'W/"' . hash('sha256', $html) . '"';
        header('ETag: ' . $etag, true);
        header('Vary: Accept-Encoding', false);
        $requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        if (in_array($requestMethod, ['GET', 'HEAD'], true)
            && is_string($ifNoneMatch)
            && cms_http_etag_matches_if_none_match($ifNoneMatch, $etag)) {
            http_response_code(304);
            header_remove('Content-Length');
            header_remove('Content-Type');
            exit;
        }
    }
    // Let the web server frame the response; a PHP-computed length can be wrong if zlib/mod_deflate compresses it.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $html;
    }
    exit;
}
if ($locale !== 'fa') {
    http_response_code(404);
    exit('صفحه پیدا نشد.');
}
if ($type === 'page' || $type === 'article') {
    $_GET[$type] = $slug;
}
require __DIR__ . '/index.php';
