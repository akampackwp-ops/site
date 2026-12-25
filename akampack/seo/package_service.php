<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/seo.php';

require_once dirname(__DIR__) . '/app/content_json.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/seo.php';
require_once __DIR__ . '/audit_service.php';
$googleReportsLibrary=dirname(__DIR__).'/modules/google_reports/lib.php';
if(is_file($googleReportsLibrary))require_once $googleReportsLibrary;

/**
 * Build a portable SEO handoff package. Full content is read-only context;
 * imports may update SEO metadata and queue validated structured content operations.
 */
/** Persist a content-addressed, versioned private snapshot of the complete published-site index. */
function cms_seo_store_inventory_snapshot(array $inventory): array
{
    if (!function_exists('cms_order_chatgpt_storage_bootstrap') || !function_exists('cms_order_chatgpt_json_write')) {
        return ['status' => 'storage-unavailable'];
    }
    cms_order_chatgpt_storage_bootstrap();
    $directory = cms_order_chatgpt_private_root() . '/seo/shared';
    if (is_link(dirname($directory)) || is_link($directory)) throw new RuntimeException('مسیر snapshot سئو امن نیست.');
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت فضای snapshot سئو ممکن نشد.');
    }
    if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($directory, 0700) || ((@fileperms($directory) ?: 0) & 0777) !== 0700)) {
        throw new RuntimeException('مجوز فضای snapshot سئو امن نشد.');
    }
    $inventoryJson = json_encode($inventory, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $hash = hash('sha256', $inventoryJson);
    $filename = 'inventory-' . $hash . '.json';
    $snapshotPath = $directory . '/' . $filename;
    if (is_link($snapshotPath)) throw new RuntimeException('فایل snapshot سئو معتبر نیست.');
    if (!is_file($snapshotPath)) {
        cms_order_chatgpt_json_write($snapshotPath, [
            'schema_version' => 1,
            'inventory_sha256' => $hash,
            'generated_at' => gmdate(DATE_ATOM),
            'item_count' => count($inventory),
            'items' => $inventory,
        ]);
    }
    cms_order_chatgpt_json_write($directory . '/current.json', [
        'schema_version' => 1,
        'inventory_sha256' => $hash,
        'storage_key' => 'seo/shared/' . $filename,
        'item_count' => count($inventory),
        'updated_at' => gmdate(DATE_ATOM),
    ]);
    $snapshots = glob($directory . '/inventory-*.json') ?: [];
    usort($snapshots, static fn(string $left, string $right): int => (filemtime($right) ?: 0) <=> (filemtime($left) ?: 0));
    foreach (array_slice($snapshots, 30) as $oldSnapshot) {
        if (is_link($oldSnapshot) || !is_file($oldSnapshot) || $oldSnapshot === $snapshotPath) continue;
        @unlink($oldSnapshot);
    }
    return [
        'sha256' => $hash,
        'storage_key' => 'seo/shared/' . $filename,
        'item_count' => count($inventory),
    ];
}

function cms_seo_build_package(PDO $pdo, bool $aiReady = false, ?array $targetIds = null): array
{
    $buildStartedAt = hrtime(true);
    if ($targetIds !== null) {
        if ($targetIds === []) throw new InvalidArgumentException('برای بازنگری انتخاب‌شده محتوایی تعیین نشده است.');
        foreach ($targetIds as $targetId) {
            if (!is_string($targetId) || !cms_content_json_id_is_valid($targetId)) {
                throw new InvalidArgumentException('فهرست شناسه‌های محتوای بازنگری معتبر نیست.');
            }
        }
    }
    $selectSql = "SELECT id, public_id, content_type, slug, title, excerpt, status,
                         source_hash, seo_title, seo_description, seo_keyword
                  FROM content_items WHERE status = 'published'";
    $selectParams = [];
    if ($targetIds !== null) {
        $targetPlaceholders = [];
        foreach (array_values($targetIds) as $targetIndex => $targetId) {
            $placeholder = ':target_' . $targetIndex;
            $targetPlaceholders[] = $placeholder;
            $selectParams['target_' . $targetIndex] = $targetId;
        }
        $selectSql .= ' OR public_id IN (' . implode(', ', $targetPlaceholders) . ')';
    }
    $selectSql .= ' ORDER BY content_type, id';
    $select = $pdo->prepare($selectSql);
    $select->execute($selectParams);
    $rows = $select->fetchAll(PDO::FETCH_ASSOC);

    $categoryMap = [];
    if (function_exists('cms_content_category_schema_ready') && cms_content_category_schema_ready($pdo)) {
        $categoryRows = $pdo->query(
            "SELECT relation.content_item_id, category.id, category.name, category.slug
             FROM content_item_categories relation
             INNER JOIN content_categories category ON category.id = relation.category_id
             INNER JOIN content_items item ON item.id = relation.content_item_id
             WHERE item.status = 'published'
             ORDER BY category.name ASC, category.id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($categoryRows as $categoryRow) {
            $itemId = (int) $categoryRow['content_item_id'];
            $categoryMap[$itemId][] = [
                'id' => (int) $categoryRow['id'],
                'name' => (string) $categoryRow['name'],
                'slug' => (string) $categoryRow['slug'],
            ];
        }
    }
    $targetSet = null;
    if ($targetIds !== null) {
        $targetSet = [];
        foreach ($targetIds as $targetId) {
            if (!is_string($targetId) || !cms_content_json_id_is_valid($targetId)) {
                throw new InvalidArgumentException('فهرست شناسه‌های محتوای بازنگری معتبر نیست.');
            }
            $targetSet[$targetId] = true;
        }
        if ($targetSet === []) throw new InvalidArgumentException('برای بازنگری انتخاب‌شده محتوایی تعیین نشده است.');
    }
    $items = [];
    $siteInventory = [];
    $externalUrls = [];
    $siteSettings = cms_seo_settings_get();
    foreach ($rows as $row) {
        $id = (string) $row['public_id'];
        $type = (string) $row['content_type'];
        if (!cms_content_json_id_is_valid($id) || !cms_content_json_type_is_valid($type)) {
            continue;
        }
        $canonicalUrl = cms_seo_canonical_url($siteSettings, $type, (string) $row['slug']);
        $excerpt = trim((string) ($row['excerpt'] ?? ''));
        $excerpt = function_exists('mb_substr') ? mb_substr($excerpt, 0, 180, 'UTF-8') : substr($excerpt, 0, 540);
        if (($row['status'] ?? '') === 'published') {
            $siteInventory[] = [
                'content_id' => $id,
                'content_type' => $type,
                'title' => (string) $row['title'],
                'url' => $canonicalUrl,
                'focus_keyword' => (string) ($row['seo_keyword'] ?? ''),
                'seo_title' => (string) ($row['seo_title'] ?? ''),
                'seo_description' => (string) ($row['seo_description'] ?? ''),
                'excerpt' => $excerpt,
                'categories' => $categoryMap[(int) $row['id']] ?? [],
            ];
        }
        if ($targetSet !== null && !isset($targetSet[$id])) continue;
        $entry = [
            'content_id' => $id,
            'content_type' => $type,
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'excerpt' => (string) ($row['excerpt'] ?? ''),
            'status' => (string) $row['status'],
            'source_sha256' => (string) $row['source_hash'],
            'source_metadata_sha256' => cms_seo_source_metadata_hash($row),
            'categories' => $categoryMap[(int) $row['id']] ?? [],
            'findings' => [],
            'content_operations' => [],
            'seo' => [
                'title' => (string) ($row['seo_title'] ?? ''),
                'description' => (string) ($row['seo_description'] ?? ''),
                'keyword' => (string) ($row['seo_keyword'] ?? ''),
            ],
        ];
        if ($aiReady) {
            $loaded = cms_content_json_load($type, $id);
            if (!is_string($row['source_hash']) || !hash_equals((string) $row['source_hash'], (string) $loaded['hash'])) {
                throw new RuntimeException('فایل محتوای «' . $row['title'] . '» با اطلاعات پایگاه داده همگام نیست.');
            }
            $extracted = cms_seo_audit_extract($loaded['document']['content'] ?? [], (string) ($siteSettings['site_url'] ?? ''));
            if ($type === 'page') {
                // Page-builder markup is deliberately excluded from AI review.
                // Only image metadata is exposed as optional technical context.
                $entry['review_mode'] = 'page_metadata_only';
                $entry['content_context'] = [];
                $entry['audit_context'] = ['images' => $extracted['images']];
            } else {
                $entry['review_mode'] = 'full_article_review';
                $entry['content_context'] = $loaded['document']['content'] ?? [];
                $entry['audit_context'] = [
                    'headings' => $extracted['headings'],
                    'images' => $extracted['images'],
                    'links' => $extracted['links'],
                    'paragraph_count' => count($extracted['paragraphs']),
                ];
                foreach ($extracted['links'] as $link) {
                    if (empty($link['internal'])) $externalUrls[] = (string) ($link['url'] ?? '');
                }
            }
        }
        $items[] = $entry;
    }

    // Build a bounded inverted index; avoid an unbounded all-pairs scan on large sites.
    $topicTokensById = [];
    $topicOwners = [];
    foreach ($siteInventory as $inventoryItem) {
        $categoryNames = array_map(static fn(array $category): string => (string) ($category['name'] ?? ''), $inventoryItem['categories'] ?? []);
        $topicText = implode(' ', [
            (string) ($inventoryItem['title'] ?? ''),
            (string) ($inventoryItem['focus_keyword'] ?? ''),
            (string) ($inventoryItem['excerpt'] ?? ''),
            implode(' ', $categoryNames),
        ]);
        $contentId = (string) $inventoryItem['content_id'];
        $tokens = array_slice(cms_seo_audit_topic_tokens($topicText), 0, 24);
        $topicTokensById[$contentId] = $tokens;
        foreach ($tokens as $token) {
            if (count($topicOwners[$token] ?? []) < 100) $topicOwners[$token][] = $contentId;
        }
    }
    $topicItemById = [];
    foreach ($siteInventory as $inventoryItem) $topicItemById[(string) $inventoryItem['content_id']] = $inventoryItem;
    foreach ($siteInventory as $inventoryIndex => &$inventoryItem) {
        $sourceId = (string) $inventoryItem['content_id'];
        $sharedCounts = [];
        foreach ($topicTokensById[$sourceId] ?? [] as $token) {
            foreach ($topicOwners[$token] ?? [] as $candidateId) {
                if ($candidateId !== $sourceId) $sharedCounts[$candidateId] = ($sharedCounts[$candidateId] ?? 0) + 1;
            }
        }
        $candidates = [];
        foreach ($sharedCounts as $candidateId => $sharedCount) {
            if ($sharedCount < 2 || !isset($topicItemById[$candidateId])) continue;
            $candidateTokens = $topicTokensById[$candidateId] ?? [];
            $similarity = cms_seo_audit_topic_similarity($topicTokensById[$sourceId] ?? [], $candidateTokens);
            if ($similarity < 0.08) continue;
            $candidateItem = $topicItemById[$candidateId];
            $candidates[] = [
                'content_id' => $candidateId,
                'content_type' => (string) ($candidateItem['content_type'] ?? ''),
                'title' => (string) ($candidateItem['title'] ?? ''),
                'url' => (string) ($candidateItem['url'] ?? ''),
                'shared_terms' => array_slice(array_values(array_intersect($topicTokensById[$sourceId] ?? [], $candidateTokens)), 0, 5),
                'lexical_similarity' => $similarity,
            ];
        }
        usort($candidates, static fn(array $left, array $right): int => $right['lexical_similarity'] <=> $left['lexical_similarity']);
        $inventoryItem['topic_candidates'] = array_slice($candidates, 0, 5);
    }
    unset($inventoryItem);
    $externalLinkChecks = $aiReady
        ? cms_seo_external_link_check_batch($externalUrls, (string) ($siteSettings['site_url'] ?? ''), 12)
        : [];
    $inventorySnapshot = cms_seo_store_inventory_snapshot($siteInventory);
    $package = [
        'format' => 'kaveh-seo-package',
        'schema' => 2,
        'created_at' => gmdate('c'),
        'source_locale' => 'fa-IR',
        'site_inventory' => $siteInventory,
        'site_inventory_snapshot' => $inventorySnapshot,
        'external_link_checks' => $externalLinkChecks,
        'items' => $items,
    ];
    if ($aiReady) {
        $package['instructions'] = [
            'Review every selected page and article in the package, including drafts when explicitly selected. The site_inventory contains only published internal destinations.',
            'Use site_inventory to identify cross-page relationships, existing internal links, orphan pages and suitable internal-link opportunities.',
            'Review topic_candidates as lexical-overlap signals only; verify search intent and actual subject before calling pages competing or cannibalizing. Do not treat lexical similarity as search-volume or ranking evidence.',
            'Use external_link_checks as worker-verified HTTP reachability evidence. A not_checked, restricted or request_failed result is not proof that a URL is broken; do not replace external URLs without a trustworthy replacement source.',
            'Keep content_id, content_type, slug, title, status, source_sha256 and source_metadata_sha256 unchanged.',
            'Return a content_operations array for each item. Each operation must contain path (array of existing object keys and numeric list indexes), operation, old_value, new_value, reason and confidence (0 to 1).',
            'Allowed operations: replace_internal_link for an existing href/link/url/permalink string, set_alt for an existing alt/alt_text/image_alt string, and propose_text_revision for an existing text/body/paragraph/description/heading string.',
            'Internal-link new_value must exactly match a URL in site_inventory. Never invent or normalize a destination URL.',
            'set_alt is allowed only when the image subject is explicit in the supplied content; do not infer image content from its filename.',
            'propose_text_revision is a suggestion only and requires human approval. External link changes are suggestions only and require a verified source and human approval.',
            'Do not modify content_context directly. Never return arbitrary replacement content or change unrelated page-builder structure.',
            'Keep content_operations empty when no safe, grounded change is justified.',
            'Return findings as an array of grounded issues with severity (critical, high, medium, low or info), code, issue, details and recommendation. Do not report an item as checked when the package does not provide evidence for it.',
            'Do not invent product specifications, certifications, capacities, addresses or claims.',
            'Return the complete valid UTF-8 JSON package with the same format and schema.',
            'Do not remove items or content_context; do not modify content_context.',
            'Return content_operations on each item, even when it is an empty array.',
            'For every item with content_type=page or review_mode=page_metadata_only: page-builder content is immutable and is not part of the content-quality audit. Do not evaluate or score body length, keyword density or placement, headings, paragraph count, readability, text quality, content structure, missing sections, or any other body-content criterion. These are not applicable to pages and must not lower the score or create findings.',
            'For page items, use only the page title, excerpt, existing SEO metadata, site inventory, and supplied image metadata. Complete only seo.keyword, seo.title, and seo.description. Keep findings and content_operations empty. Do not propose or perform text edits, heading edits, link edits, layout edits, or page-builder changes.',
            'For article items, retain the full article SEO review and existing safe structured-operation rules.',
        ];
    } else {
        $package['instructions'] = [
            'Fill or revise only seo.title, seo.description and seo.keyword.',
            'Keep all identifiers, source_sha256 and source_metadata_sha256 values unchanged.',
            'Import updates SEO metadata only; page and article content is never overwritten.',
        ];
    }
    $googleReportsContext = cms_seo_report_get_safe();
    $package['google_reports_context']=$googleReportsContext;
    $package['instructions'][]='از google_reports_context برای اولویت‌بندی سئو استفاده کن. اگر available=true است، reports[0] جدیدترین گزارش و مبنای اصلی تصمیم‌گیری است؛ چهار گزارش بعدی فقط برای مقایسه روندها هستند. ضعف صفحات، فرصت عبارت‌های دارای نمایش و کلیک کم، صفحات قوی، ضعف تعامل، مسیرهای کاربر و لینک‌سازی داخلی را فقط با شواهد واقعی گزارش و محتوای سایت بررسی کن. برای هر پیشنهاد snapshot_id، بازه گزارش و داده مرتبط را ذکر کن. اگر داده لازم وجود ندارد، آن را نامشخص اعلام کن؛ علت یا نتیجه حدس نزن. اگر available=false است، صریحاً اعلام کن که گزارش معتبری در دسترس نیست.';
    $encodedPackage = json_encode($package, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $topicCandidateCount = 0;
    foreach ($siteInventory as $inventoryItem) $topicCandidateCount += count($inventoryItem['topic_candidates'] ?? []);
    $package['build_metrics'] = [
        'inventory_items' => count($siteInventory),
        'target_items' => count($items),
        'topic_candidate_count' => $topicCandidateCount,
        'package_bytes_before_metrics' => strlen($encodedPackage),
        'build_duration_ms' => round((hrtime(true) - $buildStartedAt) / 1000000, 2),
    ];
    return $package;
}

/** Hash all source metadata fields that must remain unchanged during an SEO handoff. */
function cms_seo_source_metadata_hash(array $source): string
{
    return hash('sha256', implode("\x1F", [
        (string) ($source['title'] ?? ''),
        (string) ($source['slug'] ?? ''),
        (string) ($source['excerpt'] ?? ''),
        (string) ($source['seo_title'] ?? ''),
        (string) ($source['seo_description'] ?? ''),
        (string) ($source['seo_keyword'] ?? ''),
    ]));
}

/** Validate current published revisions before updating SEO metadata or queuing content proposals. */
function cms_seo_import_package(PDO $pdo, array $package, string $orderId = ''): int
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('ورود بسته سئو باید داخل تراکنش انجام شود.');
    }
    if (($package['format'] ?? null) !== 'kaveh-seo-package'
        || ($package['schema'] ?? null) !== 2
        || !is_array($package['items'] ?? null)
        || !array_is_list($package['items'])
        || count($package['items']) > 10000) {
        throw new InvalidArgumentException('ساختار بسته سئو معتبر نیست.');
    }

    $seen = [];
    $validated = [];
    $lookup = $pdo->prepare(
        'SELECT content_type, slug, title, excerpt, status, source_hash, seo_title, seo_description, seo_keyword FROM content_items WHERE public_id = :id LIMIT 1 FOR UPDATE'
    );
    foreach ($package['items'] as $item) {
        if (!is_array($item) || !is_string($item['content_id'] ?? null)
            || !cms_content_json_id_is_valid($item['content_id'])
            || !is_string($item['content_type'] ?? null)
            || !cms_content_json_type_is_valid($item['content_type'])
            || !is_string($item['source_sha256'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $item['source_sha256']) !== 1
            || !is_string($item['source_metadata_sha256'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $item['source_metadata_sha256']) !== 1
            || !is_array($item['seo'] ?? null)) {
            throw new InvalidArgumentException('یکی از ردیف‌های بسته سئو ساختار معتبری ندارد.');
        }
        $id = $item['content_id'];
        if (isset($seen[$id])) throw new InvalidArgumentException('شناسه تکراری در بسته سئو وجود دارد.');
        $seen[$id] = true;
        $seo = $item['seo'];
        foreach (['title' => 255, 'description' => 1000, 'keyword' => 255] as $field => $limit) {
            if (!is_string($seo[$field] ?? null) || strlen($seo[$field]) > $limit
                || preg_match('//u', $seo[$field]) !== 1
                || preg_match('/\\S/u', $seo[$field]) !== 1) {
                throw new InvalidArgumentException('یکی از فیلدهای سئو ناقص یا بیش از حد مجاز است.');
            }
        }
        $lookup->execute(['id' => $id]);
        $current = $lookup->fetch(PDO::FETCH_ASSOC);
        $sourceIdentityMatches = is_array($current)
            && $current['content_type'] === $item['content_type']
            && is_string($item['slug'] ?? null) && $current['slug'] === $item['slug']
            && is_string($item['title'] ?? null) && $current['title'] === $item['title']
            && is_string($item['excerpt'] ?? null) && (string) ($current['excerpt'] ?? '') === $item['excerpt']
            && in_array(($item['status'] ?? null), ['draft', 'published'], true)
            && in_array(($current['status'] ?? ''), ['draft', 'published'], true)
            && (($item['status'] === $current['status']) || ($item['status'] === 'draft' && $current['status'] === 'published'))
            && is_string($current['source_hash'])
            && hash_equals((string) $current['source_hash'], $item['source_sha256']);
        $metadataHashMatches = $sourceIdentityMatches
            && hash_equals(cms_seo_source_metadata_hash($current), $item['source_metadata_sha256']);
        // If the database commit succeeded but queuing the follow-up translation
        // event failed, a retry sees the delivered SEO values already persisted.
        // Accept only that exact idempotent state; all other source metadata changes
        // remain stale and must be revised.
        $deliveryAlreadyApplied = $sourceIdentityMatches
            && (string) ($current['seo_title'] ?? '') === trim($seo['title'])
            && (string) ($current['seo_description'] ?? '') === trim($seo['description'])
            && (string) ($current['seo_keyword'] ?? '') === trim($seo['keyword']);
        if (!$sourceIdentityMatches || (!$metadataHashMatches && !$deliveryAlreadyApplied)) {
            throw new InvalidArgumentException('محتوا پس از دریافت بسته تغییر کرده است؛ بسته قدیمی است و قابل ورود نیست.');
        }
        $operations = $item['content_operations'] ?? [];
        if (!is_array($operations) || !array_is_list($operations)) {
            throw new InvalidArgumentException('فهرست اصلاحات محتوایی سئو معتبر نیست.');
        }
        $findings = $item['findings'] ?? [];
        if (!is_array($findings) || !array_is_list($findings)) {
            throw new InvalidArgumentException('گزارش یافته‌های سئو معتبر نیست.');
        }
        // Page-builder documents accept metadata only. Reject any body audit
        // findings or content operations rather than silently accepting a
        // delivery that violates the page-only SEO contract.
        if (($current['content_type'] ?? '') === 'page' && ($operations !== [] || $findings !== [])) {
            throw new InvalidArgumentException('برای برگه‌ها فقط متادیتای سئو قابل ورود است؛ محتوای صفحه‌ساز و یافته‌های محتوایی قابل تغییر نیستند.');
        }
        $validated[] = [
            'id' => $id,
            'content_id' => $id,
            'seo' => $seo,
            'content_type' => (string) $current['content_type'],
            'title' => (string) $current['title'],
            'source_sha256' => (string) $current['source_hash'],
            'content_operations' => $operations,
            'findings' => $findings,
            'already_applied' => !$metadataHashMatches && $deliveryAlreadyApplied,
        ];
    }

    $update = $pdo->prepare(
        'UPDATE content_items
         SET seo_title = :title, seo_description = :description, seo_keyword = :keyword
         WHERE public_id = :id'
    );
    foreach ($validated as $item) {
        $update->execute([
            'title' => trim($item['seo']['title']),
            'description' => trim($item['seo']['description']),
            'keyword' => trim($item['seo']['keyword']),
            'id' => $item['id'],
        ]);
    }
    if ($orderId !== '') {
        require_once __DIR__ . '/review_service.php';
        foreach ($validated as $item) {
            // A retry after the database commit must not duplicate review side effects.
            if (!empty($item['already_applied'])) continue;
            // Persist only non-empty article findings. Metadata-only pages must not
            // create empty content-audit reports or enter the article review pipeline.
            if ($item['content_type'] === 'article' && $item['findings'] !== []) {
                cms_seo_review_store_findings($orderId, $item);
            }
            if ($item['content_operations'] !== []) {
                cms_seo_review_queue_content_operations($orderId, $item);
            }
        }
    }
    return count($validated);
}
