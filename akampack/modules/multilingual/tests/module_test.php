<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/tests/fixtures/legacy-order-chatgpt.php';
$order = json_decode((string) file_get_contents($root . '/tests/fixtures/order.schema.json'), true, 64, JSON_THROW_ON_ERROR);
$delivery = json_decode((string) file_get_contents($root . '/tests/fixtures/delivery.schema.json'), true, 64, JSON_THROW_ON_ERROR);
$status = json_decode((string) file_get_contents($root . '/tests/fixtures/status.schema.json'), true, 64, JSON_THROW_ON_ERROR);
$manifest = json_decode((string) file_get_contents($root . '/module.json'), true, 64, JSON_THROW_ON_ERROR);
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        throw new RuntimeException('Multilingual schema contract failed: ' . $message);
    }
};
$bundleRequired = ['format', 'schema', 'source_locale', 'content_packages', 'shared_packages'];

$assert(($order['$schema'] ?? null) === 'https://json-schema.org/draft/2020-12/schema', 'order schema uses JSON Schema 2020-12');
$assert(($delivery['$schema'] ?? null) === 'https://json-schema.org/draft/2020-12/schema', 'delivery schema uses JSON Schema 2020-12');
$assert(($status['$schema'] ?? null) === 'https://json-schema.org/draft/2020-12/schema', 'status schema uses JSON Schema 2020-12');
$assert(($order['type'] ?? null) === 'object' && ($delivery['type'] ?? null) === 'object' && ($status['type'] ?? null) === 'object', 'order, delivery and status roots are objects');
$assert(($order['properties']['module']['const'] ?? null) === 'multilingual', 'order is bound to multilingual module');
$assert(($delivery['properties']['module']['const'] ?? null) === 'multilingual', 'delivery is bound to multilingual module');
$assert(($status['properties']['module']['const'] ?? null) === 'multilingual', 'status is bound to multilingual module');
$assert(($order['properties']['schema_version']['const'] ?? null) === 1, 'order schema version is fixed');
$assert(isset($order['properties']['site_id'], $order['properties']['site_name']) && in_array('site_id', $order['properties']['task']['required'] ?? [], true), 'order binds site ownership and optional human-readable installation label');
$assert(isset($delivery['properties']['site_id']) && in_array('site_id', $delivery['required'] ?? [], true), 'delivery requires the same site ownership as its source order');
$assert(($delivery['properties']['schema_version']['const'] ?? null) === 1, 'delivery schema version is fixed');
foreach (['schema_version', 'module', 'order_id', 'internal_order_id', 'request_id', 'remote_order_filename', 'package_type', 'order_system', 'queue_status', 'task', 'order_path', 'status_path', 'expected_delivery_path', 'status', 'bundle_sha256', 'bundle', 'brand_reference', 'site_id'] as $field) {
    $assert(in_array($field, $order['required'] ?? [], true), 'order requires ' . $field);
}
foreach (['schema_version', 'module', 'site_id', 'order_id', 'internal_order_id', 'request_id', 'remote_order_filename', 'package_type', 'delivery_type', 'status', 'source_bundle_sha256'] as $field) {
    $assert(in_array($field, $delivery['required'] ?? [], true), 'delivery requires ' . $field);
}
foreach (['schema_version', 'module', 'site_id', 'order_id', 'internal_order_id', 'request_id', 'remote_order_filename', 'status', 'updated_at', 'note'] as $field) {
    $assert(in_array($field, $status['required'] ?? [], true), 'status requires ' . $field);
}
$assert(($status['properties']['updated_at']['format'] ?? null) === 'date-time'
    && str_contains((string) ($status['properties']['updated_at']['pattern'] ?? ''), 'T')
    && str_contains((string) ($status['properties']['updated_at']['pattern'] ?? ''), '(?:Z|'),
    'status timestamps require a full timezone-aware ISO-8601 datetime');
$assert(($status['properties']['status']['enum'] ?? []) === ['processing', 'needs_revision', 'failed'],
    'ChatGPT status schema never allows the CMS-owned completed state');
$idPattern = '^ml-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$';
$assert(($order['properties']['order_id']['pattern'] ?? null) === $idPattern, 'order identifier follows the module order format');
$assert(($delivery['properties']['order_id']['pattern'] ?? null) === $idPattern, 'delivery identifier follows the same order format');
$assert(($order['properties']['internal_order_id']['pattern'] ?? null) === $idPattern, 'internal order id remains a unique technical identifier');
$requestIdPattern = '^multilingual-(?:(?:join-)?[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?|join)-[1-9][0-9]{0,8}$';
$assert(($order['properties']['request_id']['pattern'] ?? null) === $requestIdPattern, 'request id identifies locale or shared order type');
$assert(($delivery['properties']['request_id']['pattern'] ?? null) === $requestIdPattern, 'delivery can echo the readable request id');
$assert(($delivery['properties']['internal_order_id']['pattern'] ?? null) === $idPattern, 'delivery can echo the internal order id');
$remoteFilenamePattern = substr($requestIdPattern, 0, -1) . '\\.json$';
$assert(($order['properties']['remote_order_filename']['pattern'] ?? null) === $remoteFilenamePattern
    && ($delivery['properties']['remote_order_filename']['pattern'] ?? null) === $remoteFilenamePattern
    && ($status['properties']['remote_order_filename']['pattern'] ?? null) === $remoteFilenamePattern,
    'order, delivery and status preserve the same locale-aware readable filename contract');
$assert(($order['properties']['package_type']['const'] ?? null) === 'translation_bundle_request', 'order package type is fixed');
$assert(($order['properties']['order_system']['const'] ?? null) === 'kaveh-order-chatgpt', 'order uses the central order system');
$assert(($delivery['properties']['package_type']['const'] ?? null) === 'delivery', 'delivery package type is fixed');
$assert(($delivery['properties']['delivery_type']['enum'] ?? []) === ['multilingual_translation_bundle', 'multilingual_translation_response'], 'delivery supports legacy bundles and isolated translation responses');
$assert(is_array($delivery['properties']['translation_response'] ?? null)
    && in_array(['required' => ['translation_response'], 'not' => ['required' => ['bundle']]], $delivery['anyOf'] ?? [], true)
    && in_array(['required' => ['bundle'], 'not' => ['required' => ['translation_response']]], $delivery['anyOf'] ?? [], true),
    'delivery must contain exactly one of the legacy bundle or isolated response');
$assert(($delivery['properties']['status']['const'] ?? null) === 'ready', 'only ready deliveries satisfy the delivery schema');
$assert(($order['properties']['queue_status']['enum'] ?? []) === ['pending', 'processing', 'needs_revision', 'failed', 'completed'], 'order queue states match the worker lifecycle');
$assert(($order['properties']['bundle_sha256']['pattern'] ?? null) === '^[a-f0-9]{64}$', 'order bundle fingerprint is SHA-256');
$assert(($delivery['properties']['source_bundle_sha256']['pattern'] ?? null) === '^[a-f0-9]{64}$', 'delivery source fingerprint is SHA-256');

foreach ([$order, $delivery] as $index => $schema) {
    $bundle = $schema['properties']['bundle'] ?? [];
    $assert(array_diff($bundleRequired, $bundle['required'] ?? []) === [], ($index === 0 ? 'order' : 'delivery') . ' bundle requires all package collections');
    $assert(($bundle['properties']['format']['const'] ?? null) === 'kaveh-translation-bundle', 'bundle format is stable');
    $assert(($bundle['properties']['schema']['enum'] ?? []) === [1, 2], 'bundle root schema remains backward-compatible');
    $assert(($bundle['properties']['source_locale']['const'] ?? null) === 'fa-IR', 'bundle source locale is Persian');
    $contentItem = $bundle['properties']['content_packages']['items'] ?? [];
    $assert(($contentItem['properties']['schema']['enum'] ?? []) === [1, 2, 3], 'content package supports delta schema version three');
    $assert(array_diff(['format', 'schema', 'source', 'target', 'segments'], $contentItem['required'] ?? []) === [], 'content package requires source, target and segments');
    $assert(($contentItem['properties']['format']['const'] ?? null) === 'kaveh-translation-package', 'content package format is fixed');
    $assert(in_array('metadata_sha256', $contentItem['properties']['source']['required'] ?? [], true), 'content package requires source metadata fingerprint');
    $assert(($contentItem['properties']['source']['properties']['metadata_sha256']['pattern'] ?? null) === '^[a-f0-9]{64}$', 'metadata fingerprint is SHA-256');
    $sourceSchema = $contentItem['properties']['source'] ?? [];
    foreach (['seo_title', 'seo_description', 'seo_keyword'] as $seoField) {
        $assert(in_array($seoField, $sourceSchema['required'] ?? [], true)
            && ($sourceSchema['properties'][$seoField]['type'] ?? null) === 'string'
            && ($sourceSchema['properties'][$seoField]['minLength'] ?? 0) === 1
            && ($sourceSchema['properties'][$seoField]['pattern'] ?? null) === '\\S',
            ($index === 0 ? 'order' : 'delivery') . ' schema requires non-empty source ' . $seoField);
    }
}

$rootBrand = $order['properties']['brand_reference'] ?? [];
$taskBrand = $order['properties']['task']['properties']['brand_reference'] ?? [];
$assert(in_array('brand_reference', $order['properties']['task']['required'] ?? [], true), 'task requires its brand reference');
foreach ([$rootBrand, $taskBrand] as $brand) {
    $assert(in_array('folder', $brand['required'] ?? [], true), 'brand reference requires its folder');
    $assert(in_array('entrypoint', $brand['required'] ?? [], true), 'brand reference requires its entrypoint');
    $assert(in_array('instructions', $brand['required'] ?? [], true), 'brand reference requires module instructions');
    $assert(($brand['properties']['folder']['type'] ?? null) === 'string', 'brand reference folder is installation-configurable');
    $assert(str_contains((string) ($brand['properties']['entrypoint']['pattern'] ?? ''), 'docs-brand'), 'brand reference entrypoint is installation-configurable');
    $assert(($brand['properties']['instructions']['minItems'] ?? 0) >= 1, 'brand reference has at least one instruction');
    $assert(($brand['additionalProperties'] ?? null) === false, 'brand reference rejects unknown fields');
}
$assert(($manifest['slug'] ?? null) === 'multilingual', 'module manifest slug matches its directory');
$assert(($manifest['entry'] ?? null) === 'module.php', 'module manifest points to its installable entry');
foreach (['translation.languages', 'translation.save_language', 'translation.delete_language', 'translation.queue_rebuild', 'translation.process_queue'] as $service) {
    $assert(in_array($service, $manifest['services'] ?? [], true), 'manifest registers active multilingual service ' . $service);
}
foreach (['translation.export_package', 'translation.import_package', 'translation.export_shared', 'translation.import_shared',
    'translation.export_bundle', 'translation.import_bundle'] as $service) {
    $assert(!in_array($service, $manifest['services'] ?? [], true), 'manifest does not expose retired JSON translation service ' . $service);
}
$assert(in_array('mod_multilingual_translation_jobs', $manifest['tables'] ?? [], true), 'manifest registers translation job storage');
$assert(in_array('mod_multilingual_source_outputs', $manifest['tables'] ?? [], true), 'manifest registers generated source output storage');
$assert(in_array('mod_multilingual_segment_memory', $manifest['tables'] ?? [], true), 'manifest registers per-segment translation memory');
$moduleSource = (string) file_get_contents($root . '/module.php');
$translationServiceSource = (string) file_get_contents($root . '/translation_service.php');
$translationOrderSource = (string) file_get_contents($root . '/tests/fixtures/legacy-order-chatgpt.php');
$rtlCssSource = (string) file_get_contents(dirname(__DIR__, 3) . '/assets/rtl.css');
$staticSource = (string) file_get_contents(dirname(__DIR__, 3) . '/static.php');
$publicIndexSource = (string) file_get_contents(dirname(__DIR__, 3) . '/index.php');
$settingsSource = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/settings.php');

$translationResponseFixture = [
    'format' => 'kaveh-translation-bundle',
    'schema' => 2,
    'source_locale' => 'fa-IR',
    'content_packages' => [[
        'format' => 'kaveh-translation-package',
        'schema' => 2,
        'source' => ['content_id' => 'fixture-content-001'],
        'target' => ['locale' => 'en'],
        'segments' => [['id' => 'seg-title', 'path' => 'title', 'source' => 'عنوان']],
        'metadata_segments' => [['id' => 'meta_seo_title', 'field' => 'seo_title']],
    ]],
    'shared_packages' => [],
];
$translationResponseHash = hash(
    'sha256',
    json_encode($translationResponseFixture, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
);
$translationResponsePayload = [
    'format' => 'kaveh-translation-response',
    'schema' => 1,
    'source_bundle_sha256' => $translationResponseHash,
    'content' => [[
        'content_id' => 'fixture-content-001',
        'locale' => 'en',
        'translations' => [
            ['id' => 'seg-title', 'text' => 'Title'],
            ['id' => 'meta_seo_title', 'text' => 'SEO title'],
        ],
    ]],
    'shared' => [],
];
$translatedFixture = cms_multilingual_translation_response_to_bundle(
    $translationResponseFixture,
    $translationResponsePayload,
    $translationResponseHash
);
$assert(($translatedFixture['content_packages'][0]['segments'][0]['translation'] ?? null) === 'Title'
    && ($translatedFixture['content_packages'][0]['target']['seo_title'] ?? null) === 'SEO title'
    && ($translationResponseFixture['content_packages'][0]['segments'][0]['translation'] ?? null) === null,
    'isolated translation responses update only the canonical bundle copy and leave the immutable request untouched');
$invalidResponseCases = [];
$missingTranslationResponse = $translationResponsePayload;
array_pop($missingTranslationResponse['content'][0]['translations']);
$invalidResponseCases[] = $missingTranslationResponse;
$unknownTranslationResponse = $translationResponsePayload;
$unknownTranslationResponse['content'][0]['translations'][0]['id'] = 'unknown-segment';
$invalidResponseCases[] = $unknownTranslationResponse;
$duplicateTranslationResponse = $translationResponsePayload;
$duplicateTranslationResponse['content'][0]['translations'][] = $duplicateTranslationResponse['content'][0]['translations'][0];
$invalidResponseCases[] = $duplicateTranslationResponse;
$extraFieldTranslationResponse = $translationResponsePayload;
$extraFieldTranslationResponse['unexpected'] = true;
$invalidResponseCases[] = $extraFieldTranslationResponse;
foreach ($invalidResponseCases as $invalidResponse) {
    $rejected = false;
    $recoverable = false;
    try {
        cms_multilingual_translation_response_to_bundle(
            $translationResponseFixture,
            $invalidResponse,
            $translationResponseHash
        );
    } catch (InvalidArgumentException $exception) {
        $rejected = true;
        $recoverable = $exception instanceof CmsMultilingualRecoverableTranslationViolation;
    }
    $assert($rejected && $recoverable, 'isolated translation response rejects missing, unknown, duplicate or extra output and marks it for safe correction recovery');
}
$wrongFingerprintResponse = $translationResponsePayload;
$wrongFingerprintResponse['source_bundle_sha256'] = str_repeat('0', 64);
$fingerprintRejected = false;
$fingerprintRecoverable = false;
try {
    cms_multilingual_translation_response_to_bundle(
        $translationResponseFixture,
        $wrongFingerprintResponse,
        $translationResponseHash
    );
} catch (InvalidArgumentException $exception) {
    $fingerprintRejected = true;
    $fingerprintRecoverable = $exception instanceof CmsMultilingualRecoverableTranslationViolation;
}
$assert($fingerprintRejected && !$fingerprintRecoverable, 'isolated translation response rejects a mismatched immutable source fingerprint without treating an identity failure as an ordinary translation correction');

foreach (['zh-CN', 'ar', 'fr-FR', 'en', 'ru-RU', 'tr-TR'] as $locale) {
    $assert(str_contains($translationServiceSource, "'locale' => '" . $locale . "'")
        && substr_count($settingsSource, "'" . $locale . "' =>") === 2,
        'language seed, save catalog and settings UI use the same locale id: ' . $locale);
}
$assert(!str_contains($settingsSource, "'fr' =>")
    && !str_contains($settingsSource, "'ru' =>")
    && !str_contains($settingsSource, "'tr' =>")
    && str_contains($settingsSource, "'url_prefix' => 'zh'"),
    'language settings do not use short locale aliases or a seed-incompatible Chinese URL prefix');
$assert(is_subclass_of(CmsMultilingualTranslationContentViolation::class, DomainException::class)
    && is_subclass_of(CmsMultilingualProtectedTokenViolation::class, InvalidArgumentException::class)
    && is_subclass_of(CmsMultilingualSourceCopyViolation::class, InvalidArgumentException::class)
    && (new CmsMultilingualProtectedTokenViolation('protected-token test')) instanceof CmsMultilingualRecoverableTranslationViolation
    && (new CmsMultilingualSourceCopyViolation('source-copy test')) instanceof CmsMultilingualRecoverableTranslationViolation,
    'translation content and protected-token violations use stable exception types rather than matching localized error-message text');
$assert(str_contains($translationServiceSource, 'function cms_multilingual_ensure_segment_memory_table')
    && substr_count($moduleSource, 'cms_multilingual_ensure_segment_memory_table($pdo)') === 2,
    'module install and upgrade create durable segment memory');
$assert(preg_match('/cms_multilingual_translation_preserves_protected_tokens\\(\\s*\\(string\\) \\$segment\\[.source.\\],\\s*\\(string\\) \\$stored\\[.translation.\\],\\s*\\$locale\\s*\\)/', $translationOrderSource) === 1,
    'stored shared translations are validated with their target locale so English ASCII digits are not requeued');
$assert(str_contains($translationServiceSource, 'delta_segments_only')
    && str_contains($translationServiceSource, 'cms_multilingual_segment_delta')
    && str_contains($translationServiceSource, 'cms_multilingual_apply_segment_memory'),
    'translation service exports only changed segments and merges approved memory');
$assert(str_contains($translationServiceSource, 'function cms_multilingual_translation_is_source_copy(')
    && substr_count($translationServiceSource, 'cms_multilingual_translation_is_source_copy(') >= 6
    && str_contains($translationServiceSource, 'Reject Persian-specific letters in every non-Persian target locale')
    && str_contains($translationServiceSource, '[پچژگکیۀ]'),
    'untranslated Persian script is rejected generically without hardcoding one installation company name');
$assert(str_contains($translationServiceSource, 'SELECT slug FROM mod_multilingual_entries')
    && str_contains($translationServiceSource, "\$field === 'slug' && \$existingTargetSlug !== null")
    && str_contains($translationServiceSource, 'never rename an existing page or article during a body-translation backfill'),
    'translation backfills preserve the existing public slug instead of renaming or orphaning published locale pages');
$assert(str_contains($translationOrderSource, 'non-translatable source change')
    && str_contains($translationOrderSource, 'cms_multilingual_import_and_store($pdo, $package)')
    && str_contains($translationOrderSource, 'cms_multilingual_publish_entry($pdo, $contentId, $locale, $actorId, true)'),
    'non-translatable source edits rebuild translated HTML from memory without creating an AI translation order');
$bundleImportStart = strpos($translationServiceSource, 'function cms_multilingual_import_bundle(');
$bundleImportEnd = $bundleImportStart === false ? false : strpos($translationServiceSource, "\nfunction ", $bundleImportStart + 20);
$bundleImportSource = $bundleImportStart !== false
    ? substr($translationServiceSource, $bundleImportStart, $bundleImportEnd !== false ? $bundleImportEnd - $bundleImportStart : null)
    : '';
$storePhase = strpos($bundleImportSource, 'cms_multilingual_import_and_store($pdo, $package)');
$publishPhase = strpos($bundleImportSource, 'cms_multilingual_publish_entry(');
$finalizePhase = strpos($bundleImportSource, 'cms_multilingual_build_sitemap($pdo)');
$rethrowPhase = strpos($bundleImportSource, 'throw $publishFailure;');
$assert($storePhase !== false && $publishPhase !== false && $storePhase < $publishPhase,
    'every content package is staged before the first translated page is published');
$assert(str_contains($bundleImportSource, '$publishFailure = $exception;')
    && str_contains($bundleImportSource, "SET status = 'done', last_error = NULL")
    && $finalizePhase !== false && $rethrowPhase !== false && $finalizePhase < $rethrowPhase,
    'a later page publication failure still finalizes earlier successful pages and marks each completed job before rethrowing the original error');

$sharedJobStart = strpos($translationServiceSource, 'function cms_multilingual_process_translation_jobs(');
$sharedJobEnd = $sharedJobStart === false ? false : strpos($translationServiceSource, "\nfunction ", $sharedJobStart + 20);
$sharedJobSource = $sharedJobStart !== false
    ? substr($translationServiceSource, $sharedJobStart, $sharedJobEnd !== false ? $sharedJobEnd - $sharedJobStart : null)
    : '';
$sharedDeltaLookup = strpos($sharedJobSource, 'SELECT source_hash, translation FROM mod_multilingual_shared');
$sharedChromeCheck = strpos($sharedJobSource, '($chromeResult[\'status\'] ?? \'\') === \'needs_translation\'');
$sharedDoneUpdate = strpos($sharedJobSource, "SET status = 'done', last_error = NULL");
$assert($sharedDeltaLookup !== false
    && str_contains($sharedJobSource, 'cms_multilingual_translation_is_source_copy')
    && str_contains($sharedJobSource, 'cms_multilingual_target_translation_is_valid')
    && str_contains($sharedJobSource, 'cms_multilingual_translation_preserves_protected_tokens'),
    'automatic shared translation jobs retry missing, source-copy, invalid or token-damaged approved segments');
$assert($sharedChromeCheck !== false && $sharedDoneUpdate !== false && $sharedChromeCheck < $sharedDoneUpdate,
    'automatic shared translation jobs cannot become done until generated header/footer passes localization validation');
$sharedFailureBuild = strpos($bundleImportSource, 'cms_multilingual_build_shared_chrome($pdo, (string) $locale, true)');
$sharedFailureFinalize = $sharedFailureBuild === false
    ? false
    : strpos($bundleImportSource, "SET status = :status, last_error = :error", $sharedFailureBuild);
$sharedNormalBuild = strpos($bundleImportSource, 'cms_multilingual_build_shared_chrome($pdo, $locale');
$sharedNormalFinalize = $sharedNormalBuild === false
    ? false
    : strpos($bundleImportSource, "SET status = :status, last_error = :error", $sharedNormalBuild);
$assert(str_contains($bundleImportSource, '$sharedJobsToFinalize[$locale]')
    && str_contains($bundleImportSource, '$needsTranslation ? \'failed\' : \'done\'')
    && str_contains($bundleImportSource, '$sharedStatus = \'failed\';')
    && str_contains($bundleImportSource, 'catch (Throwable $stagingFailure)')
    && str_contains($bundleImportSource, 'throw $stagingFailure;')
    && $sharedFailureBuild !== false && $sharedFailureFinalize !== false
    && $sharedFailureBuild < $sharedFailureFinalize
    && $sharedNormalBuild !== false && $sharedNormalFinalize !== false
    && $sharedNormalBuild < $sharedNormalFinalize,
    'manual bundle imports finalize committed shared jobs after staging failures and only mark them done after localized shared chrome is built');

$assert(str_contains($translationServiceSource, 'cms_multilingual_translation_preserves_protected_tokens($sourceValue, $known[\'translation\'], $targetLocale)'),
    'approved metadata memory with changed numeric or technical tokens is exported again for correction');

$assert(str_contains($translationServiceSource, '// Validate every populated target metadata value')
    && str_contains($translationServiceSource, 'cms_multilingual_translation_is_source_copy($sourceValue, $targetValue, $locale)')
    && str_contains($translationServiceSource, 'cms_multilingual_translation_preserves_protected_tokens($sourceValue, $targetValue, $locale)'),
    'all populated metadata values are checked for untranslated source text and protected tokens, including legacy bundles and reused values');

$assert(str_contains($translationServiceSource, '$sharedChromeResult = cms_multilingual_build_shared_chrome($pdo, $locale)')
    && str_contains($translationServiceSource, 'هدر یا فوتر زبان مقصد هنوز ترجمه کامل ندارد'),
    'the canonical document builder refuses to publish a page while its shared header or footer remains untranslated');

$assert(str_contains($translationServiceSource, 'function cms_multilingual_content_seo_ready(array $source): bool')
    && str_contains($translationOrderSource, '!cms_multilingual_content_seo_ready($source)'),
    'every page and article translation order is blocked until all three SEO metadata fields are complete');
$assert(str_contains($translationServiceSource, 'if (!cms_multilingual_content_seo_ready($sourceRow))')
    && str_contains($translationServiceSource, '!cms_multilingual_content_seo_ready($lockedSourceRow)'),
    'translation delivery is rejected both during source validation and again under the database row lock if SEO is incomplete');
$assert(str_contains($translationServiceSource, "foreach (['seo_title', 'seo_description', 'seo_keyword'] as \$seoField)")
    && str_contains($translationServiceSource, 'cms_multilingual_content_seo_ready($source)')
    && str_contains($translationServiceSource, 'بسته ترجمه باید هر سه فیلد SEO مبدأ را به‌صورت غیرخالی داشته باشد'),
    'malformed translation deliveries missing any source SEO field, including Unicode whitespace, are rejected as invalid packages');
$assert(str_contains($translationServiceSource, 'throw new DomainException(\'فراداده منبع پس از تهیه بسته ترجمه تغییر کرده است')
    && str_contains($translationServiceSource, 'throw new DomainException(\'محتوا یا فراداده منبع هنگام ذخیره ترجمه تغییر کرده است')
    && str_contains($translationServiceSource, 'throw new RuntimeException(\'ترجمه تا تکمیل عنوان سئو'),
    'stale translation packages request revision while temporarily incomplete SEO remains retryable');
$assert(str_contains($translationOrderSource, 'InvalidArgumentException || $exception instanceof DomainException')
    && str_contains($translationOrderSource, "'status' => 'needs_revision'"),
    'permanently stale translation deliveries are marked needs_revision instead of retrying forever');
$assert(str_contains($translationOrderSource, 'if ($staleSourceSnapshot) {')
    && !str_contains($translationOrderSource, 'if ($staleSourceSnapshot || $invalidProtectedTokens) {')
    && str_contains($translationOrderSource, '$exception instanceof CmsMultilingualRecoverableTranslationViolation')
    && str_contains($translationOrderSource, '($bundleReadyForImport || $invalidTranslationContent)')
    && str_contains($translationOrderSource, 'cms_multilingual_requeue_needs_revision_orders('),
    'permanent body, metadata, shared-string and protected-token validation failures enter needs_revision recovery and create or reuse a safe replacement');
$assert(str_contains($translationServiceSource, 'cms_multilingual_content_seo_ready($source)')
    && str_contains($translationServiceSource, 'تهیه بسته ترجمه تا تکمیل عنوان سئو'),
    'direct translation package exports also reject pages or articles with incomplete SEO metadata');
$assert(str_contains($translationServiceSource, "TRIM(COALESCE(c.seo_title, '')) <> ''")
    && str_contains($translationServiceSource, "TRIM(COALESCE(c.seo_description, '')) <> ''")
    && str_contains($translationServiceSource, "TRIM(COALESCE(c.seo_keyword, '')) <> ''"),
    'manual delta bundle exports select only published content with all three SEO fields complete');
$assert(str_contains($translationServiceSource, 'function cms_multilingual_site_seo_ready(PDO $pdo): bool')
    && substr_count($translationOrderSource, 'cms_multilingual_site_seo_ready($pdo)') === 1
    && str_contains($translationOrderSource, 'cms_multilingual_create_auto_chatgpt_orders_for_content'),
    'shared-string orders retain site-wide SEO readiness while content orders use per-content SEO gating');
$assert(str_contains($translationServiceSource, "content_type IN ('page', 'article')")
    && str_contains($translationServiceSource, 'تهیه بسته یکپارچه ترجمه تا تکمیل سئوی همه برگه‌ها'),
    'site-wide readiness ignores unrelated content types and direct bundle export enforces the same SEO prerequisite');
$assert(str_contains($translationServiceSource, "preg_match('/\\\\S/u', \$value)")
    && str_contains($translationServiceSource, 'Reuse the exact per-content Unicode-aware rule instead of SQL TRIM()'),
    'per-content and site-wide SEO readiness share Unicode-aware whitespace semantics across database engines');
$assert(str_contains($translationServiceSource, 'ورود ترجمه اجزای مشترک سایت تا تکمیل سئوی همه برگه‌ها')
    && str_contains($translationServiceSource, 'cms_multilingual_site_seo_ready($pdo)'),
    'an already-created shared translation delivery cannot be imported before site-wide SEO is complete');
$htmlSource = '<header class="overlay"><h1>عنوان فارسی</h1><p>متن <strong>برجسته</strong> و LDPE</p><a href="/fa/page/">پیوند</a><svg><title>آیکن ثابت</title></svg><style>.x{color:red}</style></header>';
$htmlDocument = ['sections' => [['type' => 'html', 'html' => $htmlSource]]];
$htmlSegments = cms_multilingual_collect_segments($htmlDocument);
$assert(count($htmlSegments) === 5, 'page-builder HTML exposes visible text nodes while excluding SVG and style internals');
$assert(str_starts_with((string) ($htmlSegments[0]['path'] ?? ''), '/sections/0/html/@text/')
    && str_contains((string) ($htmlSegments[4]['path'] ?? ''), '/html/@text/'),
    'HTML text segments use stable JSON-pointer paths without replacing the HTML field as a whole');
$translatedHtmlDocument = $htmlDocument;
foreach ($htmlSegments as $htmlIndex => $htmlSegment) {
    $replacement = $htmlIndex === 3 ? 'and LDPE' : 'Translated ' . ($htmlIndex + 1);
    cms_multilingual_pointer_set($translatedHtmlDocument, $htmlSegment['path'], $replacement);
}
$translatedHtml = $translatedHtmlDocument['sections'][0]['html'];
$assert(str_contains($translatedHtml, '<header class="overlay">')
    && str_contains($translatedHtml, '<strong>Translated 3</strong>')
    && str_contains($translatedHtml, 'href="/fa/page/"')
    && str_contains($translatedHtml, '<svg><title>آیکن ثابت</title></svg>')
    && str_contains($translatedHtml, '<style>.x{color:red}</style>'),
    'HTML text-node import preserves original tags, classes, URLs, SVG and inline CSS byte-for-byte');
$assert(!str_contains($translatedHtml, 'عنوان فارسی')
    && !str_contains($translatedHtml, 'برجسته')
    && str_contains($translatedHtml, 'and LDPE'),
    'visible page-builder text is translated while protected polymer codes remain unchanged');
$builderWrappedHeader = '<div data-cms-builder="1"><div><header class="overlay"><nav>منو</nav></header></div></div>';
$builderHeaderWithSlot = cms_multilingual_custom_html_ensure_switcher_slot($builderWrappedHeader);
$assert(cms_multilingual_custom_html_has_root_tag($builderWrappedHeader, 'header')
    && str_contains($builderHeaderWithSlot, '<nav>منو<!--KAVEH_LANGUAGE_SWITCHER_SLOT--></nav>'),
    'semantic headers nested in trusted builder wrappers retain their structure and receive the switcher inside the header');
$assert(!cms_multilingual_custom_html_has_root_tag('<div><header>ordinary nested content</header></div>', 'header'),
    'ordinary nested header fragments do not bypass the generic header shell');
$assert(str_contains($translationServiceSource, 'site:footer:custom-html:')
    && str_contains($translationServiceSource, 'cms_multilingual_menu_html_key_prefix')
    && str_contains($translationServiceSource, 'cms_multilingual_translate_shared_html'),
    'custom navigation and footer HTML text nodes are included in shared translation memory');
$autoContentOrderStart = strpos($translationOrderSource, 'function cms_multilingual_create_auto_chatgpt_orders_for_content_unlocked(');
$autoContentOrderEnd = $autoContentOrderStart === false ? false : strpos($translationOrderSource, "\nfunction ", $autoContentOrderStart + 10);
$autoContentOrderCode = $autoContentOrderStart !== false && $autoContentOrderEnd !== false
    ? substr($translationOrderSource, $autoContentOrderStart, $autoContentOrderEnd - $autoContentOrderStart)
    : '';
$assert(strpos($autoContentOrderCode, '$package = cms_multilingual_export_package($pdo, $contentId, $locale);') !== false
    && strpos($autoContentOrderCode, '$package = cms_multilingual_export_package($pdo, $contentId, $locale);')
        < strpos($autoContentOrderCode, 'if ($existingIsCurrent')
    && str_contains($autoContentOrderCode, '($package[\'segments\'] ?? []) === []'),
    'published translations are not skipped when a newly supported HTML text segment is still missing');
$assert(str_contains($translationServiceSource, 'function cms_multilingual_record_equivalent_slug_aliases(')
    && str_contains($translationServiceSource, 'cms_multilingual_record_equivalent_slug_aliases($pdo, $publicRoot, $entry, $publishSlug)')
    && str_contains($translationServiceSource, 'cms_multilingual_record_equivalent_slug_aliases($pdo, $root, $entry, (string) $entry[\'slug\'])'),
    'source and other-locale slugs resolve to the current locale canonical URL after publish and rebuild');
$assert(str_contains($translationServiceSource, 'cms_multilingual_custom_html_has_root_tag($customMenuHtml, \'header\')')
    && str_contains($translationServiceSource, '$header .= \'</header>\';'),
    'a custom page-builder header is not nested inside the generic public header shell');
$assert(str_contains($rtlCssSource, 'html[dir="rtl"]')
    && !str_contains($rtlCssSource, 'html[lang="fa"]'),
    'shared RTL styles apply to Arabic as well as Persian based on document direction');
$assert(str_contains($translationServiceSource, '$switcherPath')
    && str_contains($translationServiceSource, 'cms_multilingual_content_url_path(')
    && str_contains($publicIndexSource, 'defined(\'CMS_BASE_PATH\')')
    && str_contains($publicIndexSource, 'assets/site.js')
    && str_contains($publicIndexSource, 'data-cms-builder'),
    'language switcher URLs stay on the installation host and builder menus load their required interactions');
$assert(str_contains($staticSource, '$removeEnd')
    && str_contains($staticSource, 'legacyClose'),
    'static dispatcher removes legacy header closings when replacing a complete shared header');

$completeSeo = ['seo_title' => 'SEO title', 'seo_description' => 'SEO description', 'seo_keyword' => 'focus keyword'];
$assert(cms_multilingual_content_seo_ready($completeSeo), 'translation SEO gate accepts a source with all required SEO fields');
foreach (['seo_title', 'seo_description', 'seo_keyword'] as $missingSeoField) {
    $incompleteSeo = $completeSeo;
    $incompleteSeo[$missingSeoField] = '  ';
    $assert(!cms_multilingual_content_seo_ready($incompleteSeo), 'translation SEO gate blocks when ' . $missingSeoField . ' is empty or whitespace');
}
$assert(!cms_multilingual_content_seo_ready([]), 'translation SEO gate blocks when all required SEO fields are absent');
$seoFieldStates = ['', ' ', "\t\n", "\u{00A0}", "\u{2003}", 'completed'];
for ($case = 0; $case < 216; $case++) {
    $candidate = [];
    $expectedReady = true;
    foreach (['seo_title', 'seo_description', 'seo_keyword'] as $fieldIndex => $fieldName) {
        $stateIndex = intdiv($case, 6 ** $fieldIndex) % 6;
        $candidate[$fieldName] = $seoFieldStates[$stateIndex];
        if (preg_match('/\\S/u', $candidate[$fieldName]) !== 1) $expectedReady = false;
    }
    $assert(cms_multilingual_content_seo_ready($candidate) === $expectedReady, 'Unicode-aware SEO readiness matrix case ' . $case . ' matches the all-fields-required policy');
}
foreach (['page', 'article'] as $seoContentType) {
    $typedSeo = $completeSeo + ['content_type' => $seoContentType];
    $assert(cms_multilingual_content_seo_ready($typedSeo), 'SEO readiness policy applies equally to ' . $seoContentType . ' content');
}
$scoreSource = [
    'public_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
    'source_hash' => str_repeat('a', 64),
    'content_type' => 'page',
    'title' => 'عنوان صفحه',
    'slug' => 'page',
    'excerpt' => 'خلاصه',
    'seo_title' => 'عنوان سئو',
    'seo_description' => 'توضیحات سئو',
    'seo_keyword' => 'کلمه کلیدی',
];
$scoreReport = [
    'schema_version' => 1,
    'content_id' => $scoreSource['public_id'],
    'content_type' => 'page',
    'source_sha256' => $scoreSource['source_hash'],
    'source_metadata_sha256' => cms_multilingual_source_metadata_hash($scoreSource),
    'score' => 100,
    'status' => 'clear',
    'findings' => [],
    'metrics' => ['featured_image' => true, 'missing_alt_count' => 0],
];
$assert(cms_multilingual_content_seo_score_matches($scoreSource, $scoreReport), 'only a current clear score-100 page audit with verified image and alt metrics authorizes a translation order');
foreach ([0, 99, 100, 101, '100', null] as $scoreValue) {
    $candidateReport = $scoreReport;
    $candidateReport['score'] = $scoreValue;
    $assert(cms_multilingual_content_seo_score_matches($scoreSource, $candidateReport) === ($scoreValue === 100), 'SEO score eligibility accepts only integer 100');
}
$staleScoreReport = $scoreReport;
$staleScoreReport['source_sha256'] = str_repeat('b', 64);
$assert(!cms_multilingual_content_seo_score_matches($scoreSource, $staleScoreReport), 'a 100 score from an older body revision is rejected');
$staleScoreReport = $scoreReport;
$staleScoreReport['source_metadata_sha256'] = str_repeat('c', 64);
$assert(!cms_multilingual_content_seo_score_matches($scoreSource, $staleScoreReport), 'a 100 score from older SEO metadata is rejected');
$staleScoreReport = $scoreReport;
$staleScoreReport['content_id'] = '01ARZ3NDEKTSV4RRFFQ69G5FAW';
$assert(!cms_multilingual_content_seo_score_matches($scoreSource, $staleScoreReport), 'an SEO audit for another content item cannot authorize this translation');
$noImageScoreReport = $scoreReport;
$noImageScoreReport['metrics']['featured_image'] = false;
$assert(!cms_multilingual_content_seo_score_matches($scoreSource, $noImageScoreReport), 'a page without a verified featured image cannot authorize translation');
$missingAltScoreReport = $scoreReport;
$missingAltScoreReport['metrics']['missing_alt_count'] = 1;
$assert(!cms_multilingual_content_seo_score_matches($scoreSource, $missingAltScoreReport), 'a page with missing image alt text cannot authorize translation');
$pendingScoreReport = $scoreReport;
$pendingScoreReport['status'] = 'pending';
$pendingScoreReport['findings'] = [['code' => 'featured_image_alt_missing']];
$assert(!cms_multilingual_content_seo_score_matches($scoreSource, $pendingScoreReport), 'a pending audit cannot authorize translation even when its numeric score is 100');

$localeBackfillStart = strpos($translationOrderSource, 'function cms_multilingual_create_auto_chatgpt_orders_for_locale(');
$localeBackfillEnd = $localeBackfillStart === false ? false : strpos($translationOrderSource, "\nfunction ", $localeBackfillStart + 10);
if ($localeBackfillStart !== false && $localeBackfillEnd === false) $localeBackfillEnd = strlen($translationOrderSource);
$localeBackfillCode = $localeBackfillStart !== false && $localeBackfillEnd !== false
    ? substr($translationOrderSource, $localeBackfillStart, $localeBackfillEnd - $localeBackfillStart)
    : '';
$assert(str_contains($localeBackfillCode, "WHERE status = 'published' AND content_type IN ('page','article')")
    && str_contains($localeBackfillCode, 'while (($contentId = $statement->fetchColumn()) !== false)')
    && str_contains($localeBackfillCode, '[$locale], true')
    && !preg_match('/\bLIMIT\b/i', $localeBackfillCode),
    'new-locale backfill scans every published page and article without a page cap or republish requirement');
$assert(str_contains($translationOrderSource, 'cms_multilingual_content_seo_score_is_perfect($source)')
    && str_contains($translationOrderSource, "!== 'published'"),
    'every initial and new-locale order still requires a currently published source and exact SEO score 100');
$sharedBackfillStart = strpos($translationOrderSource, 'function cms_multilingual_create_auto_shared_chatgpt_orders_unlocked(');
$sharedBackfillEnd = $sharedBackfillStart === false ? false : strpos($translationOrderSource, "\nfunction ", $sharedBackfillStart + 10);
if ($sharedBackfillStart !== false && $sharedBackfillEnd === false) $sharedBackfillEnd = strlen($translationOrderSource);
$sharedBackfillCode = $sharedBackfillStart !== false && $sharedBackfillEnd !== false
    ? substr($translationOrderSource, $sharedBackfillStart, $sharedBackfillEnd - $sharedBackfillStart)
    : '';
$assert(str_contains($sharedBackfillCode, 'if ($targetLocales !== null)')
    && str_contains($sharedBackfillCode, '$targetSet[$targetLocale] = true')
    && str_contains($sharedBackfillCode, 'array_filter($locales')
    && str_contains($sharedBackfillCode, 'isset($targetSet[(string)$value])'),
    'new-locale shared-string backfill is restricted to the locale saved by the user');

$joinPageA = [
    'format' => 'kaveh-translation-package',
    'source' => ['content_id' => 'page-a', 'sha256' => str_repeat('a', 64), 'metadata_sha256' => str_repeat('1', 64), 'title' => 'Page A'],
    'target' => ['locale' => 'fr-FR'],
    'segments' => [['id' => 'a1', 'path' => '/body/0', 'source' => 'A']],
    'metadata_segments' => [],
];
$joinPageB = [
    'format' => 'kaveh-translation-package',
    'source' => ['content_id' => 'page-b', 'sha256' => str_repeat('b', 64), 'metadata_sha256' => str_repeat('2', 64), 'title' => 'Page B'],
    'target' => ['locale' => 'fr-FR'],
    'segments' => [['id' => 'b1', 'path' => '/body/0', 'source' => 'B']],
    'metadata_segments' => [],
];
$joinSharedA = [
    'format' => 'kaveh-shared-translation-package',
    'schema' => 1,
    'source_locale' => 'fa-IR',
    'target_locale' => 'fr-FR',
    'segments' => [['key' => 'navigation:home', 'id' => 'sh_home', 'source' => 'خانه', 'source_hash' => str_repeat('c', 64)]],
];
$joinBundleOne = cms_multilingual_join_bundle_merge([], [$joinPageA, $joinPageB], [$joinSharedA], 'fr-FR');
$joinPageAChanged = $joinPageA;
$joinPageAChanged['source']['sha256'] = str_repeat('d', 64);
$joinPageAChanged['source']['title'] = 'Page A updated';
$joinSharedChanged = $joinSharedA;
$joinSharedChanged['segments'][0]['source'] = 'صفحه اصلی';
$joinSharedChanged['segments'][0]['source_hash'] = str_repeat('e', 64);
$joinBundleTwo = cms_multilingual_join_bundle_merge($joinBundleOne, [$joinPageAChanged], [$joinSharedChanged], 'fr-FR');
$joinPackagesById = [];
foreach ($joinBundleTwo['content_packages'] as $joinPackage) $joinPackagesById[$joinPackage['source']['content_id']] = $joinPackage;
$assert(count($joinBundleTwo['content_packages']) === 2
    && ($joinPackagesById['page-a']['source']['sha256'] ?? '') === str_repeat('d', 64)
    && ($joinPackagesById['page-b']['source']['sha256'] ?? '') === str_repeat('b', 64),
    'locale join aggregation preserves other pages and replaces a repeated page revision in place');
$assert(count($joinBundleTwo['shared_packages']) === 1
    && count($joinBundleTwo['shared_packages'][0]['segments']) === 1
    && ($joinBundleTwo['shared_packages'][0]['segments'][0]['source_hash'] ?? '') === str_repeat('e', 64)
    && $joinBundleTwo['pending_count'] === 3,
    'locale join aggregation merges shared strings by key and recalculates the pending count');
$joinLocaleRejected = false;
try {
    cms_multilingual_join_bundle_merge([], [$joinPageA], [], 'ar');
} catch (InvalidArgumentException) {
    $joinLocaleRejected = true;
}
$assert($joinLocaleRejected, 'a locale join cannot absorb a page package for another target locale');
$coveragePackage = [
    'source' => ['content_id' => 'page-a', 'revision' => 7, 'sha256' => str_repeat('a', 64), 'metadata_sha256' => str_repeat('b', 64)],
    'target' => ['locale' => 'fr-FR'],
    'segments' => [
        ['id' => 'seg_heading', 'path' => '/sections/0/heading', 'source' => 'عنوان'],
        ['id' => 'seg_body', 'path' => '/sections/0/body', 'source' => 'متن'],
    ],
    'metadata_segments' => [],
];
$partialSentPackage = $coveragePackage;
$partialSentPackage['segments'] = [$coveragePackage['segments'][0]];
$partialSentOrder = ['bundle' => ['content_packages' => [$partialSentPackage]]];
$completeSentOrder = ['bundle' => ['content_packages' => [$coveragePackage]]];
$assert(!cms_multilingual_sent_order_covers_package($partialSentOrder, $coveragePackage)
    && cms_multilingual_sent_order_covers_package($completeSentOrder, $coveragePackage),
    'an immutable sent order covers a page only when every required body segment is present');

$sharedCoveredSegment = ['key' => 'nav:home', 'source_hash' => str_repeat('c', 64), 'source' => 'خانه'];
$sharedNewSegment = ['key' => 'nav:contact', 'source_hash' => str_repeat('d', 64), 'source' => 'تماس'];
$sentCoverageOrder = [
    'order_id' => 'old-join',
    'bundle' => [
        'content_packages' => [$partialSentPackage],
        'shared_packages' => [['target_locale' => 'fr-FR', 'segments' => [$sharedCoveredSegment]]],
    ],
];
$requestedSharedPackage = ['target_locale' => 'fr-FR', 'segments' => [$sharedCoveredSegment, $sharedNewSegment]];
$filteredCoverage = cms_multilingual_filter_sent_order_coverage(
    [$coveragePackage],
    [$requestedSharedPackage],
    [$sentCoverageOrder],
    'fr-FR'
);
$assert(count($filteredCoverage['content_packages']) === 1
    && count($filteredCoverage['content_packages'][0]['segments'] ?? []) === 1
    && ($filteredCoverage['content_packages'][0]['segments'][0]['id'] ?? '') === 'seg_body'
    && count($filteredCoverage['shared_packages']) === 1
    && count($filteredCoverage['shared_packages'][0]['segments'] ?? []) === 1
    && ($filteredCoverage['shared_packages'][0]['segments'][0]['key'] ?? '') === 'nav:contact'
    && ($filteredCoverage['covered_order_ids'][0] ?? '') === 'old-join',
    'new locale joins contain only body and shared segments not already covered by any sent immutable order');
$secondSentPackage = $partialSentPackage;
$secondSentPackage['segments'] = [$coveragePackage['segments'][1]];
$secondSentOrder = ['order_id' => 'second-join', 'bundle' => ['content_packages' => [$secondSentPackage]]];
$fullyCovered = cms_multilingual_filter_sent_order_coverage(
    [$coveragePackage],
    [],
    [$sentCoverageOrder, $secondSentOrder],
    'fr-FR'
);
$assert($fullyCovered['content_packages'] === []
    && count($fullyCovered['covered_order_ids']) === 2,
    'coverage can be combined across multiple sent orders without generating a duplicate join');
$coveragePackage = [
    'source' => ['content_id' => 'page-a', 'revision' => 7, 'sha256' => str_repeat('a', 64), 'metadata_sha256' => str_repeat('b', 64)],
    'target' => ['locale' => 'fr-FR'],
    'segments' => [
        ['id' => 'seg_heading', 'path' => '/sections/0/heading', 'source' => 'عنوان'],
        ['id' => 'seg_body', 'path' => '/sections/0/body', 'source' => 'متن'],
    ],
    'metadata_segments' => [],
];
$partialSentPackage = $coveragePackage;
$partialSentPackage['segments'] = [$coveragePackage['segments'][0]];
$partialSentOrder = ['bundle' => ['content_packages' => [$partialSentPackage]]];
$completeSentOrder = ['bundle' => ['content_packages' => [$coveragePackage]]];
$assert(!cms_multilingual_sent_order_covers_package($partialSentOrder, $coveragePackage)
    && cms_multilingual_sent_order_covers_package($completeSentOrder, $coveragePackage),
    'an immutable sent order covers a page only when every required body segment is present');
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $readinessPdo = new PDO('sqlite::memory:');
    $readinessPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $readinessPdo->exec("CREATE TABLE content_items (content_type TEXT, status TEXT, seo_title TEXT, seo_description TEXT, seo_keyword TEXT)");
    $assert(cms_multilingual_site_seo_ready($readinessPdo), 'an empty site has no outstanding page/article SEO prerequisites');
    $insertReadiness = $readinessPdo->prepare('INSERT INTO content_items (content_type, status, seo_title, seo_description, seo_keyword) VALUES (?, ?, ?, ?, ?)');
    $insertReadiness->execute(['custom', 'published', '', '', '']);
    $assert(cms_multilingual_site_seo_ready($readinessPdo), 'published non-page/article records do not block translation readiness');
    $insertReadiness->execute(['page', 'published', 'Page SEO', 'Page description', 'page keyword']);
    $assert(cms_multilingual_site_seo_ready($readinessPdo), 'site-wide translation orders unlock when a published page has complete SEO');
    $insertReadiness->execute(['article', 'published', 'Article SEO', 'Article description', 'article keyword']);
    $assert(cms_multilingual_site_seo_ready($readinessPdo), 'site-wide translation orders accept multiple fully optimized content types');
    $insertReadiness->execute(['page', 'published', ' ', 'Page description', 'page keyword']);
    $assert(!cms_multilingual_site_seo_ready($readinessPdo), 'one published page with a missing SEO field blocks shared translation orders');
    $readinessPdo->exec("DELETE FROM content_items WHERE status = 'published' AND content_type = 'page'");
    $insertReadiness->execute(['article', 'published', "\u{00A0}", 'Article description', 'article keyword']);
    $assert(!cms_multilingual_site_seo_ready($readinessPdo), 'Unicode-only whitespace in a published SEO field blocks shared translation orders');
    $readinessPdo->exec("DELETE FROM content_items WHERE status = 'published' AND content_type = 'article'");
    $insertReadiness->execute(['article', 'draft', '', '', '']);
    $assert(cms_multilingual_site_seo_ready($readinessPdo), 'draft content does not block shared translation orders when every published item has complete SEO');
}
$assert(str_contains($translationServiceSource, '#kaveh-language-switcher')
    && str_contains($translationServiceSource, 'kaveh-language-switcher-menu-item')
    && str_contains($translationServiceSource, '{{KAVEH_LANGUAGE_SWITCHER}}')
    && str_contains($translationServiceSource, '<!--KAVEH_LANGUAGE_SWITCHER_SLOT-->'),
    'a reserved menu URL inserts the current-page language switcher at the chosen menu position');
$seoOrderSource = (string) file_get_contents(dirname(__DIR__, 3) . '/seo/order-chatgpt.php');
$centralOrderSource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/order_chatgpt.php');
$automationSource = (string) file_get_contents(dirname(__DIR__, 3) . '/app/order_chatgpt_automation.php');
$remotePayloadStart = strpos($centralOrderSource, 'function cms_order_chatgpt_remote_order_payload(');
$remotePayloadEnd = $remotePayloadStart === false ? false : strpos($centralOrderSource, "\n}", $remotePayloadStart);
$remotePayloadCode = $remotePayloadStart !== false && $remotePayloadEnd !== false
    ? substr($centralOrderSource, $remotePayloadStart, $remotePayloadEnd - $remotePayloadStart)
    : '';
$assert($remotePayloadCode !== ''
    && str_contains($remotePayloadCode, "\$package['local_outbox']")
    && str_contains($remotePayloadCode, "\$package['send_attempts']")
    && str_contains($remotePayloadCode, "\$package['send_error']")
    && str_contains($remotePayloadCode, "\$package['remote_update_pending']")
    && str_contains($remotePayloadCode, "\$package['outbox_cleanup_pending']")
    && str_contains($centralOrderSource, '$package = cms_order_chatgpt_remote_order_payload($package);')
    && str_contains($centralOrderSource, '$data = cms_order_chatgpt_remote_order_payload($data);'),
    'every GitHub order write, including lifecycle updates, strips all private local-outbox and retry bookkeeping fields');
$jsonWriterStart = strpos($centralOrderSource, 'function cms_order_chatgpt_json_write(');
$jsonWriterEnd = $jsonWriterStart === false ? false : strpos($centralOrderSource, "\nfunction ", $jsonWriterStart + 10);
$jsonWriterCode = $jsonWriterStart !== false
    ? substr($centralOrderSource, $jsonWriterStart, ($jsonWriterEnd === false ? strlen($centralOrderSource) : $jsonWriterEnd) - $jsonWriterStart)
    : '';
$jsonEncodePosition = strpos($jsonWriterCode, '$json = json_encode($data');
$jsonLengthPosition = strpos($jsonWriterCode, 'strlen($json)');
$assert($jsonWriterCode !== '' && $jsonEncodePosition !== false
    && $jsonLengthPosition !== false && $jsonEncodePosition < $jsonLengthPosition,
    'local JSON writer encodes the payload before measuring its byte length');
$assert(str_contains($centralOrderSource, "cms_order_chatgpt_github_read_if_exists((string) (\$package['expected_delivery_path'] ?? ''))")
    && str_contains($centralOrderSource, '$remoteDelivery !== null'),
    'a returned remote delivery is never overwritten by a newer source revision');
$centralUpdateStart = strpos($centralOrderSource, 'function cms_order_chatgpt_queue_existing_order_update(');
$centralUpdateEnd = $centralUpdateStart === false ? false : strpos($centralOrderSource, '/** Publish a bounded batch', $centralUpdateStart);
$centralUpdateCode = $centralUpdateStart !== false && $centralUpdateEnd !== false
    ? substr($centralOrderSource, $centralUpdateStart, $centralUpdateEnd - $centralUpdateStart)
    : '';
$assert($centralUpdateCode !== ''
    && str_contains($centralUpdateCode, "['queued', 'send_failed']")
    && str_contains($centralUpdateCode, "empty(\$local['local_outbox'])")
    && str_contains($centralUpdateCode, "if (!is_array(\$outboxStat)")
    && !str_contains($centralUpdateCode, "'pending', 'processing'")
    && str_contains($centralUpdateCode, 'cms_order_chatgpt_github_read_if_exists($expectedOrderPath)')
    && str_contains($centralUpdateCode, '$remoteExisting !== null')
    && str_contains($centralUpdateCode, 'local_outbox')
    && !str_contains($centralUpdateCode, "'_kaveh_update_existing' => true"),
    'only an order with verified absence of remote order, delivery and status files can be updated; any remote GitHub order is immutable');
$assert(str_contains($centralOrderSource, 'in-flight/sent')
    && str_contains($centralOrderSource, "'status' => \$remoteQueueStatus")
    && str_contains($centralOrderSource, "'local_outbox' => false")
    && str_contains($centralOrderSource, "'source_revision_followup_order_id' => \$newOrderId")
    && !str_contains($centralOrderSource, "'superseded_by' => \$newOrderId")
    && str_contains($centralOrderSource, '$queue[] = $newLocal'),
    'a remote pending/processing/completed order retains its lifecycle state while the newer source revision receives a separate order');
$assert(str_contains($centralOrderSource, "in_array((\$fresh['status'] ?? ''), ['queued', 'send_failed'], true)")
    && str_contains($centralOrderSource, "!empty(\$fresh['local_outbox'])")
    && str_contains($centralOrderSource, 'Preserved existing ChatGPT remote lifecycle state after publisher exception')
    && str_contains($centralOrderSource, "'outbox_cleanup_pending' => true"),
    'publisher cleanup and exceptions never downgrade an in-flight remote order to local send_failed; orphaned outbox cleanup is deferred safely');
$assert(str_contains($translationOrderSource, "cms_order_chatgpt_queue_existing_order_update('multilingual', \$orderId, \$order, \$task)")
    && str_contains($translationOrderSource, 'cms_multilingual_order_outbox_exists($id)')
    && str_contains($translationOrderSource, 'cms_multilingual_order_remote_presence($candidate)')
    && str_contains($translationOrderSource, 'cms_multilingual_order_delivery_exists($id)')
    && str_contains($translationOrderSource, 'cms_multilingual_queue_locale_join_bundle($locale, [$package], [], $actorId)'),
    'initial revisions update only while the local outbox is confirmed unsent; sent revisions move into the locale join');

$assert(str_contains($translationOrderSource, 'function cms_multilingual_order_is_join_for_locale(')
    && str_contains($translationOrderSource, 'function cms_multilingual_queue_locale_join_bundle(')
    && str_contains($translationOrderSource, '$contentMap[$package')
    && str_contains($translationOrderSource, '$existingSegments[$segment') && str_contains($translationOrderSource, ' = $segment')
    && str_contains($translationOrderSource, "'multilingual-join-' . \$locale")
    && str_contains($translationOrderSource, "'order_kind' => 'locale-join'"),
    'one unsent locale join merges page packages and shared segments, replacing the same page or key on later edits');
$joinQueueStart = strpos($translationOrderSource, 'function cms_multilingual_queue_locale_join_bundle(');
$joinQueueEnd = $joinQueueStart === false ? false : strpos($translationOrderSource, "\nfunction ", $joinQueueStart + 10);
$joinQueueCode = $joinQueueStart !== false && $joinQueueEnd !== false
    ? substr($translationOrderSource, $joinQueueStart, $joinQueueEnd - $joinQueueStart)
    : '';
$assert(str_contains($joinQueueCode, "if ((int) (\$candidate['actor_id'] ?? 0) !== \$actorId) continue;")
    && str_contains($joinQueueCode, 'if (cms_multilingual_order_delivery_exists($id))')
    && !str_contains($joinQueueCode, "queue_status'] ?? '') === 'completed'")
    && str_contains($joinQueueCode, 'cms_multilingual_filter_sent_order_coverage')
    && str_contains($translationOrderSource, 'cms_multilingual_sent_order_covers_package'),
    'locale joins are actor-isolated while completed immutable joins remain eligible for full segment coverage checks');

$assert(substr_count($translationOrderSource, '&& $outboxExists') === 2,
    'both initial and locale-join orders require a real local outbox and a verified absent remote copy before mutation');
$assert(substr_count($translationOrderSource, 'if the source has 2, return 2—not ۲ or ٢') === 2
    && substr_count($translationOrderSource, 'اگر مبدأ 2 است، مقصد نیز باید 2 باشد نه ۲ یا ٢') === 3,
    'every initial and locale-join translation prompt explicitly demonstrates exact Persian, Arabic-Indic and Latin digit preservation');
$assert(str_contains($translationOrderSource, 'cms_multilingual_translation_is_source_copy(')
    && !str_contains($translationOrderSource, "hash_equals(\$segment['source'], (string)\$stored['translation'])"),
    'shared translation reconciliation preserves the approved Persian legal company name instead of repeatedly re-queuing it');
$assert(str_contains($translationOrderSource, 'سفارش تجمیعی تکراری محلیِ تأییدشده و ارسال‌نشده')
    && str_contains($translationOrderSource, 'سفارش اولیه تکراری محلیِ دارای Outbox معتبر و بدون ارسال'),
    'duplicate unsent locale orders are retired so only one mutable order remains per content or locale join');
$assert(str_contains($translationOrderSource, 'if ($sent !== [] && $unsent !== null)')
    && str_contains($translationOrderSource, 'سفارش اولیه تکراریِ دارای Outbox معتبر پس از ارسال نسخه اصلی بازنشسته شد')
    && str_contains($translationOrderSource, '$unsent = null;'),
    'a stray duplicate unsent initial order is retired when an immutable sent initial order already exists, so new revisions go to locale join');
$splitBundleStart = strpos($translationOrderSource, 'function cms_multilingual_order_split_bundle(');
$splitBundleEnd = $splitBundleStart === false ? false : strpos($translationOrderSource, 'function cms_multilingual_create_chatgpt_orders(', $splitBundleStart);
$splitBundleCode = $splitBundleStart !== false && $splitBundleEnd !== false
    ? substr($translationOrderSource, $splitBundleStart, $splitBundleEnd - $splitBundleStart)
    : '';
$assert(str_contains($splitBundleCode, 'count($segmentChunk)')
    && !str_contains($splitBundleCode, '$contentPendingCount'),
    'shared-segment chunk sizing uses its own segment count and never references an undefined content counter');
$assert(str_contains($settingsSource, 'cms_order_chatgpt_reconcile_published_content_events($pdo, true, 500)')
    && !str_contains($settingsSource, 'cms_multilingual_create_auto_chatgpt_orders_for_locale(')
    && !str_contains($settingsSource, 'cms_multilingual_create_auto_shared_chatgpt_orders('),
    'saving language settings queues one bounded content-event scan for plain-text notices instead of JSON translation orders');
$assert(str_contains($settingsSource, "cms_multilingual_queue_source_chrome(\$pdo)")
    && str_contains($settingsSource, "cms_multilingual_queue_all_switcher_rebuilds(\$pdo, 'language-list-saved')")
    && str_contains($settingsSource, "cms_multilingual_queue_archive_rebuilds(\$pdo, 'language-list-saved')"),
    'every non-empty language save queues static source pages, translated page shells and archive outputs even when selections are unchanged');

$fingerprintStart = strpos($automationSource, 'function cms_order_chatgpt_content_event_fingerprint(');
$fingerprintEnd = $fingerprintStart === false ? false : strpos($automationSource, "\nfunction ", $fingerprintStart + 10);
$fingerprintCode = $fingerprintStart !== false && $fingerprintEnd !== false
    ? substr($automationSource, $fingerprintStart, $fingerprintEnd - $fingerprintStart)
    : '';
$assert($fingerprintCode !== ''
    && !str_contains($fingerprintCode, 'seo_title')
    && !str_contains($fingerprintCode, 'seo_description')
    && !str_contains($fingerprintCode, 'seo_keyword')
    && str_contains($automationSource, "['seo_delivery_applied', 'language_enabled', 'seo_score_updated', 'translation_reconcile']"),
    'translation event identity and notice creation do not depend on SEO metadata, score or delivery');

$assert(str_contains($translationOrderSource, 'function cms_multilingual_create_auto_chatgpt_orders_for_locale(')
    && str_contains($translationOrderSource, 'cms_multilingual_create_auto_chatgpt_orders_for_content($pdo, (string)$contentId, $actorId, [$locale], true)'),
    'saving a newly enabled language can backfill only that locale for existing published content');
$saveLanguageStart = strpos($translationServiceSource, 'function cms_multilingual_save_language(');
$saveLanguageEnd = $saveLanguageStart === false ? false : strpos($translationServiceSource, "\nfunction ", $saveLanguageStart + 10);
$saveLanguageCode = $saveLanguageStart !== false && $saveLanguageEnd !== false
    ? substr($translationServiceSource, $saveLanguageStart, $saveLanguageEnd - $saveLanguageStart)
    : '';
$removeLocaleStart = strpos($translationServiceSource, 'function cms_multilingual_remove_locale_outputs(');
$removeLocaleEnd = $removeLocaleStart === false ? false : strpos($translationServiceSource, "\nfunction ", $removeLocaleStart + 10);
$removeLocaleCode = $removeLocaleStart !== false && $removeLocaleEnd !== false
    ? substr($translationServiceSource, $removeLocaleStart, $removeLocaleEnd - $removeLocaleStart)
    : '';
$assert(str_contains($saveLanguageCode, "SET status = 'cancelled'")
    && str_contains($saveLanguageCode, 'DELETE FROM mod_multilingual_build_queue WHERE locale = :locale')
    && str_contains($saveLanguageCode, 'cms_multilingual_remove_locale_outputs($locale)')
    && str_contains($saveLanguageCode, 'cms_multilingual_queue_locale_refresh($pdo, $locale)')
    && str_contains($saveLanguageCode, 'cms_multilingual_queue_locale_url_rebuild($pdo, $locale)')
    && str_contains($removeLocaleCode, "DIRECTORY_SEPARATOR . 'published'")
    && str_contains($removeLocaleCode, 'cms_multilingual_remove_tree($localeDirectory, $publishedRoot)')
    && !str_contains($removeLocaleCode, 'DELETE FROM mod_multilingual_entries')
    && !str_contains($removeLocaleCode, 'DELETE FROM mod_multilingual_shared'),
    'disabling a locale cancels queued jobs and removes only public output while preserving SQL translations; re-enabling schedules fresh output rebuilds');

$upgradeBackfillStart = strpos($moduleSource, '$upgradeRevision =');
$upgradeBackfillEnd = $upgradeBackfillStart === false
    ? false
    : strpos($moduleSource, 'cms_multilingual_build_locale_map($pdo);', $upgradeBackfillStart);
$upgradeBackfillCode = $upgradeBackfillStart !== false && $upgradeBackfillEnd !== false
    ? substr($moduleSource, $upgradeBackfillStart, $upgradeBackfillEnd - $upgradeBackfillStart)
    : '';
$assert(($manifest['version'] ?? '') === '1.18.32'
    && str_contains($upgradeBackfillCode, 'multilingual-upgrade-')
    && str_contains($upgradeBackfillCode, "WHERE status = 'published'")
    && str_contains($upgradeBackfillCode, 'ORDER BY id ASC LIMIT 200')
    && str_contains($upgradeBackfillCode, 'cms_order_chatgpt_enqueue_content_event')
    && str_contains($upgradeBackfillCode, '$upgradeRevision'),
    'module upgrade backfills only published pages and articles into the durable content-event queue');
$assert(str_contains($moduleSource, 'cms_multilingual_queue_rebuild($pdo, true);'),
    'module upgrade queues a bounded audit of every published translation so incomplete legacy HTML is removed from the index until repaired');
$assert(!str_contains($seoOrderSource, 'cms_order_chatgpt_enqueue_content_event(')
    && !str_contains($seoOrderSource, 'app/order_chatgpt_automation.php'),
    'SEO delivery imports do not enqueue or trigger translation notices');
$autoSeoPosition = strpos($automationSource, 'cms_seo_create_auto_chatgpt_order(');
$autoTranslationNoticePosition = strpos($automationSource, 'cms_multilingual_publish_translation_notices(');
$assert($autoSeoPosition !== false && $autoTranslationNoticePosition !== false && $autoTranslationNoticePosition < $autoSeoPosition
    && !str_contains($automationSource, 'cms_multilingual_create_auto_chatgpt_orders_for_content('),
    'translation notice publication happens before independent SEO work and does not wait for SEO readiness or delivery');
$assert(str_contains($automationSource, '($seoResult[\'status\'] ?? \'\') === \'order-state-unverified\''),
    'an unverified legacy SEO order keeps its content event retryable instead of silently consuming the SEO prerequisite');
$assert(!str_contains($automationSource, "'seo_title' => trim")
    && !str_contains($automationSource, "'seo_description' => trim")
    && !str_contains($automationSource, "'seo_keyword' => trim")
    && !str_contains($automationSource, 'waiting-for-seo-score-100')
    && str_contains($automationSource, 'seo_delivery_applied'),
    'SEO-only changes and score waits cannot create or delay translation notices');
$assert(str_contains($translationOrderSource, 'function cms_multilingual_with_automation_order_lock(callable $callback)')
    && str_contains($translationOrderSource, "DIRECTORY_SEPARATOR . 'multilingual-automation.lock'")
    && str_contains($translationOrderSource, 'flock($handle, LOCK_EX)')
    && str_contains($translationOrderSource, 'cms_multilingual_create_auto_shared_chatgpt_orders_unlocked($pdo, $actorId, $targetLocales)')
    && str_contains($translationOrderSource, 'cms_multilingual_create_auto_chatgpt_orders_for_content_unlocked($pdo, $contentId, $actorId, $targetLocales, $allowInitialCreation)'),
    'shared-string and per-content translation order creation both serialize deduplication and submission under the same exclusive lock');
$assert(str_contains($centralOrderSource, "function cms_order_chatgpt_open_submit_lock")
    && str_contains($centralOrderSource, 'LOCK_EX | LOCK_NB')
    && str_contains($centralOrderSource, "function cms_order_chatgpt_submit_readable"),
    'individual order submission retains its own lock in addition to the module-wide automation lock');
$assert(substr_count($translationOrderSource, "cms_order_chatgpt_submit_readable('multilingual'") === 0
    && str_contains($translationOrderSource, 'cms_multilingual_next_content_order_identity($locale)')
    && str_contains($translationOrderSource, 'cms_multilingual_next_join_order_identity($locale)')
    && substr_count($translationOrderSource, "cms_order_chatgpt_queue_local('multilingual'") >= 2,
    'per-content and locale-join orders reserve remote-safe sequential slots before local queueing');
$assert(substr_count($seoOrderSource, "cms_order_chatgpt_submit_readable('seo'") === 2, 'both SEO order creation paths use the shared readable sequential slot allocator');
$assert(str_contains($centralOrderSource, 'function cms_order_chatgpt_submit_readable') && str_contains($centralOrderSource, 'cms_order_chatgpt_readable_order_prefix($module, $requestId)'), 'central order service allocates and validates module-prefixed JSON filenames by locale request id');
$assert(str_contains($centralOrderSource, "[1-9][0-9]{0,8}") && str_contains($centralOrderSource, "\$prefix . '-' . \$nextNumber . '.json'"), 'SEO and multilingual public filenames use an unbounded sequential module-prefixed number rather than timestamps');



$makeContentPackage = static function (string $contentId, string $hash, array $segments, array $metadata = []): array {
    return [
        'format' => 'kaveh-translation-package',
        'schema' => 3,
        'source' => [
            'content_id' => $contentId,
            'sha256' => $hash,
            'metadata_sha256' => str_repeat('a', 64),
            'title' => $contentId,
        ],
        'target' => ['locale' => 'fr-FR'],
        'segments' => $segments,
        'metadata_segments' => $metadata,
    ];
};
$oldPageA = $makeContentPackage('page-a', str_repeat('1', 64), [['id' => 'a-1', 'path' => 'body/0', 'source' => 'old A']]);
$oldPageB = $makeContentPackage('page-b', str_repeat('2', 64), [['id' => 'b-1', 'path' => 'body/0', 'source' => 'page B']]);
$newPageA = $makeContentPackage('page-a', str_repeat('3', 64), [
    ['id' => 'a-1', 'path' => 'body/0', 'source' => 'new A'],
    ['id' => 'a-2', 'path' => 'body/1', 'source' => 'new A second segment'],
], [['id' => 'meta_seo_title', 'field' => 'seo_title', 'source' => 'A SEO', 'source_hash' => hash('sha256', 'A SEO')]]);
$oldShared = [
    'format' => 'kaveh-shared-translation-package',
    'target_locale' => 'fr-FR',
    'segments' => [
        ['key' => 'nav:home', 'source_hash' => str_repeat('4', 64), 'source' => 'Home'],
        ['key' => 'nav:contact', 'source_hash' => str_repeat('5', 64), 'source' => 'Contact'],
    ],
];
$newShared = [
    'format' => 'kaveh-shared-translation-package',
    'target_locale' => 'fr-FR',
    'segments' => [
        ['key' => 'nav:home', 'source_hash' => str_repeat('6', 64), 'source' => 'Homepage'],
        ['key' => 'nav:about', 'source_hash' => str_repeat('7', 64), 'source' => 'About'],
    ],
];
$mergedJoin = cms_multilingual_join_bundle_merge([
    'created_at' => '2026-12-27T00:00:00Z',
    'content_packages' => [$oldPageA, $oldPageB],
    'shared_packages' => [$oldShared],
], [$newPageA], [$newShared], 'fr-FR');
$mergedPages = [];
foreach ($mergedJoin['content_packages'] as $package) $mergedPages[$package['source']['content_id']] = $package;
$mergedShared = [];
foreach ($mergedJoin['shared_packages'][0]['segments'] as $segment) $mergedShared[$segment['key']] = $segment;
$assert(count($mergedJoin['content_packages']) === 2
    && ($mergedPages['page-a']['source']['sha256'] ?? '') === str_repeat('3', 64)
    && ($mergedPages['page-b']['source']['sha256'] ?? '') === str_repeat('2', 64),
    'locale join replaces the changed page package while preserving other pages already in the unsent order');
$assert(count($mergedJoin['shared_packages']) === 1
    && count($mergedShared) === 3
    && ($mergedShared['nav:home']['source_hash'] ?? '') === str_repeat('6', 64)
    && isset($mergedShared['nav:contact'], $mergedShared['nav:about']),
    'locale join replaces changed shared keys and preserves unrelated shared keys without duplicates');
$assert(($mergedJoin['pending_count'] ?? 0) === 7
    && ($mergedJoin['format'] ?? '') === 'kaveh-translation-bundle'
    && ($mergedJoin['schema'] ?? 0) === 2,
    'merged locale join recalculates pending segments and retains the canonical bundle envelope');
$mergedAgain = cms_multilingual_join_bundle_merge($mergedJoin, [$newPageA], [], 'fr-FR');
$assert(count($mergedAgain['content_packages']) === 2
    && count($mergedAgain['content_packages'][0]['segments']) + count($mergedAgain['content_packages'][1]['segments']) === 3,
    'repeated edits to the same page remain an upsert rather than appending duplicate page packages');
$assert($mergedAgain['created_at'] === '2026-12-27T00:00:00Z',
    'updating an unsent locale join preserves its original creation timestamp');

$githubAdminSource = (string) file_get_contents(dirname(__DIR__, 3) . '/admin/github.php');
$centralWorkerSource = (string) file_get_contents(dirname(__DIR__, 3) . '/bin/order-chatgpt-worker.php');
$assert(str_contains($translationOrderSource, 'if ($completedReplacementId !== null')
    && str_contains($translationOrderSource, 'cms_multilingual_revision_order_links_replacement($order, $completedReplacementId)')
    && str_contains($translationOrderSource, '$postDeliveryRecovery = cms_multilingual_requeue_needs_revision_orders(')
    && strpos($translationOrderSource, 'cms_order_chatgpt_mark_completed(\'multilingual\', (string) $orderId, $result)')
        < strpos($translationOrderSource, '$postDeliveryRecovery = cms_multilingual_requeue_needs_revision_orders('),
    'successful correction delivery rechecks only its linked returned orders after completion, allowing deferred memory pages to publish');
$postRecoveryCatch = strpos($translationOrderSource, 'catch (Throwable $recoveryError)');
$postRecoveryCatchCode = $postRecoveryCatch === false ? '' : substr($translationOrderSource, $postRecoveryCatch, 700);
$revisionRecoveryCatch = strpos($translationOrderSource, 'catch (Throwable $revisionError)');
$revisionRecoveryCatchCode = $revisionRecoveryCatch === false ? '' : substr($translationOrderSource, $revisionRecoveryCatch, 700);
$assert($postRecoveryCatchCode !== ''
    && str_contains($postRecoveryCatchCode, '$failures[]')
    && str_contains($postRecoveryCatchCode, "'type' => 'PostDeliveryRevisionRecoveryFailure'")
    && str_contains($postRecoveryCatchCode, '$recoveryMessage')
    && $revisionRecoveryCatchCode !== ''
    && str_contains($revisionRecoveryCatchCode, '$failures[]')
    && str_contains($revisionRecoveryCatchCode, "'type' => 'RevisionOrderRebuildFailure'"),
    'unexpected exceptions in both post-delivery and immediate correction rebuilds are surfaced to the GitHub admin result instead of being log-only');


$assert(str_contains($translationOrderSource, 'function cms_multilingual_order_immutable_bundle(array $order): array')
    && str_contains($translationOrderSource, '$sentBundle = cms_multilingual_order_immutable_bundle($sentOrder)')
    && str_contains($translationOrderSource, '$candidateBundle = cms_multilingual_order_immutable_bundle($candidate)')
    && str_contains($translationOrderSource, '$bundle = cms_multilingual_order_immutable_bundle($order)')
    && str_contains($translationOrderSource, 'bundle_sha256')
    && str_contains($translationOrderSource, 'remote_order_filename'),
    'correction recovery and sent-join coverage load the immutable GitHub bundle and verify its site identity and SHA instead of assuming it exists in the local order index');

$assert(str_contains($translationOrderSource, 'function cms_multilingual_requeue_needs_revision_orders(PDO $pdo, int $actorId, ?string $completedReplacementId = null): array')
    && str_contains($translationOrderSource, '$result = cms_multilingual_with_automation_order_lock(')
    && str_contains($translationOrderSource, 'static fn(): array => cms_multilingual_queue_locale_join_bundle(')
    && str_contains($translationOrderSource, 'function cms_multilingual_with_automation_order_lock('),
    'returned-order reconciliation serializes only locale-join lookup and creation, preventing duplicate joins without holding the lock during remote reads');

$assert(str_contains($translationOrderSource, "if (\$candidateActorId > 0) \$revisionActors[\$candidateActorId] = true;")
    && str_contains($translationOrderSource, "'type' => 'LegacyRevisionOrderOwnershipUnknown'")
    && str_contains($translationOrderSource, "if (\$orderActorId < 1 || \$orderActorId !== \$actorId")
    && !str_contains($translationOrderSource, 'elseif ($fallbackActorId > 0)'),
    'legacy returned orders without a recorded actor fail closed instead of being assigned to the current or another administrator');
$assert(str_contains($translationOrderSource, '$preflightFailed = [];')
    && str_contains($translationOrderSource, '$orderReadinessFailure = null;')
    && str_contains($translationOrderSource, 'currently publishable and SEO-ready')
    && str_contains($translationOrderSource, '$failed = $preflightFailed;'),
    'multi-content and multi-locale source orders remain intact until every source package passes current publication and SEO readiness');

$assert(str_contains($translationOrderSource, 'function cms_multilingual_order_needs_revision_rebuild(')
    && str_contains($translationOrderSource, "if (\$status === 'needs_revision') return true;")
    && str_contains($translationOrderSource, "if (\$status !== 'returned') return false;")
    && str_contains($translationOrderSource, 'Every returned order is re-evaluated against freshly exported source')
    && str_contains($translationOrderSource, "content_orders")
    && str_contains($translationOrderSource, "shared_orders")
    && str_contains($translationOrderSource, '$blockedOrders[(string) $blockedOrderId] = true;')
    && str_contains($translationOrderSource, 'if (isset($blockedOrders[(string) $oldOrderId])) continue;')
    && str_contains($translationOrderSource, "(int) (\$candidate['actor_id'] ?? 0) === \$actorId")
    && str_contains($translationOrderSource, '($contentPackages !== [] || $sharedPackages !== [])')
    && str_contains($translationOrderSource, 'cms_multilingual_sent_order_covers_package(')
    && str_contains($translationOrderSource, "if ((\$oldOrder['status'] ?? '') !== 'returned')")
    && str_contains($translationOrderSource, 'cms_order_chatgpt_mark_delivery_returned('),
    'every returned order is revalidated against current package coverage while immutable deliveries are never archived twice');

$memoryRecoveryStart = strpos($translationOrderSource, '// No delta means every current body and metadata segment has');
$memoryRecoveryEnd = $memoryRecoveryStart === false
    ? false
    : strpos($translationOrderSource, '} catch (Throwable $exception) {', $memoryRecoveryStart);
$memoryRecoveryBranch = $memoryRecoveryStart !== false
    ? substr($translationOrderSource, $memoryRecoveryStart, $memoryRecoveryEnd !== false ? $memoryRecoveryEnd - $memoryRecoveryStart : null)
    : '';
$assert($memoryRecoveryStart !== false && $memoryRecoveryEnd !== false
    && !str_contains($memoryRecoveryBranch, '$blockedOrders')
    && !str_contains($memoryRecoveryBranch, '$failed[]'),
    'a fully translated package is not treated as an export failure or used to block its multi-content source order');

$assert(str_contains($translationOrderSource, '$memoryPackagesToPublish[] = [')
    && str_contains($translationOrderSource, 'if ($sharedPackages === [])')
    && str_contains($translationOrderSource, 'If shared strings still have a correction delta, defer these'),
    'complete pages from memory wait until the locale shared-header/footer correction is imported');

$memoryQueueStart = strpos($translationOrderSource, '$memoryPackagesToPublish[] = [');
$memoryQueueElse = $memoryQueueStart === false
    ? false
    : strpos($translationOrderSource, '} else {', $memoryQueueStart);
$memoryQueueBranch = $memoryQueueStart !== false && $memoryQueueElse !== false
    ? substr($translationOrderSource, $memoryQueueStart, $memoryQueueElse - $memoryQueueStart)
    : '';
$memoryPublishCall = strpos($translationOrderSource, 'cms_multilingual_publish_entry($pdo, $contentId, (string) $locale, $actorId, true)');
$memoryPublishDone = $memoryPublishCall === false
    ? false
    : strpos($translationOrderSource, "SET status = 'done', last_error = NULL", $memoryPublishCall);
$memoryPublishCatch = $memoryPublishCall === false
    ? false
    : strpos($translationOrderSource, 'catch (Throwable $exception)', $memoryPublishCall);
$memoryPublishFailed = $memoryPublishCatch === false
    ? false
    : strpos($translationOrderSource, "SET status = 'failed', last_error = :error", $memoryPublishCatch);
$assert($memoryQueueBranch !== ''
    && !str_contains($memoryQueueBranch, "SET status = 'done'")
    && $memoryPublishCall !== false && $memoryPublishDone !== false
    && $memoryPublishDone > $memoryPublishCall
    && $memoryPublishCatch !== false && $memoryPublishFailed !== false
    && $memoryPublishFailed > $memoryPublishCatch
    && str_contains($translationOrderSource, '\'source_hash\' => (string) $source[\'source_hash\']'),
    'memory-recovered translation jobs become done only after publication succeeds and become failed with an error when recovery throws');

$assert(cms_multilingual_memory_recovery_can_close_orders([], [], [], false),
    'an unchanged complete package set backed by approved memory can close its returned source order without a replacement');
$assert(!cms_multilingual_memory_recovery_can_close_orders([['content_id' => 'pending']], [], [], false),
    'a remaining content correction delta prevents memory-only closure');
$assert(!cms_multilingual_memory_recovery_can_close_orders([], [['locale' => 'en']], [], false),
    'a remaining shared-string delta prevents memory-only closure');
$assert(!cms_multilingual_memory_recovery_can_close_orders([], [], ['old-order' => true], false),
    'a blocked source order cannot be archived while another package failed readiness');
$assert(!cms_multilingual_memory_recovery_can_close_orders([], [], [], true),
    'a failed memory publication cannot close the source order; a later retry can close it after all deltas are current');
$assert(str_contains($translationOrderSource, "'revision_resolution' => 'approved_memory'")
    && str_contains($translationOrderSource, "'TranslationMemoryRecovery'")
    && str_contains($translationOrderSource, 'cms_order_chatgpt_mark_delivery_returned(')
    && str_contains($translationOrderSource, '$memoryOnlyRecoveryComplete'),
    'memory-only recovery archives the original source order and records its resolution without inventing a replacement order ID');

$assert(str_contains($translationOrderSource, 'No delta means every current body and metadata segment has')
    && str_contains($translationOrderSource, '$memoryPublishedLocales[(string) $locale] = true;')
    && str_contains($translationOrderSource, '$memoryPublishedSources[$contentId] = true;')
    && str_contains($translationOrderSource, 'cms_multilingual_import_and_store($pdo, $package)')
    && str_contains($translationOrderSource, 'cms_multilingual_publish_entry($pdo, $contentId, (string) $locale, $actorId, true)')
    && str_contains($translationOrderSource, 'cms_multilingual_queue_source_changes($pdo, array_keys($memoryPublishedSources), \'translation-published\')')
    && str_contains($translationOrderSource, "SET status = 'done', last_error = NULL")
    && str_contains($translationOrderSource, 'cms_multilingual_build_sitemap($pdo)'),
    'complete packages are reconstructed and published from approved memory while only remaining deltas enter the correction order');

$sourceArchiveRecoveryCatch = strpos($translationOrderSource, "Persian archive rebuild after memory recovery failed");
$sourceArchiveRecoveryQueue = $sourceArchiveRecoveryCatch === false
    ? false
    : strpos($translationOrderSource, 'cms_multilingual_queue_source_archive_retry($pdo)', $sourceArchiveRecoveryCatch);
$assert($sourceArchiveRecoveryCatch !== false && $sourceArchiveRecoveryQueue !== false
    && str_contains($translationServiceSource, 'function cms_multilingual_queue_source_archive_retry(PDO $pdo): void')
    && str_contains($translationServiceSource, "VALUES ('site', 'source-chrome', 'fa-IR', 'source-archive-retry', 'pending')")
    && str_contains($translationServiceSource, "ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0"),
    'a failed Persian archive refresh after memory-only recovery calls the shared durable, idempotent retry scheduler');

$workerSourceArchiveCatch = strpos($translationServiceSource, 'Persian source archive rebuild failed');
$workerSourceArchiveQueue = $workerSourceArchiveCatch === false
    ? false
    : strpos($translationServiceSource, 'cms_multilingual_queue_source_archive_retry($pdo)', $workerSourceArchiveCatch);
$assert($workerSourceArchiveCatch !== false && $workerSourceArchiveQueue !== false,
    'the scheduled build worker uses the same durable source-archive retry scheduler when its deferred rebuild fails');


$multiLocaleReplacementOrder = [];
$enReplacement = 'ml-20261229-120000-abcdef12';
$arReplacement = 'ml-20261229-120001-abcdef13';
$multiLocaleReplacementChanges = cms_multilingual_revision_replacement_changes(
    $multiLocaleReplacementOrder,
    'en',
    $enReplacement
);
$multiLocaleReplacementOrder = array_merge($multiLocaleReplacementOrder, $multiLocaleReplacementChanges);
$multiLocaleReplacementChanges = cms_multilingual_revision_replacement_changes(
    $multiLocaleReplacementOrder,
    'ar',
    $arReplacement
);
$multiLocaleReplacementOrder = array_merge($multiLocaleReplacementOrder, $multiLocaleReplacementChanges);
$assert(cms_multilingual_revision_replacement_for_locale($multiLocaleReplacementOrder, 'en') === $enReplacement
    && cms_multilingual_revision_replacement_for_locale($multiLocaleReplacementOrder, 'ar') === $arReplacement
    && ($multiLocaleReplacementOrder['revision_replacement_order_id'] ?? null) === $enReplacement,
    'a multi-locale returned source order retains a distinct replacement join for every locale without overwriting the first link');
$legacyReplacementOrder = ['revision_replacement_order_id' => $enReplacement];
$assert(cms_multilingual_revision_replacement_for_locale($legacyReplacementOrder, 'en') === $enReplacement
    && cms_multilingual_revision_replacement_for_locale($legacyReplacementOrder, 'ar') === $enReplacement,
    'legacy scalar replacement links remain readable until exact immutable locale coverage is verified');
$assert(cms_multilingual_revision_order_links_replacement($multiLocaleReplacementOrder, $enReplacement)
    && cms_multilingual_revision_order_links_replacement($multiLocaleReplacementOrder, $arReplacement)
    && !cms_multilingual_revision_order_links_replacement($multiLocaleReplacementOrder, 'ml-20261229-120002-abcdef14')
    && cms_multilingual_revision_order_links_replacement($legacyReplacementOrder, $enReplacement),
    'post-delivery recovery recognizes each locale-scoped replacement link as well as legacy scalar links, without matching unrelated orders');
$revisionLocaleLoop = strpos($translationOrderSource, "foreach ((\$target['orders'] ?? []) as \$oldOrderId => \$oldOrder)");
$revisionLocaleLoopCode = $revisionLocaleLoop === false ? '' : substr($translationOrderSource, $revisionLocaleLoop, 3600);
$assert($revisionLocaleLoopCode !== ''
    && str_contains($revisionLocaleLoopCode, "cms_order_chatgpt_local_orders('multilingual')")
    && str_contains($revisionLocaleLoopCode, '$oldOrder = $latestOldOrder;')
    && strpos($revisionLocaleLoopCode, '$oldOrder = $latestOldOrder;')
        < strpos($revisionLocaleLoopCode, 'cms_multilingual_revision_replacement_changes($oldOrder'),
    'each locale-specific replacement link is merged into the latest local order snapshot, preserving links already written for other locales');
$assert(str_contains($translationOrderSource, 'cms_multilingual_revision_order_links_replacement($order, $completedReplacementId)'),
    'post-delivery reconciliation filters source orders by all recorded locale replacement links instead of only the legacy scalar');
$assert(str_contains($translationOrderSource, 'revision_replacement_order_ids')
    && str_contains($translationOrderSource, 'cms_multilingual_revision_replacement_for_locale($order, $locale)')
    && str_contains($translationOrderSource, 'cms_multilingual_revision_replacement_changes($oldOrder, (string) $locale, $replacementId)'),
    'replacement lookup and persistence are locale-scoped for multi-locale source orders');

$assert(str_contains($translationOrderSource, 'count($existingReplacementIds) === 1 ? ($existingReplacementIds[0] ?? \'\') : \'\'')
    && str_contains($translationOrderSource, '$candidateHasLifecycleEvidence')
    && str_contains($translationOrderSource, '$candidatePresence === true')
    && str_contains($translationOrderSource, '$candidateHasOutbox')
    && !str_contains($translationOrderSource, 'برای سفارش‌های مرجوعی این زبان چند شناسه جایگزین متفاوت ثبت شده است'),
    'multiple terminal replacement IDs are consolidated into one verified current locale join instead of blocking all returned orders');
$assert(str_contains($translationOrderSource, 'function cms_multilingual_order_needs_revision_rebuild(')
    && str_contains($translationOrderSource, 'cms_multilingual_requeue_needs_revision_orders(')
    && str_contains($githubAdminSource, 'روند سفارش JSON ترجمه غیرفعال شده است')
    && !str_contains($githubAdminSource, 'cms_multilingual_requeue_needs_revision_orders(')
    && !str_contains($githubAdminSource, 'cms_order_chatgpt_publish_queued(1, $multilingualKeys)'),
    'legacy returned-order repair remains archived in code but the GitHub admin no longer sends or reconciles JSON translation orders');

$assert(str_contains($centralWorkerSource, ', deferred ') && str_contains($centralWorkerSource, '$deferredCount')
    && str_contains($centralWorkerSource, ', failures ') && str_contains($centralWorkerSource, '$failureCount')
    && str_contains($centralWorkerSource, ', sync errors ') && str_contains($centralWorkerSource, '$syncErrorCount')
    && str_contains($centralWorkerSource, ', replacements created ') && str_contains($centralWorkerSource, '$revisionCreatedCount')
    && str_contains($centralWorkerSource, ', old orders returned ') && str_contains($centralWorkerSource, '$revisionReturnedCount')
    && str_contains($centralWorkerSource, "Kaveh ChatGPT import failure for ")
    && str_contains($centralWorkerSource, "Kaveh ChatGPT sync error for ")
    && str_contains($centralWorkerSource, "\$moduleError->getMessage()"),
    'central worker reports deferred imports, rebuild failures, replacement lifecycle counts and actionable sync errors in its summary and error log');


$assert(str_contains($centralWorkerSource, "['seo', 'content_studio', 'google_reports']")
    && !str_contains($centralWorkerSource, "['seo', 'multilingual', 'content_studio', 'google_reports']")
    && str_contains($centralWorkerSource, "\$module !== 'multilingual'")
    && str_contains($centralWorkerSource, "\$module !== 'multilingual' && !is_link"),
    'the central worker neither executes nor imports archived multilingual JSON orders');

$assert(str_contains($githubAdminSource, 'روند سفارش JSON ترجمه غیرفعال شده است')
    && !str_contains($githubAdminSource, '$ignoredStatusDetail')
    && !str_contains($githubAdminSource, 'همگام‌سازی سفارش‌های ترجمه انجام شد'),
    'the GitHub admin no longer imports or reports legacy JSON translation delivery/status files');

$moduleSource = (string) file_get_contents(dirname(__DIR__) . '/module.php');
$assert(!str_contains($moduleSource, 'CREATE TABLE IF NOT EXISTS mod_multilingual_translation_jobs'),
    'new multilingual installs and upgrades no longer create the retired automatic translation-job table');
fwrite(STDOUT, 'Multilingual schema contract tests passed (' . $assertions . " assertions).\n");
