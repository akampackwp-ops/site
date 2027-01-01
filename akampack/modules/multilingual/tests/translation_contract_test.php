<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/translation_service.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('Multilingual HTML validation contract failed: ' . $message);
};
$assert(cms_multilingual_locale_is_valid_target('ru-RU')
    && cms_multilingual_locale_is_valid_target('zh-CN')
    && cms_multilingual_locale_is_valid_target('fr-FR')
    && !cms_multilingual_locale_is_valid_target('fa'),
    'configured non-source locales are accepted by the shared HTML translation pipeline');
$assert(cms_multilingual_locale_direction('ar') === 'rtl'
    && cms_multilingual_locale_direction('ru') === 'ltr'
    && cms_multilingual_locale_direction('ru-RU') === 'ltr'
    && cms_multilingual_locale_direction('fr-FR') === 'ltr'
    && cms_multilingual_locale_direction('tr-TR') === 'ltr'
    && cms_multilingual_locale_direction('zh-CN') === 'ltr'
    && cms_multilingual_locale_direction('fa') === 'rtl',
    'target HTML direction is selected from the canonical locale language subtag');
$assert(cms_multilingual_language_display_name('tr-TR', 'ru', 'Русский') === 'Rusça'
    && cms_multilingual_language_display_name('zh-CN', 'ru', 'Русский') === '俄语',
    'shared language labels are localized for Turkish and Chinese target pages');

$sharedReviewSource = ['key' => 'nav:primary_label', 'source' => 'ناوبری اصلی'];
$sharedReviewHash = hash('sha256', $sharedReviewSource['source']);
$missingSharedReview = cms_multilingual_shared_translation_review_from_rows([$sharedReviewSource], [], 'en');
$assert(count($missingSharedReview) === 1
    && ($missingSharedReview[0]['reason'] ?? '') === 'missing'
    && ($missingSharedReview[0]['source_hash'] ?? '') === $sharedReviewHash,
    'shared translation review exposes missing registered UI strings with their exact source hash');
$validSharedRow = [[
    'component_key' => 'nav:primary_label',
    'source_hash' => $sharedReviewHash,
    'translation' => 'Primary navigation',
    'status' => 'approved',
]];
$assert(cms_multilingual_shared_translation_review_from_rows([$sharedReviewSource], $validSharedRow, 'en') === [],
    'a current approved shared translation is not counted as pending');
$staleSharedRow = $validSharedRow;
$staleSharedRow[0]['source_hash'] = str_repeat('0', 64);
$staleSharedReview = cms_multilingual_shared_translation_review_from_rows([$sharedReviewSource], $staleSharedRow, 'en');
$assert(count($staleSharedReview) === 1 && ($staleSharedReview[0]['reason'] ?? '') === 'source-changed',
    'shared translation review reopens a translation when its Persian source changes');
$nonLatinSharedRow = $validSharedRow;
$nonLatinSharedRow[0]['translation'] = 'Primary navigation ۲';
$nonLatinSharedReview = cms_multilingual_shared_translation_review_from_rows([$sharedReviewSource], $nonLatinSharedRow, 'en');
$assert(count($nonLatinSharedReview) === 1 && ($nonLatinSharedReview[0]['reason'] ?? '') === 'invalid-language-or-digits',
    'shared translations with non-ASCII digits are rejected before publication');

$localizedSharedLinks = cms_multilingual_localize_shared_html_links(
    '<a href="/#products">Products</a><a href="/%D8%AA%D9%85%D8%A7%D8%B3-%D8%A8%D8%A7-%D9%85%D8%A7">Contact</a><a href="#top">Top</a><a href="https://example.com">External</a><a href="/media/brochure.pdf">PDF</a>',
    'en',
    '',
    'en'
);
$assert(str_contains($localizedSharedLinks, 'href="/en/#products"')
    && str_contains($localizedSharedLinks, 'href="/en/%D8%AA%D9%85%D8%A7%D8%B3-%D8%A8%D8%A7-%D9%85%D8%A7"')
    && str_contains($localizedSharedLinks, 'href="#top"')
    && str_contains($localizedSharedLinks, 'href="https://example.com"')
    && str_contains($localizedSharedLinks, 'href="/media/brochure.pdf"'),
    'shared chrome localizes internal page links while preserving anchors, external links and media URLs');

$quotedQuerySharedLink = cms_multilingual_localize_shared_html_links(
    '<a href="/contact/?q=&quot;onmouseover=&quot;alert(1)&amp;next=%27ok%27#section">Contact</a>',
    'en',
    '',
    'en'
);
$assert(str_contains($quotedQuerySharedLink, 'href="/en/contact/?q=&quot;onmouseover=&quot;alert(1)&amp;next=%27ok%27#section"')
    && !str_contains($quotedQuerySharedLink, 'href="/en/contact/?q="onmouseover="'),
    'localized shared links HTML-escape query and fragment suffixes before inserting them into href attributes');
$basePathSharedLink = cms_multilingual_localize_shared_html_links('<a href="/about-us/">About</a>', 'ar', '/akampack', 'ar');
$assert(str_contains($basePathSharedLink, 'href="/akampack/ar/about-us/"'),
    'shared chrome link localization preserves installations under a base path');

$assert(cms_multilingual_shared_translation_is_valid_for_source(
    $sharedReviewSource['source'],
    'Primary navigation',
    'en'
), 'a valid approved shared translation is protected from replacement');
$assert(!cms_multilingual_shared_translation_is_valid_for_source(
    $sharedReviewSource['source'],
    'Primary navigation ۲',
    'en'
), 'an approved shared translation with non-ASCII digits is repairable');
$assert(!cms_multilingual_shared_translation_is_valid_for_source(
    $sharedReviewSource['source'],
    $sharedReviewSource['source'],
    'en'
), 'an approved source-copy shared translation is repairable');


$service = (string) file_get_contents(dirname(__DIR__) . '/translation_service.php');
$sharedBatchStart = strpos($service, 'function cms_multilingual_shared_translation_approve_batch(');
$sharedBatchEnd = is_int($sharedBatchStart) ? strpos($service, "\nfunction ", $sharedBatchStart + 10) : false;
$sharedBatchSource = is_int($sharedBatchStart) && is_int($sharedBatchEnd)
    ? substr($service, $sharedBatchStart, $sharedBatchEnd - $sharedBatchStart) : '';
$assert($sharedBatchSource !== ''
    && str_contains($sharedBatchSource, 'cms_multilingual_shared_sources($pdo)')
    && str_contains($sharedBatchSource, 'cms_multilingual_shared_key_is_registered($key)')
    && str_contains($sharedBatchSource, 'cms_multilingual_assert_target_html_localized($translation, $locale)')
    && str_contains($sharedBatchSource, 'cms_multilingual_translation_preserves_protected_tokens($source, $translation, $locale)')
    && str_contains($sharedBatchSource, 'cms_multilingual_shared_translation_is_valid_for_source(')
    && str_contains($sharedBatchSource, 'ترجمهٔ تأییدشدهٔ این مؤلفه بدون تغییر منبع قابل جایگزینی نیست.')
    && str_contains($sharedBatchSource, '$pdo->beginTransaction()')
    && str_contains($sharedBatchSource, '$pdo->rollBack()'),
    'shared translation delivery approval validates current source hashes, target language, Latin digits and protected tokens atomically');
$sharedReceiveStart = strpos($service, 'function cms_multilingual_receive_shared_translation_deliveries(');
$sharedReceiveEnd = is_int($sharedReceiveStart) ? strpos($service, "\nfunction ", $sharedReceiveStart + 10) : false;
if (is_int($sharedReceiveStart) && !is_int($sharedReceiveEnd)) $sharedReceiveEnd = strlen($service);
$sharedReceiveSource = is_int($sharedReceiveStart) && is_int($sharedReceiveEnd)
    ? substr($service, $sharedReceiveStart, $sharedReceiveEnd - $sharedReceiveStart) : '';
$assert($sharedReceiveSource !== ''
    && str_contains($sharedReceiveSource, 'cms_multilingual_shared_translation_delivery_path($locale)')
    && substr_count($sharedReceiveSource, 'catch (CmsGitHubNotFoundException)') >= 2
    && strpos($sharedReceiveSource, 'cms_multilingual_shared_translation_approve_batch($pdo, $locale, $payload[\'translations\'])')
        < strpos($sharedReceiveSource, 'cms_github_workspace_request(\'DELETE\', $remotePath')
    && str_contains($sharedReceiveSource, '$remainingDelivery !== []')
    && str_contains($sharedReceiveSource, 'cms_multilingual_shared_translation_review($pdo, $locale)')
    && str_contains($sharedReceiveSource, '$expectedKeys !== $deliveredKeys')
    && str_contains($sharedReceiveSource, '$currentReviews === []'),
    'shared delivery receiver treats missing files as idle, atomically validates before deletion and verifies successful consumption');
$noticeStart = strpos($service, 'function cms_multilingual_publish_translation_notices(');
$noticeEnd = is_int($noticeStart) ? strpos($service, "\nfunction ", $noticeStart + 10) : false;
$noticeSource = is_int($noticeStart) && is_int($noticeEnd)
    ? substr($service, $noticeStart, $noticeEnd - $noticeStart) : '';
$refreshStart = strpos($service, 'function cms_multilingual_refresh_sent_aggregate_order');
$refreshEnd = $refreshStart === false ? false : strpos($service, "\n/** Receive one GitHub JSON delivery", $refreshStart);
$refreshSource = $refreshStart === false ? '' : substr($service, $refreshStart, $refreshEnd === false ? null : $refreshEnd - $refreshStart);
$publishSyncStart = strpos($service, 'function cms_multilingual_sync_published_html_to_github(');
$publishSyncEnd = $publishSyncStart === false ? false : strpos($service, "\nfunction ", $publishSyncStart + 10);
$publishSyncSource = $publishSyncStart === false ? '' : substr($service, $publishSyncStart, $publishSyncEnd === false ? null : $publishSyncEnd - $publishSyncStart);
$remotePublishPosition = strpos($publishSyncSource, '$publishedWritten = cms_github_workspace_request(\'PUT\', $publishedRemotePath');
$localPublishPosition = strpos($publishSyncSource, 'cms_multilingual_write_html($directory');
$dbPublishPosition = strpos($publishSyncSource, '$updateTargetHash->execute');
$assert($remotePublishPosition !== false && $localPublishPosition !== false && $dbPublishPosition !== false
    && $remotePublishPosition < $localPublishPosition
    && $remotePublishPosition < $dbPublishPosition,
    'canonical GitHub publication is confirmed before local HTML and database publication state are promoted');
$assert(str_contains($service, 'CREATE TABLE IF NOT EXISTS mod_multilingual_translation_order_batches')
    && str_contains($service, 'notice_paths_json MEDIUMTEXT NOT NULL')
    && str_contains($service, 'shared_fingerprint CHAR(64) NOT NULL'),
    'translation aggregate orders have a durable per-locale batch outbox');
$assert(str_contains($refreshSource, 'immutable historical instruction')
    && !str_contains($refreshSource, "cms_github_workspace_request('PUT'")
    && !str_contains($refreshSource, "cms_github_workspace_request('DELETE'"),
    'receiving translations never rewrites or deletes a sent aggregate order');
$assert(str_contains($noticeSource, 'SELECT 1 FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 LIMIT 1')
    && str_contains($noticeSource, '$enabledTargetLocale->execute([\'locale\' => $locale])')
    && str_contains($noticeSource, '$enabledTargetLocale->fetchColumn() === false'),
    'explicit locale lists are filtered against enabled non-source languages before translation entries or notices are queued');

$assert($noticeSource !== ''
    && str_contains($noticeSource, "'translation-requested'")
    && str_contains($noticeSource, '$queueDraftBuild->execute')
    && str_contains($noticeSource, "'draft_builds_queued'")
    && str_contains($noticeSource, 'cms_multilingual_content_translation_file_path')
    && str_contains($noticeSource, 'docs-brand')
    && !str_contains($noticeSource, 'وطن گسترده ایرانیان')
    && !str_contains($noticeSource, 'آکام‌پک'),
    'each locale notice queues its private HTML draft and reads brand identity only from the active docs-brand reference');
$assert(str_contains($service, 'mod_multilingual_translation_notices_source_revision_unique')
    && str_contains($noticeSource, '$contentId . \'-\' . $sourceFingerprint . \'.txt\'')
    && str_contains($service, '$contentId . \'-\' . $fingerprint . \'.txt\''),
    'each source fingerprint has its own persistent notice record and a later edit cannot overwrite the prior revision');
$assert(str_contains($noticeSource, 'اثر انگشت نسخه محتوای فارسی (بدون وابستگی به سئو): ')
    && str_contains($service, "str_contains(\$noticeContent, 'اثر انگشت نسخه محتوای فارسی (بدون وابستگی به سئو): ' . \$artifact['source_fingerprint'])"),
    'the notice fingerprint label matches the delivery handler so completed translation notices can close');

$assert(!str_contains($noticeSource, 'cms_multilingual_build_source_entry(')
    && str_contains($noticeSource, 'if (!$sourceOutputValid)')
    && str_contains($noticeSource, 'برای جلوگیری از بازنویسی خودکار'),
    'translation notice creation verifies the existing Persian HTML and never rebuilds or overwrites the published source');
$assert(strpos($noticeSource, 'if (!$sourceOutputValid)') < strpos($noticeSource, '$queueDraftBuild->execute')
    && strpos($noticeSource, 'if (!$sourceOutputValid)') < strpos($noticeSource, '$insertEntry->execute'),
    'a mismatched Persian source file is rejected before any translation entry or build-queue record is written');

$assert(str_contains($noticeSource, '$needsDraftBuild')
    && str_contains($noticeSource, 'Never rebuild an already-pending private draft during a routine settings save.')
    && str_contains($noticeSource, 'pending_body_html_path'),
    're-saving language settings preserves existing private translation drafts instead of overwriting translator work');
$aggregatePublisherStart = strpos($service, 'function cms_multilingual_publish_queued_translation_notices(');
$aggregatePublisherEnd = is_int($aggregatePublisherStart)
    ? strpos($service, "\n/** Marker interface", $aggregatePublisherStart) : false;
$aggregatePublisher = is_int($aggregatePublisherStart) && is_int($aggregatePublisherEnd)
    ? substr($service, $aggregatePublisherStart, $aggregatePublisherEnd - $aggregatePublisherStart) : '';
$githubApiSource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/github.php');
$refreshStart = strpos($service, 'function cms_multilingual_refresh_sent_aggregate_order(');
$refreshEnd = is_int($refreshStart) ? strpos($service, "\nfunction ", $refreshStart + 10) : false;
$refreshSource = is_int($refreshStart) && is_int($refreshEnd)
    ? substr($service, $refreshStart, $refreshEnd - $refreshStart) : '';
$assert($aggregatePublisher !== ''
    && str_contains($aggregatePublisher, "SELECT DISTINCT notice.locale")
    && str_contains($aggregatePublisher, '$baseName = ' . "'multilingual-'")
    && str_contains($aggregatePublisher, "'/multilingual-join-' . \$locale . '-'")
    && str_contains($aggregatePublisher, "notice.status = 'pending'")
    && !str_contains($aggregatePublisher, "notice.status IN ('pending', 'sent')")
    && str_contains($aggregatePublisher, '$currentFingerprintSql')
    && str_contains($aggregatePublisher, 'INNER JOIN content_items source')
    && str_contains($aggregatePublisher, 'notice.source_fingerprint = {$currentFingerprintSql}')
    && str_contains($aggregatePublisher, "source.status = 'published'")
    && str_contains($aggregatePublisher, 'notice_paths_json')
    && str_contains($aggregatePublisher, 'body_hash')
    && str_contains($aggregatePublisher, "'DELETE'")
    && str_contains($aggregatePublisher, "require_once dirname(__DIR__, 2) . '/app/github.php';")
    && str_contains($refreshSource, "return ['status' => 'immutable'")
    && !str_contains($refreshSource, "'PUT'")
    && !str_contains($refreshSource, "'DELETE'")
    && str_contains($githubApiSource, "multilingual-(?:join-)?[a-z]{2,3}"),
    'GitHub publishes immutable versioned per-locale snapshots, only sends pending revisions, and never rewrites sent orders');

$sectionMemory = (string) file_get_contents(dirname(__DIR__) . '/section_reconciliation.php');
$adminContent = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/content.php');
$settingsContent = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/settings.php');
$sharedTranslationSave = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/shared-translation-save.php');
$draftDownload = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/multilingual-draft.php');
$translationsLanding = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/translations.php');
$githubAdmin = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/github.php');
$workerStart = strpos($service, 'function cms_multilingual_process_queue_unlocked');
$workerEnd = is_int($workerStart) ? strpos($service, "\nfunction ", $workerStart + 10) : false;
$workerSource = is_int($workerStart) && is_int($workerEnd)
    ? substr($service, $workerStart, $workerEnd - $workerStart) : '';
$assert($workerSource !== ''
    && str_contains($workerSource, 'cms_multilingual_build_section_translation_draft(')
    && str_contains($service, 'سکشن‌های دارای revision جدید و نیازمند ترجمه:')
    && str_contains($sectionMemory, "status = 'superseded'"),
    'target queue records exact pending section revisions and translation notices identify them without overwriting published HTML');

$githubApiSource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/github.php');
$assert(!str_contains($sharedTranslationSave, 'translations_json')
    && !str_contains($settingsContent, 'language-shared-import')
    && !str_contains($settingsContent, 'sharedTranslationReviewsByLocale'),
    'shared translation delivery is not exposed through a manual language-settings import');
$sharedNoticeStart = strpos($service, 'function cms_multilingual_shared_translation_notice_block(');
$sharedNoticeEnd = is_int($sharedNoticeStart) ? strpos($service, "\nfunction ", $sharedNoticeStart + 10) : false;
$sharedNoticeSource = is_int($sharedNoticeStart) && is_int($sharedNoticeEnd)
    ? substr($service, $sharedNoticeStart, $sharedNoticeEnd - $sharedNoticeStart) : '';
$assert(str_contains($githubAdmin, 'cms_multilingual_shared_translation_review($reviewDb, $locale)')
    && str_contains($githubAdmin, '$languageSharedWaitingCount')
    && str_contains($githubAdmin, 'cms_multilingual_shared_translation_notice_block($locale, $sharedReviews)')
    && str_contains($sharedNoticeSource, 'component_key')
    && str_contains($sharedNoticeSource, 'source_hash')
    && str_contains($sharedNoticeSource, 'cms_multilingual_shared_translation_delivery_path($locale)')
    && str_contains($sharedNoticeSource, 'فایل تحویل JSON را فقط در این مسیر بساز یا به‌روزرسانی کن'),
    'the GitHub prompt includes shared UI gaps and one canonical exact locale-scoped delivery path');
$assert(str_contains($service, 'function cms_multilingual_shared_translation_approve_batch')
    && str_contains($service, 'function cms_multilingual_receive_shared_translation_deliveries')
    && str_contains($service, "cms_github_workspace_request('DELETE', ")
    && str_contains($service, 'cms_multilingual_assert_target_html_localized($translation, $locale)')
    && str_contains($service, 'ترجمهٔ تأییدشدهٔ این مؤلفه بدون تغییر منبع قابل جایگزینی نیست.')
    && str_contains($service, 'is_enabled = 1 AND is_source = 0'),
    'shared JSON deliveries are locale-gated, validated, atomic, and cannot overwrite current approved translations');
$assert(str_contains($githubApiSource, 'shared-translations/multilingual-')
    && str_contains($githubApiSource, '.json'),
    'GitHub path allowlist permits only the locale-scoped shared translation delivery JSON files');
$assert(str_contains($githubAdmin, 'cms_multilingual_receive_shared_translation_deliveries($translationDb, 100)'),
    'the manual GitHub receive action imports validated shared translation deliveries');

$assert(str_contains($githubAdmin, '$draftBuildFailed')
    && str_contains($githubAdmin, '$draftSyncFailed')
    && str_contains($githubAdmin, 'سفارش تجمیعی منتشر نشد')
    && str_contains($githubAdmin, 'cms_multilingual_publish_queued_translation_notices($translationDb, 500)'),
    'aggregate translation orders are withheld until private drafts and exact temporary GitHub HTML files are ready');

$translationReceiveStart = strpos($githubAdmin, "if (\$action === 'receive_translation_deliveries')");
$translationReceiveEnd = strpos($githubAdmin, "} elseif (\$action === 'publish_translation_notices')", (int) $translationReceiveStart);
$translationReceiveSource = $translationReceiveStart !== false && $translationReceiveEnd !== false
    ? substr($githubAdmin, $translationReceiveStart, $translationReceiveEnd - $translationReceiveStart) : '';
$assert(str_contains($translationReceiveSource, 'cms_multilingual_sync_published_html_to_github($translationDb, 500, \'receive\')')
    && str_contains($translationReceiveSource, 'cms_multilingual_receive_shared_translation_deliveries($translationDb, 100)')
    && str_contains($translationReceiveSource, 'cms_multilingual_build_locale_map($translationDb)')
    && !str_contains($translationReceiveSource, 'cms_order_chatgpt_process_auto_events')
    && !str_contains($translationReceiveSource, 'google_reports')
    && !str_contains($translationReceiveSource, 'content_studio')
    && str_contains($githubAdmin, 'name="action" value="receive_translation_deliveries"')
    && str_contains($githubAdmin, 'دریافت فقط ترجمه‌ها'),
    'translation-only receive imports page and shared deliveries without running unrelated module receive pipelines');

$translationActionStart = strpos($githubAdmin, "if (\$action === 'publish_translation_notices')");
$translationActionEnd = strpos($githubAdmin, "elseif (\$action === 'publish_queued_orders')", (int) $translationActionStart);
$genericActionStart = $translationActionEnd;
$genericActionEnd = strpos($githubAdmin, "elseif (\$action === 'refresh_all_orders')", (int) $genericActionStart);
$translationActionSource = $translationActionStart !== false && $translationActionEnd !== false
    ? substr($githubAdmin, $translationActionStart, $translationActionEnd - $translationActionStart) : '';
$genericActionSource = $genericActionStart !== false && $genericActionEnd !== false
    ? substr($githubAdmin, $genericActionStart, $genericActionEnd - $genericActionStart) : '';
$assert(str_contains($translationActionSource, "WHERE queue.target_type = 'entry'")
    && str_contains($translationActionSource, "queue.status IN ('pending','processing','failed')")
    && !str_contains($translationActionSource, "queue.target_type = 'shared'"),
    'unfinished page and article draft jobs block aggregate orders while expected shared-chrome rebuild waits do not');

$assert(str_contains($translationActionSource, 'cms_multilingual_sync_published_html_to_github')
    && str_contains($translationActionSource, 'cms_multilingual_publish_queued_translation_notices')
    && !str_contains($genericActionSource, 'cms_multilingual_publish_queued_translation_notices')
    && !str_contains($genericActionSource, 'cms_multilingual_sync_published_html_to_github')
    && str_contains($githubAdmin, '$canPublishOtherOrders = $canPublishOrders;'),
    'translation sending is isolated from the SEO and other-order publishing action');

$aggregateRefreshStart = strpos($service, 'function cms_multilingual_refresh_sent_aggregate_order(');
$aggregateRefreshEnd = is_int($aggregateRefreshStart) ? strpos($service, "\nfunction ", $aggregateRefreshStart + 10) : false;
if (is_int($aggregateRefreshStart) && !is_int($aggregateRefreshEnd)) $aggregateRefreshEnd = strlen($service);
$aggregateRefreshSource = is_int($aggregateRefreshStart) && is_int($aggregateRefreshEnd)
    ? substr($service, $aggregateRefreshStart, $aggregateRefreshEnd - $aggregateRefreshStart) : '';
$assert($aggregateRefreshSource !== ''
    && str_contains($aggregateRefreshSource, 'immutable historical instruction')
    && str_contains($aggregateRefreshSource, "return ['status' => 'immutable', 'locale' => \$locale]")
    && !str_contains($aggregateRefreshSource, "cms_github_workspace_request('PUT'")
    && !str_contains($aggregateRefreshSource, "cms_github_workspace_request('DELETE'"),
    'sent aggregate order refresh never rewrites or deletes a historical instruction');

$assert(str_contains($service, 'function cms_multilingual_shared_translation_notice_block')
    && str_contains($service, 'cms_multilingual_shared_translation_notice_block($locale, $sharedReviews)')
    && str_contains($service, 'if ($validRows === [] && $sharedReviews === []) continue;')
    && str_contains($service, 'function cms_multilingual_refresh_sent_aggregate_order')
    && str_contains($service, 'cms_multilingual_refresh_sent_aggregate_order($pdo, $locale)'),
    'one aggregate locale order includes page, article and shared items and is refreshed or removed after receipt');
$assert(str_contains($githubAdmin, '+ $languageSharedWaitingCount')
    && str_contains($githubAdmin, 'translation-notices/multilingual-')
    && str_contains($service, 'تعداد اجزای مشترک'),
    'the shared component count enables the same aggregate-order send action as page and article items');

$assert(str_contains($settingsContent, 'cms_multilingual_publish_translation_notices($pdo, $sourceId, [$locale])')
    && str_contains($settingsContent, '$queuedDraftBuildCount')
    && str_contains($settingsContent, '$activeAfterSave')
    && str_contains($settingsContent, 'foreach (array_keys($selected) as $locale)')
    && !str_contains($settingsContent, '$translationContentCounts'),
    'language activation still backfills every selected locale while obsolete translation counters are absent');

$syncStart = strpos($service, 'function cms_multilingual_sync_published_html_to_github');
$syncEnd = is_int($syncStart) ? strpos($service, "\nfunction ", $syncStart + 10) : false;
$syncSource = is_int($syncStart) && is_int($syncEnd)
    ? substr($service, $syncStart, $syncEnd - $syncStart) : '';
$mirrorStart = strpos($service, 'function cms_multilingual_sync_source_tree_to_enabled_locales(');
$mirrorEnd = is_int($mirrorStart) ? strpos($service, "\nfunction ", $mirrorStart + 10) : false;
$mirrorSource = is_int($mirrorStart) && is_int($mirrorEnd)
    ? substr($service, $mirrorStart, $mirrorEnd - $mirrorStart) : '';
$assert($syncSource !== ''
    && str_contains($syncSource, 'SELECT html_path, NULL AS pending_body_html_path, html_hash')
    && str_contains($syncSource, 'SELECT entry.html_path, entry.pending_body_html_path, COALESCE(entry.html_hash'),
    'HTML sync UNION branches expose the same ten columns in the same order, including the pending draft path');
$assert(str_contains($service, 'e.slug AS translated_slug')
    && str_contains($service, 'cms_multilingual_slug_is_valid_for_locale($translatedSlug, $locale)')
    && str_contains($service, '$expectedTranslatedPath')
    && str_contains($service, 'hash_equals($expectedTranslatedPath, $storedPath)'),
    'locale readiness rejects untranslated folder names and paths that do not match the translated slug');

$translatedMarkerPosition = strpos($syncSource, '$translatedSlug = cms_multilingual_extract_translated_slug($remoteHtml');
$translatedPathPosition = strpos($syncSource, '$publishedRelativePath = cms_multilingual_content_html_path');
$remoteCanonicalWritePosition = strpos($syncSource, '$publishedWritten = cms_github_workspace_request(\'PUT\', $publishedRemotePath');
$databaseSlugWritePosition = strpos($syncSource, '$updateTargetHash->execute');
$assert($translatedMarkerPosition !== false && $translatedPathPosition !== false
    && $remoteCanonicalWritePosition !== false && $databaseSlugWritePosition !== false
    && $translatedMarkerPosition < $translatedPathPosition
    && $translatedPathPosition < $remoteCanonicalWritePosition
    && $remoteCanonicalWritePosition < $databaseSlugWritePosition,
    'translated folder name stays on hold in the HTML marker and is written to slug/html_path only after full validation and canonical HTML publication');

$assert(str_contains($noticeSource, 'temporary locator for the pending job')
    && str_contains($noticeSource, 'must not be written to the DB here')
    && str_contains($noticeSource, 'cms-translated-slug')
    && str_contains($noticeSource, 'محتوای HTML فقط در فایل باقی می‌ماند'),
    'translation instructions keep the translated folder name on hold and prohibit storing HTML body content in the database');

$assert(str_contains($syncSource, 'cms_multilingual_extract_translated_slug($remoteHtml, (string) $artifact[\'locale\'])')
    && !str_contains($syncSource, 'cms_multilingual_extract_translated_slug($remoteHtml, $locale)')
    && str_contains($syncSource, 'SET slug = :slug')
    && str_contains($syncSource, 'html_path = :new_path')
    && str_contains($syncSource, 'cms_multilingual_record_equivalent_slug_aliases')
    && str_contains($syncSource, '$publishedRelativePath'),
    'receiving translated HTML updates the locale slug, canonical HTML path and old-slug redirects by stable source identity');
$assert(str_contains($syncSource, '$siteRemotePrefix = $siteFolderName . \'/\';')
    && str_contains($syncSource, '$remotePath = $siteRemotePrefix . $remoteRelativePath')
    && str_contains($syncSource, '$remotePublishedPath = $siteRemotePrefix . (string) $relativePath')
    && !str_contains($service, "'branch' => 'main'")
    && str_contains($syncSource, "SET html_path = CONCAT(:prefix, html_path)")
    && str_contains($service, '$remotePath = $siteFolderName . \'/\' . $relativePath'),
    'HTML and redirect API paths are rooted under the actual site folder in the GitHub repository, with legacy artifact paths migrated safely');
$assert(str_contains($service, 'function cms_multilingual_sync_locale_slug_redirects_to_github')
    && str_contains($syncSource, 'cms_multilingual_sync_locale_slug_redirects_to_github($pdo, $limit)')
    && str_contains($service, "WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale")
    && str_contains($service, 'json_decode($content)'),
    'locale slug redirect files are synchronized independently and retried even after a previous GitHub write failure');
$missingDraftCatchStart = strpos($syncSource, 'catch (CmsGitHubNotFoundException $missingDraft)');
$missingDraftCatchEnd = is_int($missingDraftCatchStart)
    ? strpos($syncSource, '$remoteSha =', $missingDraftCatchStart) : false;
$missingDraftCatch = is_int($missingDraftCatchStart) && is_int($missingDraftCatchEnd)
    ? substr($syncSource, $missingDraftCatchStart, $missingDraftCatchEnd - $missingDraftCatchStart) : '';
$assert($missingDraftCatch !== ''
    && str_contains($missingDraftCatch, "empty(\$artifact['is_pending'])")
    && !str_contains($missingDraftCatch, 'continue;')
    && str_contains($syncSource, 'catch (CmsGitHubNotFoundException $missingDraftOnCreate)')
    && str_contains($syncSource, 'Create source-derived translation HTML draft'),
    'an expected draft 404 falls through to the safe private-draft creation path and does not block consolidated order publication');
$assert($mirrorSource !== ''
    && str_contains($mirrorSource, 'cms_multilingual_embed_source_identity_markers($pdo);')
    && strpos($mirrorSource, 'cms_multilingual_embed_source_identity_markers($pdo);') < strpos($mirrorSource, '$source = $root')
    && str_contains($mirrorSource, '$preferredIdentityByPath[$targetRelative] ?? null')
    && str_contains($mirrorSource, '$publicPreferredPaths[$identity] ?? null')
    && str_contains($mirrorSource, "'locale-page-map.html'")
    && str_contains($mirrorSource, '$pageIdentityRoutes[$identity][$locale] = $destinationRelative')
    && str_contains($service, 'cms_multilingual_build_page_identity_map($pdo);')
    && str_contains($service, 'WHERE e.status = \'published\' AND e.content_type IN (\'page\',\'article\')'),
    'stable source IDs match legacy translated paths and generate a page-to-page locale route map');
$identityForLegacyPath = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
$legacyDestination = cms_multilingual_mirror_destination_relative_path(
    'source-persian/index.html',
    $identityForLegacyPath,
    [$identityForLegacyPath => ['translated-english/index.html']],
    [$identityForLegacyPath => 'translated-english/index.html']
);
$assert($legacyDestination === 'translated-english/index.html',
    'a translated slug remains the destination for its stable source page identity');
$sourceEntryStart = strpos($service, 'function cms_multilingual_build_source_entry(');
$sourceEntryEnd = is_int($sourceEntryStart) ? strpos($service, "\nfunction ", $sourceEntryStart + 10) : false;
$sourceEntrySource = is_int($sourceEntryStart) && is_int($sourceEntryEnd)
    ? substr($service, $sourceEntryStart, $sourceEntryEnd - $sourceEntryStart) : '';
$pageMapStart = strpos($service, 'function cms_multilingual_build_page_identity_map(');
$pageMapEnd = is_int($pageMapStart) ? strpos($service, "\nfunction ", $pageMapStart + 10) : false;
$pageMapSource = is_int($pageMapStart) && is_int($pageMapEnd)
    ? substr($service, $pageMapStart, $pageMapEnd - $pageMapStart) : '';
$assert($sourceEntrySource !== ''
    && substr_count($sourceEntrySource, 'cms_multilingual_build_page_identity_map($pdo);') >= 3
    && $pageMapSource !== ''
    && str_contains($pageMapSource, 'if (!isset($pages[$sourceId][\'fa\'])'),
    'source publish, archive and deletion refresh page routes and orphan translated paths are excluded');
$receiveStart = strpos($service, 'function cms_multilingual_sync_published_html_to_github(');
$receiveEnd = is_int($receiveStart) ? strpos($service, "\nfunction ", $receiveStart + 10) : false;
$receiveSource = is_int($receiveStart) && is_int($receiveEnd)
    ? substr($service, $receiveStart, $receiveEnd - $receiveStart) : '';
$assert($receiveSource !== ''
    && str_contains($receiveSource, 'if ($direction !== \'send\')')
    && str_contains($receiveSource, 'cms_multilingual_build_homepage_map($pdo);')
    && str_contains($service, 'cms_multilingual_build_page_identity_map($pdo);'),
    'receiving translated HTML refreshes public route and same-page identity maps after new files arrive');
$saveLanguageStart = strpos($service, 'function cms_multilingual_save_language(');
$saveLanguageEnd = is_int($saveLanguageStart) ? strpos($service, "\nfunction ", $saveLanguageStart + 10) : false;
$saveLanguageSource = is_int($saveLanguageStart) && is_int($saveLanguageEnd)
    ? substr($service, $saveLanguageStart, $saveLanguageEnd - $saveLanguageStart) : '';
$assert($saveLanguageSource !== ''
    && str_contains($saveLanguageSource, 'SELECT locale FROM mod_multilingual_languages WHERE url_prefix = :prefix AND locale <> :locale LIMIT 1')
    && strpos($saveLanguageSource, '$prefixLocaleOwner->fetchColumn()') < strpos($saveLanguageSource, 'INSERT INTO mod_multilingual_languages')
    && str_contains($saveLanguageSource, 'UPDATE mod_multilingual_languages')
    && str_contains($saveLanguageSource, 'WHERE locale = :locale')
    && !str_contains($saveLanguageSource, 'ON DUPLICATE KEY UPDATE url_prefix'),
    'language saves update only the selected locale and cannot overwrite another row on a prefix collision');
$russianMigrationStart = strpos($service, 'function cms_multilingual_migrate_legacy_russian_locale(PDO $pdo): bool');
$russianMigrationEnd = is_int($russianMigrationStart) ? strpos($service, "\nfunction cms_multilingual_seed_supported_languages", $russianMigrationStart + 10) : false;
$russianMigrationSource = is_int($russianMigrationStart) && is_int($russianMigrationEnd)
    ? substr($service, $russianMigrationStart, $russianMigrationEnd - $russianMigrationStart) : '';
$seedLanguagesStart = strpos($service, 'function cms_multilingual_seed_supported_languages(PDO $pdo): int');
$seedLanguagesEnd = is_int($seedLanguagesStart) ? strpos($service, "\nfunction ", $seedLanguagesStart + 10) : false;
$seedLanguagesSource = is_int($seedLanguagesStart) && is_int($seedLanguagesEnd)
    ? substr($service, $seedLanguagesStart, $seedLanguagesEnd - $seedLanguagesStart) : '';
$assert($russianMigrationSource !== ''
    && str_contains($russianMigrationSource, "WHERE locale = 'ru-RU'")
    && str_contains($russianMigrationSource, "WHERE locale = 'ru'")
    && str_contains($russianMigrationSource, "published/ru-RU/")
    && str_contains($russianMigrationSource, '$hasLegacyRow')
    && str_contains($russianMigrationSource, 'hash_equals($oldHash, $newHash)')
    && str_contains($seedLanguagesSource, 'cms_multilingual_migrate_legacy_russian_locale($pdo);')
    && strpos($seedLanguagesSource, 'cms_multilingual_migrate_legacy_russian_locale($pdo);') < strpos($seedLanguagesSource, 'INSERT IGNORE'),
    'legacy Russian rows, redirect aliases and ru-RU HTML paths are reconciled safely before the canonical ru checkbox is seeded');

$readinessStart = strpos($service, 'function cms_multilingual_finalize_locale_readiness(PDO $pdo): int');
$readinessEnd = is_int($readinessStart) ? strpos($service, "\nfunction ", $readinessStart + 10) : false;
$readinessSource = is_int($readinessStart) && is_int($readinessEnd)
    ? substr($service, $readinessStart, $readinessEnd - $readinessStart) : '';
$localeMapStart = strpos($service, 'function cms_multilingual_build_locale_map(PDO $pdo): string');
$localeMapEnd = is_int($localeMapStart) ? strpos($service, "\nfunction ", $localeMapStart + 10) : false;
$localeMapSource = is_int($localeMapStart) && is_int($localeMapEnd)
    ? substr($service, $localeMapStart, $localeMapEnd - $localeMapStart) : '';
$assert(str_contains($service, 'function cms_multilingual_locale_public_html_is_complete(PDO $pdo, string $locale): bool')
    && str_contains($service, 'function cms_multilingual_locale_shared_html_is_complete(PDO $pdo, string $locale): bool')
    && str_contains($readinessSource, 'cms_multilingual_locale_public_html_is_complete($pdo, $locale)')
    && str_contains($readinessSource, 'cms_multilingual_locale_shared_html_is_complete($pdo, $locale)')
    && str_contains($localeMapSource, 'cms_multilingual_shared_translations_complete($pdo, $readyLocale)')
    && str_contains($localeMapSource, 'cms_multilingual_locale_public_html_is_complete($pdo, $readyLocale)')
    && str_contains($localeMapSource, 'cms_multilingual_locale_shared_html_is_complete($pdo, $readyLocale)')
    && str_contains($localeMapSource, 'if (is_file($pendingPath) && !@unlink($pendingPath))')
    && str_contains($service, 'FROM content_items c')
    && str_contains($service, 'LEFT JOIN mod_multilingual_entries e')
    && str_contains($service, '!isset($row[\'translation_id\'])')
    && str_contains($service, 'cms_multilingual_assert_target_html_localized($html, $locale)')
    && str_contains($service, '$expectedDirection = cms_multilingual_locale_direction($locale)'),
    'locale readiness and public routes require current translated page HTML and freshly rebuilt localized shared header/footer');

$assert(cms_multilingual_content_url_path('', 'page', 'page-slug') === 'page-slug/'
    && cms_multilingual_content_url_path('en', 'page', 'page-slug') === 'en/page-slug/',
    'Persian and translated pages use the locale root without a /page/ segment');
$assert(cms_multilingual_content_url_path('', 'article', 'article-slug') === 'article/article-slug/'
    && cms_multilingual_content_url_path('en', 'article', 'article-slug') === 'en/article/article-slug/',
    'Persian and translated articles retain their explicit /article/ segment');

$assert(cms_multilingual_content_html_path('fa', 'page', 'page-slug') === 'published/fa/page-slug/index.html'
    && cms_multilingual_content_html_path('en', 'page', 'page-slug') === 'published/en/page-slug/index.html',
    'page HTML artifacts stay at the locale root without an extra page directory');
$assert(cms_multilingual_content_html_path('fa', 'article', 'article-slug') === 'published/fa/article/article-slug/index.html'
    && cms_multilingual_content_html_path('en', 'article', 'article-slug') === 'published/en/article/article-slug/index.html',
    'article HTML artifacts use the same explicit article directory as their public routes');

$assert(cms_multilingual_content_translation_file_path('fa', 'page', 'film-shiring') === 'published/fa/film-shiring.html'
    && cms_multilingual_content_translation_file_path('en', 'page', 'film-shiring') === 'published/en/film-shiring.html'
    && cms_multilingual_content_translation_file_path('ar', 'article', 'film-shiring') === 'published/ar/article/film-shiring.html',
    'same-name HTML translation files are stored in the matching locale folder without changing public routes');

if (!defined('CMS_SITE_ID')) define('CMS_SITE_ID', 'b589d2dc-119c-48df-b02d-e7df283c2ecd');
require_once dirname(__DIR__, 3) . '/app/github.php';
if (!defined('CMS_GITHUB_TEST_TRANSPORT')) define('CMS_GITHUB_TEST_TRANSPORT', true);
$GLOBALS['cms_github_test_transport'] = static fn (string $method, string $path, array $payload): array => [
    'method' => $method, 'path' => $path, 'payload' => $payload,
];
$githubAllowedPaths = [
    'akampack/published/fa/film-shiring/index.html',
    'akampack/published/en/article/film-shiring/index.html',
    'akampack/published/fa/film-shiring.html',
    'akampack/published/en/article/film-shiring.html',
    'akampack/published/en/_redirects.html',
    'sites/b589d2dc-119c-48df-b02d-e7df283c2ecd/translation-notices/multilingual-en.txt',
];
$githubPathChecks = [];
foreach ($githubAllowedPaths as $githubPath) {
    try {
        $githubResult = cms_github_api_request('akampackwp-ops/site', 'main', 'GET', $githubPath);
        $githubPathChecks[] = ($githubResult['path'] ?? '') === $githubPath;
    } catch (Throwable) {
        $githubPathChecks[] = false;
    }
}
unset($GLOBALS['cms_github_test_transport']);
$assert(!in_array(false, $githubPathChecks, true),
    'GitHub API path allowlist accepts site-root-prefixed page, article, draft and locale redirect HTML artifacts');
$unprefixedHtmlPathRejected = false;
try {
    cms_github_api_request('akampackwp-ops/site', 'main', 'GET', 'published/fa/film-shiring/index.html');
} catch (InvalidArgumentException) {
    $unprefixedHtmlPathRejected = true;
}
$assert($unprefixedHtmlPathRejected,
    'GitHub API rejects ambiguous site-relative HTML paths that omit the repository site-folder prefix');

$draftFingerprint = str_repeat('a', 64);
$englishDraft = cms_multilingual_prepare_translation_draft_html(
    '<!doctype html><html lang="fa" dir="rtl"><body><main><h1>عنوان</h1></main></body></html>',
    'en',
    $draftFingerprint,
    'translated-page'
);
$assert(str_starts_with($englishDraft, '<!-- akampack-source-fingerprint: ' . $draftFingerprint . ' -->')
    && str_contains($englishDraft, '<!doctype html>')
    && str_contains($englishDraft, '<html lang="en" dir="ltr">')
    && str_contains($englishDraft, '<!-- akampack-source-fingerprint: ' . $draftFingerprint . ' -->')
    && str_contains($englishDraft, '<!-- cms-translated-slug: translated-page -->')
    && cms_multilingual_extract_translated_slug($englishDraft, 'en') === 'translated-page',
    'the complete English HTML draft keeps the full document, exact source fingerprint and editable translated slug marker');
$invalidTranslatedSlugRejected = false;
try {
    cms_multilingual_extract_translated_slug('<!-- cms-translated-slug: invalid/slug -->');
} catch (DomainException) {
    $invalidTranslatedSlugRejected = true;
}
$assert($invalidTranslatedSlugRejected,
    'translated slugs reject separators and unsafe path content before publication');
$nonLatinTranslatedSlugRejected = false;
try { cms_multilingual_extract_translated_slug('<!-- cms-translated-slug: translated-۲۵ -->', 'ru'); }
catch (DomainException) { $nonLatinTranslatedSlugRejected = true; }
$assert($nonLatinTranslatedSlugRejected
    && cms_multilingual_extract_translated_slug('<!-- cms-translated-slug: translated-25 -->', 'ru') === 'translated-25',
    'translated locale slugs reject non-ASCII digits and accept Latin digits only');

$assert(cms_multilingual_slug_is_valid_for_locale('stretch-film', 'en')
    && cms_multilingual_slug_is_valid_for_locale('стретч-плёнка', 'ru')
    && cms_multilingual_slug_is_valid_for_locale('فيلم-التمدد', 'ar')
    && !cms_multilingual_slug_is_valid_for_locale('فيلم-التمدد', 'en')
    && !cms_multilingual_slug_is_valid_for_locale('فیلم-استرچ', 'ar')
    && !cms_multilingual_slug_is_valid_for_locale('فیلم-استرچ', 'ru')
    && !cms_multilingual_slug_is_valid_for_locale('stretch-film-۲۵', 'en')
    && !cms_multilingual_slug_is_valid_for_locale('стретч-плёнка-۲۵', 'ru'),
    'translated page folders use the locale writing system and Latin digits instead of Persian source slugs');
$arabicDraft = cms_multilingual_prepare_translation_draft_html(
    '<!doctype html><html lang="fa" dir="rtl"><body><main><h1>عنوان</h1></main></body></html>',
    'ar',
    $draftFingerprint,
    'صفحة-مترجمة'
);
$assert(str_contains($arabicDraft, '<html lang="ar" dir="rtl">'),
    'the complete Arabic HTML draft retains RTL direction');
$mirrorSourceHtml = '<!doctype html><html lang="fa" dir="rtl"><head><title>عنوان فارسی</title></head><body class="public-site"><main><section id="hero" class="hero"><h1>متن اصلی</h1></section></main></body></html>';
$englishMirror = cms_multilingual_rewrite_mirrored_document_locale(
    $mirrorSourceHtml, 'en', 'film-shiring/index.html', 'en', 'https://example.test'
);
$assert(str_contains($englishMirror, '<html lang="en" dir="ltr">')
    && str_contains($englishMirror, '<section id="hero" class="hero"><h1>متن اصلی</h1></section>')
    && str_contains($englishMirror, '<title>عنوان فارسی</title>'),
    'English source mirroring changes only document locale metadata and preserves copied page content and markup');
$arabicMirror = cms_multilingual_rewrite_mirrored_document_locale(
    $mirrorSourceHtml, 'ar', 'film-shiring/index.html', 'ar', 'https://example.test'
);
$assert(str_contains($arabicMirror, '<html lang="ar" dir="rtl">')
    && str_contains($arabicMirror, '<section id="hero" class="hero"><h1>متن اصلی</h1></section>'),
    'Arabic source mirroring keeps RTL direction and preserves the copied page markup');
$russianMirror = cms_multilingual_rewrite_mirrored_document_locale(
    $mirrorSourceHtml, 'ru', 'film-shiring/index.html', 'ru', 'https://example.test'
);
$assert(str_contains($russianMirror, '<html lang="ru" dir="ltr">')
    && str_contains($russianMirror, '<section id="hero" class="hero"><h1>متن اصلی</h1></section>'),
    'Russian source mirroring receives LTR document metadata without changing copied content');
$structuredMirrorSource = '<!doctype html><html lang="fa" dir="rtl"><head><script type="application/ld+json">{"@type":"WebPage","inLanguage":"fa","url":"https://example.test/"}</script></head><body><main>متن</main></body></html>';
$structuredMirror = cms_multilingual_rewrite_mirrored_document_locale(
    $structuredMirrorSource, 'ru', 'product/index.html', 'ru', 'https://example.test'
);
$assert(str_contains($structuredMirror, '"inLanguage":"ru"')
    && str_contains($structuredMirror, '"url":"https://example.test/ru/product/"')
    && str_contains($structuredMirror, '<main>متن</main>'),
    'mirrored JSON-LD updates only its language metadata and preserves source text and unrelated URLs');
$existingTranslatedHtml = '<!doctype html><html lang="en" dir="ltr" data-cms-source-id="01ARZ3NDEKTSV4RRFFQ69G5FAV"><body><main><h1>Translated page content</h1></main></body></html>';
$sourceMirrorHtml = '<!doctype html><html lang="fa" dir="rtl" data-cms-source-id="01ARZ3NDEKTSV4RRFFQ69G5FAV"><body><main><h1>محتوای فارسی جدید</h1></main></body></html>';
$preservedTranslatedHtml = cms_multilingual_prepare_mirrored_html(
    $sourceMirrorHtml, $existingTranslatedHtml, 'ru', 'product/index.html', 'ru', 'https://example.test'
);
$assert(preg_match('/<html\\b[^>]*\\blang="ru"[^>]*\\bdir="ltr"/', $preservedTranslatedHtml) === 1
    && str_contains($preservedTranslatedHtml, 'Translated page content')
    && !str_contains($preservedTranslatedHtml, 'محتوای فارسی جدید'),
    'locale mirroring preserves existing translated body content and only normalizes document locale metadata');
$legacyTranslatedHtml = '<!doctype html><html lang="en" dir="ltr"><body><main><h1>Legacy translated page</h1></main></body></html>';
$identityBackfilledHtml = cms_multilingual_prepare_mirrored_html(
    $sourceMirrorHtml, $legacyTranslatedHtml, 'ru', 'product/index.html', 'ru', 'https://example.test'
);
$assert(str_contains($identityBackfilledHtml, 'data-cms-source-id="01ARZ3NDEKTSV4RRFFQ69G5FAV"')
    && str_contains($identityBackfilledHtml, 'Legacy translated page')
    && !str_contains($identityBackfilledHtml, 'محتوای فارسی جدید'),
    'legacy translated HTML receives the stable source ID while its translated body remains untouched');
$freshMirrorHtml = cms_multilingual_prepare_mirrored_html(
    $sourceMirrorHtml, null, 'ru', 'product/index.html', 'ru', 'https://example.test'
);
$assert(preg_match('/<html\\b[^>]*\\blang="ru"[^>]*\\bdir="ltr"/', $freshMirrorHtml) === 1
    && str_contains($freshMirrorHtml, 'محتوای فارسی جدید'),
    'a missing locale HTML file is initialized from the Persian source with target language metadata');
$publicCss = (string) file_get_contents(dirname(__DIR__, 3) . '/assets/public.css');
$typographyCss = (string) file_get_contents(dirname(__DIR__, 3) . '/assets/typography.css');
$pageCss = (string) file_get_contents(dirname(__DIR__, 3) . '/assets/page.css');
$assert(str_contains($publicCss, 'html[dir="ltr"] body.public-site')
    && str_contains($publicCss, 'html[dir="rtl"] body.public-site')
    && str_contains($publicCss, 'direction:inherit')
    && str_contains($typographyCss, 'html[dir="ltr"] body{font-family:DanaDigits')
    && str_contains($pageCss, 'html[dir="ltr"] .media .wrap{flex-direction:row}')
    && str_contains($pageCss, 'html[dir="ltr"] .one-intro>.wrap'),
    'public fonts, language menu and known legacy layout rules follow the LTR/RTL document direction');
$assert(str_contains($syncSource, 'Create source-derived translation HTML draft')
    && str_contains($syncSource, 'cms_multilingual_assert_html_translation_structure($sourceHtml, $draftHtml, $locale)')
    && str_contains($syncSource, 'pending_body_html_path')
    && str_contains($syncSource, 'cms_multilingual_content_translation_file_path')
    && str_contains($mirrorSource, 'cms_multilingual_prepare_mirrored_html')
    && str_contains($mirrorSource, '$existingHtml')
    && str_contains($mirrorSource, 'hash_equals(hash(\'sha256\', $chosenBytes), hash(\'sha256\', $duplicateBytes))')
    && str_contains($syncSource, 'Sync same-name Persian translation source HTML')
    && str_contains($syncSource, 'Publish reviewed locale HTML')
    && str_contains($service, 'cms_asset_version_html($html)')
    && str_contains($service, 'CMS_PUBLIC_SITE_ORIGIN')
    && !str_contains($service, 'https://akampack.com')
    && str_contains($service, "if (\$publicOrigin === '') return \$cached = '';")
    && str_contains($service, 'Keep their HTML on disk so re-enabling a locale can restore')
    && str_contains($service, 'Direct /published access is denied')
    && str_contains($service, 'فایل HTML مقصد برای ترجمه:'),
    'GitHub Send creates the same-name HTML files and Receive promotes the reviewed file to the canonical published route');

$assert(str_contains($service, '$legacyPagePath')
    && str_contains($syncSource, '\'/page/\' . $translatedSlug . \'/index.html\'')
    && str_contains($syncSource, 'cms_multilingual_ensure_directory($root, $publishedSegments)'),
    'legacy translated page paths remain valid and local HTML stays aligned with its tracked GitHub path');

$assert(str_contains($syncSource, 'source.excerpt AS source_excerpt')
    && str_contains($syncSource, 'excerpt = IF(:current_source = 1, :excerpt, excerpt)')
    && str_contains($syncSource, 'cms_multilingual_extract_translation_excerpt($remoteHtml)')
    && str_contains($service, 'COALESCE(c.excerpt,'),
    'translated article excerpts are versioned, validated and stored independently of SEO fields');

$assert(str_contains($service, 'catch (DomainException $sectionIdentityError)')
    && str_contains($service, ': $sourceHtml;')
    && str_contains($service, "cms_multilingual_prepare_translation_draft_html(\$draftHtml, \$locale, \$sourceFingerprint, (string) \$entry['slug'])"),
    'legacy pages without stable section IDs still receive a complete fingerprinted HTML draft');
$assert(str_contains($service, "empty(\$artifact['is_pending']) && is_array(\$stored)")
    && str_contains($service, "if (\$direction === 'receive')"),
    'pending target drafts are sent once, preserved on repeated sends and never uploaded during receive-only actions');
$assert(str_contains($service, "(?:page|article)\\\\/[A-Za-z0-9_-]+\\\\.html"),
    'approved article drafts are cleaned up using the same private path policy as page drafts');
$assert(str_contains($adminContent, "(\$type === 'article' ? 'article/' : '')")
    && !str_contains($adminContent, "(\$type === 'page' ? 'page/' : 'article/')"),
    'published content list links keep pages at the locale root and articles under /article/');
$assert(!str_contains($settingsContent, 'admin/multilingual-draft.php?source_id=')
    && !str_contains($settingsContent, 'پیش‌نویس‌های ترجمهٔ آمادهٔ بازبینی')
    && str_contains($draftDownload, "cms_require_permission('settings.manage')")
    && str_contains($draftDownload, 'Content-Disposition: attachment')
    && str_contains($draftDownload, 'is_link($current)')
    && !str_contains($draftDownload, "in_array(\$locale, ['ar', 'en'], true)")
    && str_contains($draftDownload, 'language.is_enabled = 1')
    && str_contains($draftDownload, 'language.is_source = 0')
    && str_contains($draftDownload, 'Cache-Control: private, no-store'),
    'language settings stay uncluttered while the private draft endpoint remains authenticated and no-store');
$assert(str_contains($translationsLanding, "/admin/settings.php?tab=languages")
    && str_contains($service, "pending_body_html_path = IF(:current_source = 1, NULL, pending_body_html_path)")
    && str_contains($service, 'cms_multilingual_purge_generated_file('),
    'translations menu opens the correct language tab and verified promotion clears and retires the private draft');
$sharedCompleteStart = strpos($service, 'function cms_multilingual_shared_translations_complete(');
$sharedCompleteEnd = is_int($sharedCompleteStart) ? strpos($service, "\nfunction ", $sharedCompleteStart + 10) : false;
$sharedCompleteSource = is_int($sharedCompleteStart) && is_int($sharedCompleteEnd)
    ? substr($service, $sharedCompleteStart, $sharedCompleteEnd - $sharedCompleteStart) : '';
$assert(!str_contains($settingsContent, 'shared-translation-panel')
    && !str_contains($settingsContent, 'shared-translation-save.php')
    && !str_contains($settingsContent, "['pages' => 0, 'articles' => 0, 'shared' => 0]")
    && str_contains($sharedTranslationSave, "cms_require_permission('settings.manage')")
    && str_contains($sharedTranslationSave, 'cms_csrf_valid')
    && str_contains($sharedTranslationSave, 'source_hash')
    && str_contains($service, 'function cms_multilingual_shared_translation_approve')
    && $sharedCompleteSource !== ''
    && str_contains($sharedCompleteSource, 'cms_multilingual_assert_target_html_localized((string) $row[\'translation\'], $locale)')
    && str_contains($service, 'function cms_multilingual_build_shared_chrome')
    && str_contains($service, 'cms_multilingual_build_shared_chrome($pdo, $locale'),
    'shared chrome is built only from approved translations that pass destination-language and digit validation');



$assert(str_contains($service, "'site:archive'") && str_contains($service, "'published/fa/blog/index.html'")
    && str_contains($service, "'site:home'") && str_contains($service, "'published/fa/index.html'"),
    'Persian blog archive and configured homepage have independent static outputs and artifact records');
$assert(str_contains($service, "INNER JOIN content_items c ON c.id = s.homepage_page_id")
    && str_contains($service, "cms_content_json_load('page', (string) \$homepage['public_id'])"),
    'the Persian root HTML is rendered from the page selected in Site Settings');

$assert(cms_multilingual_normalize_base_path('C:\\xampp\\htdocs\\akampack', 'C:\\xampp\\htdocs\\akampack', 'C:\\xampp\\htdocs') === '/akampack',
    'Windows absolute installation paths are converted to the URL path relative to the document root');
$assert(cms_multilingual_normalize_base_path('C:\\xampp\\htdocs\\akampack', 'C:\\xampp\\htdocs\\akampack', 'C:\\xampp\\htdocs\\akampack') === '',
    'Windows filesystem paths never appear in root-installed public URLs');
$assert(cms_multilingual_html_has_filesystem_urls('<a href="C:/xampp/htdocs/akampack/page/">Page</a>'),
    'legacy Windows filesystem URLs are recognized so the worker can rebuild malformed static HTML');
$assert(!cms_multilingual_html_has_filesystem_urls('<a href="/akampack/page/">Page</a><img src="media/item.webp">'),
    'valid public URLs and relative assets do not trigger unnecessary rebuilds');
$assert(cms_multilingual_normalize_base_path('/akampack') === '/akampack',
    'valid URL base paths remain unchanged');
$assert(cms_multilingual_language_display_name('en', 'fa', 'فارسی') === 'Persian'
    && cms_multilingual_language_display_name('en', 'ar', 'العربية') === 'Arabic',
    'English language switchers localize Persian and Arabic language names without leaking RTL text');
$assert(cms_multilingual_language_display_name('ar', 'fa', 'فارسی') === 'الفارسية'
    && cms_multilingual_language_display_name('ar', 'en', 'English') === 'الإنجليزية',
    'Arabic language switchers display language names in Arabic');

$assert(cms_multilingual_language_display_name('en', 'zh-CN', '中文') === 'Chinese'
    && cms_multilingual_language_display_name('fa', 'tr-TR', 'Türkçe') === 'ترکی'
    && cms_multilingual_language_display_name('ar', 'zh-CN', '中文') === 'الصينية',
    'all seeded languages have localized names in supported page languages');

$assert(str_contains($service, 'Complete the picker on archive, category and other non-entry pages too.')
    && str_contains($service, 'Missing equivalents fall back to the enabled locale homepage.')
    && str_contains($service, 'The active locale is intentionally hidden from its own language menu.')
    && str_contains($service, '$languageLinks !== []'),
    'language picker includes every ready locale on content and archive pages with homepage fallback and hides the active locale');

$assert(str_contains($service, '$translationNeedsDraft')
    && str_contains($service, 'maintenance-only queue reasons')
    && str_contains($service, 'source_meta_hash')
    && str_contains($service, 'pending_body_html_path'),
    'maintenance-only queue rebuilds do not create duplicate drafts for current verified translations');

$draftFreshnessSource = [
    'public_id' => '01HZYK7W3M6D4N8P2Q5R9T1V0A',
    'content_type' => 'page',
    'source_hash' => hash('sha256', 'source-revision-1'),
    'title' => 'عنوان صفحه',
    'slug' => 'page-slug',
    'excerpt' => 'خلاصه مقاله',
];
$draftFreshnessRelativePath = 'published/en/page/__translation-contract-test/index.html';
$draftFreshnessAbsolutePath = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR
    . str_replace('/', DIRECTORY_SEPARATOR, $draftFreshnessRelativePath);
$draftFreshnessDirectory = dirname($draftFreshnessAbsolutePath);
if (!is_dir($draftFreshnessDirectory)
    && !mkdir($draftFreshnessDirectory, 0775, true)
    && !is_dir($draftFreshnessDirectory)) {
    throw new RuntimeException('Could not create translation contract fixture directory.');
}
$draftFreshnessFingerprint = hash(
    'sha256',
    $draftFreshnessSource['source_hash'] . "\x1f" . $draftFreshnessSource['title'] . "\x1f"
        . $draftFreshnessSource['slug'] . "\x1f" . $draftFreshnessSource['excerpt']
);
if (file_put_contents(
    $draftFreshnessAbsolutePath,
    '<!-- akampack-source-fingerprint: ' . $draftFreshnessFingerprint . " -->\n<html lang=\"en\"><body>Verified translation</body></html>"
) === false) {
    throw new RuntimeException('Could not write translation contract fixture HTML.');
}
$draftFreshnessEntry = [
    'status' => 'published',
    'source_hash' => $draftFreshnessSource['source_hash'],
    'source_meta_hash' => hash('sha256', 'عنوان صفحه' . "\x1f" . 'page-slug' . "\x1f" . 'خلاصه مقاله'),
    'excerpt' => 'English summary',
    'equivalence_verified' => 1,
    'html_path' => $draftFreshnessRelativePath,
    'pending_body_html_path' => null,
];
$assert(!cms_multilingual_translation_entry_needs_draft($draftFreshnessEntry, $draftFreshnessSource, 'en'),
    'maintenance-only queue work does not reopen a current, verified translation');
if (file_put_contents($draftFreshnessAbsolutePath, '<html lang="en"><body>Legacy translation without fingerprint</body></html>') === false) {
    throw new RuntimeException('Could not write legacy translation fixture HTML.');
}
$assert(cms_multilingual_translation_entry_needs_draft($draftFreshnessEntry, $draftFreshnessSource, 'en'),
    'a published legacy translation without the current source fingerprint is queued for full review');
file_put_contents(
    $draftFreshnessAbsolutePath,
    '<!-- akampack-source-fingerprint: ' . $draftFreshnessFingerprint . " -->\n<html lang=\"en\"><body>Verified translation</body></html>"
);
$changedDraftSource = $draftFreshnessSource;
$changedDraftSource['source_hash'] = hash('sha256', 'source-revision-2');
$assert(cms_multilingual_translation_entry_needs_draft($draftFreshnessEntry, $changedDraftSource, 'en'),
    'a changed Persian source revision still creates a translation draft');
$changedDraftTitle = $draftFreshnessSource;
$changedDraftTitle['title'] = 'عنوان جدید';
$assert(cms_multilingual_translation_entry_needs_draft($draftFreshnessEntry, $changedDraftTitle, 'en'),
    'a changed source title or slug still creates a translation draft');
$changedDraftExcerpt = $draftFreshnessSource;
$changedDraftExcerpt['excerpt'] = 'خلاصهٔ به‌روزشده';
$assert(cms_multilingual_translation_entry_needs_draft($draftFreshnessEntry, $changedDraftExcerpt, 'en'),
    'a changed article excerpt creates a translation draft without depending on SEO metadata');
$missingTranslatedExcerpt = $draftFreshnessEntry;
unset($missingTranslatedExcerpt['excerpt']);
$assert(cms_multilingual_translation_entry_needs_draft($missingTranslatedExcerpt, $draftFreshnessSource, 'en'),
    'legacy published entries without a translated excerpt are queued once for excerpt translation');
@unlink($draftFreshnessAbsolutePath);
@rmdir($draftFreshnessDirectory);

$testPrivateRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'akampack-translation-contract-' . bin2hex(random_bytes(6));
if (!mkdir($testPrivateRoot, 0770, true)) throw new RuntimeException('Cannot create private translation test root.');
define('CMS_PRIVATE_PATH', $testPrivateRoot);
$pendingRelativePath = 'modules/multilingual/translations/en/page/' . $draftFreshnessSource['public_id'] . '.html';
$pendingDirectory = $testPrivateRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, dirname($pendingRelativePath));
if (!mkdir($pendingDirectory, 0770, true)) throw new RuntimeException('Cannot create pending translation test directory.');
$pendingFingerprint = hash('sha256', $draftFreshnessSource['source_hash'] . "\x1f" . $draftFreshnessSource['title'] . "\x1f" . $draftFreshnessSource['slug'] . "\x1f" . $draftFreshnessSource['excerpt']);
$pendingFile = $testPrivateRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $pendingRelativePath);
file_put_contents($pendingFile, '<!-- akampack-source-fingerprint: ' . $pendingFingerprint . ' -->' . "\n" . '<!doctype html><html lang="en"><body>Reviewed draft</body></html>');
$pendingDraftEntry = $draftFreshnessEntry;
$pendingDraftEntry['status'] = 'draft';
$pendingDraftEntry['pending_body_html_path'] = $pendingRelativePath;
$assert(!cms_multilingual_translation_entry_needs_draft($pendingDraftEntry, $draftFreshnessSource, 'en'),
    'an existing current private translation draft is preserved during maintenance rebuilds');
file_put_contents($pendingFile, '<!-- akampack-source-fingerprint: ' . str_repeat('b', 64) . ' -->' . "\n" . '<!doctype html><html lang="en"></html>');
$assert(cms_multilingual_translation_entry_needs_draft($pendingDraftEntry, $draftFreshnessSource, 'en'),
    'a pending draft with an obsolete source fingerprint is rebuilt');
unlink($pendingFile);
$cleanupDirectory = $pendingDirectory;
while ($cleanupDirectory !== $testPrivateRoot && str_starts_with($cleanupDirectory, $testPrivateRoot . DIRECTORY_SEPARATOR)) {
    if (is_dir($cleanupDirectory) && !is_link($cleanupDirectory)) rmdir($cleanupDirectory);
    $cleanupDirectory = dirname($cleanupDirectory);
}
rmdir($testPrivateRoot);

$assert(cms_multilingual_translation_preserves_protected_tokens('بازدید شماره 2 و LDPE', 'Visit number 2 and LDPE', 'en'),
    'English output preserves technical codes and uses ASCII digits');

$assert(cms_multilingual_translation_preserves_protected_tokens('فیلم LLDPE', 'فيلم LLDPE', 'ar')
    && !cms_multilingual_translation_preserves_protected_tokens('فیلم LLDPE', 'فيلمLLDPE', 'ar')
    && !cms_multilingual_translation_preserves_protected_tokens('فیلم PE', 'فيلمPE', 'ar'),
    'Arabic translations keep whitespace between Arabic words and Latin technical codes');
$assert(!cms_multilingual_translation_preserves_protected_tokens('بازدید شماره 2', 'Visit number ۲', 'en'),
    'English output rejects Persian digits');
$assert(cms_multilingual_translation_preserves_protected_tokens('ضخامت ۲۵ میکرون', 'سماكة 25 ميكرون', 'ar')
    && cms_multilingual_translation_preserves_protected_tokens('ضخامت ۲۵ میکرون', 'Толщина 25 МИКРОН', 'ru')
    && cms_multilingual_translation_preserves_protected_tokens('ضخامت ۲۵ میکرون', 'Épaisseur 25 micromètres', 'fr-FR')
    && cms_multilingual_translation_preserves_protected_tokens('ضخامت ۲۵ میکرون', 'Kalınlık 25 mikrometre', 'tr-TR')
    && cms_multilingual_translation_preserves_protected_tokens('ضخامت ۲۵ میکرون', '厚度 25 微米', 'zh-CN'),
    'Arabic, English-family, Russian, French, Turkish and Chinese outputs preserve numeric values with Latin digits and localized measurement units');
$assert(!cms_multilingual_translation_preserves_protected_tokens('ضخامت ۲۵ میکرون', 'Толщина ۲۵ микрон', 'ru'),
    'Russian output rejects Persian and Arabic-Indic digits');
$assert(!cms_multilingual_translation_preserves_protected_tokens('ضخامت ۲۵ میکرون', 'Толщина २५ микрон', 'ru'),
    'Russian output rejects every non-ASCII decimal digit, not only Persian and Arabic-Indic forms');
$assert(!cms_multilingual_translation_preserves_protected_tokens('ضخامت ۲۵ میکرون', 'Thickness 30 microns', 'en'),
    'translation cannot alter source numeric values');
$assert(!cms_multilingual_translation_preserves_protected_tokens('مواد LDPE', 'Material HDPE', 'en'),
    'translation cannot replace a protected polymer code');
$assert(cms_multilingual_translation_is_source_copy('عنوان فارسی', 'عنوان فارسی', 'en'),
    'untranslated Persian source copy is rejected for English');
$assert(cms_multilingual_translation_is_source_copy('عنوان فارسی', 'عنوان فارسی', 'ar'),
    'untranslated Persian source copy is rejected for Arabic');
$assert(!cms_multilingual_translation_is_source_copy('متوسط', 'متوسط', 'ar'),
    'valid shared Arabic spelling remains allowed for Arabic');

$sourceHtml = '<header class="site"><nav><a href="/page/">خانه</a></nav></header><main><section class="hero"><h1>عنوان فارسی</h1><p>بیش از ۲۵۰٪ با LDPE</p><img src="/media/a.webp" alt="تصویر فارسی"><a href="/page/">پیوند</a></section></main><footer class="site"><p>تماس</p></footer>';
$targetHtml = '<header class="site"><nav><a href="/page/">Home</a></nav></header><main><section class="hero"><h1>English title</h1><p>More than 250% with LDPE</p><img src="/media/a.webp" alt="Product image"><a href="/page/">Link</a></section></main><footer class="site"><p>Contact</p></footer>';
$sourceSignature = cms_multilingual_html_protected_signature($sourceHtml, 'en');
$targetSignature = cms_multilingual_html_protected_signature($targetHtml, 'en');
$assert($sourceSignature['structure'] === $targetSignature['structure'],
    'direct HTML translation preserves tag hierarchy, classes, asset sources and element structure');

$mediaSourceHtml = '<main><picture><source srcset="/media/a.webp 1x, /media/a@2x.webp 2x" type="image/webp"><img src="/media/a.webp" srcset="/media/a.webp 1x, /media/a@2x.webp 2x" data-src="/media/lazy.webp" alt="تصویر"></picture><video poster="/media/poster.webp"><source src="/media/movie.mp4" type="video/mp4"></video><div style="background-image:url(/media/background.webp)"></div></main>';
$mediaTargetHtml = '<main><picture><source srcset="/media/a.webp 1x, /media/a@2x.webp 2x" type="image/webp"><img src="/media/a.webp" srcset="/media/a.webp 1x, /media/a@2x.webp 2x" data-src="/media/lazy.webp" alt="Image"></picture><video poster="/media/poster.webp"><source src="/media/movie.mp4" type="video/mp4"></video><div style="background-image:url(/media/background.webp)"></div></main>';
$mediaSourceSignature = cms_multilingual_html_protected_signature($mediaSourceHtml, 'en');
$mediaTargetSignature = cms_multilingual_html_protected_signature($mediaTargetHtml, 'en');
$assert($mediaSourceSignature['structure'] === $mediaTargetSignature['structure']
    && $mediaSourceSignature['tokens'] === $mediaTargetSignature['tokens'],
    'translation preserves exact src, srcset, data-src, poster, source and CSS background media paths');
$changedMediaTargetHtml = str_replace('/media/a@2x.webp', '/media/other.webp', $mediaTargetHtml);
$changedMediaSignature = cms_multilingual_html_protected_signature($changedMediaTargetHtml, 'en');
$assert($mediaSourceSignature !== $changedMediaSignature,
    'translation rejects changed responsive media URLs even when the primary image URL is unchanged');
cms_multilingual_assert_html_translation_structure($sourceHtml, $targetHtml, 'en');
$assert(true, 'direct HTML structure validator accepts translated text while preserving markup and protected values');

cms_multilingual_assert_html_root_attributes_preserved('<!doctype html><html lang="fa" dir="rtl"><body></body></html>', '<!doctype html><html lang="en" dir="ltr"><body></body></html>', 'en');
$assert(true, 'English HTML changes only root lang and dir to the expected LTR values');
$rootAttributeChangeRejected = false;
try {
    cms_multilingual_assert_html_root_attributes_preserved(
        '<!doctype html><html lang="fa" dir="rtl"><body></body></html>',
        '<!doctype html><html lang="en" dir="ltr" class="changed"><body></body></html>',
        'en'
    );
} catch (DomainException) {
    $rootAttributeChangeRejected = true;
}
$assert($rootAttributeChangeRejected, 'translated HTML cannot add or change non-language root attributes');
$wrongRootDirectionRejected = false;
try {
    cms_multilingual_assert_html_root_attributes_preserved(
        '<!doctype html><html lang="fa" dir="rtl"><body></body></html>',
        '<!doctype html><html lang="en" dir="rtl"><body></body></html>',
        'en'
    );
} catch (DomainException) {
    $wrongRootDirectionRejected = true;
}
$assert($wrongRootDirectionRejected, 'translated HTML root direction must match the target locale');

$markerFingerprint = str_repeat('a', 64);
$leadingMarkerHtml = '<!-- akampack-source-fingerprint: ' . $markerFingerprint . " -->\n<!doctype html><html lang=\"en\" dir=\"ltr\"></html>";
$misplacedMarkerHtml = '<!doctype html><!-- akampack-source-fingerprint: ' . $markerFingerprint . " --><html lang=\"en\" dir=\"ltr\"></html>";
$whitespacePrefixedMarkerHtml = "\n" . $leadingMarkerHtml;
$assert(cms_multilingual_has_leading_source_fingerprint_marker($leadingMarkerHtml, $markerFingerprint)
    && !cms_multilingual_has_leading_source_fingerprint_marker($misplacedMarkerHtml, $markerFingerprint)
    && !cms_multilingual_has_leading_source_fingerprint_marker($whitespacePrefixedMarkerHtml, $markerFingerprint),
    'temporary HTML must keep its exact source fingerprint marker at the beginning of the document');
$sourceShellHtml = '<!doctype html><html lang="fa" dir="rtl"><body><!--KAVEH_SHARED_HEADER--><main><p>متن فارسی</p></main><!--KAVEH_SHARED_FOOTER--></body></html>';
$targetShellHtml = '<!doctype html><html lang="en" dir="ltr"><body><!--KAVEH_SHARED_HEADER--><main><p>English text</p></main><!--KAVEH_SHARED_FOOTER--></body></html>';
cms_multilingual_assert_html_translation_structure($sourceShellHtml, $targetShellHtml, 'en');
$assert(true, 'published HTML with shared header/footer placeholders is accepted without requiring duplicated semantic chrome');
$missingFooterPlaceholderRejected = false;
try {
    cms_multilingual_assert_html_translation_structure(
        $sourceShellHtml,
        str_replace('<!--KAVEH_SHARED_FOOTER-->', '', $targetShellHtml),
        'en'
    );
} catch (DomainException) {
    $missingFooterPlaceholderRejected = true;
}
$assert($missingFooterPlaceholderRejected, 'shared chrome placeholders cannot be dropped from a translation');

$sourceExcerptHtml = '<!doctype html><html lang="fa" dir="rtl"><body><!--KAVEH_SHARED_HEADER--><main data-translation-excerpt="خلاصه فارسی"><p>متن فارسی</p></main><!--KAVEH_SHARED_FOOTER--></body></html>';
$targetExcerptHtml = '<!doctype html><html lang="en" dir="ltr"><body><!--KAVEH_SHARED_HEADER--><main data-translation-excerpt="English summary"><p>English text</p></main><!--KAVEH_SHARED_FOOTER--></body></html>';
$draftExcerptShell = '<!doctype html><html lang="en" dir="ltr"><body><!--KAVEH_SHARED_HEADER--><main data-translation-excerpt="Old summary"><p>Existing translation</p></main><!--KAVEH_SHARED_FOOTER--></body></html>';
$refreshedExcerptDraft = cms_multilingual_set_translation_excerpt_source($draftExcerptShell, $sourceExcerptHtml);
$assert(cms_multilingual_extract_translation_excerpt($refreshedExcerptDraft) === 'خلاصه فارسی',
    'new source excerpt replaces the old translated excerpt in a fresh draft');
$oversizedExcerptRejected = false;
try {
    cms_multilingual_extract_translation_excerpt(
        '<main data-translation-excerpt="' . str_repeat('x', 1001) . '"></main>'
    );
} catch (DomainException) {
    $oversizedExcerptRejected = true;
}
$assert($oversizedExcerptRejected, 'translated excerpts respect the database field length limit');
cms_multilingual_assert_html_translation_structure($sourceExcerptHtml, $targetExcerptHtml, 'en');
$copiedExcerptRejected = false;
try {
    cms_multilingual_assert_html_translation_structure(
        $sourceExcerptHtml,
        str_replace('English summary', 'خلاصه فارسی', $targetExcerptHtml),
        'en'
    );
} catch (DomainException) {
    $copiedExcerptRejected = true;
}
$assert($copiedExcerptRejected, 'an unchanged Persian excerpt cannot be published in a target locale');
$assert($sourceSignature['tokens'] === $targetSignature['tokens'],
    'direct HTML translation preserves protected numeric and technical tokens');
$assert(cms_multilingual_custom_html_has_root_tag('<header class="site"><nav>Menu</nav></header>', 'header'),
    'custom shared header remains identifiable as a semantic root');
$slotHtml = cms_multilingual_custom_html_ensure_switcher_slot('<header><nav>Menu</nav></header>');
$assert(str_contains($slotHtml, '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->'),
    'language switcher slot remains available in shared custom HTML');

$rejectedPersian = false;
try { cms_multilingual_assert_target_html_localized('<main><h1>عنوان فارسی</h1></main>', 'en'); }
catch (DomainException) { $rejectedPersian = true; }
$assert($rejectedPersian, 'published English HTML cannot retain visible Persian text');
$rejectedDigits = false;
try { cms_multilingual_assert_target_html_localized('<main><p>Product ۲۵۰</p></main>', 'en'); }
catch (DomainException) { $rejectedDigits = true; }
$assert($rejectedDigits, 'published English HTML cannot retain Persian or Arabic-Indic digits');
$rejectedArabicDigits = false;
try { cms_multilingual_assert_target_html_localized('<main><h1>عنوان عربي ٢٥</h1></main>', 'ar'); }
catch (DomainException) { $rejectedArabicDigits = true; }
$assert($rejectedArabicDigits, 'published Arabic HTML must use Latin digits instead of Arabic-Indic digits');
$rejectedRussianDigits = false;
try { cms_multilingual_assert_target_html_localized('<main><h1>Заголовок ۲۵</h1></main>', 'ru'); }
catch (DomainException) { $rejectedRussianDigits = true; }
$assert($rejectedRussianDigits, 'published Russian HTML must use Latin digits instead of Persian digits');
$rejectedNonAsciiDigits = false;
try { cms_multilingual_assert_target_html_localized('<main><h1>Заголовок २५</h1></main>', 'ru'); }
catch (DomainException) { $rejectedNonAsciiDigits = true; }
$assert($rejectedNonAsciiDigits, 'published target HTML rejects all non-ASCII decimal digits');
cms_multilingual_assert_target_html_localized('<main><h1>English title</h1><p>Product 250 and LDPE</p></main>', 'en');
cms_multilingual_assert_target_html_localized('<main><h1>عنوان عربي 25</h1><p>منتج LDPE</p></main>', 'ar');
cms_multilingual_assert_target_html_localized('<main><h1>Русский заголовок 25</h1></main>', 'ru');
$accessibilitySourceHtml = '<main><svg aria-label="برچسب فارسی"><title>عنوان SVG فارسی</title><desc>شرح SVG فارسی</desc></svg><textarea placeholder="راهنمای فارسی">متن پیش‌فرض فارسی</textarea><noscript>جاوااسکریپت غیرفعال است</noscript><button aria-description="شرح دکمه فارسی" data-tooltip="راهنمای فارسی" data-bs-title="عنوان راهنمای فارسی">ارسال</button><select><optgroup label="گروه فارسی"><option value="x">گزینه فارسی</option></optgroup></select><input type="submit" value="ارسال فارسی"><input type="hidden" value="technical-token"></main>';
$accessibilityTextNodes = cms_multilingual_html_text_transform($accessibilitySourceHtml);
$accessibilityAttributeNodes = cms_multilingual_html_attribute_transform($accessibilitySourceHtml);
$accessibilityRejected = false;
try { cms_multilingual_assert_target_html_localized($accessibilitySourceHtml, 'en'); }
catch (DomainException) { $accessibilityRejected = true; }
$inputValueNodes = array_values(array_filter(
    $accessibilityAttributeNodes['nodes'],
    static fn (array $node): bool => ($node['attribute'] ?? '') === 'value'
));
$accessibilityAttributeNames = array_column($accessibilityAttributeNodes['nodes'], 'attribute');
$assert(count($accessibilityTextNodes['nodes']) >= 6
    && count($accessibilityAttributeNodes['nodes']) >= 7
    && in_array('data-bs-title', $accessibilityAttributeNames, true)
    && in_array('label', $accessibilityAttributeNames, true)
    && count($inputValueNodes) === 1
    && ($inputValueNodes[0]['source'] ?? '') === 'ارسال فارسی'
    && $accessibilityRejected,
    'SVG title/description, textarea and noscript text plus accessibility/data tooltip attributes are included in translation validation');
$visibleInputSourceSignature = cms_multilingual_html_protected_signature('<input type="submit" value="ارسال">', 'en');
$visibleInputTargetSignature = cms_multilingual_html_protected_signature('<input type="submit" value="Send">', 'en');
$hiddenInputSourceSignature = cms_multilingual_html_protected_signature('<input type="hidden" value="secret-id">', 'en');
$hiddenInputChangedSignature = cms_multilingual_html_protected_signature('<input type="hidden" value="changed-id">', 'en');
$assert($visibleInputSourceSignature['structure'] === $visibleInputTargetSignature['structure']
    && $hiddenInputSourceSignature['structure'] !== $hiddenInputChangedSignature['structure'],
    'visible input values are translatable while hidden technical input values remain structurally protected');

foreach (['cms_multilingual_collect_segments', 'cms_multilingual_apply_segment_memory',
    'cms_multilingual_export_package', 'cms_multilingual_import_package',
    'cms_multilingual_export_bundle', 'cms_multilingual_import_bundle'] as $retired) {
    $assert(!str_contains($service, 'function ' . $retired . '('),
        'retired JSON/segment-memory helper is absent: ' . $retired);
}
$assert(!str_contains($service, 'mod_multilingual_segment_memory')
    && !str_contains($service, 'mod_multilingual_translation_jobs'),
    'HTML validation has no dependency on legacy translation memory or provider job tables');

$integrityReportPath = dirname(__DIR__, 3) . '/admin/multilingual-integrity.php';
$integrityReport = is_file($integrityReportPath) ? (string) file_get_contents($integrityReportPath) : '';
$assert($integrityReport !== ''
    && str_contains($integrityReport, "['GET', 'HEAD']")
    && str_contains($integrityReport, "cms_require_permission('settings.manage')")
    && str_contains($integrityReport, 'cms_multilingual_shared_sources($pdo)')
    && str_contains($integrityReport, 'FROM mod_multilingual_shared WHERE locale = :locale')
    && str_contains($integrityReport, 'cms_multilingual_assert_target_html_localized($html, $locale)')
    && str_contains($integrityReport, 'cms_multilingual_locale_direction($locale)')
    && str_contains($integrityReport, 'cms_multilingual_html_source_identity($html)')
    && str_contains($integrityReport, "'source_examined' => 0")
    && str_contains($integrityReport, "'issues' => []")
    && str_contains($integrityReport, 'موارد نیازمند رسیدگی')
    && str_contains($integrityReport, 'حداکثر ۱۰۰ مورد نخست')
    && str_contains($integrityReport, "'id' => (string) (\$source['public_id'] ?? '')")
    && !str_contains($integrityReport, 'cms_multilingual_build_shared_chrome(')
    && !str_contains($integrityReport, 'cms_multilingual_build_locale_map(')
    && !str_contains($integrityReport, 'cms_multilingual_queue_locale_refresh(')
    && !str_contains($integrityReport, 'INSERT INTO ')
    && !str_contains($integrityReport, 'UPDATE ')
    && !str_contains($integrityReport, 'DELETE FROM '),
    'multilingual integrity report is permission-protected, GET/HEAD-only, validates current outputs and never runs mutating builders or SQL');
$adminLayout = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/layout-start.php');
$adminSettings = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/settings.php');
$assert(str_contains($adminLayout, "'/admin/multilingual-integrity.php'")
    && str_contains($adminSettings, "'/admin/multilingual-integrity.php'"),
    'multilingual integrity report is reachable from the admin navigation and language settings');

$syncStart = strpos($service, 'function cms_multilingual_sync_published_html_to_github(');
$syncEnd = $syncStart === false ? false : strpos($service, "\\nfunction ", $syncStart + 10);
$syncSource = $syncStart === false ? '' : substr($service, $syncStart, $syncEnd === false ? null : $syncEnd - $syncStart);
$publicPutPosition = strpos($syncSource, '$publishedWritten = cms_github_workspace_request(\'PUT\', $publishedRemotePath');
$localWritePosition = strpos($syncSource, 'cms_multilingual_write_html($directory, \'index.html\'');
$dbPromotionPosition = strpos($syncSource, '$updateTargetHash->execute([');
$draftCleanupPosition = strpos($syncSource, 'cms_multilingual_purge_generated_file(');
$assert($publicPutPosition !== false && $localWritePosition !== false && $dbPromotionPosition !== false
    && $publicPutPosition < $localWritePosition
    && $localWritePosition < $dbPromotionPosition
    && ($draftCleanupPosition === false || $dbPromotionPosition < $draftCleanupPosition)
    && str_contains($syncSource, 'Only after GitHub confirms the canonical HTML may local publication proceed')
    && str_contains($syncSource, 'remote artifact is now authoritative'),
    'canonical GitHub publication is confirmed before local HTML, database promotion and draft cleanup, leaving a failed remote write retryable');

$publicationWorkStart = strpos($service, 'function cms_multilingual_publish_source_translation_work(');
$publicationWorkEnd = $publicationWorkStart === false ? false : strpos($service, "\\nfunction ", $publicationWorkStart + 10);
$publicationWork = $publicationWorkStart === false ? '' : substr(
    $service,
    $publicationWorkStart,
    $publicationWorkEnd === false ? null : $publicationWorkEnd - $publicationWorkStart
);
$repositorySource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/content_repository.php');
$legacyReviewStart = strpos($service, 'function cms_multilingual_translation_entry_needs_draft');
$legacyReviewEnd = $legacyReviewStart === false ? false : strpos($service, "\nfunction ", $legacyReviewStart + 10);
$legacyReview = $legacyReviewStart === false ? '' : substr(
    $service,
    $legacyReviewStart,
    $legacyReviewEnd === false ? null : $legacyReviewEnd - $legacyReviewStart
);
$assert($legacyReview !== ''
    && str_contains($legacyReview, 'cms_multilingual_has_leading_source_fingerprint_marker($publishedHtml, $fingerprint)')
    && str_contains($legacyReview, '!$publishedHtmlHasCurrentFingerprint')
    && str_contains($service, '$needsLegacyTranslationReview = is_array($entry)')
    && str_contains($service, '&& !$publishedHtmlHasCurrentFingerprint;')
    && str_contains($service, 'Never certify an old translation by'),
    'legacy published HTML without the current source fingerprint is queued for a fresh private translation review, never auto-certified');

$assert($publicationWork !== ''
    && str_contains($publicationWork, 'cms_multilingual_build_source_entry($pdo, $sourceId)')
    && str_contains($publicationWork, 'cms_multilingual_publish_translation_notices($pdo, $sourceId)')
    && str_contains($publicationWork, 'cms_multilingual_build_locale_map($pdo)')
    && str_contains($repositorySource, 'cms_content_repository_queue_multilingual_publication')
    && substr_count($repositorySource, 'cms_content_repository_queue_multilingual_publication($pdo,') >= 3,
    'new and revised published content mirrors its Persian HTML to enabled locales, creates translation DB work, and keeps locale readiness maps in sync');

$githubAdminPath = dirname(__DIR__, 3) . '/admin/github.php';
$githubAdmin = is_file($githubAdminPath) ? file_get_contents($githubAdminPath) : false;
$translationSendStart = is_string($githubAdmin)
    ? strpos($githubAdmin, '$action === \'publish_translation_notices\'')
    : false;
$translationSendEnd = $translationSendStart === false
    ? false
    : strpos($githubAdmin, '$action === \'publish_queued_orders\'', $translationSendStart + 10);
$translationSend = $translationSendStart === false
    ? ''
    : substr($githubAdmin, $translationSendStart, $translationSendEnd === false ? null : $translationSendEnd - $translationSendStart);
$assert($translationSend !== ''
    && str_contains($translationSend, 'EXISTS (')
    && str_contains($translationSend, 'FROM mod_multilingual_translation_notices notice')
    && str_contains($translationSend, '$legacyReviewCandidates')
    && str_contains($translationSend, 'cms_multilingual_translation_entry_needs_draft($candidate, $candidateSource, $candidateLocale)')
    && str_contains($translationSend, '$missingEntryCandidates'),
    'GitHub translation-only send finds pending notices, legacy published HTML missing the current fingerprint, and source/locale pairs without entries without involving other order types');

$dashboardReviewStart = is_string($githubAdmin) ? strpos($githubAdmin, '$reviewQuery =') : false;
$dashboardReviewEnd = $dashboardReviewStart === false
    ? false
    : strpos($githubAdmin, '$languageReviewsByLocale =', $dashboardReviewStart + 10);
$dashboardReview = $dashboardReviewStart === false
    ? ''
    : substr($githubAdmin, $dashboardReviewStart, $dashboardReviewEnd === false ? null : $dashboardReviewEnd - $dashboardReviewStart);
$assert($dashboardReview !== ''
    && str_contains($dashboardReview, '$legacyReviewQuery')
    && str_contains($dashboardReview, 'cms_multilingual_translation_entry_needs_draft(')
    && str_contains($dashboardReview, '$missingEntryReviewQuery'),
    'GitHub dashboard review counts include legacy published HTML and source/locale pairs without entries so the translation Send action remains available');

fwrite(STDOUT, 'Multilingual HTML validation contract tests passed (' . $assertions . " assertions).\n");
