<?php
declare(strict_types=1);

$moduleRoot = dirname(__DIR__);
$siteRoot = dirname(__DIR__, 3);
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Multilingual direct-HTML contract failed: ' . $message);
    }
};

$manifest = json_decode((string) file_get_contents($moduleRoot . '/module.json'), true, 64, JSON_THROW_ON_ERROR);
$moduleSource = (string) file_get_contents($moduleRoot . '/module.php');
$serviceSource = (string) file_get_contents($moduleRoot . '/translation_service.php');
$settingsSource = (string) file_get_contents($siteRoot . '/admin/settings.php');
$staticSource = (string) file_get_contents($siteRoot . '/static.php');
$workerSource = (string) file_get_contents($siteRoot . '/bin/multilingual-worker.php');
$githubPanelSource = (string) file_get_contents($siteRoot . '/admin/github.php');
$githubConnectionSource = (string) file_get_contents($siteRoot . '/app/github.php');
$typographySource = (string) file_get_contents($siteRoot . '/assets/typography.css');
$publicCssSource = (string) file_get_contents($siteRoot . '/assets/public.css');
$adminCssSource = (string) file_get_contents($siteRoot . '/admin/assets/admin-common.css');
$siteCssSource = (string) file_get_contents($siteRoot . '/assets/site.css');
$styleCssSource = (string) file_get_contents($siteRoot . '/assets/style.css');
$portraitCssSource = (string) file_get_contents(dirname($siteRoot) . '/theme/portrait-slider.css');
$rootHtaccess = (string) file_get_contents($siteRoot . '/.htaccess');
$publishedHtaccess = (string) file_get_contents($siteRoot . '/published/.htaccess');
$gitignore = (string) file_get_contents(dirname($siteRoot) . '/.gitignore');

$assert(($manifest['slug'] ?? '') === 'multilingual' && ($manifest['entry'] ?? '') === 'module.php',
    'module identity and entry point remain stable');
$assert(($manifest['version'] ?? '') === '1.18.120', 'shared navigation labels are registered in the multilingual module version');
$literalSharedKeys = [];
preg_match_all('/cms_multilingual_shared_value\\(\\$pdo,\\s*\\$locale,\\s*\'([^\']+)\'/', $serviceSource, $sharedKeyMatches);
foreach (array_unique($sharedKeyMatches[1] ?? []) as $sharedKey) {
    $registered = in_array($sharedKey, $manifest['shared_strings'] ?? [], true);
    foreach (($manifest['shared_components'] ?? []) as $patterns) {
        foreach ($patterns as $pattern) {
            if (str_ends_with($pattern, '*') ? str_starts_with($sharedKey, substr($pattern, 0, -1)) : $sharedKey === $pattern) {
                $registered = true;
                break 2;
            }
        }
    }
    $assert($registered, 'every literal shared UI key used by the renderer is translatable: ' . $sharedKey);
}
$assert(str_contains($githubPanelSource, 'مسیر انتشار مقصد:')
    && str_contains($githubPanelSource, 'فایل HTML مقصد برای ترجمه:')
    && str_contains($githubPanelSource, 'اثر انگشت منبع:')
    && str_contains($githubPanelSource, 'نام فنی و مقدار دقیق درج‌شده در سفارش'),
    'the consolidated translation prompt distinguishes final publish paths from editable draft paths and uses per-page source fingerprints');
$assert(str_contains($settingsSource, 'cms_multilingual_sync_source_tree_to_enabled_locales($pdo);')
    && str_contains($settingsSource, '$mirrorSyncFailed')
    && substr_count($settingsSource, "cms_security_audit_log('multilingual_target_languages_updated'") === 1
    && str_contains($settingsSource, 'cms_multilingual_seed_supported_languages($pdo);')
    && strpos($settingsSource, 'cms_multilingual_seed_supported_languages($pdo);') < strpos($settingsSource, '$currentByLocale = []'),
    'saving language settings refreshes mirrored HTML, restores missing catalog rows before reading checkbox state and audits once');
$assert(str_contains($styleCssSource, '.hem2-language-option { display: flex; flex-direction: row; direction: inherit;')
    && str_contains($styleCssSource, 'html[dir="ltr"] .hem2-language-option::after')
    && str_contains($staticSource, "'ru' => [")
    && str_contains($staticSource, "'fr-FR' => [")
    && str_contains($staticSource, "'tr-TR' => [")
    && str_contains($staticSource, "'zh-CN' => [")
    && str_contains($staticSource, '$enabledSwitcherLocales')
    && str_contains($staticSource, '$normalizeSwitcherLocale')
    && str_contains($staticSource, '$normalizeSwitcherLocale($targetLocale) === $currentSwitcherLocale')
    && str_contains($staticSource, 'locale-page-map.html')
    && str_contains($staticSource, '$candidateRoutes[$locale] ?? null) === $currentLocaleRelative')
    && str_contains($staticSource, 'if ($resolvedSelectedHomepage)')
    && str_contains($staticSource, '$resolveLocalePageHref($targetLocale, $prefix)')
    && str_contains($staticSource, 'Existing builder links may still point to a locale homepage')
    && str_contains($staticSource, '$resolveLocalePageHref($targetLocale, $targetPrefix)')
    && str_contains($staticSource, '$resolveFallbackHref($targetLocale, \'/\' . $prefix . \'/\')')
    && str_contains($staticSource, '$normalizeFallbackLocale($targetLocale) === $currentFallbackLocale')
    && str_contains($staticSource, '$languageLabels[$locale][$languageTag]'),
    'language switcher filters disabled locales, hides legacy aliases and localizes every configured language name');


$updateStart = strpos($moduleSource, "'update' => static function (array \$context): void {");
$updateEnd = $updateStart === false ? false : strpos($moduleSource, "'routes' => []", $updateStart);
$updateLifecycle = $updateStart !== false && $updateEnd !== false
    ? substr($moduleSource, $updateStart, $updateEnd - $updateStart) : '';
$assert($updateLifecycle !== ''
    && str_contains($updateLifecycle, "SELECT public_id FROM content_items")
    && str_contains($updateLifecycle, 'cms_multilingual_build_source_entry($pdo, $publishedSourceId, false)')
    && str_contains($updateLifecycle, 'cms_multilingual_build_source_archive($pdo)')
    && str_contains($updateLifecycle, 'cms_multilingual_build_shared_chrome($pdo, \'fa\', true)')
    && str_contains($updateLifecycle, 'cms_multilingual_sync_source_tree_to_enabled_locales($pdo)')
    && !str_contains($updateLifecycle, 'cms_multilingual_publish_translation_notices'),
    'module upgrade rebuilds existing published Persian HTML with SEO and featured-image metadata before mirroring, without creating translation notices');

foreach (['mod_multilingual_languages', 'mod_multilingual_entries', 'mod_multilingual_shared',
    'mod_multilingual_build_queue', 'mod_multilingual_source_outputs', 'mod_multilingual_migrations', 'mod_multilingual_translation_notices', 'mod_multilingual_section_memory'] as $table) {
    $assert(in_array($table, $manifest['tables'] ?? [], true), 'required published-HTML runtime table remains: ' . $table);
}
foreach (['mod_multilingual_translation_jobs', 'mod_multilingual_segment_memory'] as $table) {
    $assert(!in_array($table, $manifest['tables'] ?? [], true), 'legacy JSON/provider table is not registered: ' . $table);
}
foreach (['translation.export_package', 'translation.import_package', 'translation.export_shared',
    'translation.import_shared', 'translation.export_bundle', 'translation.import_bundle', 'translation.publish_entry'] as $service) {
    $assert(!in_array($service, $manifest['services'] ?? [], true), 'legacy package/publish service is absent: ' . $service);
}
$entriesDdlStart = strpos($moduleSource, 'CREATE TABLE IF NOT EXISTS mod_multilingual_entries');
$entriesDdlEnd = $entriesDdlStart === false ? false : strpos($moduleSource, 'CREATE TABLE IF NOT EXISTS mod_multilingual_shared', $entriesDdlStart + 10);
$entriesDdl = $entriesDdlStart === false ? '' : substr($moduleSource, $entriesDdlStart, $entriesDdlEnd === false ? null : $entriesDdlEnd - $entriesDdlStart);
$assert($entriesDdl !== ''
    && !str_contains($entriesDdl, 'pending_title')
    && !str_contains($entriesDdl, 'pending_seo_title')
    && !str_contains($entriesDdl, 'pending_source_hash'),
    'new multilingual installs do not create retired translation staging columns');
$staleMigrationStart = strpos($moduleSource, '// One-time migration: source_meta_hash now includes the translatable article excerpt.');
$staleMigrationEnd = $staleMigrationStart === false ? false : strpos($moduleSource, 'cms_multilingual_queue_all_switcher_rebuilds', $staleMigrationStart + 10);
$staleMigration = $staleMigrationStart === false ? '' : substr($moduleSource, $staleMigrationStart, $staleMigrationEnd === false ? null : $staleMigrationEnd - $staleMigrationStart);
$assert($staleMigration !== '' && !str_contains($staleMigration, 'seo_')
    && str_contains($staleMigration, 'COALESCE(c.title')
    && str_contains($staleMigration, 'COALESCE(c.slug')
    && str_contains($staleMigration, 'COALESCE(c.excerpt'),
    'upgrade translation freshness migration ignores SEO metadata and tracks page title, slug and article excerpt');
$assert(!str_contains($moduleSource, 'reset-ar-en-generated-html-v1')
    && !str_contains($moduleSource, "WHERE html_path LIKE 'published/ar/%' OR html_path LIKE 'published/en/%'")
    && !str_contains($moduleSource, "SET status = 'draft', html_hash = NULL"),
    'module upgrades never bulk-delete published Arabic/English HTML, GitHub artifact records or publication state');
$assert(!str_contains($moduleSource, 'CREATE TABLE IF NOT EXISTS mod_multilingual_translation_jobs')
    && str_contains($moduleSource, 'DROP TABLE mod_multilingual_translation_jobs')
    && str_contains($moduleSource, 'DROP TABLE mod_multilingual_segment_memory'),
    'upgrade removes the retired provider queue and fresh installs do not recreate it');
$assert(str_contains($serviceSource, 'function cms_multilingual_ensure_section_memory_table(PDO $pdo): void')
    && str_contains($serviceSource, 'mod_multilingual_section_memory_revision_unique')
    && str_contains($serviceSource, "ENUM('pending','approved','superseded')")
    && str_contains($moduleSource, 'cms_multilingual_ensure_section_memory_table($pdo)'),
    'new versioned section memory stores immutable locale-specific source revisions and is installed/upgraded without restoring the retired table');
$assert(!str_contains($serviceSource, 'mod_multilingual_translation_jobs')
    && !str_contains($serviceSource, 'kaveh-translation-bundle')
    && !str_contains($serviceSource, 'kaveh-translation-package')
    && !str_contains($serviceSource, 'function cms_multilingual_export_package(')
    && !str_contains($serviceSource, 'function cms_multilingual_import_bundle(')
    && !str_contains($serviceSource, 'function cms_multilingual_process_translation_jobs(')
    && !str_contains($serviceSource, 'function cms_multilingual_publish_entry(')
    && !str_contains($serviceSource, 'function cms_multilingual_publish_entry_unlocked(')
    && !str_contains($serviceSource, 'function cms_multilingual_rebuild_published_entry(')
    && !str_contains($serviceSource, 'cms_multilingual_with_publish_lock')
    && str_contains($serviceSource, 'cms_multilingual_with_build_lock'),
    'translation service contains no legacy JSON order, bundle, delivery or provider queue implementation');
$assert(!str_contains($serviceSource, 'cms_multilingual_content_seo_ready')
    && !str_contains($serviceSource, 'cms_multilingual_site_seo_ready'),
    'SEO readiness is not part of multilingual processing');
$assert(str_contains($serviceSource, 'SEO metadata is rendered only as page metadata')
    && !str_contains($serviceSource, 'SEO metadata is a prerequisite for translating')
    && str_contains($serviceSource, 'function cms_multilingual_publish_translation_notices(PDO $pdo, string $contentId, ?array $targetLocales = null): array'),
    'direct HTML translation has no SEO gate and exposes only the current notice queue inputs');
$assert(str_contains($serviceSource, 'function cms_multilingual_queue_missing_source_html(PDO $pdo): int')
    && str_contains($serviceSource, 'source-html-backfill')
    && str_contains($serviceSource, 'LEFT JOIN mod_multilingual_source_outputs'),
    'bounded source reconciliation finds missing or stale Persian static HTML');
$assert(str_contains($serviceSource, 'function cms_multilingual_save_language(PDO $pdo, array $input, bool $rebuildOutputs = true): void')
    && str_contains($serviceSource, 'if ($rebuildOutputs)')
    && str_contains($settingsSource, 'cms_multilingual_save_language($pdo, $input, true)')
    && str_contains($settingsSource, 'cms_multilingual_publish_translation_notices($pdo, $sourceId, [$locale])')
    && str_contains($settingsSource, "'zh-CN' =>")
    && str_contains($settingsSource, "'fr-FR' =>")
    && str_contains($settingsSource, "'ru' =>")
    && str_contains($settingsSource, "'tr-TR' =>")
    && str_contains($serviceSource, "'translation-requested'")
    && !str_contains($serviceSource, '($enabled === true && !in_array($locale, [\'ar\', \'en\'], true))')
    && !str_contains($settingsSource, 'cms_order_chatgpt_reconcile_published_content_events($pdo, true, 500)'),
    'enabling any target locale rebuilds route maps and backfills a notice, draft entry and build job for every published source');

$assert(str_contains($serviceSource, 'cms_multilingual_locale_is_valid_target($locale)')
    && str_contains($serviceSource, 'cms_multilingual_locale_direction($locale)')
    && str_contains($settingsSource, "'zh-CN' => ['native_name'")
    && str_contains($settingsSource, "'fr-FR' => ['native_name'")
    && str_contains($settingsSource, "'ru' => ['native_name'")
    && str_contains($settingsSource, "'tr-TR' => ['native_name'")
    && str_contains($settingsSource, 'foreach (cms_multilingual_languages($pdo) as $language)'),
    'all six configured locales use the same validated HTML and shared-chrome translation workflow');

$manualBuildPosition = strpos($githubPanelSource, 'cms_multilingual_process_queue($translationDb, 100)');
$manualSyncPosition = strpos($githubPanelSource, 'cms_multilingual_sync_published_html_to_github($translationDb, 500, \'send\')');
$assert(is_int($manualBuildPosition) && is_int($manualSyncPosition) && $manualBuildPosition < $manualSyncPosition,
    'manual GitHub Send builds pending private locale HTML before attempting to push translation files');

$assert(str_contains($githubPanelSource, 'entry.source_meta_hash <> SHA2')
    && str_contains($githubPanelSource, 'source.excerpt')
    && str_contains($githubPanelSource, 'entry.pending_body_html_path'),
    'translation review and Send reconciliation include metadata-only changes and existing pending HTML drafts');
$assert(str_contains($typographySource, 'font-family:DanaDigits;')
    && str_contains($typographySource, 'unicode-range:U+0030-0039')
    && str_contains($typographySource, 'html[dir="ltr"] body')
    && str_contains($publicCssSource, 'Every LTR public locale uses the Latin digit face for ASCII digits')
    && str_contains($publicCssSource, 'DanaDigits,DanaFaNum,Tahoma')
    && str_contains($adminCssSource, 'font-family:DanaFaNum,Tahoma,Arial,sans-serif')
    && !str_contains($adminCssSource, 'DanaLatin')
    && !str_contains($siteCssSource, 'DanaLatin')
    && !str_contains($portraitCssSource, ' Dana,sans-serif'),
    'admin and Persian pages use FaNum while original Dana glyphs are restricted to ASCII digits on English pages');
$assert(!str_contains($workerSource, 'cms_multilingual_sync_published_html_to_github')
    && !str_contains($workerSource, 'cms_github_workspace_request')
    && str_contains($workerSource, 'cms_multilingual_publish_translation_notices')
    && str_contains($workerSource, "WHERE status = 'published' AND content_type IN ('page', 'article')")
    && str_contains($workerSource, 'array_merge($noticeSourceIds, $allPublishedNoticeIds)')
    && str_contains($githubPanelSource, 'cms_multilingual_publish_queued_translation_notices'),
    'background worker backfills a notice for every published page/article while only explicit GitHub Send publishes notices');
$assert(str_contains($serviceSource, "string \$direction = 'both'")
    && str_contains($serviceSource, "if ((\$direction === 'send' && !\$isSource && empty(\$artifact['is_pending']))")
    && str_contains($serviceSource, 'Create source-derived translation HTML draft')
    && str_contains($serviceSource, 'cms_multilingual_prepare_translation_draft_html')
    && str_contains($serviceSource, '$knownPaths[$siteRemotePrefix . $path] = true;')
    && str_contains($serviceSource, 'isset($knownPaths[$trackedPath])')
    && str_contains($serviceSource, "if (\$direction !== 'receive')")
    && str_contains($githubPanelSource, "cms_multilingual_sync_published_html_to_github(\$translationDb, 500, 'send')")
    && str_contains($githubPanelSource, 'cms_multilingual_publish_translation_notices($translationDb, $sourceId, $locales)')
    && str_contains($githubPanelSource, 'cms_multilingual_publish_queued_translation_notices($translationDb, 500)')
    && str_contains($githubPanelSource, "cms_multilingual_sync_published_html_to_github(\$translationDb, 500, 'receive')")
    && strpos($githubPanelSource, 'catch (Throwable $languageHtmlReceiveError)') < strpos($githubPanelSource, 'cms_multilingual_receive_shared_translation_deliveries($translationDb, 100)')
    && str_contains($githubPanelSource, 'cms_multilingual_receive_shared_translation_deliveries($translationDb, 100)')
    && str_contains($githubPanelSource, 'ترجمه‌های مشترک مستقل از این خطا بررسی می‌شوند')
    && str_contains($githubPanelSource, '($sharedDeliverySync[\'unchanged\'] ?? 0) > 0')
    && str_contains($serviceSource, 'function cms_multilingual_receive_shared_translation_deliveries'),
    'GitHub Send uploads source HTML and notices while Receive pulls page HTML and validates shared JSON deliveries');
$assert(str_contains($githubPanelSource, '<span>ترجمه محتوا</span>')
    && !str_contains($githubPanelSource, 'صف ترجمه زبان‌ها')
    && str_contains($githubPanelSource, "'multilingual-' . \$locale")
    && str_contains($githubPanelSource, 'سفارش ترجمه')
    && str_contains($githubPanelSource, 'نیازمند ترجمه: <?= $languageUnsentCount ?>')
    && str_contains($githubPanelSource, 'سفارش ارسال‌شده: <?= $languageSentCount ?>')
     && str_contains($githubPanelSource, 'اجزای مشترک معوق')
    && str_contains($githubPanelSource, 'اولویت مطلق')
    && str_contains($githubPanelSource, 'در مقالات آزادی بیشتری')
    && str_contains($githubPanelSource, 'viewport یکسان')
    && str_contains($githubPanelSource, 'مرحله 1 از 20')
    && str_contains($githubPanelSource, 'سرعت را فدای کیفیت نکن')
    && str_contains($githubPanelSource, 'alt تصاویر')
    && str_contains($githubPanelSource, 'data-translation-excerpt')
    && str_contains($githubPanelSource, 'CMS از آن برای ثبت چکیده ترجمه‌شده استفاده می‌کند')
    && str_contains($githubPanelSource, 'کدهای لاتین فنی مانند PE، LDPE، LLDPE و HDPE را با فاصله')
    && str_contains($githubPanelSource, 'عبارت اشتباه «وطن گستر»')
    && str_contains($githubPanelSource, 'گروه شرکت وطن گسترده ایرانیان پارسیان')
    && str_contains($githubPanelSource, 'docs-brand')
    && str_contains($githubPanelSource, 'HTML فارسی فعلی همان صفحه مرجع محتوایی ترجمه است')
    && str_contains($githubPanelSource, 'آرشیو صفحه دیگری (مثلاً home) را جایگزین نکن')
    && str_contains($githubPanelSource, 'جزئیات کامل وضعیت')
    && str_contains($githubPanelSource, "'unsent'")
    && str_contains($githubPanelSource, 'AS notice_status')
    && str_contains($githubPanelSource, '$canPublishOtherOrders = $canPublishOrders;')
    && str_contains($githubPanelSource, 'Do not reconcile SEO or contact GitHub on GET'),
    'GitHub dashboard groups page and shared translation work into one order per locale and separates translation sending from other orders');
$translationSendStart = strpos($githubPanelSource, "if (\$action === 'publish_translation_notices')");
$translationSendEnd = is_int($translationSendStart)
    ? strpos($githubPanelSource, "} elseif (\$action === 'publish_queued_orders')", $translationSendStart) : false;
$translationSendSource = is_int($translationSendStart) && is_int($translationSendEnd)
    ? substr($githubPanelSource, $translationSendStart, $translationSendEnd - $translationSendStart) : '';
$assert($translationSendSource !== ''
    && strpos($translationSendSource, 'cms_multilingual_publish_translation_notices($translationDb, $sourceId, $locales)') < strpos($translationSendSource, 'cms_multilingual_process_queue($translationDb, 100)')
    && strpos($translationSendSource, 'cms_multilingual_process_queue($translationDb, 100)') < strpos($translationSendSource, 'cms_multilingual_sync_published_html_to_github($translationDb, 500, \'send\')')
    && strpos($translationSendSource, 'cms_multilingual_sync_published_html_to_github($translationDb, 500, \'send\')') < strpos($translationSendSource, 'cms_multilingual_publish_queued_translation_notices($translationDb, 500)')
    && str_contains($translationSendSource, 'cms_multilingual_publish_queued_translation_notices($translationDb, 500)')
    && !str_contains($translationSendSource, 'cms_order_chatgpt_process_auto_events')
    && !str_contains($translationSendSource, 'cms_order_chatgpt_publish_queued')
    && !str_contains($translationSendSource, 'google_reports')
    && !str_contains($translationSendSource, 'content_studio')
    && str_contains($githubPanelSource, 'name="action" value="publish_translation_notices"')
    && str_contains($githubPanelSource, 'ارسال فقط ترجمه‌ها'),
    'translation-only send prepares and publishes multilingual notices without running SEO or other module order pipelines');
$assert(substr_count($githubPanelSource, "entry.status IN ('draft','review')") >= 2
    && !str_contains($githubPanelSource, "entry.status = 'draft'"),
    'translation prompt listing and translation-only send path include returned review-state pages');
$assert(str_contains($githubConnectionSource, '$config = cms_github_config_read();')
    && str_contains($githubConnectionSource, "\$config['repository']")
    && str_contains($githubConnectionSource, 'repository_verified_at')
    && str_contains($githubConnectionSource, '$siteRootFile')
    && str_contains($githubConnectionSource, '/app/github.php?ref=')
    && !str_contains($githubConnectionSource, "if (\$repository !== 'akampackwp-ops/site' || \$branch !== 'main')")
    && str_contains($settingsSource, 'name="github_repository"')
    && str_contains($settingsSource, 'name="github_branch"')
    && str_contains($settingsSource, '$githubSiteFolderName')
    && str_contains($githubPanelSource, "'مخزن: ' . \$repositorySettings['repository']")
    && str_contains($githubPanelSource, "'شاخه: ' . \$repositorySettings['branch']")
    && str_contains($githubPanelSource, '$siteRepositoryFolder')
    && str_contains($githubPanelSource, "str_replace('akampack/', \$siteRepositoryPrefix, \$line)"),
    'GitHub repository and branch are configurable, verified and reused dynamically in generated prompts');
$assert(str_contains($serviceSource, 'function cms_multilingual_build_source_entry(PDO $pdo, string $sourceId, bool $syncLocales = true): bool')
    && str_contains($serviceSource, "'fa'")
    && str_contains($serviceSource, 'cms_multilingual_store_source_output(')
    && str_contains($serviceSource, 'data-cms-source-id')
    && str_contains($serviceSource, 'function cms_multilingual_html_source_identity')
    && str_contains($serviceSource, '$identityPaths[$identity]')
    && str_contains($serviceSource, 'blog/, articles/ and _shared/ keep'),
    'Persian and translated HTML share a stable source identity while shared directory names remain unchanged');
$assert(str_contains($serviceSource, 'published/fa/')
    && str_contains($serviceSource, "cms_multilingual_content_html_path('fa'")
    && str_contains($serviceSource, "if (\$item['content_type'] === 'article') \$sourceSegments[] = 'article';"),
    'Persian page and article output paths use the canonical public static tree');
$assert(str_contains($serviceSource, "if (\$contentType === 'article') \$path .= 'article/';"),
    'multilingual public URLs keep translated articles under /{locale}/article/ while pages remain at the locale root');
$homeLocaleMap = json_decode((string) file_get_contents($siteRoot . '/published/locale-home-map.html'), true, 32, JSON_THROW_ON_ERROR);
$assert(($homeLocaleMap['locales']['fa'] ?? '') === 'آکام-پک'
    && !array_key_exists('fa-IR', $homeLocaleMap['locales'] ?? [])
    && !array_key_exists('ar', $homeLocaleMap['locales'] ?? [])
    && !array_key_exists('en', $homeLocaleMap['locales'] ?? []),
    'published homepage routing advertises only the available Persian homepage until target HTML is translated and published');
 $assert(str_contains($moduleSource, "locale = 'fa-IR'")
    && str_contains($moduleSource, "locale = 'fa'")
    && str_contains($moduleSource, "published/fa-IR/")
    && str_contains($moduleSource, "published/fa/"),
    'module upgrade migrates the legacy Persian locale and stored HTML paths without deleting source data');
 $assert(str_contains($moduleSource, 'Preflight every locale-bearing table')
    && str_contains($moduleSource, "WHERE `locale` = 'fa'")
    && str_contains($moduleSource, '$pdo->beginTransaction()')
    && str_contains($moduleSource, '$pdo->rollBack()')
    && str_contains($moduleSource, 'سوابق GitHub برای مسیرهای فارسی قدیمی و جدید'),
    'fa-IR migration checks locale/path collisions before filesystem changes and applies database updates transactionally');
 $assert(!str_contains($moduleSource, 'reset-ar-en-generated-html-v1')
    && !str_contains($moduleSource, "SET status = 'draft', html_hash = NULL")
    && !str_contains($moduleSource, "WHERE html_path LIKE 'published/ar/%' OR html_path LIKE 'published/en/%'"),
    'module upgrades preserve all existing Arabic/English target HTML and published translation records');
$assert(!str_contains($moduleSource, "slug = 'أكام-باك'")
    && !str_contains($moduleSource, "slug = 'akam-pack'")
    && !str_contains($moduleSource, "published/ar/page/akam-pack"),
    'the shared multilingual module contains no site-specific brand or page-slug migration');
$assert(str_contains($serviceSource, 'function cms_multilingual_queue_source_changes(PDO $pdo')
    && str_contains($serviceSource, 'source-equivalent-changed'),
    'source edits enqueue HTML rebuilds for the Persian source and existing published locale pages');
$sourceChangeStart = strpos($serviceSource, 'function cms_multilingual_queue_source_changes(PDO $pdo');
$sourceChangeEnd = $sourceChangeStart === false ? false : strpos($serviceSource, "\nfunction ", $sourceChangeStart + 10);
$sourceChangeCode = $sourceChangeStart === false ? '' : substr($serviceSource, $sourceChangeStart, $sourceChangeEnd === false ? null : $sourceChangeEnd - $sourceChangeStart);
$assert(!str_contains($sourceChangeCode, 'seo_') && !str_contains($sourceChangeCode, 'site_seo_ready'),
    'source-change scheduling has no SEO dependency');
$noticeStart = strpos($serviceSource, 'function cms_multilingual_publish_translation_notices(');
$noticeEnd = $noticeStart === false ? false : strpos($serviceSource, "\nfunction ", $noticeStart + 10);
$noticeSource = $noticeStart === false ? '' : substr($serviceSource, $noticeStart, $noticeEnd === false ? null : $noticeEnd - $noticeStart);
$assert($noticeSource !== ''
    && str_contains($noticeSource, 'translation-notices/')
    && str_contains($noticeSource, 'akampack-source-fingerprint')
    && str_contains($noticeSource, 'Track only translation-relevant source content')
    && !str_contains($noticeSource, 'seo_')
    && !str_contains($noticeSource, 'عنوان سئو برای ترجمه')
    && !str_contains($noticeSource, 'کلیدواژه سئو برای ترجمه')
    && !str_contains($noticeSource, 'توضیحات سئو برای ترجمه')
    && str_contains($noticeSource, 'ابتدا کل سکشن متناظر در HTML مقصد را یک‌جا و به‌طور کامل')
    && str_contains($noticeSource, 'patch کردن چند تگ')
    && str_contains($noticeSource, 'پیش از ترجمه انجام شود')
    && str_contains($noticeSource, 'data-*')
    && str_contains($noticeSource, 'سکشن‌های بدون تغییر را دست‌نخورده نگه دار')
    && str_contains($noticeSource, 'docs-brand')
    && !str_contains($noticeSource, 'گروه شرکت وطن گسترده ایرانیان پارسیان')
    && !str_contains($noticeSource, 'آکام‌پک')
    && str_contains($noticeSource, 'کدهای فنی PE، LDPE، LLDPE و HDPE')
    && str_contains($noticeSource, 'INSERT INTO mod_multilingual_translation_notices')
    && !str_contains($noticeSource, 'cms_github_workspace_request'),
    'published content queues a plain-text complete-section translation notice locally without SEO dependencies or GitHub side effects');

$assert(str_contains($githubPanelSource, 'grid-template-columns:repeat(4,minmax(0,1fr))')
    && str_contains($githubPanelSource, '<span>ترجمه محتوا</span>')
    && !str_contains($githubPanelSource, 'github-card-wide" aria-labelledby="github-language-reviews-title"')
    && !str_contains($githubPanelSource, 'صف ترجمه زبان‌ها')
    && str_contains($githubPanelSource, 'سفارش ترجمه')
    && str_contains($githubPanelSource, 'cms-translated-slug')
    && str_contains($githubPanelSource, 'مسیر موقت کاری')
    && str_contains($githubPanelSource, 'زیر پوشه واقعی ریشه همین سایت')
    && str_contains($githubPanelSource, '$moduleSummaryIndex === 2')
    && str_contains($githubPanelSource, 'حفظ طول بصری متن فارسی')
    && str_contains($githubPanelSource, 'رقم لاتین 0 تا 9')
    && str_contains($githubPanelSource, '$languageReviewsByLocale as $locale'),
    'translation remains in the compact summary card and its pending items share the unified order list');
$assert(str_contains($githubPanelSource, 'دریافت سفارش‌ها')
    && str_contains($githubPanelSource, 'ارسال سفارش‌ها')
    && !str_contains($githubPanelSource, 'دریافت سایر سفارش‌ها')
    && !str_contains($githubPanelSource, 'ارسال سایر سفارش‌ها'),
    'GitHub uses one shared receive action and one shared send action for translations and other modules');
$queueStart = strpos($serviceSource, 'function cms_multilingual_process_queue_unlocked(');
$queueEnd = $queueStart === false ? false : strpos($serviceSource, "\nfunction ", $queueStart + 10);
$queueSource = $queueStart === false ? '' : substr($serviceSource, $queueStart, $queueEnd === false ? null : $queueEnd - $queueStart);
$assert($queueSource !== '' && str_contains($queueSource, '$noticeSourceIds[] = (string) $job[\'target_key\']'),
    'successful Persian source builds are collected for deferred translation notice publication');
$assert(str_contains($queueSource, '\'notice_source_ids\' => array_values(array_unique($noticeSourceIds))')
    && str_contains($queueSource, 'if ($entryTransaction) $pdo->commit();'),
    'the queue result returns deduplicated source IDs only after its build transaction commits');
$assert(str_contains($workerSource, 'cms_multilingual_publish_translation_notices(')
    && str_contains($workerSource, 'translation-notice-retry')
    && !str_contains($workerSource, 'cms_multilingual_sync_published_html_to_github')
    && !str_contains($workerSource, 'cms_github_workspace_request'),
    'the background worker builds local HTML and queues notices without making GitHub API calls');
$assert(str_contains($noticeSource, 'mod_multilingual_source_outputs')
    && str_contains($noticeSource, 'SELECT source_hash, html_hash')
    && str_contains($noticeSource, 'hash_equals($sourceHash, (string) ($sourceOutput[\'source_hash\'] ?? \'\'))')
    && str_contains($noticeSource, 'hash_file(\'sha256\', $sourceFile)')
    && str_contains($noticeSource, 'if (!$sourceOutputValid)')
    && str_contains($noticeSource, 'ارسال سفارش ترجمه متوقف شد')
    && !str_contains($noticeSource, 'cms_multilingual_build_source_entry'),
    'a local notice is queued only after verifying the current Persian HTML and recorded output hash, without rebuilding or replacing source HTML');
$assert(str_contains($queueSource, 'if (($sourceRow[\'status\'] ?? \'\') !== \'published\')')
    && str_contains($queueSource, 'cms_multilingual_purge_deleted_source($pdo'),
    'unpublishing a source purges Persian and destination HTML instead of generating translation notices');
$publicHtmlReadinessStart = strpos($serviceSource, 'function cms_multilingual_locale_public_html_is_complete(PDO $pdo, string $locale): bool');
$publicHtmlReadinessEnd = $publicHtmlReadinessStart === false ? false : strpos($serviceSource, "\nfunction ", $publicHtmlReadinessStart + 10);
$publicHtmlReadiness = $publicHtmlReadinessStart === false ? '' : substr(
    $serviceSource,
    $publicHtmlReadinessStart,
    $publicHtmlReadinessEnd === false ? null : $publicHtmlReadinessEnd - $publicHtmlReadinessStart
);
$assert($publicHtmlReadiness !== ''
    && str_contains($publicHtmlReadiness, 'e.html_hash')
    && str_contains($publicHtmlReadiness, 'hash_file(\'sha256\', $realFile)')
    && str_contains($publicHtmlReadiness, 'hash_equals($storedHtmlHash, $publishedHtmlHash)'),
    'a locale cannot remain publicly ready when its published HTML differs from the exact stored approval hash');

$assert(str_contains($serviceSource, 'cms_multilingual_assert_html_translation_structure(')
    && str_contains($serviceSource, 'equivalence_verified = IF(:current_source = 1, 1, equivalence_verified)'),
    'only a structurally validated HTML response for the exact source fingerprint is promoted to a verified locale page');
$sharedChromeStart = strpos($serviceSource, 'function cms_multilingual_build_shared_chrome(');
$sharedChromeEnd = $sharedChromeStart === false ? false : strpos($serviceSource, "\nfunction ", $sharedChromeStart + 10);
$sharedChromeSource = $sharedChromeStart === false ? '' : substr($serviceSource, $sharedChromeStart, $sharedChromeEnd === false ? null : $sharedChromeEnd - $sharedChromeStart);
$assert(str_contains($sharedChromeSource, 'is_file($cachedFile)')
    && str_contains($sharedChromeSource, 'unset($built[$locale])'),
    'shared chrome cache is invalidated when locale disable/unpublish cleanup removes its HTML files');
$assert(str_contains($workerSource, 'cms_multilingual_queue_missing_source_html($pdo)')
    && strpos($workerSource, 'cms_multilingual_queue_missing_source_html($pdo)') < strpos($workerSource, '$buildService($pdo, $limit)'),
    'worker reconciles Persian HTML before processing the durable static-output queue');
$staticSource = (string) file_get_contents($siteRoot . '/static.php');
$assert(str_contains($staticSource, '$sharedDirectory')
    && str_contains($staticSource, 'str_replace([$headerMarker, $footerMarker], [$sharedHeader, $sharedFooter], $html)')
    && str_contains($staticSource, "'Cache-Control: public, max-age=0, must-revalidate'")
    && str_contains($staticSource, "'Cache-Control: private, no-store, max-age=0, must-revalidate'")
    && !str_contains($staticSource, 'if (!$sharedAlreadyInlined)'),
    'the PHP fallback composes the latest locale fragments for old and newly generated cached HTML on every request');
$assert(str_contains($rootHtaccess, 'RewriteRule ^$ static.php?locale=fa&type=home')
    && str_contains($rootHtaccess, 'static.php?locale=fa&type=page')
    && str_contains($rootHtaccess, 'Public HTML routes go through static.php'),
    'public routing uses the shared-fragment composer without exposing internal cache paths');
$assert(str_contains($publishedHtaccess, 'Cache-Control "public, max-age=300')
    && str_contains($publishedHtaccess, 'Cache-Control "no-store"'),
    'published HTML is cacheable while PHP fallback and error responses are not stored');
$assert(!preg_match('~(?:^|\\n)/akampack/published/?$~m', $gitignore),
    'published HTML output is not globally excluded from Git');
foreach (['translation-order.php', 'translation-export.php', 'translation-import.php',
    'translation-shared-export.php', 'translation-shared-import.php', 'translation-publish.php'] as $endpoint) {
    $path = $siteRoot . '/admin/' . $endpoint;
    $body = is_file($path) ? (string) file_get_contents($path) : '';
    $assert($body !== '' && str_contains($body, '410') && (str_contains($body, 'JSON ترجمه') || str_contains($body, 'HTML مستقیم') || str_contains($body, 'HTML منتشرشده')),
        'legacy admin endpoint is permanently retired: ' . $endpoint);
}
$assert(!str_contains($moduleSource, "'translation.publish_entry' =>")
    && !str_contains($moduleSource, 'translation.export_bundle')
    && !str_contains($moduleSource, 'translation.import_bundle'),
    'module registry exposes no legacy translation publisher or bundle service');

fwrite(STDOUT, 'Multilingual direct-HTML contract tests passed (' . $assertions . " assertions).\\n");
