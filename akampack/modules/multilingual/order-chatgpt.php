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
    $bundle = cms_multilingual_export_bundle($pdo);
    $bundle['ai_ready'] = true;
    $bundle['ai_instructions'] = [
        'Translate every included package into its fixed target.locale.',
        'Preserve every source identifier, path, source string, source hash and structural field exactly.',
        'Do not omit, combine or invent content packages or shared segments.',
        'Return the same kaveh-translation-bundle structure with every required translation completed.',
    ];
    $chunks = cms_multilingual_order_split_bundle($bundle);
    $created = [];
    $failed = [];
    $chunkCount = count($chunks);
    foreach ($chunks as $index => $chunk) {
        $id = 'ml-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $chunkJson = json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $bundleHash = hash('sha256', $chunkJson);
        $locales = [];
        foreach ($chunk['content_packages'] as $package) {
            $locale = (string) ($package['target']['locale'] ?? '');
            if ($locale !== '') $locales[$locale] = true;
        }
        foreach ($chunk['shared_packages'] as $package) {
            $locale = (string) ($package['locale'] ?? $package['target_locale'] ?? '');
            if ($locale !== '') $locales[$locale] = true;
        }
        $order = [
            'schema_version' => 1,
            'module' => 'multilingual',
            'order_id' => $id,
            'package_type' => 'translation_bundle_request',
            'status' => 'open',
            'created_at' => gmdate(DATE_ATOM),
            'chunk_index' => $index + 1,
            'chunk_count' => $chunkCount,
            'target_locales' => array_keys($locales),
            'pending_count' => (int) ($chunk['pending_count'] ?? 0),
            'bundle_sha256' => $bundleHash,
            'bundle' => $chunk,
        ];
        try {
            cms_order_chatgpt_submit('multilingual', $id, $order, [
                'title' => 'ترجمه محتوای سایت · بخش ' . ($index + 1) . ' از ' . $chunkCount,
                'instructions' => 'بسته bundle را طبق ai_instructions کامل کن. همه شناسه‌ها و source hashها باید بدون تغییر بمانند. خروجی ترجمه‌شده را در delivery با همان order_id و source_bundle_sha256 ثبت کن.',
            ]);
            cms_order_chatgpt_update_local_order('multilingual', $id, [
                'actor_id' => $actorId,
                'chunk_index' => $index + 1,
                'chunk_count' => $chunkCount,
                'target_locales' => array_keys($locales),
                'pending_count' => (int) ($chunk['pending_count'] ?? 0),
                'bundle_sha256' => $bundleHash,
            ]);
            $created[] = $id;
        } catch (Throwable $exception) {
            $failed[] = ['order_id' => $id, 'message' => substr($exception->getMessage(), 0, 1000)];
        }
    }
    return ['created' => $created, 'failed' => $failed, 'chunk_count' => $chunkCount];
}

function cms_order_chatgpt_import_multilingual(): array
{
    $sync = cms_order_chatgpt_sync_module('multilingual');
    $imported = [];
    $ignored = $sync['ignored'] ?? [];
    foreach ($sync['deliveries'] ?? [] as $orderId) {
        try {
            $localOrderPath = cms_order_chatgpt_local_path('orders', 'multilingual', (string) $orderId);
            $localOrder = cms_order_chatgpt_json_read($localOrderPath);
            if (($localOrder['status'] ?? '') === 'completed') continue;
            $delivery = cms_order_chatgpt_local_delivery('multilingual', (string) $orderId);
            if (($delivery['schema_version'] ?? null) !== 1
                || ($delivery['module'] ?? null) !== 'multilingual'
                || ($delivery['order_id'] ?? null) !== $orderId
                || ($delivery['package_type'] ?? '') !== 'delivery'
                || ($delivery['delivery_type'] ?? '') !== 'multilingual_translation_bundle'
                || ($delivery['status'] ?? '') !== 'ready'
                || !is_array($delivery['bundle'] ?? null)
                || ($delivery['bundle']['format'] ?? null) !== 'kaveh-translation-bundle'
                || ($delivery['bundle']['schema'] ?? null) !== 1
                || ($delivery['bundle']['source_locale'] ?? null) !== 'fa-IR'
                || !is_string($delivery['source_bundle_sha256'] ?? null)
                || !hash_equals((string) ($localOrder['bundle_sha256'] ?? ''), $delivery['source_bundle_sha256'])) {
                throw new InvalidArgumentException('ساختار یا شناسه بسته تحویل ترجمه با سفارش اصلی مطابقت ندارد.');
            }
            $actorId = (int) ($localOrder['actor_id'] ?? 0);
            if ($actorId < 1) throw new RuntimeException('مدیر ثبت‌کننده سفارش برای ثبت ممیزی پیدا نشد.');
            $result = cms_multilingual_import_bundle(cms_auth_db(), $delivery['bundle'], $actorId);
            $remoteOrderPath = cms_order_chatgpt_remote_directory('multilingual', 'orders') . '/' . $orderId . '.json';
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
            try {
                cms_order_chatgpt_update_local_order('multilingual', (string) $orderId, [
                    'status' => 'needs_revision',
                    'status_note' => $note,
                ]);
                cms_order_chatgpt_github_write(
                    cms_order_chatgpt_remote_directory('multilingual', 'status') . '/' . $orderId . '.json',
                    ['schema_version' => 1, 'module' => 'multilingual', 'order_id' => $orderId, 'status' => 'needs_revision', 'updated_at' => gmdate(DATE_ATOM), 'note' => $note],
                    'Request revision for multilingual order ' . $orderId
                );
            } catch (Throwable $statusError) {
                error_log('Multilingual needs-revision status could not be saved: ' . get_class($statusError));
            }
            $ignored[] = $orderId;
        }
    }
    return ['imported' => $imported, 'ignored' => $ignored, 'statuses' => $sync['statuses'] ?? []];
}
