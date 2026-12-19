<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/order_chatgpt.php';
require_once __DIR__ . '/package_service.php';

function cms_seo_order_split_package(array $package, int $maxBytes = 820000): array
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

function cms_seo_create_chatgpt_orders(PDO $pdo, int $actorId): array
{
    if ($actorId < 1) throw new InvalidArgumentException('شناسه مدیر ثبت‌کننده سفارش معتبر نیست.');
    $package = cms_seo_build_package($pdo, true);
    $chunks = cms_seo_order_split_package($package);
    $created = [];
    $failed = [];
    $chunkCount = count($chunks);
    foreach ($chunks as $index => $chunk) {
        $id = 'seo-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $hash = hash('sha256', json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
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
            'seo_package' => $chunk,
        ];
        try {
            cms_order_chatgpt_submit('seo', $id, $order, [
                'title' => 'بهینه‌سازی سئوی محتوا · بخش ' . ($index + 1) . ' از ' . $chunkCount,
                'instructions' => 'فقط فیلدهای seo.title، seo.description و seo.keyword را کامل یا اصلاح کن. شناسه‌ها، slug، title، status، source_sha256 و content_context را تغییر نده. خروجی را در delivery ثبت کن.',
            ]);
            cms_order_chatgpt_update_local_order('seo', $id, [
                'actor_id' => $actorId,
                'chunk_index' => $index + 1,
                'chunk_count' => $chunkCount,
                'item_count' => count($chunk['items']),
                'package_sha256' => $hash,
            ]);
            $created[] = $id;
        } catch (Throwable $exception) {
            $failed[] = ['order_id' => $id, 'message' => substr($exception->getMessage(), 0, 1000)];
        }
    }
    return ['created' => $created, 'failed' => $failed, 'chunk_count' => $chunkCount];
}

function cms_order_chatgpt_import_seo(): array
{
    $sync = cms_order_chatgpt_sync_module('seo');
    $imported = [];
    $ignored = $sync['ignored'] ?? [];
    foreach ($sync['deliveries'] ?? [] as $orderId) {
        try {
            $localOrder = cms_order_chatgpt_json_read(cms_order_chatgpt_local_path('orders', 'seo', (string) $orderId));
            if (($localOrder['status'] ?? '') === 'completed') continue;
            $delivery = cms_order_chatgpt_local_delivery('seo', (string) $orderId);
            if (($delivery['schema_version'] ?? null) !== 1
                || ($delivery['module'] ?? null) !== 'seo'
                || ($delivery['order_id'] ?? null) !== $orderId
                || ($delivery['package_type'] ?? '') !== 'delivery'
                || ($delivery['delivery_type'] ?? '') !== 'seo_package'
                || ($delivery['status'] ?? '') !== 'ready'
                || !is_array($delivery['seo_package'] ?? null)
                || ($delivery['seo_package']['format'] ?? null) !== 'kaveh-seo-package'
                || ($delivery['seo_package']['schema'] ?? null) !== 1
                || !is_string($delivery['source_package_sha256'] ?? null)
                || !hash_equals((string) ($localOrder['package_sha256'] ?? ''), $delivery['source_package_sha256'])) {
                throw new InvalidArgumentException('ساختار یا شناسه بسته تحویل سئو با سفارش اصلی مطابقت ندارد.');
            }
            $pdo = cms_auth_db();
            $pdo->beginTransaction();
            try {
                $count = cms_seo_import_package($pdo, $delivery['seo_package']);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $exception;
            }
            $remotePath = cms_order_chatgpt_remote_directory('seo', 'orders') . '/' . $orderId . '.json';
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
            try {
                cms_order_chatgpt_update_local_order('seo', (string) $orderId, ['status' => 'needs_revision', 'status_note' => $note]);
                cms_order_chatgpt_github_write(
                    cms_order_chatgpt_remote_directory('seo', 'status') . '/' . $orderId . '.json',
                    ['schema_version' => 1, 'module' => 'seo', 'order_id' => $orderId, 'status' => 'needs_revision', 'updated_at' => gmdate(DATE_ATOM), 'note' => $note],
                    'Request revision for SEO order ' . $orderId
                );
            } catch (Throwable $statusError) {
                error_log('SEO needs-revision status could not be saved: ' . get_class($statusError));
            }
            $ignored[] = $orderId;
        }
    }
    return ['imported' => $imported, 'ignored' => $ignored, 'statuses' => $sync['statuses'] ?? []];
}
