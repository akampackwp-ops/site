<?php
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/app/order_chatgpt.php';
require_once dirname(__DIR__, 2) . '/translation_service.php';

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
                    'pending_count' => count($segmentChunk),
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
function cms_multilingual_create_auto_shared_chatgpt_orders_unlocked(PDO $pdo, int $actorId, ?array $targetLocales = null): array
{
    if ($actorId < 1) throw new InvalidArgumentException('شناسه مدیر سفارش ترجمه مشترک معتبر نیست.');
    if (!cms_multilingual_site_seo_ready($pdo)) {
        return ['status' => 'waiting-for-seo', 'created' => [], 'failed' => []];
    }
    $locales = $pdo->query(
        'SELECT locale FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale'
    )->fetchAll(PDO::FETCH_COLUMN);
    if ($targetLocales !== null) {
        $targetSet = [];
        foreach ($targetLocales as $targetLocale) {
            if (is_string($targetLocale) && preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $targetLocale) === 1) {
                $targetSet[$targetLocale] = true;
            }
        }
        $locales = array_values(array_filter($locales, static fn($value): bool => isset($targetSet[(string)$value])));
    }
    $created = [];
    $failed = [];
    foreach ($locales as $localeValue) {
        $locale = (string)$localeValue;
        try {
            $shared = cms_multilingual_export_shared($pdo, $locale);
            $knownQuery = $pdo->prepare(
                "SELECT component_key, source_hash, translation FROM mod_multilingual_shared
                 WHERE locale = :locale AND status = 'approved'"
            );
            $knownQuery->execute(['locale' => $locale]);
            $known = [];
            foreach ($knownQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $known[(string)$row['component_key']] = [
                    'source_hash' => (string)$row['source_hash'],
                    'translation' => (string)($row['translation'] ?? ''),
                ];
            }
            $delta = [];
            foreach (($shared['segments'] ?? []) as $segment) {
                if (!is_array($segment) || !is_string($segment['key'] ?? null)
                    || !is_string($segment['source_hash'] ?? null) || !is_string($segment['source'] ?? null)) continue;
                $stored = $known[$segment['key']] ?? null;
                $copiedSource = is_array($stored)
                    && cms_multilingual_translation_is_source_copy(
                        (string) $segment['source'],
                        (string) $stored['translation'],
                        $locale
                    );
                $invalidStoredTranslation = is_array($stored)
                    && (!cms_multilingual_target_translation_is_valid((string) $stored['translation'], $locale)
                        || !cms_multilingual_translation_preserves_protected_tokens(
                            (string) $segment['source'],
                            (string) $stored['translation'],
                            $locale
                        ));
                if (!is_array($stored) || !hash_equals($segment['source_hash'], (string)$stored['source_hash'])
                    || $copiedSource || $invalidStoredTranslation) {
                    $delta[] = $segment;
                }
            }
            if ($delta === []) continue;
            $shared['segments'] = $delta;
            $shared['delta'] = true;
            $result = cms_multilingual_queue_locale_join_bundle($locale, [], [$shared], $actorId);
            if (is_string($result['order_id'] ?? null) && $result['order_id'] !== '') $created[] = $result['order_id'];
            foreach (($result['failed'] ?? []) as $failure) if (is_array($failure)) $failed[] = $failure + ['locale' => $locale, 'order_kind' => 'shared-strings'];
        } catch (Throwable $exception) {
            $failed[] = ['locale' => $locale, 'order_kind' => 'shared-strings', 'message' => substr($exception->getMessage(), 0, 1000)];
        }
    }
    return ['created' => array_values(array_unique($created)), 'failed' => $failed];
}


/** A saved editor audit is valid only for the exact current content and metadata revision. */
function cms_multilingual_order_is_legacy_generic(array $order): bool
{
    $requestId = $order['request_id'] ?? null;
    $filename = $order['remote_order_filename'] ?? null;
    return (is_string($requestId) && preg_match('/\Amultilingual-[1-9][0-9]{0,8}\z/D', $requestId) === 1)
        || (is_string($filename) && preg_match('/\Amultilingual-[1-9][0-9]{0,8}\.json\z/D', $filename) === 1);
}

/**
 * Load the canonical immutable source bundle for a sent multilingual order.
 * Local order indexes intentionally contain only lifecycle metadata; the full
 * bundle lives in GitHub and must be identity/hash-verified before reuse.
 */
function cms_multilingual_order_immutable_bundle(array $order): array
{
    $orderId = $order['order_id'] ?? null;
    $filename = $order['remote_order_filename'] ?? null;
    $requestId = $order['request_id'] ?? null;
    if (!is_string($orderId) || !cms_order_chatgpt_id_valid($orderId)
        || !is_string($filename) || $filename === ''
        || !is_string($requestId) || $requestId === ''
        || $filename !== $requestId . '.json') {
        throw new InvalidArgumentException('شناسه و نام فایل سفارش مرجع برای بازیابی بسته معتبر نیست.');
    }
    $expectedPath = cms_order_chatgpt_remote_directory('multilingual', 'orders') . '/' . $filename;
    if (($order['order_path'] ?? null) !== $expectedPath) {
        throw new InvalidArgumentException('مسیر سفارش مرجع با نام فایل immutable آن مطابقت ندارد.');
    }
    $remote = cms_order_chatgpt_github_read($expectedPath);
    $remoteId = $remote['internal_order_id'] ?? $remote['order_id'] ?? null;
    $bundle = $remote['bundle'] ?? null;
    $bundleSha = $remote['bundle_sha256'] ?? null;
    if (($remote['module'] ?? null) !== 'multilingual'
        || ($remote['order_id'] ?? null) !== $orderId
        || ($remote['internal_order_id'] ?? null) !== $orderId
        || $remoteId !== $orderId
        || ($remote['request_id'] ?? null) !== $requestId
        || ($remote['remote_order_filename'] ?? null) !== $filename
        || ($remote['order_path'] ?? null) !== $expectedPath
        || (isset($remote['site_id']) && !cms_order_chatgpt_remote_record_belongs_to_site($remote))
        || !is_array($bundle)
        || !is_string($bundleSha)
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $bundleSha) !== 1
        || !hash_equals($bundleSha, hash('sha256', json_encode(
            $bundle,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        )))) {
        throw new InvalidArgumentException('بسته immutable سفارش GitHub از نظر هویت سایت، شناسه یا hash معتبر نیست.');
    }
    return $bundle;
}

/** Return true only when the exact immutable order is confirmed in GitHub; null means the remote check failed. */
function cms_multilingual_order_remote_presence(array $order): ?bool
{
    $path = $order['order_path'] ?? null;
    $filename = $order['remote_order_filename'] ?? null;
    $expectedPath = is_string($filename) && $filename !== ''
        ? cms_order_chatgpt_remote_directory('multilingual', 'orders') . '/' . $filename
        : '';
    if (!is_string($path) || $path === '' || $expectedPath === '' || !hash_equals($expectedPath, $path)) return null;
    if (cms_order_chatgpt_commit_is_valid($order['github_commit'] ?? null)) return true;
    try {
        $orderId = (string)($order['order_id'] ?? '');
        if ($orderId === '') return null;
        $remotePaths = [
            $path,
            cms_order_chatgpt_remote_directory('multilingual', 'deliveries') . '/' . $filename,
            cms_order_chatgpt_remote_directory('multilingual', 'status') . '/' . $filename,
        ];
        foreach ($remotePaths as $remotePath) {
            $remote = cms_order_chatgpt_github_read_if_exists($remotePath);
            if (!is_array($remote)) continue;
            $remoteId = (string)($remote['internal_order_id'] ?? $remote['order_id'] ?? '');
            // Older immutable multilingual orders may predate site_id. Accept
            // them only when their module and immutable internal ID match exactly;
            // a present site_id must still identify this installation.
            if (($remote['module'] ?? null) !== 'multilingual'
                || $remoteId === ''
                || !hash_equals($orderId, $remoteId)
                || (isset($remote['site_id']) && !cms_order_chatgpt_remote_record_belongs_to_site($remote))) return null;
            $localRequestId = $order['request_id'] ?? null;
            if (is_string($localRequestId) && $localRequestId !== ''
                && isset($remote['request_id']) && $remote['request_id'] !== $localRequestId) return null;
            if (isset($remote['remote_order_filename'])
                && $remote['remote_order_filename'] !== $filename) return null;
            return true;
        }
        return false;
    } catch (Throwable) {
        return null;
    }
}

/** Retire a stale local-only order without touching a remote copy or an existing delivery. */
function cms_multilingual_retire_unpublished_order(array $order, string $reason): bool
{
    $orderId = (string)($order['order_id'] ?? '');
    if ($orderId === '' || !cms_order_chatgpt_id_valid($orderId)) return false;
    $lockPath = cms_order_chatgpt_private_root() . '/locks/multilingual-' . $orderId . '.lock';
    $lock = cms_order_chatgpt_open_submit_lock($lockPath);
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('سفارش ترجمه هم‌اکنون در حال ارسال یا تغییر است؛ بازنشسته‌سازی به retry موکول شد.');
        }
        $localPath = cms_order_chatgpt_local_path('orders', 'multilingual', $orderId);
        $local = cms_order_chatgpt_adopt_legacy_local_order($localPath, 'multilingual', $orderId);
        if (!cms_order_chatgpt_remote_record_belongs_to_site($local)
            || ($local['module'] ?? null) !== 'multilingual' || ($local['order_id'] ?? null) !== $orderId) {
            throw new RuntimeException('مالکیت سفارش ترجمه برای بازنشسته‌سازی تأیید نشد.');
        }
        $status = (string)($local['status'] ?? '');
        // Only a genuinely local queued/send_failed order may be retired.
        // Remote lifecycle states are never reclassified as an unsent outbox.
        if (!in_array($status, ['queued', 'send_failed'], true) || empty($local['local_outbox'])) return false;
        if (cms_order_chatgpt_commit_is_valid($local['github_commit'] ?? null)
            || cms_multilingual_order_remote_presence($local) !== false) {
            throw new RuntimeException('وضعیت remote سفارش تغییر کرده یا قابل تأیید نیست؛ بازنشسته‌سازی انجام نشد.');
        }
        $deliveryPath = cms_order_chatgpt_local_path('deliveries', 'multilingual', $orderId);
        if (is_link($deliveryPath) || is_file($deliveryPath)) {
            throw new RuntimeException('سفارش دارای تحویل است و قابل بازنشسته‌سازی نیست.');
        }
        $outboxPath = cms_order_chatgpt_private_root() . '/outbox/multilingual/' . $orderId . '.json';
        clearstatcache(true, $outboxPath);
        $outboxStat = @lstat($outboxPath);
        if (!is_array($outboxStat) || (($outboxStat['mode'] & 0170000) !== 0100000) || is_link($outboxPath)) {
            throw new RuntimeException('برای بازنشسته‌سازی، فایل Outbox معتبر و متعلق به همین سفارش الزامی است.');
        }
        if (!@unlink($outboxPath)) throw new RuntimeException('فایل صف سفارش بازنشسته نشد.');
        cms_order_chatgpt_update_local_order_unlocked('multilingual', $orderId, [
            'status' => 'superseded',
            'local_outbox' => false,
            'status_note' => $reason,
        ]);
        return true;
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_multilingual_order_can_reuse_for_locale(array $order, string $locale): bool
{
    if (preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1
        || ($order['order_kind'] ?? '') === 'shared-strings') {
        return false;
    }
    $targetLocales = is_array($order['target_locales'] ?? null)
        ? array_values(array_filter($order['target_locales'], 'is_string'))
        : [];
    if ($targetLocales !== [] && !in_array($locale, $targetLocales, true)) return false;
    $requestId = $order['request_id'] ?? null;
    if (!is_string($requestId) || $requestId === '' || cms_multilingual_order_is_legacy_generic($order)) return false;
    $prefix = cms_order_chatgpt_readable_order_prefix('multilingual', $requestId);
    if ($prefix === 'multilingual' || $prefix === 'multilingual-join'
        || str_starts_with($prefix, 'multilingual-join-')) return false;
    return hash_equals('multilingual-' . $locale, $prefix);
}

function cms_multilingual_content_seo_score_matches(array $source, array $report): bool
{
    $contentId = $source['public_id'] ?? null;
    $sourceHash = $source['source_hash'] ?? null;
    if (!is_string($contentId) || !cms_content_json_id_is_valid($contentId)
        || !is_string($sourceHash) || preg_match('/\A[a-f0-9]{64}\z/D', $sourceHash) !== 1) return false;
    $findings = $report['findings'] ?? null;
    if (($report['schema_version'] ?? null) !== 1
        || ($report['content_id'] ?? null) !== $contentId
        || ($report['score'] ?? null) !== 100
        || ($report['status'] ?? null) !== 'clear'
        || !is_array($findings) || $findings !== []
        || (isset($source['content_type']) && ($report['content_type'] ?? null) !== $source['content_type'])
        || !is_string($report['source_sha256'] ?? null)
        || !hash_equals($sourceHash, $report['source_sha256'])
        || !is_string($report['source_metadata_sha256'] ?? null)
        || !hash_equals(cms_multilingual_source_metadata_hash($source), $report['source_metadata_sha256'])) {
        return false;
    }
    if (($source['content_type'] ?? null) === 'page') {
        $metrics = $report['metrics'] ?? null;
        if (!is_array($metrics) || ($metrics['featured_image'] ?? null) !== true
            || ($metrics['missing_alt_count'] ?? null) !== 0) {
            return false;
        }
    }
    return true;
}

/** Read the private SEO audit; missing, stale or unreadable reports are never treated as 100%. */
function cms_multilingual_content_seo_score_is_perfect(array $source): bool
{
    $contentId = $source['public_id'] ?? null;
    if (!is_string($contentId) || !cms_content_json_id_is_valid($contentId)) return false;
    require_once dirname(__DIR__, 2) . '/seo/editor_audit.php';
    $path = cms_seo_editor_audit_directory() . DIRECTORY_SEPARATOR . $contentId . '.json';
    if (is_link($path) || !is_file($path)) return false;
    try {
        $report = cms_order_chatgpt_json_read($path);
        return is_array($report) && cms_multilingual_content_seo_score_matches($source, $report);
    } catch (Throwable) {
        return false;
    }
}

function cms_multilingual_order_content_revision(array $order, string $contentId, string $locale): array
{
    if (($order['content_id'] ?? '') === $contentId) {
        $sourceHash = (string)($order['source_hash'] ?? '');
        $metaHash = (string)($order['source_meta_hash'] ?? '');
        if ($sourceHash !== '' && $metaHash !== '') return ['source_hash' => $sourceHash, 'source_meta_hash' => $metaHash];
    }
    foreach (($order['bundle']['content_packages'] ?? []) as $package) {
        if (!is_array($package)
            || ($package['source']['content_id'] ?? null) !== $contentId
            || ($package['target']['locale'] ?? null) !== $locale) continue;
        return [
            'source_hash' => (string)($package['source']['sha256'] ?? ''),
            'source_meta_hash' => (string)($package['source']['metadata_sha256'] ?? ''),
        ];
    }
    return ['source_hash' => '', 'source_meta_hash' => ''];
}

function cms_multilingual_order_outbox_exists(string $orderId): bool
{
    if (!cms_order_chatgpt_id_valid($orderId)) return false;
    $path = cms_order_chatgpt_private_root() . '/outbox/multilingual/' . $orderId . '.json';
    clearstatcache(true, $path);
    $stat = @lstat($path);
    return is_array($stat) && (($stat['mode'] & 0170000) === 0100000) && !is_link($path);
}

function cms_multilingual_order_delivery_exists(string $orderId): bool
{
    if (!cms_order_chatgpt_id_valid($orderId)) return false;
    $path = cms_order_chatgpt_local_path('deliveries', 'multilingual', $orderId);
    clearstatcache(true, $path);
    $stat = @lstat($path);
    return is_array($stat) && (($stat['mode'] & 0170000) === 0100000) && !is_link($path);
}

function cms_multilingual_order_is_join_for_locale(array $order, string $locale): bool
{
    $requestId = $order['request_id'] ?? null;
    if (!is_string($requestId) || $requestId === '') return false;
    return cms_order_chatgpt_readable_order_prefix('multilingual', $requestId) === 'multilingual-join-' . $locale;
}

/**
 * Merge page deltas and shared-string deltas into the one unsent locale join.
 * A remotely published order is immutable; only a verified local outbox can be replaced.
 */
function cms_multilingual_join_bundle_merge(array $existingBundle, array $contentPackages, array $sharedPackages, string $locale): array
{
    $contentMap = [];
    $sharedMap = [];
    foreach (($existingBundle['content_packages'] ?? []) as $package) {
        if (!is_array($package)) continue;
        $contentId = (string)($package['source']['content_id'] ?? '');
        $targetLocale = (string)($package['target']['locale'] ?? '');
        if ($contentId !== '' && $targetLocale === $locale) $contentMap[$contentId . "\0" . $targetLocale] = $package;
    }
    foreach (($existingBundle['shared_packages'] ?? []) as $package) {
        if (!is_array($package) || ($package['target_locale'] ?? null) !== $locale) continue;
        $segments = [];
        foreach (($package['segments'] ?? []) as $segment) {
            if (is_array($segment) && is_string($segment['key'] ?? null)) $segments[$segment['key']] = $segment;
        }
        $sharedMap[$locale] = $package;
        $sharedMap[$locale]['segments'] = $segments;
    }
    foreach ($contentPackages as $package) {
        if (!is_array($package) || ($package['format'] ?? null) !== 'kaveh-translation-package'
            || ($package['target']['locale'] ?? null) !== $locale
            || !is_string($package['source']['content_id'] ?? null)
            || $package['source']['content_id'] === '') {
            throw new InvalidArgumentException('بسته محتوایی سفارش تجمیعی معتبر نیست.');
        }
        $contentMap[$package['source']['content_id'] . "\0" . $locale] = $package;
    }
    foreach ($sharedPackages as $package) {
        if (!is_array($package) || ($package['format'] ?? null) !== 'kaveh-shared-translation-package'
            || ($package['target_locale'] ?? null) !== $locale || !is_array($package['segments'] ?? null)) {
            throw new InvalidArgumentException('بسته رشته‌های مشترک سفارش تجمیعی معتبر نیست.');
        }
        $existingSegments = $sharedMap[$locale]['segments'] ?? [];
        if (!is_array($existingSegments)) $existingSegments = [];
        foreach ($package['segments'] as $segment) {
            if (is_array($segment) && is_string($segment['key'] ?? null)) $existingSegments[$segment['key']] = $segment;
        }
        $sharedMap[$locale] = $package;
        $sharedMap[$locale]['segments'] = $existingSegments;
    }
    ksort($contentMap);
    foreach ($sharedMap as &$sharedPackage) {
        if (is_array($sharedPackage['segments'] ?? null)) {
            ksort($sharedPackage['segments']);
            $sharedPackage['segments'] = array_values($sharedPackage['segments']);
        }
    }
    unset($sharedPackage);
    $bundle = [
        'format' => 'kaveh-translation-bundle',
        'schema' => 2,
        'source_locale' => 'fa-IR',
        'created_at' => is_string($existingBundle['created_at'] ?? null) ? $existingBundle['created_at'] : gmdate(DATE_ATOM),
        'pending_count' => 0,
        'content_packages' => array_values($contentMap),
        'shared_packages' => array_values($sharedMap),
        'ai_ready' => true,
        'ai_instructions' => [
            'Translate every included page/article package and every included shared-string package into its fixed target locale.',
            'Translate only the body segments and metadata segments included in each content package; do not rewrite content outside the included packages.',
            'In page-builder pages, preserve the original visual hierarchy and compactness: concise button text, short headings, comparable text length, and unchanged explicit line-break positions. Keep all HTML tags, classes, attributes, URLs, image sources and layout intact.',
            'This is one locale-specific delta bundle. Keep every source content id, segmenter_version, segment id, key, path, source string, source hash and metadata fingerprint unchanged.',
            'Replace only the translated fields requested by each package; do not omit any included page or shared segment.',
            'Preserve every numeric value, decimal value, range and sequence exactly, but localize digit glyphs to the target language: English must use ASCII digits (30, 250, 1400), never Persian or Arabic-Indic digits; Arabic must preserve the exact source digit glyphs and never convert them between Persian, Arabic-Indic or Latin forms (if the source has 2, return 2—not ۲ or ٢; if the source has ۲, return ۲—not 2 or ٢). Do not spell out numbers that are written as digits in the source; if the source spells out an ordinal or number in words, translate it in words and do not introduce new digits (for example, اولین must become first or its Arabic equivalent, never 1st or 1). Never add ISO, certification, standard or measurement codes unless that exact code is present in the corresponding source segment or is explicitly approved as a protected brand-reference token. Never convert Solar Hijri years/dates to Gregorian.',
            'MANDATORY FINAL QA: inspect every returned segment, metadata field, visible string and accessibility attribute before submitting. For Arabic, compare each digit glyph character-for-character with its source (ASCII 2 must remain 2; never substitute ۲ or ٢). For English, every digit must be ASCII. Remove all Persian-specific letters from every non-Persian target, including alt, title, aria-label and placeholder. Correct each violation before returning the response; do not rely on the CMS to repair it.',
            'Translate measurement units and surrounding wording naturally for the target locale (for example, ۲۵ میکرون may become 25 microns and ۵۰۰ میلی‌متر may become 500 mm in English), while preserving every numeric value, its order and its physical dimension. Never change microns into millimeters, kilograms into grams, or otherwise convert the measurement scale. Percent signs may use the target locale convention.',
            'Translate all visible text and accessibility attributes, including image alt, title, aria-label and placeholder. Translate country names to the conventional target-language name (for example, Türkiye becomes Turkey in English; «پرچم ترکیه» becomes Flag of Turkey). Do not leave Persian source copy in any non-Persian target language; in Arabic use standard Arabic spellings and do not retain Persian-specific letters.',
            'Read the brand_reference entrypoint and the documents listed in brand_reference.documents attached to this order before translating company or brand names. Use only approved public brand and company-name forms from that reference. Do not leave Persian source copy in any non-Persian target language; in Arabic use standard Arabic spellings and do not retain Persian-specific letters. If an official English or Arabic legal name is not confirmed there, do not invent one; use the approved public brand/site name.',
            'Use each segment context hint (role=button, role=heading, role=paragraph) when choosing wording. For page packages, especially page-builder HTML, keep button labels compact and close to the source visual width (aim for no more than about 20% expansion unless meaning requires it), keep headings concise, and preserve existing line breaks. Prefer short natural equivalents over literal word-for-word translations; avoid adding a visual line. Articles may use freer, fuller phrasing because their layout is not constrained in the same way.',
            'Preserve every technical abbreviation, product code and Latin token found in the source or active brand_reference exactly in Latin letters. In RTL text, separate Latin tokens from native-script letters with spaces; never attach a conjunction or preposition directly to a code.',
            'Return the same kaveh-translation-bundle structure with every required translation completed.',
        ],
    ];
    $bundle['pending_count'] = 0;
    foreach ($bundle['content_packages'] as $contentPackage) {
        $bundle['pending_count'] += count($contentPackage['segments'] ?? []) + count($contentPackage['metadata_segments'] ?? []);
    }
    foreach ($bundle['shared_packages'] as $sharedPackage) {
        $bundle['pending_count'] += count($sharedPackage['segments'] ?? []);
    }
    return $bundle;
}

/**
 * Merge page deltas and shared-string deltas into the one unsent locale join.
 * A remotely published order is immutable; only a verified local outbox can be replaced.
 */
/** Allocate a locale-join filename without reusing remote-only immutable orders. */
function cms_multilingual_next_locale_order_identity(string $locale, bool $join = false): array
{
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1) {
        throw new InvalidArgumentException('زبان شماره‌گذاری سفارش ترجمه معتبر نیست.');
    }
    $prefix = 'multilingual-' . ($join ? 'join-' : '') . $locale;
    $lastNumber = 0;
    foreach (cms_order_chatgpt_local_orders('multilingual') as $existing) {
        $filename = $existing['remote_order_filename'] ?? null;
        if (is_string($filename)
            && preg_match('/\\A' . preg_quote($prefix, '/') . '-([1-9][0-9]{0,8})\\.json\\z/D', $filename, $match) === 1) {
            $lastNumber = max($lastNumber, (int) $match[1]);
        }
    }
    for ($number = $lastNumber + 1; $number <= 999999999; $number++) {
        $filename = $prefix . '-' . $number . '.json';
        $occupied = false;
        foreach (['orders', 'deliveries', 'status'] as $kind) {
            $path = cms_order_chatgpt_remote_directory('multilingual', $kind) . '/' . $filename;
            $remote = cms_order_chatgpt_github_read_if_exists($path);
            if ($remote === null) continue;
            // The repository is shared by installations. Any existing remote
            // filename is occupied, even when its site ownership is not ours.
            $occupied = true;
            break;
        }
        if (!$occupied) {
            return [
                'request_id' => $prefix . '-' . $number,
                'remote_order_filename' => $filename,
            ];
        }
    }
    throw new RuntimeException('ظرفیت شماره‌گذاری سفارش‌های این زبان تکمیل شده است.');
}

function cms_multilingual_next_join_order_identity(string $locale): array
{
    return cms_multilingual_next_locale_order_identity($locale, true);
}

function cms_multilingual_next_content_order_identity(string $locale): array
{
    return cms_multilingual_next_locale_order_identity($locale, false);
}

function cms_multilingual_queue_locale_join_bundle(
    string $locale,
    array $contentPackages,
    array $sharedPackages,
    int $actorId,
    bool $forceNew = false
): array {
    if ($actorId < 1 || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1) {
        throw new InvalidArgumentException('زبان سفارش تجمیعی معتبر نیست.');
    }
    $orders = cms_order_chatgpt_local_orders('multilingual');
    usort($orders, static fn(array $a, array $b): int => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
    $mutable = null;
    $sentOrders = [];
    foreach ($orders as $candidate) {
        // A locale join belongs to the actor who created it. Never append a
        // different administrator's translation work to that order or treat
        // their immutable delivery as coverage for this actor's correction.
        if ((int) ($candidate['actor_id'] ?? 0) !== $actorId) continue;
        // A forced correction must get a fresh immutable request, but it must
        // still respect work already covered by another active immutable join.
        // Only mutable local joins are bypassed; sent-order coverage is checked below.
        if (!cms_multilingual_order_is_join_for_locale($candidate, $locale)) continue;
        $status = (string)($candidate['status'] ?? '');
        // Completed orders remain immutable, but their delivery must still be
        // considered for coverage so repeated reconciliation does not create a
        // duplicate join after the previous join has already been completed.
        if (in_array($status, ['superseded', 'cancelled', 'rejected', 'needs_revision', 'returned', 'failed'], true)) continue;
        $id = (string)($candidate['order_id'] ?? '');
        if ($id === '') continue;
        if (cms_multilingual_order_delivery_exists($id)) {
            $sentOrders[] = $candidate;
            continue;
        }
        $outboxExists = cms_multilingual_order_outbox_exists($id);
        $presence = cms_multilingual_order_remote_presence($candidate);
        if ($presence === null) {
            return ['status' => 'order-state-unverified', 'order_id' => $id, 'failed' => [['order_id' => $id, 'message' => 'وضعیت سفارش تجمیعی در GitHub قابل تأیید نیست؛ سفارش تغییر نکرد.']]];
        }
        if ($presence) {
            $sentOrders[] = $candidate;
            continue;
        }
        // Do not mutate/reuse an unpublished join during forced correction,
        // but do not discard the sent-order coverage collected above.
        if ($forceNew) continue;
        $remoteAbsentQueuedOrder = in_array($status, ['queued', 'send_failed'], true)
            && !cms_order_chatgpt_commit_is_valid($candidate['github_commit'] ?? null)
            && !empty($candidate['local_outbox']) && $outboxExists;
        if ($remoteAbsentQueuedOrder) {
            if ($mutable === null) {
                $mutable = $candidate;
            } elseif (!cms_multilingual_retire_unpublished_order($candidate, 'سفارش تجمیعی تکراری محلیِ تأییدشده و ارسال‌نشده برای حفظ یک صف باز بازنشسته شد.')) {
                return ['status' => 'order-state-conflict', 'order_id' => $id, 'failed' => [['order_id' => $id, 'message' => 'سفارش تکراری فاقد شواهد کافی برای بازنشسته‌سازی امن است؛ صف دست‌نخورده ماند.']]];
            }
            continue;
        }
        if (in_array($status, ['pending', 'processing', 'delivery_received'], true)) {
            return ['status' => 'order-state-conflict', 'order_id' => $id, 'failed' => [['order_id' => $id, 'message' => 'وضعیت سفارش با نبود رکورد remote ناسازگار است؛ سفارش در حال پردازش یا دارای تحویل بازنویسی/بازنشسته نشد.']]];
        }
        if (in_array($status, ['queued', 'send_failed'], true)
            && !cms_multilingual_retire_unpublished_order($candidate, 'سفارش تجمیعی محلی بدون Outbox معتبر برای بازسازی صف بازنشسته نشد.')) {
            return ['status' => 'order-state-conflict', 'order_id' => $id, 'failed' => [['order_id' => $id, 'message' => 'سفارش محلی بدون Outbox معتبر قابل بازنشسته‌سازی نیست؛ صف دست‌نخورده ماند.']]];
        }
    }

    $sentCoverageOrders = [];
    foreach ($sentOrders as $sentOrder) {
        try {
            $sentBundle = cms_multilingual_order_immutable_bundle($sentOrder);
        } catch (Throwable $exception) {
            return [
                'status' => 'order-state-unverified',
                'order_id' => (string) ($sentOrder['order_id'] ?? ''),
                'failed' => [[
                    'order_id' => (string) ($sentOrder['order_id'] ?? ''),
                    'message' => 'بسته immutable سفارش ارسال‌شده برای بررسی پوشش قابل تأیید نیست: ' . substr($exception->getMessage(), 0, 500),
                ]],
            ];
        }
        $sentCoverageOrders[] = [
            'order_id' => (string) ($sentOrder['order_id'] ?? ''),
            'bundle' => $sentBundle,
        ];
    }

    // Do not resend a page or shared key already covered by any active immutable
    // order. A newer join may contain only the genuinely uncovered additions.
    $coverage = cms_multilingual_filter_sent_order_coverage(
        $contentPackages,
        $sharedPackages,
        $sentCoverageOrders,
        $locale
    );
    $contentPackages = $coverage['content_packages'];
    $sharedPackages = $coverage['shared_packages'];
    $coveredOrderIds = $coverage['covered_order_ids'];

    $existingBundle = is_array($mutable['bundle'] ?? null) ? $mutable['bundle'] : [];
    if ($existingBundle !== []) {
        $existingCoverage = cms_multilingual_filter_sent_order_coverage(
            $existingBundle['content_packages'] ?? [],
            $existingBundle['shared_packages'] ?? [],
            $sentCoverageOrders,
            $locale
        );
        $existingBundle['content_packages'] = $existingCoverage['content_packages'];
        $existingBundle['shared_packages'] = $existingCoverage['shared_packages'];
    }
    $bundle = cms_multilingual_join_bundle_merge($existingBundle, $contentPackages, $sharedPackages, $locale);
    if ($bundle['pending_count'] < 1) {
        if (is_array($mutable)
            && !cms_multilingual_retire_unpublished_order($mutable, 'سفارش محلی بازِ بدون قطعه تازه پس از تأیید پوشش سفارش‌های ارسال‌شده بازنشسته شد.')) {
            return ['status' => 'order-state-conflict', 'order_id' => (string) ($mutable['order_id'] ?? ''), 'failed' => [['order_id' => (string) ($mutable['order_id'] ?? ''), 'message' => 'سفارش محلی بدون قطعه تازه قابل بازنشسته‌سازی امن نیست.']]];
        }
        if ($coveredOrderIds !== []) {
            return ['status' => 'already-queued', 'order_id' => $coveredOrderIds[0], 'order_ids' => $coveredOrderIds, 'failed' => []];
        }
        return ['status' => 'no-delta', 'order_id' => '', 'failed' => []];
    }

    // Keep a single open locale join below the GitHub Contents API file-size ceiling.
    if (cms_multilingual_order_bundle_size($bundle) > 700000) {
        return ['status' => 'join-size-limit', 'order_id' => '', 'failed' => [['locale' => $locale, 'message' => 'حجم سفارش تجمیعی از سقف امن GitHub بیشتر شد؛ سفارش قبلی دست‌نخورده ماند.']]];
    }

    $orderId = is_array($mutable) ? (string)$mutable['order_id'] : 'ml-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
    $chunkJson = json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $bundleHash = hash('sha256', $chunkJson);
    $order = is_array($mutable) ? $mutable : [
        'schema_version' => 1,
        'module' => 'multilingual',
        'order_id' => $orderId,
        'internal_order_id' => $orderId,
        'request_id' => 'multilingual-join-' . $locale,
        'created_at' => gmdate(DATE_ATOM),
    ];
    $order['module'] = 'multilingual';
    $order['order_id'] = $orderId;
    $order['internal_order_id'] = $orderId;
    $order['order_kind'] = 'locale-join';
    $order['package_type'] = 'translation_bundle_request';
    $order['status'] = 'open';
    $order['automation_key'] = 'multilingual-join:' . $locale;
    $order['target_locales'] = [$locale];
    $order['pending_count'] = $bundle['pending_count'];
    $order['bundle_sha256'] = $bundleHash;
    $order['bundle'] = $bundle;
    $order['_kaveh_local_actor_id'] = $actorId;
    $task = [
        'title' => 'ترجمه تجمیعی · ' . $locale,
        'instructions' => 'تمام بسته‌های محتوایی و رشته‌های مشترک داخل این سفارش را فقط به زبان مقصد مشخص‌شده ترجمه کن. شناسه‌ها، ساختار، source hash، metadata fingerprint و segmenter_version را عیناً حفظ کن؛ اگر segmenter_version در سفارش legacy وجود ندارد، آن را نسخه ۱ در نظر بگیر و مقدار جدیدی اختراع نکن. مقدار و ترتیب همه عددها را دقیق حفظ کن، اما رقم‌ها را مطابق زبان مقصد بنویس: در انگلیسی فقط رقم لاتین مثل 30، 250 و 1400؛ هرگز رقم فارسی یا عربی‌هندی در متن انگلیسی نیاور. در عربی شکل رقم‌های مبدأ را دقیقاً حفظ کن و آن‌ها را به عربی‌هندی یا لاتین تبدیل نکن؛ مثلاً اگر مبدأ 2 است، مقصد نیز باید 2 باشد نه ۲ یا ٢، و اگر مبدأ ۲ است همان ۲ را حفظ کن نه 2 یا ٢. عددهایی را که در مبدأ به رقم نوشته شده‌اند به حروف تبدیل نکن؛ اگر عدد ترتیبی یا عددی در مبدأ با واژه آمده، آن را با واژه مقصد ترجمه کن و رقم تازه اضافه نکن. سال/تاریخ شمسی را به میلادی تبدیل نکن. واحدها را به زبان مقصد ترجمه کن، بدون تغییر مقدار عددی یا بُعد فیزیکی؛ میکرون را به میلی‌متر و کیلوگرم را به گرم تبدیل نکن. مثلاً ۲۵ میکرون می‌تواند در انگلیسی 25 microns و ۵۰۰ میلی‌متر می‌تواند 500 mm شود. پیش از ترجمه نام شرکت و برند، brand_reference متصل به سفارش را بخوان و فقط شکل‌های تأییدشده نام و برند را به کار ببر. متن فارسی را در هیچ زبان مقصد غیر فارسی باقی نگذار. در عربی از شکل نوشتاری عربی استفاده کن و حروف اختصاصی فارسی را باقی نگذار. اگر نام حقوقی انگلیسی/عربی در brand_reference تأیید نشده، آن را جعل نکن و از برند عمومی تأییدشده سایت استفاده کن. متن alt تصویر، نام کشورها و همه متن‌های قابل‌مشاهده را کامل ترجمه کن. برای برگه‌های صفحه‌ساز، متن دکمه و تیتر را کوتاه و هم‌اندازه متن فارسی نگه دار و شکست خط‌های موجود را تغییر نده؛ در مقالات آزادی بیشتری داری. همه کدهای فنی، شناسه‌های محصول و واژه‌های لاتین موجود در مبدأ یا brand_reference را دقیقاً حفظ کن. در متن راست‌به‌چپ، میان حروف فارسی/عربی و هر کد لاتین فاصله بگذار و حرف ربط یا حرف اضافه را به کد نچسبان. پیش از تحویل، همه قطعه‌ها و فیلدهای metadata را دوباره بررسی کن: در عربی رقم‌ها باید دقیقاً همان نویسه مبدأ باشند (2 نه ۲ و نه ٢)، در انگلیسی فقط رقم لاتین مجاز است و هیچ حرف اختصاصی فارسی نباید در متن یا ویژگی‌های دسترس‌پذیری مقصد باقی بماند.',
    ];

    $task['instructions'] .= "\n\nCRITICAL OUTPUT FORMAT: The original bundle is an immutable reference. Never return it, rewrite it, or copy its source/target/package JSON. Create the delivery JSON envelope with the exact order metadata: schema_version=1, module=multilingual, site_id copied unchanged from the order, order_id and internal_order_id copied unchanged, request_id and remote_order_filename copied unchanged, package_type=delivery, delivery_type=multilingual_translation_response, status=ready, and source_bundle_sha256 copied unchanged from bundle_sha256. Put the following exact object inside translation_response: {\"format\":\"kaveh-translation-response\",\"schema\":1,\"source_bundle_sha256\":\"<copy the exact bundle_sha256 from this order>\",\"content\":[{\"content_id\":\"<exact source.content_id>\",\"locale\":\"<exact target.locale>\",\"translations\":[{\"id\":\"<exact segment or metadata id>\",\"text\":\"<translation>\"}]}],\"shared\":[{\"locale\":\"<exact target_locale>\",\"translations\":[{\"key\":\"<exact key>\",\"id\":\"<exact id>\",\"text\":\"<translation>\"}]}]}. For body and metadata, output one record for every requested content package; include every segment id and every metadata id (meta_<field>) exactly once. For shared strings, output one record per requested locale and every key/id exactly once. Do not output any source text, paths, hashes other than source_bundle_sha256, target fields, numbers/IDs of the order, HTML, or extra fields. Keep identifiers as opaque strings; never translate, normalize, reformat or regenerate them. If any translation is uncertain, report the exact IDs for review and do not mark the delivery ready.";    try {
        if (is_array($mutable)) {
            if (($mutable['status'] ?? '') === 'send_failed') {
                cms_order_chatgpt_update_local_order('multilingual', $orderId, ['status' => 'queued']);
            }
            cms_order_chatgpt_queue_existing_order_update('multilingual', $orderId, $order, $task);
        } else {
            $readableIdentity = cms_multilingual_next_join_order_identity($locale);
            $order['request_id'] = $readableIdentity['request_id'];
            $order['remote_order_filename'] = $readableIdentity['remote_order_filename'];
            cms_order_chatgpt_queue_local('multilingual', $orderId, $order, $task);
        }
        $firstPackage = $bundle['content_packages'][0] ?? null;
        cms_order_chatgpt_update_local_order('multilingual', $orderId, [
            'actor_id' => $actorId,
            'automation_key' => 'multilingual-join:' . $locale,
            'order_kind' => 'locale-join',
            'target_locales' => [$locale],
            'pending_count' => $bundle['pending_count'],
            'bundle_sha256' => $bundleHash,
            'content_id' => is_array($firstPackage) ? (string)($firstPackage['source']['content_id'] ?? '') : '',
            'content_title' => is_array($firstPackage) ? (string)($firstPackage['source']['title'] ?? '') : '',
            'source_hash' => is_array($firstPackage) ? (string)($firstPackage['source']['sha256'] ?? '') : '',
            'source_meta_hash' => is_array($firstPackage) ? (string)($firstPackage['source']['metadata_sha256'] ?? '') : '',
        ]);
        return ['status' => is_array($mutable) ? 'order-updated' : 'order-created', 'order_id' => $orderId, 'failed' => []];
    } catch (Throwable $exception) {
        return ['status' => 'order-failed', 'order_id' => $orderId, 'failed' => [['order_id' => $orderId, 'message' => substr($exception->getMessage(), 0, 1000)]]];
    }
}

/** Update the one unsent initial locale order, or append the new page revision to the locale join after publication. */
/** Confirm that a sent immutable order actually contains every currently pending segment. */
function cms_multilingual_sent_order_covers_package(array $order, array $package): bool
{
    $bundle = $order['bundle'] ?? null;
    if (!is_array($bundle) || !is_array($bundle['content_packages'] ?? null)) return false;
    $sourceId = (string) ($package['source']['content_id'] ?? '');
    $locale = (string) ($package['target']['locale'] ?? '');
    foreach ($bundle['content_packages'] as $sentPackage) {
        if (!is_array($sentPackage)
            || (string) ($sentPackage['source']['content_id'] ?? '') !== $sourceId
            || (string) ($sentPackage['target']['locale'] ?? '') !== $locale) continue;
        foreach (['revision', 'sha256', 'metadata_sha256'] as $field) {
            if (($sentPackage['source'][$field] ?? null) !== ($package['source'][$field] ?? null)) return false;
        }
        $sentSegments = [];
        foreach (($sentPackage['segments'] ?? []) as $segment) {
            if (!is_array($segment) || !is_string($segment['id'] ?? null)) continue;
            $sentSegments[$segment['id']] = $segment;
        }
        foreach (($package['segments'] ?? []) as $required) {
            if (!is_array($required) || !is_string($required['id'] ?? null)) return false;
            $existing = $sentSegments[$required['id']] ?? null;
            if (!is_array($existing)
                || ($existing['path'] ?? null) !== ($required['path'] ?? null)
                || ($existing['source'] ?? null) !== ($required['source'] ?? null)) return false;
        }
        $sentMetadata = [];
        foreach (($sentPackage['metadata_segments'] ?? []) as $segment) {
            if (is_array($segment) && is_string($segment['field'] ?? null)) {
                $sentMetadata[$segment['field']] = $segment;
            }
        }
        foreach (($package['metadata_segments'] ?? []) as $required) {
            if (!is_array($required) || !is_string($required['field'] ?? null)) return false;
            $existing = $sentMetadata[$required['field']] ?? null;
            if (!is_array($existing)
                || ($existing['source'] ?? null) !== ($required['source'] ?? null)
                || ($existing['source_hash'] ?? null) !== ($required['source_hash'] ?? null)) return false;
        }
        return true;
    }
    return false;
}

/**
 * Remove content and shared-string revisions already covered by immutable sent locale orders.
 * Coverage is exact by source revision, segment identity/path/source and shared source hash.
 */
function cms_multilingual_filter_sent_order_coverage(
    array $contentPackages,
    array $sharedPackages,
    array $sentOrders,
    string $locale
): array {
    $sentContentCoverage = [];
    $sharedCoverage = [];
    foreach ($sentOrders as $sentOrder) {
        $bundle = $sentOrder['bundle'] ?? null;
        if (!is_array($bundle)) continue;
        $orderId = (string) ($sentOrder['order_id'] ?? '');
        foreach (($bundle['content_packages'] ?? []) as $sentPackage) {
            if (!is_array($sentPackage)) continue;
            $source = is_array($sentPackage['source'] ?? null) ? $sentPackage['source'] : [];
            $targetLocale = (string) ($sentPackage['target']['locale'] ?? '');
            if ($targetLocale !== $locale) continue;
            $packageKey = implode("\0", [
                (string) ($source['content_id'] ?? ''),
                $targetLocale,
                (string) ($source['revision'] ?? ''),
                (string) ($source['sha256'] ?? ''),
                (string) ($source['metadata_sha256'] ?? ''),
            ]);
            foreach (($sentPackage['segments'] ?? []) as $segment) {
                if (!is_array($segment) || !is_string($segment['id'] ?? null)) continue;
                $sentContentCoverage[$packageKey]['segments'][$segment['id']] = [
                    'path' => $segment['path'] ?? null,
                    'source' => $segment['source'] ?? null,
                    'order_id' => $orderId,
                ];
            }
            foreach (($sentPackage['metadata_segments'] ?? []) as $segment) {
                if (!is_array($segment) || !is_string($segment['field'] ?? null)) continue;
                $sentContentCoverage[$packageKey]['metadata'][$segment['field']] = [
                    'source' => $segment['source'] ?? null,
                    'source_hash' => $segment['source_hash'] ?? null,
                    'order_id' => $orderId,
                ];
            }
        }
        foreach (($bundle['shared_packages'] ?? []) as $sharedPackage) {
            if (!is_array($sharedPackage) || ($sharedPackage['target_locale'] ?? null) !== $locale) continue;
            foreach (($sharedPackage['segments'] ?? []) as $segment) {
                if (!is_array($segment) || !is_string($segment['key'] ?? null)
                    || !is_string($segment['source_hash'] ?? null)) continue;
                $sharedCoverage[$segment['key']][$segment['source_hash']] = $orderId;
            }
        }
    }

    $remainingContent = [];
    $coveredOrderIds = [];
    foreach ($contentPackages as $package) {
        if (!is_array($package) || !is_array($package['source'] ?? null)) {
            $remainingContent[] = $package;
            continue;
        }
        $source = $package['source'];
        $targetLocale = (string) ($package['target']['locale'] ?? '');
        $packageKey = implode("\0", [
            (string) ($source['content_id'] ?? ''),
            $targetLocale,
            (string) ($source['revision'] ?? ''),
            (string) ($source['sha256'] ?? ''),
            (string) ($source['metadata_sha256'] ?? ''),
        ]);
        $coveredPackage = $sentContentCoverage[$packageKey] ?? [];
        $remainingSegments = [];
        foreach (($package['segments'] ?? []) as $segment) {
            $sentSegment = is_array($segment) && is_string($segment['id'] ?? null)
                ? ($coveredPackage['segments'][$segment['id']] ?? null)
                : null;
            if (is_array($sentSegment)
                && ($sentSegment['path'] ?? null) === ($segment['path'] ?? null)
                && ($sentSegment['source'] ?? null) === ($segment['source'] ?? null)) {
                $coveredOrderId = (string) ($sentSegment['order_id'] ?? '');
                if ($coveredOrderId !== '') $coveredOrderIds[$coveredOrderId] = true;
                continue;
            }
            $remainingSegments[] = $segment;
        }
        $remainingMetadata = [];
        foreach (($package['metadata_segments'] ?? []) as $segment) {
            $sentMetadata = is_array($segment) && is_string($segment['field'] ?? null)
                ? ($coveredPackage['metadata'][$segment['field']] ?? null)
                : null;
            if (is_array($sentMetadata)
                && ($sentMetadata['source'] ?? null) === ($segment['source'] ?? null)
                && ($sentMetadata['source_hash'] ?? null) === ($segment['source_hash'] ?? null)) {
                $coveredOrderId = (string) ($sentMetadata['order_id'] ?? '');
                if ($coveredOrderId !== '') $coveredOrderIds[$coveredOrderId] = true;
                continue;
            }
            $remainingMetadata[] = $segment;
        }
        if ($remainingSegments !== [] || $remainingMetadata !== []) {
            $package['segments'] = $remainingSegments;
            $package['metadata_segments'] = $remainingMetadata;
            $remainingContent[] = $package;
        }
    }

    $remainingShared = [];
    foreach ($sharedPackages as $sharedPackage) {
        if (!is_array($sharedPackage) || ($sharedPackage['target_locale'] ?? null) !== $locale) {
            $remainingShared[] = $sharedPackage;
            continue;
        }
        $remainingSegments = [];
        foreach (($sharedPackage['segments'] ?? []) as $segment) {
            if (!is_array($segment) || !is_string($segment['key'] ?? null)
                || !is_string($segment['source_hash'] ?? null)) {
                $remainingSegments[] = $segment;
                continue;
            }
            $coveredBy = $sharedCoverage[$segment['key']][$segment['source_hash']] ?? '';
            if ($coveredBy !== '') {
                $coveredOrderIds[$coveredBy] = true;
                continue;
            }
            $remainingSegments[] = $segment;
        }
        if ($remainingSegments !== []) {
            $sharedPackage['segments'] = $remainingSegments;
            $remainingShared[] = $sharedPackage;
        }
    }

    return [
        'content_packages' => array_values($remainingContent),
        'shared_packages' => array_values($remainingShared),
        'covered_order_ids' => array_values(array_keys($coveredOrderIds)),
    ];
}

function cms_multilingual_queue_content_locale_order(PDO $pdo, array $source, string $locale, array $package, int $actorId, bool $allowInitialCreation = false): array
{
    $contentId = (string)($source['public_id'] ?? '');
    $sourceHash = (string)($source['source_hash'] ?? '');
    $sourceMetaHash = cms_multilingual_source_metadata_hash($source);
    $orders = cms_order_chatgpt_local_orders('multilingual');
    usort($orders, static fn(array $a, array $b): int => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
    $unsent = null;
    $sent = [];
    foreach ($orders as $candidate) {
        // A terminally superseded/rejected order must never count as a sent translation,
        // even when its rejected delivery file is intentionally retained for audit.
        if (in_array(($candidate['status'] ?? ''), ['superseded', 'cancelled', 'rejected', 'needs_revision'], true)) continue;
        if (cms_multilingual_order_is_legacy_generic($candidate)
            && ($candidate['content_id'] ?? '') === $contentId
            && in_array($locale, is_array($candidate['target_locales'] ?? null) ? $candidate['target_locales'] : [], true)
            && !in_array(($candidate['status'] ?? ''), ['superseded', 'cancelled', 'rejected', 'needs_revision'], true)) {
            $legacyId = (string)($candidate['order_id'] ?? '');
            if ($legacyId !== '' && cms_multilingual_order_delivery_exists($legacyId)) { $sent[] = $candidate; continue; }
            $legacyPresence = cms_multilingual_order_remote_presence($candidate);
            if ($legacyPresence === null) return ['status' => 'order-state-unverified', 'failed' => [['order_id' => $legacyId, 'message' => 'وضعیت سفارش عمومی قدیمی در GitHub قابل تأیید نیست.']]];
            if ($legacyPresence) { $sent[] = $candidate; continue; }
            $legacyStatus = (string) ($candidate['status'] ?? '');
            if (!in_array($legacyStatus, ['queued', 'send_failed'], true)
                || !cms_multilingual_retire_unpublished_order($candidate, 'سفارش عمومی قدیمیِ دارای Outbox معتبر و بدون ارسال بازنشسته شد.')) {
                return ['status' => 'order-state-conflict', 'failed' => [['order_id' => $legacyId, 'message' => 'سفارش قدیمی وضعیت یا Outbox قابل اثباتی برای بازنشسته‌سازی ندارد؛ تغییر نکرد.']]];
            }
            continue;
        }
        if (($candidate['content_id'] ?? '') !== $contentId
            || !cms_multilingual_order_can_reuse_for_locale($candidate, $locale)) continue;
        $id = (string)($candidate['order_id'] ?? '');
        if ($id === '') continue;
        if (cms_multilingual_order_delivery_exists($id)) {
            $sent[] = $candidate;
            continue;
        }
        $status = (string)($candidate['status'] ?? '');
        $outboxExists = cms_multilingual_order_outbox_exists($id);
        $presence = cms_multilingual_order_remote_presence($candidate);
        if ($presence === null) return ['status' => 'order-state-unverified', 'failed' => [['order_id' => $id, 'message' => 'وضعیت سفارش قبلی در GitHub قابل تأیید نیست؛ سفارش جدید ساخته نشد.']]];
        if ($presence) { $sent[] = $candidate; continue; }
        $remoteAbsentQueuedOrder = in_array($status, ['queued', 'send_failed'], true)
            && !cms_order_chatgpt_commit_is_valid($candidate['github_commit'] ?? null)
            && !empty($candidate['local_outbox']) && $outboxExists;
        if ($remoteAbsentQueuedOrder) {
            if ($unsent === null) {
                $unsent = $candidate;
            } elseif (!cms_multilingual_retire_unpublished_order($candidate, 'سفارش اولیه تکراری محلیِ دارای Outbox معتبر و بدون ارسال بازنشسته شد.')) {
                return ['status' => 'order-state-conflict', 'failed' => [['order_id' => $id, 'message' => 'سفارش تکراری شواهد کافی برای بازنشسته‌سازی امن ندارد؛ سفارش جدید ساخته نشد.']]];
            }
            continue;
        }
        if (in_array($status, ['pending', 'processing', 'delivery_received'], true)) {
            return ['status' => 'order-state-conflict', 'failed' => [['order_id' => $id, 'message' => 'وضعیت سفارش با نبود رکورد remote ناسازگار است؛ سفارش در حال پردازش یا دارای تحویل تغییر نکرد.']]];
        }
        if (in_array($status, ['queued', 'send_failed'], true)
            && !cms_multilingual_retire_unpublished_order($candidate, 'سفارش محلی بدون Outbox معتبر برای ساخت نسخه جاری بازنشسته نشد.')) {
            return ['status' => 'order-state-conflict', 'failed' => [['order_id' => $id, 'message' => 'سفارش محلی بدون Outbox معتبر قابل بازنشسته‌سازی نیست؛ سفارش جدید ساخته نشد.']]];
        }
    }

    foreach ($sent as $sentOrder) {
        $sentRevision = cms_multilingual_order_content_revision($sentOrder, $contentId, $locale);
        $sentSourceHash = $sentRevision['source_hash'];
        $sentMetaHash = $sentRevision['source_meta_hash'];
        if ($sentSourceHash === '' || $sentMetaHash === '') {
            return ['status' => 'order-state-unverified', 'failed' => [['order_id' => (string)($sentOrder['order_id'] ?? ''), 'message' => 'نسخه مبدأ سفارش منتشرشده قابل تشخیص نیست؛ از ایجاد سفارش تکراری جلوگیری شد.']]];
        }
        if (hash_equals($sourceHash, $sentSourceHash)
            && hash_equals($sourceMetaHash, $sentMetaHash)
            && cms_multilingual_sent_order_covers_package($sentOrder, $package)) {
            return ['status' => 'already-queued', 'order_id' => (string)($sentOrder['order_id'] ?? ''), 'failed' => []];
        }
    }
    // Once any initial locale order is confirmed sent, a stray duplicate unsent
    // initial order must not become mutable again; later revisions belong in join.
    if ($sent !== [] && $unsent !== null) {
        if (!cms_multilingual_retire_unpublished_order($unsent, 'سفارش اولیه تکراریِ دارای Outbox معتبر پس از ارسال نسخه اصلی بازنشسته شد؛ تغییرات بعدی فقط در سفارش تجمیعی ثبت می‌شوند.')) {
            return ['status' => 'order-state-conflict', 'failed' => [['order_id' => (string) ($unsent['order_id'] ?? ''), 'message' => 'سفارش اولیه باز فقط با شواهد Outbox قابل بازنشسته‌سازی است؛ وضعیت فعلی دست‌نخورده ماند.']]];
        }
        $unsent = null;
    }

    if ($sent === [] && $unsent === null && !$allowInitialCreation) {
        return ['status' => 'publication-required', 'order_id' => '', 'failed' => []];
    }

    $contentPendingCount = count($package['segments'] ?? []) + count($package['metadata_segments'] ?? []);
    if ($contentPendingCount < 1) return ['status' => 'no-delta', 'order_id' => '', 'failed' => []];
    $bundle = [
        'format' => 'kaveh-translation-bundle',
        'schema' => 2,
        'source_locale' => 'fa-IR',
        'created_at' => gmdate(DATE_ATOM),
        'pending_count' => $contentPendingCount,
        'content_packages' => [$package],
        'shared_packages' => [],
        'ai_ready' => true,
        'ai_instructions' => [
            'Translate this one source content package into its fixed target.locale.',
            'Translate only the body segments and metadata segments included in this package; do not rewrite content outside the package.',
            'Preserve every source identifier, path, source string, source hash, metadata_sha256 and structural field exactly.',
            'Preserve every numeric value, decimal value, range and sequence exactly, but localize digit glyphs to the target language: English must use ASCII digits (30, 250, 1400), never Persian or Arabic-Indic digits; Arabic must preserve the exact source digit glyphs and never convert them between Persian, Arabic-Indic or Latin forms (if the source has 2, return 2—not ۲ or ٢; if the source has ۲, return ۲—not 2 or ٢). Do not spell out numbers that are written as digits in the source; if the source spells out an ordinal or number in words, translate it in words and do not introduce new digits (for example, اولین must become first or its Arabic equivalent, never 1st or 1). Never add ISO, certification, standard or measurement codes unless that exact code is present in the corresponding source segment or is explicitly approved as a protected brand-reference token. Never convert Solar Hijri years/dates to Gregorian.',
            'MANDATORY FINAL QA: inspect every returned segment, metadata field, visible string and accessibility attribute before submitting. For Arabic, compare each digit glyph character-for-character with its source (ASCII 2 must remain 2; never substitute ۲ or ٢). For English, every digit must be ASCII. Remove all Persian-specific letters from every non-Persian target, including alt, title, aria-label and placeholder. Correct each violation before returning the response; do not rely on the CMS to repair it.',
            'Translate measurement units and surrounding wording naturally for the target locale (for example, ۲۵ میکرون may become 25 microns and ۵۰۰ میلی‌متر may become 500 mm in English), while preserving every numeric value, its order and its physical dimension. Never change microns into millimeters, kilograms into grams, or otherwise convert the measurement scale. Percent signs may use the target locale convention.',
            'Translate all visible text and accessibility attributes, including image alt, title, aria-label and placeholder. Translate country names to the conventional target-language name (for example, Türkiye becomes Turkey in English; «پرچم ترکیه» becomes Flag of Turkey). Do not leave Persian source copy in any non-Persian target language; in Arabic use standard Arabic spellings and do not retain Persian-specific letters.',
            'Read the brand_reference entrypoint and the documents listed in brand_reference.documents attached to this order before translating company or brand names. Use only approved public brand and company-name forms from that reference. Do not leave Persian source copy in any non-Persian target language; in Arabic use standard Arabic spellings and do not retain Persian-specific letters. If an official English or Arabic legal name is not confirmed there, do not invent one; use the approved public brand/site name.',
            'For page packages, especially page-builder HTML, keep UI copy compact and visually close to the source: button labels should remain short enough to preserve button width, headings and hero copy should not expand unnecessarily, and existing line breaks must remain in the same places. Prefer concise natural equivalents over literal word-for-word translations; never add a third visual line where the source is two if a concise equivalent exists. Articles may use freer, fuller phrasing because their layout is not constrained in the same way.',
            'Preserve every technical abbreviation, product code and Latin token found in the source or active brand_reference exactly in Latin letters. In RTL text, separate Latin tokens from native-script letters with spaces; never attach a conjunction or preposition directly to a code.',
            'Return the same kaveh-translation-bundle structure with every required translation completed.',
        ],
    ];

    if ($unsent !== null) {
        $orderId = (string)$unsent['order_id'];
        $order = $unsent;
        $order['automation_key'] = 'multilingual-initial:' . $contentId . ':' . $locale;
        $order['target_locales'] = [$locale];
        $order['pending_count'] = $contentPendingCount;
        $order['bundle'] = $bundle;
        $order['bundle_sha256'] = hash('sha256', json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $order['_kaveh_local_actor_id'] = $actorId;
        $order['status'] = 'open';
        $task = [
            'title' => 'ترجمه محتوا · ' . (string)($source['title'] ?? '') . ' · ' . $locale,
            'instructions' => 'این سفارش فقط برای همین برگه یا مقاله و همین زبان مقصد است. متن، ساختار و همه فیلدهای سئو را فقط برای همین بسته ترجمه کن. segmenter_version و تمام شناسه‌ها، pathها، source hashها و metadata fingerprintها را عیناً حفظ کن؛ مقدار مفقود در سفارش legacy را به‌عنوان نسخه ۱ تفسیر کن. مقدار و ترتیب همه عددها را دقیق حفظ کن، اما رقم‌ها را مطابق زبان مقصد بنویس: در انگلیسی فقط رقم لاتین مثل 30، 250 و 1400؛ هرگز رقم فارسی یا عربی‌هندی در متن انگلیسی نیاور. در عربی شکل رقم‌های مبدأ را دقیقاً حفظ کن و آن‌ها را به عربی‌هندی یا لاتین تبدیل نکن؛ مثلاً اگر مبدأ 2 است، مقصد نیز باید 2 باشد نه ۲ یا ٢، و اگر مبدأ ۲ است همان ۲ را حفظ کن نه 2 یا ٢. عددهایی را که در مبدأ به رقم نوشته شده‌اند به حروف تبدیل نکن؛ اگر عدد ترتیبی یا عددی در مبدأ با واژه آمده، آن را با واژه مقصد ترجمه کن و رقم تازه اضافه نکن. سال/تاریخ شمسی را به میلادی تبدیل نکن. واحدها را به زبان مقصد ترجمه کن، بدون تغییر مقدار عددی یا بُعد فیزیکی؛ میکرون را به میلی‌متر و کیلوگرم را به گرم تبدیل نکن. مثلاً ۲۵ میکرون می‌تواند در انگلیسی 25 microns و ۵۰۰ میلی‌متر می‌تواند 500 mm شود. پیش از ترجمه نام شرکت و برند، brand_reference متصل به سفارش را بخوان و فقط شکل‌های تأییدشده نام و برند را به کار ببر. متن فارسی را در هیچ زبان مقصد غیر فارسی باقی نگذار. در عربی از شکل نوشتاری عربی استفاده کن و حروف اختصاصی فارسی را باقی نگذار. اگر نام حقوقی انگلیسی/عربی در brand_reference تأیید نشده، آن را جعل نکن و از برند عمومی تأییدشده سایت استفاده کن. متن alt تصویر، نام کشورها و همه متن‌های قابل‌مشاهده را کامل ترجمه کن. برای برگه‌های صفحه‌ساز، متن دکمه و تیتر را کوتاه و هم‌اندازه متن فارسی نگه دار و شکست خط‌های موجود را تغییر نده؛ در مقالات آزادی بیشتری داری. همه کدهای فنی، شناسه‌های محصول و واژه‌های لاتین موجود در مبدأ یا brand_reference را دقیقاً حفظ کن. در متن راست‌به‌چپ، میان حروف فارسی/عربی و هر کد لاتین فاصله بگذار و حرف ربط یا حرف اضافه را به کد نچسبان. پیش از تحویل، همه قطعه‌ها و فیلدهای metadata را دوباره بررسی کن: در عربی رقم‌ها باید دقیقاً همان نویسه مبدأ باشند (2 نه ۲ و نه ٢)، در انگلیسی فقط رقم لاتین مجاز است و هیچ حرف اختصاصی فارسی نباید در متن یا ویژگی‌های دسترس‌پذیری مقصد باقی بماند.',
        ];

        $task['instructions'] .= "\n\nCRITICAL OUTPUT FORMAT: The original bundle is an immutable reference. Never return it, rewrite it, or copy its source/target/package JSON. Create the delivery JSON envelope with the exact order metadata: schema_version=1, module=multilingual, site_id copied unchanged from the order, order_id and internal_order_id copied unchanged, request_id and remote_order_filename copied unchanged, package_type=delivery, delivery_type=multilingual_translation_response, status=ready, and source_bundle_sha256 copied unchanged from bundle_sha256. Put the following exact object inside translation_response: {\"format\":\"kaveh-translation-response\",\"schema\":1,\"source_bundle_sha256\":\"<copy the exact bundle_sha256 from this order>\",\"content\":[{\"content_id\":\"<exact source.content_id>\",\"locale\":\"<exact target.locale>\",\"translations\":[{\"id\":\"<exact segment or metadata id>\",\"text\":\"<translation>\"}]}],\"shared\":[{\"locale\":\"<exact target_locale>\",\"translations\":[{\"key\":\"<exact key>\",\"id\":\"<exact id>\",\"text\":\"<translation>\"}]}]}. For body and metadata, output one record for every requested content package; include every segment id and every metadata id (meta_<field>) exactly once. For shared strings, output one record per requested locale and every key/id exactly once. Do not output any source text, paths, hashes other than source_bundle_sha256, target fields, numbers/IDs of the order, HTML, or extra fields. Keep identifiers as opaque strings; never translate, normalize, reformat or regenerate them. If any translation is uncertain, report the exact IDs for review and do not mark the delivery ready.";        try {
            if (($unsent['status'] ?? '') === 'send_failed') cms_order_chatgpt_update_local_order('multilingual', $orderId, ['status' => 'queued']);
            cms_order_chatgpt_queue_existing_order_update('multilingual', $orderId, $order, $task);
            cms_order_chatgpt_update_local_order('multilingual', $orderId, [
                'actor_id' => $actorId,
                'automation_key' => 'multilingual-initial:' . $contentId . ':' . $locale,
                'content_id' => $contentId,
                'content_title' => (string)($source['title'] ?? ''),
                'source_hash' => $sourceHash,
                'source_meta_hash' => $sourceMetaHash,
                'target_locales' => [$locale],
                'pending_count' => $contentPendingCount,
                'bundle_sha256' => $order['bundle_sha256'],
                'order_kind' => 'content',
            ]);
            return ['status' => 'order-updated', 'order_id' => $orderId, 'failed' => []];
        } catch (Throwable $exception) {
            return ['status' => 'order-failed', 'order_id' => $orderId, 'failed' => [['order_id' => $orderId, 'message' => substr($exception->getMessage(), 0, 1000)]]];
        }
    }

    if ($sent !== []) {
        $join = cms_multilingual_queue_locale_join_bundle($locale, [$package], [], $actorId);
        return $join + ['failed' => $join['failed'] ?? []];
    }

    if (cms_multilingual_order_bundle_size($bundle) > 700000) {
        return ['status' => 'order-size-limit', 'failed' => [['locale' => $locale, 'content_id' => $contentId, 'message' => 'حجم بسته ترجمه این محتوا از سقف امن GitHub بیشتر است.']]];
    }
    $orderId = 'ml-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
    $bundleHash = hash('sha256', json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $identity = cms_multilingual_next_content_order_identity($locale);
    $order = [
        'schema_version' => 1,
        'module' => 'multilingual',
        'order_id' => $orderId,
        'internal_order_id' => $orderId,
        'request_id' => $identity['request_id'],
        'remote_order_filename' => $identity['remote_order_filename'],
        'package_type' => 'translation_bundle_request',
        'status' => 'open',
        'created_at' => gmdate(DATE_ATOM),
        'automation_key' => 'multilingual-initial:' . $contentId . ':' . $locale,
        'target_locales' => [$locale],
        'pending_count' => $contentPendingCount,
        'bundle_sha256' => $bundleHash,
        'bundle' => $bundle,
        '_kaveh_local_actor_id' => $actorId,
    ];
    $task = [
        'title' => 'ترجمه محتوا · ' . (string)($source['title'] ?? '') . ' · ' . $locale,
        'instructions' => 'این سفارش فقط برای همین برگه یا مقاله و همین زبان مقصد است. متن، ساختار و همه فیلدهای سئو را فقط برای همین بسته ترجمه کن. segmenter_version و تمام شناسه‌ها، pathها، source hashها و metadata fingerprintها را عیناً حفظ کن؛ مقدار مفقود در سفارش legacy را به‌عنوان نسخه ۱ تفسیر کن. مقدار و ترتیب همه عددها را دقیق حفظ کن، اما رقم‌ها را مطابق زبان مقصد بنویس: در انگلیسی فقط رقم لاتین مثل 30، 250 و 1400؛ هرگز رقم فارسی یا عربی‌هندی در متن انگلیسی نیاور. در عربی شکل رقم‌های مبدأ را دقیقاً حفظ کن و آن‌ها را به عربی‌هندی یا لاتین تبدیل نکن؛ مثلاً اگر مبدأ 2 است، مقصد نیز باید 2 باشد نه ۲ یا ٢، و اگر مبدأ ۲ است همان ۲ را حفظ کن نه 2 یا ٢. عددهایی را که در مبدأ به رقم نوشته شده‌اند به حروف تبدیل نکن؛ اگر عدد ترتیبی یا عددی در مبدأ با واژه آمده، آن را با واژه مقصد ترجمه کن و رقم تازه اضافه نکن. سال/تاریخ شمسی را به میلادی تبدیل نکن. واحدها را به زبان مقصد ترجمه کن، بدون تغییر مقدار عددی. پیش از ترجمه نام شرکت و برند، brand_reference متصل به سفارش را بخوان و فقط شکل‌های تأییدشده نام و برند را به کار ببر. متن فارسی را در هیچ زبان مقصد غیر فارسی باقی نگذار. در عربی از شکل نوشتاری عربی استفاده کن و حروف اختصاصی فارسی را باقی نگذار. اگر نام حقوقی انگلیسی/عربی در brand_reference تأیید نشده، آن را جعل نکن و از برند عمومی تأییدشده سایت استفاده کن. متن alt تصویر، نام کشورها و همه متن‌های قابل‌مشاهده را کامل ترجمه کن. برای برگه‌های صفحه‌ساز، متن دکمه و تیتر را کوتاه و هم‌اندازه متن فارسی نگه دار و شکست خط‌های موجود را تغییر نده؛ در مقالات آزادی بیشتری داری. همه کدهای فنی، شناسه‌های محصول و واژه‌های لاتین موجود در مبدأ یا brand_reference را دقیقاً حفظ کن. در متن راست‌به‌چپ، میان حروف فارسی/عربی و هر کد لاتین فاصله بگذار و حرف ربط یا حرف اضافه را به کد نچسبان. پیش از تحویل، همه قطعه‌ها و فیلدهای metadata را دوباره بررسی کن: در عربی رقم‌ها باید دقیقاً همان نویسه مبدأ باشند (2 نه ۲ و نه ٢)، در انگلیسی فقط رقم لاتین مجاز است و هیچ حرف اختصاصی فارسی نباید در متن یا ویژگی‌های دسترس‌پذیری مقصد باقی بماند.',
    ];

    $task['instructions'] .= "\n\nCRITICAL OUTPUT FORMAT: The original bundle is an immutable reference. Never return it, rewrite it, or copy its source/target/package JSON. Create the delivery JSON envelope with the exact order metadata: schema_version=1, module=multilingual, site_id copied unchanged from the order, order_id and internal_order_id copied unchanged, request_id and remote_order_filename copied unchanged, package_type=delivery, delivery_type=multilingual_translation_response, status=ready, and source_bundle_sha256 copied unchanged from bundle_sha256. Put the following exact object inside translation_response: {\"format\":\"kaveh-translation-response\",\"schema\":1,\"source_bundle_sha256\":\"<copy the exact bundle_sha256 from this order>\",\"content\":[{\"content_id\":\"<exact source.content_id>\",\"locale\":\"<exact target.locale>\",\"translations\":[{\"id\":\"<exact segment or metadata id>\",\"text\":\"<translation>\"}]}],\"shared\":[{\"locale\":\"<exact target_locale>\",\"translations\":[{\"key\":\"<exact key>\",\"id\":\"<exact id>\",\"text\":\"<translation>\"}]}]}. For body and metadata, output one record for every requested content package; include every segment id and every metadata id (meta_<field>) exactly once. For shared strings, output one record per requested locale and every key/id exactly once. Do not output any source text, paths, hashes other than source_bundle_sha256, target fields, numbers/IDs of the order, HTML, or extra fields. Keep identifiers as opaque strings; never translate, normalize, reformat or regenerate them. If any translation is uncertain, report the exact IDs for review and do not mark the delivery ready.";    try {
        cms_order_chatgpt_queue_local('multilingual', $orderId, $order, $task);
        cms_order_chatgpt_update_local_order('multilingual', $orderId, [
            'actor_id' => $actorId,
            'automation_key' => 'multilingual-initial:' . $contentId . ':' . $locale,
            'content_id' => $contentId,
            'content_title' => (string)($source['title'] ?? ''),
            'source_hash' => $sourceHash,
            'source_meta_hash' => $sourceMetaHash,
            'target_locales' => [$locale],
            'pending_count' => $contentPendingCount,
            'bundle_sha256' => $bundleHash,
            'order_kind' => 'content',
        ]);
        return ['status' => 'order-created', 'order_id' => $orderId, 'failed' => []];
    } catch (Throwable $exception) {
        return ['status' => 'order-failed', 'order_id' => $orderId, 'failed' => [['order_id' => $orderId, 'message' => substr($exception->getMessage(), 0, 1000)]]];
    }
}

function cms_multilingual_create_auto_chatgpt_orders_for_content_unlocked(PDO $pdo, string $contentId, int $actorId, ?array $targetLocales = null, bool $allowInitialCreation = false): array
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
        return ['status' => 'waiting-for-seo-metadata', 'created' => [], 'failed' => []];
    }
    if (!cms_multilingual_content_seo_score_is_perfect($source)) {
        return ['status' => 'waiting-for-seo-score-100', 'created' => [], 'failed' => []];
    }

    $enabledLocales = array_values(array_map('strval', $pdo->query(
        'SELECT locale FROM mod_multilingual_languages
         WHERE is_enabled = 1 AND is_source = 0 ORDER BY locale'
    )->fetchAll(PDO::FETCH_COLUMN)));
    if ($targetLocales !== null) {
        $requested = [];
        foreach ($targetLocales as $locale) {
            if (!is_string($locale) || preg_match('/\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\z/D', $locale) !== 1) {
                throw new InvalidArgumentException('فهرست زبان‌های هدف سفارش ترجمه معتبر نیست.');
            }
            $requested[$locale] = true;
        }
        $locales = array_values(array_filter($enabledLocales, static fn(string $locale): bool => isset($requested[$locale])));
    } else {
        $locales = $enabledLocales;
    }
    if ($locales === []) return ['status' => 'no-enabled-target-languages', 'created' => [], 'failed' => []];

    $sourceMetaHash = cms_multilingual_source_metadata_hash($source);
    $currentLookup = $pdo->prepare(
        "SELECT source_hash, source_meta_hash, status, equivalence_verified
         FROM mod_multilingual_entries
         WHERE source_content_id = :id AND locale = :locale LIMIT 1"
    );
    $created = [];
    $failed = [];
    $localeResults = [];
    foreach ($locales as $locale) {
        $currentLookup->execute(['id' => $contentId, 'locale' => $locale]);
        $existingTranslation = $currentLookup->fetch(PDO::FETCH_ASSOC);
        // Export first so newly supported source fields (for example text inside page-builder HTML)
        // are not hidden by an otherwise current published translation record.
        $package = cms_multilingual_export_package($pdo, $contentId, $locale);
        $existingIsCurrent = is_array($existingTranslation)
            && ($existingTranslation['status'] ?? '') === 'published'
            && (int)($existingTranslation['equivalence_verified'] ?? 0) === 1
            && is_string($existingTranslation['source_hash'] ?? null)
            && hash_equals((string)$source['source_hash'], (string)$existingTranslation['source_hash'])
            && is_string($existingTranslation['source_meta_hash'] ?? null)
            && hash_equals($sourceMetaHash, (string)$existingTranslation['source_meta_hash']);
        if ($existingIsCurrent
            && ($package['segments'] ?? []) === []
            && ($package['metadata_segments'] ?? []) === []) {
            $localeResults[$locale] = 'already-translated';
            continue;
        }
        if (($package['segments'] ?? []) === [] && ($package['metadata_segments'] ?? []) === []) {
            // A non-translatable source change can rebuild translated HTML from approved memory without an AI order.
            cms_multilingual_import_and_store($pdo, $package);
            cms_multilingual_publish_entry($pdo, $contentId, $locale, $actorId, true);
            $localeResults[$locale] = 'rebuilt-from-memory';
            continue;
        }
        $result = cms_multilingual_queue_content_locale_order($pdo, $source, $locale, $package, $actorId, $allowInitialCreation);
        if (is_string($result['order_id'] ?? null) && $result['order_id'] !== '') $created[] = $result['order_id'];
        if (!empty($result['failed'])) foreach ($result['failed'] as $failure) if (is_array($failure)) $failed[] = $failure + ['locale' => $locale, 'content_id' => $contentId];
        $localeResults[$locale] = (string)($result['status'] ?? 'checked');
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
 * Rebuild a canonical bundle from a translation-only response and the immutable
 * request. The model never gets to rewrite source JSON, IDs, paths or metadata.
 */
function cms_multilingual_translation_response_to_bundle(array $requested, array $response, string $bundleHash): array
{
    if (array_diff(array_keys($response), ['format', 'schema', 'source_bundle_sha256', 'content', 'shared']) !== []
        || ($response['format'] ?? null) !== 'kaveh-translation-response'
        || ($response['schema'] ?? null) !== 1
        || !is_array($response['content'] ?? null) || !array_is_list($response['content'])
        || !is_array($response['shared'] ?? null) || !array_is_list($response['shared'])) {
        throw new CmsMultilingualResponseViolation('قالب پاسخ مستقل ترجمه کامل یا معتبر نیست.');
    }
    if (!is_string($response['source_bundle_sha256'] ?? null)
        || preg_match('/\\A[a-f0-9]{64}\\z/D', $bundleHash) !== 1
        || !hash_equals($bundleHash, hash('sha256', json_encode($requested, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)))
        || !hash_equals($bundleHash, (string) $response['source_bundle_sha256'])) {
        throw new InvalidArgumentException('اثر انگشت پاسخ با سفارش immutable مطابقت ندارد.');
    }

    $bundle = $requested;
    $expectedContent = [];
    foreach (($bundle['content_packages'] ?? []) as $index => $package) {
        if (!is_array($package)) throw new InvalidArgumentException('بسته محتوایی مرجع معتبر نیست.');
        $contentId = (string) ($package['source']['content_id'] ?? '');
        $locale = (string) ($package['target']['locale'] ?? '');
        $key = $contentId . "\\0" . $locale;
        if ($contentId === '' || $locale === '' || isset($expectedContent[$key])) {
            throw new InvalidArgumentException('هویت بسته محتوایی مرجع تکراری یا ناقص است.');
        }
        $expected = [];
        foreach (($package['segments'] ?? []) as $segment) {
            if (!is_array($segment) || !is_string($segment['id'] ?? null) || $segment['id'] === '' || isset($expected[$segment['id']])) {
                throw new InvalidArgumentException('شناسه قطعه متن مرجع معتبر یا یکتا نیست.');
            }
            $expected[$segment['id']] = ['kind' => 'body', 'index' => null];
        }
        foreach (($package['metadata_segments'] ?? []) as $metadata) {
            if (!is_array($metadata) || !is_string($metadata['id'] ?? null)
                || !is_string($metadata['field'] ?? null) || $metadata['id'] !== 'meta_' . $metadata['field']
                || isset($expected[$metadata['id']])) {
                throw new InvalidArgumentException('شناسه فیلد فراداده مرجع معتبر یا یکتا نیست.');
            }
            $expected[$metadata['id']] = ['kind' => 'metadata', 'field' => $metadata['field']];
        }
        $expectedContent[$key] = ['index' => $index, 'ids' => $expected];
    }

    if (count($response['content']) !== count($expectedContent)) {
        throw new CmsMultilingualResponseViolation('تعداد بسته‌های ترجمه پاسخ با سفارش اصلی برابر نیست.');
    }
    $seenContent = [];
    foreach ($response['content'] as $record) {
        if (!is_array($record)
            || array_diff(array_keys($record), ['content_id', 'locale', 'translations']) !== []
            || !is_string($record['content_id'] ?? null)
            || !is_string($record['locale'] ?? null)
            || !is_array($record['translations'] ?? null) || !array_is_list($record['translations'])) {
            throw new CmsMultilingualResponseViolation('رکورد ترجمه محتوا در پاسخ مستقل معتبر نیست.');
        }
        $key = $record['content_id'] . "\\0" . $record['locale'];
        $expectedPackage = $expectedContent[$key] ?? null;
        if (!is_array($expectedPackage) || isset($seenContent[$key])) {
            throw new CmsMultilingualResponseViolation('پاسخ شامل بسته محتوایی ناشناخته یا تکراری است.');
        }
        $seenContent[$key] = true;
        $expectedIds = $expectedPackage['ids'];
        $seenIds = [];
        foreach ($record['translations'] as $translation) {
            if (!is_array($translation)
                || array_diff(array_keys($translation), ['id', 'text']) !== []
                || !is_string($translation['id'] ?? null)
                || !is_string($translation['text'] ?? null) || trim($translation['text']) === ''
                || preg_match('//u', $translation['text']) !== 1
                || !array_key_exists($translation['id'], $expectedIds)
                || isset($seenIds[$translation['id']])) {
                throw new CmsMultilingualResponseViolation('پاسخ شامل ترجمه خالی، تکراری یا شناسه خارج از سفارش است.');
            }
            $seenIds[$translation['id']] = true;
            $targetIndex = $expectedPackage['index'];
            $descriptor = $expectedIds[$translation['id']];
            if ($descriptor['kind'] === 'body') {
                foreach ($bundle['content_packages'][$targetIndex]['segments'] as &$segment) {
                    if (($segment['id'] ?? null) === $translation['id']) {
                        $segment['translation'] = $translation['text'];
                        break;
                    }
                }
                unset($segment);
            } else {
                $bundle['content_packages'][$targetIndex]['target'][$descriptor['field']] = $translation['text'];
            }
        }
        if (count($seenIds) !== count($expectedIds)) {
            throw new CmsMultilingualResponseViolation('یک یا چند قطعه ترجمه در پاسخ مستقل جا افتاده است.');
        }
    }

    $expectedShared = [];
    foreach (($bundle['shared_packages'] ?? []) as $package) {
        if (!is_array($package)) throw new InvalidArgumentException('بسته رشته‌های مشترک مرجع معتبر نیست.');
        $locale = (string) ($package['target_locale'] ?? '');
        foreach (($package['segments'] ?? []) as $segment) {
            if (!is_array($segment) || !is_string($segment['key'] ?? null)
                || !is_string($segment['id'] ?? null)) {
                throw new InvalidArgumentException('شناسه رشته مشترک مرجع معتبر نیست.');
            }
            $key = $locale . "\\0" . $segment['key'];
            if (isset($expectedShared[$key])) throw new InvalidArgumentException('رشته مشترک مرجع تکراری است.');
            $expectedShared[$key] = ['locale' => $locale, 'key' => $segment['key'], 'id' => $segment['id']];
        }
    }
    $expectedSharedLocales = [];
    foreach ($expectedShared as $entry) $expectedSharedLocales[$entry['locale']] = true;
    if (count($response['shared']) !== count($expectedSharedLocales)) {
        throw new CmsMultilingualResponseViolation('تعداد بسته‌های رشته مشترک پاسخ با سفارش اصلی برابر نیست.');
    }
    $seenSharedLocales = [];
    $seenSharedKeys = [];
    foreach ($response['shared'] as $record) {
        if (!is_array($record)
            || array_diff(array_keys($record), ['locale', 'translations']) !== []
            || !is_string($record['locale'] ?? null)
            || !is_array($record['translations'] ?? null) || !array_is_list($record['translations'])
            || !isset($expectedSharedLocales[$record['locale']]) || isset($seenSharedLocales[$record['locale']])) {
            throw new CmsMultilingualResponseViolation('بسته رشته‌های مشترک پاسخ ناشناخته یا تکراری است.');
        }
        $seenSharedLocales[$record['locale']] = true;
        foreach ($record['translations'] as $translation) {
            if (!is_array($translation)
                || array_diff(array_keys($translation), ['key', 'id', 'text']) !== []
                || !is_string($translation['key'] ?? null)
                || !is_string($translation['id'] ?? null) || !is_string($translation['text'] ?? null)
                || trim($translation['text']) === '' || preg_match('//u', $translation['text']) !== 1) {
                throw new CmsMultilingualResponseViolation('ترجمه رشته مشترک پاسخ ناقص یا نامعتبر است.');
            }
            $key = $record['locale'] . "\\0" . $translation['key'];
            $expected = $expectedShared[$key] ?? null;
            if (!is_array($expected) || $expected['id'] !== $translation['id'] || isset($seenSharedKeys[$key])) {
                throw new CmsMultilingualResponseViolation('کلید یا شناسه رشته مشترک پاسخ با سفارش اصلی مطابقت ندارد.');
            }
            $seenSharedKeys[$key] = true;
            foreach ($bundle['shared_packages'] as &$package) {
                if (($package['target_locale'] ?? null) !== $record['locale']) continue;
                foreach ($package['segments'] as &$segment) {
                    if (($segment['key'] ?? null) === $translation['key']) {
                        $segment['translation'] = $translation['text'];
                        break;
                    }
                }
                unset($segment);
            }
            unset($package);
        }
    }
    if (count($seenSharedKeys) !== count($expectedShared)) {
        throw new CmsMultilingualResponseViolation('یک یا چند رشته مشترک در پاسخ مستقل جا افتاده است.');
    }
    return $bundle;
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
                || (($package['schema'] ?? null) === 3 && array_key_exists('segmenter_version', $package)
                    && !in_array($package['segmenter_version'], [1, 2], true))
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
                // The segmenter determines the expected source manifest. A delivery
                // must retain the exact order version; omitted legacy values mean v1.
                'segmenter_version' => ($package['schema'] ?? null) === 3
                    ? (int) ($package['segmenter_version'] ?? 1) : null,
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

/**
 * Resolve old needs_revision deliveries once a newer imported order has filled
 * every still-missing segment for the exact same source revision and locale.
 * The failed delivery remains on disk for audit; only its stale queue state changes.
 */
function cms_order_chatgpt_multilingual_resolve_covered_revisions(PDO $pdo, string $completedOrderId): array
{
    if (!cms_order_chatgpt_id_valid($completedOrderId)) return [];
    $resolved = [];
    foreach (cms_order_chatgpt_local_orders('multilingual') as $candidate) {
        $oldId = $candidate['order_id'] ?? null;
        if (!is_string($oldId) || $oldId === $completedOrderId
            || ($candidate['status'] ?? '') !== 'needs_revision'
            || !is_array($candidate['bundle'] ?? null)) continue;
        $oldBundle = $candidate['bundle'];
        $contentPackages = $oldBundle['content_packages'] ?? null;
        // Do not infer completion for shared-string orders; their coverage has a
        // different identity and must be reconciled by the shared-memory path.
        if (!is_array($contentPackages) || !array_is_list($contentPackages) || $contentPackages === []
            || !is_array($oldBundle['shared_packages'] ?? null) || $oldBundle['shared_packages'] !== []) continue;
        $fullyCovered = true;
        foreach ($contentPackages as $oldPackage) {
            $contentId = $oldPackage['source']['content_id'] ?? null;
            $locale = $oldPackage['target']['locale'] ?? null;
            if (!is_string($contentId) || !is_string($locale)
                || !is_string($oldPackage['source']['sha256'] ?? null)
                || !is_string($oldPackage['source']['metadata_sha256'] ?? null)) {
                $fullyCovered = false;
                break;
            }
            try {
                $currentDelta = cms_multilingual_export_package($pdo, $contentId, $locale);
            } catch (Throwable) {
                $fullyCovered = false;
                break;
            }
            if (($currentDelta['source']['sha256'] ?? null) !== $oldPackage['source']['sha256']
                || ($currentDelta['source']['metadata_sha256'] ?? null) !== $oldPackage['source']['metadata_sha256']
                || ($currentDelta['segments'] ?? []) !== []
                || ($currentDelta['metadata_segments'] ?? []) !== []) {
                $fullyCovered = false;
                break;
            }
        }
        if (!$fullyCovered) continue;

        $note = 'همه قطعه‌های این سفارش برای همان نسخه محتوا و زبان، با سفارش ترجمه جدیدتر ثبت شده‌اند؛ تحویل قبلی فقط برای سابقه نگهداری شد.';
        cms_order_chatgpt_update_local_order('multilingual', $oldId, [
            'status' => 'superseded',
            'status_note' => $note,
            'superseded_by_order_id' => $completedOrderId,
            'superseded_at' => gmdate(DATE_ATOM),
        ]);
        try {
            $remotePath = cms_order_chatgpt_remote_order_path('multilingual', 'orders', $oldId, $candidate);
            $remoteOrder = cms_order_chatgpt_github_read($remotePath);
            $remoteId = $remoteOrder['internal_order_id'] ?? $remoteOrder['order_id'] ?? null;
            if (cms_order_chatgpt_remote_record_belongs_to_site($remoteOrder)
                && ($remoteOrder['module'] ?? null) === 'multilingual'
                && $remoteId === $oldId) {
                $remoteOrder['status'] = 'superseded';
                $remoteOrder['queue_status'] = 'superseded';
                $remoteOrder['status_note'] = $note;
                $remoteOrder['superseded_by_order_id'] = $completedOrderId;
                $remoteOrder['superseded_at'] = gmdate(DATE_ATOM);
                cms_order_chatgpt_github_write($remotePath, $remoteOrder, 'Resolve covered multilingual revision ' . $oldId);
            }
        } catch (Throwable $remoteError) {
            error_log('Covered multilingual revision status sync deferred for ' . $oldId . ': ' . get_class($remoteError));
            cms_order_chatgpt_update_local_order('multilingual', $oldId, ['remote_status_sync_pending' => true]);
        }
        $resolved[] = $oldId;
    }
    return $resolved;
}

function cms_order_chatgpt_import_multilingual(): array
{
    $sync = cms_order_chatgpt_sync_module('multilingual');
    $imported = [];
    $ignored = $sync['ignored'] ?? [];
    $ignoredDetails = is_array($sync['ignored_details'] ?? null) ? $sync['ignored_details'] : [];
    $failures = [];
    $deferred = [];
    $resolvedRevisionOrders = [];
    $revisionOrdersCreated = [];
    $revisionOrdersReturned = [];
    $revisionOrderLinks = [];

    // Sync first so authoritative remote needs_revision markers are reconciled.
    // Also retry returned source orders whose recorded replacement is missing or terminal.
    // Do this before the delivery loop; rejected/returned source deliveries are skipped below.
    $revisionActors = [];
    $localRevisionOrders = cms_order_chatgpt_local_orders('multilingual');
    $localRevisionOrdersById = [];
    foreach ($localRevisionOrders as $candidateOrder) {
        $candidateId = (string) ($candidateOrder['order_id'] ?? '');
        if ($candidateId !== '' && cms_order_chatgpt_id_valid($candidateId)) {
            $localRevisionOrdersById[$candidateId] = $candidateOrder;
        }
    }
    foreach ($localRevisionOrders as $candidateOrder) {
        if (!cms_multilingual_order_needs_revision_rebuild($candidateOrder, $localRevisionOrdersById)) continue;
        $candidateActorId = (int) ($candidateOrder['actor_id'] ?? 0);
        // Legacy orders without a recorded actor have no provable owner. Do not
        // assign them to whichever administrator happens to refresh the queue.
        if ($candidateActorId > 0) $revisionActors[$candidateActorId] = true;
        else {
            $failures[] = [
                'order_id' => (string) ($candidateOrder['order_id'] ?? ''),
                'type' => 'LegacyRevisionOrderOwnershipUnknown',
                'message' => 'مالک سفارش ترجمه قدیمی ثبت نشده است؛ برای جلوگیری از اتصال سفارش مدیر دیگر، بازسازی خودکار متوقف شد.',
            ];
        }
    }
    foreach (array_keys($revisionActors) as $revisionActorId) {
        try {
            $revisionResult = cms_multilingual_requeue_needs_revision_orders(cms_auth_db(), (int) $revisionActorId);
            foreach (($revisionResult['created'] ?? []) as $revisionOrderId) {
                if (is_string($revisionOrderId) && $revisionOrderId !== '') $revisionOrdersCreated[] = $revisionOrderId;
            }
            foreach (($revisionResult['returned'] ?? []) as $returnedOrderId) {
                if (is_string($returnedOrderId) && $returnedOrderId !== '') $revisionOrdersReturned[] = $returnedOrderId;
            }
            foreach (($revisionResult['replacement_links'] ?? []) as $replacementLink) {
                if (is_array($replacementLink)
                    && is_string($replacementLink['returned_order_id'] ?? null)
                    && is_string($replacementLink['replacement_order_id'] ?? null)) {
                    $revisionOrderLinks[] = $replacementLink;
                }
            }
            foreach (($revisionResult['failed'] ?? []) as $revisionFailure) {
                if (is_array($revisionFailure)) {
                    $failureContext = [];
                    foreach (['locale', 'content_id', 'order_kind', 'replacement_order_id'] as $contextKey) {
                        if (is_scalar($revisionFailure[$contextKey] ?? null) && (string) $revisionFailure[$contextKey] !== '') {
                            $failureContext[] = $contextKey . '=' . (string) $revisionFailure[$contextKey];
                        }
                    }
                    $failureMessage = (string) ($revisionFailure['message'] ?? 'ساخت سفارش جایگزین ناموفق بود.');
                    if ($failureContext !== []) $failureMessage .= ' [' . implode(', ', $failureContext) . ']';
                    $failures[] = [
                        'order_id' => (string) ($revisionFailure['order_id'] ?? ''),
                        'type' => 'RevisionOrderCreationFailure',
                        'message' => $failureMessage,
                    ];
                }
            }
            foreach (($revisionResult['failed'] ?? []) as $revisionFailure) {
                if (is_array($revisionFailure)) {
                    error_log('Multilingual correction order could not be created: '
                        . substr((string) ($revisionFailure['message'] ?? 'unknown error'), 0, 500));
                }
            }
        } catch (Throwable $revisionError) {
            $revisionFailureMessage = get_class($revisionError) . ': ' . substr($revisionError->getMessage(), 0, 1500);
            $failures[] = [
                'order_id' => '',
                'type' => 'RevisionOrderRebuildFailure',
                'message' => $revisionFailureMessage,
            ];
            error_log('Multilingual correction-order rebuild deferred: ' . $revisionFailureMessage);
        }
    }
    foreach ($sync['deliveries'] ?? [] as $orderId) {
        $remoteOrder = null;
        $remoteOrderPath = null;
        $bundleReadyForImport = false;
        $deliveryPath = cms_order_chatgpt_local_path('deliveries', 'multilingual', (string) $orderId);
        try {
            $localOrderPath = cms_order_chatgpt_local_path('orders', 'multilingual', (string) $orderId);
            $localOrder = cms_order_chatgpt_json_read($localOrderPath);
            if (in_array(($localOrder['status'] ?? ''), ['completed', 'received', 'superseded', 'cancelled', 'rejected', 'returned', 'needs_revision'], true)) {
                // A rejected order is handled only by the replacement builder above.
                // Never re-import its original delivery in the same pass, even when
                // replacement creation must be retried on the next refresh.
                $ignored[] = $orderId;
                $ignoredDetails[] = ['module' => 'multilingual', 'kind' => 'deliveries', 'file' => (string) ($localOrder['remote_order_filename'] ?? $orderId), 'order_id' => (string) $orderId, 'reason_code' => 'terminal_order_status', 'reason' => 'این سفارش مرجوعی، تکمیل‌شده یا جایگزین‌شده است؛ تحویل قدیمی آن دوباره وارد نمی‌شود.', 'classification' => 'terminal'];
                continue;
            }
            $deliverySha = is_file($deliveryPath) ? hash_file('sha256', $deliveryPath) : false;
            if (is_string($localOrder['failed_delivery_sha256'] ?? null)
                && is_string($deliverySha)
                && hash_equals($localOrder['failed_delivery_sha256'], $deliverySha)) {
                $ignored[] = $orderId;
                $ignoredDetails[] = ['module' => 'multilingual', 'kind' => 'deliveries', 'file' => (string) ($localOrder['remote_order_filename'] ?? $orderId), 'order_id' => (string) $orderId, 'reason_code' => 'unchanged_failed_delivery', 'reason' => 'این اثر انگشت تحویل قبلاً با خطای دائمی ثبت شده است؛ برای جلوگیری از تکرار بی‌پایان همان فایل دوباره وارد نشد.', 'classification' => 'terminal'];
                continue;
            }
            $delivery = cms_order_chatgpt_local_delivery('multilingual', (string) $orderId);

            // The immutable GitHub order is canonical. A local order snapshot may
            // predate the final remote metadata normalization; never compare a
            // delivery against a stale local bundle when the remote order can be
            // independently verified.
            $remoteOrderPath = cms_order_chatgpt_remote_order_path('multilingual', 'orders', (string) $orderId, $localOrder);
            $remoteOrder = cms_order_chatgpt_github_read($remoteOrderPath);
            $remoteOrderId = $remoteOrder['internal_order_id'] ?? $remoteOrder['order_id'] ?? null;
            $remoteRequestId = $remoteOrder['request_id'] ?? null;
            $remoteFilename = $remoteOrder['remote_order_filename'] ?? null;
            $remoteBundle = $remoteOrder['bundle'] ?? null;
            $remoteBundleSha = $remoteOrder['bundle_sha256'] ?? null;
            $localRequestId = $localOrder['request_id'] ?? null;
            $localFilename = $localOrder['remote_order_filename'] ?? null;
            if (!cms_order_chatgpt_remote_record_belongs_to_site($remoteOrder)
                || ($remoteOrder['module'] ?? null) !== 'multilingual'
                || ($remoteOrder['order_id'] ?? null) !== $remoteOrderId
                || ($remoteOrder['internal_order_id'] ?? null) !== $remoteOrderId
                || ($localOrder['order_id'] ?? null) !== $orderId
                || (isset($localOrder['internal_order_id']) && $localOrder['internal_order_id'] !== $orderId)
                || $remoteOrderId !== $orderId
                || !is_string($remoteRequestId)
                || !is_string($remoteFilename)
                || $remoteFilename !== $remoteRequestId . '.json'
                || (is_string($localRequestId) && $localRequestId !== $remoteRequestId)
                || (is_string($localFilename) && $localFilename !== $remoteFilename)
                || !is_array($remoteBundle)
                || !is_string($remoteBundleSha)
                || preg_match('/\\A[a-f0-9]{64}\\z/D', $remoteBundleSha) !== 1
                || !hash_equals($remoteBundleSha, hash('sha256', json_encode($remoteBundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)))) {
                throw new InvalidArgumentException('هویت یا بسته سفارش مرجع GitHub معتبر نیست؛ سفارش محلی با نسخه اصلی تطبیق ندارد.');
            }
            $responseMode = ($delivery['delivery_type'] ?? '') === 'multilingual_translation_response';
            $legacyBundleMode = ($delivery['delivery_type'] ?? '') === 'multilingual_translation_bundle';
            if (($delivery['schema_version'] ?? null) !== 1
                || ($delivery['module'] ?? null) !== 'multilingual'
                || ($delivery['site_id'] ?? null) !== cms_order_chatgpt_site_id()
                || ($delivery['order_id'] ?? null) !== $remoteOrderId
                || ($delivery['internal_order_id'] ?? null) !== $remoteOrderId
                || ($delivery['request_id'] ?? null) !== $remoteRequestId
                || ($delivery['remote_order_filename'] ?? null) !== $remoteFilename
                || ($delivery['package_type'] ?? '') !== 'delivery'
                || (!$responseMode && !$legacyBundleMode)
                || ($delivery['status'] ?? '') !== 'ready'
                || !is_string($delivery['source_bundle_sha256'] ?? null)
                || !hash_equals($remoteBundleSha, $delivery['source_bundle_sha256'])) {
                throw new InvalidArgumentException('ساختار یا شناسه تحویل ترجمه با سفارش اصلی GitHub مطابقت ندارد.');
            }
            if ($responseMode) {
                if (!is_array($delivery['translation_response'] ?? null)
                    || array_key_exists('bundle', $delivery)) {
                    throw new InvalidArgumentException('پاسخ مستقل ترجمه نباید فایل یا ساختار اصلی سفارش را بازنویسی کند.');
                }
                $importBundle = cms_multilingual_translation_response_to_bundle(
                    $remoteBundle,
                    $delivery['translation_response'],
                    $remoteBundleSha
                );
            } else {
                if (array_key_exists('translation_response', $delivery)
                    || !is_array($delivery['bundle'] ?? null)
                    || ($delivery['bundle']['format'] ?? null) !== 'kaveh-translation-bundle'
                    || !in_array(($delivery['bundle']['schema'] ?? null), [1, 2], true)) {
                    throw new InvalidArgumentException('بسته تحویل قدیمی ترجمه معتبر نیست.');
                }
                $importBundle = $delivery['bundle'];
            }
            if (($importBundle['format'] ?? null) !== 'kaveh-translation-bundle'
                || !in_array(($importBundle['schema'] ?? null), [1, 2], true)
                || ($importBundle['source_locale'] ?? null) !== 'fa-IR'
                || !cms_multilingual_delivery_matches_order_bundle($remoteBundle, $importBundle)) {
                throw new InvalidArgumentException('شناسه‌ها یا ساختار ترجمه با سفارش اصلی GitHub مطابقت ندارد.');
            }
            $actorId = (int) ($localOrder['actor_id'] ?? 0);
            if ($actorId < 1) throw new RuntimeException('مدیر ثبت‌کننده سفارش برای ثبت ممیزی پیدا نشد.');
            $bundleReadyForImport = true;
            $result = cms_multilingual_import_bundle(cms_auth_db(), $importBundle, $actorId);
            $resolvedRevisionOrders = array_merge(
                $resolvedRevisionOrders,
                cms_order_chatgpt_multilingual_resolve_covered_revisions(cms_auth_db(), (string) $orderId)
            );
            try {
                $remoteOrder['status'] = 'received';
                $remoteOrder['queue_status'] = 'completed';
                $remoteOrder['received_at'] = gmdate(DATE_ATOM);
                cms_order_chatgpt_github_write($remoteOrderPath, $remoteOrder, 'Complete multilingual translation order ' . $orderId);
            } catch (Throwable $remoteError) {
                error_log('Multilingual remote order status update deferred: ' . get_class($remoteError));
            }
            cms_order_chatgpt_mark_completed('multilingual', (string) $orderId, $result);
            $imported[] = $orderId;
            // A completed correction may have contained only the shared-string
            // delta. Reconcile only the returned source orders linked to this
            // replacement now that its delivery is fully imported.
            try {
                $postDeliveryRecovery = cms_multilingual_requeue_needs_revision_orders(
                    cms_auth_db(),
                    $actorId,
                    (string) $orderId
                );
                foreach (($postDeliveryRecovery['created'] ?? []) as $revisionOrderId) {
                    if (is_string($revisionOrderId) && $revisionOrderId !== '') $revisionOrdersCreated[] = $revisionOrderId;
                }
                foreach (($postDeliveryRecovery['returned'] ?? []) as $returnedOrderId) {
                    if (is_string($returnedOrderId) && $returnedOrderId !== '') $revisionOrdersReturned[] = $returnedOrderId;
                }
                foreach (($postDeliveryRecovery['replacement_links'] ?? []) as $replacementLink) {
                    if (is_array($replacementLink)
                        && is_string($replacementLink['returned_order_id'] ?? null)
                        && is_string($replacementLink['replacement_order_id'] ?? null)) {
                        $revisionOrderLinks[] = $replacementLink;
                    }
                }
                foreach (($postDeliveryRecovery['failed'] ?? []) as $revisionFailure) {
                    if (is_array($revisionFailure)) {
                        $failures[] = [
                            'order_id' => (string) ($revisionFailure['order_id'] ?? $orderId),
                            'type' => 'PostDeliveryRevisionRecoveryFailure',
                            'message' => (string) ($revisionFailure['message'] ?? 'بازیابی سفارش اصلاحی پس از دریافت موفق ناموفق بود.'),
                        ];
                    }
                }
            } catch (Throwable $recoveryError) {
                $recoveryMessage = get_class($recoveryError) . ': ' . substr($recoveryError->getMessage(), 0, 1000);
                $failures[] = [
                    'order_id' => (string) $orderId,
                    'type' => 'PostDeliveryRevisionRecoveryFailure',
                    'message' => $recoveryMessage,
                ];
                error_log('Post-delivery multilingual correction recovery deferred: ' . $recoveryMessage);
            }
        } catch (Throwable $exception) {
            $note = substr($exception->getMessage(), 0, 1500);
            $deliverySha = is_file($deliveryPath) ? hash_file('sha256', $deliveryPath) : false;
            $staleSourceSnapshot = $exception instanceof DomainException
                && str_contains($note, 'منبع فارسی پس از تهیه فایل ترجمه تغییر کرده است');
            $invalidTranslationContent = $exception instanceof CmsMultilingualRecoverableTranslationViolation;
            $localeTemporarilyDisabled = str_contains($note, 'زبان مقصد فعال نیست')
                || str_contains($note, 'زبان مقصد بسته ترجمه فعال نیست')
                || str_contains($note, 'زبان مشترک بسته فعال نیست')
                || str_contains($note, 'زبان مقصد هنگام ورود ترجمه غیرفعال شده است')
                || str_contains($note, 'زبان مقصد هنگام انتشار غیرفعال شده است')
                || str_contains($note, 'تنظیمات زبان مقصد هنگام انتشار تغییر کرده است')
                || str_contains($note, 'زبان مقصد غیرفعال است');
            if ($localeTemporarilyDisabled) {
                // A disabled locale is an administrative pause, not a bad translation.
                // Keep the delivery untouched so the same verified file can be imported
                // after the locale is enabled again; do not poison its content hash.
                $deferred[] = $orderId;
                continue;
            }
            if ($staleSourceSnapshot) {
                try {
                    cms_order_chatgpt_update_local_order('multilingual', (string) $orderId, [
                        'status' => 'superseded',
                        'status_note' => $note,
                        'failed_delivery_sha256' => is_string($deliverySha) ? $deliverySha : null,
                        'superseded_at' => gmdate(DATE_ATOM),
                    ]);
                    if (is_array($remoteOrder) && is_string($remoteOrderPath)) {
                        $remoteOrder['status'] = 'superseded';
                        $remoteOrder['queue_status'] = 'superseded';
                        $remoteOrder['status_note'] = $note;
                        $remoteOrder['superseded_at'] = gmdate(DATE_ATOM);
                        cms_order_chatgpt_github_write(
                            $remoteOrderPath,
                            $remoteOrder,
                            'Supersede stale multilingual translation order ' . $orderId
                        );
                    }
                } catch (Throwable $statusError) {
                    error_log('Stale multilingual order could not be superseded remotely: ' . get_class($statusError));
                }
                $ignored[] = $orderId;
                $ignoredDetails[] = ['module' => 'multilingual', 'kind' => 'deliveries', 'file' => (string) ($localOrder['remote_order_filename'] ?? $orderId), 'order_id' => (string) $orderId, 'reason_code' => 'stale_source_snapshot', 'reason' => 'منبع فارسی پس از ساخت سفارش تغییر کرده است؛ سفارش قدیمی کنار گذاشته شد و باید فقط نسخه جایگزین بر پایه منبع تازه پردازش شود.', 'classification' => 'terminal'];
                continue;
            }
            $failures[] = ['order_id' => (string) $orderId, 'type' => get_class($exception), 'message' => $note];
            if ($exception instanceof InvalidArgumentException || $exception instanceof DomainException) {
                try {
                    cms_order_chatgpt_update_local_order('multilingual', (string) $orderId, [
                        'status' => 'needs_revision',
                        'status_note' => $note,
                        'failed_delivery_sha256' => is_string($deliverySha) ? $deliverySha : null,
                    ]);
                    $revisionOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'multilingual', (string) $orderId));
                    $statusRequestId = is_string($revisionOrder['request_id'] ?? null) ? $revisionOrder['request_id'] : (is_array($remoteOrder) && is_string($remoteOrder['request_id'] ?? null) ? $remoteOrder['request_id'] : '');
                    $statusFilename = is_string($revisionOrder['remote_order_filename'] ?? null) ? $revisionOrder['remote_order_filename'] : (is_array($remoteOrder) && is_string($remoteOrder['remote_order_filename'] ?? null) ? $remoteOrder['remote_order_filename'] : '');
                    $statusRecord = [
                        'schema_version' => 1,
                        'site_id' => cms_order_chatgpt_site_id(),
                        'module' => 'multilingual',
                        'order_id' => (string) $orderId,
                        'internal_order_id' => (string) $orderId,
                        'request_id' => $statusRequestId,
                        'remote_order_filename' => $statusFilename,
                        'status' => 'needs_revision',
                        'updated_at' => gmdate(DATE_ATOM),
                        'note' => $note,
                    ];
                    cms_order_chatgpt_github_write(
                        cms_order_chatgpt_remote_order_path('multilingual', 'status', (string) $orderId, $revisionOrder),
                        $statusRecord,
                        'Request revision for multilingual order ' . $orderId
                    );
                } catch (Throwable $statusError) {
                    error_log('Multilingual needs-revision status could not be saved: ' . get_class($statusError));
                }
                $ignored[] = $orderId;
                $validationReasonCode = match (true) {
                    $exception instanceof CmsMultilingualSourceCopyViolation => 'source_copy_remaining',
                    $exception instanceof CmsMultilingualProtectedTokenViolation => 'protected_token_mismatch',
                    $exception instanceof CmsMultilingualResponseViolation => 'incomplete_translation_response',
                    $exception instanceof CmsMultilingualTranslationContentViolation => 'translation_content_invalid',
                    default => 'translation_validation_failure',
                };
                $ignoredDetails[] = [
                    'module' => 'multilingual',
                    'kind' => 'deliveries',
                    'file' => (string) ($localOrder['remote_order_filename'] ?? $orderId),
                    'order_id' => (string) $orderId,
                    'reason_code' => $validationReasonCode,
                    'reason' => 'تحویل به‌دلیل خطای اعتبارسنجی رد شد؛ سفارش اصلاحی از منبع فعلی ساخته یا بازیابی می‌شود. ' . substr($note, 0, 500),
                    'classification' => 'recoverable',
                ];
                // A permanent translation-content failure immediately creates a fresh
                // delta order from the current source and approved memory. The rejected
                // delivery and its immutable source order remain untouched.
                if (($bundleReadyForImport || $invalidTranslationContent)
                    && is_array($remoteBundle)
                    && is_array($remoteBundle['content_packages'] ?? null)
                    && (int) ($localOrder['actor_id'] ?? 0) > 0) {
                    try {
                        $revisionResult = cms_multilingual_requeue_needs_revision_orders(
                            cms_auth_db(),
                            (int) $localOrder['actor_id']
                        );
                        foreach (($revisionResult['created'] ?? []) as $revisionOrderId) {
                            if (is_string($revisionOrderId) && $revisionOrderId !== '') {
                                $revisionOrdersCreated[] = $revisionOrderId;
                            }
                        }
                        foreach (($revisionResult['returned'] ?? []) as $returnedOrderId) {
                            if (is_string($returnedOrderId) && $returnedOrderId !== '') {
                                $revisionOrdersReturned[] = $returnedOrderId;
                            }
                        }
                        foreach (($revisionResult['replacement_links'] ?? []) as $replacementLink) {
                            if (is_array($replacementLink)
                                && is_string($replacementLink['returned_order_id'] ?? null)
                                && is_string($replacementLink['replacement_order_id'] ?? null)) {
                                $revisionOrderLinks[] = $replacementLink;
                            }
                        }
                        foreach (($revisionResult['failed'] ?? []) as $revisionFailure) {
                            if (is_array($revisionFailure)) {
                                $failures[] = [
                                    'order_id' => (string) ($revisionFailure['order_id'] ?? $orderId),
                                    'type' => 'RevisionOrderCreationFailure',
                                    'message' => (string) ($revisionFailure['message'] ?? 'ساخت سفارش جایگزین ناموفق بود.'),
                                ];
                            }
                        }
                        foreach (($revisionResult['failed'] ?? []) as $revisionFailure) {
                            if (is_array($revisionFailure)) {
                                error_log('Multilingual correction order could not be created: '
                                    . substr((string) ($revisionFailure['message'] ?? 'unknown error'), 0, 500));
                            }
                        }
                    } catch (Throwable $revisionError) {
                        $revisionMessage = get_class($revisionError) . ': ' . substr($revisionError->getMessage(), 0, 1000);
                        $failures[] = [
                            'order_id' => (string) $orderId,
                            'type' => 'RevisionOrderRebuildFailure',
                            'message' => $revisionMessage,
                        ];
                        error_log('Multilingual correction-order rebuild deferred: ' . $revisionMessage);
                    }
                }
            } else {
                $deferred[] = $orderId;
                error_log('Multilingual delivery import deferred: ' . get_class($exception) . ' / ' . $note);
            }
        }
    }
    return ['imported' => $imported, 'downloaded_deliveries' => array_values(array_unique($sync['deliveries'] ?? [])), 'deliveries' => array_values(array_unique($sync['deliveries'] ?? [])), 'ignored' => $ignored, 'ignored_details' => array_slice($ignoredDetails, 0, 5000), 'deferred' => $deferred, 'resolved_revision_orders' => array_values(array_unique($resolvedRevisionOrders)), 'revision_orders_created' => array_values(array_unique($revisionOrdersCreated)), 'revision_orders_returned' => array_values(array_unique($revisionOrdersReturned)), 'revision_order_links' => $revisionOrderLinks, 'ignored_statuses' => $sync['ignored_statuses'] ?? [], 'ignored_by_kind' => $sync['ignored_by_kind'] ?? [], 'statuses' => $sync['statuses'] ?? [], 'sync_errors' => $sync['errors'] ?? [], 'failures' => $failures];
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

function cms_multilingual_create_auto_shared_chatgpt_orders(PDO $pdo, int $actorId, ?array $targetLocales = null): array
{
    return cms_multilingual_with_automation_order_lock(
        static fn(): array => cms_multilingual_create_auto_shared_chatgpt_orders_unlocked($pdo, $actorId, $targetLocales)
    );
}

function cms_multilingual_create_auto_chatgpt_orders_for_content(PDO $pdo, string $contentId, int $actorId, ?array $targetLocales = null, bool $allowInitialCreation = false): array
{
    return cms_multilingual_with_automation_order_lock(
        static fn(): array => cms_multilingual_create_auto_chatgpt_orders_for_content_unlocked($pdo, $contentId, $actorId, $targetLocales, $allowInitialCreation)
    );
}

/** Backfill one newly enabled locale across already-published, currently SEO-perfect pages and articles. */
function cms_multilingual_create_auto_chatgpt_orders_for_locale(PDO $pdo, string $locale, int $actorId): array
{
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1 || $actorId < 1) {
        throw new InvalidArgumentException('زبان یا مدیر ثبت سفارش ترجمه معتبر نیست.');
    }
    $enabled = $pdo->prepare('SELECT 1 FROM mod_multilingual_languages WHERE locale = :locale AND is_enabled = 1 AND is_source = 0');
    $enabled->execute(['locale' => $locale]);
    if ($enabled->fetchColumn() === false) return ['status' => 'language-not-enabled', 'scanned' => 0, 'created' => [], 'failed' => []];
    $statement = $pdo->query("SELECT public_id FROM content_items WHERE status = 'published' AND content_type IN ('page','article') ORDER BY id ASC");
    $created = [];
    $failed = [];
    $scanned = 0;
    $eligible = 0;
    while (($contentId = $statement->fetchColumn()) !== false) {
        $scanned++;
        try {
            $result = cms_multilingual_create_auto_chatgpt_orders_for_content($pdo, (string)$contentId, $actorId, [$locale], true);
            if (is_array($result['created'] ?? null)) foreach ($result['created'] as $id) if (is_string($id) && $id !== '') $created[] = $id;
            if (($result['locale_results'][$locale] ?? '') !== 'waiting-for-seo-score-100'
                && ($result['status'] ?? '') !== 'waiting-for-seo-metadata') $eligible++;
            foreach (($result['failed'] ?? []) as $failure) if (is_array($failure)) $failed[] = $failure + ['content_id' => (string)$contentId, 'locale' => $locale];
        } catch (Throwable $exception) {
            $failed[] = ['content_id' => (string)$contentId, 'locale' => $locale, 'message' => substr($exception->getMessage(), 0, 1000)];
        }
    }
    return ['status' => $failed === [] ? 'locale-backfill-checked' : 'locale-backfill-partially-failed', 'locale' => $locale, 'scanned' => $scanned, 'eligible' => $eligible, 'created' => array_values(array_unique($created)), 'failed' => $failed];
}


/**
 * Rebuild a rejected order, or a returned order whose recorded replacement is
 * missing or terminal. A live replacement already linked to a returned order
 * is left alone so repeated receive operations do not create duplicate joins.
 */
/** Return true only when every correction delta is covered by approved memory and no source order is blocked. */
function cms_multilingual_memory_recovery_can_close_orders(
    array $contentPackages,
    array $sharedPackages,
    array $blockedOrders,
    bool $memoryRecoveryFailed
): bool {
    return $contentPackages === []
        && $sharedPackages === []
        && $blockedOrders === []
        && !$memoryRecoveryFailed;
}

function cms_multilingual_revision_replacement_for_locale(array $order, string $locale): ?string
{
    $byLocale = $order['revision_replacement_order_ids'] ?? null;
    $replacementId = is_array($byLocale) ? ($byLocale[$locale] ?? null) : null;
    if (is_string($replacementId) && cms_order_chatgpt_id_valid($replacementId)) return $replacementId;

    // Legacy single-locale orders used one scalar replacement ID. Keep reading it
    // for compatibility; exact locale and immutable bundle checks still gate reuse.
    $legacyId = $order['revision_replacement_order_id'] ?? null;
    return is_string($legacyId) && cms_order_chatgpt_id_valid($legacyId) ? $legacyId : null;
}

function cms_multilingual_revision_order_links_replacement(array $order, string $replacementId): bool
{
    if (!cms_order_chatgpt_id_valid($replacementId)) return false;
    $byLocale = $order['revision_replacement_order_ids'] ?? null;
    if (is_array($byLocale)) {
        foreach ($byLocale as $linkedId) {
            if (is_string($linkedId) && hash_equals($linkedId, $replacementId)) return true;
        }
    }
    $legacyId = $order['revision_replacement_order_id'] ?? null;
    return is_string($legacyId) && hash_equals($legacyId, $replacementId);
}

function cms_multilingual_revision_replacement_changes(array $order, string $locale, string $replacementId): array
{
    if (preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
        || !cms_order_chatgpt_id_valid($replacementId)) {
        throw new InvalidArgumentException('زبان یا شناسه سفارش جایگزین برای پیوند مرجوعی معتبر نیست.');
    }
    $byLocale = is_array($order['revision_replacement_order_ids'] ?? null)
        ? $order['revision_replacement_order_ids'] : [];
    $byLocale[$locale] = $replacementId;
    $legacyId = $order['revision_replacement_order_id'] ?? null;
    if (!is_string($legacyId) && count($byLocale) === 1) $legacyId = reset($byLocale);
    return [
        'revision_replacement_order_ids' => $byLocale,
        // Keep the legacy scalar as a compatibility hint; the locale map is
        // authoritative whenever a locale-specific entry exists.
        'revision_replacement_order_id' => is_string($legacyId) && cms_order_chatgpt_id_valid($legacyId) ? $legacyId : null,
        'revision_replacement_created_at' => gmdate(DATE_ATOM),
    ];
}

function cms_multilingual_order_needs_revision_rebuild(array $order, array $localOrdersById): bool
{
    $status = (string) ($order['status'] ?? '');
    if ($status === 'needs_revision') return true;
    if ($status !== 'returned') return false;

    // Every returned order is re-evaluated against freshly exported source
    // packages by the reconciliation routine below. A remote order or delivery
    // proves existence, not that the replacement still covers the latest source
    // revision, metadata, segments, and every locale. Reuse is decided only by
    // the immutable-bundle coverage checks before a new replacement is created.
    return true;
}

/**
 * Rebuild missing translations for needs-revision orders and revalidate every
 * returned order against current source-package coverage. Failed deliveries remain immutable.
 */
function cms_multilingual_requeue_needs_revision_orders(PDO $pdo, int $actorId, ?string $completedReplacementId = null): array
{
    if ($actorId < 1 || ($completedReplacementId !== null && !cms_order_chatgpt_id_valid($completedReplacementId))) {
        throw new InvalidArgumentException('شناسه مدیر یا سفارش اصلاحی تکمیل‌شده برای بازسازی سفارش ترجمه معتبر نیست.');
    }
    $targets = [];
    $preflightFailed = [];
    $localOrders = cms_order_chatgpt_local_orders('multilingual');
    $localOrdersById = [];
    foreach ($localOrders as $localOrder) {
        $localId = (string) ($localOrder['order_id'] ?? '');
        if ($localId !== '' && cms_order_chatgpt_id_valid($localId)) $localOrdersById[$localId] = $localOrder;
    }
    foreach ($localOrders as $order) {
        $orderActorId = (int) ($order['actor_id'] ?? 0);
        // An actor-less legacy order cannot safely be assigned to the caller.
        // Fail closed; the importer reports the ownership issue once.
        if ($orderActorId < 1 || $orderActorId !== $actorId
            || !cms_multilingual_order_needs_revision_rebuild($order, $localOrdersById)) continue;
        if ($completedReplacementId !== null
            && (($order['status'] ?? '') !== 'returned'
                || !cms_multilingual_revision_order_links_replacement($order, $completedReplacementId))) continue;
        $orderId = (string) ($order['order_id'] ?? '');
        if (!cms_order_chatgpt_id_valid($orderId)) continue;
        try {
            $bundle = cms_multilingual_order_immutable_bundle($order);
        } catch (Throwable $bundleError) {
            $preflightFailed[] = [
                'order_id' => $orderId,
                'message' => 'بسته اصلی سفارش ترجمه از GitHub برای بازسازی قابل تأیید نیست: '
                    . substr($bundleError->getMessage(), 0, 800),
            ];
            continue;
        }

        // A multi-content/multi-locale source order is one lifecycle unit. Do not
        // rebuild or archive any part of it while even one source package is not
        // currently publishable and SEO-ready; otherwise a healthy locale could
        // cause the entire old order to be marked returned prematurely.
        $orderReadinessFailure = null;
        foreach (($bundle['content_packages'] ?? []) as $sourcePackage) {
            $sourceId = is_array($sourcePackage) ? ($sourcePackage['source']['content_id'] ?? null) : null;
            if (!is_string($sourceId) || !cms_content_json_id_is_valid($sourceId)) {
                $orderReadinessFailure = 'شناسه یکی از محتواهای سفارش ترجمه معتبر نیست؛ بازسازی کل سفارش تا بررسی آن متوقف شد.';
                break;
            }
            $sourceQuery = $pdo->prepare(
                "SELECT public_id, content_type, title, slug, excerpt, source_hash, status,
                        seo_title, seo_description, seo_keyword
                 FROM content_items WHERE public_id = :id LIMIT 1"
            );
            $sourceQuery->execute(['id' => $sourceId]);
            $source = $sourceQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($source) || ($source['status'] ?? '') !== 'published'
                || !in_array(($source['content_type'] ?? ''), ['page', 'article'], true)) {
                $orderReadinessFailure = 'یکی از محتواهای مبدأ وجود ندارد، منتشر نیست یا از نوع برگه/مقاله نیست.';
                break;
            }
            if (!cms_multilingual_content_seo_ready($source)) {
                $orderReadinessFailure = 'یکی از محتواهای مبدأ عنوان سئو، توضیحات متا یا کلمه کلیدی اصلی کامل ندارد.';
                break;
            }
            if (!cms_multilingual_content_seo_score_is_perfect($source)) {
                $orderReadinessFailure = 'یکی از محتواهای مبدأ گزارش ممیزی سئوی معتبر با امتیاز ۱۰۰ برای نسخه فعلی ندارد.';
                break;
            }
        }
        if ($orderReadinessFailure !== null) {
            $preflightFailed[] = [
                'order_id' => $orderId,
                'message' => $orderReadinessFailure,
            ];
            continue;
        }

        foreach (($bundle['content_packages'] ?? []) as $package) {
            if (!is_array($package)) continue;
            $contentId = $package['source']['content_id'] ?? null;
            $locale = $package['target']['locale'] ?? null;
            if (!is_string($contentId) || !cms_content_json_id_is_valid($contentId)
                || !is_string($locale)
                || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1) continue;
            $targets[$locale]['content'][$contentId] = true;
            $targets[$locale]['content_orders'][$contentId][$orderId] = true;
            $targets[$locale]['orders'][$orderId] = $order;
            $localeReplacementId = cms_multilingual_revision_replacement_for_locale($order, $locale);
            if ($localeReplacementId !== null) {
                $targets[$locale]['existing_replacements'][$orderId] = $localeReplacementId;
            }
        }
        foreach (($bundle['shared_packages'] ?? []) as $package) {
            $locale = is_array($package) ? ($package['target_locale'] ?? null) : null;
            if (is_string($locale)
                && preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) === 1) {
                $targets[$locale]['shared'] = true;
                $targets[$locale]['shared_orders'][$orderId] = true;
                $targets[$locale]['orders'][$orderId] = $order;
                $localeReplacementId = cms_multilingual_revision_replacement_for_locale($order, $locale);
                if ($localeReplacementId !== null) {
                    $targets[$locale]['existing_replacements'][$orderId] = $localeReplacementId;
                }
            }
        }
    }

    $created = [];
    $failed = $preflightFailed;
    $returned = [];
    $replacementLinks = [];
    $checked = 0;
    $memoryPublishedLocales = [];
    $memoryPublishedSources = [];
    foreach ($targets as $locale => $target) {
        $contentPackages = [];
        $memoryPackagesToPublish = [];
        $blockedOrders = [];
        $memoryRecoveryFailed = false;
        foreach (array_keys($target['content'] ?? []) as $contentId) {
            $checked++;
            try {
                $sourceQuery = $pdo->prepare(
                    "SELECT public_id, content_type, title, slug, excerpt, source_hash, status,
                            seo_title, seo_description, seo_keyword
                     FROM content_items WHERE public_id = :id LIMIT 1"
                );
                $sourceQuery->execute(['id' => (string) $contentId]);
                $source = $sourceQuery->fetch(PDO::FETCH_ASSOC);
                $readinessFailure = '';
                if (!is_array($source) || ($source['status'] ?? '') !== 'published'
                    || !in_array(($source['content_type'] ?? ''), ['page', 'article'], true)) {
                    $readinessFailure = 'محتوای مبدأ وجود ندارد، منتشر نیست یا از نوع برگه/مقاله نیست.';
                } elseif (!cms_multilingual_content_seo_ready($source)) {
                    $readinessFailure = 'عنوان سئو، توضیحات متا یا کلمه کلیدی اصلی محتوای مبدأ کامل نیست.';
                } elseif (!cms_multilingual_content_seo_score_is_perfect($source)) {
                    $readinessFailure = 'گزارش ممیزی سئوی معتبر با امتیاز ۱۰۰ برای نسخه فعلی محتوا و اطلاعات سئوی آن وجود ندارد؛ گزارش ممکن است ثبت نشده یا قدیمی باشد.';
                }
                if ($readinessFailure !== '') {
                    foreach (array_keys($target['content_orders'][$contentId] ?? []) as $blockedOrderId) {
                        $blockedOrders[(string) $blockedOrderId] = true;
                    }
                    $failed[] = [
                        'content_id' => (string) $contentId,
                        'locale' => $locale,
                        'message' => $readinessFailure,
                    ];
                    continue;
                }
                $package = cms_multilingual_export_package($pdo, (string) $contentId, (string) $locale);
                if (!is_array($package)) throw new RuntimeException('بسته تازه ترجمه ساخته نشد.');
                if (($package['segments'] ?? []) !== [] || ($package['metadata_segments'] ?? []) !== []) {
                    $contentPackages[] = $package;
                } else {
                    // No delta means every current body and metadata segment has
                    // valid approved memory. Publish that complete document from
                    // memory now; do not block a multi-content order whose other
                    // packages still need a correction delta.
                    $currentLookup = $pdo->prepare(
                        "SELECT source_hash, source_meta_hash, status, equivalence_verified
                         FROM mod_multilingual_entries
                         WHERE source_content_id = :id AND locale = :locale LIMIT 1"
                    );
                    $currentLookup->execute(['id' => (string) $contentId, 'locale' => (string) $locale]);
                    $existing = $currentLookup->fetch(PDO::FETCH_ASSOC);
                    $existingIsCurrent = is_array($existing)
                        && ($existing['status'] ?? '') === 'published'
                        && (int) ($existing['equivalence_verified'] ?? 0) === 1
                        && is_string($existing['source_hash'] ?? null)
                        && hash_equals((string) $source['source_hash'], (string) $existing['source_hash'])
                        && is_string($existing['source_meta_hash'] ?? null)
                        && hash_equals(cms_multilingual_source_metadata_hash($source), (string) $existing['source_meta_hash']);
                    if (!$existingIsCurrent) {
                        $memoryPackagesToPublish[] = [
                            'content_id' => (string) $contentId,
                            'source_hash' => (string) $source['source_hash'],
                            'package' => $package,
                        ];
                    } else {
                        $pdo->prepare(
                            "UPDATE mod_multilingual_translation_jobs
                             SET status = 'done', last_error = NULL
                             WHERE source_content_id = :source_id AND locale = :locale
                               AND source_hash = :source_hash AND status IN ('pending','processing','failed')"
                        )->execute([
                            'source_id' => (string) $contentId,
                            'locale' => (string) $locale,
                            'source_hash' => (string) $source['source_hash'],
                        ]);
                    }
                }
            } catch (Throwable $exception) {
                foreach (array_keys($target['content_orders'][$contentId] ?? []) as $blockedOrderId) {
                    $blockedOrders[(string) $blockedOrderId] = true;
                }
                $failed[] = [
                    'content_id' => (string) $contentId,
                    'locale' => $locale,
                    'message' => substr($exception->getMessage(), 0, 1000),
                ];
            }
        }

        $sharedPackages = [];
        if (!empty($target['shared'])) {
            try {
                $shared = cms_multilingual_export_shared($pdo, (string) $locale);
                $knownQuery = $pdo->prepare(
                    "SELECT component_key, source_hash, translation FROM mod_multilingual_shared
                     WHERE locale = :locale AND status = 'approved'"
                );
                $knownQuery->execute(['locale' => (string) $locale]);
                $known = [];
                foreach ($knownQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $known[(string) $row['component_key']] = [
                        'source_hash' => (string) $row['source_hash'],
                        'translation' => (string) ($row['translation'] ?? ''),
                    ];
                }
                $delta = [];
                foreach (($shared['segments'] ?? []) as $segment) {
                    if (!is_array($segment) || !is_string($segment['key'] ?? null)
                        || !is_string($segment['source_hash'] ?? null)
                        || !is_string($segment['source'] ?? null)) continue;
                    $stored = $known[$segment['key']] ?? null;
                    $copiedSource = is_array($stored)
                        && cms_multilingual_translation_is_source_copy(
                            (string) $segment['source'],
                            (string) $stored['translation'],
                            (string) $locale
                        );
                    $invalidStored = is_array($stored)
                        && (!cms_multilingual_target_translation_is_valid((string) $stored['translation'], (string) $locale)
                            || !cms_multilingual_translation_preserves_protected_tokens(
                                (string) $segment['source'],
                                (string) $stored['translation'],
                                (string) $locale
                            ));
                    if (!is_array($stored)
                        || !hash_equals((string) $segment['source_hash'], (string) $stored['source_hash'])
                        || $copiedSource || $invalidStored) $delta[] = $segment;
                }
                if ($delta !== []) {
                    $shared['segments'] = $delta;
                    $shared['delta'] = true;
                    $sharedPackages[] = $shared;
                }
            } catch (Throwable $exception) {
                foreach (array_keys($target['shared_orders'] ?? []) as $blockedOrderId) {
                    $blockedOrders[(string) $blockedOrderId] = true;
                }
                $failed[] = [
                    'locale' => $locale,
                    'order_kind' => 'shared-strings',
                    'message' => substr($exception->getMessage(), 0, 1000),
                ];
            }
        }

        // If shared strings still have a correction delta, defer these
        // complete pages until that shared delivery has rebuilt the locale chrome.
        // Otherwise publish them now from approved memory.
        if ($sharedPackages === []) {
            foreach ($memoryPackagesToPublish as $memoryPackage) {
                $contentId = (string) $memoryPackage['content_id'];
                try {
                    cms_multilingual_import_and_store($pdo, $memoryPackage['package']);
                    cms_multilingual_publish_entry($pdo, $contentId, (string) $locale, $actorId, true);
                    $memoryPublishedLocales[(string) $locale] = true;
                    $memoryPublishedSources[$contentId] = true;
                    $pdo->prepare(
                        "UPDATE mod_multilingual_translation_jobs
                         SET status = 'done', last_error = NULL
                         WHERE source_content_id = :source_id AND locale = :locale
                           AND source_hash = :source_hash AND status IN ('pending','processing','failed')"
                    )->execute([
                        'source_id' => $contentId,
                        'locale' => (string) $locale,
                        'source_hash' => (string) ($memoryPackage['source_hash'] ?? ''),
                    ]);
                } catch (Throwable $exception) {
                    $memoryRecoveryFailed = true;
                    try {
                        $pdo->prepare(
                            "UPDATE mod_multilingual_translation_jobs
                             SET status = 'failed', last_error = :error
                             WHERE source_content_id = :source_id AND locale = :locale
                               AND source_hash = :source_hash AND status IN ('pending','processing','failed')"
                        )->execute([
                            'source_id' => $contentId,
                            'locale' => (string) $locale,
                            'source_hash' => (string) ($memoryPackage['source_hash'] ?? ''),
                            'error' => substr($exception->getMessage(), 0, 500),
                        ]);
                    } catch (Throwable $jobUpdateError) {
                        error_log('Multilingual memory-recovery job status update failed: ' . substr($jobUpdateError->getMessage(), 0, 500));
                    }
                    foreach (array_keys($target['content_orders'][$contentId] ?? []) as $blockedOrderId) {
                        $blockedOrders[(string) $blockedOrderId] = true;
                    }
                    $failed[] = [
                        'content_id' => $contentId,
                        'locale' => (string) $locale,
                        'message' => substr($exception->getMessage(), 0, 1000),
                    ];
                }
            }
        }

        $existingReplacementIds = array_values(array_unique(array_filter(
            is_array($target['existing_replacements'] ?? null) ? $target['existing_replacements'] : [],
            static fn($id): bool => is_string($id) && cms_order_chatgpt_id_valid($id)
        )));
        // Several returned source orders may legitimately point to different
        // failed/terminal replacement attempts. They are all being rebuilt in
        // this pass, so do not abort the whole locale: create one verified join
        // covering the current deltas, then relink each old order.
        // A single prior replacement is still eligible for reuse after the
        // complete bundle-coverage checks below.
        $replacementId = count($existingReplacementIds) === 1 ? ($existingReplacementIds[0] ?? '') : '';
        if ($replacementId !== '') {
            $candidate = $localOrdersById[$replacementId] ?? null;
            $candidateStatus = is_array($candidate) ? (string) ($candidate['status'] ?? '') : '';
            $candidateLocales = is_array($candidate) ? ($candidate['target_locales'] ?? []) : [];
            $candidatePresence = is_array($candidate) ? cms_multilingual_order_remote_presence($candidate) : null;
            $candidateHasDelivery = is_array($candidate) && cms_multilingual_order_delivery_exists($replacementId);
            $candidateBundle = null;
            if (is_array($candidate) && ($candidatePresence === true || $candidateHasDelivery)) {
                try {
                    $candidateBundle = cms_multilingual_order_immutable_bundle($candidate);
                } catch (Throwable $bundleError) {
                    $failed[] = [
                        'locale' => (string) $locale,
                        'replacement_order_id' => $replacementId,
                        'message' => 'بسته immutable سفارش اصلاحی موجود قابل تأیید نیست؛ برای جلوگیری از سفارش تکراری، این زبان در این چرخه دست‌نخورده ماند: '
                            . substr($bundleError->getMessage(), 0, 500),
                    ];
                    continue;
                }
            }
            $candidateHasOutbox = is_array($candidate)
                && $candidatePresence === false
                && in_array($candidateStatus, ['queued', 'send_failed'], true)
                && !empty($candidate['local_outbox'])
                && cms_multilingual_order_outbox_exists($replacementId);
            $candidateHasLifecycleEvidence = $candidatePresence === true || $candidateHasDelivery || $candidateHasOutbox;
            $candidateValid = is_array($candidate)
                && ($candidate['module'] ?? '') === 'multilingual'
                && (int) ($candidate['actor_id'] ?? 0) === $actorId
                && !isset($target['orders'][$replacementId])
                && is_array($candidateLocales) && in_array((string) $locale, $candidateLocales, true)
                && is_array($candidateBundle)
                && $candidateHasLifecycleEvidence
                && ($contentPackages !== [] || $sharedPackages !== [])
                && !in_array($candidateStatus, ['needs_revision', 'returned', 'superseded', 'cancelled', 'rejected', 'failed'], true);
            if ($candidateValid) {
                foreach ($contentPackages as $requiredPackage) {
                    $covered = false;
                    foreach (($candidateBundle['content_packages'] ?? []) as $candidatePackage) {
                        if (!is_array($candidatePackage)
                            || ($candidatePackage['source']['content_id'] ?? null) !== ($requiredPackage['source']['content_id'] ?? null)) continue;
                        if (cms_multilingual_sent_order_covers_package(
                            ['bundle' => ['content_packages' => [$candidatePackage]]],
                            $requiredPackage
                        )) { $covered = true; break; }
                    }
                    if (!$covered) { $candidateValid = false; break; }
                }
            }
            if ($candidateValid) {
                $candidateShared = [];
                foreach (($candidateBundle['shared_packages'] ?? []) as $candidatePackage) {
                    if (!is_array($candidatePackage) || ($candidatePackage['target_locale'] ?? null) !== (string) $locale) continue;
                    foreach (($candidatePackage['segments'] ?? []) as $segment) {
                        if (is_array($segment)) $candidateShared[(string) ($segment['key'] ?? '')] = (string) ($segment['source_hash'] ?? '');
                    }
                }
                foreach ($sharedPackages as $requiredPackage) {
                    foreach (($requiredPackage['segments'] ?? []) as $segment) {
                        if (!is_array($segment)
                            || ($candidateShared[(string) ($segment['key'] ?? '')] ?? null) !== (string) ($segment['source_hash'] ?? '')) {
                            $candidateValid = false;
                            break 2;
                        }
                    }
                }
            }
            if (!$candidateValid) $replacementId = '';
        }
        if ($replacementId === '' && ($contentPackages !== [] || $sharedPackages !== [])) {
            try {
                // Reuse a newer locale join only when its immutable bundle fully covers
                // every freshly exported correction delta. Otherwise create/update a
                // separate replacement order; never trust locale or filename alone.
                $localeFailureCountBeforeQueue = count($failed);
                // Serialize only the lookup-and-create/update critical section.
                // Remote reads and source export stay outside the global lock.
                $result = cms_multilingual_with_automation_order_lock(
                    static fn(): array => cms_multilingual_queue_locale_join_bundle(
                        (string) $locale,
                        $contentPackages,
                        $sharedPackages,
                        $actorId,
                        false
                    )
                );
                $resultStatus = (string) ($result['status'] ?? '');
                $resultOrderId = $result['order_id'] ?? null;
                if (is_string($resultOrderId)
                    && cms_order_chatgpt_id_valid($resultOrderId)
                    && in_array($resultStatus, ['order-created', 'order-updated', 'already-queued'], true)) {
                    $replacementId = $resultOrderId;
                    if ($resultStatus === 'order-created') $created[] = $replacementId;
                } else {
                    foreach (($result['failed'] ?? []) as $failure) {
                        if (is_array($failure)) $failed[] = $failure + ['locale' => $locale];
                    }
                    if ($resultStatus === 'no-delta') {
                        $failed[] = ['locale' => $locale, 'message' => 'برای این زبان قطعه اصلاحی تازه‌ای باقی نمانده است.'];
                    } elseif ($resultStatus === 'order-failed' && count($failed) === $localeFailureCountBeforeQueue) {
                        $failed[] = ['locale' => $locale, 'message' => 'ساخت یا ثبت سفارش جایگزین موفق نشد؛ سفارش قدیمی مرجوع نمی‌شود.'];
                    }
                }
            } catch (Throwable $exception) {
                $failed[] = ['locale' => $locale, 'message' => substr($exception->getMessage(), 0, 1000)];
            }
        }

        $memoryOnlyRecoveryComplete = $completedReplacementId === null
            && cms_multilingual_memory_recovery_can_close_orders(
                $contentPackages,
                $sharedPackages,
                $blockedOrders,
                $memoryRecoveryFailed
            );
        if ($replacementId === '' && !$memoryOnlyRecoveryComplete && $completedReplacementId === null) {
            $failed[] = ['locale' => $locale, 'message' => 'هیچ قطعه ترجمه اصلاح‌پذیری برای ساخت سفارش تازه پیدا نشد.'];
        }

        if ($replacementId !== '') {
            foreach (($target['orders'] ?? []) as $oldOrderId => $oldOrder) {
                if (isset($blockedOrders[(string) $oldOrderId])) continue;
                try {
                    // Locale targets were collected from one initial snapshot. Reload
                    // the latest local order before writing each locale link so a
                    // later locale cannot erase links persisted by an earlier locale.
                    $latestOldOrder = null;
                    foreach (cms_order_chatgpt_local_orders('multilingual') as $currentOrder) {
                        if (is_array($currentOrder)
                            && ($currentOrder['order_id'] ?? null) === (string) $oldOrderId) {
                            $latestOldOrder = $currentOrder;
                            break;
                        }
                    }
                    if (!is_array($latestOldOrder)) {
                        throw new RuntimeException('سفارش مرجوعی برای ثبت پیوند جایگزین در فضای محلی پیدا نشد.');
                    }
                    $oldOrder = $latestOldOrder;

                    // Persist the replacement identity first so a retry cannot
                    // create another correction if archiving the old delivery fails.
                    $oldReplacementId = cms_multilingual_revision_replacement_for_locale($oldOrder, (string) $locale);
                    if ($oldReplacementId !== $replacementId) {
                        $oldOrder = cms_order_chatgpt_update_local_order(
                            'multilingual',
                            (string) $oldOrderId,
                            cms_multilingual_revision_replacement_changes($oldOrder, (string) $locale, $replacementId)
                        );
                    }
                    // Returned deliveries are immutable audit records. Only a
                    // needs_revision order is archived here for the first time.
                    if (($oldOrder['status'] ?? '') !== 'returned') {
                        $reason = (string) ($oldOrder['status_note'] ?? 'تحویل ترجمه ناقص یا دارای متن زبان مبدأ بود.');
                        cms_order_chatgpt_mark_delivery_returned(
                            'multilingual',
                            (string) $oldOrderId,
                            $reason,
                            'TranslationValidationFailure',
                            null,
                            is_string($oldOrder['remote_order_filename'] ?? null) ? (string) $oldOrder['remote_order_filename'] : null,
                            true
                        );
                        $returned[] = (string) $oldOrderId;
                    }
                    $replacementLinks[] = [
                        'locale' => (string) $locale,
                        'returned_order_id' => (string) $oldOrderId,
                        'replacement_order_id' => $replacementId,
                    ];
                } catch (Throwable $exception) {
                    $failed[] = [
                        'order_id' => (string) $oldOrderId,
                        'locale' => $locale,
                        'replacement_order_id' => $replacementId,
                        'message' => substr($exception->getMessage(), 0, 1000),
                    ];
                }
            }
        } elseif ($memoryOnlyRecoveryComplete) {
            // Approved memory resolved every current segment; no artificial replacement order is needed.
            // Persist the immutable return record only after all memory publications succeeded.
            foreach (($target['orders'] ?? []) as $oldOrderId => $oldOrder) {
                try {
                    if (($oldOrder['status'] ?? '') !== 'returned') {
                        cms_order_chatgpt_mark_delivery_returned(
                            'multilingual',
                            (string) $oldOrderId,
                            'تمام بخش‌های اصلاحی با حافظه ترجمه تأییدشده بازسازی و منتشر شد؛ سفارش جایگزین لازم نبود.',
                            'TranslationMemoryRecovery',
                            null,
                            is_string($oldOrder['remote_order_filename'] ?? null) ? (string) $oldOrder['remote_order_filename'] : null,
                            true
                        );
                        $returned[] = (string) $oldOrderId;
                    }
                    cms_order_chatgpt_update_local_order('multilingual', (string) $oldOrderId, [
                        'revision_resolution' => 'approved_memory',
                        'revision_resolved_at' => gmdate(DATE_ATOM),
                    ]);
                } catch (Throwable $exception) {
                    $failed[] = [
                        'order_id' => (string) $oldOrderId,
                        'locale' => $locale,
                        'message' => substr($exception->getMessage(), 0, 1000),
                    ];
                }
            }
        }
    }
    // Pages reconstructed entirely from approved memory were published with
    // related builds deferred. Finalize their locale archives and source-language
    // alternate links once per batch, before returning the correction result.
    foreach (array_keys($memoryPublishedLocales) as $locale) {
        try {
            cms_multilingual_build_archive($pdo, (string) $locale);
        } catch (Throwable $exception) {
            error_log('Multilingual archive rebuild after memory recovery failed: ' . $exception->getMessage());
            $pdo->prepare(
                "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
                 VALUES ('site', 'archive-after-memory-recovery', :locale, 'archive-after-memory-recovery', 'pending')
                 ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
            )->execute(['locale' => $locale]);
        }
    }
    if ($memoryPublishedSources !== []) {
        cms_multilingual_queue_source_changes($pdo, array_keys($memoryPublishedSources), 'translation-published');
        try {
            cms_multilingual_build_source_archive($pdo);
        } catch (Throwable $exception) {
            error_log('Persian archive rebuild after memory recovery failed: ' . $exception->getMessage());
            // Keep the failed source archive durable and retryable; a completed
            // translation-memory recovery must not silently lose its archive refresh.
            cms_multilingual_queue_source_archive_retry($pdo);
        }
        try {
            cms_multilingual_build_sitemap($pdo);
        } catch (Throwable $exception) {
            error_log('Multilingual sitemap rebuild after memory recovery failed: ' . $exception->getMessage());
            $pdo->prepare(
                "INSERT INTO mod_multilingual_build_queue (target_type, target_key, locale, reason, status)
                 VALUES ('site', 'sitemap-refresh', 'fa-IR', 'sitemap-refresh', 'pending')
                 ON DUPLICATE KEY UPDATE reason = VALUES(reason), status = 'pending', attempts = 0, updated_at = CURRENT_TIMESTAMP"
            )->execute();
        }
    }

    return [
        'checked' => $checked,
        'created' => array_values(array_unique($created)),
        'returned' => array_values(array_unique($returned)),
        'replacement_links' => $replacementLinks,
        'failed' => $failed,
    ];
}

