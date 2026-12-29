<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$packageSource = (string) file_get_contents($root . '/package_service.php');
$orderSource = (string) file_get_contents($root . '/order-chatgpt.php');
$reviewSource = (string) file_get_contents($root . '/review_service.php');
$editorAuditSource = (string) file_get_contents($root . '/editor_audit.php');
$runtimeSeoSource = (string) file_get_contents(dirname(__DIR__, 2) . '/app/seo.php');
$sitemapEndpointSource = (string) file_get_contents(dirname(__DIR__, 2) . '/sitemap.php');
$rewriteSource = (string) file_get_contents(dirname(__DIR__, 2) . '/.htaccess');
$auditSource = (string) file_get_contents($root . '/audit_service.php');
$automationSource = (string) file_get_contents(dirname(__DIR__, 2) . '/app/order_chatgpt_automation.php');
$repositorySource = (string) file_get_contents(dirname(__DIR__, 2) . '/app/content_repository.php');
$adminSource = (string) file_get_contents(dirname(__DIR__, 2) . '/admin/seo.php');
$contentEditorSource = (string) file_get_contents(dirname(__DIR__, 2) . '/admin/content-edit.php');
$editorScriptSource = (string) file_get_contents(dirname(__DIR__, 2) . '/admin/assets/seo-audit.js');
$workerSource = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/order-chatgpt-worker.php');
foreach (['packageSource', 'orderSource', 'reviewSource', 'editorAuditSource', 'runtimeSeoSource', 'sitemapEndpointSource', 'rewriteSource', 'auditSource', 'automationSource', 'repositorySource', 'adminSource', 'contentEditorSource', 'editorScriptSource', 'workerSource'] as $sourceName) {
    if (is_string($$sourceName)) $$sourceName = str_replace("\r\n", "\n", $$sourceName);
}
$visibilityPanelPosition = strpos($adminSource, '<h2>حضور در موتورهای جست‌وجو</h2>');
$mainClosePosition = strrpos($adminSource, '</main>');
$assert($visibilityPanelPosition !== false && $mainClosePosition !== false && $visibilityPanelPosition < $mainClosePosition,
    'search visibility settings are rendered at the bottom of the SEO page');
$assert(!str_contains($adminSource, 'با فعال‌کردن این گزینه، صفحات عمومی سایت'),
    'the long search visibility explanation is removed from the SEO page');

$assert(str_contains($adminSource, 'grid-template-columns:repeat(5,minmax(0,1fr))'),
    'SEO content score cards use five desktop columns');
$assert(str_contains($adminSource, '<h2>وضعیت گزارش گوگل</h2>')
    && !str_contains($adminSource, 'وضعیت کلیدواژه‌های گزارش گوگل'),
    'Google report section uses the shorter heading');
$assert(!str_contains($adminSource, 'شناسه گزارش:')
    && !str_contains($adminSource, 'seo-google-limitations')
    && !str_contains($adminSource, 'تمام عبارت‌های موجود در جدیدترین گزارش ذخیره‌شده نمایش داده می‌شوند'),
    'internal snapshot identifier and Google report caveats are omitted from the SEO dashboard');
$assert(str_contains($adminSource, 'action" value="enqueue_editor_audits"')
    && str_contains($adminSource, 'action" value="enqueue_page_seo_orders"'),
    'manual SEO enqueue controls remain available because these actions are not automatically triggered by publishing');
$orderSchema = json_decode((string) file_get_contents($root . '/order.schema.json'), true, 32, JSON_THROW_ON_ERROR);
$deliverySchema = json_decode((string) file_get_contents($root . '/delivery.schema.json'), true, 32, JSON_THROW_ON_ERROR);
$assert(in_array('brand_reference', $orderSchema['required'] ?? [], true) && in_array('brand_reference', $orderSchema['properties']['task']['required'] ?? [], true) && isset($orderSchema['properties']['brand_reference']['properties']['entrypoint']) && isset($orderSchema['properties']['task']['properties']['brand_reference']['properties']['entrypoint']), 'SEO order schema requires the central brand reference at root and inside task');

$assert(str_contains($orderSource, '$remoteOrderPath = cms_order_chatgpt_remote_order_path(\'seo\', \'orders\'') && str_contains($orderSource, '$remotePackageHash = $remoteOrder[\'package_sha256\'] ?? null'), 'SEO delivery import recovers the original package hash from the authoritative remote order when the private summary lacks it');
$assert(str_contains($orderSource, 'cms_order_chatgpt_remote_record_belongs_to_site($delivery)') && str_contains($orderSource, 'hash_equals($expectedPackageHash, $delivery[\'source_package_sha256\'])'), 'SEO delivery import validates installation identity and the exact source package hash');
$assert(str_contains($orderSource, "'package_sha256' => \$packageHash"), 'automatic SEO order creation persists its package hash in the private local order summary');
$assert(str_contains($orderSource, 'function cms_seo_with_automation_order_lock(callable $callback)')
    && str_contains($orderSource, "DIRECTORY_SEPARATOR . 'seo-automation.lock'")
    && str_contains($orderSource, 'flock($handle, LOCK_EX)')
    && str_contains($orderSource, 'cms_seo_create_auto_chatgpt_order_unlocked($pdo, $contentId, $actorId)'),
    'automatic SEO order deduplication and creation are serialized under one exclusive lock');
$assert(str_contains($workerSource, " . '/worker.lock'")
    && str_contains($workerSource, 'flock($lock, LOCK_EX | LOCK_NB)')
    && str_contains($workerSource, 'cms_order_chatgpt_process_auto_events($workerPdo, 50)'),
    'the CLI worker prevents overlapping queue processors while keeping event batches bounded');
$assert(str_contains($packageSource, 'WHERE status = \'published\''), 'SEO packages contain published content only');
$assert(str_contains($packageSource, '?array $targetIds = null'), 'SEO packages support scoped content batches');
$assert(str_contains($packageSource, "'site_inventory' => \$siteInventory"), 'SEO packages carry the site-wide internal destination inventory');
$assert(str_contains($packageSource, 'content_operations'), 'SEO package instructions require structured content proposals');
$assert(str_contains($packageSource, "['topic_candidates'] = array_slice(\$candidates, 0, 5)"), 'SEO packages include bounded lexical topic-overlap candidates');
$assert(str_contains($packageSource, 'count($topicOwners[$token] ?? []) < 100'), 'SEO topic indexing caps common-term fanout for large sites');
$assert(str_contains($packageSource, "'build_duration_ms' =>") && str_contains($packageSource, "'package_bytes_before_metrics' =>"), 'SEO packages expose bounded build-time and payload-size diagnostics');
$assert(str_contains($orderSource, "!== 'published'"), 'automatic SEO orders reject draft content');
$assert(str_contains($orderSource, "'content_operations' => []"), 'single-content SEO orders accept structured link and alt proposals');
$assert(str_contains($automationSource, "'published_content'"), 'publication events are distinct from ordinary content saves');
$assert(str_contains($repositorySource, "'publication:' . (string) \$source['hash']"), 'publishing from the editor emits a first-publication event');
$assert(str_contains($repositorySource, "'publication:' . \$expectedHash"), 'publishing through the publish-state action emits a first-publication event');
$assert(str_contains($reviewSource, 'intdiv($count, 10)') && str_contains($reviewSource, "'auto_batch_enabled' => false"), 'publication counters remain compatible while hidden automatic reviews stay disabled');
$assert(str_contains($reviewSource, 'function cms_seo_review_schedule_periodic') && str_contains($reviewSource, "return ['status' => 'disabled', 'due' => false];") && str_contains($workerSource, 'cms_seo_review_schedule_periodic(14)'), 'the legacy periodic site-wide review scheduler is safely disabled');
$assert(str_contains($reviewSource, 'flock($lock, LOCK_EX)'), 'publication counting waits for its lock instead of silently losing a successful publish event');
$assert(str_contains($reviewSource, "'recent_10'"), 'automatic batch review targets ten recent publications');
$assert(str_contains($reviewSource, 'array_slice($targetIds, $offset, 10)'), 'full-site reviews are processed in bounded ten-content batches');
$assert(str_contains($reviewSource, 'cms_seo_review_settings_save') && str_contains($reviewSource, "'auto_batch_enabled' => false"), 'automatic SEO review settings cannot silently re-enable site-wide AI scans');
$assert(str_contains($reviewSource, 'awaiting_deliveries') && str_contains($reviewSource, 'next_offset'), 'large SEO reviews resume in bounded worker batches and track delivery completion');
$assert(str_contains($reviewSource, "\$jobLockPath = \$path . '.lock'") && str_contains($reviewSource, 'flock($jobLock, LOCK_EX | LOCK_NB)'), 'SEO review jobs are claimed with exclusive per-job worker locks');
$assert(str_contains($reviewSource, 'pending_approval') && str_contains($reviewSource, 'cms_content_json_save'), 'content edits are held for explicit approval and saved as immutable revisions');
$assert(str_contains($reviewSource, 'pending_auto_apply') && str_contains($reviewSource, "['confidence'] >= 0.98"), 'only high-confidence internal-link proposals enter the automatic fix queue');
$assert(str_contains($reviewSource, 'cms_seo_process_auto_content_changes'), 'the worker has a bounded automatic SEO content-fix processor');
$assert(str_contains($reviewSource, 'cms_seo_external_link_check') && str_contains($auditSource, 'FILTER_FLAG_NO_PRIV_RANGE'), 'external link replacement requires a reachable public destination and private-network SSRF checks');
$externalProbeStart = strpos($auditSource, 'function cms_seo_external_link_check(');
$externalProbeEnd = strpos($auditSource, 'function cms_seo_external_link_check_batch(', (int)$externalProbeStart);
$externalProbeSource = $externalProbeStart !== false && $externalProbeEnd !== false ? substr($auditSource, $externalProbeStart, $externalProbeEnd - $externalProbeStart) : '';
$assert(str_contains($externalProbeSource, '$rawHost !== $host') && strpos($externalProbeSource, '$rawHost !== $host') < strpos($externalProbeSource, 'dns_get_record'), 'external SEO link probes reject trailing-dot hostnames before DNS resolution so the pinned cURL hostname cannot diverge');
$assert(str_contains($externalProbeSource, 'FILTER_VALIDATE_DOMAIN') && str_contains($externalProbeSource, 'FILTER_FLAG_HOSTNAME') && strpos($externalProbeSource, 'FILTER_VALIDATE_DOMAIN') < strpos($externalProbeSource, 'dns_get_record'), 'external SEO link probes reject malformed DNS hostnames before resolution');
$assert(strpos($externalProbeSource, '$url = (string) $parsed[\'url\']') < strpos($externalProbeSource, '$parts = parse_url($url)') && strpos($externalProbeSource, '$parts = parse_url($url)') < strpos($externalProbeSource, '$handle = curl_init($url)'), 'external SEO probes parse and request the normalized URL returned by the URL validator');
$assert(strpos($externalProbeSource, '$rawHost !== $host') < strpos($externalProbeSource, "!function_exists('curl_init')"), 'external SEO host validation runs even when the network checker is unavailable');
$assert(str_contains($reviewSource, 'manual_operations') && str_contains($adminSource, 'approve_content_changes'), 'higher-risk SEO text and external-link changes remain subject to human approval');

$assert(str_contains($packageSource, 'external_link_checks'), 'SEO review packages include external link reachability evidence');
$seoValidationStart = strpos($packageSource, "foreach (['title' => 255, 'description' => 1000, 'keyword' => 255]");
$seoValidationEnd = strpos($packageSource, '$lookup->execute', (int) $seoValidationStart);
$seoValidationSource = $seoValidationStart !== false && $seoValidationEnd !== false
    ? substr($packageSource, $seoValidationStart, $seoValidationEnd - $seoValidationStart)
    : '';
$assert(str_contains($seoValidationSource, "preg_match('/\\\\S/u'")
    && !str_contains($seoValidationSource, "trim(\$seo[\$field])"),
    'SEO delivery metadata rejects Unicode whitespace-only values before database updates');
$assert(str_contains($packageSource, '$deliveryAlreadyApplied = $sourceIdentityMatches')
    && str_contains($packageSource, "(\$current['seo_title'] ?? '') === trim(\$seo['title'])")
    && str_contains($packageSource, "(\$current['seo_description'] ?? '') === trim(\$seo['description'])")
    && str_contains($packageSource, "(\$current['seo_keyword'] ?? '') === trim(\$seo['keyword'])"),
    'SEO delivery retries accept only the exact already-committed metadata values when the source metadata hash has changed');
$assert(str_contains($packageSource, '(!$metadataHashMatches && !$deliveryAlreadyApplied)'),
    'SEO delivery retries still reject stale source metadata unless the exact prior delivery is already applied');
$assert(str_contains($packageSource, "'already_applied' => !\$metadataHashMatches && \$deliveryAlreadyApplied")
    && str_contains($packageSource, "if (!empty(\$item['already_applied'])) continue;"),
    'SEO delivery retries do not duplicate review findings or queued content-operation side effects');
$assert(str_contains($packageSource, "'findings' =>") && str_contains($reviewSource, 'cms_seo_review_store_findings'), 'SEO findings are persisted as per-content audit reports');
$assert(str_contains($packageSource, "'content_id' => \$id") && str_contains($packageSource, "\$item['content_type'] === 'article' && \$item['findings'] !== []"), 'SEO review reports receive the expected content identity and are limited to non-empty article findings');
$assert(str_contains($packageSource, '$operations !== [] || $findings !== []')
    && str_contains($packageSource, 'برای برگه‌ها فقط متادیتای سئو قابل ورود است'),
    'SEO imports reject page-builder deliveries that contain any body findings or content-edit operations');
$assert(str_contains($orderSource, 'editorFindings[$contentId]') && str_contains($orderSource, "=== 'article'"), 'editor audit findings are attached only to article orders');
$assert(str_contains($reviewSource, 'Page-builder documents are immutable') && str_contains($reviewSource, 'اعمال اصلاحات محتوایی سئو فقط برای مقاله‌ها مجاز است.'), 'SEO report storage and approval endpoints reject page-builder content edits');
$assert(str_contains($editorAuditSource, "if (\$contentType === 'page')") && str_contains($editorAuditSource, '$allowedPageCodes') && str_contains($editorAuditSource, "'missing_alt_count'") && str_contains($editorAuditSource, "'featured_image' =>"), 'page audits persist metadata and image checks while rejecting article-only scoring rules');
$assert(str_contains($reviewSource, '$archiveRoot = $directory . \'/archive\';') && str_contains($reviewSource, '@rename($oldReport, $archivePath)'), 'older SEO audit reports are archived instead of deleted');
$assert(str_contains($reviewSource, 'glob($directory . \'/archive/*/*/seo-report-*.json\')'), 'SEO report history includes archived monthly partitions');
$assert(str_contains($reviewSource, 'min(10000, $limit)'), 'SEO report retrieval has a bounded ten-thousand item limit');
$assert(str_contains($adminSource, 'seo-audit-stats') && str_contains($adminSource, '$seoPendingOrderCount') && !str_contains($adminSource, "array_slice(\$audit['findings']"), 'SEO admin shows article audit counts without exposing finding details');
$assert(str_contains($adminSource, "'seo_missing_alt_count'") && str_contains($adminSource, "'seo_featured_image'") && str_contains($adminSource, 'وضعیت تصاویر') && str_contains($adminSource, 'cms_seo_source_metadata_hash($contentRow)'), 'main SEO dashboard shows page image checks and invalidates audits after SEO metadata changes');
$assert(str_contains($editorAuditSource, "if (\$contentType === 'page')") && str_contains($orderSource, "in_array(\$contentType, ['page', 'article'], true)") && str_contains($orderSource, "'review_mode' => \$isPage ? 'page_metadata_only' : 'full_article_review'") && str_contains($packageSource, "if (\$type === 'page')") && str_contains($packageSource, "\$entry['review_mode'] = 'page_metadata_only'"), 'page editor audits remain metadata and image focused while SEO orders and packages preserve metadata-only page handling');
$assert(str_contains($runtimeSeoSource, 'cms_seo_detect_request_site_url') && str_contains($runtimeSeoSource, 'cms_seo_robots_directive') && str_contains($runtimeSeoSource, "'sitemap_enabled' => true"), 'SEO domain, robots and sitemap policy are automatic');
$assert(str_contains($runtimeSeoSource, "'discourage_search_engines' => false") && str_contains($runtimeSeoSource, '!empty($settings[\'discourage_search_engines\'])') && str_contains($runtimeSeoSource, "'sitemap_enabled' => !in_array"), 'the saved site-wide search visibility option controls robots and sitemap availability');
$assert(str_contains($adminSource, 'از موتورهای جست‌وجو درخواست می‌کنم فعلاً محتوای سایت را ایندکس نکنند') && str_contains($adminSource, 'discourage_search_engines'), 'SEO management exposes the global search-engine visibility checkbox');
$assert(!str_contains($contentEditorSource, 'name="robots"') && !str_contains($contentEditorSource, 'دستور Robots این محتوا'), 'content editor does not expose a per-content robots override');
$assert(str_contains($editorScriptSource, 'checks.filter(item=>!item.ok).forEach') && str_contains($editorScriptSource, 'if(!pageMode){const summary=document.createElement') && str_contains($editorScriptSource, 'pageMode?(failed.length') && !str_contains($editorScriptSource, 'تصاویر برگه:'), 'resolved SEO checks disappear and page audit summaries exclude page-builder body metrics');
$pageSeoPopoverPosition = strpos($contentEditorSource, '<div class="page-tool-popover page-seo-popover">');
$pageSeoScorePosition = $pageSeoPopoverPosition !== false ? strpos($contentEditorSource, '<div class="seo-score-grid">', $pageSeoPopoverPosition) : false;
$pageSeoScrollPosition = $pageSeoPopoverPosition !== false ? strpos($contentEditorSource, '<div class="page-seo-analysis-scroll"', $pageSeoPopoverPosition) : false;
$assert($pageSeoScorePosition !== false && $pageSeoScrollPosition !== false && $pageSeoScorePosition < $pageSeoScrollPosition, 'page SEO score cards stay fixed above the independently scrolling audit findings');
$assert(str_contains($contentEditorSource, '<span>سئو</span>') && str_contains($contentEditorSource, '<span>خوانایی</span>') && str_contains($contentEditorSource, 'class="page-seo-analysis-scroll"'), 'page SEO score cards use concise labels and keep audit findings in a separate scroll area');
$assert(str_contains($editorScriptSource, "'is-score-bad'") && str_contains($editorScriptSource, "'is-score-medium'") && str_contains($editorScriptSource, "'is-score-good'"), 'SEO score cards receive red, orange or green quality states');
$assert(str_contains($contentEditorSource, 'class="page-seo-analysis-scroll"') && str_contains($contentEditorSource, 'data-seo-hint'), 'page SEO findings use a dedicated scroll region while article-only progress hints remain available');
$assert(str_contains($editorScriptSource, 'if(!pageMode){const summary=document.createElement') && !str_contains($editorScriptSource, "summary.textContent=pageMode?"), 'page SEO audit omits the generated findings summary while article summaries remain available');
$assert(str_contains($editorScriptSource, "'slug_alignment'") && str_contains($editorScriptSource, "'title_alignment'") && str_contains($editorScriptSource, "form.querySelector('[name=\"slug\"]')"), 'page SEO audit checks topic alignment between the page name, SEO title and slug when their scripts are comparable');
$assert(str_contains($editorScriptSource, "'keyword_seo_title_alignment'") && str_contains($editorScriptSource, "'keyword_meta_alignment'") && str_contains($editorScriptSource, "'featured_image_alt_alignment'") && str_contains($editorScriptSource, "'featured_image_alt_quality'") && str_contains($editorScriptSource, "'featured_image_alt_redundant'"), 'page SEO audit aligns keyword, SEO title, meta description and featured-image alt while checking useful alt quality');
$assert(str_contains($editorScriptSource, "'keyword_page_title_alignment'") && str_contains($editorScriptSource, "'featured_image_alt_generic'"), 'page SEO audit checks the page name against its primary keyword and rejects generic featured-image alt text');
$assert(str_contains($editorScriptSource, 'brandOnlyAlt') && str_contains($editorScriptSource, "'featured_image_alt_missing'"), 'page featured-image audit does not force topic keywords into logo alt text and separately flags missing descriptive alt');
$assert(str_contains($editorScriptSource, 'if(pageMode){') && str_contains($editorScriptSource, "'featured_image_alt_stuffing'") && str_contains($editorScriptSource, "featuredAlt.length>=10&&featuredAlt.length<=200"), 'page SEO audit reads page metadata and all page-builder image alt values without evaluating page-builder text content');
$assert(str_contains($editorScriptSource, 'collectPageImages(pageData)') && str_contains($editorScriptSource, 'bag.images.find(img=>img.featured)') && str_contains($editorScriptSource, 'sharedTopic=(left,right)') && str_contains($editorScriptSource, 'sa!==sb') && !str_contains($editorScriptSource, "add(!!featuredImage,'low','featured_image_missing'"), 'page SEO audits alt text for every page-builder image, reserves topic alignment for the featured image, skips unreliable cross-language slug matches and treats featured images as optional');
$pageEditorStyleSource = (string) file_get_contents(dirname(__DIR__, 2) . '/admin/assets/page-editor.css');
$assert(str_contains($pageEditorStyleSource, 'background:#fff0f1') && str_contains($pageEditorStyleSource, 'background:#fff4e5') && str_contains($pageEditorStyleSource, 'background:#e9f8ee') && str_contains($pageEditorStyleSource, 'margin:14px 0 10px'), 'page SEO score cards have visible quality colors and added separation from metadata fields');
$assert(str_contains($pageEditorStyleSource, 'body.page-editor .page-seo-popover>.seo-score-grid{') && str_contains($pageEditorStyleSource, 'body.page-editor .page-seo-popover>.field textarea{min-height:46px}'), 'page SEO score cards remain compact and SEO metadata fields use reduced spacing and height');
$assert(str_contains($runtimeSeoSource, 'xmlns:xhtml="http://www.w3.org/1999/xhtml"') && str_contains($runtimeSeoSource, 'equivalence_verified = 1') && str_contains($runtimeSeoSource, "'alternates' =>"), 'multilingual sitemaps include only verified published translations with hreflang alternates');
$assert(str_contains($runtimeSeoSource, '$archiveRootUrls')
    && str_contains($runtimeSeoSource, '$archiveRootCount')
    && str_contains($runtimeSeoSource, '$blogPublicId')
    && !str_contains($runtimeSeoSource, 'id <> :blog_id'),
    'selected blog landing pages are indexed as pages while only non-redirecting locale archives remain in the sitemap');
$assert(str_contains($runtimeSeoSource, '$homeRootCount')
    && str_contains($runtimeSeoSource, '$homeRootUrls')
    && str_contains($runtimeSeoSource, '$hasVerifiedHomepage')
    && str_contains($runtimeSeoSource, '$homeTranslation'),
    'locale homepage sitemap URLs are listed individually and only verified homepage translations share hreflang alternates');
$assert(str_contains($runtimeSeoSource, '/articles/category/') && str_contains($runtimeSeoSource, 'mod_multilingual_categories'), 'translated article categories are included in the shared category sitemap');
$assert(str_contains($runtimeSeoSource, '/sitemap_index.xml'), 'robots.txt advertises the standard sitemap index URL');
$assert(str_contains($sitemapEndpointSource, "cms_seo_sitemap_xml(\$pdo, \$settings, \$map, \$page)") && str_contains($sitemapEndpointSource, "require_once __DIR__ . '/app/content_repository.php'"), 'the public sitemap endpoint loads content helpers and passes the validated sitemap page');
$assert(str_contains($sitemapEndpointSource, "['index', 'post', 'page', 'category', 'xsl']") && str_contains($sitemapEndpointSource, "['GET', 'HEAD']"), 'the sitemap endpoint allowlists map types and supports GET and HEAD only');
$assert(str_contains($sitemapEndpointSource, "'application/xml; charset=utf-8'") && str_contains($sitemapEndpointSource, "'text/xsl; charset=utf-8'"), 'the sitemap endpoint serves XML and its stylesheet with their correct content types');
$assert(str_contains($runtimeSeoSource, '$urlCount > 50000') && str_contains($runtimeSeoSource, '45 * 1024 * 1024'), 'sitemap generation refuses to publish XML that exceeds the protocol URL-count or safe byte limits');
$assert(str_contains($runtimeSeoSource, '$sourceBatchSize = max(1, intdiv(45000, max(1, count($localePrefixes) + 1)))') && str_contains($rewriteSource, 'category)-sitemap-([2-9]|[1-9][0-9]+)') && str_contains($runtimeSeoSource, '$xmlBytes += strlen($urlXml)'), 'large multilingual sitemaps are split into numbered child files with locale-aware batch sizing and linear XML byte accounting');
$assert(str_contains($runtimeSeoSource, '$imageScans < 1000') && str_contains($runtimeSeoSource, 'array_slice($imageUrlsForDocument($source[\'document\']), 0, 3)'), 'image sitemap enrichment has bounded per-file work and image entries');

$assert(str_contains($packageSource, 'cms_seo_store_inventory_snapshot') && str_contains($packageSource, 'inventory-'), 'SEO site inventory is versioned and stored privately');
$assert(str_contains($packageSource, 'content_item_categories') && str_contains($packageSource, "'categories' =>"), 'the global SEO inventory includes real CMS article categories');
$assert(str_contains($packageSource, "\$entry['audit_context'] = [") && str_contains($orderSource, 'cms_seo_build_package($pdo, true, $targetIds)'), 'single and batch SEO orders use the shared package builder with structured heading, image and link context');
$assert(str_contains($automationSource, 'seo_delivery_applied'), 'SEO delivery events do not recursively generate SEO orders');

$assert(str_contains($reviewSource, 'cms_content_json_save($type, $contentId, $updatedContent, $expectedHash)'), 'approved changes save a new immutable content revision');
$assert(str_contains($reviewSource, 'hash_equals($expectedHash, (string) $loaded[\'hash\'])'), 'approved changes reject stale source revisions');
$assert(str_contains($adminSource, "'start_review'"), 'SEO admin exposes a queued manual review action');
$assert(str_contains($adminSource, 'approve_content_changes'), 'SEO admin exposes explicit content-change approval');
$assert(str_contains($adminSource, 'download_reports') && str_contains($adminSource, 'application/json'), 'SEO admin provides a permission-protected JSON report export');
$assert(str_contains($reviewSource, 'function cms_seo_review_reports_page') && str_contains($reviewSource, 'next_offset'), 'SEO report archives support bounded pagination');
$assert(str_contains($reviewSource, 'report_sha256') && str_contains($reviewSource, 'hash_equals($savedHash, $actualHash)'), 'SEO report checksums are verified when archived reports are read');
$assert(str_contains($adminSource, 'report_limit') && str_contains($adminSource, 'report_offset') && str_contains($adminSource, 'has_more'), 'SEO admin exposes continuation metadata for large report exports');
$assert(!str_contains($adminSource, 'cms_seo_audit_inventory($pdo)'), 'SEO admin page does not synchronously audit the whole site');
$assert(isset($orderSchema['properties']['seo_package']['properties']['items']['items']['properties']['content_operations']), 'order schema documents structured content operations');
$assert(isset($deliverySchema['properties']['seo_package']['properties']['items']['items']['properties']['content_operations']), 'delivery schema documents structured content operations');
$assert(isset($deliverySchema['properties']['seo_package']['properties']['items']['items']['properties']['findings']), 'delivery schema documents structured audit findings');

require_once $root . '/order-chatgpt.php';
$chunks = cms_seo_order_split_package([
    'format' => 'kaveh-seo-package',
    'schema' => 2,
    'items' => [
        ['content_id' => 'A', 'body' => str_repeat('x', 100)],
        ['content_id' => 'B', 'body' => str_repeat('y', 100)],
        ['content_id' => 'C', 'body' => str_repeat('z', 100)],
    ],
], 260);
$assert(count($chunks) >= 2, 'SEO package splitter creates multiple bounded chunks');
$assert(array_sum(array_map(static fn(array $chunk): int => count($chunk['items']), $chunks)) === 3, 'SEO package splitter preserves every content item exactly once');

$seoPrivateRoot = sys_get_temp_dir() . '/seo-private-test-' . bin2hex(random_bytes(6));
if (!mkdir($seoPrivateRoot, 0700, true)) throw new RuntimeException('Could not create isolated SEO private storage.');
define('CMS_PRIVATE_PATH', $seoPrivateRoot);
register_shutdown_function(static function () use ($seoPrivateRoot): void {
    $remove = static function (string $path) use (&$remove): void {
        if (!file_exists($path) && !is_link($path)) return;
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $name) if ($name !== '.' && $name !== '..') $remove($path . DIRECTORY_SEPARATOR . $name);
            @rmdir($path);
        } else {
            @unlink($path);
        }
    };
    $remove($seoPrivateRoot);
});
require_once $root . '/review_service.php';
$archiveTestDirectory = sys_get_temp_dir() . '/seo-archive-test-' . bin2hex(random_bytes(5));
if (!mkdir($archiveTestDirectory, 0700, true)) throw new RuntimeException('Could not create SEO archive test directory.');
foreach ([1, 2, 3] as $index) {
    $reportPath = $archiveTestDirectory . '/seo-report-test-' . $index . '.json';
    file_put_contents($reportPath, json_encode(['schema_version' => 1, 'findings' => []], JSON_THROW_ON_ERROR));
    touch($reportPath, time() - ($index * 60));
}
$movedReports = cms_seo_review_archive_old_reports($archiveTestDirectory, 1);
$remainingReports = glob($archiveTestDirectory . '/seo-report-*.json') ?: [];
$archivedReports = glob($archiveTestDirectory . '/archive/*/*/seo-report-*.json') ?: [];
$assert($movedReports === 2 && count($remainingReports) === 1 && count($archivedReports) === 2, 'SEO report archival preserves old reports in monthly partitions');
foreach ($archivedReports as $archivedReport) @unlink($archivedReport);
foreach (glob($archiveTestDirectory . '/archive/*/*') ?: [] as $monthDirectory) @rmdir($monthDirectory);
foreach (glob($archiveTestDirectory . '/archive/*') ?: [] as $yearDirectory) @rmdir($yearDirectory);
@rmdir($archiveTestDirectory . '/archive');
foreach ($remainingReports as $remainingReport) @unlink($remainingReport);
@rmdir($archiveTestDirectory);

require_once $root . '/audit_service.php';
$cacheNow = 1800000000;
$protocolRelativeCacheIdentity = cms_seo_external_link_cache_identity('//cdn.example.test/image.webp', 'https://example.test/cms');
$assert($protocolRelativeCacheIdentity === 'https://cdn.example.test/image.webp', 'SEO link cache identity uses the normalized URL returned by the external link checker');
$assert(cms_seo_external_link_cache_identity('https://cdn.example.test/image.webp', 'https://example.test') === 'https://cdn.example.test/image.webp', 'SEO link cache identity is stable for already normalized absolute URLs');
$assert(cms_seo_external_link_cache_identity('/article/guide', 'https://example.test/cms') === '/article/guide', 'SEO link cache identity preserves original values for internal URLs rejected by the external checker');
$validCache = ['url' => 'https://cdn.example.test/image.webp', 'status' => 'reachable', 'http_code' => 200, 'checked_at' => gmdate(DATE_ATOM, $cacheNow - 60)];
$assert(cms_seo_external_link_cache_entry_is_valid($validCache, 'https://cdn.example.test/image.webp', $cacheNow), 'SEO link cache accepts a fresh result for the exact requested URL');
$assert(!cms_seo_external_link_cache_entry_is_valid(array_replace($validCache, ['checked_at' => 'tomorrow']), 'https://cdn.example.test/image.webp', $cacheNow), 'SEO link cache rejects natural-language timestamps');
$assert(!cms_seo_external_link_cache_entry_is_valid(array_replace($validCache, ['checked_at' => gmdate(DATE_ATOM, $cacheNow - 60) . ' trailing']), 'https://cdn.example.test/image.webp', $cacheNow), 'SEO link cache rejects timestamps with trailing data');
$assert(!cms_seo_external_link_cache_entry_is_valid(array_replace($validCache, ['checked_at' => '2026-02-30T12:00:00+00:00']), 'https://cdn.example.test/image.webp', $cacheNow), 'SEO link cache rejects impossible calendar dates');
$assert(!cms_seo_external_link_cache_entry_is_valid($validCache, 'https://other.example.test/image.webp', $cacheNow), 'SEO link cache rejects a fresh result stored for a different URL');
$assert(!cms_seo_external_link_cache_entry_is_valid(array_replace($validCache, ['status' => 'admin_override']), 'https://cdn.example.test/image.webp', $cacheNow), 'SEO link cache rejects unknown result statuses');
$assert(!cms_seo_external_link_cache_entry_is_valid(['url' => $validCache['url'], 'status' => 'reachable', 'checked_at' => gmdate(DATE_ATOM, $cacheNow + 600)], $validCache['url'], $cacheNow), 'SEO link cache rejects timestamps too far in the future');
$assert(!cms_seo_external_link_cache_entry_is_valid(['url' => $validCache['url'], 'status' => 'reachable', 'http_code' => 700, 'checked_at' => $validCache['checked_at']], $validCache['url'], $cacheNow), 'SEO link cache rejects impossible HTTP status codes');
$assert(!cms_seo_external_link_cache_entry_is_valid(['url' => $validCache['url'], 'status' => 'broken', 'http_code' => 200, 'checked_at' => $validCache['checked_at']], $validCache['url'], $cacheNow), 'SEO link cache rejects statuses inconsistent with the HTTP response code');
$assert(!cms_seo_external_link_cache_entry_is_valid(['url' => $validCache['url'], 'status' => 'reachable', 'checked_at' => $validCache['checked_at']], $validCache['url'], $cacheNow), 'SEO link cache requires an HTTP code for response-derived statuses');
$assert(!cms_seo_external_link_cache_entry_is_valid(['url' => $validCache['url'], 'status' => 'request_failed', 'error_code' => 0, 'checked_at' => $validCache['checked_at']], $validCache['url'], $cacheNow), 'SEO link cache rejects failed requests without a positive cURL error code');
$url = cms_seo_audit_url('/article/guide', 'https://example.test');
$assert(is_array($url) && $url['internal'] === true && $url['path'] === '/article/guide', 'SEO URL audit resolves verified relative internal links');
$subdirectorySiteUrl = cms_seo_audit_url('/article/guide', 'https://example.test/cms/subdirectory');
$assert(is_array($subdirectorySiteUrl) && $subdirectorySiteUrl['url'] === 'https://example.test/article/guide' && $subdirectorySiteUrl['internal'] === true, 'SEO URL audit resolves root-relative links from the origin rather than appending the CMS installation path');
$subdirectoryProtocolRelative = cms_seo_audit_url('//cdn.example.test/image.webp', 'https://example.test/cms');
$assert(is_array($subdirectoryProtocolRelative) && $subdirectoryProtocolRelative['url'] === 'https://cdn.example.test/image.webp', 'SEO URL audit preserves protocol-relative URL resolution for subdirectory installations');
$sameOriginExplicitPort = cms_seo_audit_url('https://example.test:443/article/guide', 'https://example.test');
$assert(is_array($sameOriginExplicitPort) && $sameOriginExplicitPort['internal'] === true, 'SEO URL audit treats an explicit default HTTPS port as the same origin');
$crossPort = cms_seo_audit_url('https://example.test:8443/article/guide', 'https://example.test');
$assert(is_array($crossPort) && $crossPort['internal'] === false, 'SEO URL audit does not classify a different port on the same host as internal');
$crossScheme = cms_seo_audit_url('http://example.test/article/guide', 'https://example.test');
$assert(is_array($crossScheme) && $crossScheme['internal'] === false, 'SEO URL audit does not classify a different scheme on the same host as internal');
$invalidPort = cms_seo_audit_url('https://example.test:0/article/guide', 'https://example.test');
$assert($invalidPort === null, 'SEO URL audit rejects an explicitly invalid zero port');
$invalidBasePort = cms_seo_audit_url('/article/guide', 'https://example.test:0/cms');
$assert($invalidBasePort === null, 'SEO URL audit rejects an invalid configured site port before resolving relative links');
$unsafe = cms_seo_audit_url('javascript:alert(1)', 'https://example.test');
$assert($unsafe === null, 'SEO URL audit rejects unsafe schemes');
$normalizedArabic = cms_seo_audit_topic_tokens('كلمات كليدي فیلم شیرینگ');
$normalizedPersian = cms_seo_audit_topic_tokens('کلمات کلیدی فیلم شیرینگ');
$assert($normalizedArabic === $normalizedPersian, 'Persian topic clustering normalizes Arabic Yeh and Kaf consistently');
$assert(cms_seo_audit_topic_similarity($normalizedArabic, $normalizedPersian) === 1.0, 'identical normalized Persian topic terms have full Jaccard similarity');
$assert(cms_seo_audit_topic_tokens('از به و در برای') === [], 'Persian topic extraction removes common stop words');


echo "SEO module checks passed: {$assertions} assertions.\n";
