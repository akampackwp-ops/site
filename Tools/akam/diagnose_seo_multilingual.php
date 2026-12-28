<?php
declare(strict_types=1);

/**
 * Read-only business-data diagnostic for SEO audits and multilingual order links.
 * Run with the site's XAMPP PHP. No GitHub API calls or content/order mutations.
 * Normal CMS storage bootstrap may ensure missing private lock/directories exist.
 */
$repositoryRoot = dirname(__DIR__, 2);
define('CMS_SKIP_MODULE_BOOT', true);
require_once $repositoryRoot . '/akampack/app/auth.php';
require_once $repositoryRoot . '/akampack/app/content_json.php';
require_once $repositoryRoot . '/akampack/app/order_chatgpt.php';
require_once $repositoryRoot . '/akampack/seo/order-chatgpt.php';
require_once $repositoryRoot . '/akampack/modules/multilingual/order-chatgpt.php';

try {
    if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
        throw new RuntimeException('CMS installation is not ready.');
    }
    $pdo = cms_auth_db();
    $databaseVersion = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    $query = $pdo->prepare(
        "SELECT public_id, content_type, title, slug, excerpt, source_hash,
                seo_title, seo_description, seo_keyword
         FROM content_items
         WHERE public_id = :sample_id
            OR (content_type = 'page' AND (title LIKE :film_title OR title LIKE :about_title))
         ORDER BY content_type, title"
    );
    $query->execute([
        'sample_id' => '01MASTFVG6F7CN3VKF72N2H3XY',
        'film_title' => '%فیلم%',
        'about_title' => '%درباره%',
    ]);
    $contentRows = $query->fetchAll(PDO::FETCH_ASSOC);

    $privateRoot = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'order-chatgpt';
    $auditDirectory = $privateRoot . DIRECTORY_SEPARATOR . 'seo' . DIRECTORY_SEPARATOR . 'editor-audits';
    $mediaQuery = $pdo->prepare('SELECT mime_type, alt_text FROM media_items WHERE public_id = :id LIMIT 1');
    $multilingualOrders = cms_order_chatgpt_local_orders('multilingual');
    $seoOrders = cms_order_chatgpt_local_orders('seo');
    $multilingualById = [];
    foreach ($multilingualOrders as $order) {
        $id = (string) ($order['order_id'] ?? '');
        if ($id !== '') $multilingualById[$id] = $order;
    }

    $reports = [];
    foreach ($contentRows as $row) {
        $id = (string) ($row['public_id'] ?? '');
        $type = (string) ($row['content_type'] ?? '');
        if ($id === '' || !cms_content_json_type_is_valid($type)) continue;

        $json = null;
        $jsonError = null;
        try {
            $json = cms_content_json_load($type, $id);
        } catch (Throwable $error) {
            $jsonError = get_class($error) . ': ' . $error->getMessage();
        }
        // cms_content_json_load() returns the persisted document envelope.
        // featured_image is a top-level document field; only page-builder data
        // is nested under document.content.
        $document = is_array($json['document'] ?? null) ? $json['document'] : [];
        $featured = is_array($document['featured_image'] ?? null) ? $document['featured_image'] : null;
        $mediaId = is_array($featured) ? (string) ($featured['id'] ?? '') : '';
        $mediaMime = null;
        $mediaLibraryAlt = null;
        if ($mediaId !== '') {
            $mediaQuery->execute(['id' => $mediaId]);
            $mediaRecord = $mediaQuery->fetch(PDO::FETCH_ASSOC);
            if (is_array($mediaRecord)) {
                $mediaMime = is_string($mediaRecord['mime_type'] ?? null) ? $mediaRecord['mime_type'] : null;
                $mediaLibraryAlt = is_string($mediaRecord['alt_text'] ?? null) ? $mediaRecord['alt_text'] : null;
            }
        }

        $auditPath = $auditDirectory . DIRECTORY_SEPARATOR . $id . '.json';
        $audit = null;
        $auditError = null;
        if (is_link($auditPath)) {
            $auditError = 'audit_path_is_symlink';
        } elseif (is_file($auditPath) && is_readable($auditPath)) {
            $bytes = @file_get_contents($auditPath);
            if (is_string($bytes) && strlen($bytes) <= 1048576) {
                try {
                    $decoded = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
                    $audit = is_array($decoded) ? $decoded : null;
                    if ($audit === null) $auditError = 'audit_json_not_object';
                } catch (Throwable $error) {
                    $auditError = 'audit_json_invalid';
                }
            } else {
                $auditError = 'audit_file_unreadable_or_too_large';
            }
        } else {
            $auditError = 'audit_file_missing';
        }

        $sourceHashMatches = is_array($audit)
            && is_string($audit['source_sha256'] ?? null)
            && is_string($row['source_hash'] ?? null)
            && hash_equals((string) $row['source_hash'], (string) $audit['source_sha256']);
        $metadataHashMatches = is_array($audit)
            && is_string($audit['source_metadata_sha256'] ?? null)
            && hash_equals(cms_seo_source_metadata_hash($row), (string) $audit['source_metadata_sha256']);
        $auditCurrent = $sourceHashMatches && $metadataHashMatches;
        $category = cms_seo_content_category($row, $auditCurrent ? $audit : null, $auditCurrent);

        $relatedMultilingual = [];
        foreach ($multilingualOrders as $order) {
            $bundle = is_array($order['bundle'] ?? null) ? $order['bundle'] : [];
            $matchingPackages = [];
            foreach (($bundle['content_packages'] ?? []) as $package) {
                if (!is_array($package) || (string) ($package['source']['content_id'] ?? '') !== $id) continue;
                $matchingPackages[] = [
                    'locale' => (string) ($package['target']['locale'] ?? ''),
                    'segment_count' => is_array($package['segments'] ?? null) ? count($package['segments']) : 0,
                ];
            }
            if ($matchingPackages === [] && (string) ($order['content_id'] ?? '') !== $id) continue;

            $orderId = (string) ($order['order_id'] ?? '');
            $replacementId = (string) ($order['revision_replacement_order_id'] ?? '');
            $replacementIds = is_array($order['revision_replacement_order_ids'] ?? null)
                ? $order['revision_replacement_order_ids'] : [];
            if ($replacementId !== '') $replacementIds[] = $replacementId;
            $replacementIds = array_values(array_unique(array_filter(
                $replacementIds,
                static fn($candidate): bool => is_string($candidate) && cms_order_chatgpt_id_valid($candidate)
            )));
            $replacementOrders = [];
            foreach ($replacementIds as $candidateId) {
                $candidateOrder = $multilingualById[$candidateId] ?? null;
                $replacementOrders[] = [
                    'order_id' => $candidateId,
                    'status' => is_array($candidateOrder) ? (string) ($candidateOrder['status'] ?? '') : null,
                ];
            }
            $replacement = $replacementId !== '' ? ($multilingualById[$replacementId] ?? null) : null;
            $outboxPath = $privateRoot . '/outbox/multilingual/' . $orderId . '.json';
            $deliveryPath = $privateRoot . '/deliveries/multilingual/' . $orderId . '.json';
            $relatedMultilingual[] = [
                'order_id' => $orderId,
                'request_id' => (string) ($order['request_id'] ?? ''),
                'status' => (string) ($order['status'] ?? ''),
                'target_locales' => is_array($order['target_locales'] ?? null) ? array_values($order['target_locales']) : [],
                'matching_content_packages' => $matchingPackages,
                'shared_package_count' => is_array($bundle['shared_packages'] ?? null) ? count($bundle['shared_packages']) : 0,
                'local_outbox_flag' => !empty($order['local_outbox']),
                'outbox_file_exists' => !is_link($outboxPath) && is_file($outboxPath),
                'delivery_file_exists' => !is_link($deliveryPath) && is_file($deliveryPath),
                'github_commit_recorded' => cms_order_chatgpt_commit_is_valid($order['github_commit'] ?? null),
                'revision_replacement_order_id' => $replacementId !== '' ? $replacementId : null,
                'revision_replacement_order_ids' => $replacementIds,
                'replacement_orders' => $replacementOrders,
                'replacement_status' => is_array($replacement) ? (string) ($replacement['status'] ?? '') : null,
                'source_revision_followup_order_id' => (string) ($order['source_revision_followup_order_id'] ?? ''),
            ];
        }

        $relatedSeo = [];
        foreach ($seoOrders as $order) {
            if ((string) ($order['content_id'] ?? '') !== $id) continue;
            $orderId = (string) ($order['order_id'] ?? '');
            $outboxPath = $privateRoot . '/outbox/seo/' . $orderId . '.json';
            $relatedSeo[] = [
                'order_id' => $orderId,
                'status' => (string) ($order['status'] ?? ''),
                'automation_key' => (string) ($order['automation_key'] ?? ''),
                'local_outbox_flag' => !empty($order['local_outbox']),
                'outbox_file_exists' => !is_link($outboxPath) && is_file($outboxPath),
                'github_commit_recorded' => cms_order_chatgpt_commit_is_valid($order['github_commit'] ?? null),
            ];
        }

        $reports[] = [
            'content' => [
                'public_id' => $id,
                'content_type' => $type,
                'title' => (string) ($row['title'] ?? ''),
                'slug' => (string) ($row['slug'] ?? ''),
                'database_source_hash_prefix' => substr((string) ($row['source_hash'] ?? ''), 0, 12),
                'json_source_hash_prefix' => is_array($json) ? substr((string) ($json['hash'] ?? ''), 0, 12) : null,
                'json_hash_matches_database' => is_array($json)
                    && is_string($json['hash'] ?? null)
                    && is_string($row['source_hash'] ?? null)
                    && hash_equals((string) $row['source_hash'], (string) $json['hash']),
                'json_revision' => (int) ($document['revision'] ?? 0),
                'json_error' => $jsonError,
            ],
            'featured_image' => [
                'media_id' => $mediaId !== '' ? $mediaId : null,
                'alt_text' => is_array($featured) ? (string) ($featured['alt_text'] ?? $featured['alt'] ?? '') : null,
                'media_library_alt_text' => $mediaLibraryAlt,
                'alt_text_matches_media_library' => is_array($featured) && is_string($mediaLibraryAlt)
                    ? hash_equals((string) ($featured['alt_text'] ?? $featured['alt'] ?? ''), $mediaLibraryAlt)
                    : null,
                'mime_type' => $mediaMime,
                'media_record_valid' => in_array($mediaMime, ['image/jpeg', 'image/png', 'image/webp'], true),
            ],
            'seo_metadata' => [
                'keyword_present' => cms_seo_metadata_value_is_present($row['seo_keyword'] ?? null),
                'title_present' => cms_seo_metadata_value_is_present($row['seo_title'] ?? null),
                'description_present' => cms_seo_metadata_value_is_present($row['seo_description'] ?? null),
                'filled_count' => cms_seo_metadata_filled_count($row),
            ],
            'seo_audit' => [
                'file_exists' => is_file($auditPath) && !is_link($auditPath),
                'audit_error' => $auditError,
                'current_source_hash' => $sourceHashMatches,
                'current_metadata_hash' => $metadataHashMatches,
                'is_current' => $auditCurrent,
                'category' => $category,
                'score' => is_array($audit) ? ($audit['score'] ?? null) : null,
                'status' => is_array($audit) ? ($audit['status'] ?? null) : null,
                'metrics' => is_array($audit) && is_array($audit['metrics'] ?? null) ? $audit['metrics'] : null,
                'finding_codes' => is_array($audit['findings'] ?? null)
                    ? array_values(array_map(static fn($finding): string => is_array($finding) ? (string) ($finding['code'] ?? '') : '', $audit['findings']))
                    : [],
            ],
            'seo_orders' => $relatedSeo,
            'multilingual_orders' => $relatedMultilingual,
        ];
    }

    $output = [
        'diagnostic_version' => 1,
        'read_only_content_and_orders' => true,
        'storage_bootstrap_may_ensure_missing_directories' => true,
        'remote_github_checks_performed' => false,
        'database_version' => $databaseVersion,
        'private_storage_available' => defined('CMS_PRIVATE_PATH') && is_dir(CMS_PRIVATE_PATH),
        'matched_content_count' => count($reports),
        'reports' => $reports,
        'notes' => [
            'Local metadata and order states only; no tokens, passwords or content bodies are printed.',
            'Normal JSON/order readers may create missing private lock or storage directories; no content or order records are written.',
            'No GitHub API request was made. This report cannot prove remote file absence.',
        ],
    ];
    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Diagnostic failed: ' . get_class($error) . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
