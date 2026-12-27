<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/order_chatgpt.php';
require_once __DIR__ . '/translation_service.php';

function cms_multilingual_order_bundle_size(array $bundle): int
{
    return strlen(json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

/**
 * Split the multilingual delta into independently importable bundles that
 * remain below the GitHub Contents API file-size ceiling.
 */
function cms_multilingual_order_split_bundle(array $bundle, int $maxBytes = 700000): array
{
    $base = $bundle;
    unset($base['content_packages'], $base['shared_packages'], $base['pending_count']);
    $chunks = [];
    $current = $base + ['content_packages' => [], 'shared_packages' => [], 'pending_count' => 0];

    foreach (($bundle['content_packages'] ?? []) as $package) {
        if (!is_array($package)) throw new InvalidArgumentException('بسته محتوای ترجمه معتبر نیست.');
        $candidate = $current;
        $candidate['content_packages'][] = $package;
        $candidate['pending_count'] = count($candidate['content_packages']);
        if (cms_multilingual_order_bundle_size($candidate) > $maxBytes) {
            if ($current['content_packages'] === []) {
                throw new RuntimeException('یک بسته صفحه به‌تنهایی از سقف حجم GitHub بزرگ‌تر است؛ آن محتوا باید جداگانه بررسی شود.');
            }
            $chunks[] = $current;
            $current = $base + ['content_packages' => [$package], 'shared_packages' => [], 'pending_count' => 1];
            if (cms_multilingual_order_bundle_size($current) > $maxBytes) {
                throw new RuntimeException('یک بسته صفحه به‌تنهایی از سقف حجم GitHub بزرگ‌تر است.');
            }
        } else {
            $current = $candidate;
        }
    }
    if ($current['content_packages'] !== []) $chunks[] = $current;

    foreach (($bundle['shared_packages'] ?? []) as $sharedPackage) {
        if (!is_array($sharedPackage) || !is_array($sharedPackage['segments'] ?? null)) {
            throw new InvalidArgumentException('بسته اجزای مشترک ترجمه معتبر نیست.');
        }
        $segments = $sharedPackage['segments'];
        $segmentChunk = [];
        foreach ($segments as $segment) {
            $candidateShared = $sharedPackage;
            $candidateShared['segments'] = array_merge($segmentChunk, [$segment]);
            $candidate = $base + [
                'content_packages' => [],
                'shared_packages' => [$candidateShared],
                'pending_count' => count($candidateShared['segments']),
            ];
            if (cms_multilingual_order_bundle_size($candidate) > $maxBytes) {
                if ($segmentChunk === []) {
                    throw new RuntimeException('یک قطعه مشترک ترجمه به‌تنهایی از سقف حجم GitHub بزرگ‌تر است.');
                }
                $flushed = $sharedPackage;
                $flushed['segments'] = $segmentChunk;
                $chunks[] = $base + [
                    'content_packages' => [],
                    'shared_packages' => [$flushed],
                    'pending_count' => count($segmentChunk),
                ];
                $segmentChunk = [$segment];
                $single = $sharedPackage;
                $single['segments'] = $segmentChunk;
                $candidateSingle = $base + [
                    'content_packages' => [],
                    'shared_packages' => [$single],
                    'pending_count' => 1,
                ];
                if (cms_multilingual_order_bundle_size($candidateSingle) > $maxBytes) {
                    throw new RuntimeException('یک قطعه مشترک ترجمه به‌تنهایی از سقف حجم GitHub بزرگ‌تر است.');
                }
            } else {
                $segmentChunk = $candidateShared['segments'];
            }
        }
        if ($segmentChunk !== []) {
            $finalShared = $sharedPackage;
            $finalShared['segments'] = $segmentChunk;
            $chunks[] = $base + [
                'content_packages' => [],
                'shared_packages' => [$finalShared],
                'pending_count' => count($segmentChunk),
            ];
        }
    }

    if ($chunks === []) throw new RuntimeException('تغییری برای ارسال به ChatGPT وجود ندارد.');
    foreach ($chunks as $index => $chunk) {
        if (cms_multilingual_order_bundle_size($chunk) > $maxBytes) {
            throw new RuntimeException('اندازه یکی از بسته‌های ترجمه از سقف مجاز بیشتر است.');
        }
    }
    return $chunks;
}

function cms_multilingual_create_chatgpt_orders(PDO $pdo, int $actorId): array
{
    if ($actorId < 1) throw new InvalidArgumentException('شناسه مدیر ثبت‌کننده سفارش معتبر نیست.');
    $statement = $pdo->query(
        "SELECT public_id FROM content_items
         WHERE status = 'published' AND content_type IN ('page', 'article')
         ORDER BY id ASC"
    );
    $created = [];
    $failed = [];
    $contentResults = [];
    while (($contentId = $statement->fetchColumn()) !== false) {
        $contentId = (string) $contentId;
        try {
            $result = cms_multilingual_create_auto_chatgpt_orders_for_content($pdo, $contentId, $actorId);
            $contentResults[$contentId] = (string) ($result['status'] ?? 'checked');
            foreach (($result['created'] ?? []) as $orderId) {
                if (is_string($orderId) && $orderId !== '') $created[] = $orderId;
            }
            foreach (($result['failed'] ?? []) as $failure) {
                if (is_array($failure)) $failed[] = $failure + ['content_id' => $contentId];
            }
        } catch (Throwable $exception) {
            $failed[] = ['content_id' => $contentId, 'message' => substr($exception->getMessage(), 0, 1000)];
        }
    }
    try {
        $sharedResult = cms_multilingual_create_auto_shared_chatgpt_orders($pdo, $actorId);
        foreach (($sharedResult['created'] ?? []) as $orderId) {
            if (is_string($orderId) && $orderId !== '') $created[] = $orderId;
        }
        foreach (($sharedResult['failed'] ?? []) as $failure) {
            if (is_array($failure)) $failed[] = $failure + ['order_kind' => 'shared-strings'];
        }
    } catch (Throwable $exception) {
        $failed[] = ['order_kind' => 'shared-strings', 'message' => substr($exception->getMessage(), 0, 1000)];
    }
    $created = array_values(array_unique($created));
    return [
        'status' => $failed === [] ? 'translation-orders-checked' : 'translation-orders-partially-failed',
        'created' => $created,
        'failed' => $failed,
        'chunk_count' => count($created),
        'content_results' => $contentResults,
    ];
}

/**
 * Queue changed global navigation/footer/site strings for each enabled locale.
 * The hash key prevents every content event from resending the same shared data.
 */
function cms_multilingual_create_auto_shared_chatgpt_orders_unlocked(PDO $pdo, int $actorId): array
{
    if ($actorId < 1) throw new InvalidArgumentException('شناسه مدیر سفارش ترجمه مشترک معتبر نیست.');
    if (!cms_multilingual_site_seo_ready($pdo)) {
        return ['status' => 'waiting-for-seo', 'created' => [], 'failed' => []];
    }
    $locales = $pdo->query(
        'SELECT locale FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale'
    )->fetchAll(PDO::FETCH_COLUMN);
    $created = [];
    $failed = [];
    foreach ($locales as $localeValue) {
        $locale = (string) $localeValue;
        $shared = cms_multilingual_export_shared($pdo, $locale);
        $knownQuery = $pdo->prepare(
            "SELECT component_key, source_hash FROM mod_multilingual_shared
             WHERE locale = :locale AND status = 'approved'"
        );
        $knownQuery->execute(['locale' => $locale]);
        $known = [];
        foreach ($knownQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $known[(string) $row['component_key']] = (string) $row['source_hash'];
        }
        $deltaSegments = [];
        foreach (($shared['segments'] ?? []) as $segment) {
            if (!is_array($segment) || !is_string($segment['key'] ?? null) || !is_string($segment['source_hash'] ?? null)) continue;
            $storedHash = $known[$segment['key']] ?? null;
            if (!is_string($storedHash) || !hash_equals($segment['source_hash'], $storedHash)) $deltaSegments[] = $segment;
        }
        if ($deltaSegments === []) continue;
        $shared['segments'] = $deltaSegments;
        $shared['delta'] = true;
        $bundle = [
            'format' => 'kaveh-translation-bundle',
            'schema' => 1,
            'source_locale' => 'fa-IR',
            'created_at' => gmdate(DATE_ATOM),
            'pending_count' => count($deltaSegments),
            'content_packages' => [],
            'shared_packages' => [$shared],
            'ai_ready' => true,
            'ai_instructions' => [
                'Translate every included shared segment into the fixed locale.',
                'These are global navigation, footer and site strings; translate each key once.',
                'Preserve every segment key, path, source string and source hash exactly.',
                'Return the same kaveh-translation-bundle structure with all translations completed.',
            ],
        ];
        $chunks = cms_multilingual_order_split_bundle($bundle);
        foreach ($chunks as $index => $chunk) {
            $sharedKeys = [];
            foreach (($chunk['shared_packages'][0]['segments'] ?? []) as $segment) {
                if (is_array($segment)) $sharedKeys[] = (string) ($segment['key'] ?? '') . ':' . (string) ($segment['source_hash'] ?? '');
            }
            $sharedFingerprint = hash('sha256', implode('|', $sharedKeys));
            $chunkHash = hash('sha256', json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $automationKey = 'multilingual-shared:' . $locale . ':' . $sharedFingerprint;
            $duplicate = false;
            $existingMultilingualOrders = cms_order_chatgpt_local_orders('multilingual');
            // Retire old generic shared-order names globally, even when their legacy
            // automation key differs from the current shared-string fingerprint.
            foreach ($existingMultilingualOrders as $legacySharedOrder) {
                $legacyStatus = (string) ($legacySharedOrder['status'] ?? '');
                if (!cms_multilingual_order_is_legacy_generic($legacySharedOrder)
                    || ($legacySharedOrder['order_kind'] ?? '') !== 'shared-strings'
                    || !in_array($locale, is_array($legacySharedOrder['target_locales'] ?? null) ? $legacySharedOrder['target_locales'] : [], true)
                    || !in_array($legacyStatus, ['queued', 'send_failed', 'pending', 'processing', 'needs_revision', 'delivery_received'], true)) {
                    continue;
                }
                $legacySharedId = (string) ($legacySharedOrder['order_id'] ?? '');
                $legacySharedDelivery = $legacySharedId !== ''
                    ? cms_order_chatgpt_local_path('deliveries', 'multilingual', $legacySharedId)
                    : '';
                if ($legacySharedDelivery !== '' && (is_link($legacySharedDelivery) || is_file($legacySharedDelivery))) {
                    $created[] = $legacySharedId;
                    $duplicate = true;
                    break;
                }
                $legacyRemotePresence = cms_multilingual_order_remote_presence($legacySharedOrder);
                if ($legacyRemotePresence === null) {
                    $failed[] = [
                        'order_id' => $legacySharedId,
                        'message' => 'وضعیت سفارش عمومی قدیمی اجزای مشترک در GitHub قابل تأیید نیست؛ سفارش جدید ساخته نشد.',
                    ];
                    $duplicate = true;
                    break;
                }
                if ($legacyRemotePresence) {
                    $created[] = $legacySharedId;
                    $duplicate = true;
                    break;
                }
                cms_multilingual_retire_unpublished_order(
                    $legacySharedOrder,
                    'سفارش عمومی قدیمی اجزای مشترک بدون انتشار یا تحویل معتبر بازنشسته شد.'
                );
            }
            if (!$duplicate) foreach ($existingMultilingualOrders as $existingOrder) {
                $existingStatus = (string) ($existingOrder['status'] ?? '');
                if (($existingOrder['automation_key'] ?? '') !== $automationKey
                    || in_array($existingStatus, ['completed', 'superseded', 'cancelled', 'rejected'], true)
                    || ($existingOrder['queue_status'] ?? '') === 'completed') {
                    continue;
                }
                $existingId = (string) ($existingOrder['order_id'] ?? '');
                $existingDeliveryPath = $existingId !== ''
                    ? cms_order_chatgpt_local_path('deliveries', 'multilingual', $existingId)
                    : '';
                if ($existingDeliveryPath !== '' && (is_link($existingDeliveryPath) || is_file($existingDeliveryPath))) {
                    $created[] = $existingId;
                    $duplicate = true;
                    break;
                }
                $queuedLocally = in_array($existingStatus, ['queued', 'send_failed'], true)
                    && !empty($existingOrder['local_outbox']);
                $publishedRemotely = false;
                if (in_array($existingStatus, ['pending', 'processing', 'needs_revision', 'delivery_received'], true)) {
                    $remotePresence = cms_multilingual_order_remote_presence($existingOrder);
                    if ($remotePresence === null) {
                        $failed[] = ['order_id' => $existingId, 'message' => 'وضعیت سفارش مشترک قبلی در GitHub قابل تأیید نیست؛ سفارش تکراری ساخته نشد.'];
                        $duplicate = true;
                        break;
                    }
                    $publishedRemotely = $remotePresence;
                    if (!$publishedRemotely && !$queuedLocally) {
                        cms_multilingual_retire_unpublished_order(
                            $existingOrder,
                            'سفارش مشترک محلی بدون انتشار تأییدشده با سفارش جدید جایگزین شد.'
                        );
                    }
                }
                if ($queuedLocally || $publishedRemotely) {
                    $created[] = $existingId;
                    $duplicate = true;
                    break;
                }
            }
            if ($duplicate) continue;
            $orderId = 'ml-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
            $order = [
                'schema_version' => 1,
                'module' => 'multilingual',
                'order_id' => $orderId,
                'internal_order_id' => $orderId,
                'request_id' => 'multilingual-join-' . $locale,
                'order_kind' => 'shared-strings',
                'package_type' => 'translation_bundle_request',
                'status' => 'open',
                'created_at' => gmdate(DATE_ATOM),
                'automation_key' => $automationKey,
                'chunk_index' => $index + 1,
                'chunk_count' => count($chunks),
                'target_locales' => [$locale],
                'pending_count' => (int) ($chunk['pending_count'] ?? 0),
                'bundle_sha256' => $chunkHash,
                'bundle' => $chunk,
            ];
            try {
                cms_order_chatgpt_submit_readable('multilingual', $orderId, $order, [
                    'title' => 'ترجمه مشترک · ' . $locale,
                    'instructions' => 'فقط رشته‌های مشترک بسته را به زبان مقصد ترجمه کن و شناسه‌ها و source hashها را بدون تغییر نگه دار.',
                ]);
                cms_order_chatgpt_update_local_order('multilingual', $orderId, [
                    'actor_id' => $actorId,
                    'automation_key' => $automationKey,
                    'target_locales' => [$locale],
                    'pending_count' => (int) ($chunk['pending_count'] ?? 0),
                    'bundle_sha256' => $chunkHash,
                    'order_kind' => 'shared-strings',
                ]);
                $created[] = $orderId;
            } catch (Throwable $exception) {
                $failed[] = ['order_id' => $orderId, 'message' => substr($exception->getMessage(), 0, 1000)];
            }
        }
    }
    return ['created' => $created, 'failed' => $failed];
}

/**
 * Queue a translation order for one published Persian item after its SEO is ready.
 * Each enabled target locale is included once; current translations are skipped.
 */
/** Detect the old non-localized public request IDs that predate per-locale orders. */
function cms_multilingual_order_is_legacy_generic(array $order): bool
{
    $requestId = $order['request_id'] ?? null;
    $filename = $order['remote_order_filename'] ?? null;
    return (is_string($requestId) && preg_match('/\\Amultilingual-[1-9][0-9]{0,8}\\z/D', $requestId) === 1)
        || (is_string($filename) && preg_match('/\\Amultilingual-[1-9][0-9]{0,8}\\.json\\z/D', $filename) === 1);
}

/** Return true only when the exact immutable order is confirmed in GitHub; null means the remote check failed. */
function cms_multilingual_order_remote_presence(array $order): ?bool
{
    if (cms_order_chatgpt_commit_is_valid($order['github_commit'] ?? null)) return true;
    $path = $order['order_path'] ?? null;
    if (!is_string($path) || $path === '') return false;
    try {
        $remote = cms_order_chatgpt_github_read_if_exists($path);
        if (!is_array($remote)) return false;
        $orderId = (string) ($order['order_id'] ?? '');
        $remoteId = (string) ($remote['internal_order_id'] ?? $remote['order_id'] ?? '');
        if ($orderId === '' || !hash_equals($orderId, $remoteId)
            || ($remote['module'] ?? null) !== 'multilingual'
            || !cms_order_chatgpt_remote_record_belongs_to_site($remote)) return null;
        return true;
    } catch (Throwable) {
        return null;
    }
}

/** Retire a stale local-only order without touching a remote copy or an existing delivery. */
function cms_multilingual_retire_unpublished_order(array $order, string $reason): bool
{
    $orderId = (string) ($order['order_id'] ?? '');
    $status = (string) ($order['status'] ?? '');
    if ($orderId === '' || !in_array($status, ['queued', 'send_failed', 'pending', 'processing', 'needs_revision', 'delivery_received'], true)) return false;
    if (cms_order_chatgpt_commit_is_valid($order['github_commit'] ?? null)
        || cms_multilingual_order_remote_presence($order) !== false) return false;
    $deliveryPath = cms_order_chatgpt_local_path('deliveries', 'multilingual', $orderId);
    if (is_link($deliveryPath) || is_file($deliveryPath)) return false;
    cms_order_chatgpt_update_local_order('multilingual', $orderId, [
        'status' => 'superseded',
        'local_outbox' => false,
        'status_note' => $reason,
    ]);
    $outboxPath = cms_order_chatgpt_private_root() . '/outbox/multilingual/' . $orderId . '.json';
    clearstatcache(true, $outboxPath);
    $outboxStat = @lstat($outboxPath);
    if (is_array($outboxStat) && (($outboxStat['mode'] & 0170000) === 0100000) && !is_link($outboxPath)) {
        @unlink($outboxPath);
    }
    return true;
}

/**
 * Only a locale-specific request may be reused. Generic legacy names are
 * retained for immutable published work but never assigned to a new locale order.
 */
function cms_multilingual_order_can_reuse_for_locale(array $order, string $locale): bool
{
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
        || ($order['order_kind'] ?? '') === 'shared-strings') {
        return false;
    }

    $targetLocales = is_array($order['target_locales'] ?? null)
        ? array_values(array_filter($order['target_locales'], 'is_string'))
        : [];
    if ($targetLocales !== [] && !in_array($locale, $targetLocales, true)) {
        return false;
    }

    $requestId = $order['request_id'] ?? null;
    if (!is_string($requestId) || $requestId === '' || cms_multilingual_order_is_legacy_generic($order)) {
        return false;
    }

    $prefix = cms_order_chatgpt_readable_order_prefix('multilingual', $requestId);
    if ($prefix === 'multilingual' || $prefix === 'multilingual-join'
        || str_starts_with($prefix, 'multilingual-join-')) {
        return false;
    }
    return hash_equals('multilingual-' . $locale, $prefix);
}

function cms_multilingual_create_auto_chatgpt_orders_for_content_unlocked(PDO $pdo, string $contentId, int $actorId): array
{
    $moduleState = function_exists('cms_module_state_read') ? cms_module_state_read() : [];
    $moduleManifest = function_exists('cms_module_manifest') ? cms_module_manifest('multilingual') : [];
    if (($moduleState['multilingual']['status'] ?? '') !== 'active'
        || !is_string($moduleState['multilingual']['version'] ?? null)
        || !is_string($moduleManifest['version'] ?? null)
        || !hash_equals((string) $moduleManifest['version'], (string) $moduleState['multilingual']['version'])) {
        return ['status' => 'multilingual-module-not-ready', 'created' => [], 'failed' => []];
    }
    if ($actorId < 1 || !cms_content_json_id_is_valid($contentId)) {
        throw new InvalidArgumentException('شناسه محتوا یا مدیر سفارش ترجمه معتبر نیست.');
    }
    $sourceQuery = $pdo->prepare(
        "SELECT public_id, content_type, title, slug, excerpt, source_hash, status,
                seo_title, seo_description, seo_keyword
         FROM content_items WHERE public_id = :id LIMIT 1"
    );
    $sourceQuery->execute(['id' => $contentId]);
    $source = $sourceQuery->fetch(PDO::FETCH_ASSOC);
    if (!is_array($source) || ($source['status'] ?? '') !== 'published') {
        return ['status' => 'not-published', 'created' => [], 'failed' => []];
    }
    if (!in_array(($source['content_type'] ?? ''), ['page', 'article'], true)) {
        return ['status' => 'ignored-content-type', 'created' => [], 'failed' => []];
    }
    if (!cms_multilingual_content_seo_ready($source)) {
        return ['status' => 'waiting-for-seo', 'created' => [], 'failed' => []];
    }

    $locales = array_values(array_map('strval', $pdo->query(
        'SELECT locale FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale'
    )->fetchAll(PDO::FETCH_COLUMN)));
    if ($locales === []) return ['status' => 'no-enabled-target-languages', 'created' => [], 'failed' => []];

    $sourceMetaHash = cms_multilingual_source_metadata_hash($source);
    $currentLookup = $pdo->prepare(
        "SELECT source_hash, source_meta_hash, status, equivalence_verified
         FROM mod_multilingual_entries
         WHERE source_content_id = :id AND locale = :locale LIMIT 1"
    );
    $existingOrders = cms_order_chatgpt_local_orders('multilingual');
    foreach ($existingOrders as $existingIndex => $existingOrder) {
        if (($existingOrder['content_id'] ?? '') === $contentId
            && cms_multilingual_order_is_legacy_generic($existingOrder)
            && cms_multilingual_retire_unpublished_order(
                $existingOrder,
                'شناسه عمومی قدیمی به سفارش‌های مستقل هر زبان مهاجرت داده شد.'
            )) {
            $existingOrders[$existingIndex]['status'] = 'superseded';
            $existingOrders[$existingIndex]['local_outbox'] = false;
        }
    }
    $usedExistingOrderIds = [];
    $created = [];
    $failed = [];
    $localeResults = [];

    foreach ($locales as $locale) {
        $legacyCoverage = false;
        $legacyDeliveryPending = false;
        $legacyRemoteUnknown = false;
        foreach ($existingOrders as $legacyOrder) {
            if (!cms_multilingual_order_is_legacy_generic($legacyOrder)
                || ($legacyOrder['content_id'] ?? '') !== $contentId
                || !in_array($locale, is_array($legacyOrder['target_locales'] ?? null) ? $legacyOrder['target_locales'] : [], true)
                || !in_array(($legacyOrder['status'] ?? ''), ['pending', 'processing', 'needs_revision', 'delivery_received'], true)) {
                continue;
            }
            $legacyId = (string) ($legacyOrder['order_id'] ?? '');
            if ($legacyId !== '') {
                $legacyDeliveryPath = cms_order_chatgpt_local_path('deliveries', 'multilingual', $legacyId);
                if (is_link($legacyDeliveryPath) || is_file($legacyDeliveryPath)) {
                    $legacyDeliveryPending = true;
                    break;
                }
            }
            $legacyRemotePresence = cms_multilingual_order_remote_presence($legacyOrder);
            if ($legacyRemotePresence === null) {
                $legacyRemoteUnknown = true;
                break;
            }
            if ($legacyRemotePresence
                && (($legacyOrder['source_hash'] ?? '') === '' || hash_equals((string) $source['source_hash'], (string) $legacyOrder['source_hash']))) {
                $legacyCoverage = true;
                break;
            }
            if (!$legacyRemotePresence) {
                cms_multilingual_retire_unpublished_order(
                    $legacyOrder,
                    'سفارش عمومی قدیمی بدون انتشار یا تحویل معتبر بازنشسته شد.'
                );
            }
        }
        if ($legacyDeliveryPending) {
            $localeResults[$locale] = 'legacy-delivery-awaiting-import';
            continue;
        }
        if ($legacyRemoteUnknown) {
            $failed[] = ['locale' => $locale, 'message' => 'وضعیت سفارش عمومی قدیمی در GitHub قابل تأیید نیست؛ سفارش تکراری ساخته نشد.'];
            $localeResults[$locale] = 'legacy-order-state-unverified';
            continue;
        }
        if ($legacyCoverage) {
            $localeResults[$locale] = 'legacy-order-already-published';
            continue;
        }
        $currentLookup->execute(['id' => $contentId, 'locale' => $locale]);
        $existingTranslation = $currentLookup->fetch(PDO::FETCH_ASSOC);
        if (is_array($existingTranslation)
            && ($existingTranslation['status'] ?? '') === 'published'
            && (int) ($existingTranslation['equivalence_verified'] ?? 0) === 1
            && is_string($existingTranslation['source_hash'] ?? null)
            && hash_equals((string) $source['source_hash'], (string) $existingTranslation['source_hash'])
            && is_string($existingTranslation['source_meta_hash'] ?? null)
            && hash_equals($sourceMetaHash, (string) $existingTranslation['source_meta_hash'])) {
            $localeResults[$locale] = 'already-translated';
            continue;
        }

        $package = cms_multilingual_export_package($pdo, $contentId, $locale);
        if (($package['segments'] ?? []) === [] && ($package['metadata_segments'] ?? []) === []) {
            // A non-translatable source change can rebuild translated HTML from approved memory without an AI order.
            cms_multilingual_import_and_store($pdo, $package);
            cms_multilingual_publish_entry($pdo, $contentId, $locale, $actorId, true);
            $localeResults[$locale] = 'rebuilt-from-memory';
            continue;
        }

        // Every automatic request represents exactly one source-content/target-locale pair.
        // This keeps five published pages × two enabled locales as ten independent orders.
        $bundle = [
            'format' => 'kaveh-translation-bundle',
            'schema' => 2,
            'source_locale' => 'fa-IR',
            'created_at' => gmdate(DATE_ATOM),
            'pending_count' => 1,
            'content_packages' => [$package],
            'shared_packages' => [],
            'ai_ready' => true,
            'ai_instructions' => [
                'Translate this one source content package into its fixed target.locale.',
                'This order contains exactly one source-content/target-locale pair. Do not add, omit or combine other pages or languages.',
                'Translate only the body segments and metadata fields explicitly listed in the delta package; preserve all other approved target metadata exactly.',
                'Preserve every source identifier, path, source string, source hash, metadata_sha256 and structural field exactly.',
                'Preserve technical abbreviations and polymer codes such as LDPE and LLDPE exactly in Latin letters.',
                'Return the same kaveh-translation-bundle structure with every required translation completed.',
            ],
        ];
        try {
            $chunks = cms_multilingual_order_split_bundle($bundle);
        } catch (Throwable $exception) {
            $failed[] = ['locale' => $locale, 'message' => substr($exception->getMessage(), 0, 1000)];
            continue;
        }

        foreach ($chunks as $index => $chunk) {
            $chunkKey = 'multilingual:' . $contentId . ':' . $locale . ':' . hash(
                'sha256',
                (string) $source['source_hash'] . '|' . $sourceMetaHash . '|' . $locale
            ) . ':' . ($index + 1);

            $matchingOrder = null;
            $matchingDeliveryPending = false;
            $matchingRemoteUnknown = false;
            foreach ($existingOrders as $existingOrder) {
                $matchingId = (string) ($existingOrder['order_id'] ?? '');
                if ($matchingId === '' || isset($usedExistingOrderIds[$matchingId])
                    || ($existingOrder['automation_key'] ?? '') !== $chunkKey
                    || ($existingOrder['content_id'] ?? '') !== $contentId
                    || !in_array($locale, is_array($existingOrder['target_locales'] ?? null) ? $existingOrder['target_locales'] : [], true)) continue;
                $matchingStatus = (string) ($existingOrder['status'] ?? '');
                $matchingDeliveryPath = cms_order_chatgpt_local_path('deliveries', 'multilingual', $matchingId);
                if (is_link($matchingDeliveryPath)) {
                    $matchingRemoteUnknown = true;
                    break;
                }
                if (is_file($matchingDeliveryPath)) {
                    $matchingOrder = $existingOrder;
                    $matchingDeliveryPending = true;
                    break;
                }
                $matchingIsQueued = in_array($matchingStatus, ['queued', 'send_failed'], true)
                    && !empty($existingOrder['local_outbox']);
                $matchingRemotePresence = in_array($matchingStatus, ['pending', 'processing', 'needs_revision', 'delivery_received'], true)
                    ? cms_multilingual_order_remote_presence($existingOrder)
                    : false;
                if ($matchingRemotePresence === null) {
                    $matchingRemoteUnknown = true;
                    break;
                }
                $matchingIsRemote = $matchingRemotePresence === true;
                if (!$matchingIsRemote && !$matchingIsQueued
                    && in_array($matchingStatus, ['pending', 'processing', 'needs_revision'], true)) {
                    cms_multilingual_retire_unpublished_order(
                        $existingOrder,
                        'سفارش محلی بدون انتشار تأییدشده برای بازسازی صف بازنشسته شد.'
                    );
                }
                if ($matchingIsQueued || $matchingIsRemote) {
                    $matchingOrder = $existingOrder;
                    break;
                }
            }
            if ($matchingRemoteUnknown) {
                $failed[] = ['locale' => $locale, 'message' => 'وضعیت سفارش قبلی در GitHub قابل تأیید نیست؛ سفارش تکراری ساخته نشد.'];
                $localeResults[$locale] = 'order-state-unverified';
                continue;
            }
            if (is_array($matchingOrder)) {
                $orderId = (string) $matchingOrder['order_id'];
                $created[] = $orderId;
                $usedExistingOrderIds[$orderId] = true;
                $localeResults[$locale] = $matchingDeliveryPending ? 'delivery-awaiting-import' : 'already-queued';
                continue;
            }

            // An identical order already being processed remotely is immutable;
            // recognize it as coverage without replacing it or creating a duplicate.
            $processingOrder = null;
            foreach ($existingOrders as $existingOrder) {
                $processingId = (string) ($existingOrder['order_id'] ?? '');
                if ($processingId === '' || isset($usedExistingOrderIds[$processingId])
                    || ($existingOrder['content_id'] ?? '') !== $contentId
                    || ($existingOrder['automation_key'] ?? '') !== $chunkKey
                    || ($existingOrder['status'] ?? '') !== 'processing'
                    || cms_multilingual_order_remote_presence($existingOrder) !== true
                    || !in_array($locale, is_array($existingOrder['target_locales'] ?? null) ? $existingOrder['target_locales'] : [], true)) {
                    continue;
                }
                $processingDeliveryPath = cms_order_chatgpt_local_path('deliveries', 'multilingual', $processingId);
                if (is_link($processingDeliveryPath) || is_file($processingDeliveryPath)) continue;
                $processingOrder = $existingOrder;
                break;
            }
            if (is_array($processingOrder)) {
                $orderId = (string) $processingOrder['order_id'];
                $created[] = $orderId;
                $usedExistingOrderIds[$orderId] = true;
                $localeResults[$locale] = 'already-processing';
                continue;
            }

            // Reuse only a matching locale-specific order. Legacy bundled requests
            // are never rewritten; a returned delivery must be imported first.
            $replaceable = null;
            $replaceableRemoteUnknown = false;
            foreach ($existingOrders as $existingOrder) {
                $existingId = (string) ($existingOrder['order_id'] ?? '');
                $existingStatus = (string) ($existingOrder['status'] ?? '');
                if ($existingId === '' || isset($usedExistingOrderIds[$existingId])
                    || ($existingOrder['content_id'] ?? '') !== $contentId
                    || !cms_multilingual_order_can_reuse_for_locale($existingOrder, $locale)
                    || !in_array($existingStatus, ['queued', 'send_failed', 'pending', 'needs_revision', 'delivery_received'], true)
                    || (in_array($existingStatus, ['queued', 'send_failed'], true) && empty($existingOrder['local_outbox']))) {
                    continue;
                }
                $deliveryPath = cms_order_chatgpt_local_path('deliveries', 'multilingual', $existingId);
                if (is_link($deliveryPath)) {
                    $replaceableRemoteUnknown = true;
                    break;
                }
                if (is_file($deliveryPath)) continue;
                if (in_array($existingStatus, ['pending', 'needs_revision', 'delivery_received'], true)) {
                    $replaceablePresence = cms_multilingual_order_remote_presence($existingOrder);
                    if ($replaceablePresence === null) {
                        $replaceableRemoteUnknown = true;
                        break;
                    }
                    if (!$replaceablePresence) {
                        cms_multilingual_retire_unpublished_order(
                            $existingOrder,
                            'سفارش locale قدیمی بدون انتشار تأییدشده برای بازسازی صف بازنشسته شد.'
                        );
                        continue;
                    }
                }
                $replaceable = $existingOrder;
                break;
            }
            if ($replaceableRemoteUnknown) {
                $failed[] = ['locale' => $locale, 'message' => 'وضعیت سفارش قبلی در GitHub قابل تأیید نیست؛ سفارش جدید ساخته نشد.'];
                $localeResults[$locale] = 'replaceable-order-state-unverified';
                continue;
            }

            $orderId = is_array($replaceable)
                ? (string) $replaceable['order_id']
                : 'ml-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
            $chunkJson = json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $bundleHash = hash('sha256', $chunkJson);
            $order = [
                'schema_version' => 1,
                'module' => 'multilingual',
                'order_id' => $orderId,
                'internal_order_id' => $orderId,
                'package_type' => 'translation_bundle_request',
                'status' => 'open',
                'created_at' => is_array($replaceable) ? (string) ($replaceable['created_at'] ?? gmdate(DATE_ATOM)) : gmdate(DATE_ATOM),
                'automation_key' => $chunkKey,
                'chunk_index' => $index + 1,
                'chunk_count' => count($chunks),
                'target_locales' => [$locale],
                'pending_count' => (int) ($chunk['pending_count'] ?? 1),
                'bundle_sha256' => $bundleHash,
                'bundle' => $chunk,
            ];
            if (!is_array($replaceable)) {
                $order['request_id'] = 'multilingual-' . $locale;
            } elseif (is_string($replaceable['request_id'] ?? null) && $replaceable['request_id'] !== '') {
                $order['request_id'] = $replaceable['request_id'];
            }
            $task = [
                'title' => 'ترجمه محتوا · ' . (string) $source['title'] . ' · ' . $locale,
                'instructions' => 'این سفارش فقط برای همین برگه و همین زبان مقصد است. متن، ساختار و همه فیلدهای سئو را فقط برای همین بسته ترجمه کن؛ شناسه‌ها و source hashها نباید تغییر کنند.',
            ];
            try {
                if (is_array($replaceable)) {
                    cms_order_chatgpt_queue_existing_order_update('multilingual', $orderId, $order, $task);
                    cms_order_chatgpt_update_local_order('multilingual', $orderId, [
                        'source_meta_hash' => $sourceMetaHash,
                        'content_title' => (string) $source['title'],
                    ]);
                } else {
                    cms_order_chatgpt_submit_readable('multilingual', $orderId, $order, $task);
                    cms_order_chatgpt_update_local_order('multilingual', $orderId, [
                        'actor_id' => $actorId,
                        'automation_key' => $chunkKey,
                        'content_id' => $contentId,
                        'content_title' => (string) $source['title'],
                        'source_hash' => (string) $source['source_hash'],
                        'source_meta_hash' => $sourceMetaHash,
                        'target_locales' => [$locale],
                        'pending_count' => (int) ($chunk['pending_count'] ?? 1),
                        'bundle_sha256' => $bundleHash,
                        'chunk_index' => $index + 1,
                        'chunk_count' => count($chunks),
                    ]);
                }
                $created[] = $orderId;
                $usedExistingOrderIds[$orderId] = true;
                $localeResults[$locale] = 'order-created';
            } catch (Throwable $exception) {
                $failed[] = ['locale' => $locale, 'order_id' => $orderId, 'message' => substr($exception->getMessage(), 0, 1000)];
            }
        }
    }

    return [
        'status' => $failed === [] ? 'translation-orders-checked' : 'translation-orders-partially-failed',
        'created' => array_values(array_unique($created)),
        'failed' => $failed,
        'locale_results' => $localeResults,
        'order_count' => count(array_unique($created)),
    ];
}

/**
 * Ensure a returned translation bundle contains every source package and
 * shared segment from the immutable local request. Translation fields may
 * change; source identities and source fingerprints may not.
 */
function cms_multilingual_delivery_matches_order_bundle(array $requested, array $delivered): bool
{
    foreach (['format', 'schema', 'source_locale'] as $field) {
        if (($requested[$field] ?? null) !== ($delivered[$field] ?? null)) return false;
    }
    if (($requested['format'] ?? null) !== 'kaveh-translation-bundle'
        || !in_array(($requested['schema'] ?? null), [1, 2], true)
        || ($requested['source_locale'] ?? null) !== 'fa-IR') return false;

    $contentIdentity = static function (array $packages): array|false {
        if (!array_is_list($packages)) return false;
        $identity = [];
        foreach ($packages as $package) {
            if (!is_array($package) || ($package['format'] ?? null) !== 'kaveh-translation-package'
                || !in_array(($package['schema'] ?? null), [1, 2, 3], true)
                || !is_array($package['source'] ?? null)
                || !is_array($package['target'] ?? null)
                || !is_string($package['source']['content_id'] ?? null)
                || !is_string($package['target']['locale'] ?? null)
                || !is_array($package['segments'] ?? null) || !array_is_list($package['segments'])
                || $package['source']['content_id'] === '' || $package['target']['locale'] === '') return false;
            $key = $package['source']['content_id'] . "\\0" . $package['target']['locale'];
            if (isset($identity[$key])) return false;
            $source = $package['source'];
            $sort = static function (&$value) use (&$sort): void {
                if (!is_array($value)) return;
                if (!array_is_list($value)) ksort($value);
                foreach ($value as &$child) $sort($child);
                unset($child);
            };
            $sort($source);
            $segmentIdentity = [];
            $seenSegmentIds = [];
            foreach (($package['segments'] ?? []) as $segment) {
                if (!is_array($segment)
                    || !is_string($segment['id'] ?? null)
                    || !is_string($segment['path'] ?? null)
                    || !is_string($segment['source'] ?? null)
                    || isset($seenSegmentIds[$segment['id']])) return false;
                $seenSegmentIds[$segment['id']] = true;
                $segmentIdentity[] = [
                    'id' => $segment['id'],
                    'path' => $segment['path'],
                    'source' => $segment['source'],
                ];
            }
            usort($segmentIdentity, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
            $metadataIdentity = [];
            $seenMetadataFields = [];
            $metadataSegments = $package['metadata_segments'] ?? [];
            if (!is_array($metadataSegments) || !array_is_list($metadataSegments)
                || (($package['schema'] ?? null) === 3
                    && (($package['delta_segments_only'] ?? null) !== true || !array_key_exists('metadata_segments', $package)))) return false;
            foreach ($metadataSegments as $metadataSegment) {
                if (!is_array($metadataSegment)
                    || !is_string($metadataSegment['id'] ?? null)
                    || !is_string($metadataSegment['field'] ?? null)
                    || !is_string($metadataSegment['source'] ?? null)
                    || !is_string($metadataSegment['source_hash'] ?? null)
                    || $metadataSegment['id'] !== 'meta_' . $metadataSegment['field']
                    || !hash_equals(hash('sha256', $metadataSegment['source']), $metadataSegment['source_hash'])
                    || isset($seenMetadataFields[$metadataSegment['field']])) return false;
                $seenMetadataFields[$metadataSegment['field']] = true;
                $metadataIdentity[] = [
                    'id' => $metadataSegment['id'],
                    'field' => $metadataSegment['field'],
                    'source' => $metadataSegment['source'],
                    'source_hash' => $metadataSegment['source_hash'],
                ];
            }
            usort($metadataIdentity, static fn (array $a, array $b): int => strcmp($a['field'], $b['field']));
            $identity[$key] = json_encode([
                'format' => $package['format'],
                'schema' => $package['schema'],
                'source' => $source,
                'delta_segments_only' => ($package['delta_segments_only'] ?? false) === true,
                'segments' => $segmentIdentity,
                'metadata_segments' => $metadataIdentity,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        ksort($identity);
        return $identity;
    };

    $sharedIdentity = static function (array $packages): array|false {
        if (!array_is_list($packages)) return false;
        $identity = [];
        foreach ($packages as $package) {
            if (!is_array($package) || ($package['format'] ?? null) !== 'kaveh-shared-translation-package'
                || ($package['schema'] ?? null) !== 1 || ($package['source_locale'] ?? null) !== 'fa-IR'
                || !is_string($package['target_locale'] ?? null)
                || !is_array($package['segments'] ?? null) || !array_is_list($package['segments'])) return false;
            $locale = $package['target_locale'];
            foreach ($package['segments'] as $segment) {
                if (!is_array($segment) || !is_string($segment['key'] ?? null)
                    || !is_string($segment['id'] ?? null) || !is_string($segment['source'] ?? null)
                    || !is_string($segment['source_hash'] ?? null)) return false;
                $key = $locale . "\\0" . $segment['key'];
                if (isset($identity[$key])) return false;
                $identity[$key] = [
                    'format' => $package['format'],
                    'schema' => $package['schema'],
                    'source_locale' => $package['source_locale'],
                    'id' => $segment['id'],
                    'source' => $segment['source'],
                    'source_hash' => $segment['source_hash'],
                ];
            }
        }
        ksort($identity);
        return $identity;
    };

    $requestedContent = $contentIdentity($requested['content_packages'] ?? []);
    $deliveredContent = $contentIdentity($delivered['content_packages'] ?? []);
    $requestedShared = $sharedIdentity($requested['shared_packages'] ?? []);
    $deliveredShared = $sharedIdentity($delivered['shared_packages'] ?? []);
    if (!is_array($requestedContent) || !is_array($deliveredContent)
        || !is_array($requestedShared) || !is_array($deliveredShared)
        || ($requestedContent === [] && $requestedShared === [])
        || $requestedContent !== $deliveredContent || $requestedShared !== $deliveredShared) return false;

    // Schema 3 orders may alter only metadata fields explicitly included in
    // metadata_segments. All other previously approved target metadata is immutable.
    $requestedByKey = [];
    foreach ($requested['content_packages'] as $package) {
        $requestedByKey[(string) $package['source']['content_id'] . "\\0" . (string) $package['target']['locale']] = $package;
    }
    foreach ($delivered['content_packages'] as $package) {
        if (($package['schema'] ?? null) !== 3) continue;
        $key = (string) $package['source']['content_id'] . "\\0" . (string) $package['target']['locale'];
        $original = $requestedByKey[$key] ?? null;
        if (!is_array($original)) return false;
        $changedFields = [];
        foreach (($original['metadata_segments'] ?? []) as $metadataSegment) {
            $changedFields[(string) ($metadataSegment['field'] ?? '')] = true;
        }
        foreach (['title', 'slug', 'excerpt', 'seo_title', 'seo_description', 'seo_keyword'] as $field) {
            $originalValue = $original['target'][$field] ?? '';
            $deliveredValue = $package['target'][$field] ?? '';
            if (isset($changedFields[$field])) {
                if (!is_string($deliveredValue) || trim($deliveredValue) === '') return false;
            } elseif ($deliveredValue !== $originalValue) {
                return false;
            }
        }
        // Once a translated category has been approved, a body-only update
        // cannot silently change its name, slug or source-category mapping.
        if (trim((string) ($original['target']['category'] ?? '')) !== '') {
            foreach (['category', 'category_slug', 'source_category_id'] as $field) {
                if (($package['target'][$field] ?? null) !== ($original['target'][$field] ?? null)) return false;
            }
        }
    }
    return true;
}

function cms_order_chatgpt_import_multilingual(): array
{
    $sync = cms_order_chatgpt_sync_module('multilingual');
    $imported = [];
    $ignored = $sync['ignored'] ?? [];
    $failures = [];
    $deferred = [];
    foreach ($sync['deliveries'] ?? [] as $orderId) {
        try {
            $localOrderPath = cms_order_chatgpt_local_path('orders', 'multilingual', (string) $orderId);
            $localOrder = cms_order_chatgpt_json_read($localOrderPath);
            if (($localOrder['status'] ?? '') === 'completed') continue;
            $delivery = cms_order_chatgpt_local_delivery('multilingual', (string) $orderId);
            if (($delivery['schema_version'] ?? null) !== 1
                || ($delivery['module'] ?? null) !== 'multilingual'
                || ($delivery['order_id'] ?? null) !== $orderId
                || (isset($delivery['internal_order_id']) && $delivery['internal_order_id'] !== $orderId)
                || (isset($delivery['request_id']) && $delivery['request_id'] !== ($localOrder['request_id'] ?? null))
                || ($delivery['package_type'] ?? '') !== 'delivery'
                || ($delivery['delivery_type'] ?? '') !== 'multilingual_translation_bundle'
                || ($delivery['status'] ?? '') !== 'ready'
                || !is_array($delivery['bundle'] ?? null)
                || ($delivery['bundle']['format'] ?? null) !== 'kaveh-translation-bundle'
                || !in_array(($delivery['bundle']['schema'] ?? null), [1, 2], true)
                || ($delivery['bundle']['source_locale'] ?? null) !== 'fa-IR'
                || !is_string($delivery['source_bundle_sha256'] ?? null)
                || !hash_equals((string) ($localOrder['bundle_sha256'] ?? ''), $delivery['source_bundle_sha256'])
                || !is_array($localOrder['bundle'] ?? null)
                || !cms_multilingual_delivery_matches_order_bundle($localOrder['bundle'], $delivery['bundle'])) {
                throw new InvalidArgumentException('ساختار یا شناسه بسته تحویل ترجمه با سفارش اصلی مطابقت ندارد.');
            }
            $actorId = (int) ($localOrder['actor_id'] ?? 0);
            if ($actorId < 1) throw new RuntimeException('مدیر ثبت‌کننده سفارش برای ثبت ممیزی پیدا نشد.');
            $result = cms_multilingual_import_bundle(cms_auth_db(), $delivery['bundle'], $actorId);
            $remoteOrderPath = cms_order_chatgpt_remote_order_path('multilingual', 'orders', (string) $orderId, $localOrder);
            try {
                $remoteOrder = cms_order_chatgpt_github_read($remoteOrderPath);
                $remoteOrder['status'] = 'received';
                $remoteOrder['queue_status'] = 'completed';
                $remoteOrder['received_at'] = gmdate(DATE_ATOM);
                cms_order_chatgpt_github_write($remoteOrderPath, $remoteOrder, 'Complete multilingual translation order ' . $orderId);
            } catch (Throwable $remoteError) {
                error_log('Multilingual remote order status update deferred: ' . get_class($remoteError));
            }
            cms_order_chatgpt_mark_completed('multilingual', (string) $orderId, $result);
            $imported[] = $orderId;
        } catch (Throwable $exception) {
            $note = substr($exception->getMessage(), 0, 1500);
            $failures[] = ['order_id' => (string) $orderId, 'type' => get_class($exception), 'message' => $note];
            if ($exception instanceof InvalidArgumentException || $exception instanceof DomainException) {
                try {
                cms_order_chatgpt_update_local_order('multilingual', (string) $orderId, [
                    'status' => 'needs_revision',
                    'status_note' => $note,
                ]);
                $revisionOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', (string) $orderId));
                cms_order_chatgpt_github_write(
                    cms_order_chatgpt_remote_order_path('multilingual', 'status', (string) $orderId, $revisionOrder),
                    ['schema_version' => 1, 'module' => 'multilingual', 'order_id' => $orderId, 'status' => 'needs_revision', 'updated_at' => gmdate(DATE_ATOM), 'note' => $note],
                    'Request revision for multilingual order ' . $orderId
                );
                } catch (Throwable $statusError) {
                    error_log('Multilingual needs-revision status could not be saved: ' . get_class($statusError));
                }
                $ignored[] = $orderId;
            } else {
                $deferred[] = $orderId;
                error_log('Multilingual delivery import deferred: ' . get_class($exception) . ' / ' . $note);
            }
        }
    }
    return ['imported' => $imported, 'ignored' => $ignored, 'deferred' => $deferred, 'ignored_statuses' => $sync['ignored_statuses'] ?? [], 'statuses' => $sync['statuses'] ?? [], 'sync_errors' => $sync['errors'] ?? [], 'failures' => $failures];
}

/**
 * Serialize automated translation-order deduplication and submission.
 * The lock spans lookup plus remote creation, preventing two concurrent
 * content events/workers from both passing the same automation-key check.
 */
function cms_multilingual_with_automation_order_lock(callable $callback): array
{
    cms_order_chatgpt_storage_bootstrap();
    $lockPath = cms_order_chatgpt_private_root() . DIRECTORY_SEPARATOR . 'multilingual-automation.lock';
    if (is_link($lockPath)) throw new RuntimeException('قفل سفارش خودکار ترجمه معتبر نیست.');
    $handle = @fopen($lockPath, 'c+b');
    if (!is_resource($handle)) throw new RuntimeException('قفل سفارش خودکار ترجمه ساخته نشد.');
    if (PHP_OS_FAMILY !== 'Windows') @chmod($lockPath, 0600);
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        throw new RuntimeException('قفل سفارش خودکار ترجمه در دسترس نیست.');
    }
    try {
        $result = $callback();
        if (!is_array($result)) throw new RuntimeException('نتیجه صف سفارش خودکار ترجمه معتبر نیست.');
        return $result;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function cms_multilingual_create_auto_shared_chatgpt_orders(PDO $pdo, int $actorId): array
{
    return cms_multilingual_with_automation_order_lock(
        static fn(): array => cms_multilingual_create_auto_shared_chatgpt_orders_unlocked($pdo, $actorId)
    );
}

function cms_multilingual_create_auto_chatgpt_orders_for_content(PDO $pdo, string $contentId, int $actorId): array
{
    return cms_multilingual_with_automation_order_lock(
        static fn(): array => cms_multilingual_create_auto_chatgpt_orders_for_content_unlocked($pdo, $contentId, $actorId)
    );
}
