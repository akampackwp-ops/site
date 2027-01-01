<?php
declare(strict_types=1);

$siteRoot = dirname(__DIR__);
require_once $siteRoot . '/modules/multilingual/translation_service.php';
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('Multilingual static HTML integration failed: ' . $message);
};
$service = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents($siteRoot . '/modules/multilingual/translation_service.php'));
$worker = (string) file_get_contents($siteRoot . '/bin/multilingual-worker.php');
$rootRewrite = (string) file_get_contents($siteRoot . '/.htaccess');
$publishedRules = (string) file_get_contents($siteRoot . '/published/.htaccess');
$module = (string) file_get_contents($siteRoot . '/modules/multilingual/module.php');
$static = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents($siteRoot . '/static.php'));
$settings = (string) file_get_contents($siteRoot . '/admin/settings.php');
$githubAdmin = (string) file_get_contents($siteRoot . '/admin/github.php');
$draftEndpoint = (string) file_get_contents($siteRoot . '/admin/multilingual-draft.php');

$documentBuilderStart = strpos($service, 'function cms_multilingual_build_document(');
$documentBuilderEnd = strpos($service, '/** Persist a permanent redirect', $documentBuilderStart === false ? 0 : $documentBuilderStart);
$documentBuilder = $documentBuilderStart !== false && $documentBuilderEnd !== false
    ? substr($service, $documentBuilderStart, $documentBuilderEnd - $documentBuilderStart) : '';
$assert(str_contains($documentBuilder, 'data-cms-source-id')
    && str_contains($documentBuilder, '$sourceIdentityAttribute')
    && str_contains($documentBuilder, '<!--KAVEH_SHARED_HEADER-->')
    && str_contains($documentBuilder, '<!--KAVEH_SHARED_FOOTER-->')
    && str_contains($documentBuilder, '<!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_START-->')
    && !str_contains($documentBuilder, '$sharedHeader =')
    && !str_contains($documentBuilder, 'header.html')
    && !str_contains($documentBuilder, 'footer.html'),
    'cached page documents retain only shared-chrome slots and never inline locale header/footer files');
$assert(str_contains($static, '$legacyHeaderPattern')
    && str_contains($static, '$legacyFooterPattern')
    && str_contains($static, 'data-cms-builder')
    && str_contains($static, '$sharedHeader'),
    'legacy cached builder wrappers are replaced by the shared locale header and footer at delivery');
$assert(str_contains($static, '$sharedDirectory')
    && str_contains($static, 'str_replace([$headerMarker, $footerMarker], [$sharedHeader, $sharedFooter], $html)')
    && str_contains($static, "'Cache-Control: public, max-age=0, must-revalidate'"),
    'static delivery composes the latest locale fragments for each request without caching stale combined chrome');

$assert(str_contains($service, 'function cms_multilingual_build_source_entry(PDO $pdo, string $sourceId, bool $syncLocales = true): bool')
    && str_contains($service, 'function cms_multilingual_html_source_identity')
    && cms_multilingual_html_source_identity('<html data-cms-source-id="01MASTFVG6F7CN3VKF72N2H3XY" lang="en">') === '01MASTFVG6F7CN3VKF72N2H3XY'
    && cms_multilingual_html_source_identity('<html lang="en">') === null,
    'every page and article has a stable HTML identity independent of its translated filename');
$metadataSource = '<!doctype html><html lang="fa" dir="rtl"><head><meta property="og:url" content="https://example.com/fa/تست/"><meta property="og:locale" content="fa"><link rel="canonical" href="https://example.com/fa/تست/"></head><body></body></html>';
$englishMetadata = cms_multilingual_rewrite_mirrored_document_locale(
    $metadataSource, 'en', 'test.html', 'en', 'https://example.com'
);
$arabicMetadata = cms_multilingual_rewrite_mirrored_document_locale(
    $metadataSource, 'ar', 'blog/index.html', 'ar', 'https://example.com'
);
$assert(str_contains($englishMetadata, '<html lang="en" dir="ltr">')
    && str_contains($englishMetadata, 'rel="canonical" href="https://example.com/en/test.html"')
    && str_contains($englishMetadata, 'property="og:url" content="https://example.com/en/test.html"')
    && str_contains($englishMetadata, 'property="og:locale" content="en"'),
    'mirrored English HTML receives LTR language metadata and a canonical URL based on its translated filename');
$assert(str_contains($arabicMetadata, '<html lang="ar" dir="rtl">')
    && str_contains($arabicMetadata, 'rel="canonical" href="https://example.com/ar/blog/"')
    && str_contains($arabicMetadata, 'property="og:url" content="https://example.com/ar/blog/"'),
    'mirrored Arabic HTML receives RTL language metadata and preserves the Persian source directory name in its canonical URL');

$mirrorIdentity = '01MASTFVG6F7CN3VKF72N2H3XY';
$mirrorSourceHtml = '<!doctype html><html data-cms-source-id="' . $mirrorIdentity . '" lang="fa" dir="rtl"><head><link rel="canonical" href="https://example.com/fa/source/"></head><body><main id="source-layout"><h1>متن فارسی منبع</h1></main></body></html>';
$existingRussianHtml = '<!doctype html><html data-cms-source-id="' . $mirrorIdentity . '" lang="fa" dir="rtl"><head><link rel="canonical" href="https://example.com/ru/old-slug/"></head><body><main id="translated-layout"><h1>Russian translated content</h1><p>Preserve this translation exactly.</p></main></body></html>';
$preservedRussianHtml = cms_multilingual_prepare_mirrored_html(
    $mirrorSourceHtml, $existingRussianHtml, 'ru', 'translated/index.html', 'ru', 'https://example.com'
);
$assert(str_contains($preservedRussianHtml, '<html data-cms-source-id="' . $mirrorIdentity . '" lang="ru" dir="ltr">')
    && str_contains($preservedRussianHtml, 'Russian translated content')
    && str_contains($preservedRussianHtml, 'Preserve this translation exactly.')
    && str_contains($preservedRussianHtml, 'id="translated-layout"')
    && !str_contains($preservedRussianHtml, 'متن فارسی منبع')
    && str_contains($preservedRussianHtml, 'rel="canonical" href="https://example.com/ru/translated/"'),
    'mirroring an existing Russian page changes locale metadata and canonical only while preserving its translated HTML body and structure');
$structuredSource = '<!doctype html><html lang="fa" dir="rtl"><head><script type="application/ld+json">{"@context":"https://schema.org","@type":"WebPage","headline":"عنوان فارسی","url":"https://example.com/","inLanguage":"fa","mainEntity":{"@type":"Organization","url":"https://example.com/company"}}</script></head><body><main id="preserve-me"><h1>متن مبدأ</h1></main></body></html>';
foreach ([
    'en' => 'ltr',
    'ru' => 'ltr',
    'fr-FR' => 'ltr',
    'tr-TR' => 'ltr',
    'zh-CN' => 'ltr',
    'ar' => 'rtl',
] as $locale => $expectedDirection) {
    $localized = cms_multilingual_rewrite_mirrored_document_locale(
        $structuredSource, $locale, 'translated/index.html', strtolower(explode('-', $locale)[0]), 'https://example.com'
    );
    $assert(str_contains($localized, '<html lang="' . $locale . '" dir="' . $expectedDirection . '">')
        && str_contains($localized, '"inLanguage":"' . $locale . '"')
        && str_contains($localized, '"url":"https://example.com/' . strtolower(explode('-', $locale)[0]) . '/translated/"')
        && str_contains($localized, '<h1>متن مبدأ</h1>')
        && str_contains($localized, 'id="preserve-me"'),
        'locale metadata and nested structured-data URL are normalized for ' . $locale . ' without changing translated body markup');
}
$featuredImageId = '01MASTFVG6F7CN3VKF72N2H3XY';
$featuredMetadata = cms_multilingual_featured_image_metadata([
    'id' => $featuredImageId,
    'url' => '/media.php?id=' . $featuredImageId,
    'alt_text' => 'تصویر شاخص محصول',
], 'https://example.com');
$assert(str_contains($featuredMetadata['head'], 'property="og:image" content="https://example.com/media.php?id=' . $featuredImageId . '"')
    && str_contains($featuredMetadata['head'], 'property="og:image:alt" content="تصویر شاخص محصول"')
    && str_contains($featuredMetadata['head'], 'name="twitter:image"'),
    'featured images are exposed as absolute Open Graph and Twitter metadata with translatable alt text');
$chatbotSource = '<html><head><link rel="stylesheet" href="/modules/chatbot/public.php?asset=css"></head><body><a data-chatbot-open href="#">chat</a><div id="kaveh-chat-root"><section><div id="kaveh-chat-body">private widget</div></section></div><script src="/modules/chatbot/public.php?asset=js"></script></body></html>';
$chatbotStripped = cms_multilingual_strip_chatbot_runtime_widget($chatbotSource);
$assert(!str_contains($chatbotStripped, 'kaveh-chat-root')
    && !str_contains($chatbotStripped, '/modules/chatbot/public.php?asset=js')
    && !str_contains($chatbotStripped, '/modules/chatbot/public.php?asset=css')
    && str_contains($chatbotStripped, 'data-chatbot-open'),
    'static locale HTML excludes runtime chatbot widget assets and markup but preserves user-authored chat triggers');
$assert(str_contains($documentBuilder, '<meta name="keywords"')
    && str_contains($documentBuilder, 'featuredImageMetadata')
    && str_contains($documentBuilder, 'twitter:title')
    && str_contains($documentBuilder, 'twitter:description')
    && str_contains($documentBuilder, "['image']"),
    'page documents include SEO keywords and featured-image social/schema metadata');
$assert(str_contains($service, "seo_description, seo_keyword, robots, source_hash")
    && str_contains($service, 'cms_multilingual_strip_chatbot_runtime_widget($sourceBytes)'),
    'source SEO keywords and featured-image metadata flow into generated locale mirrors while runtime chatbot markup is excluded');

$noticeStart = strpos($service, 'function cms_multilingual_publish_translation_notices(');
$noticeEnd = strpos($service, 'function cms_multilingual_publish_queued_translation_notices(', $noticeStart === false ? 0 : $noticeStart);
$noticeBody = $noticeStart !== false && $noticeEnd !== false
    ? substr($service, $noticeStart, $noticeEnd - $noticeStart) : '';
$assert(str_contains($noticeBody, 'Track only translation-relevant source content')
    && str_contains($noticeBody, "source['excerpt']")
    && str_contains($noticeBody, 'فایل HTML مرجع فارسی برای مقایسه:')
    && !str_contains($noticeBody, '$sourceTranslationPath')
    && !str_contains($noticeBody, 'seo_title')
    && !str_contains($noticeBody, 'seo_keyword')
    && !str_contains($noticeBody, 'seo_description')
    && !str_contains($noticeBody, 'عنوان سئو برای ترجمه')
    && !str_contains($noticeBody, 'کلیدواژه سئو برای ترجمه')
    && !str_contains($noticeBody, 'توضیحات سئو برای ترجمه'),
    'SEO-only changes stay outside translation notices and do not alter their source fingerprint');
$aggregateStart = strpos($service, 'function cms_multilingual_publish_queued_translation_notices(');
$aggregateEnd = $aggregateStart === false ? false : strpos($service, "\nfunction ", $aggregateStart + 10);
$aggregateSource = $aggregateStart === false ? '' : substr($service, $aggregateStart, $aggregateEnd === false ? null : $aggregateEnd - $aggregateStart);
$refreshStart = strpos($service, 'function cms_multilingual_refresh_sent_aggregate_order(');
$refreshEnd = $refreshStart === false ? false : strpos($service, "\nfunction ", $refreshStart + 10);
$refreshSource = $refreshStart === false ? '' : substr($service, $refreshStart, $refreshEnd === false ? null : $refreshEnd - $refreshStart);
$assert(str_contains($noticeBody, "'/translation-notices/' . \$locale . '/' . \$contentId . '-' . \$sourceFingerprint . '.txt'")
    && str_contains($aggregateSource, 'mod_multilingual_translation_order_batches')
    && str_contains($aggregateSource, 'body_hash')
    && str_contains($aggregateSource, 'multilingual-join-')
    && str_contains($aggregateSource, "WHERE locale = :locale AND status = 'pending'")
    && str_contains($aggregateSource, "WHERE locale = :locale AND status = 'sent'")
    && str_contains($aggregateSource, '$maxJoin + 1')
    && str_contains($aggregateSource, 'immutable historical instruction')
    && str_contains($aggregateSource, 'existingOrder')
    && str_contains($aggregateSource, 'hash_equals($aggregateBody, $existingBody)')
    && !str_contains($aggregateSource, "cms_github_workspace_request('PUT', \$aggregatePath")
    && str_contains($refreshSource, "return ['status' => 'immutable'")
    && !str_contains($refreshSource, "'PUT'")
    && !str_contains($refreshSource, "'DELETE'")
    && str_contains($githubAdmin, 'multilingual-[locale]')
    && str_contains($githubAdmin, 'multilingual-zh-CN')
    && str_contains($githubAdmin, 'جزئیات کامل وضعیت')
    && str_contains($githubAdmin, 'HTML فارسی:')
    && str_contains($githubAdmin, 'HTML مقصد:'),
    'translation orders use versioned immutable batch snapshots, refuse to overwrite existing GitHub files, and never refresh or delete sent orders');

$sourceIdentity = '01MASTFVG6F7CN3VKF72N2H3XY';
$assert(cms_multilingual_mirror_destination_relative_path(
        'تست.html',
        $sourceIdentity,
        [$sourceIdentity => ['test.html']],
        []
    ) === 'test.html'
    && cms_multilingual_mirror_destination_relative_path(
        'blog/index.html',
        null,
        [],
        []
    ) === 'blog/index.html'
    && cms_multilingual_mirror_destination_relative_path(
        'blog/index.html',
        null,
        [$sourceIdentity => ['articles/index.html']],
        []
    ) === 'blog/index.html'
    && cms_multilingual_mirror_destination_relative_path(
        'تست.html',
        $sourceIdentity,
        [$sourceIdentity => ['test.html']],
        [$sourceIdentity => 'test.html']
    ) === 'test.html',
    'translated page names follow stable source identity while shared folder names such as blog remain identical to Persian');
$mirrorStart = strpos($service, 'function cms_multilingual_sync_source_tree_to_enabled_locales(PDO $pdo): array');
$mirrorEnd = strpos($service, '/** Stable same-name HTML file', $mirrorStart === false ? 0 : $mirrorStart);
$mirrorBody = $mirrorStart !== false && $mirrorEnd !== false
    ? substr($service, $mirrorStart, $mirrorEnd - $mirrorStart) : '';
$assert(str_contains($mirrorBody, "WHERE is_enabled = 1 AND is_source = 0")
    && str_contains($mirrorBody, 'RecursiveDirectoryIterator')
    && str_contains($mirrorBody, 'file_get_contents($sourcePath)')
    && str_contains($mirrorBody, 'rename($temporary, $destination)')
    && str_contains($mirrorBody, 'cms_multilingual_html_source_identity($targetBytes)')
    && !str_contains($mirrorBody, '@unlink($destination)'),
    'enabled locale folders receive Persian copies at the existing translated path while locale-owned extra files are preserved');
$assert(str_contains($service, 'function cms_multilingual_remove_mirrored_source_file(PDO $pdo, string $sourceRelativePath)')
    && str_contains($service, 'cms_multilingual_remove_mirrored_source_file($pdo, $oldOutputPath)')
    && str_contains($service, 'cms_multilingual_remove_mirrored_source_file($pdo, $relative)'),
    'only matching retired page/article files are removed from enabled locale mirrors on rename, withdrawal or deletion');
$assert(str_contains($service, "if (\$locale === 'ru')")
    && str_contains($service, "UPDATE mod_multilingual_prefix_redirects SET locale = 'ru' WHERE locale = 'ru-RU'")
    && str_contains($service, "SELECT 1 FROM mod_multilingual_languages WHERE locale = 'ru-RU' LIMIT 1"),
    'enabling canonical Russian repairs orphaned legacy redirect ownership after manual legacy-row deletion');
$assert(str_contains($service, "['locale' => 'ru', 'url_prefix' => 'ru'")
    && str_contains($module, "WHERE locale = 'ru-RU'")
    && str_contains($module, "if (\$legacyRussian !== false || is_dir(\$legacyDirectory))")
    && str_contains($module, "published' . DIRECTORY_SEPARATOR . 'ru'")
    && str_contains($settings, "'ru' => ['native_name'")
    && !str_contains($settings, "'ru-RU' => ['native_name'"),
    'Russian uses only the canonical ru locale and migrates its old output folder safely');
$assert(str_contains($service, "'published', 'fa'")
    && str_contains($service, "'published/fa/blog/index.html'")
    && str_contains($service, "cms_multilingual_content_html_path('fa', (string) \$row['content_type'], (string) \$row['slug'])"),
    'source pages and articles use their canonical static output paths while the Persian archive keeps its own path');
$assert(str_contains($service, 'function cms_multilingual_queue_missing_source_html(PDO $pdo): int')
    && str_contains($service, 'source-html-backfill')
    && str_contains($service, 'LEFT JOIN mod_multilingual_source_outputs'),
    'backfill compares existing HTML files and recorded source/output hashes');
$assert(str_contains($worker, 'cms_multilingual_queue_missing_source_html($pdo)')
    && strpos($worker, 'cms_multilingual_queue_missing_source_html($pdo)') < strpos($worker, '$buildService($pdo, $limit)'),
    'worker enqueues missing Persian HTML before processing build jobs');
$assert(str_contains($service, "cms_multilingual_store_source_output(")
    && str_contains($service, "'entry:' .")
    && str_contains($service, "hash('sha256',"),
    'generated Persian HTML is tracked with source revision and output hash');
$assert(str_contains($service, 'cms_multilingual_sync_published_html_to_github')
    && str_contains($service, 'published/'),
    'generated public HTML is synchronized with the GitHub published tree');
$assert(str_contains($rootRewrite, 'RewriteRule ^$ static.php?locale=fa&type=home')
    && str_contains($rootRewrite, 'static.php?locale=fa&type=page')
    && str_contains($rootRewrite, 'Public HTML routes go through static.php'),
    'all public page routes pass through the shared-fragment composer while keeping their public URLs unchanged');
$assert(str_contains($publishedRules, 'Cache-Control "public, max-age=300')
    && str_contains($publishedRules, 'Cache-Control "no-store"'),
    'successful static HTML receives a bounded cache while fallback and errors are not stored');
$assert(str_contains($static, "'Cache-Control: private, no-store, max-age=0, must-revalidate'")
    && str_contains($static, "'Cache-Control: public, max-age=0, must-revalidate'")
    && str_contains($static, '$showStaticAdminTools'),
    'authenticated static admin tools are never stored in a shared cache');
$routeResolutionStart = strpos($static, '// Root-level page slugs resolve from the route manifest.');
$routeResolutionEnd = strpos($static, "\n\nif (\$type === 'page' && (\$_GET['legacy_page_route']", $routeResolutionStart === false ? 0 : $routeResolutionStart);
$routeResolution = $routeResolutionStart !== false && $routeResolutionEnd !== false
    ? substr($static, $routeResolutionStart, $routeResolutionEnd - $routeResolutionStart) : '';
$assert(str_contains($service, "\$legacyArticles = ['fa' => []];")
    && str_contains($service, "'legacy_articles' => \$legacyArticles")
    && str_contains($service, "\$routes['fa'][\$slug] = 'page';"),
    'route manifest separates root-level pages from legacy article slugs so cross-type identical slugs cannot collide');
$assert(str_contains($static, "in_array(\$routeMapSchema, [1, 2], true)")
    && str_contains($static, "\$routeMap['legacy_articles'][\$locale]")
    && str_contains($static, "\$routeMapSchema === 1"),
    'static routing reads the new split manifest and remains compatible with existing schema-1 manifests during rollout');
$slugRedirectStart = strpos($static, '// Resolve translated page/article slug aliases before the authoritative route map;');
$routeMapStart = strpos($static, '// Root-level page slugs resolve from the route manifest.');
$assert(is_int($slugRedirectStart) && is_int($routeMapStart) && $slugRedirectStart < $routeMapStart
    && str_contains($static, '$redirectTypes')
    && str_contains($static, '_redirects.html')
    && str_contains($static, 'Location: '),
    'translated slug aliases and 410 withdrawals are resolved before the route manifest can return a false 404');
$assert(str_contains($service, 'function cms_multilingual_build_route_type_map(PDO $pdo)')
    && str_contains($service, 'locale-route-map.html')
    && str_contains($service, 'cms_multilingual_build_route_type_map($pdo);'),
    'the build worker generates a published page/article route manifest alongside locale homepage metadata');
$routeMapBuilderStart = strpos($service, 'function cms_multilingual_build_route_type_map');
$routeMapBuilderEnd = strpos($service, "\nfunction cms_multilingual_invalidate_route_type_map", $routeMapBuilderStart === false ? 0 : $routeMapBuilderStart);
$routeMapBuilder = $routeMapBuilderStart !== false && $routeMapBuilderEnd !== false
    ? substr($service, $routeMapBuilderStart, $routeMapBuilderEnd - $routeMapBuilderStart) : '';
$assert(str_contains($routeMapBuilder, '\\\\x{200C}')
    && str_contains($static, '\\x{200C}'),
    'route manifest generation and lookup accept Persian ZWNJ and combining-mark slugs');
$assert(str_contains($service, 'cms_multilingual_invalidate_route_type_map();')
    && str_contains($service, 'A failed job may have changed publication state'),
    'a failed rebuild invalidates route metadata so stale page/article classifications are never trusted');
$sourceChangeStart = strpos($service, 'function cms_multilingual_queue_source_changes');
$sourceChangeEnd = strpos($service, "\nfunction cms_multilingual_queue_source_change", $sourceChangeStart === false ? 0 : $sourceChangeStart);
$sourceChangeBody = $sourceChangeStart !== false && $sourceChangeEnd !== false
    ? substr($service, $sourceChangeStart, $sourceChangeEnd - $sourceChangeStart) : '';
$deletedSourceStart = strpos($service, 'function cms_multilingual_queue_deleted_source');
$deletedSourceEnd = strpos($service, "\nfunction cms_multilingual_build_source_entry", $deletedSourceStart === false ? 0 : $deletedSourceStart);
$deletedSourceBody = $deletedSourceStart !== false && $deletedSourceEnd !== false
    ? substr($service, $deletedSourceStart, $deletedSourceEnd - $deletedSourceStart) : '';
$assert(str_contains($sourceChangeBody, 'cms_multilingual_invalidate_route_type_map();')
    && str_contains($deletedSourceBody, 'cms_multilingual_invalidate_route_type_map();'),
    'source publish, unpublish, slug changes and deletion invalidate route metadata synchronously before worker refresh');
$routeFastPathEnd = strpos($routeResolution, "\n    } else {");
$routeFastPath = $routeFastPathEnd !== false ? substr($routeResolution, 0, $routeFastPathEnd) : '';
$assert(str_contains($routeResolution, 'locale-route-map.html')
    && str_contains($routeFastPath, '$routeMap[\'routes\'][$locale]')
    && !str_contains($routeFastPath, 'cms_db($config)'),
    'normal public page/article routing resolves its content type from the local manifest without an extra SQL lookup');
$assert(str_contains($routeResolution, 'cms_db($config)')
    && str_contains($routeResolution, 'if ($routeMapExists)'),
    'legacy installations retain a database fallback only until the route manifest is generated');
$assert(str_contains($routeResolution, "if (\$mappedType === null)")
    && str_contains($routeResolution, "http_response_code(404)")
    && str_contains($routeResolution, 'must never fall through to a stale HTML file'),
    'a missing slug in an existing route manifest returns 404 instead of serving stale unpublished HTML');

$assert(!str_contains($service, 'mod_multilingual_translation_jobs')
    && !str_contains($service, 'mod_multilingual_segment_memory')
    && !str_contains($service, 'cms_multilingual_site_seo_ready'),
    'static HTML generation is independent from legacy order, segment memory and SEO readiness');
$assert(!str_contains($module, 'CREATE TABLE IF NOT EXISTS mod_multilingual_translation_jobs')
    && str_contains($module, 'DROP TABLE mod_multilingual_translation_jobs')
    && str_contains($module, 'DROP TABLE mod_multilingual_segment_memory'),
    'module upgrade removes both retired JSON/provider storage tables');
$assert(str_contains($service, 'function cms_multilingual_assert_target_html_localized(')
    && str_contains($service, 'function cms_multilingual_html_protected_signature('),
    'direct destination HTML receives language, numeric, technical-token and markup validation');

$assert(!str_contains($settings, '$translationContentCounts')
    && !str_contains($settings, 'mod_multilingual_translation_notices')
    && !str_contains($settings, 'language-translation-summary')
    && !str_contains($settings, 'language-drafts-panel'),
    'the language settings no longer run or display the retired translation summary and review counters');

$assert(str_contains($service, "in_array(\$contentType, ['page', 'article'], true)")
    && str_contains($service, "'translations', \$locale, \$contentType")
    && str_contains($service, "\$locale . '/' . \$contentType . '/' . \$filename"),
    'private section draft storage is partitioned by the actual page or article content type');
$assert(str_contains($service, "in_array((string) (\$sourceRow['content_type'] ?? ''), ['page', 'article'], true)")
    && str_contains($service, 'cms_multilingual_build_section_translation_draft('),
    'the multilingual worker attempts section reconciliation for both published pages and articles');
$assert(str_contains($service, "in_array(\$artifact['type'], ['page', 'article'], true)")
    && str_contains($service, 'cms_multilingual_section_memory_capture_validated_page('),
    'validated translated article sections are captured into reusable approved translation memory');
$assert(str_contains($service, 'catch (DomainException | InvalidArgumentException $legacySectionError)')
    && str_contains($service, 'legacy content '),
    'legacy page/article HTML without stable section IDs safely stays on the full-HTML translation notice workflow');
$legacyFallbackPosition = strpos($service, 'catch (DomainException | InvalidArgumentException $legacySectionError)');
$legacyNoticePosition = strpos($service, 'Queue the full-HTML notice whether section draft generation');
$assert(is_int($legacyFallbackPosition) && is_int($legacyNoticePosition)
    && $legacyFallbackPosition < $legacyNoticePosition,
    'legacy pages and articles still enqueue their full-HTML notice after section draft fallback');
$assert(!str_contains($settings, "language-translation-summary")
    && !str_contains($settings, '$translationContentCounts')
    && !str_contains($settings, 'language-drafts-panel')
    && str_contains($draftEndpoint, "in_array(\$contentType, ['page', 'article'], true)")
    && str_contains($draftEndpoint, "\$locale . '/' . \$contentType . '/' . \$sourceId . '.html'"),
    'language settings stay minimal while the protected GET/HEAD download endpoint supports article and page private drafts');

$archivePruneStart = strpos($service, 'function cms_multilingual_archive_prune_pages(');
$archiveCategoryPruneStart = strpos($service, 'function cms_multilingual_archive_prune_categories(');
$archiveBuilderStart = strpos($service, 'function cms_multilingual_build_archive(');
$archivePruneBody = $archivePruneStart !== false && $archiveCategoryPruneStart !== false
    ? substr($service, $archivePruneStart, $archiveCategoryPruneStart - $archivePruneStart) : '';
$archiveCategoryPruneBody = $archiveCategoryPruneStart !== false && $archiveBuilderStart !== false
    ? substr($service, $archiveCategoryPruneStart, $archiveBuilderStart - $archiveCategoryPruneStart) : '';
$assert(str_contains($archivePruneBody, 'حذف صفحه قدیمی آرشیو ناموفق بود')
    && str_contains($archivePruneBody, 'مسیر صفحه قدیمی آرشیو شامل symlink است')
    && str_contains($archivePruneBody, 'scandir($pageRoot)')
    && str_contains($archiveCategoryPruneBody, 'حذف آرشیو دسته‌بندی قدیمی ناموفق بود')
    && str_contains($archiveCategoryPruneBody, 'مسیر دسته‌بندی قدیمی شامل symlink است')
    && str_contains($archiveCategoryPruneBody, 'scandir($categoryRoot)'),
    'archive pruning failures and unsafe paths abort the build so the retry queue cannot mark stale archives complete');

fwrite(STDOUT, 'Multilingual static HTML integration checks passed (' . $assertions . " assertions).\\n");
