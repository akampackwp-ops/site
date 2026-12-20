<?php
declare(strict_types=1);

require_once __DIR__ . '/order-chatgpt.php';

/** Resolve and create private SEO review storage below the central order root. */
function cms_seo_review_storage(): array
{
    cms_order_chatgpt_storage_bootstrap();
    $root = cms_order_chatgpt_private_root() . '/seo';
    $queue = $root . '/review-queue';
    foreach ([$root, $queue] as $directory) {
        if (is_link($directory)) throw new RuntimeException('مسیر صف بازنگری سئو امن نیست.');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('ساخت فضای خصوصی بازنگری سئو ممکن نشد.');
        }
        $stat = @lstat($directory);
        if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0040000) || is_link($directory)) {
            throw new RuntimeException('هویت پوشه بازنگری سئو معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($directory, 0700) || ((@fileperms($directory) ?: 0) & 0777) !== 0700)) {
            throw new RuntimeException('مجوز پوشه بازنگری سئو امن نشد.');
        }
    }
    return ['root' => $root, 'queue' => $queue, 'state' => $root . '/state.json', 'lock' => $root . '/state.lock'];
}

/** Queue a manual site-wide or recent-content review; no AI/network work occurs in the admin request. */
function cms_seo_review_enqueue(int $actorId, string $scope = 'all'): array
{
    if ($actorId < 1 || !in_array($scope, ['all', 'recent_10', 'recent_20'], true)) {
        throw new InvalidArgumentException('دامنه بازنگری سئو معتبر نیست.');
    }
    $storage = cms_seo_review_storage();
    $runId = 'seo-review-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
    $job = [
        'schema_version' => 1,
        'run_id' => $runId,
        'type' => 'manual',
        'scope' => $scope,
        'actor_id' => $actorId,
        'status' => 'pending',
        'attempts' => 0,
        'created_at' => gmdate(DATE_ATOM),
        'updated_at' => gmdate(DATE_ATOM),
    ];
    cms_order_chatgpt_json_write($storage['queue'] . '/' . $runId . '.json', $job);
    return ['run_id' => $runId, 'status' => 'queued'];
}

/**
 * Count only distinct first-publication events. Every tenth successful publication
 * queues a deep review of the ten most recently published pages/articles.
 */
function cms_seo_register_published_content(PDO $pdo, string $contentId, string $publishedAt = ''): array
{
    if (!cms_content_json_id_is_valid($contentId)) throw new InvalidArgumentException('شناسه محتوای منتشرشده معتبر نیست.');
    $storage = cms_seo_review_storage();
    $lock = @fopen($storage['lock'], 'c+b');
    if (!is_resource($lock)) throw new RuntimeException('قفل شمارنده انتشار سئو باز نشد.');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) return ['status' => 'busy'];
        $state = ['schema_version' => 1, 'published' => [], 'periods' => []];
        if (is_file($storage['state']) && !is_link($storage['state'])) {
            $saved = cms_order_chatgpt_json_read($storage['state']);
            if (($saved['schema_version'] ?? null) !== 1 || !is_array($saved['published'] ?? null) || !is_array($saved['periods'] ?? null)) {
                throw new RuntimeException('ساختار شمارنده انتشار سئو معتبر نیست.');
            }
            $state = $saved;
        }
        if (isset($state['published'][$contentId])) return ['status' => 'already-counted', 'count' => count($state['published'])];
        $state['published'][$contentId] = $publishedAt !== '' ? $publishedAt : gmdate(DATE_ATOM);
        $count = count($state['published']);
        $period = intdiv($count, 10);
        if ($count % 10 === 0 && $period > 0 && !isset($state['periods'][(string) $period])) {
            $query = $pdo->query(
                "SELECT public_id FROM content_items
                 WHERE status = 'published'
                 ORDER BY published_at DESC, id DESC LIMIT 10"
            );
            $targetIds = array_values(array_filter(array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN)), 'cms_content_json_id_is_valid'));
            if (count($targetIds) === 10) {
                $runId = 'seo-auto-' . str_pad((string) $period, 6, '0', STR_PAD_LEFT);
                $jobPath = $storage['queue'] . '/' . $runId . '.json';
                if (!is_file($jobPath) && !is_link($jobPath)) {
                    cms_order_chatgpt_json_write($jobPath, [
                        'schema_version' => 1,
                        'run_id' => $runId,
                        'type' => 'automatic_batch',
                        'scope' => 'recent_10',
                        'target_ids' => $targetIds,
                        'actor_id' => 1,
                        'status' => 'pending',
                        'attempts' => 0,
                        'publication_count' => $count,
                        'created_at' => gmdate(DATE_ATOM),
                        'updated_at' => gmdate(DATE_ATOM),
                    ]);
                }
                $state['periods'][(string) $period] = $runId;
            }
        }
        cms_order_chatgpt_json_write($storage['state'], $state);
        return ['status' => 'counted', 'count' => $count, 'batch_queued' => isset($state['periods'][(string) $period]) && $count % 10 === 0];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Process a bounded number of queued SEO reviews from the central CLI worker. */
function cms_seo_process_review_queue(PDO $pdo, int $limit = 3): array
{
    if ($limit < 1 || $limit > 20 || $pdo->inTransaction()) {
        throw new InvalidArgumentException('محدوده پردازش صف بازنگری سئو معتبر نیست.');
    }
    $storage = cms_seo_review_storage();
    $files = glob($storage['queue'] . '/*.json') ?: [];
    sort($files, SORT_STRING);
    $processed = 0;
    $failed = 0;
    $waiting = 0;
    foreach (array_slice($files, 0, $limit) as $path) {
        if (is_link($path) || !is_file($path)) continue;
        $job = cms_order_chatgpt_json_read($path);
        if (($job['schema_version'] ?? null) !== 1 || !in_array(($job['status'] ?? ''), ['pending', 'retry'], true)) continue;
        $retryAt = strtotime((string) ($job['retry_at'] ?? ''));
        if ($retryAt !== false && $retryAt > time()) { $waiting++; continue; }
        try {
            $scope = (string) ($job['scope'] ?? 'all');
            if (!in_array($scope, ['all', 'recent_10', 'recent_20'], true)) throw new InvalidArgumentException('دامنه ذخیره‌شده بازنگری معتبر نیست.');
            $targetIds = null;
            if (is_array($job['target_ids'] ?? null)) {
                $targetIds = array_values(array_filter($job['target_ids'], 'is_string'));
            } elseif ($scope !== 'all') {
                $limitItems = $scope === 'recent_20' ? 20 : 10;
                $statement = $pdo->query(
                    "SELECT public_id FROM content_items WHERE status = 'published'
                     ORDER BY published_at DESC, id DESC LIMIT " . $limitItems
                );
                $targetIds = array_values(array_filter(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)), 'cms_content_json_id_is_valid'));
            }
            if ($targetIds !== null && $targetIds === []) throw new RuntimeException('محتوای منتشرشده‌ای برای این دامنه بازنگری وجود ندارد.');
            $job['status'] = 'processing';
            $job['updated_at'] = gmdate(DATE_ATOM);
            cms_order_chatgpt_json_write($path, $job);
            $result = cms_seo_create_chatgpt_orders($pdo, max(1, (int) ($job['actor_id'] ?? 1)), $targetIds, [
                'run_id' => (string) $job['run_id'],
                'type' => (string) ($job['type'] ?? 'manual'),
                'scope' => $scope,
                'title' => ($job['type'] ?? '') === 'automatic_batch' ? 'بازنگری دوره‌ای سئو · ۱۰ محتوای اخیر' : 'بازنگری دستی سئوی سایت',
            ]);
            $job['order_ids'] = array_values(array_filter($result['created'], 'is_string'));
            $job['chunk_count'] = (int) $result['chunk_count'];
            $job['failed_chunks'] = $result['failed'];
            if ($result['failed'] === []) {
                $job['status'] = 'completed';
                $job['completed_at'] = gmdate(DATE_ATOM);
                $processed++;
            } else {
                $job['attempts'] = min(255, (int) ($job['attempts'] ?? 0) + 1);
                $job['status'] = $job['attempts'] >= 10 ? 'failed' : 'retry';
                $job['retry_at'] = $job['status'] === 'retry' ? gmdate(DATE_ATOM, time() + min(3600, 120 * (2 ** min(4, $job['attempts'] - 1)))) : null;
                $failed++;
            }
            $job['updated_at'] = gmdate(DATE_ATOM);
            cms_order_chatgpt_json_write($path, $job);
        } catch (Throwable $exception) {
            $job['attempts'] = min(255, (int) ($job['attempts'] ?? 0) + 1);
            $job['last_error'] = substr($exception->getMessage(), 0, 1200);
            $job['status'] = $job['attempts'] >= 10 ? 'failed' : 'retry';
            $job['retry_at'] = $job['status'] === 'retry' ? gmdate(DATE_ATOM, time() + min(3600, 120 * (2 ** min(4, $job['attempts'] - 1)))) : null;
            $job['updated_at'] = gmdate(DATE_ATOM);
            cms_order_chatgpt_json_write($path, $job);
            $failed++;
        }
    }
    return ['processed' => $processed, 'failed' => $failed, 'waiting' => $waiting];
}

/** Compact dashboard data; never performs a site-wide content scan. */
function cms_seo_review_dashboard(): array
{
    $storage = cms_seo_review_storage();
    $state = ['published' => [], 'periods' => []];
    if (is_file($storage['state']) && !is_link($storage['state'])) {
        try { $state = cms_order_chatgpt_json_read($storage['state']); } catch (Throwable) {}
    }
    $jobs = [];
    foreach (array_slice(glob($storage['queue'] . '/*.json') ?: [], -20) as $path) {
        if (is_link($path) || !is_file($path)) continue;
        try { $jobs[] = cms_order_chatgpt_json_read($path); } catch (Throwable) {}
    }
    return [
        'published_count' => count($state['published'] ?? []),
        'until_next_batch' => 10 - (count($state['published'] ?? []) % 10),
        'jobs' => array_reverse($jobs),
    ];
}
