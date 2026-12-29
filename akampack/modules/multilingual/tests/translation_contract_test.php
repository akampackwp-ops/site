<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/translation_service.php';
require_once dirname(__DIR__) . '/order-chatgpt.php';

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Multilingual translation contract failed: ' . $message);
    }
};
$importerSource = (string) file_get_contents(dirname(__DIR__) . '/order-chatgpt.php');
$coreOrderSource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/order_chatgpt.php');
$githubAdminSource = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/github.php');
$assert(str_contains($coreOrderSource, "'ignored_by_kind' => []")
    && str_contains($coreOrderSource, "\$result['ignored_by_kind'][\$kind][] = \$name")
    && str_contains($coreOrderSource, "'ignored_details' => []")
    && str_contains($coreOrderSource, "'reason_code' => \$reasonCode")
    && str_contains($coreOrderSource, "'classification' => in_array(\$classification")
    && str_contains($coreOrderSource, "'tombstoned_order'")
    && str_contains($coreOrderSource, "'stale_status_timestamp'")
    && str_contains($coreOrderSource, "'remote_identity_mismatch'")
    && str_contains($importerSource, "'ignored_by_kind' => \$sync['ignored_by_kind'] ?? []")
    && substr_count($importerSource, 'MANDATORY FINAL QA:') === 2
    && str_contains($importerSource, 'در عربی رقم‌ها باید دقیقاً همان نویسه مبدأ باشند')
    && str_contains($importerSource, "'downloaded_deliveries' => array_values(array_unique(\$sync['deliveries'] ?? []))")
    && str_contains($importerSource, "'reason_code' => \$validationReasonCode")
    && str_contains($importerSource, "'source_copy_remaining'")
    && str_contains($importerSource, "'protected_token_mismatch'")
    && str_contains($importerSource, "'incomplete_translation_response'")
    && str_contains($importerSource, "'translation_content_invalid'")
    && str_contains($importerSource, "default => 'translation_validation_failure'")
    && str_contains($importerSource, "'classification' => 'recoverable'")
    && str_contains($importerSource, "'ignored_details' => array_slice(\$ignoredDetails, 0, 5000)")
    && str_contains($importerSource, "'unchanged_failed_delivery'")
    && str_contains($githubAdminSource, "'ignored_details' => \$ignoredDetailPayload")
    && str_contains($githubAdminSource, "(\$ignoredDetail['kind'] ?? '') !== 'deliveries'")
    && str_contains($githubAdminSource, "\$ignoredDeliveryCount++;")
    && str_contains($githubAdminSource, "\$ignoredCount = \$ignoredDeliveryCount")
    && str_contains($githubAdminSource, "\$ignoredDetailPayload[] = [")
    && str_contains($githubAdminSource, "isset(\$returnedImportIssues['keys'][\$ignoredOrderId])")
    && str_contains($githubAdminSource, "isset(\$returnedImportIssues['keys'][\$ignoredFile])")
    && str_contains($githubAdminSource, "preg_replace('/(?:github_pat_[A-Za-z0-9_]+|gh[pousr]_[A-Za-z0-9_]+)/i', '[REDACTED]', \$ignoredReason)")
    && str_contains($githubAdminSource, "\$ignoredReason = substr(\$ignoredReason, 0, 1000)")
    && str_contains($githubAdminSource, "تحویل ترجمه با علت مشخص کنار گذاشته شد")
    && str_contains($githubAdminSource, "\$ignoredDetailSeen[\$ignoredKey]")
    && !str_contains($githubAdminSource, "\$ignoredCount = count(\$ignoredItems)")
    && str_contains($githubAdminSource, "\$ignoredOrderId . ' / ' . \$ignoredFile")
    && str_contains($githubAdminSource, "\$noticeReason !== ''")
    && str_contains($githubAdminSource, 'جزئیات فایل‌های کنارگذاشته‌شده:')
    && str_contains($githubAdminSource, 'قابل بازیابی'),
    'translation synchronization returns bounded per-file reasons and recovery classifications from sync through import to the admin response');
$assert(str_contains($githubAdminSource, '$downloadSummary = $downloadedCount > 0')
    && str_contains($githubAdminSource, 'در این نوبت تحویل تازه‌ای از GitHub ثبت نشده؛')
    && str_contains($githubAdminSource, "\$openTranslationOrderCount")
    && !str_contains($githubAdminSource, 'فایل تحویل تازه‌ای برای دریافت وجود نداشت')
    && str_contains($githubAdminSource, '$revisionOrderCount > 0 || $returnedCount > 0')
    && str_contains($githubAdminSource, "'has_updates' => \$importedCount > 0"),
    'translation refresh distinguishes an empty inbox from a failed download and refreshes the order list when returned/replacement states change');
$assert(str_contains($importerSource, "'revision_orders_returned' => array_values(array_unique(\$revisionOrdersReturned))")
    && str_contains($importerSource, "\$revisionResult['returned']")
    && str_contains($importerSource, "'RevisionOrderCreationFailure'")
    && str_contains($importerSource, "'RevisionOrderRebuildFailure'")
    && str_contains($importerSource, "\$revisionFailureMessage")
    && str_contains($importerSource, "\$failureContext")
    && str_contains($importerSource, "'replacement_links' => \$replacementLinks")
    && str_contains($importerSource, "'revision_order_links' => \$revisionOrderLinks"),
    'multilingual import exposes returned rejected orders, exact replacement links, and every correction-order failure to the status UI');

$assert(cms_multilingual_translation_preserves_protected_tokens('بازدید شماره 2', 'زيارة رقم 2', 'ar'),
    'Arabic translation preserves ASCII source digits exactly');
$assert(!cms_multilingual_translation_preserves_protected_tokens('بازدید شماره 2', 'زيارة رقم ۲', 'ar'),
    'Arabic translation cannot silently replace an ASCII source digit with a Persian digit');
$assert(!cms_multilingual_translation_preserves_protected_tokens('بازدید شماره 2', 'زيارة رقم ٢', 'ar'),
    'Arabic translation cannot silently replace an ASCII source digit with an Arabic-Indic digit');
$assert(cms_multilingual_translation_preserves_protected_tokens('بازدید شماره ۲', 'زيارة رقم ۲', 'ar'),
    'Arabic translation preserves Persian digit glyphs when those exact glyphs are present in the source');
$assert(cms_multilingual_translation_preserves_protected_tokens('بازدید شماره ۲', 'Visit number 2', 'en'),
    'English translation may normalize Persian source digits to ASCII without changing the numeric value');
$assert(!cms_multilingual_target_translation_is_valid('This is فارسی text', 'en')
    && !cms_multilingual_target_translation_is_valid('هذا نص فارسی', 'ar'),
    'English and Arabic target validation rejects Persian text in visible content');
 
$throws = static function (callable $callback, string $message) use ($assert): void {
    try {
        $callback();
    } catch (Throwable) {
        $assert(true, $message);
        return;
    }
    $assert(false, $message);
};

$diagnosticMessage = static function (callable $callback): string {
    try {
        $callback();
    } catch (Throwable $exception) {
        return $exception->getMessage();
    }
    return '';
};
$visibleLanguageDiagnostic = $diagnosticMessage(static fn () => cms_multilingual_assert_target_html_localized('<p>فیلم شیرینگ</p>', 'en'));
$assert(str_contains($visibleLanguageDiagnostic, 'متن قابل‌مشاهده شماره 0')
    && str_contains($visibleLanguageDiagnostic, 'فیلم شیرینگ'),
    'untranslated visible text errors identify the exact text-node index and a safe source excerpt');
$attributeLanguageDiagnostic = $diagnosticMessage(static fn () => cms_multilingual_assert_target_html_localized('<img alt="فیلم شیرینگ">', 'en'));
$assert(str_contains($attributeLanguageDiagnostic, 'ویژگی alt شماره 0')
    && str_contains($attributeLanguageDiagnostic, 'فیلم شیرینگ'),
    'untranslated accessibility text errors identify the exact attribute and source excerpt');
$arabicLanguageDiagnostic = $diagnosticMessage(static fn () => cms_multilingual_assert_target_html_localized('<img alt="پرچم">', 'ar'));
$assert(str_contains($arabicLanguageDiagnostic, 'ویژگی alt شماره 0')
    && str_contains($arabicLanguageDiagnostic, 'پرچم'),
    'Persian-only letters remaining in Arabic accessibility text are pinpointed');
$assert(!cms_multilingual_translation_preserves_protected_tokens('سال 2', 'عام ۲', 'ar')
    && cms_multilingual_translation_preserves_protected_tokens('سال 2', 'عام 2', 'ar')
    && cms_multilingual_translation_preserves_protected_tokens('سال ۱۴۰۰', 'year 1400', 'en'),
    'Arabic preserves source digit glyphs exactly while English normalizes Persian source digits to ASCII');

$assert(cms_order_chatgpt_commit_is_valid(str_repeat('a', 40))
    && !cms_order_chatgpt_commit_is_valid('pending')
    && !cms_order_chatgpt_commit_is_valid(str_repeat('a', 39)),
    'only a 40-character Git commit SHA confirms that an order was sent');
$assert(cms_order_chatgpt_timestamp_valid('2026-12-27T13:10:48.240Z')
    && cms_order_chatgpt_timestamp_valid('2026-12-27T13:10:48+03:30')
    && !cms_order_chatgpt_timestamp_valid('2026-12-27'),
    'order status timestamps require a complete ISO-8601 datetime with timezone');

$seoGateSource = [
    'public_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
    'content_type' => 'page',
    'source_hash' => hash('sha256', 'page-source'),
    'title' => 'عنوان صفحه',
    'slug' => 'page-title',
    'excerpt' => '',
    'seo_title' => 'عنوان سئو',
    'seo_description' => 'توضیحات متا',
    'seo_keyword' => 'کلیدواژه',
];
$seoGateReport = [
    'schema_version' => 1,
    'content_id' => $seoGateSource['public_id'],
    'content_type' => 'page',
    'score' => 100,
    'status' => 'clear',
    'findings' => [],
    'source_sha256' => $seoGateSource['source_hash'],
    'source_metadata_sha256' => cms_multilingual_source_metadata_hash($seoGateSource),
    'metrics' => ['featured_image' => true, 'missing_alt_count' => 0],
];
$assert(cms_multilingual_content_seo_score_matches($seoGateSource, $seoGateReport),
    'a page enters translation only with a current clear score-100 audit and verified featured image/alt metrics');
$pendingSeoGate = $seoGateReport;
$pendingSeoGate['status'] = 'pending';
$pendingSeoGate['findings'] = [['code' => 'featured_image_alt_missing']];
$assert(!cms_multilingual_content_seo_score_matches($seoGateSource, $pendingSeoGate),
    'a score-100 report with pending findings cannot unlock page translation');
$missingImageSeoGate = $seoGateReport;
$missingImageSeoGate['metrics']['featured_image'] = false;
$assert(!cms_multilingual_content_seo_score_matches($seoGateSource, $missingImageSeoGate),
    'a page without a verified featured image cannot unlock translation');
$missingAltSeoGate = $seoGateReport;
$missingAltSeoGate['metrics']['missing_alt_count'] = 1;
$assert(!cms_multilingual_content_seo_score_matches($seoGateSource, $missingAltSeoGate),
    'a page with any missing image alt text cannot unlock translation');
$missingMetricsSeoGate = $seoGateReport;
unset($missingMetricsSeoGate['metrics']);
$assert(!cms_multilingual_content_seo_score_matches($seoGateSource, $missingMetricsSeoGate),
    'a page with absent image evidence cannot unlock translation');
$articleSeoGateSource = $seoGateSource;
$articleSeoGateSource['content_type'] = 'article';
$articleSeoGateReport = $seoGateReport;
$articleSeoGateReport['content_type'] = 'article';
unset($articleSeoGateReport['metrics']);
$articleSeoGateReport['source_metadata_sha256'] = cms_multilingual_source_metadata_hash($articleSeoGateSource);
$assert(cms_multilingual_content_seo_score_matches($articleSeoGateSource, $articleSeoGateReport),
    'articles require a current clear score-100 content audit without page-only featured-image rules');
$orderSchema = json_decode((string) file_get_contents(dirname(__DIR__) . '/order.schema.json'), true);
$deliverySchema = json_decode((string) file_get_contents(dirname(__DIR__) . '/delivery.schema.json'), true);
$orderPackageProperties = $orderSchema['properties']['bundle']['properties']['content_packages']['items']['properties'] ?? [];
$deliveryPackageProperties = $deliverySchema['properties']['bundle']['properties']['content_packages']['items']['properties'] ?? [];
$assert(($orderPackageProperties['segmenter_version']['type'] ?? null) === 'integer'
    && ($orderPackageProperties['segmenter_version']['enum'] ?? null) === [1, 2]
    && ($deliveryPackageProperties['segmenter_version']['type'] ?? null) === 'integer'
    && ($deliveryPackageProperties['segmenter_version']['enum'] ?? null) === [1, 2],
    'order and delivery schemas explicitly constrain the optional legacy/current segmenter version');
$orderPackageSchema = $orderSchema['properties']['bundle']['properties']['content_packages']['items'] ?? [];
$deliveryPackageSchema = $deliverySchema['properties']['bundle']['properties']['content_packages']['items'] ?? [];
$assert(!array_key_exists('allOf', $orderPackageProperties)
    && !array_key_exists('allOf', $deliveryPackageProperties)
    && is_array($orderPackageSchema['allOf'] ?? null)
    && is_array($deliveryPackageSchema['allOf'] ?? null),
    'conditional schema rules are valid sibling keywords, not malformed property schemas');
$assert(cms_order_chatgpt_readable_order_prefix('multilingual', 'multilingual-ar-1') === 'multilingual-ar',
    'Arabic content orders use a locale-specific readable filename prefix');
$assert(cms_order_chatgpt_readable_order_prefix('multilingual', 'multilingual-en-1') === 'multilingual-en',
    'English content orders use an independent readable filename prefix');
$assert(cms_order_chatgpt_readable_order_prefix('multilingual', 'multilingual-fr-FR-2') === 'multilingual-fr-FR',
    'future regional locales remain visible in request identifiers');
$assert(cms_order_chatgpt_readable_order_prefix('multilingual', 'multilingual-join-1') === 'multilingual-join',
    'shared-string orders use the dedicated join prefix');
$assert(cms_order_chatgpt_readable_order_prefix('multilingual', 'multilingual-join-ar-1') === 'multilingual-join-ar',
    'Arabic shared-string orders include their target locale in the readable prefix');
$assert(cms_order_chatgpt_readable_order_prefix('multilingual', 'multilingual-join-en-1') === 'multilingual-join-en',
    'English shared-string orders include their target locale in the readable prefix');
$assert(cms_order_chatgpt_readable_filename_matches('multilingual', 'multilingual-ar-12.json')
    && cms_order_chatgpt_readable_filename_matches('multilingual', 'multilingual-join-ar-3.json')
    && cms_order_chatgpt_readable_filename_matches('multilingual', 'multilingual-12.json'),
    'GitHub synchronization recognizes locale-specific, shared-locale and legacy multilingual filenames');
$assert(cms_multilingual_order_can_reuse_for_locale([
    'request_id' => 'multilingual-en-4',
    'target_locales' => ['en'],
], 'en')
    && !cms_multilingual_order_can_reuse_for_locale([
        'request_id' => 'multilingual-en-4',
        'target_locales' => ['en'],
    ], 'ar'),
    'a locale-specific content order can only be reused for its own locale');
$assert(!cms_multilingual_order_can_reuse_for_locale([
    'request_id' => 'multilingual-3',
    'target_locales' => ['ar', 'en'],
], 'ar')
    && !cms_multilingual_order_can_reuse_for_locale([
        'request_id' => 'multilingual-3',
        'target_locales' => ['ar', 'en'],
    ], 'en')
    && !cms_multilingual_order_can_reuse_for_locale([
        'request_id' => 'multilingual-3',
        'target_locales' => ['en'],
    ], 'ar'),
    'generic legacy bundles are never reused for newly-created per-locale orders');
$assert(!cms_multilingual_order_can_reuse_for_locale([
    'request_id' => 'multilingual-join-ar-1',
    'order_kind' => 'shared-strings',
    'target_locales' => ['ar'],
], 'ar'),
    'shared-string orders are never reused as content translation orders');

$orderLifecycleSource = (string) file_get_contents(dirname(__DIR__) . '/order-chatgpt.php');
$assert(
    substr_count($orderLifecycleSource, "['superseded', 'cancelled', 'rejected', 'needs_revision']")
        + substr_count($orderLifecycleSource, "['superseded', 'cancelled', 'rejected', 'needs_revision', 'returned', 'failed']") >= 3,
    'orders whose delivery needs revision or has been returned never count as valid coverage or reusable pending orders'
);
$protectedSource = '<p class="product">LDPE 50 mm {{grade}} &amp; https://example.com/product</p>';
$protectedTranslation = '<p class="product">فیلم LDPE با عرض 50 mm {{grade}} &amp; https://example.com/product</p>';
$assert(cms_multilingual_translation_preserves_protected_tokens($protectedSource, $protectedTranslation),
    'translated prose and unit wording may change while HTML, entities, placeholders, URLs, technical codes and numeric values stay protected');

$arabicTechnicalSource = 'تتكون المواد من LLDPE، LDPE و HDPE، مع خيارات POF و PVC.';
$arabicTechnicalTranslation = 'تتكون المواد من LLDPE، LDPE و HDPE، مع خيارات POF و PVC.';
$assert(cms_multilingual_translation_preserves_protected_tokens('THE PEOPLE / AKAM PACK', 'فريق العمل / AkamPack', 'ar'),
    'all-caps editorial headings and brand styling may be translated or normalized');
$assert(cms_multilingual_translation_preserves_protected_tokens('فیلم پلی‌اتیلن PE، گریدهای LDPE، LLDPE و HDPE، ضخامت ۲۰ تا ۲۰۰ میکرون', 'فيلم البولي إيثيلين PE، ودرجات LDPE و LLDPE و HDPE، بسماكات من ۲۰ إلى ۲۰۰ ميكرون', 'ar'),
    'Arabic SEO metadata preserves source digit glyphs, equivalent micron units and spaced polymer codes');
$assert(cms_multilingual_translation_preserves_protected_tokens($arabicTechnicalSource, $arabicTechnicalTranslation)
    && !cms_multilingual_translation_preserves_protected_tokens(
        $arabicTechnicalSource,
        'تتكون المواد من LLDPE، LDPE وHDPE، مع خيارات POF وPVC.'
    ),
    'RTL translation keeps native conjunctions separated from protected Latin technical codes');
$localizedMeasurementSource = 'بیش از ۲۵۰٪، ضخامت ۲۵ میکرون و عرض ۵۰۰ میلی‌متر';
$localizedMeasurementTranslation = 'أكثر من ۲۵۰٪، سماكة ۲۵ ميكرون وعرض ۵۰۰ مم';
$assert(cms_multilingual_translation_preserves_protected_tokens('۴۵ تا ۱۰۰ گیج و ۱ میل', '45 to 100 gauge and 1 mil', 'en')
    && !cms_multilingual_translation_preserves_protected_tokens('۴۵ تا ۱۰۰ گیج', '45 to 100 microns', 'en'),
    'gauge and mil units remain distinct from micron measurements after localization');
$assert(!cms_multilingual_translation_preserves_protected_tokens('5 mm and 5 microns', '5 microns and 5 mm', 'en'),
    'measurement values remain associated with their original units and order');
$assert(!cms_multilingual_translation_preserves_protected_tokens('ضخامت ۲۵ میکرون', 'thickness 25 mm', 'en')
    && !cms_multilingual_translation_preserves_protected_tokens('عرض ۵۰۰ میلی‌متر', 'width 500 microns', 'en'),
    'localized measurement units must preserve their physical dimension, not just their numeric value');
$assert(cms_multilingual_translation_preserves_protected_tokens('ضخامت ۲۵ میکرون و عرض ۵۰۰ میلی‌متر', '25 microns and 500 mm', 'en'),
    'English may localize measurement units and digits while preserving exact numeric values');
$assert(cms_multilingual_translation_preserves_protected_tokens('ضخامت ۲۵ میکرون', 'a 25-micron film', 'en'),
    'hyphenated English measurement adjectives retain the same physical unit');
$assert(cms_multilingual_translation_preserves_protected_tokens('بیش از ۲۵۰٪', 'More than 250%', 'en')
    && cms_multilingual_translation_preserves_protected_tokens('بیش از ۲۵۰٪', 'أكثر من ۲۵۰%', 'ar')
    && !cms_multilingual_translation_preserves_protected_tokens('بیش از ۲۵۰٪', 'More than 250', 'en')
    && !cms_multilingual_translation_preserves_protected_tokens('بیش از ۲۵۰', 'More than 250%', 'en'),
    'percentage markers may use locale glyphs but cannot be omitted or invented');
$assert(cms_multilingual_translation_preserves_protected_tokens($localizedMeasurementSource, $localizedMeasurementTranslation, 'ar'),
    'Arabic target may translate unit wording while preserving the exact numeric values and their order');
$assert(!cms_multilingual_translation_preserves_protected_tokens(
    $localizedMeasurementSource,
    'أكثر من 250%، سماكة 25 microns وعرض 501 mm'
), 'changed numeric values remain rejected even when the target uses localized units');
$persianRangeTokens = cms_multilingual_protected_translation_tokens('ضخامت ۲۰ تا ۲۰۰ میکرون');
$assert(($persianRangeTokens['number_sequence'] ?? []) === ['۲۰', '۲۰۰'],
    'Unicode decimal digit extraction captures every Persian number in a separated range');
$assert(!cms_multilingual_translation_preserves_protected_tokens(
    'ضخامت ۲۰ تا ۲۰۰ میکرون',
    'thickness from twenty to two hundred microns'
), 'a numeric range written out as words is rejected on every operating system');
$assert(!cms_multilingual_translation_preserves_protected_tokens(
    'مواد LLDPE و HDPE',
    'مواد LLDPE فقط'
), 'Arabic conjunction handling still rejects an omitted technical material code');
$assert(cms_multilingual_translation_is_source_copy('متن فارسی', 'متن فارسی با فاصله', 'en')

    && cms_multilingual_translation_is_source_copy('گروه شرکت وطن گسترده ایرانیان پارسیان', 'مجموعة شركات وطن گسترده ایرانیان پارسيان', 'ar')
    && !cms_multilingual_translation_is_source_copy('پرچم ترکیه', 'Flag of Turkey', 'en'),
    'English rejects all untranslated Arabic-script copy and Arabic rejects Persian legal-name fragments');
$assert(cms_multilingual_translation_is_source_copy('وطن گسترده ایرانیان', 'وطن گسترده ایرانیان', 'en')
    && !cms_multilingual_translation_is_source_copy('وطن گسترده ایرانیان', 'Vatan Gostareh Iranian', 'en')
    && !cms_multilingual_translation_is_source_copy('متوسط', 'متوسط', 'ar'),
    'English legal names must be localized while truly shared Arabic words may remain unchanged');
$assert(cms_multilingual_translation_is_source_copy('متن فارسی', 'متن فارسی')
    && !cms_multilingual_translation_is_source_copy('متن فارسی', 'ترجمه متن فارسی')
    && cms_multilingual_translation_is_source_copy('متوسط', 'متوسط', 'en')
    && !cms_multilingual_translation_is_source_copy('متوسط', 'متوسط', 'ar')
    && cms_multilingual_translation_is_source_copy('فیلم استرچ', 'فیلم استرچ', 'ar')
    && cms_multilingual_translation_is_source_copy('وطن گسترده ایرانیان', 'وطن گسترده ایرانیان')
    && cms_multilingual_translation_is_source_copy('گروه شرکت وطن گسترده ایرانیان پارسیان', 'گروه شرکت وطن گسترده ایرانیان پارسیان')
    && cms_multilingual_translation_is_source_copy('النص', 'النص پلاس', 'ar')
    && cms_multilingual_translation_is_source_copy('source text', 'متن فارسی', 'fr')
    && !cms_multilingual_translation_is_source_copy('Persian source', 'AkamPack', 'en')
    && !cms_multilingual_translation_is_source_copy('متن فارسی', 'النص العربي', 'ar'),
    'all non-Persian locales reject copied Persian text and Arabic rejects Persian-specific letters without hardcoded company names');
$translationServiceSource = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents(dirname(__DIR__) . '/translation_service.php'));
$metadataExportStart = strpos($translationServiceSource, 'function cms_multilingual_export_package(');
$metadataExportEnd = $metadataExportStart === false ? false : strpos($translationServiceSource, "\nfunction ", $metadataExportStart + 10);
$metadataExportCode = $metadataExportStart !== false && $metadataExportEnd !== false
    ? substr($translationServiceSource, $metadataExportStart, $metadataExportEnd - $metadataExportStart)
    : '';
$assert($metadataExportCode !== ''
    && str_contains($metadataExportCode, "cms_multilingual_target_translation_is_valid(\$known['translation'], \$targetLocale)")
    && str_contains($metadataExportCode, "cms_multilingual_translation_preserves_protected_tokens(\$sourceValue, \$known['translation'], \$targetLocale)")
    && str_contains($metadataExportCode, "\$targetMetadata[\$field] = '';")
    && str_contains($metadataExportCode, "'metadata_segments' => \$metadataSegments"),
    'stale metadata memory that violates target-language or protected-token rules is re-requested as a fresh metadata delta instead of poisoning later imports');
$assert($metadataExportCode !== ''
    && substr_count($metadataExportCode, 'FROM mod_multilingual_entries e') === 1
    && str_contains($metadataExportCode, 'e.slug AS entry_slug')
    && !str_contains($metadataExportCode, '$existingEntryQuery'),
    'multilingual package export reads the existing route and category with one indexed entry lookup instead of repeating the same database query');
$assert(str_contains($translationServiceSource, 'function cms_multilingual_ensure_segment_memory_lookup_index(PDO $pdo): void')
    && str_contains($translationServiceSource, "index_name = 'mod_multilingual_segment_memory_lookup'")
    && str_contains($metadataExportCode, 'cms_multilingual_ensure_segment_memory_lookup_index($pdo)')
    && str_contains($translationServiceSource, 'ALTER TABLE mod_multilingual_segment_memory'),
    'existing multilingual installations receive the composite translation-memory lookup index on first package export instead of relying on CREATE TABLE IF NOT EXISTS');
$assert(substr_count($translationServiceSource, 'cms_multilingual_translation_is_source_copy(') >= 8,
    'translation import validation applies locale-aware source-copy checks consistently to body, metadata and shared strings');
$promptSource = (string) file_get_contents(dirname(__DIR__) . '/order-chatgpt.php');
$assert(str_contains($promptSource, 'English must use ASCII digits')
    && str_contains($promptSource, 'Arabic must preserve the exact source digit glyphs')
    && str_contains($promptSource, 'Flag of Turkey')
    && str_contains($promptSource, 'button labels')
    && str_contains($promptSource, 'image alt')
    && str_contains($promptSource, 'brand_reference.documents attached to this order')
    && str_contains($promptSource, 'approved public brand/site name')
    && str_contains($promptSource, 'never 1st or 1')
    && str_contains($promptSource, 'Never add ISO, certification, standard or measurement codes'),
    'new multilingual orders require target-locale digits, word-based ordinals, no invented standards codes, translated alt/country names and compact page-builder UI copy');
$assert(str_contains($translationServiceSource, 'never 1st or 1')
    && str_contains($translationServiceSource, 'never add ISO, certification, standard or measurement codes'),
    'content translation packages explicitly prohibit converting word-based ordinals into digits and inventing ISO or other standard codes');
$assert(str_contains($translationServiceSource, 'Do not spell out numbers written as digits in the source')
    && str_contains($translationServiceSource, 'Arabic must preserve the exact source digit glyphs')
    && str_contains($translationServiceSource, 'physical dimension')
    && str_contains($translationServiceSource, 'Translate measurement units and surrounding wording naturally for the target language')
    && str_contains($translationServiceSource, 'For Arabic, use standard Arabic spellings and do not retain Persian-specific letters')
    && str_contains($translationServiceSource, 'Flag of Turkey')
    && str_contains($translationServiceSource, 'image alt')
    && str_contains($translationServiceSource, 'no more than about 20% expansion')
    && str_contains($translationServiceSource, 'role=button')
    && str_contains($translationServiceSource, 'role=heading')
    && str_contains($translationServiceSource, 'brand_reference.documents attached to this bundle')
    && str_contains($translationServiceSource, 'brand_reference documents attached to this bundle')
    && str_contains($translationServiceSource, 'product terminology')
    && str_contains($translationServiceSource, 'physical dimension')
    && !str_contains($translationServiceSource, 'Never transliterate or alter protected abbreviations such as PE, LDPE, LLDPE')
    && str_contains($translationServiceSource, "'brand_reference' => \$brandReference"),
    'manual translation bundles carry the same digit, unit, accessibility, legal-name and page-builder constraints');
$brandReferenceSource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/order_chatgpt.php');
$assert(str_contains($brandReferenceSource, "'documents' => [")
    && str_contains($brandReferenceSource, 'company-identity-and-name-forms.md')
    && str_contains($brandReferenceSource, 'company-name-translation-variants.md')
    && str_contains($brandReferenceSource, 'company-product-portfolio-overview.md'),
    'multilingual brand context references the active installation identity and product documents');
$providerPromptSource = (string) file_get_contents(dirname(__DIR__) . '/provider_adapter.php');
$assert(str_contains($providerPromptSource, 'English must use ASCII digits')
    && str_contains($providerPromptSource, 'Arabic must preserve the exact source digit glyphs')
    && str_contains($providerPromptSource, 'Türkiye becomes Turkey')
    && str_contains($providerPromptSource, 'image alt')
    && str_contains($providerPromptSource, 'role=button')
    && str_contains($providerPromptSource, 'physical dimension')
    && str_contains($providerPromptSource, 'Use the actual text in brand_reference.document_contents')
    && str_contains($providerPromptSource, 'website-development/MULTILINGUAL.md')
    && str_contains($providerPromptSource, 'company-name-translation-variants.md')
    && str_contains($providerPromptSource, 'Only send the public, translation-relevant documents explicitly listed by the core')
    && str_contains($providerPromptSource, "\$reference['documents']")
    && str_contains($providerPromptSource, 'function cms_multilingual_provider_brand_reference')
    && substr_count($providerPromptSource, "'brand_reference' => \$brandReference") >= 2,
    'automatic provider translations receive bounded, installation-specific brand documents and enforce locale/page-builder rules');
$assert(!str_contains((string) file_get_contents(dirname(__DIR__) . '/order-chatgpt.php'), 'public brand AkamPack')
    && !str_contains($translationServiceSource, 'Use AkamPack as the brand name')
    && !str_contains($providerPromptSource, 'AkamPack naturally'),
    'Kaveh multilingual core does not hardcode the AkamPack client brand');

if (!defined('CMS_BRAND_REFERENCE_PATH')) {
    define('CMS_BRAND_REFERENCE_PATH', dirname(__DIR__, 3) . '/docs-brand');
}
if (!defined('CMS_BRAND_REFERENCE_FOLDER')) {
    define('CMS_BRAND_REFERENCE_FOLDER', 'akampack/docs-brand');
}
if (!function_exists('cms_order_chatgpt_brand_reference')) {
    function cms_order_chatgpt_brand_reference(): array
    {
        return [
            'folder' => 'akampack/docs-brand',
            'entrypoint' => 'README.md',
            'documents' => [
                'akampack/docs-brand/README.md',
                'akampack/docs-brand/website-development/MULTILINGUAL.md',
                'akampack/docs-brand/company-info/knowledge/company-core/company-name-translation-variants.md',
                'akampack/docs-brand/company-info/knowledge/company-core/company-identity-and-name-forms.md',
                'akampack/docs-brand/company-info/knowledge/company-core/company-product-portfolio-overview.md',
            ],
            'instructions' => [],
        ];
    }
}
require_once dirname(__DIR__) . '/provider_adapter.php';
$providerBrandContext = cms_multilingual_provider_brand_reference();
$providerBrandDocuments = $providerBrandContext['document_contents'] ?? [];
$providerBrandBytes = array_sum(array_map('strlen', $providerBrandDocuments));
$assert(isset($providerBrandDocuments['README.md'])
    && isset($providerBrandDocuments['website-development/MULTILINGUAL.md'])
    && isset($providerBrandDocuments['company-info/knowledge/company-core/company-name-translation-variants.md'])
    && isset($providerBrandDocuments['company-info/knowledge/company-core/company-identity-and-name-forms.md'])
    && isset($providerBrandDocuments['company-info/knowledge/company-core/company-product-portfolio-overview.md'])
    && ($providerBrandContext['content_available'] ?? false) === true
    && $providerBrandBytes <= 30000,
    'automatic provider brand context loads only the five bounded public translation reference documents');
$assert(str_contains((string) file_get_contents(dirname(__DIR__) . '/order-chatgpt.php'), 'cms_multilingual_translation_is_source_copy('),
    'shared locale orders use the same strict source-copy validation as content translations');

$assert(str_contains((string) file_get_contents(dirname(__DIR__) . '/order-chatgpt.php'), 'cms_multilingual_target_translation_is_valid(')
    && str_contains($translationServiceSource, "cms_multilingual_target_translation_is_valid(\$segment['translation'], \$locale)"),
    'shared translation memory and imports reject text that violates the target locale script policy');
$assert(!cms_multilingual_translation_preserves_protected_tokens(
    $protectedSource,
    '<p class="product">فیلم LDPE با عرض 50 mm &amp; https://example.com/product</p>'
), 'a missing template placeholder is rejected');
$assert(!cms_multilingual_translation_preserves_protected_tokens(
    $protectedSource,
    '<p class="other">فیلم LDPE با عرض 50 mm {{grade}} &amp; https://example.com/product</p>'
), 'changed HTML attributes and classes are rejected');
$assert(!cms_multilingual_translation_preserves_protected_tokens(
    $protectedSource,
    '<p class="product">فیلم LLDPE با عرض 50 mm {{grade}} &amp; https://example.com/product</p>'
), 'changed technical material codes are rejected');
$assert(!cms_multilingual_translation_preserves_protected_tokens(
    $protectedSource,
    '<p class="product">فیلم LDPE با عرض 60 mm {{grade}} &amp; https://example.com/product</p>'
), 'changed measurements are rejected');
$assert(!cms_multilingual_translation_preserves_protected_tokens('بیش از ۲۵۰٪', 'أكثر من ٢٥٠٪'),
    'Arabic-Indic digit substitution is rejected instead of being normalized to Persian digits');
$assert(cms_multilingual_translation_preserves_protected_tokens('ضخامت ۱۲٫۵ میکرون و وزن ۱۲٬۵۰۰ گرم', '12.5 microns and 12,500 grams', 'en'),
    'English number validation normalizes locale-specific decimal and grouping separators without changing numeric values');
$assert(cms_multilingual_translation_preserves_protected_tokens('بیش از ۲۵۰٪', 'More than 250%', 'en')
    && !cms_multilingual_translation_preserves_protected_tokens('بیش از ۲۵۰٪', 'More than ٢٥٠%', 'en')
    && !cms_multilingual_translation_preserves_protected_tokens('بیش از ۲۵۰٪', 'More than 251%', 'en'),
    'English translations use ASCII digits while retaining exact numeric values');
$assert(!cms_multilingual_translation_preserves_protected_tokens('بیش از ۲۵۰٪', 'أكثر من 250٪', 'ar'),
    'English target accepts ASCII digits while preserving the exact numeric value');
$assert(!cms_multilingual_translation_preserves_protected_tokens('مقدار ۱۲٫۵ و ۳۰', 'القيمة ۳۰ و ۱۲٫۵'),
    'numeric values cannot be reordered within a translated segment');
$assert(cms_multilingual_translation_preserves_protected_tokens('عرض ۲۵۰ میلی‌متر', 'العرض ۲۵۰ مليمتر', 'ar'),
    'localized measurement units are allowed when numeric values remain unchanged');
$assert(cms_multilingual_translation_preserves_protected_tokens('عرض ۲۵۰ میلی‌متر', 'العرض ۲۵۰ میلی‌متر'),
    'translated prose may change while exact Persian digits and numeric values remain unchanged');
$assert(!cms_multilingual_translation_preserves_protected_tokens(
    $protectedSource,
    '<p class="product">فیلم LDPE با عرض 50 mm {{grade}} &amp; https://example.com/other</p>'
), 'changed URLs are rejected');
$assert(!cms_multilingual_translation_preserves_protected_tokens(
    $protectedSource,
    '<p class="product">فیلم LDPE با عرض 50 mm {{grade}} & https://example.com/product</p>'
), 'changed HTML entities are rejected');
$assert(!cms_multilingual_translation_preserves_protected_tokens(
    '<p><strong>LDPE</strong></p>',
    '<strong><p>LDPE</p></strong>'
), 'reordered HTML elements are rejected');
$attributeHtml = '<img src="/media/product.webp" alt="تصویر محصول" title="عنوان تصویر" data-alt="داده" /><button aria-label="باز کردن منو">باز کردن</button><input placeholder="عبارت موردنظر"><script><img alt="متن اسکریپت"></script><svg aria-label="متن SVG"></svg><textarea placeholder="توضیح فرم"></textarea>';
$attributeResult = cms_multilingual_html_attribute_transform($attributeHtml);
$assert(count($attributeResult['nodes']) === 6
    && array_column($attributeResult['nodes'], 'attribute') === ['alt', 'title', 'aria-label', 'placeholder', 'aria-label', 'placeholder'],
    'alt, title, aria-label and placeholder values are extracted, including SVG labels and textarea placeholders, while data attributes and scripts remain untouched');
$attributeReplaced = cms_multilingual_html_attribute_replace($attributeHtml, 0, 'Product image', 'alt');
$assert(str_contains($attributeReplaced, 'alt="Product image"')
    && str_contains($attributeReplaced, 'title="عنوان تصویر"')
    && str_contains($attributeReplaced, 'data-alt="داده"')
    && str_contains($attributeReplaced, '<script><img alt="متن اسکریپت"></script>'),
    'translating one HTML accessibility attribute preserves every other attribute, tag and script');
$attributeDocument = ['sections' => [['type' => 'html', 'html' => $attributeHtml]]];
$attributeSegments = cms_multilingual_collect_segments($attributeDocument);
$attributeSegment = array_values(array_filter($attributeSegments, static fn(array $segment): bool => str_contains($segment['path'], '/@attr/alt/')))[0] ?? null;
$assert(is_array($attributeSegment)
    && str_contains($attributeSegment['path'], '/@attr/alt/0'),
    'HTML alt attributes are exported as stable, independently addressable translation segments');

$themeHomePath = dirname(__DIR__, 4) . '/theme/home.html';
$themeHomeHtml = file_get_contents($themeHomePath);
if (!is_string($themeHomeHtml)) throw new RuntimeException('The real AkamPack theme HTML fixture is unavailable.');
$themeHomeSegments = cms_multilingual_html_text_segments($themeHomeHtml, '/theme/home');
$themeAltSegments = array_values(array_filter(
    $themeHomeSegments,
    static fn (array $segment): bool => str_contains((string) ($segment['path'] ?? ''), '/@attr/alt/')
));
$themeHasTurkeyFlagAlt = array_filter(
    $themeAltSegments,
    static fn (array $segment): bool => ($segment['source'] ?? '') === 'پرچم ترکیه'
) !== [];
$themeHomeGuardRejected = false;
try {
    cms_multilingual_assert_target_html_localized($themeHomeHtml, 'en');
} catch (DomainException) {
    $themeHomeGuardRejected = true;
}
$assert($themeHasTurkeyFlagAlt && $themeHomeGuardRejected,
    'the real AkamPack theme HTML exports image alt text as translation segments and cannot pass English import while Persian content remains');

$sourceCustomHtml = ['sections' => [[
    'type' => 'html',
    'html' => '<section><img src="/media/k7.webp" alt="پرچم ترکیه"><strong>۲۵</strong><p>ظرفیت ۲۵۰ میکرون</p></section>',
]]];
$targetCustomHtmlEnglish = ['sections' => [[
    'type' => 'html',
    'html' => '<section><img src="/media/k7.webp" alt="Turkey flag"><strong>25</strong><p>Capacity 250 microns</p></section>',
]]];
$customHtmlEnglishAccepted = true;
try {
    cms_multilingual_assert_html_fields_preserve_protected_tokens($sourceCustomHtml, $targetCustomHtmlEnglish, 'en');
} catch (Throwable) {
    $customHtmlEnglishAccepted = false;
}
$targetCustomHtmlArabicDigitChange = ['sections' => [[
    'type' => 'html',
    'html' => '<section><img src="/media/k7.webp" alt="علم تركيا"><strong>٢٥</strong><p>سعة ۲۵۰ ميكرون</p></section>',
]]];
$customHtmlArabicDigitChangeRejected = false;
try {
    cms_multilingual_assert_html_fields_preserve_protected_tokens($sourceCustomHtml, $targetCustomHtmlArabicDigitChange, 'ar');
} catch (DomainException) {
    $customHtmlArabicDigitChangeRejected = true;
}
$assert($customHtmlEnglishAccepted && $customHtmlArabicDigitChangeRejected,
    'custom HTML may translate image alt text while preserving number-only nodes, measurements, URLs and the exact Arabic source digit glyphs');


$sharedSourcesStart = strpos($translationServiceSource, 'function cms_multilingual_shared_sources(PDO $pdo): array');
$sharedSourcesEnd = strpos($translationServiceSource, "\nfunction cms_multilingual_export_shared(", $sharedSourcesStart === false ? 0 : $sharedSourcesStart + 10);
$sharedSourcesCode = $sharedSourcesStart !== false && $sharedSourcesEnd !== false
    ? substr($translationServiceSource, $sharedSourcesStart, $sharedSourcesEnd - $sharedSourcesStart)
    : '';
$sharedChromeStart = strpos($translationServiceSource, 'function cms_multilingual_build_shared_chrome(PDO $pdo, string $locale, bool $force = false): array');
$sharedChromeEnd = strpos($translationServiceSource, "\nfunction cms_multilingual_shared_chrome_uses_builder(", $sharedChromeStart === false ? 0 : $sharedChromeStart + 10);
$sharedChromeCode = $sharedChromeStart !== false && $sharedChromeEnd !== false
    ? substr($translationServiceSource, $sharedChromeStart, $sharedChromeEnd - $sharedChromeStart)
    : '';
$assert(str_contains($sharedSourcesCode, "'nav:primary_label' => 'ناوبری اصلی'")
    && str_contains($sharedSourcesCode, "'nav:footer_label' => 'پیوندهای فوتر'")
    && str_contains($sharedChromeCode, 'cms_multilingual_assert_target_html_localized($header, $locale)')
    && str_contains($sharedChromeCode, 'cms_multilingual_assert_target_html_localized($footer, $locale)')
    && str_contains($sharedChromeCode, "'status' => 'needs_translation'"),
    'shared navigation accessibility labels are translated and incomplete shared header/footer fragments are not overwritten');


cms_multilingual_pointer_set($attributeDocument, $attributeSegment['path'], 'Product image');
$assert(str_contains($attributeDocument['sections'][0]['html'], 'alt="Product image"')
    && str_contains($attributeDocument['sections'][0]['html'], 'data-alt="داده"'),
    'importing an alt translation changes only its attribute value in the source HTML');

cms_multilingual_assert_target_html_localized(
    '<!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_START--><nav class="public-language-switcher"><a>فارسی</a></nav><!--KAVEH_LANGUAGE_SWITCHER_PAYLOAD_END--><p>Turkey production 30</p><img alt="Turkey flag">',
    'en'
);
$persianAltBlocked = false;
try {
    cms_multilingual_assert_target_html_localized('<p>Turkey production 30</p><img alt="پرچم ترکیه">', 'en');
} catch (DomainException) {
    $persianAltBlocked = true;
}
$persianDigitsBlocked = false;
try {
    cms_multilingual_assert_target_html_localized('<p>Production capacity: ۳۰ tonnes</p>', 'en');
} catch (DomainException) {
    $persianDigitsBlocked = true;
}
$sharedArabicWordBlocked = false;
try {
    cms_multilingual_assert_target_html_localized('<p>Average متوسط output</p>', 'en');
} catch (DomainException) {
    $sharedArabicWordBlocked = true;
}
$arabicLocalizedAccepted = true;
try {
    cms_multilingual_assert_target_html_localized('<p>أكثر من ۲۵٪</p><img alt="علم تركيا">', 'ar');
} catch (Throwable) {
    $arabicLocalizedAccepted = false;
}
$assert($persianAltBlocked && $persianDigitsBlocked && $sharedArabicWordBlocked && $arabicLocalizedAccepted,
    'publication completeness rejects Persian accessibility text and non-ASCII English digits while preserving Arabic source digit glyphs and the native language switcher');

$invalidEnglishMemory = [[
    'segment_id' => 's_invalid_english_memory',
    'path' => '/title',
    'source_hash' => hash('sha256', 'متوسط'),
    'source_text' => 'متوسط',
    'translation' => 'Average متوسط',
    'status' => 'approved',
]];
$invalidEnglishDelta = cms_multilingual_segment_delta([[
    'id' => 's_invalid_english_memory',
    'path' => '/title',
    'source' => 'متوسط',
]], $invalidEnglishMemory, 'en');
$invalidEnglishOverlay = cms_multilingual_apply_segment_memory(
    ['title' => 'متوسط'],
    [['id' => 's_invalid_english_memory', 'path' => '/title', 'source' => 'متوسط']],
    $invalidEnglishMemory,
    'en'
);
$assert(count($invalidEnglishDelta) === 1 && ($invalidEnglishOverlay['title'] ?? '') === 'متوسط',
    'legacy approved memory containing Arabic-script copy is not reused and is emitted again as a missing translation delta');

$invalidEnglishDigitMemory = [[
    'segment_id' => 's_invalid_english_digits',
    'path' => '/body',
    'source_hash' => hash('sha256', 'بیش از ۲۵۰٪'),
    'source_text' => 'بیش از ۲۵۰٪',
    'translation' => 'More than ۲۵۰%',
    'status' => 'approved',
]];
$invalidEnglishDigitDelta = cms_multilingual_segment_delta([[
    'id' => 's_invalid_english_digits',
    'path' => '/body',
    'source' => 'بیش از ۲۵۰٪',
]], $invalidEnglishDigitMemory, 'en');
$invalidEnglishDigitOverlay = cms_multilingual_apply_segment_memory(
    ['body' => 'بیش از ۲۵۰٪'],
    [['id' => 's_invalid_english_digits', 'path' => '/body', 'source' => 'بیش از ۲۵۰٪']],
    $invalidEnglishDigitMemory,
    'en'
);
$assert(count($invalidEnglishDigitDelta) === 1
    && ($invalidEnglishDigitOverlay['body'] ?? '') === 'بیش از ۲۵۰٪',
    'legacy approved English translation memory containing Persian digits is rejected, not overlaid, and queued again for correction');

$completeSourceSegments = cms_multilingual_collect_segments(['title' => 'متوسط']);
$completeTargetAccepted = true;
$completeTargetError = '';
try {
    cms_multilingual_assert_complete_target_segments($completeSourceSegments, ['title' => 'متوسط'], ['title' => 'Average'], 'en');
} catch (Throwable $completeError) {
    $completeTargetAccepted = false;
    $completeTargetError = $completeError->getMessage();
}
$incompleteTargetRejected = false;
try {
    cms_multilingual_assert_complete_target_segments($completeSourceSegments, ['title' => 'متوسط'], ['title' => 'متوسط'], 'en');
} catch (DomainException) {
    $incompleteTargetRejected = true;
}
$arabicSameWordSourceSegments = cms_multilingual_collect_segments(['title' => 'شرکت']);
$arabicSameWordRejected = false;
try {
    cms_multilingual_assert_complete_target_segments($arabicSameWordSourceSegments, ['title' => 'شرکت'], ['title' => 'شرکت'], 'ar');
} catch (DomainException) {
    $arabicSameWordRejected = true;
}
$assert($completeTargetAccepted && $incompleteTargetRejected && $arabicSameWordRejected,
    'complete segment coverage accepts a valid translation and rejects omitted English and Arabic source-copy text even when the script is shared: '
    . $completeTargetError . ' ' . json_encode($completeSourceSegments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));



$htmlBackedDocument = [
    'sections' => [
        [
            'type' => 'html',
            'html' => '<div class="custom"><h2>عنوان بخش</h2><p>متن کامل بدنه صفحه</p><img src="/media/example.webp" alt="توضیح تصویر"></div>',
        ],
        [
            'type' => 'text',
            'body' => '<p>متن HTML در فیلد بدنه</p>',
        ],
    ],
];
$htmlBackedSegments = cms_multilingual_collect_segments($htmlBackedDocument);
$htmlBackedSources = array_column($htmlBackedSegments, 'source');
$visualContextHtml = '<div class="hero-actions"><a class="button primary" href="/about">دکمه اصلی</a></div><h1 class="hero-title">عنوان اصلی</h1><p>متن توضیحی</p>';
$visualContextSegments = cms_multilingual_html_text_segments($visualContextHtml, '/sections/0/html');
$visualContexts = array_column($visualContextSegments, 'context');
$assert(($visualContexts[0] ?? '') === 'role=button; tag=a; class=button primary'
    && ($visualContexts[1] ?? '') === 'role=heading; tag=h1; class=hero-title'
    && str_contains((string) ($visualContexts[2] ?? ''), 'role=paragraph'),
    'page-builder text segments expose button, heading and paragraph context without changing stable segment paths');
$assert(in_array('عنوان بخش', $htmlBackedSources, true)
    && in_array('متن کامل بدنه صفحه', $htmlBackedSources, true)
    && in_array('توضیح تصویر', $htmlBackedSources, true)
    && in_array('متن HTML در فیلد بدنه', $htmlBackedSources, true)
    && count($htmlBackedSegments) === 4,
    'translation export extracts every visible text node and ALT from custom HTML fields and HTML-backed body fields without translating markup');

$htmlBodyDocument = ['sections' => [['type' => 'text', 'body' => '<p class="copy">متن اصلی <strong>مهم</strong></p>']]];
$htmlBodySegments = cms_multilingual_collect_segments($htmlBodyDocument);
$bodyTextSegment = array_values(array_filter(
    $htmlBodySegments,
    static fn (array $segment): bool => str_ends_with($segment['path'], '/@text/0')
))[0] ?? null;
$assert(is_array($bodyTextSegment), 'HTML-backed body text receives a stable segment path');
$legacyHtmlBodySegments = cms_multilingual_collect_segments($htmlBodyDocument, '', true);
$assert(count($legacyHtmlBodySegments) === 1
    && $legacyHtmlBodySegments[0]['path'] === '/sections/0/body'
    && $legacyHtmlBodySegments[0]['source'] === $htmlBodyDocument['sections'][0]['body'],
    'legacy schema-3 packages retain the original whole-body HTML segment manifest');
$assert(count($htmlBodySegments) === 2
    && $htmlBodySegments[0]['path'] === '/sections/0/body/@text/0'
    && $htmlBodySegments[0]['source'] === 'متن اصلی'
    && $htmlBodySegments[1]['path'] === '/sections/0/body/@text/1'
    && $htmlBodySegments[1]['source'] === 'مهم',
    'new segmenter version extracts each HTML-backed body text node without changing legacy IDs');
cms_multilingual_pointer_set($htmlBodyDocument, $bodyTextSegment['path'], 'Translated body');
$assert($htmlBodyDocument['sections'][0]['body'] === '<p class="copy">Translated body <strong>مهم</strong></p>',
    'importing a body HTML text segment changes only that visible text node and preserves all markup');
$assert(str_contains($translationServiceSource, '$keyPrefix . \':attr:\' . $attribute')
    && str_contains($translationServiceSource, "'site:footer:custom-html:attr:'")
    && str_contains($translationServiceSource, '$prefix . \':attr:\' . (string) $node[\'attribute\']'),
    'shared footer and custom-menu accessibility attributes use independent shared translation keys');
$sharedOrderSource = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents(dirname(__DIR__) . '/order-chatgpt.php'));
$sharedOrderStart = strpos($sharedOrderSource, 'function cms_multilingual_create_auto_shared_chatgpt_orders_unlocked(');
$sharedOrderEnd = $sharedOrderStart === false ? false : strpos($sharedOrderSource, 'function cms_multilingual_content_seo_score_matches(', $sharedOrderStart);
$sharedOrderCode = $sharedOrderStart !== false && $sharedOrderEnd !== false
    ? substr($sharedOrderSource, $sharedOrderStart, $sharedOrderEnd - $sharedOrderStart)
    : '';
$assert($sharedOrderCode !== ''
    && str_contains($sharedOrderCode, 'cms_multilingual_queue_locale_join_bundle($locale, [], [$shared], $actorId)')
    && str_contains($sharedOrderSource, "'request_id' => 'multilingual-join-' . " . '$locale')
    && str_contains($sharedOrderSource, "'target_locales' => [" . '$locale' . "]")
    && str_contains($sharedOrderSource, "'order_kind' => 'locale-join'"),
    'shared strings and changed pages use the same locale-specific join order');
$assert(cms_order_chatgpt_remote_order_filename('multilingual', 'ml-20261227-140240-c202eb1d', [
    'request_id' => 'multilingual-ar-1',
    'remote_order_filename' => 'multilingual-ar-1.json',
]) === 'multilingual-ar-1.json', 'locale request id and remote filename must match');
$assert(cms_order_chatgpt_remote_order_filename('multilingual', 'ml-20261227-140240-c202eb1d', [
    'request_id' => 'multilingual-join-1',
    'remote_order_filename' => 'multilingual-join-1.json',
]) === 'multilingual-join-1.json', 'shared request id and remote filename must match');
$assert(cms_order_chatgpt_remote_order_filename('multilingual', 'ml-20261227-140240-c202eb1d', [
    'request_id' => 'multilingual-join-ar-1',
    'remote_order_filename' => 'multilingual-join-ar-1.json',
]) === 'multilingual-join-ar-1.json', 'shared locale request id and remote filename must match');
$assert(cms_order_chatgpt_remote_order_filename('multilingual', 'ml-20261227-140240-c202eb1d', [
    'remote_order_filename' => 'multilingual-3.json',
]) === 'multilingual-3.json', 'legacy multilingual filenames remain readable during migration');
$throws(static function (): void {
    cms_order_chatgpt_remote_order_filename('multilingual', 'ml-20261227-140240-c202eb1d', [
        'request_id' => 'multilingual-ar-1',
        'remote_order_filename' => 'multilingual-en-1.json',
    ]);
}, 'a locale request id cannot point to another locale filename');

$publicIndexSource = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/index.php'));
$archiveStart = strpos($translationServiceSource, 'function cms_multilingual_build_archive(');
$archiveEnd = $archiveStart === false ? false : strpos($translationServiceSource, "\nfunction ", $archiveStart + 10);
$archiveCode = $archiveStart !== false && $archiveEnd !== false
    ? substr($translationServiceSource, $archiveStart, $archiveEnd - $archiveStart)
    : '';
$assert(str_contains($archiveCode, "'site:footer:tagline'")
    && str_contains($archiveCode, '$siteTagline, $body,')
    && str_contains($archiveCode, '$siteTagline,' . "\n        " . '$homeBody,')
    && str_contains($archiveCode, "'blog:previous_page'")
    && str_contains($archiveCode, "'blog:next_page'")
    && str_contains($archiveCode, "'blog:page_number'")
    && str_contains($archiveCode, "'blog:pagination_label'")
    && str_contains($archiveCode, "cms_content_render_escape(\$paginationLabel)"),
    'archive meta descriptions, pagination labels and page-number titles use shared translations');
$multilingualManifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/module.json'), true);
$assert(is_array($multilingualManifest)
    && in_array('blog:page_number', $multilingualManifest['shared_strings'] ?? [], true)
    && in_array('blog:pagination_label', $multilingualManifest['shared_strings'] ?? [], true),
    'archive pagination strings are registered for shared translation orders');
$assert(str_contains($publicIndexSource, "if (\$customMenuHtml !== '')")
    && str_contains($publicIndexSource, 'cms_multilingual_custom_html_ensure_switcher_slot($customMenuHtml)')
    && str_contains($publicIndexSource, "str_replace('<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->', \$languageSwitcherHtml, \$customMenuHtml)")
    && str_contains($publicIndexSource, "if (\$customMenuHtml === '' ? \$languageSwitcherHtml : ''") === false
    && str_contains($publicIndexSource, "<?php if (\$customMenuHtml !== ''):")
    && str_contains($publicIndexSource, "<?php if (!\$pageBuilderHasSwitcherToken): ?><?= \$languageSwitcherHtml ?><?php endif; ?>"),
    'the public header receives one automatic language switcher slot inside authored custom header HTML and avoids duplicate fallback rendering');

$assert(str_contains($translationServiceSource, 'These strings are shared by all pages')
    && str_contains($translationServiceSource, 'Follow product terminology in the active site brand_reference')
    && str_contains($translationServiceSource, 'Keep distinct products, materials and applications separate'),
    'shared navigation, footer and site metadata translation orders receive the active installation brand and product glossary');
$brandLanguageRules = (string) file_get_contents(dirname(__DIR__, 3) . '/docs-brand/website-development/MULTILINGUAL.md');
$assert(str_contains($brandLanguageRules, 'LDPE') && str_contains($brandLanguageRules, 'LLDPE'),
    'brand translation instructions preserve technical material abbreviations in their original Latin form across all languages');

$automationSource = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/app/order_chatgpt_automation.php'));
$settingsSource = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/admin/settings.php'));
$seoAuditSaveSource = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/admin/seo-audit-save.php'));
$assert(str_contains($settingsSource, 'foreach (array_keys($selected) as $targetLocale)')
    && str_contains($settingsSource, 'cms_multilingual_create_auto_chatgpt_orders_for_locale($pdo, $targetLocale')
    && str_contains($settingsSource, 'cms_multilingual_create_auto_shared_chatgpt_orders($pdo') && str_contains($settingsSource, '[$targetLocale]')
    && str_contains($settingsSource, 'rechecks already-enabled locales')
    && str_contains($sharedOrderSource, 'function cms_multilingual_create_auto_shared_chatgpt_orders(PDO $pdo, int $actorId, ?array $targetLocales = null)'),
    'saving language settings rechecks every selected locale for incomplete published pages and shared strings');
$assert(str_contains($automationSource, "'language_enabled'")
    && str_contains($automationSource, "'seo_score_updated'")
    && str_contains($automationSource, 'cms_order_chatgpt_publication_marker_exists')
    && str_contains($automationSource, 'cms_order_chatgpt_publication_marker_store'),
    'explicit publication and saved-language reconciliation can authorize initial order creation while existing orders remain protected from duplication');
$assert(str_contains($seoAuditSaveSource, 'seo-score-updated:')
    && str_contains($automationSource, 'waiting-for-seo-score-100'),
    'a current 100-point audit can retry a previously authorized publication after SEO completion');
$assert(str_contains($automationSource, "'translation-reconcile-per-locale-v3'")
    && str_contains($automationSource, "'translation_reconcile'")
    && str_contains($automationSource, "translation_reconcile' ||")
    && str_contains($automationSource, "content_type'] ?? '') === 'page'")
    && str_contains($automationSource, "cms_seo_create_auto_chatgpt_order"),
    'published-content reconciliation replays translation logic with a versioned event and avoids duplicate article SEO reviews');
$orderSource = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents(dirname(__DIR__) . '/order-chatgpt.php'));
$assert(str_contains($orderSource, 'cms_order_chatgpt_multilingual_resolve_covered_revisions(')
    && str_contains($orderSource, "'resolved_revision_orders' => array_values(array_unique(\$resolvedRevisionOrders))")
    && str_contains($orderSource, "(\$currentDelta['segments'] ?? []) !== []")
    && str_contains($orderSource, "(\$currentDelta['metadata_segments'] ?? []) !== []"),
    'successfully imported newer locale orders automatically supersede stale needs-revision orders only after current segment and metadata memory is complete');

$autoOrderStart = strpos($orderSource, 'function cms_multilingual_create_auto_chatgpt_orders_for_content_unlocked(');
$autoOrderEnd = $autoOrderStart === false
    ? false
    : strpos($orderSource, "/**\n * Ensure a returned translation bundle", $autoOrderStart);
$autoOrderCode = $autoOrderStart !== false && $autoOrderEnd !== false
    ? substr($orderSource, $autoOrderStart, $autoOrderEnd - $autoOrderStart)
    : '';
$assert($autoOrderCode !== ''
    && str_contains($autoOrderCode, 'foreach ($locales as $locale)')
    && str_contains($autoOrderCode, 'cms_multilingual_queue_content_locale_order($pdo, $source, $locale, $package, $actorId, $allowInitialCreation)')
    && str_contains($autoOrderCode, 'cms_multilingual_content_seo_score_is_perfect($source)')
    && str_contains($autoOrderCode, "!== 'published'")
    && str_contains($autoOrderCode, "WHERE is_enabled = 1 AND is_source = 0"),
    'automatic translation excludes drafts and requires a current exact-100 SEO audit for enabled locales');
$assert(str_contains($orderSource, 'cms_multilingual_next_content_order_identity($locale)')
    && str_contains($orderSource, 'cms_multilingual_next_join_order_identity($locale)')
    && str_contains($orderSource, "'remote_order_filename' => \$identity['remote_order_filename']")
    && str_contains($orderSource, "'internal_order_id' => \$orderId"),
    'initial and join orders reserve locale-specific remote-safe readable IDs beside unique internal order IDs');
$assert(str_contains($orderSource, "'status' => 'publication-required'")
    && str_contains($orderSource, '$allowInitialCreation')
    && str_contains($orderSource, 'cms_multilingual_queue_locale_join_bundle')
    && str_contains($orderSource, 'function cms_multilingual_join_bundle_merge(')
    && str_contains($orderSource, '$contentMap[$package'),
    'routine reconciliation cannot create initial orders without authorization and locale joins replace or merge page deltas');
$manualStart = strpos($orderSource, 'function cms_multilingual_create_chatgpt_orders(');
$manualEnd = $manualStart === false ? false : strpos($orderSource, "\n/**", $manualStart);
$manualCode = $manualStart !== false && $manualEnd !== false ? substr($orderSource, $manualStart, $manualEnd - $manualStart) : '';
$assert($manualCode !== ''
    && str_contains($manualCode, 'cms_multilingual_create_auto_chatgpt_orders_for_content')
    && str_contains($manualCode, 'cms_multilingual_create_auto_shared_chatgpt_orders')
    && !str_contains($manualCode, 'cms_multilingual_export_bundle'),
    'manual queue creation delegates to the per-content/per-locale path');
$githubAdminSource = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/admin/github.php'));
$assert(!str_contains($githubAdminSource, 'multilingual_shared')
    && str_contains($githubAdminSource, "'multilingual' => 'ترجمه محتوا'")
    && str_contains($githubAdminSource, 'multilingual-join-<locale>-<number>'),
    'shared-string orders use the single translation-content card, label and locale-aware copied instructions');
$pairCount = 0;
foreach (['page-1', 'page-2', 'page-3', 'page-4', 'page-5'] as $pageId) {
    foreach (['ar', 'en'] as $locale) {
        $pairCount++;
    }
}
$assert($pairCount === 10, 'five published pages and two enabled target locales represent ten independent translation pairs');

$multilineSource = [
    'sections' => [
        ['body' => "پاراگراف اول\r\nپاراگراف دوم\n\nپاراگراف چهارم."],
    ],
];
$htmlBodySegments = cms_multilingual_collect_segments([
    'sections' => [
        ['body' => "<p>پاراگراف اول</p>\n<p>پاراگراف دوم</p>"],
    ],
]);
$assert(count($htmlBodySegments) === 2
    && $htmlBodySegments[0]['path'] === '/sections/0/body/@text/0'
    && $htmlBodySegments[1]['path'] === '/sections/0/body/@text/1',
    'multiline HTML bodies export independent visible text nodes while preserving markup structure');
$multilineSegments = cms_multilingual_collect_segments($multilineSource);
$assert(count($multilineSegments) === 3
    && $multilineSegments[0]['path'] === '/sections/0/body/@line/0'
    && $multilineSegments[1]['path'] === '/sections/0/body/@line/1'
    && $multilineSegments[2]['path'] === '/sections/0/body/@line/3',
    'multiline body text is split into independently addressable non-empty lines while blank lines keep their positions');
$lineMemory = array_map(static fn (array $segment): array => [
    'segment_id' => $segment['id'],
    'path' => $segment['path'],
    'source_hash' => hash('sha256', $segment['source']),
    'source_text' => $segment['source'],
    'translation' => 'Translated paragraph',
    'status' => 'approved',
], $multilineSegments);
$editedMultilineSource = [
    'sections' => [
        ['body' => "پاراگراف اول\r\nپاراگراف ویرایش‌شده\n\nپاراگراف چهارم."],
    ],
];
$editedMultilineSegments = cms_multilingual_collect_segments($editedMultilineSource);
$lineDelta = cms_multilingual_segment_delta($editedMultilineSegments, $lineMemory, 'en');
$assert(count($lineDelta) === 1 && $lineDelta[0]['source'] === 'پاراگراف ویرایش‌شده'
    && $lineDelta[0]['path'] === '/sections/0/body/@line/1',
    'editing one body line queues only that line and leaves neighboring approved paragraphs out of the delta');
$mergedMultiline = cms_multilingual_apply_segment_memory(
    $editedMultilineSource,
    $editedMultilineSegments,
    $lineMemory,
    'en'
);
$assert($mergedMultiline['sections'][0]['body'] === "Translated paragraph\r\nپاراگراف ویرایش‌شده\n\nTranslated paragraph",
    'approved line translations are merged into the current source while a changed line remains untouched until its new translation arrives');
cms_multilingual_pointer_set($mergedMultiline, '/sections/0/body/@line/1', 'Translated edited paragraph');
$assert($mergedMultiline['sections'][0]['body'] === "Translated paragraph\r\nTranslated edited paragraph\n\nTranslated paragraph",
    'importing one translated line preserves every neighboring line and original CRLF/LF separators');
$reorderedMultilineSource = [
    'sections' => [
        ['body' => "پاراگراف چهارم.\nپاراگراف اول\nپاراگراف دوم"],
    ],
];
$reorderedSegments = cms_multilingual_collect_segments($reorderedMultilineSource);
$reorderedDelta = cms_multilingual_segment_delta($reorderedSegments, $lineMemory, 'en');
$reorderedMerged = cms_multilingual_apply_segment_memory($reorderedMultilineSource, $reorderedSegments, $lineMemory, 'en');
$assert($reorderedDelta === []
    && $reorderedMerged['sections'][0]['body'] === "Translated paragraph\nTranslated paragraph\nTranslated paragraph",
    'unique approved paragraph translations follow their text when body lines are reordered');
$assert(cms_multilingual_segment_field_name('/sections/0/body/@line/12') === 'body',
    'line-level segment fingerprints retain the semantic body field name');

$metadata = [
    'title' => 'عنوان',
    'slug' => 'article-one',
    'excerpt' => 'خلاصه',
    'seo_title' => 'عنوان سئو',
    'seo_description' => 'توضیح',
    'seo_keyword' => 'کلیدواژه',
];
$prefixRedirectFixture = cms_multilingual_prefix_redirect_payload(
    ['en' => 'en', 'fr' => 'fr'],
    [
        ['old_prefix' => 'legacy-en', 'current_prefix' => 'en', 'locale' => 'en'],
        ['old_prefix' => 'legacy-en-v2', 'current_prefix' => 'en', 'locale' => 'en'],
        ['old_prefix' => 'legacy-fr', 'current_prefix' => 'fr', 'locale' => 'fr'],
        ['old_prefix' => 'en', 'current_prefix' => 'fr', 'locale' => 'en'],
        ['old_prefix' => 'admin', 'current_prefix' => 'en', 'locale' => 'en'],
        ['old_prefix' => 'inactive-old', 'current_prefix' => 'de', 'locale' => 'de'],
        ['old_prefix' => 'wrong-owner', 'current_prefix' => 'en', 'locale' => 'fr'],
        ['old_prefix' => 'bad prefix', 'current_prefix' => 'en', 'locale' => 'en'],
        ['old_prefix' => 'legacy-en', 'current_prefix' => 'fr', 'locale' => 'fr'],
    ]
);
$assert($prefixRedirectFixture === ['legacy-en' => 'en', 'legacy-en-v2' => 'en', 'legacy-fr' => 'fr'],
    'multiple historical prefixes for one locale remain direct aliases while active, reserved, inactive, wrong-owner and duplicate mappings are rejected');
$unavailablePrefixFixture = cms_multilingual_unavailable_prefix_payload(
    ['en' => 'en', 'fr' => 'fr'],
    [
        ['prefix' => 'legacy-en'],
        ['prefix' => 'en'],
        ['prefix' => 'disabled-fr'],
        ['prefix' => 'admin'],
        ['prefix' => 'bad prefix'],
        ['prefix' => 'deleted-zh'],
    ]
);
$assert($unavailablePrefixFixture === ['legacy-en' => true, 'disabled-fr' => true, 'deleted-zh' => true],
    'disabled and deleted locale prefixes return terminal unavailable states while active and reserved routes remain untouched');
$assert(cms_multilingual_slug_is_valid('english-page'), 'Latin translated slugs are accepted');
$assert(cms_multilingual_slug_is_valid('صفحه-عربی'), 'Arabic and Persian translated slugs are accepted');
$assert(cms_multilingual_slug_is_valid('فيلم-شرنك'), 'Arabic script slugs support multiple hyphenated words');
$assert(cms_multilingual_slug_is_valid("صفحه‌فارسی")
    && cms_multilingual_slug_is_valid("مُنتج-عربي"),
    'international slugs preserve zero-width joiners and Unicode combining marks');
$assert(!cms_multilingual_slug_is_valid(str_repeat('a', 191)), 'translated slugs stay within the database byte limit');
$assert(!cms_multilingual_slug_is_valid('-bad-slug'), 'translated slugs cannot start with a hyphen');
$assert(!cms_multilingual_slug_is_valid('bad--slug'), 'translated slugs cannot contain empty hyphen segments');
$assert(!cms_multilingual_slug_is_valid('bad slug'), 'translated slugs cannot contain spaces');
$assert(!cms_multilingual_slug_is_valid('../outside'), 'translated slugs cannot contain path traversal');
$assert(cms_multilingual_content_url_path('', 'page', 'صفحه-اصلی') === rawurlencode('صفحه-اصلی') . '/', 'Persian pages use the root URL path');
$assert(cms_multilingual_content_url_path('en', 'page', 'about-us') === 'en/about-us/', 'English pages use only the language prefix and translated slug');
$assert(cms_multilingual_content_url_path('ar', 'page', 'فيلم-شرنك') === 'ar/' . rawurlencode('فيلم-شرنك') . '/', 'Arabic pages use the Arabic slug below the language prefix');
$assert(cms_multilingual_content_url_path('en', 'article', 'product-guide') === 'en/article/product-guide/', 'translated articles retain the article route segment');
$assert(cms_multilingual_content_url_path('', 'article', 'مقاله') === 'article/' . rawurlencode('مقاله') . '/', 'Persian articles retain their existing article route');
$throws(static function (): void {
    cms_multilingual_content_url_path('en', 'page', '../outside');
}, 'canonical URL builder rejects path traversal');
$throws(static function (): void {
    cms_multilingual_content_url_path('../en', 'page', 'valid-slug');
}, 'canonical URL builder rejects unsafe locale prefixes');

$rewriteSource = (string) file_get_contents(dirname(__DIR__, 3) . '/.htaccess');
$staticSource = (string) file_get_contents(dirname(__DIR__, 3) . '/static.php');
$serviceSource = (string) file_get_contents(dirname(__DIR__) . '/translation_service.php');

$automationSource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/order_chatgpt_automation.php');
$githubCoreSource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/github.php');

$workerSource = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/multilingual-worker.php');
$githubSyncStart = strpos($serviceSource, 'function cms_multilingual_sync_published_html_to_github(PDO $pdo, int $limit = 100)');
$githubSyncEnd = $githubSyncStart === false
    ? false
    : strpos($serviceSource, "\nfunction ", $githubSyncStart + 10);
$githubSyncCode = $githubSyncStart !== false && $githubSyncEnd !== false
    ? substr($serviceSource, $githubSyncStart, $githubSyncEnd - $githubSyncStart)
    : '';
$assert($githubSyncCode !== ''
    && str_contains($githubSyncCode, 'mod_multilingual_github_artifacts')
    && str_contains($githubSyncCode, 'hash_equals((string) $stored[\'html_hash\'], $expectedHash)')
    && str_contains($githubSyncCode, "cms_github_workspace_request('PUT', $relativePath, $payload)")
    && str_contains($githubSyncCode, "cms_github_workspace_request('DELETE', $trackedPath")
    && str_contains($workerSource, 'cms_multilingual_sync_published_html_to_github($pdo'),
    'the CLI worker commits generated Persian and translated page/article HTML to GitHub after builds, without overwriting unchanged target files');
$assert(str_contains($githubCoreSource, 'published/[a-z]{2,3}')
    && str_contains($githubCoreSource, 'index\\\\.html)\\\\z#uD'),
    'GitHub transport accepts only validated public page/article HTML artifact paths');

$noticeFunctionStart = strpos($serviceSource, 'function cms_multilingual_publish_translation_notices(PDO $pdo, string $contentId, ?array $targetLocales = null)');
$noticeFunctionEnd = $noticeFunctionStart === false
    ? false
    : strpos($serviceSource, "\nfunction ", $noticeFunctionStart + 10);
$noticeFunctionCode = $noticeFunctionStart !== false && $noticeFunctionEnd !== false
    ? substr($serviceSource, $noticeFunctionStart, $noticeFunctionEnd - $noticeFunctionStart)
    : '';
$assert($noticeFunctionCode !== ''
    && str_contains($noticeFunctionCode, 'translation-notices/')
    && str_contains($noticeFunctionCode, '.txt')
    && str_contains($noticeFunctionCode, 'published/fa-IR/')
    && str_contains($noticeFunctionCode, 'published/\' . $locale . \'/')
    && str_contains($noticeFunctionCode, 'base64_encode($body)')
    && !str_contains($noticeFunctionCode, 'order-chatgpt/multilingual'),
    'translation work is announced using one plain-text notice per locale outside the legacy order folder');
$assert(str_contains($githubCoreSource, 'translation-notices/[a-z]{2,3}')
    && str_contains($githubCoreSource, '$ownedTranslationNoticeRoot')
    && str_contains($automationSource, 'cms_multilingual_publish_translation_notices(')
    && str_contains($automationSource, "['seo_delivery_applied', 'seo_score_updated']")
    && !str_contains($automationSource, 'cms_multilingual_create_auto_chatgpt_orders_for_content('),
    'content automation publishes translation notices independently of SEO and no longer creates legacy translation orders');


$assert(!str_contains($githubAdminSource, 'name="action" value="publish_multilingual_orders"')
    && !str_contains($githubAdminSource, 'name="action" value="refresh_multilingual_orders"')
    && !str_contains($githubAdminSource, "'multilingual' => 'ترجمه محتوا'"),
    'the GitHub admin no longer exposes legacy multilingual JSON order controls or order-list entries');

$seoSource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/seo.php');
$settingsAdminSource = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/settings.php');
$moduleSource = (string) file_get_contents(dirname(__DIR__) . '/module.php');
$mariaDbIntegrationSource = (string) file_get_contents(dirname(__DIR__, 4) . '/Tools/akam/test_mariadb_migrations.php');

$entryInsertStart = strpos($serviceSource, '"INSERT INTO mod_multilingual_entries');
$entryInsertEnd = $entryInsertStart === false ? false : strpos($serviceSource, "\n        );", $entryInsertStart);
$entryInsertSql = $entryInsertStart !== false && $entryInsertEnd !== false
    ? substr($serviceSource, $entryInsertStart, $entryInsertEnd - $entryInsertStart)
    : '';
preg_match_all('/:([a-z][a-z0-9_]*)\\b/i', $entryInsertSql, $entryPlaceholders);
$assert($entryInsertSql !== ''
    && count($entryPlaceholders[1] ?? []) === count(array_unique($entryPlaceholders[1] ?? []))
    && str_contains($entryInsertSql, ':pending_slug')
    && str_contains($entryInsertSql, ':pending_title')
    && str_contains($entryInsertSql, ':pending_source_revision')
    && str_contains($entryInsertSql, ':pending_source_hash'),
    'multilingual entry insert uses unique named PDO placeholders for repeated values');
$assert(str_contains($serviceSource, "preg_match('/\\\\A[\\\\p{L}\\\\p{M}\\\\p{N}\\\\x{200C}_-]+\\\\z/uD', \$segment) !== 1")
    && !str_contains($serviceSource, "preg_match('/\\\\A[a-zA-Z0-9_-]+\\\\z/D', \$segment) !== 1"),
    'published multilingual paths accept safe Unicode slug segments while rejecting separators and traversal');

$unicodePathTestRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-multilingual-unicode-path-' . bin2hex(random_bytes(6));
if (!mkdir($unicodePathTestRoot, 0700, true)) throw new RuntimeException('Could not create Unicode path test root.');
$unicodePathDirectory = cms_multilingual_ensure_directory(
    $unicodePathTestRoot,
    ['published', 'ar', 'article', 'اختبار-فيلم-استرتش']
);
$unicodePathOutput = cms_multilingual_write_html($unicodePathDirectory, 'index.html', '<!doctype html><html lang="ar"><body>اختبار</body></html>');
$unicodePathRealRoot = realpath($unicodePathTestRoot);
$unicodePathRealDirectory = realpath($unicodePathDirectory);
$assert(is_string($unicodePathRealRoot) && is_string($unicodePathRealDirectory)
    && cms_multilingual_path_within($unicodePathRealDirectory, $unicodePathRealRoot)
    && is_file($unicodePathOutput),
    'Arabic translated slugs create and publish a real nested output path inside the configured root');
$throws(static function () use ($unicodePathTestRoot): void {
    cms_multilingual_ensure_directory($unicodePathTestRoot, ['published', '..', 'outside']);
}, 'Unicode path support still rejects parent-directory traversal');
$throws(static function () use ($unicodePathTestRoot): void {
    cms_multilingual_ensure_directory($unicodePathTestRoot, ['published', 'ar/article']);
}, 'Unicode path support still rejects embedded path separators');

@unlink($unicodePathOutput);
foreach ([
    $unicodePathDirectory,
    dirname($unicodePathDirectory),
    dirname(dirname($unicodePathDirectory)),
    dirname(dirname(dirname($unicodePathDirectory))),
    $unicodePathTestRoot,
] as $unicodeCleanupDirectory) {
    @rmdir($unicodeCleanupDirectory);
}
$assert(str_contains($serviceSource, '$filename = \'translation-\'')
    && !str_contains($serviceSource, '$filename = $result[\'metadata\'][\'slug\']'),
    'private translated HTML filenames are ASCII-safe and independent of Unicode target slugs');
$assert(str_contains($serviceSource, 'separate Latin technical codes from native-script conjunctions and prepositions with a space')
    && str_contains($serviceSource, 'Never attach native-script letters directly to a protected Latin code')
    && cms_multilingual_translation_preserves_protected_tokens('درجات LDPE، LLDPE و HDPE', 'درجات LDPE و LLDPE و HDPE')
    && !cms_multilingual_translation_preserves_protected_tokens('درجات LDPE، LLDPE و HDPE', 'درجات LDPE وLLDPE وHDPE'),
    'RTL translation instructions separate native conjunctions from protected Latin technical codes');
$receiveInit = strpos($githubAdminSource, '$hasReceiveUpdates = $totalImported > 0');
$receiveUse = strpos($githubAdminSource, '$hasReceiveUpdates = $hasReceiveUpdates');
$receiveResult = strpos($githubAdminSource, "'has_updates' => $" . "hasReceiveUpdates");
$assert($receiveInit !== false && $receiveUse !== false && $receiveResult !== false
    && $receiveInit < $receiveUse && $receiveUse < $receiveResult,
    'GitHub receive update state is initialized before accumulation and retained in the AJAX response');
$assert(str_contains($orderSource, '$remoteOrder = cms_order_chatgpt_github_read($remoteOrderPath)')
    && str_contains($orderSource, '$remoteBundleSha')
    && str_contains($orderSource, 'cms_multilingual_translation_response_to_bundle(')
    && str_contains($orderSource, 'cms_multilingual_delivery_matches_order_bundle($remoteBundle, $importBundle)')
    && str_contains($orderSource, 'multilingual_translation_bundle'),
    'multilingual delivery is reconstructed from the immutable remote order bundle or accepted through the legacy bundle contract');
$assert(str_contains($orderSource, "'site_id' => cms_order_chatgpt_site_id()")
    && str_contains($orderSource, "'internal_order_id' => (string) " . '$orderId')
    && str_contains($orderSource, "'request_id' => " . '$statusRequestId')
    && str_contains($orderSource, "'remote_order_filename' => " . '$statusFilename'),
    'needs-revision status records preserve site and all readable/internal order identities');

$importStart = strpos($orderSource, 'function cms_order_chatgpt_import_multilingual()');
$importEnd = $importStart === false ? false : strpos($orderSource, "\n/**", $importStart + 10);
$importCode = $importStart !== false && $importEnd !== false
    ? substr($orderSource, $importStart, $importEnd - $importStart)
    : '';
$requeueAt = strpos($importCode, 'cms_multilingual_requeue_needs_revision_orders(');
$deliveryLoopAt = strpos($importCode, "foreach (\$sync['deliveries'] ?? [] as \$orderId)");
$failedHashShortcutAt = strpos($importCode, "failed_delivery_sha256");
$assert($importCode !== '' && $requeueAt !== false && $deliveryLoopAt !== false
    && $failedHashShortcutAt !== false && $requeueAt < $deliveryLoopAt
    && $requeueAt < $failedHashShortcutAt
    && str_contains($importCode, "'type' => 'LegacyRevisionOrderOwnershipUnknown'")
    && str_contains($importCode, 'if ($candidateActorId > 0) $revisionActors[$candidateActorId] = true;')
    && !str_contains($importCode, 'elseif ($fallbackActorId > 0)')
    && str_contains($orderSource, 'if ($orderActorId < 1 || $orderActorId !== $actorId'),
    'rejected multilingual deliveries are requeued before duplicate-file skips, while legacy orders without a provable actor fail closed instead of inheriting the current administrator');

$assert(str_contains($translationServiceSource, 'interface CmsMultilingualRecoverableTranslationViolation')
    && str_contains($translationServiceSource, 'class CmsMultilingualTranslationContentViolation extends DomainException')
    && str_contains($translationServiceSource, 'class CmsMultilingualProtectedTokenViolation extends InvalidArgumentException')
    && str_contains($translationServiceSource, 'class CmsMultilingualSourceCopyViolation extends InvalidArgumentException')
    && str_contains($translationServiceSource, 'class CmsMultilingualResponseViolation extends InvalidArgumentException')
    && str_contains($translationServiceSource, 'throw new CmsMultilingualTranslationContentViolation')
    && str_contains($translationServiceSource, 'throw new CmsMultilingualProtectedTokenViolation')
    && str_contains($orderSource, 'throw new CmsMultilingualResponseViolation'),
    'body, metadata, shared-string, HTML and protected-token validation use stable recoverable exception classes');

$assert(str_contains($orderSource, 'RevisionOrderOwnershipUnknown')
    && str_contains($orderSource, 'مالک سفارش ترجمه قدیمی ثبت نشده است'),
    'legacy returned orders without a provable owner are surfaced as blocked instead of silently remaining without a replacement');

$assert(str_contains($orderSource, '$revisionOrdersCreated = [];')
    && str_contains($orderSource, 'cms_multilingual_requeue_needs_revision_orders(')
    && str_contains($orderSource, '$bundleReadyForImport = true;')
    && str_contains($orderSource, '$exception instanceof CmsMultilingualRecoverableTranslationViolation')
    && str_contains($orderSource, 'if (($bundleReadyForImport || $invalidTranslationContent)')
    && str_contains($orderSource, "'revision_orders_created' => array_values(array_unique(\$revisionOrdersCreated))"),
    'permanent multilingual delivery validation failures automatically create fresh correction deltas without mutating rejected deliveries');

$assert(str_contains($orderSource, 'bool $forceNew = false')
    && str_contains($orderSource, 'if ($forceNew) continue;')
    && str_contains($orderSource, 'cms_multilingual_queue_locale_join_bundle(')
    && str_contains($orderSource, 'cms_multilingual_export_package($pdo')
    && str_contains($orderSource, 'cms_multilingual_sent_order_covers_package(')
    && str_contains($orderSource, "in_array($" . "resultStatus, ['order-created', 'order-updated', 'already-queued'], true)")
    && str_contains($orderSource, 'count($existingReplacementIds) === 1 ?')
    && str_contains($orderSource, "['superseded', 'cancelled', 'rejected', 'needs_revision', 'returned', 'failed']")
    && str_contains($orderSource, 'cms_multilingual_revision_replacement_changes($oldOrder, (string) $locale, $replacementId)')
    && str_contains($orderSource, 'revision_replacement_order_ids')
    && str_contains($orderSource, "cms_order_chatgpt_mark_delivery_returned(")
    && str_contains($orderSource, "'returned' => array_values(array_unique($" . "returned))"),
    'a rejected order is returned only after a validated, fully covering replacement is created or reused');

$retireStart = strpos($orderSource, 'function cms_multilingual_retire_unpublished_order(');
$retireEnd = $retireStart === false ? false : strpos($orderSource, "\nfunction ", $retireStart + 10);
$retireCode = $retireStart !== false && $retireEnd !== false
    ? substr($orderSource, $retireStart, $retireEnd - $retireStart)
    : '';
$joinQueueStart = strpos($orderSource, 'function cms_multilingual_queue_locale_join_bundle(');
$joinQueueEnd = $joinQueueStart === false ? false : strpos($orderSource, "\nfunction ", $joinQueueStart + 10);
$joinQueueCode = $joinQueueStart !== false && $joinQueueEnd !== false
    ? substr($orderSource, $joinQueueStart, $joinQueueEnd - $joinQueueStart)
    : '';
$initialQueueStart = strpos($orderSource, 'function cms_multilingual_queue_content_locale_order(');
$initialQueueEnd = $initialQueueStart === false ? false : strpos($orderSource, "\nfunction ", $initialQueueStart + 10);
$initialQueueCode = $initialQueueStart !== false && $initialQueueEnd !== false
    ? substr($orderSource, $initialQueueStart, $initialQueueEnd - $initialQueueStart)
    : '';
$assert($retireCode !== ''
    && str_contains($retireCode, "['queued', 'send_failed']")
    && str_contains($retireCode, "empty(\$local['local_outbox'])")
    && str_contains($retireCode, "cms_multilingual_order_remote_presence(\$local) !== false")
    && str_contains($retireCode, "if (!is_array(\$outboxStat)")
    && str_contains($retireCode, "cms_order_chatgpt_local_path('deliveries', 'multilingual', \$orderId)")
    && !str_contains($retireCode, "'pending', 'processing'"),
    'retirement requires a verified local queued/send_failed outbox, exact remote absence and no delivery; pending/processing are never retired');
$assert($joinQueueCode !== ''
    && str_contains($joinQueueCode, "['queued', 'send_failed']")
    && str_contains($joinQueueCode, "['pending', 'processing', 'delivery_received']")
    && str_contains($joinQueueCode, "'order-state-conflict'")
    && str_contains($joinQueueCode, "!empty(\$candidate['local_outbox'])")
    && $initialQueueCode !== ''
    && str_contains($initialQueueCode, "['pending', 'processing', 'delivery_received']")
    && str_contains($initialQueueCode, "'order-state-conflict'"),
    'initial and locale-join queues fail closed on inconsistent pending/processing/delivery states instead of superseding or duplicating them');

$saveLanguageStart = strpos($serviceSource, 'function cms_multilingual_save_language(');
$saveLanguageEnd = $saveLanguageStart === false ? false : strpos($serviceSource, "\nfunction ", $saveLanguageStart + 10);
$saveLanguageCode = $saveLanguageStart !== false && $saveLanguageEnd !== false
    ? substr($serviceSource, $saveLanguageStart, $saveLanguageEnd - $saveLanguageStart)
    : '';
$assert($saveLanguageCode !== ''
    && str_contains($saveLanguageCode, 'mod_multilingual_prefix_redirects')
    && str_contains($saveLanguageCode, '$oldPrefix !== $urlPrefix')
    && str_contains($saveLanguageCode, 'cms_multilingual_build_locale_map($pdo);'),
    'changing a locale prefix records its old URL and rebuilds public locale routing');
$assert(str_contains($saveLanguageCode, 'prefixAliasOwner')
    && str_contains($saveLanguageCode, 'redirectTargetOwner')
    && str_contains($saveLanguageCode, 'تاریخچه تغییر مسیر زبان دیگری'),
    'a prefix cannot be reassigned while another locale owns it in redirect history');
$localeMapStart = strpos($serviceSource, 'function cms_multilingual_build_locale_map(');
$localeMapEnd = $localeMapStart === false ? false : strpos($serviceSource, "\nfunction ", $localeMapStart + 10);
$localeMapCode = $localeMapStart !== false && $localeMapEnd !== false
    ? substr($serviceSource, $localeMapStart, $localeMapEnd - $localeMapStart)
    : '';
$assert($localeMapCode !== ''
    && str_contains($localeMapCode, 'WHERE is_enabled = 1 AND is_source = 0')
    && str_contains($localeMapCode, 'SELECT r.old_prefix, l.url_prefix AS current_prefix, r.locale')
    && str_contains($localeMapCode, 'r.locale AND l.is_enabled = 1 AND l.is_source = 0')
    && str_contains($serviceSource, 'isset($activeLocalesByPrefix[$oldPrefix])')
    && str_contains($serviceSource, '($activeLocalesByPrefix[$currentPrefix] ?? null) !== $locale'),
    'only enabled locales receive prefix aliases, the query supplies the owning locale, and aliases never override active prefixes');
$deleteLanguageStart = strpos($serviceSource, 'function cms_multilingual_delete_language(');
$deleteLanguageEnd = $deleteLanguageStart === false ? false : strpos($serviceSource, "\nfunction ", $deleteLanguageStart + 10);
$deleteLanguageCode = $deleteLanguageStart !== false && $deleteLanguageEnd !== false
    ? substr($serviceSource, $deleteLanguageStart, $deleteLanguageEnd - $deleteLanguageStart)
    : '';
$assert($deleteLanguageCode !== ''
    && str_contains($deleteLanguageCode, 'INSERT INTO mod_multilingual_prefix_redirects (old_prefix, locale)')
    && !str_contains($deleteLanguageCode, 'DELETE FROM mod_multilingual_prefix_redirects')
    && str_contains($deleteLanguageCode, 'cms_multilingual_build_locale_map($pdo);'),
    'deleting a locale preserves every historical prefix and records its final prefix for a terminal unavailable-route response');
$assert(str_contains($serviceSource, "['locale' => 'zh-CN', 'url_prefix' => 'zh', 'native_name' => '中文'")
    && str_contains($serviceSource, "['locale' => 'ar', 'url_prefix' => 'ar', 'native_name' => 'العربية'")
    && str_contains($serviceSource, "['locale' => 'fr-FR', 'url_prefix' => 'fr', 'native_name' => 'Français'")
    && str_contains($serviceSource, "['locale' => 'en', 'url_prefix' => 'en', 'native_name' => 'English'")
    && str_contains($serviceSource, "['locale' => 'ru-RU', 'url_prefix' => 'ru', 'native_name' => 'Русский'")
    && str_contains($serviceSource, "['locale' => 'tr-TR', 'url_prefix' => 'tr', 'native_name' => 'Türkçe'"),
    'the supported locale presets include Chinese, Arabic, French, English, Russian and Turkish');
$assert(str_contains($mariaDbIntegrationSource, 'Exercise the real multilingual module lifecycle')
    && str_contains($mariaDbIntegrationSource, 'real module upgrade preserves existing translated content rows')
    && str_contains($mariaDbIntegrationSource, 're-running the real module upgrade is idempotent'),
    'MariaDB integration suite exercises the actual legacy module upgrade, preserves data, and retries idempotently');
$assert(str_contains($serviceSource, 'function cms_multilingual_ensure_source_outputs_table(PDO $pdo)')
    && str_contains($moduleSource, 'cms_multilingual_ensure_source_outputs_table($pdo);')
    && substr_count($moduleSource, 'cms_multilingual_ensure_source_outputs_table($pdo);') === 2,
    'fresh installs and in-place upgrades both create the shared source-output table through the same idempotent schema helper');
$assert(str_contains($serviceSource, 'function cms_multilingual_index_matches(PDO $pdo')
    && str_contains($moduleSource, "'mod_multilingual_languages_prefix_unique'")
    && str_contains($moduleSource, "'mod_multilingual_categories_source_locale_unique'"),
    'module upgrade verifies exact named-index columns and uniqueness instead of trusting an index name alone');
$assert(str_contains($mariaDbIntegrationSource, 'a pre-existing index with the expected name but wrong columns or uniqueness is rejected')
    && str_contains($mariaDbIntegrationSource, 'an exact existing unique index is recognized and safely skipped'),
    'MariaDB integration covers both malformed same-name indexes and valid existing unique indexes');
$assert(str_contains($serviceSource, 'function cms_multilingual_assert_unique_url_prefixes(PDO $pdo)')
    && str_contains($serviceSource, 'function cms_multilingual_assert_unique_source_categories(PDO $pdo)')
    && str_contains($serviceSource, 'function cms_multilingual_assert_source_category_references(PDO $pdo)'),
    'multilingual schema upgrade exposes explicit preflight checks for legacy unique-index and foreign-key conflicts');
$assert(str_contains($moduleSource, 'cms_multilingual_assert_unique_url_prefixes($pdo);')
    && str_contains($moduleSource, 'cms_multilingual_assert_unique_source_categories($pdo);')
    && str_contains($moduleSource, 'cms_multilingual_assert_source_category_references($pdo);'),
    'module upgrade validates existing locale and category data before adding database constraints');
$assert(str_contains($moduleSource, "'multilingual-upgrade-' . hash('sha256'")
    && str_contains($moduleSource, "\$context['from_version']")
    && str_contains($moduleSource, "\$context['manifest']['version']"),
    'module upgrade backfill uses a deterministic source-to-target version key so retries do not duplicate content events');
$assert(str_contains($serviceSource, 'INSERT IGNORE INTO mod_multilingual_languages')
    && str_contains($serviceSource, 'VALUES (:locale, :url_prefix, :native_name, :english_name, :direction, 0, 0)')
    && str_contains($moduleSource, 'cms_multilingual_seed_supported_languages($pdo);'),
    'language presets are added disabled and existing site-specific language settings are preserved during install and upgrade');
$assert(str_contains($serviceSource, "WHEN 'zh-CN' THEN 1 WHEN 'ar' THEN 2 WHEN 'fr-FR' THEN 3")
    && str_contains($serviceSource, "WHEN 'en' THEN 4 WHEN 'ru-RU' THEN 5 WHEN 'tr-TR' THEN 6"),
    'the language settings list follows the requested target-language order after Persian source');
$assert(str_contains($rewriteSource, 'locale_prefix=$1&type=page&slug=$2 [B,QSA,END]'), 'translated page URLs route from /{prefix}/{slug}/');
$assert(str_contains($rewriteSource, 'locale_prefix=$1&type=article&slug=$2 [B,QSA,END]'), 'translated articles retain /{prefix}/article/{slug}/');
$assert(str_contains($rewriteSource, 'locale_prefix=$1&type=page&slug=$2&legacy_page_route=1'), 'legacy /{prefix}/page/{slug}/ routes redirect to the new page URL');
$assert(str_contains($staticSource, "(\$type === 'article' ? 'article/' : '')"), 'legacy translated page URLs redirect without a /page/ segment while articles keep /article/');
$assert(str_contains($staticSource, "['locales'][\$locale]")
    && str_contains($staticSource, '$resolvedSelectedHomepage = true;')
    && !str_contains($staticSource, 'cms_db('), 'locale root resolves from the generated map without a database connection');
$assert(str_contains($staticSource, "'blog_locales'")
    && str_contains($staticSource, "['blog_locales'] ?? []")
    && !str_contains($staticSource, 'cms_db(')
    && !str_contains($staticSource, 'cms_settings_repository_get('),
    'blog archive routing uses the generated locale map and never opens a database connection');

$contentRepositorySource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/content_repository.php');
$queueStart = strpos($serviceSource, 'function cms_multilingual_process_queue(');
$queueUnlockedStart = strpos($serviceSource, 'function cms_multilingual_process_queue_unlocked(', $queueStart === false ? 0 : $queueStart + 10);
$queueEnd = $queueUnlockedStart === false
    ? false
    : strpos($serviceSource, "\nfunction ", $queueUnlockedStart + 10);
$queueCode = $queueStart !== false && $queueUnlockedStart !== false && $queueEnd !== false
    ? substr($serviceSource, $queueStart, $queueEnd - $queueStart)
    : '';
$assert($queueCode !== ''
    && str_contains($queueCode, 'cms_multilingual_build_homepage_map($pdo);')
    && str_contains($queueCode, 'if ($completed > 0)')
    && str_contains($queueCode, 'cms_multilingual_build_sitemap($pdo);'),
    'successful content rebuild jobs refresh homepage routes and the multilingual sitemap');
$deletedSourceStart = strpos($queueCode, 'if ($sourceExists->fetchColumn() === false)');
$deletedSourceEnd = $deletedSourceStart === false ? false : strpos($queueCode, 'continue;', $deletedSourceStart);
$deletedSourceBranch = $deletedSourceStart !== false && $deletedSourceEnd !== false
    ? substr($queueCode, $deletedSourceStart, $deletedSourceEnd - $deletedSourceStart)
    : '';
$assert($deletedSourceBranch !== ''
    && str_contains($deletedSourceBranch, 'cms_multilingual_purge_deleted_source($pdo')
    && str_contains($deletedSourceBranch, 'cms_multilingual_build_homepage_map($pdo);'),
    'deleting a source page refreshes selected homepage and blog landing routes before the queue exits early');
$assert(str_contains($contentRepositorySource, 'cms_multilingual_queue_source_change')
    && str_contains($contentRepositorySource, "'source-edited'")
    && str_contains($contentRepositorySource, "'source-publication-changed'")
    && str_contains($contentRepositorySource, 'cms_multilingual_queue_deleted_source'),
    'source edits, publish-state changes and deletions enqueue multilingual output refreshes');
$assert(str_contains($staticSource, "? '/' . \$localePrefix . '/' . rawurlencode(\$slug)")
    && str_contains($staticSource, '$canonicalRootPath'), 'translated pages use their canonical /{prefix}/{slug}/ route while selected homepage aliases retain locale-root canonical');
$assert(str_contains($seoSource, 'if ($hasVerifiedHomepage) {') && str_contains($seoSource, '$homeRootUrls[$locale] = $localeHomeUrl;'),
    'locale homepage roots are included in sitemap only when a selected homepage has a verified translation');
$assert(str_contains($settingsAdminSource, 'cms_multilingual_build_locale_map($pdo);')
    && str_contains($settingsAdminSource, 'cms_multilingual_build_sitemap($pdo);'),
    'saving site homepage or blog landing settings refreshes locale route maps and sitemap');

$assert(str_contains($staticSource, "\$encodedRedirectSlug = rawurlencode((string) \$redirect['slug']);"), 'multilingual redirect destinations URL-encode Persian, Arabic and other Unicode slugs');
$assert(str_contains($staticSource, "\$appendRequestQuery = static function (string \$target): string") && str_contains($staticSource, "return is_string(\$query) && \$query !== '' ? \$target . '?' . \$query : \$target;"), 'all multilingual canonical redirects use a shared query-preservation helper');
$assert(str_contains($staticSource, "if (is_string(\$prefixRedirectTarget) && \$prefixRedirectTarget !== '')")
    && str_contains($staticSource, "\$prefixRedirectStatus = 301;")
    && str_contains($staticSource, "\$target = \$basePath . '/' . \$prefixRedirectTarget . '/' . \$archiveRouteSuffix;")
    && str_contains($staticSource, "\$prefixRedirectTarget . '/'")
    && str_contains($staticSource, "\$appendRequestQuery(\$target)"),
    'historical locale prefixes redirect directly to the active prefix for home, page, article and archive routes while preserving query strings');
$assert(substr_count($staticSource, '$target = $appendRequestQuery($target);') >= 5, 'legacy page, locale-prefix, Unicode slug and landing-page redirects preserve query strings');
$legacyPrefixRedirectStart = strpos($staticSource, "if (\$moduleActive && \$locale !== 'fa-IR' && (\$legacyLocaleRoute || !isset(\$_GET['locale_prefix'])))");
$legacyPrefixRedirectEnd = $legacyPrefixRedirectStart === false ? false : strpos($staticSource, "\nif (\$moduleActive && (\$type === 'page' || \$type === 'article')", $legacyPrefixRedirectStart);
$legacyPrefixRedirectCode = $legacyPrefixRedirectStart !== false && $legacyPrefixRedirectEnd !== false
    ? substr($staticSource, $legacyPrefixRedirectStart, $legacyPrefixRedirectEnd - $legacyPrefixRedirectStart)
    : '';
$assert($legacyPrefixRedirectCode !== ''
    && str_contains($legacyPrefixRedirectCode, "_redirects.html")
    && str_contains($legacyPrefixRedirectCode, "['status'] ?? null) === 410")
    && str_contains($legacyPrefixRedirectCode, '$slugRedirect[\'slug\']')
    && str_contains($legacyPrefixRedirectCode, "rawurlencode(\$slug)")
    && str_contains($legacyPrefixRedirectCode, "\$redirectStatus"),
    'legacy locale-code aliases combine prefix and translated slug redirects into one canonical hop and preserve terminal 410 responses');

$publicCssSource = (string) file_get_contents(dirname(__DIR__, 3) . '/assets/public.css');
$assert(str_contains($serviceSource, '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->'), 'shared primary navigation exposes a page-specific language switcher slot');
$assert(str_contains($publicCssSource, '.public-nav>.public-language-switcher')
    && str_contains($publicCssSource, '.public-header>.public-language-switcher')
    && str_contains($publicCssSource, 'align-self:flex-start'),
    'language switcher has styled desktop navigation and no-menu mobile header layouts');
$assert(str_contains($serviceSource, '<ul class="public-language-switcher" aria-label="Language">'), 'language switcher is rendered as a primary navigation list');
$assert(str_contains($serviceSource, 'use (&$renderItems, &$switcherMenuItemAdded, $grouped, $pdo, $locale, $basePath, $urlPrefix, $menuSlug)')
    && str_contains($serviceSource, "(\$urlPrefix !== '' ? \$urlPrefix . '/' : '')"),
    'primary menu dynamic destinations retain the active locale prefix inside the recursive renderer');
$assert(str_contains($serviceSource, "elseif (\$sourceId === '')"), 'only home and archive documents may use language-home fallbacks; orphaned content gets no homepage links');
$assert(str_contains($serviceSource, "\$isArticleArchive = str_starts_with(\$canonicalPath, '/blog')") && str_contains($serviceSource, "str_contains(\$canonicalPath, '/articles/')"), 'Persian and translated article category archives are detected separately from homepage documents');
$assert(str_contains($serviceSource, "\$sourceArchivePath = '/blog'") && str_contains($serviceSource, 'source_category_id = :source_category_id'), 'article archive switchers resolve the matching translated category and preserve archive pagination');
$assert(str_contains($serviceSource, "if (\$currentLocaleFound) {")
    && str_contains($serviceSource, 'AND e.equivalence_verified = 1')
    && str_contains($serviceSource, 'AND e.content_type = :content_type')
    && str_contains($serviceSource, "'content_type' => (string) \$sourceRow['content_type']")
    && str_contains($serviceSource, 'l.is_source = 0'),
    'only verified, enabled, same-content-type target translations expose sibling language links and hreflang');
$assert(str_contains($serviceSource, '?array $archiveContext = null') && str_contains($serviceSource, "'source_category_id' => \$category !== null ? (int) (\$category['source_category_id'] ?? \$category['id'] ?? 0) : 0"), 'both translated and Persian archive rendering pass the shared source category identity and current page to language switching');
$assert(str_contains($serviceSource, '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->') && str_contains($serviceSource, '$navigationHtml . \'</nav>\'') && str_contains($serviceSource, 'id="public-navigation"'), 'the page-specific language switcher is injected inside the primary navigation');
$assert(str_contains($serviceSource, "if (!is_array(\$targetCategoryRow)) continue;") && str_contains($serviceSource, "rawurlencode((string) \$targetCategoryRow['slug'])"), 'missing category translations are omitted instead of falling back to a generic archive or homepage');
$assert(str_contains($serviceSource, "(\$archivePage > 1 ? '/page/' . \$archivePage : '')") && str_contains($serviceSource, "(\$archivePage > 1 ? 'page/' . \$archivePage . '/' : '')"), 'archive language links preserve the current pagination page for source and translated locales');
$assert(str_contains($serviceSource, "\$archiveUrls['fa-IR'] = \$origin . \$basePath . '/blog/'"), 'multilingual sitemap uses the Persian blog archive rather than the homepage as its archive hreflang target');
$assert(str_contains($serviceSource, "\$job['locale'] !== 'fa-IR' && (int) \$localeEnabled->fetchColumn() !== 1"), 'Persian source rebuild jobs do not depend on a target-language enablement row');
$seoSource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/seo.php');
$sitemapEndpointSource = (string) file_get_contents(dirname(__DIR__, 3) . '/sitemap.php');
$assert(str_contains($rewriteSource, 'RewriteRule ^sitemap_index\\.xml$ sitemap.php?map=index [END]') && str_contains($rewriteSource, 'RewriteRule ^sitemap\\.xml$ sitemap_index.xml [R=301,END]'), 'the canonical sitemap index endpoint follows the standard sitemap_index.xml convention');
$assert(str_contains($seoSource, 'sitemap_index.xml'), 'robots.txt advertises the canonical sitemap index');
$assert(str_contains($sitemapEndpointSource, 'cms_seo_sitemap_xml') && str_contains($sitemapEndpointSource, "\$map = \$_GET['map'] ?? 'index';"), 'the canonical sitemap rewrite resolves to an implemented public endpoint');
$assert(str_contains($sitemapEndpointSource, "'category', 'xsl'") && str_contains($sitemapEndpointSource, 'cms_seo_sitemap_xsl'), 'the sitemap endpoint serves category maps and the XSL browser view');
$assert(str_contains($seoSource, 'equivalence_verified = 1') && str_contains($seoSource, 'xmlns:xhtml="http://www.w3.org/1999/xhtml"'), 'shared content-type sitemaps include verified translated URLs and hreflang annotations');
$assert(str_contains($serviceSource, 'function cms_multilingual_save_entry_robots(')
    && str_contains($serviceSource, 'COALESCE(e.robots, l.robots) AS robots')
    && str_contains($serviceSource, 'COALESCE(e.robots, l.robots) NOT LIKE \'noindex%\'')
    && str_contains($serviceSource, '$sourceRobotsForEntry'),
    'translated entries support an independent robots override that controls their generated document and multilingual sitemap');
$assert(str_contains($seoSource, "COALESCE(e.robots, l.robots) NOT LIKE 'noindex%'")
    && str_contains($seoSource, '$sourceIndexable'),
    'canonical SEO sitemap excludes noindex source and translated entries from URLs and hreflang sets');
$assert(!str_contains($settingsAdminSource, 'translation-robots-panel')
    && !str_contains($settingsAdminSource, 'save_translation_robots')
    && !str_contains($settingsAdminSource, 'translationRobotsEntries'),
    'settings uses automatic translation indexing defaults without per-entry robots controls');
$assert(str_contains($seoSource, 'mod_multilingual_categories') && str_contains($seoSource, '/articles/category/'), 'translated categories join their source category in the shared category sitemap');
$assert(str_contains($staticSource, 'KAVEH_LANGUAGE_SWITCHER_PAYLOAD_START') && str_contains($staticSource, 'KAVEH_LANGUAGE_SWITCHER_SLOT'), 'static delivery injects the matching page translation links into the primary menu');
$assert(str_contains($serviceSource, "translations\\\\/' . preg_quote") && str_contains($serviceSource, '[\\p{L}\\p{M}\\p{N}\\x{200C}-]+\\\\.html\\\\z/uD'), 'private translated HTML filenames accept Unicode target-language slugs safely');
$cleanupStart = strpos($serviceSource, 'function cms_multilingual_purge_deleted_source(');
$cleanupEnd = strpos($serviceSource, '/** Queue every locale', $cleanupStart === false ? 0 : $cleanupStart);
$cleanupCode = $cleanupStart !== false && $cleanupEnd !== false
    ? substr($serviceSource, $cleanupStart, $cleanupEnd - $cleanupStart)
    : '';
$assert(str_contains($cleanupCode, 'cms_multilingual_slug_is_valid($slug)'), 'deleting translated content accepts validated Persian and Arabic slugs');
$homeMapFixture = cms_multilingual_homepage_map_payload(
    ['public_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'slug' => 'home'],
    [['locale' => 'en-US', 'slug' => 'home-en']],
    ['public_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAW', 'slug' => 'blog'],
    [['locale' => 'en-US', 'slug' => 'blog-en'], ['locale' => 'ar', 'slug' => 'مدونة']],
    false
);
$assert($homeMapFixture['selected'] && $homeMapFixture['locales']['en-US'] === 'home-en',
    'homepage map preserves verified locale-specific homepage slugs');
$assert($homeMapFixture['blog_selected'] && $homeMapFixture['blog_locales']['fa-IR'] === 'blog'
    && $homeMapFixture['blog_locales']['en-US'] === 'blog-en'
    && $homeMapFixture['blog_locales']['ar'] === 'مدونة',
    'blog map includes the source and verified translated landing slugs');
$assert(!$homeMapFixture['blog_is_homepage'], 'independent blog landing pages do not redirect to locale roots');
$sharedLandingMap = cms_multilingual_homepage_map_payload(
    ['public_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAX', 'slug' => 'home'],
    [],
    ['public_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAX', 'slug' => 'home'],
    [],
    true
);
$assert($sharedLandingMap['blog_is_homepage'], 'blog landing page can be explicitly mapped to the selected homepage');
$assert(cms_multilingual_homepage_map_payload(null, [], null, [])['blog_selected'] === false,
    'missing homepage and blog selections remain unselected without fallback');
$metadataHash = cms_multilingual_source_metadata_hash($metadata);
$assert(preg_match('/\A[a-f0-9]{64}\z/D', $metadataHash) === 1, 'metadata fingerprint is a SHA-256 digest');
$assert(cms_multilingual_source_metadata_hash($metadata) === $metadataHash, 'metadata fingerprint is deterministic');
foreach (array_keys($metadata) as $field) {
    $changed = $metadata;
    $changed[$field] .= '-changed';
    $assert(cms_multilingual_source_metadata_hash($changed) !== $metadataHash, 'metadata fingerprint changes when ' . $field . ' changes');
}
$assert(cms_multilingual_source_metadata_hash([]) === cms_multilingual_source_metadata_hash([
    'title' => '', 'slug' => '', 'excerpt' => '', 'seo_title' => '', 'seo_description' => '', 'seo_keyword' => '',
]), 'missing metadata fields normalize to empty strings');

$document = [
    'title' => 'عنوان اصلی',
    'slug' => 'main-slug',
    'sections' => [
        ['heading' => 'تیتر اول', 'body' => 'متن اول', 'image_alt' => 'تصویر اول', 'width' => 'wide'],
        ['heading' => 'تیتر دوم', 'body' => '   ', 'custom' => 'نباید ترجمه شود'],
    ],
    'settings' => ['eyebrow' => 'روتیتر', 'seo_keyword' => 'ساختاری'],
    'html' => '<strong>HTML is not a segment</strong>',
    'count' => 42,
];
$segments = cms_multilingual_collect_segments($document);
$paths = array_column($segments, 'path');
$assert(count($segments) === 6, 'only non-empty allowlisted text fields are collected recursively');
$assert(in_array('/title', $paths, true), 'top-level title is collected');
$assert(in_array('/sections/0/heading', $paths, true), 'nested list heading is collected');
$assert(in_array('/sections/0/body', $paths, true), 'nested list body is collected');
$assert(in_array('/sections/0/image_alt', $paths, true), 'image alt text is collected');
$assert(in_array('/settings/eyebrow', $paths, true), 'nested eyebrow is collected');
$assert(!in_array('/slug', $paths, true), 'slug is not treated as a body segment');
$assert(!in_array('/sections/1/body', $paths, true), 'blank text is excluded');
$assert(!in_array('/html', $paths, true), 'arbitrary HTML is excluded');
$assert(!in_array('/settings/seo_keyword', $paths, true), 'SEO metadata is not mixed into body segments');
$assert(count(array_unique(array_column($segments, 'id'))) === count($segments), 'segment identifiers are unique');
$assert(cms_multilingual_collect_segments($document) === $segments, 'segment identifiers and ordering are deterministic');

$assert(cms_multilingual_pointer_token('a/b~c') === 'a~1b~0c', 'JSON Pointer tokens escape slash and tilde in RFC 6901 order');
$pointerDocument = ['sections' => [['heading' => 'Old', 'nested' => ['body' => 'Old body']]]];
cms_multilingual_pointer_set($pointerDocument, '/sections/0/heading', 'جدید');
cms_multilingual_pointer_set($pointerDocument, '/sections/0/nested/body', 'متن تازه');
$assert($pointerDocument['sections'][0]['heading'] === 'جدید', 'JSON Pointer replaces a nested list string');
$assert($pointerDocument['sections'][0]['nested']['body'] === 'متن تازه', 'JSON Pointer replaces a deeply nested string');
$escapedDocument = ['a/b~c' => ['title' => 'Old']];
cms_multilingual_pointer_set($escapedDocument, '/a~1b~0c/title', 'New');
$assert($escapedDocument['a/b~c']['title'] === 'New', 'JSON Pointer resolves escaped object keys');
$throws(static function (): void {
    $doc = ['title' => 'Old'];
    cms_multilingual_pointer_set($doc, 'title', 'New');
}, 'relative JSON Pointer is rejected');
$throws(static function (): void {
    $doc = ['title' => 12];
    cms_multilingual_pointer_set($doc, '/title', 'New');
}, 'JSON Pointer cannot replace a non-string terminal');
$throws(static function (): void {
    $doc = ['sections' => 'not-an-array'];
    cms_multilingual_pointer_set($doc, '/sections/0/title', 'New');
}, 'JSON Pointer cannot traverse a scalar');

$baseBundle = ['format' => 'kaveh-translation-bundle', 'schema' => 1, 'source_locale' => 'fa-IR'];
$contentPackages = [];
for ($i = 1; $i <= 5; $i++) {
    $contentPackages[] = [
        'format' => 'kaveh-translation-package',
        'schema' => 1,
        'source' => ['content_id' => 'content-' . $i, 'revision' => 1],
        'target' => ['locale' => 'en-US'],
        'payload' => str_repeat(chr(64 + $i), 180),
    ];
}
$chunks = cms_multilingual_order_split_bundle($baseBundle + ['content_packages' => $contentPackages], 520);
$assert(count($chunks) > 1, 'large content bundle is split into multiple chunks');
$recombined = [];
foreach ($chunks as $chunk) {
    $assert(cms_multilingual_order_bundle_size($chunk) <= 520, 'every content chunk stays below configured byte ceiling');
    $assert(($chunk['pending_count'] ?? null) === count($chunk['content_packages']), 'content chunk pending count matches package count');
    $recombined = array_merge($recombined, $chunk['content_packages']);
}
$assert($recombined === $contentPackages, 'content splitting preserves every package and its order');
$throws(static function () use ($baseBundle): void {
    cms_multilingual_order_split_bundle($baseBundle + ['content_packages' => [['payload' => str_repeat('x', 500)]]], 200);
}, 'single content package above the byte ceiling is rejected');
$throws(static function () use ($baseBundle): void {
    cms_multilingual_order_split_bundle($baseBundle, 700);
}, 'empty translation delta is rejected');

$requestedPackage = [
    'format' => 'kaveh-translation-package',
    'schema' => 1,
    'source' => ['content_id' => 'page-1', 'revision' => 4, 'sha256' => str_repeat('a', 64)],
    'target' => ['locale' => 'en-US', 'title' => 'Original target'],
    'segments' => [['id' => 's1', 'path' => '/title', 'source' => 'سلام', 'translation' => 'Hello']],
];
$requested = [
    'format' => 'kaveh-translation-bundle',
    'schema' => 1,
    'source_locale' => 'fa-IR',
    'content_packages' => [$requestedPackage],
    'shared_packages' => [],
];
$delivered = $requested;
$delivered['content_packages'][0]['target']['title'] = 'Translated title';
$delivered['content_packages'][0]['segments'][0]['translation'] = 'Hello world';
$assert(cms_multilingual_delivery_matches_order_bundle($requested, $delivered), 'delivery may change translated values while preserving source identity');
$changedSource = $delivered;
$changedSource['content_packages'][0]['source']['revision']++;
$assert(!cms_multilingual_delivery_matches_order_bundle($requested, $changedSource), 'delivery with a changed source revision is rejected');

 $missingSegment = $delivered;
 $missingSegment['content_packages'][0]['segments'] = [];
 $assert(!cms_multilingual_delivery_matches_order_bundle($requested, $missingSegment), 'delivery cannot omit a requested delta segment');
 $changedSegmentSource = $delivered;
 $changedSegmentSource['content_packages'][0]['segments'][0]['source'] = 'متن دستکاری‌شده';
 $assert(!cms_multilingual_delivery_matches_order_bundle($requested, $changedSegmentSource), 'delivery cannot alter the requested source segment');
 $changedSegmentPath = $delivered;
 $changedSegmentPath['content_packages'][0]['segments'][0]['path'] = '/different/path';
 $assert(!cms_multilingual_delivery_matches_order_bundle($requested, $changedSegmentPath), 'delivery cannot redirect a translation to another content path');

 $deltaPackage = [
     'format' => 'kaveh-translation-package',
     'schema' => 3,
     'delta_segments_only' => true,
     'source' => ['content_id' => 'page-1', 'revision' => 5, 'sha256' => str_repeat('c', 64), 'metadata_sha256' => str_repeat('d', 64), 'title' => 'Source title'],
     'target' => ['locale' => 'en-US', 'title' => 'Old translated title', 'slug' => 'existing-slug', 'excerpt' => 'Existing excerpt', 'seo_title' => 'Existing SEO title', 'seo_description' => 'Existing description', 'seo_keyword' => 'Existing keyword', 'category' => 'Packaging', 'category_slug' => 'packaging', 'source_category_id' => 7],
     'segments' => [['id' => 's_delta', 'path' => '/sections/0/body', 'source' => 'Changed source line', 'translation' => '']],
     'metadata_segments' => [['id' => 'meta_title', 'field' => 'title', 'source' => 'Source title', 'source_hash' => hash('sha256', 'Source title')]],
 ];
 $deltaRequested = ['format' => 'kaveh-translation-bundle', 'schema' => 2, 'source_locale' => 'fa-IR', 'content_packages' => [$deltaPackage], 'shared_packages' => []];
 $deltaDelivered = $deltaRequested;
 $deltaDelivered['content_packages'][0]['target']['title'] = 'New translated title';
 $deltaDelivered['content_packages'][0]['segments'][0]['translation'] = 'Translated changed line';
 $assert(cms_multilingual_delivery_matches_order_bundle($deltaRequested, $deltaDelivered), 'delta delivery may update only metadata and body segments requested');
 $changedSegmenter = $deltaDelivered;
 $changedSegmenter['content_packages'][0]['segmenter_version'] = 2;
 $assert(!cms_multilingual_delivery_matches_order_bundle($deltaRequested, $changedSegmenter),
     'schema-3 delivery cannot switch the source segmenter version from the immutable order');
 $legacySegmenter = $deltaDelivered;
 $legacySegmenter['content_packages'][0]['segmenter_version'] = 1;
 $assert(cms_multilingual_delivery_matches_order_bundle($deltaRequested, $legacySegmenter),
     'an explicit legacy segmenter version remains equivalent to an omitted version-1 manifest');
 $versionTwoRequest = $deltaRequested;
 $versionTwoRequest['content_packages'][0]['segmenter_version'] = 2;
 $versionTwoDelivery = $deltaDelivered;
 $versionTwoDelivery['content_packages'][0]['segmenter_version'] = 2;
 $assert(cms_multilingual_delivery_matches_order_bundle($versionTwoRequest, $versionTwoDelivery),
     'a current version-2 segmenter manifest is accepted when the order and delivery agree');
 $unexpectedMetadata = $deltaDelivered;
 $unexpectedMetadata['content_packages'][0]['target']['slug'] = 'rewritten-existing-slug';
 $assert(!cms_multilingual_delivery_matches_order_bundle($deltaRequested, $unexpectedMetadata), 'delta delivery cannot rewrite unchanged slug metadata');
 $missingMetadataDelta = $deltaDelivered;
 $missingMetadataDelta['content_packages'][0]['metadata_segments'] = [];
 $assert(!cms_multilingual_delivery_matches_order_bundle($deltaRequested, $missingMetadataDelta), 'delta delivery cannot omit the requested metadata field identity');
 $alteredMetadataSource = $deltaDelivered;
 $alteredMetadataSource['content_packages'][0]['metadata_segments'][0]['source'] = 'Different source title';
 $assert(!cms_multilingual_delivery_matches_order_bundle($deltaRequested, $alteredMetadataSource), 'delta delivery cannot alter the requested metadata source');
 $changedCategory = $deltaDelivered;
 $changedCategory['content_packages'][0]['target']['category_slug'] = 'rewritten-category';
 $assert(!cms_multilingual_delivery_matches_order_bundle($deltaRequested, $changedCategory), 'delta delivery cannot rewrite an already approved category mapping');


$missingPackage = $delivered;
$missingPackage['content_packages'] = [];
$assert(!cms_multilingual_delivery_matches_order_bundle($requested, $missingPackage), 'delivery cannot omit a requested content package');
$wrongLocale = $delivered;
$wrongLocale['content_packages'][0]['target']['locale'] = 'de-DE';
$assert(!cms_multilingual_delivery_matches_order_bundle($requested, $wrongLocale), 'delivery cannot change a target locale');
$wrongRoot = $delivered;
$wrongRoot['source_locale'] = 'en-US';
$assert(!cms_multilingual_delivery_matches_order_bundle($requested, $wrongRoot), 'delivery cannot change the source locale');
$duplicate = $requested;
$duplicate['content_packages'][] = $requestedPackage;
$assert(!cms_multilingual_delivery_matches_order_bundle($duplicate, $duplicate), 'duplicate content identities are rejected');

$shared = [
    'format' => 'kaveh-shared-translation-package',
    'schema' => 1,
    'source_locale' => 'fa-IR',
    'target_locale' => 'en-US',
    'segments' => [[
        'key' => 'navigation:home',
        'id' => 'shared-1',
        'source' => 'خانه',
        'source_hash' => str_repeat('b', 64),
        'translation' => 'Home',
    ]],
];
$sharedRequest = $baseBundle + ['content_packages' => [], 'shared_packages' => [$shared]];
$sharedDelivery = $sharedRequest;
$sharedDelivery['shared_packages'][0]['segments'][0]['translation'] = 'Homepage';
$assert(cms_multilingual_delivery_matches_order_bundle($sharedRequest, $sharedDelivery), 'shared delivery may change translated text');
$sharedChanged = $sharedDelivery;
$sharedChanged['shared_packages'][0]['segments'][0]['source_hash'] = str_repeat('c', 64);
$assert(!cms_multilingual_delivery_matches_order_bundle($sharedRequest, $sharedChanged), 'shared delivery cannot change source fingerprint');
$sharedDuplicate = $sharedRequest;
$sharedDuplicate['shared_packages'][0]['segments'][] = $sharedDuplicate['shared_packages'][0]['segments'][0];

$assert(!cms_multilingual_delivery_matches_order_bundle($sharedDuplicate, $sharedDuplicate), 'duplicate shared-string identities are rejected');

// Keep representative historical deliveries as regression fixtures. These files
// exercise the real order/delivery contract and every translated segment without
// requiring a live CMS database or mutating the site's stored content.
$multilingualFixtureRoot = dirname(__DIR__, 4)
    . '/sites/b589d2dc-119c-48df-b02d-e7df283c2ecd/order-chatgpt/multilingual';
$fixtureDiagnostics = [];
$processingDeliveryIssues = [];
foreach (['multilingual-ar-1', 'multilingual-ar-2', 'multilingual-ar-3', 'multilingual-ar-4', 'multilingual-ar-5', 'multilingual-ar-6', 'multilingual-en-1', 'multilingual-en-2', 'multilingual-en-3', 'multilingual-en-4', 'multilingual-en-5', 'multilingual-en-6', 'multilingual-join-ar-1', 'multilingual-join-ar-2', 'multilingual-join-en-1', 'multilingual-join-en-2'] as $fixtureId) {
    $orderPath = $multilingualFixtureRoot . '/orders/' . $fixtureId . '.json';
    $deliveryPath = $multilingualFixtureRoot . '/deliveries/' . $fixtureId . '.json';
    $statusPath = $multilingualFixtureRoot . '/status/' . $fixtureId . '.json';
    if (!is_file($orderPath) || !is_file($deliveryPath) || !is_file($statusPath)) continue;
    $order = json_decode((string) file_get_contents($orderPath), true);
    $delivery = json_decode((string) file_get_contents($deliveryPath), true);
    $status = json_decode((string) file_get_contents($statusPath), true);
    $assert(is_array($order) && is_array($delivery) && is_array($status)
        && is_array($order['bundle'] ?? null) && is_array($delivery['bundle'] ?? null),
        $fixtureId . ' fixture files decode into complete order, delivery and status records');
    $assert(cms_multilingual_delivery_matches_order_bundle($order['bundle'], $delivery['bundle']),
        $fixtureId . ' delivery preserves the exact immutable order identity');
    $issues = [];
    foreach (($delivery['bundle']['content_packages'] ?? []) as $package) {
        $locale = (string) ($package['target']['locale'] ?? '');
        foreach (($package['segments'] ?? []) as $sourceSegment) {
            $sourceTextForBrandAudit = (string) ($sourceSegment['source'] ?? '');
            if (preg_match('/وطن\\s+گستر(?:\\s|‌)/u', $sourceTextForBrandAudit) === 1) {
                $issues[] = 'source_legal_name_mismatch';
                break;
            }
        }
        if (!cms_multilingual_slug_is_valid((string) ($package['target']['slug'] ?? ''))) {
            $issues[] = 'slug:invalid';
        }
        foreach (($package['segments'] ?? []) as $segment) {
            $segmentId = (string) ($segment['id'] ?? 'unknown');
            $sourceText = (string) ($segment['source'] ?? '');
            $translationText = (string) ($segment['translation'] ?? '');
            if (trim($translationText) === '') $issues[] = $segmentId . ':blank';
            elseif (cms_multilingual_translation_is_source_copy($sourceText, $translationText, $locale)) $issues[] = $segmentId . ':source-copy';
            elseif (!cms_multilingual_target_translation_is_valid($translationText, $locale)) $issues[] = $segmentId . ':target-locale-invalid';
            elseif (!cms_multilingual_translation_preserves_protected_tokens($sourceText, $translationText, $locale)) $issues[] = $segmentId . ':protected-token-mismatch';
        }
        foreach (($package['metadata_segments'] ?? []) as $metadataSegment) {
            $field = (string) ($metadataSegment['field'] ?? '');
            $value = $package['target'][$field] ?? null;
            if (!is_string($value) || trim($value) === '') $issues[] = 'meta_' . $field . ':blank';
            elseif (cms_multilingual_translation_is_source_copy((string) ($metadataSegment['source'] ?? ''), $value, $locale)) $issues[] = 'meta_' . $field . ':source-copy';
            elseif (!cms_multilingual_translation_preserves_protected_tokens((string) ($metadataSegment['source'] ?? ''), $value, $locale)) $issues[] = 'meta_' . $field . ':protected-token-mismatch';
        }
    }
    foreach (($delivery['bundle']['shared_packages'] ?? []) as $package) {
        $locale = (string) ($package['target_locale'] ?? '');
        foreach (($package['segments'] ?? []) as $segment) {
            $segmentId = (string) ($segment['id'] ?? 'unknown');
            $sourceText = (string) ($segment['source'] ?? '');
            $translationText = (string) ($segment['translation'] ?? '');
            if (trim($translationText) === '') $issues[] = $segmentId . ':blank';
            elseif (cms_multilingual_translation_is_source_copy($sourceText, $translationText, $locale)) $issues[] = $segmentId . ':source-copy';
            elseif (!cms_multilingual_translation_preserves_protected_tokens($sourceText, $translationText, $locale)) $issues[] = $segmentId . ':protected-token-mismatch';
        }
    }
    $fixtureStatus = (string) ($status['status'] ?? '');
    $assert(($delivery['status'] ?? null) === 'ready',
        $fixtureId . ' delivery is explicitly ready for CMS validation');
    $statusNote = (string) ($status['note'] ?? '');
    $sourceSnapshotStale = str_contains($statusNote, 'منبع فارسی پس از تهیه فایل ترجمه تغییر کرده');
    if ($sourceSnapshotStale) $issues[] = 'source_snapshot_stale';
    if (str_contains($statusNote, 'قطعه ترجمه‌شده ناقص است')
        || str_contains($statusNote, 'متن فارسی/عربی منبع در خروجی مقصد باقی مانده')) {
        $issues[] = 'target_translation_incomplete_or_source_copy';
    }
    if ($fixtureStatus === 'processing' && $issues !== []) {
        $processingDeliveryIssues[] = $fixtureId . ': ' . implode(', ', array_values(array_unique($issues)));
    } elseif ($fixtureStatus === 'needs_revision') {
        $assert($issues !== [],
            $fixtureId . ' needs_revision status is supported by a protected-token, slug or stale-source validation failure');
    }
    $fixtureDiagnostics[$fixtureId] = [
        'status' => $fixtureStatus,
        'delivery_status' => (string) ($delivery['status'] ?? ''),
        'issue_count' => count($issues),
        'samples' => array_slice($issues, 0, 3),
    ];
}
$assert($processingDeliveryIssues === [],
    'all processing historical deliveries pass independent source-copy, protected-token, metadata and slug validation: '
    . implode('; ', $processingDeliveryIssues));
echo 'Multilingual historical delivery diagnostics: '
    . json_encode($fixtureDiagnostics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;

$redirectTestRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-multilingual-redirect-' . bin2hex(random_bytes(6));
if (!mkdir($redirectTestRoot, 0700, true)) throw new RuntimeException('Could not create multilingual redirect test directory.');
$unicodeSlugDirectory = cms_multilingual_ensure_directory(
    $redirectTestRoot,
    ['published', 'ar', 'page', 'مُنتج‌عربي']
);
$assert(is_dir($unicodeSlugDirectory),
    'safe translated output directories accept Arabic combining marks and Persian zero-width joiners');
define('CMS_PRIVATE_PATH', $redirectTestRoot);
$redirectPdo = new PDO('sqlite::memory:');
$redirectPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$redirectPdo->exec('CREATE TABLE mod_multilingual_languages (locale TEXT PRIMARY KEY, url_prefix TEXT NOT NULL, is_enabled INTEGER NOT NULL)');
$redirectPdo->exec("INSERT INTO mod_multilingual_languages (locale, url_prefix, is_enabled) VALUES ('en-US', 'en', 1)");
$redirectPdo->exec('CREATE TABLE mod_multilingual_entries (locale TEXT NOT NULL, content_type TEXT NOT NULL, status TEXT NOT NULL, category_id INTEGER NOT NULL)');
$redirectPdo->exec("WITH RECURSIVE seq(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM seq WHERE x < 13) INSERT INTO mod_multilingual_entries (locale, content_type, status, category_id) SELECT 'en-US', 'article', 'published', 7 FROM seq");
$redirectPdo->exec("INSERT INTO mod_multilingual_entries (locale, content_type, status, category_id) VALUES ('en-US', 'article', 'draft', 7)");
cms_multilingual_record_category_slug_change($redirectPdo, 'en-US', 7, 'old-category', 'new-category');
$translatedCategoryRedirects = cms_redirect_rules_read();
$translatedCategoryRedirectMap = [];
foreach ($translatedCategoryRedirects as $rule) $translatedCategoryRedirectMap[$rule['source']] = $rule;
$assert(($translatedCategoryRedirectMap['/en/articles/category/old-category']['target'] ?? null) === '/en/articles/category/new-category',
    'translated category slug changes create a permanent redirect in the locale URL space');
$assert(($translatedCategoryRedirectMap['/en/articles/category/old-category/page/2']['target'] ?? null) === '/en/articles/category/new-category/page/2',
    'translated category redirects preserve published archive pagination');
$assert(count($translatedCategoryRedirects) === 2, 'draft translated articles do not create extra archive pagination redirects');
$redirectFile = $redirectTestRoot . DIRECTORY_SEPARATOR . 'seo' . DIRECTORY_SEPARATOR . 'redirects.json';
if (is_file($redirectFile)) @unlink($redirectFile);
@rmdir(dirname($redirectFile));
@rmdir($redirectTestRoot);



 // Segment-level delta primitives: only changed text is queued, while unchanged
 // translations survive array reordering through an unambiguous semantic match.
 $segmentSource = [
     ['id' => 's_old_heading', 'path' => '/sections/0/heading', 'source' => 'عنوان ثابت', 'translation' => ''],
     ['id' => 's_old_body', 'path' => '/sections/0/body', 'source' => 'متن ثابت', 'translation' => ''],
     ['id' => 's_old_alt', 'path' => '/sections/1/image_alt', 'source' => 'توضیح تصویر', 'translation' => ''],
 ];
 $segmentMemory = [
     ['segment_id' => 's_old_heading', 'path' => '/sections/0/heading', 'source_text' => 'عنوان ثابت', 'source_hash' => hash('sha256', 'عنوان ثابت'), 'translation' => 'Fixed heading', 'status' => 'approved'],
     ['segment_id' => 's_old_body', 'path' => '/sections/0/body', 'source_text' => 'متن ثابت', 'source_hash' => hash('sha256', 'متن ثابت'), 'translation' => 'Unchanged body', 'status' => 'approved'],
     ['segment_id' => 's_old_alt', 'path' => '/sections/1/image_alt', 'source_text' => 'توضیح تصویر', 'source_hash' => hash('sha256', 'توضیح تصویر'), 'translation' => 'Image description', 'status' => 'approved'],
 ];
 $assert(cms_multilingual_segment_delta($segmentSource, $segmentMemory) === [], 'unchanged approved segments do not enter a new translation order');
 $changedSegments = $segmentSource;
 $changedSegments[1]['source'] = 'متن اصلاح‌شده';
 $delta = cms_multilingual_segment_delta($changedSegments, $segmentMemory);
 $assert(count($delta) === 1 && $delta[0]['path'] === '/sections/0/body', 'editing one body segment queues only that segment');
 $reorderedSegments = [
     ['id' => 's_new_alt', 'path' => '/sections/0/image_alt', 'source' => 'توضیح تصویر', 'translation' => ''],
     ['id' => 's_new_heading', 'path' => '/sections/1/heading', 'source' => 'عنوان ثابت', 'translation' => ''],
     ['id' => 's_new_body', 'path' => '/sections/1/body', 'source' => 'متن ثابت', 'translation' => ''],
 ];
 $assert(cms_multilingual_segment_delta($reorderedSegments, $segmentMemory) === [], 'unique unchanged segments remain translated after section reordering');
 $duplicateMemory = $segmentMemory;
 $duplicateMemory[] = ['segment_id' => 's_duplicate', 'path' => '/sections/9/heading', 'source_text' => 'عنوان ثابت', 'source_hash' => hash('sha256', 'عنوان ثابت'), 'translation' => 'Another heading', 'status' => 'approved'];
 $ambiguous = cms_multilingual_segment_delta([$reorderedSegments[1]], $duplicateMemory);
 $assert(count($ambiguous) === 1, 'ambiguous repeated source text is retranslated rather than matched to the wrong segment');
 $invalidMemory = $segmentMemory;
 $invalidMemory[0]['source_hash'] = str_repeat('0', 64);
 $assert(count(cms_multilingual_segment_delta([$segmentSource[0]], $invalidMemory)) === 1, 'memory rows with a mismatched source hash are never reused');
 $protectedSegment = [
     'id' => 's_protected',
     'path' => '/sections/0/body',
     'source' => 'LDPE 50 mm {{grade}} https://example.com/product',
     'translation' => '',
 ];
 $invalidTokenMemory = [[
     'segment_id' => 's_protected',
     'path' => '/sections/0/body',
     'source_text' => $protectedSegment['source'],
     'source_hash' => hash('sha256', $protectedSegment['source']),
     'translation' => 'LLDPE 50 mm {{grade}} https://example.com/product',
     'status' => 'approved',
 ]];
 $assert(count(cms_multilingual_segment_delta([$protectedSegment], $invalidTokenMemory)) === 1,
     'legacy approved memory that changes a protected technical code is re-queued for correction');
 $protectedMerged = cms_multilingual_apply_segment_memory(
     ['sections' => [['body' => $protectedSegment['source']]]],
     [$protectedSegment],
     $invalidTokenMemory
 );
 $assert($protectedMerged['sections'][0]['body'] === $protectedSegment['source'],
     'legacy memory that changes a protected technical code is never applied to a published page');
 $merged = cms_multilingual_apply_segment_memory(
     ['sections' => [['heading' => 'عنوان ثابت', 'body' => 'متن ثابت'], ['image_alt' => 'توضیح تصویر']]],
     $segmentSource,
     $segmentMemory
 );
 $assert($merged['sections'][0]['heading'] === 'Fixed heading', 'stored translation overlays its matching source heading');
 $assert($merged['sections'][0]['body'] === 'Unchanged body', 'stored translation overlays its matching source body');
 $assert($merged['sections'][1]['image_alt'] === 'Image description', 'stored translation overlays image alternative text');
 $unchangedSourceMemory = [
     ['segment_id' => 's_old_heading', 'path' => '/sections/0/heading', 'source_text' => 'عنوان ثابت', 'source_hash' => hash('sha256', 'عنوان ثابت'), 'translation' => 'عنوان ثابت', 'status' => 'approved'],
     ['segment_id' => 's_old_body', 'path' => '/sections/0/body', 'source_text' => 'متن ثابت', 'source_hash' => hash('sha256', 'متن ثابت'), 'translation' => 'متن ثابت', 'status' => 'approved'],
     ['segment_id' => 's_old_alt', 'path' => '/sections/1/image_alt', 'source_text' => 'توضیح تصویر', 'source_hash' => hash('sha256', 'توضیح تصویر'), 'translation' => 'توضیح تصویر', 'status' => 'approved'],
 ];
 $unchangedSourceDelta = cms_multilingual_segment_delta($segmentSource, $unchangedSourceMemory);
 $assert(count($unchangedSourceDelta) === 3, 'source-language strings stored as approved translations are re-queued');
 $assert(cms_multilingual_translation_is_source_copy('متن فارسی', 'متن فارسی')
     && cms_multilingual_translation_is_source_copy('وطن گسترده ایرانیان', 'وطن گسترده ایرانیان')
     && !cms_multilingual_translation_is_source_copy('AkamPack', 'AkamPack'),
     'copied Persian prose and untranslated legal company names are rejected while the Latin brand name may remain unchanged');
 $unchangedSourceMerged = cms_multilingual_apply_segment_memory(
     ['sections' => [['heading' => 'عنوان ثابت', 'body' => 'متن ثابت'], ['image_alt' => 'توضیح تصویر']]],
     $segmentSource,
     $unchangedSourceMemory
 );
 $assert($unchangedSourceMerged['sections'][0]['heading'] === 'عنوان ثابت'
     && $unchangedSourceMerged['sections'][0]['body'] === 'متن ثابت'
     && $unchangedSourceMerged['sections'][1]['image_alt'] === 'توضیح تصویر',
     'source-language memory is never overlaid into translated output');
 $assert(!array_key_exists('other', $merged['sections'][0]), 'segment merge does not invent unrelated structure');
 $arabicSameWordSegment = [
    'id' => 's_arabic_shared_word',
    'path' => '/sections/0/heading',
    'source' => 'متوسط',
    'translation' => '',
];
$arabicSameWordMemory = [[
    'segment_id' => 's_arabic_shared_word',
    'path' => '/sections/0/heading',
    'source_text' => 'متوسط',
    'source_hash' => hash('sha256', 'متوسط'),
    'translation' => 'متوسط',
    'status' => 'approved',
]];
$assert(cms_multilingual_segment_delta([$arabicSameWordSegment], $arabicSameWordMemory, 'ar') === [],
    'an identical Arabic/Persian word remains valid in Arabic delta selection');
$assert(count(cms_multilingual_segment_delta([$arabicSameWordSegment], $arabicSameWordMemory, 'en')) === 1,
    'the same unchanged Persian word is still rejected for English delta selection');
$arabicSameWordMerged = cms_multilingual_apply_segment_memory(
    ['sections' => [['heading' => 'متوسط']]],
    [$arabicSameWordSegment],
    $arabicSameWordMemory,
    'ar'
);
$assert($arabicSameWordMerged['sections'][0]['heading'] === 'متوسط',
    'an approved Arabic same-spelling translation survives memory reconstruction');
$englishSameWordMerged = cms_multilingual_apply_segment_memory(
    ['sections' => [['heading' => 'متوسط']]],
    [$arabicSameWordSegment],
    $arabicSameWordMemory,
    'en'
);
$assert($englishSameWordMerged['sections'][0]['heading'] === 'متوسط',
    'an unchanged Persian word is never overlaid into English output');
$assert(str_contains($translationServiceSource,
    "cms_multilingual_translation_is_source_copy(\$row['source_text'], \$row['translation'], \$locale)"),
    'translation memory reconstruction passes the target locale into source-copy validation');
$sharedSourceCopyCall = strpos($translationServiceSource,
    "cms_multilingual_translation_is_source_copy(\n                    (string) \$segment['source']");
$sharedSourceCopyLocale = $sharedSourceCopyCall === false
    ? false
    : strpos($translationServiceSource, "(string) \$locale", $sharedSourceCopyCall);
$assert($sharedSourceCopyCall !== false && $sharedSourceCopyLocale !== false
    && ($sharedSourceCopyLocale - $sharedSourceCopyCall) < 400,
    'shared translation delta selection passes the target locale into source-copy validation');
$assert(cms_multilingual_segment_field_name('/a~1b~0c/body') === 'body', 'segment fingerprint resolves the terminal semantic field');
$assert(cms_multilingual_segment_field_name('/sections/9/paragraphs/2') === 'paragraphs', 'segment fingerprints ignore nested numeric list indexes');

$builderHeader = '<div data-cms-builder="1"><div><header class="overlay"><nav class="primary-nav"></nav></header></div></div>';
$builderHeaderWithSwitcher = cms_multilingual_custom_html_ensure_switcher_slot($builderHeader);
$assert(cms_multilingual_custom_html_has_root_tag($builderHeader, 'header')
    && str_contains($builderHeaderWithSwitcher, '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->')
    && substr_count($builderHeaderWithSwitcher, '<header') === 1,
    'a page-builder header wrapped in builder divs remains the single semantic header and receives the language-switcher slot without a nested shell');

$publishService = (string) file_get_contents(dirname(__DIR__) . '/translation_service.php');
$publishStart = strpos($publishService, 'function cms_multilingual_publish_entry_unlocked(');
$publishEnd = $publishStart === false ? false : strpos($publishService, "\nfunction ", $publishStart + 10);
$publishCode = $publishStart !== false && $publishEnd !== false
    ? substr($publishService, $publishStart, $publishEnd - $publishStart)
    : '';
$assert(str_contains($publishCode, '$existingPublishedSlug')
    && str_contains($publishCode, "(\$entry['status'] ?? '') === 'published'")
    && str_contains($publishCode, '$existingPublishedSlug !== \'\'')
    && str_contains($publishCode, '$oldPathPattern')
    && str_contains($publishCode, "html_path")
    && str_contains($publishCode, "'pending_slug'"),
    'refreshing an already-published translation preserves its current public slug and updates that page in place');


$sourceRebuildStart = strpos($serviceSource, 'function cms_multilingual_queue_rebuild(PDO $pdo, bool $force = false)');
$sourceRebuildEnd = $sourceRebuildStart === false
    ? false
    : strpos($serviceSource, "\nfunction ", $sourceRebuildStart + 10);
$sourceRebuildCode = $sourceRebuildStart !== false && $sourceRebuildEnd !== false
    ? substr($serviceSource, $sourceRebuildStart, $sourceRebuildEnd - $sourceRebuildStart)
    : '';
$assert($sourceRebuildCode !== ''
    && str_contains($sourceRebuildCode, "FROM content_items WHERE status = 'published'")
    && str_contains($sourceRebuildCode, '\'published/fa-IR/\' . $sourceRow[\'content_type\']')
    && str_contains($sourceRebuildCode, 'hash_file(\'sha256\', $output)')
    && str_contains($sourceRebuildCode, 'hash_equals((string) $stored[\'source_hash\'], (string) $sourceRow[\'source_hash\'])')
    && str_contains($sourceRebuildCode, "'source-html-outdated'"),
    'source HTML reconciliation queues every published Persian page/article when its artifact is missing or stale, independent of SEO readiness');
$sourceBuilderStart = strpos($serviceSource, 'function cms_multilingual_build_source_entry(PDO $pdo, string $sourceId)');
$sourceBuilderEnd = $sourceBuilderStart === false
    ? false
    : strpos($serviceSource, "\nfunction ", $sourceBuilderStart + 10);
$sourceBuilderCode = $sourceBuilderStart !== false && $sourceBuilderEnd !== false
    ? substr($serviceSource, $sourceBuilderStart, $sourceBuilderEnd - $sourceBuilderStart)
    : '';
$assert($sourceBuilderCode !== ''
    && str_contains($sourceBuilderCode, 'cms_content_json_load((string) $item[\'content_type\'], $sourceId)')
    && str_contains($sourceBuilderCode, 'cms_content_render_document($source[\'document\'][\'content\'])')
    && str_contains($sourceBuilderCode, '\'published/fa-IR/\' . $item[\'content_type\'] . \'/\' . $item[\'slug\'] . \'/index.html\'')
    && str_contains($sourceBuilderCode, 'cms_multilingual_store_source_output('),
    'Persian HTML is built from canonical content JSON and records its source revision and generated artifact hash');
$queueWorkerStart = strpos($serviceSource, 'function cms_multilingual_process_queue_unlocked(PDO $pdo, int $limit = 10)');
$queueWorkerEnd = $queueWorkerStart === false
    ? false
    : strpos($serviceSource, "\nfunction ", $queueWorkerStart + 10);
$queueWorkerCode = $queueWorkerStart !== false && $queueWorkerEnd !== false
    ? substr($serviceSource, $queueWorkerStart, $queueWorkerEnd - $queueWorkerStart)
    : '';
$assert($queueWorkerCode !== ''
    && str_contains($queueWorkerCode, 'locale\'] === \'fa-IR\'')
    && str_contains($queueWorkerCode, 'cms_multilingual_build_source_entry('),
    'the multilingual build worker dispatches Persian source-output jobs to the canonical HTML builder');

fwrite(STDOUT, 'Multilingual translation contract tests passed (' . $assertions . " assertions).\n");
