<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/order_chatgpt.php';
require_once __DIR__ . '/package_service.php';

function cms_seo_order_split_package(array $package, int $maxBytes = 6000000): array
{
    $base = $package;
    unset($base['items']);
    $chunks = [];
    $current = $base + ['items' => []];
    foreach (($package['items'] ?? []) as $item) {
        if (!is_array($item)) throw new InvalidArgumentException('ردیف بسته سئو معتبر نیست.');
        $candidate = $current;
        $candidate['items'][] = $item;
        $size = strlen(json_encode($candidate, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if ($size > $maxBytes) {
            if ($current['items'] === []) throw new RuntimeException('یک محتوای سئو به‌تنهایی از سقف حجم GitHub بزرگ‌تر است.');
            $chunks[] = $current;
            $current = $base + ['items' => [$item]];
            $singleSize = strlen(json_encode($current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if ($singleSize > $maxBytes) throw new RuntimeException('یک محتوای سئو به‌تنهایی از سقف حجم GitHub بزرگ‌تر است.');
        } else {
            $current = $candidate;
        }
    }
    if ($current['items'] !== []) $chunks[] = $current;
    if ($chunks === []) throw new RuntimeException('محتوایی برای بررسی سئو وجود ندارد.');
    return $chunks;
}

function cms_seo_create_chatgpt_orders(PDO $pdo, int $actorId, ?array $targetIds = null, array $reviewMeta = []): array
{
    if ($actorId < 1) throw new InvalidArgumentException('شناسه مدیر ثبت‌کننده سفارش معتبر نیست.');
    $package = cms_seo_build_package($pdo, true, $targetIds);
    $editorFindings = is_array($reviewMeta['editor_audit_findings'] ?? null) ? $reviewMeta['editor_audit_findings'] : [];
    if ($editorFindings !== []) {
        foreach ($package['items'] as &$packageItem) {
            $contentId = (string) ($packageItem['content_id'] ?? '');
            if (($packageItem['content_type'] ?? '') === 'article'
                && isset($editorFindings[$contentId]) && is_array($editorFindings[$contentId])) {
                $packageItem['editor_audit_findings'] = array_slice($editorFindings[$contentId], 0, 100);
            }
        }
        unset($packageItem);
        $package['instructions'][] = 'Prioritize the supplied editor_audit_findings for each item. Address every finding with evidence from content_context and audit_context, and explain any finding that cannot be safely resolved. Never claim that a purely editorial or subjective recommendation is a verified technical defect.';
    }
    $chunks = cms_seo_order_split_package($package);
    $created = [];
    $failed = [];
    $chunkCount = count($chunks);
    foreach ($chunks as $index => $chunk) {
        $id = 'seo-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $hash = hash('sha256', json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $automationKey = isset($reviewMeta['run_id'])
            ? 'seo-review:' . (string) $reviewMeta['run_id'] . ':' . ($index + 1)
            : '';
        if ($automationKey !== '') {
            $duplicate = false;
            foreach (cms_order_chatgpt_local_orders('seo') as $existingOrder) {
                if (($existingOrder['automation_key'] ?? '') === $automationKey) {
                    $created[] = (string) ($existingOrder['order_id'] ?? '');
                    $duplicate = true;
                    break;
                }
            }
            if ($duplicate) continue;
        }
        $order = [
            'schema_version' => 1,
            'module' => 'seo',
            'order_id' => $id,
            'package_type' => 'seo_package_request',
            'status' => 'open',
            'created_at' => gmdate(DATE_ATOM),
            'chunk_index' => $index + 1,
            'chunk_count' => $chunkCount,
            'item_count' => count($chunk['items']),
            'package_sha256' => $hash,
            'review_run_id' => (string) ($reviewMeta['run_id'] ?? ''),
            'review_type' => (string) ($reviewMeta['type'] ?? 'manual'),
            'review_scope' => (string) ($reviewMeta['scope'] ?? 'all'),
            'automation_key' => $automationKey,
            'seo_package' => $chunk,
        ];
        try {
            cms_order_chatgpt_submit_readable('seo', $id, $order, [
                'title' => (string) ($reviewMeta['title'] ?? 'بازنگری سئوی محتوا') . ' · بخش ' . ($index + 1) . ' از ' . $chunkCount,
                'instructions' => 'تمام محتوای بسته را با فهرست سراسری سایت بازنگری کن. متادیتا را تکمیل کن و فقط content_operations ساختاریافته مطابق دستورهای بسته برگردان. عملیات متن و لینک خارجی صرفاً پیشنهاد هستند؛ لینک داخلی و alt فقط با تطبیق دقیق مسیر، مقدار قبلی و مقصد معتبر قابل اعمال‌اند. شناسه‌ها، hashها و content_context را تغییر نده. خروجی کامل را در delivery ثبت کن.',
            ]);
            cms_order_chatgpt_update_local_order('seo', $id, [
                'actor_id' => $actorId,
                'chunk_index' => $index + 1,
                'chunk_count' => $chunkCount,
                'item_count' => count($chunk['items']),
                'package_sha256' => $hash,
                'automation_key' => $automationKey,
                'review_run_id' => (string) ($reviewMeta['run_id'] ?? ''),
                'review_type' => (string) ($reviewMeta['type'] ?? 'manual'),
                'review_scope' => (string) ($reviewMeta['scope'] ?? 'all'),
            ]);
            $created[] = $id;
        } catch (Throwable $exception) {
            $failed[] = ['order_id' => $id, 'message' => substr($exception->getMessage(), 0, 1000)];
        }
    }
    return ['created' => $created, 'failed' => $failed, 'chunk_count' => $chunkCount];
}

/**
 * Pages need an automatic SEO order only when one or more required metadata
 * fields are missing. Articles still receive their full content SEO review.
 */
function cms_seo_metadata_value_is_present(mixed $value): bool
{
    return is_string($value) && preg_match('/\\S/u', $value) === 1;
}

function cms_seo_metadata_filled_count(array $content): int
{
    $count = 0;
    foreach (['seo_title', 'seo_description', 'seo_keyword'] as $field) {
        if (cms_seo_metadata_value_is_present($content[$field] ?? null)) $count++;
    }
    return $count;
}

function cms_seo_content_category(array $content, ?array $audit, bool $auditIsCurrent): string
{
    $filled = cms_seo_metadata_filled_count($content);
    if ($filled === 0) return 'not_done';
    if ($filled < 3) return 'weak';
    // Page-builder content is not subject to article text scoring. A page is
    // good only after a current audit has positively verified its featured image,
    // image alt text, metadata score and findings; missing evidence is unchecked.
    if (($content['content_type'] ?? '') === 'page') {
        if (!$auditIsCurrent || !is_array($audit)) return 'unchecked';
        $metrics = is_array($audit['metrics'] ?? null) ? $audit['metrics'] : [];
        $hasImageEvidence = is_bool($metrics['featured_image'] ?? null)
            && is_int($metrics['missing_alt_count'] ?? null);
        if (!$hasImageEvidence) return 'unchecked';
        if (empty($metrics['featured_image']) || $metrics['missing_alt_count'] > 0) return 'correction';
        $pageScore = filter_var($audit['score'] ?? null, FILTER_VALIDATE_INT);
        $pageFindings = is_array($audit['findings'] ?? null) ? $audit['findings'] : [];
        return $pageScore === 100 && $pageFindings === [] && ($audit['status'] ?? '') === 'clear'
            ? 'good'
            : 'correction';
    }
    if (!$auditIsCurrent || !is_array($audit)) return 'correction';

    $score = filter_var($audit['score'] ?? null, FILTER_VALIDATE_INT);
    $findings = is_array($audit['findings'] ?? null) ? $audit['findings'] : [];
    if ($score === false || ($audit['status'] ?? '') !== ($findings === [] ? 'clear' : 'pending')) {
        return 'correction';
    }
    if (($content['content_type'] ?? '') === 'article' && $score < 50) return 'weak';
    if ($findings !== [] || $score < 80) return 'correction';
    return 'good';
}

function cms_seo_page_needs_auto_order(array $content): bool
{
    return cms_seo_metadata_filled_count($content) < 3;
}

function cms_seo_page_order_is_superseded_candidate(array $order, string $contentId): bool
{
    return ($order['content_id'] ?? '') === $contentId
        && str_starts_with((string) ($order['automation_key'] ?? ''), 'seo:')
        && in_array(($order['status'] ?? ''), ['queued', 'send_failed'], true)
        && !empty($order['local_outbox']);
}

/** Cancel only unsent automatic SEO orders after a page's required metadata is complete. */
function cms_seo_reconcile_unsent_page_orders_unlocked(PDO $pdo): array
{
    $candidates = [];
    foreach (cms_order_chatgpt_local_orders('seo') as $order) {
        $contentId = (string) ($order['content_id'] ?? '');
        if ($contentId !== '' && cms_content_json_id_is_valid($contentId)
            && cms_seo_page_order_is_superseded_candidate($order, $contentId)) {
            $candidates[$contentId][] = $order;
        }
    }
    if ($candidates === []) return ['superseded' => [], 'checked' => 0];

    $ids = array_keys($candidates);
    $placeholders = [];
    $params = [];
    foreach ($ids as $index => $contentId) {
        $placeholder = ':page_' . $index;
        $placeholders[] = $placeholder;
        $params['page_' . $index] = $contentId;
    }
    $query = $pdo->prepare(
        'SELECT public_id, content_type, seo_title, seo_description, seo_keyword
         FROM content_items WHERE public_id IN (' . implode(', ', $placeholders) . ')'
    );
    $query->execute($params);
    $rows = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (is_array($row)) $rows[(string) $row['public_id']] = $row;
    }

    $superseded = [];
    foreach ($candidates as $contentId => $orders) {
        $content = $rows[$contentId] ?? null;
        if (!is_array($content) || ($content['content_type'] ?? '') !== 'page'
            || cms_seo_page_needs_auto_order($content)) continue;
        foreach ($orders as $order) {
            $orderId = (string) ($order['order_id'] ?? '');
            if (!cms_order_chatgpt_id_valid($orderId)) continue;
            $deliveryPath = cms_order_chatgpt_local_path('deliveries', 'seo', $orderId);
            if (is_link($deliveryPath) || is_file($deliveryPath)) continue;
            cms_order_chatgpt_update_local_order('seo', $orderId, [
                'status' => 'superseded',
                'local_outbox' => false,
                'status_note' => 'هر سه فیلد سئوی برگه دستی تکمیل شده‌اند؛ سفارش خودکار از صف فعال خارج شد و سابقه آن حفظ شد.',
            ]);
            $outboxPath = cms_order_chatgpt_private_root() . '/outbox/seo/' . $orderId . '.json';
            if (is_link($outboxPath)) {
                error_log('SEO superseded order has an unsafe outbox path: ' . $orderId);
            } elseif (is_file($outboxPath) && !@unlink($outboxPath)) {
                error_log('SEO superseded order outbox could not be removed: ' . $orderId);
            }
            $superseded[] = $orderId;
        }
    }
    return ['superseded' => $superseded, 'checked' => count($ids)];
}

function cms_seo_reconcile_unsent_page_orders(PDO $pdo): array
{
    return cms_seo_with_automation_order_lock(
        static fn(): array => cms_seo_reconcile_unsent_page_orders_unlocked($pdo)
    );
}

/**
 * Create one automatic SEO order for a published content revision.
 * The order is idempotent for the same source and metadata fingerprint.
 */
/** Confirm the remote SEO order by commit marker or exact GitHub record; null means verification failed. */
function cms_seo_order_remote_presence(array $order): ?bool
{
    if (cms_order_chatgpt_commit_is_valid($order['github_commit'] ?? null)) return true;
    $orderId = (string) ($order['order_id'] ?? '');
    $path = $order['order_path'] ?? null;
    if (!is_string($path) || $path === '') {
        $filename = $order['remote_order_filename'] ?? null;
        if (is_string($filename) && preg_match('/\\Aseo-[1-9][0-9]{0,8}\\.json\\z/D', $filename) === 1) {
            $path = cms_order_chatgpt_remote_directory('seo', 'orders') . '/' . $filename;
        }
    }
    if (!is_string($path) || $path === '') return false;
    try {
        $remote = cms_order_chatgpt_github_read_if_exists($path);
        if (!is_array($remote)) return false;
        $remoteId = (string) ($remote['internal_order_id'] ?? $remote['order_id'] ?? '');
        if ($orderId === '' || !hash_equals($orderId, $remoteId)
            || ($remote['module'] ?? null) !== 'seo'
            || !cms_order_chatgpt_remote_record_belongs_to_site($remote)) return null;
        return true;
    } catch (Throwable) {
        return null;
    }
}

/** Retire a stale local-only SEO order only after confirming that no remote copy or delivery exists. */
function cms_seo_retire_unpublished_order(array $order, bool $remotePresenceWasChecked = false, ?bool $knownRemotePresence = null): bool
{
    $orderId = (string) ($order['order_id'] ?? '');
    $status = (string) ($order['status'] ?? '');
    if ($orderId === '' || !in_array($status, ['queued', 'send_failed', 'pending', 'processing', 'needs_revision', 'delivery_received'], true)) return false;
    if (cms_order_chatgpt_commit_is_valid($order['github_commit'] ?? null)) return false;
    $remotePresence = $remotePresenceWasChecked ? $knownRemotePresence : cms_seo_order_remote_presence($order);
    if ($remotePresence !== false) return false;
    $deliveryPath = cms_order_chatgpt_local_path('deliveries', 'seo', $orderId);
    if (is_link($deliveryPath) || is_file($deliveryPath)) return false;
    cms_order_chatgpt_update_local_order('seo', $orderId, [
        'status' => 'superseded',
        'local_outbox' => false,
        'status_note' => 'سفارش قدیمی بدون انتشار معتبر GitHub بازنشسته شد.',
    ]);
    $outboxPath = cms_order_chatgpt_private_root() . '/outbox/seo/' . $orderId . '.json';
    clearstatcache(true, $outboxPath);
    $outboxStat = @lstat($outboxPath);
    if (is_array($outboxStat) && (($outboxStat['mode'] & 0170000) === 0100000) && !is_link($outboxPath)) {
        @unlink($outboxPath);
    }
    return true;
}

function cms_seo_create_auto_chatgpt_order_unlocked(PDO $pdo, string $contentId, int $actorId): array
{
    if ($actorId < 1 || !cms_content_json_id_is_valid($contentId)) {
        throw new InvalidArgumentException('شناسه محتوا یا مدیر سفارش سئو معتبر نیست.');
    }
    $query = $pdo->prepare(
        "SELECT public_id, content_type, slug, title, excerpt, status, source_hash,
                seo_title, seo_description, seo_keyword
         FROM content_items WHERE public_id = :id LIMIT 1"
    );
    $query->execute(['id' => $contentId]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || ($row['status'] ?? '') !== 'published') {
        return ['status' => 'not-published'];
    }
    $contentType = (string) ($row['content_type'] ?? '');
    if (!in_array($contentType, ['page', 'article'], true)) {
        return ['status' => 'ignored-content-type'];
    }
    if ($contentType === 'page' && !cms_seo_page_needs_auto_order($row)) {
        return ['status' => 'metadata-complete'];
    }
    $loaded = cms_content_json_load((string) $row['content_type'], $contentId);
    if (!is_string($row['source_hash']) || !hash_equals((string) $row['source_hash'], (string) $loaded['hash'])) {
        throw new RuntimeException('فایل منبع محتوا با نسخه پایگاه داده همگام نیست.');
    }
    $siteIndexPackage = cms_seo_build_package($pdo, false);
    $siteSettings = cms_seo_settings_get();
    $contentExtract = cms_seo_audit_extract($loaded['document']['content'] ?? [], (string) ($siteSettings['site_url'] ?? ''));
    $isPage = $contentType === 'page';
    $externalUrls = [];
    if (!$isPage) {
        foreach ($contentExtract['links'] as $link) {
            if (empty($link['internal'])) $externalUrls[] = (string) ($link['url'] ?? '');
        }
    }
    $externalLinkChecks = $isPage ? [] : cms_seo_external_link_check_batch($externalUrls, (string) ($siteSettings['site_url'] ?? ''), 12);
    $package = [
        'format' => 'kaveh-seo-package',
        'schema' => 2,
        'created_at' => gmdate(DATE_ATOM),
        'source_locale' => 'fa-IR',
        'site_inventory' => $siteIndexPackage['site_inventory'] ?? [],
        'site_inventory_snapshot' => $siteIndexPackage['site_inventory_snapshot'] ?? [],
        'external_link_checks' => $externalLinkChecks,
        'items' => [[
            'content_id' => $contentId,
            'content_type' => (string) $row['content_type'],
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'excerpt' => (string) ($row['excerpt'] ?? ''),
            'status' => (string) $row['status'],
            'source_sha256' => (string) $row['source_hash'],
            'source_metadata_sha256' => cms_seo_source_metadata_hash($row),
            'seo' => [
                'title' => (string) ($row['seo_title'] ?? ''),
                'description' => (string) ($row['seo_description'] ?? ''),
                'keyword' => (string) ($row['seo_keyword'] ?? ''),
            ],
            'review_mode' => $isPage ? 'page_metadata_only' : 'full_article_review',
            'content_context' => $isPage ? [] : ($loaded['document']['content'] ?? []),
            'audit_context' => $isPage
                ? ['images' => $contentExtract['images']]
                : [
                    'headings' => $contentExtract['headings'],
                    'images' => $contentExtract['images'],
                    'links' => $contentExtract['links'],
                    'paragraph_count' => count($contentExtract['paragraphs']),
                ],
            'content_operations' => [],
            'findings' => [],
        ]],
        'instructions' => $isPage ? [
            'This is a page-builder page. Do not inspect, evaluate, rewrite, shorten, expand, or restructure its body or page-builder data.',
            'Do not apply article criteria: no body length, keyword density or placement, heading counts, paragraph counts, readability, text quality, section completeness, or content-structure scoring.',
            'Create only seo.keyword, seo.title, and seo.description using the page title, excerpt, current metadata, site inventory, and supplied image metadata.',
            'Keep content_context empty, findings empty, and content_operations empty. Do not propose any body, heading, link, layout, image, or page-builder edit.',
            'Keep all identifiers, source hashes, title, slug, excerpt and content unchanged.',
            'Return the complete valid kaveh-seo-package JSON structure.',
        ] : [
            'Review this newly published article against the complete verified site_inventory.',
            'Use site_inventory to identify suitable internal destinations and avoid duplicate or competing topics.',
            'Use external_link_checks as worker-verified HTTP reachability evidence. Restricted or unchecked responses do not prove a link is broken.',
            'Complete all three SEO metadata fields for this published Persian article.',
            'Keep content identifiers, source hashes and unrelated metadata unchanged.',
            'Use structured content_operations only for safe suggestions; text rewrites require human approval.',
            'Set image alt only when the image subject is explicit in the supplied content; do not infer from a filename.',
            'Return only findings supported by supplied content or verification results.',
            'Do not invent facts, specifications, certifications, capacities or claims.',
            'Return the complete valid kaveh-seo-package JSON structure.',
        ],
    ];
    $packageJson = json_encode($package, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $packageHash = hash('sha256', $packageJson);
    // Hash only the source items: timestamps and publication state must not
    // create duplicate orders for the same SEO input.
    $identityItems = $package['items'];
    foreach ($identityItems as &$identityItem) unset($identityItem['status']);
    unset($identityItem);
    $identityHash = hash('sha256', json_encode($identityItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $automationKey = 'seo:' . $contentId . ':' . $identityHash;
    foreach (cms_order_chatgpt_local_orders('seo') as $existing) {
        if (($existing['automation_key'] ?? '') !== $automationKey) continue;
        $existingStatus = (string) ($existing['status'] ?? '');
        if (in_array($existingStatus, ['completed', 'failed', 'superseded', 'cancelled', 'rejected'], true)
            || ($existing['queue_status'] ?? '') === 'completed') {
            continue;
        }
        $existingId = (string) ($existing['order_id'] ?? '');
        $deliveryPath = $existingId !== ''
            ? cms_order_chatgpt_local_path('deliveries', 'seo', $existingId)
            : '';
        if ($deliveryPath !== '' && is_link($deliveryPath)) {
            return ['status' => 'order-state-unverified', 'order_id' => $existingId];
        }
        if ($deliveryPath !== '' && is_file($deliveryPath)) {
            return ['status' => 'delivery-awaiting-import', 'order_id' => $existingId];
        }
        $queuedLocally = in_array($existingStatus, ['queued', 'send_failed'], true)
            && !empty($existing['local_outbox']);
        if ($queuedLocally) {
            return ['status' => 'already-queued', 'order_id' => $existingId];
        }
        $remotePresence = cms_seo_order_remote_presence($existing);
        if ($remotePresence === null) {
            return ['status' => 'order-state-unverified', 'order_id' => $existingId];
        }
        if ($remotePresence) {
            return ['status' => 'already-queued', 'order_id' => $existingId];
        }
        cms_seo_retire_unpublished_order($existing, true, false);
    }
    $orderId = 'seo-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
    $order = [
        'schema_version' => 1,
        'module' => 'seo',
        'order_id' => $orderId,
        'package_type' => 'seo_package_request',
        'status' => 'open',
        'created_at' => gmdate(DATE_ATOM),
        'automation_key' => $automationKey,
        'item_count' => 1,
        'package_sha256' => $packageHash,
        'seo_package' => $package,
    ];
    cms_order_chatgpt_submit_readable('seo', $orderId, $order, [
        'title' => 'تکمیل خودکار سئو · ' . (string) $row['title'],
        'instructions' => 'فقط فیلدهای SEO بسته را تکمیل کن؛ شناسه‌ها و محتوای اصلی باید بدون تغییر بمانند.',
    ]);
    cms_order_chatgpt_update_local_order('seo', $orderId, [
        'actor_id' => $actorId,
        'automation_key' => $automationKey,
        'content_id' => $contentId,
        'content_title' => (string) $row['title'],
        'source_hash' => (string) $row['source_hash'],
        'package_sha256' => $packageHash,
        'item_count' => 1,
    ]);
    return ['status' => 'seo-order-created', 'order_id' => $orderId];
}


/**
 * Serialize SEO automation-key lookup and order creation.
 * Without this lock, two publication/content events could both pass the
 * duplicate check and enqueue separate orders for the same source revision.
 */
function cms_seo_with_automation_order_lock(callable $callback): array
{
    cms_order_chatgpt_storage_bootstrap();
    $lockPath = cms_order_chatgpt_private_root() . DIRECTORY_SEPARATOR . 'seo-automation.lock';
    if (is_link($lockPath)) throw new RuntimeException('قفل سفارش خودکار سئو معتبر نیست.');
    $handle = @fopen($lockPath, 'c+b');
    if (!is_resource($handle)) throw new RuntimeException('قفل سفارش خودکار سئو ساخته نشد.');
    if (PHP_OS_FAMILY !== 'Windows') @chmod($lockPath, 0600);
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        throw new RuntimeException('قفل سفارش خودکار سئو در دسترس نیست.');
    }
    try {
        $result = $callback();
        if (!is_array($result)) throw new RuntimeException('نتیجه صف سفارش خودکار سئو معتبر نیست.');
        return $result;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function cms_seo_create_auto_chatgpt_order(PDO $pdo, string $contentId, int $actorId): array
{
    return cms_seo_with_automation_order_lock(
        static fn(): array => cms_seo_create_auto_chatgpt_order_unlocked($pdo, $contentId, $actorId)
    );
}

function cms_order_chatgpt_import_seo(): array
{
    $sync = cms_order_chatgpt_sync_module('seo');
    $imported = [];
    $ignored = $sync['ignored'] ?? [];
    $failures = [];
    $deferred = [];
    foreach ($sync['deliveries'] ?? [] as $orderId) {
        try {
            $localOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', (string) $orderId));
            if (in_array(($localOrder['status'] ?? ''), ['completed', 'superseded', 'cancelled', 'rejected'], true)) continue;

            // Local order summaries created by the shared outbox do not carry the
            // SEO package hash. Recover the authoritative hash from the immutable
            // GitHub order file instead of comparing the delivery against an empty value.
            $expectedPackageHash = $localOrder['package_sha256'] ?? '';
            if (!is_string($expectedPackageHash) || preg_match('/\\A[a-f0-9]{64}\\z/D', $expectedPackageHash) !== 1) {
                $remoteOrderPath = cms_order_chatgpt_remote_order_path('seo', 'orders', (string) $orderId, $localOrder);
                $remoteOrder = cms_order_chatgpt_github_read($remoteOrderPath);
                $remoteOrderId = $remoteOrder['internal_order_id'] ?? $remoteOrder['order_id'] ?? null;
                $remotePackageHash = $remoteOrder['package_sha256'] ?? null;
                if (($remoteOrder['module'] ?? null) !== 'seo'
                    || $remoteOrderId !== $orderId
                    || !cms_order_chatgpt_remote_record_belongs_to_site($remoteOrder)
                    || ($remoteOrder['remote_order_filename'] ?? null) !== ($localOrder['remote_order_filename'] ?? null)
                    || ($remoteOrder['package_type'] ?? null) !== 'seo_package_request'
                    || !is_string($remotePackageHash)
                    || preg_match('/\\A[a-f0-9]{64}\\z/D', $remotePackageHash) !== 1) {
                    throw new InvalidArgumentException('هویت یا هش بسته سفارش اصلی سئو قابل تأیید نیست.');
                }
                $expectedPackageHash = $remotePackageHash;
                cms_order_chatgpt_update_local_order('seo', (string) $orderId, ['package_sha256' => $expectedPackageHash]);
            }

            $delivery = cms_order_chatgpt_local_delivery('seo', (string) $orderId);
            if (($delivery['schema_version'] ?? null) !== 1
                || ($delivery['module'] ?? null) !== 'seo'
                || !cms_order_chatgpt_remote_record_belongs_to_site($delivery)
                || ($delivery['order_id'] ?? null) !== $orderId
                || ($delivery['package_type'] ?? '') !== 'delivery'
                || ($delivery['delivery_type'] ?? '') !== 'seo_package'
                || ($delivery['status'] ?? '') !== 'ready'
                || !is_array($delivery['seo_package'] ?? null)
                || ($delivery['seo_package']['format'] ?? null) !== 'kaveh-seo-package'
                || ($delivery['seo_package']['schema'] ?? null) !== 2
                || !is_string($delivery['source_package_sha256'] ?? null)
                || !hash_equals($expectedPackageHash, $delivery['source_package_sha256'])) {
                throw new InvalidArgumentException('ساختار یا شناسه بسته تحویل سئو با سفارش اصلی مطابقت ندارد.');
            }
            $pdo = cms_auth_db();
            $pdo->beginTransaction();
            try {
                $count = cms_seo_import_package($pdo, $delivery['seo_package'], (string) $orderId);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $exception;
            }
            // Requeue each item only after SEO metadata is committed. The central worker
            // creates translation orders and owns retry/backoff if GitHub submission fails.
            require_once dirname(__DIR__) . '/app/order_chatgpt_automation.php';
            foreach (($delivery['seo_package']['items'] ?? []) as $seoItem) {
                $contentId = is_array($seoItem) ? (string) ($seoItem['content_id'] ?? '') : '';
                if ($contentId !== '') {
                    cms_order_chatgpt_enqueue_content_event($pdo, $contentId, 'seo-delivery-' . (string) $orderId);
                }
            }
            $remotePath = cms_order_chatgpt_remote_order_path('seo', 'orders', (string) $orderId, $localOrder);
            try {
                $remoteOrder = cms_order_chatgpt_github_read($remotePath);
                $remoteOrder['status'] = 'received';
                $remoteOrder['queue_status'] = 'completed';
                $remoteOrder['received_at'] = gmdate(DATE_ATOM);
                cms_order_chatgpt_github_write($remotePath, $remoteOrder, 'Complete SEO order ' . $orderId);
            } catch (Throwable $remoteError) {
                error_log('SEO remote order status update deferred: ' . get_class($remoteError));
            }
            cms_order_chatgpt_mark_completed('seo', (string) $orderId, ['item_count' => $count]);
            $imported[] = $orderId;
        } catch (Throwable $exception) {
            $note = substr($exception->getMessage(), 0, 1500);
            $failures[] = ['order_id' => (string) $orderId, 'type' => get_class($exception), 'message' => $note];
            if ($exception instanceof InvalidArgumentException || $exception instanceof DomainException) {
                try {
                    cms_order_chatgpt_mark_delivery_returned(
                        'seo',
                        (string) $orderId,
                        $note,
                        get_class($exception),
                        is_array($delivery ?? null) ? $delivery : null,
                        basename((string) ($localOrder['remote_order_filename'] ?? ((string) $orderId . '.json'))),
                        true,
                        is_string($localOrder['delivery_remote_blob_sha'] ?? null) ? $localOrder['delivery_remote_blob_sha'] : null
                    );
                    // Keep the remote workflow marker compatible with the correction
                    // prompt contract; the local CMS order itself is now in returned.
                    $revisionOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', (string) $orderId));
                    cms_order_chatgpt_github_write(
                        cms_order_chatgpt_remote_order_path('seo', 'status', (string) $orderId, $revisionOrder),
                        ['schema_version' => 1, 'site_id' => cms_order_chatgpt_site_id(), 'module' => 'seo', 'order_id' => $orderId, 'status' => 'needs_revision', 'updated_at' => gmdate(DATE_ATOM), 'note' => $note],
                        'Request revision for SEO order ' . $orderId
                    );
                } catch (Throwable $returnError) {
                    error_log('SEO rejected delivery could not be moved to returned archive: ' . get_class($returnError));
                }
                $ignored[] = $orderId;
            } else {
                $deferred[] = $orderId;
                error_log('SEO delivery import deferred: ' . get_class($exception) . ' / ' . $note);
            }
        }
    }
    return ['imported' => $imported, 'ignored' => $ignored, 'deferred' => $deferred, 'ignored_statuses' => $sync['ignored_statuses'] ?? [], 'statuses' => $sync['statuses'] ?? [], 'sync_errors' => $sync['errors'] ?? [], 'failures' => $failures];
}
