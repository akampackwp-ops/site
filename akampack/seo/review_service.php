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

function cms_seo_review_settings_defaults(): array
{
    return ['auto_batch_enabled' => true, 'batch_size' => 10, 'trigger_every' => 10];
}

function cms_seo_review_settings_get(): array
{
    $storage = cms_seo_review_storage();
    $settings = cms_seo_review_settings_defaults();
    $path = $storage['root'] . '/settings.json';
    if (is_link($path)) throw new RuntimeException('فایل تنظیمات بازنگری سئو معتبر نیست.');
    if (!is_file($path)) return $settings;
    $saved = cms_order_chatgpt_json_read($path);
    if (($saved['schema_version'] ?? null) !== 1) throw new RuntimeException('ساختار تنظیمات بازنگری سئو معتبر نیست.');
    $settings['auto_batch_enabled'] = ($saved['auto_batch_enabled'] ?? true) === true;
    $batchSize = (int) ($saved['batch_size'] ?? 10);
    $settings['batch_size'] = in_array($batchSize, [10, 20], true) ? $batchSize : 10;
    return $settings;
}

function cms_seo_review_settings_save(array $input): array
{
    $enabled = ($input['auto_batch_enabled'] ?? '') === '1';
    $batchSize = filter_var($input['batch_size'] ?? 10, FILTER_VALIDATE_INT);
    if (!in_array($batchSize, [10, 20], true)) throw new InvalidArgumentException('تعداد محتوای بازنگری خودکار باید ۱۰ یا ۲۰ باشد.');
    $storage = cms_seo_review_storage();
    $settings = [
        'schema_version' => 1,
        'auto_batch_enabled' => $enabled,
        'batch_size' => $batchSize,
        'trigger_every' => 10,
        'updated_at' => gmdate(DATE_ATOM),
    ];
    cms_order_chatgpt_json_write($storage['root'] . '/settings.json', $settings);
    return $settings;
}

/** Queue a manual site-wide or recent-content review; no AI/network work occurs in the admin request. */
function cms_seo_review_enqueue(int $actorId, string $scope = 'all'): array
{
    if ($actorId < 1 || !in_array($scope, ['all', 'recent_10', 'recent_20'], true)) {
        throw new InvalidArgumentException('دامنه بازنگری سئو معتبر نیست.');
    }
    $storage = cms_seo_review_storage();
    $lockPath = $storage['root'] . '/queue.lock';
    if (is_link($lockPath)) throw new RuntimeException('قفل صف بازنگری سئو معتبر نیست.');
    $lock = @fopen($lockPath, 'c+b');
    if (!is_resource($lock)) throw new RuntimeException('قفل صف بازنگری سئو باز نشد.');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('یک درخواست بازنگری دیگر در حال ثبت است.');
        foreach (glob($storage['queue'] . '/*.json') ?: [] as $existingPath) {
            if (is_link($existingPath) || !is_file($existingPath)) continue;
            try {
                $existing = cms_order_chatgpt_json_read($existingPath);
                if (($existing['type'] ?? '') === 'manual' && ($existing['scope'] ?? '') === $scope
                    && in_array(($existing['status'] ?? ''), ['pending', 'processing', 'retry', 'awaiting_deliveries'], true)) {
                    return ['run_id' => (string) ($existing['run_id'] ?? ''), 'status' => 'already-queued'];
                }
            } catch (Throwable) {}
        }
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
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Queue a site-wide review every fourteen days so older content is reconsidered
 * when new related pages have appeared, even if the ten-publication threshold is not met.
 */
function cms_seo_review_schedule_periodic(int $intervalDays = 14): array
{
    if ($intervalDays < 7 || $intervalDays > 90) throw new InvalidArgumentException('فاصله بازبینی دوره‌ای سئو معتبر نیست.');
    $storage = cms_seo_review_storage();
    $lock = @fopen($storage['lock'], 'c+b');
    if (!is_resource($lock)) throw new RuntimeException('قفل زمان‌بندی بازبینی دوره‌ای سئو باز نشد.');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('قفل زمان‌بندی بازبینی دوره‌ای سئو دریافت نشد.');
        $state = ['schema_version' => 1, 'published' => [], 'periods' => []];
        if (is_file($storage['state']) && !is_link($storage['state'])) {
            $saved = cms_order_chatgpt_json_read($storage['state']);
            if (($saved['schema_version'] ?? null) !== 1 || !is_array($saved['published'] ?? null) || !is_array($saved['periods'] ?? null)) {
                throw new RuntimeException('ساختار شمارنده انتشار سئو برای زمان‌بندی دوره‌ای معتبر نیست.');
            }
            $state = $saved;
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $lastValue = $state['periodic_last_queued_at'] ?? null;
        if ($lastValue === null) {
            $state['periodic_last_queued_at'] = $now->format(DATE_ATOM);
            $state['periodic_interval_days'] = $intervalDays;
            cms_order_chatgpt_json_write($storage['state'], $state);
            return ['status' => 'initialized', 'due' => false];
        }
        if (!is_string($lastValue)) throw new RuntimeException('زمان آخرین بازبینی دوره‌ای سئو معتبر نیست.');
        try { $last = new DateTimeImmutable($lastValue); }
        catch (Throwable $exception) { throw new RuntimeException('زمان آخرین بازبینی دوره‌ای سئو قابل‌خواندن نیست.', 0, $exception); }
        if ($last > $now) throw new RuntimeException('زمان آخرین بازبینی دوره‌ای سئو در آینده ثبت شده است.');
        if ($last->modify('+' . $intervalDays . ' days') > $now) {
            return ['status' => 'not-due', 'due' => false, 'next_at' => $last->modify('+' . $intervalDays . ' days')->format(DATE_ATOM)];
        }
        $queued = cms_seo_review_enqueue(1, 'all');
        $state['periodic_last_queued_at'] = $now->format(DATE_ATOM);
        $state['periodic_interval_days'] = $intervalDays;
        $state['periodic_run_id'] = (string) ($queued['run_id'] ?? '');
        cms_order_chatgpt_json_write($storage['state'], $state);
        return ['status' => (string) ($queued['status'] ?? 'queued'), 'due' => true, 'run_id' => (string) ($queued['run_id'] ?? '')];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Count only distinct first-publication events. Every tenth successful article publication
 * queues a deep review of the most recently published articles.
 */
function cms_seo_register_published_content(PDO $pdo, string $contentId, string $publishedAt = '', int $actorId = 1): array
{
    if (!cms_content_json_id_is_valid($contentId)) throw new InvalidArgumentException('شناسه محتوای منتشرشده معتبر نیست.');
    $contentTypeLookup = $pdo->prepare("SELECT content_type FROM content_items WHERE public_id = :id LIMIT 1");
    $contentTypeLookup->execute(['id' => $contentId]);
    if ($contentTypeLookup->fetchColumn() !== 'article') {
        return ['status' => 'ignored-non-article', 'batch_queued' => false];
    }
    $storage = cms_seo_review_storage();
    $lock = @fopen($storage['lock'], 'c+b');
    if (!is_resource($lock)) throw new RuntimeException('قفل شمارنده انتشار سئو باز نشد.');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('قفل شمارنده انتشار سئو دریافت نشد.');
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
        $lastBatchQueued = false;
        $reviewSettings = cms_seo_review_settings_get();
        if (empty($reviewSettings['auto_batch_enabled'])) {
            for ($period = 1; $period <= intdiv($count, 10); $period++) {
                $state['periods'][(string) $period] ??= 'disabled';
            }
            cms_order_chatgpt_json_write($storage['state'], $state);
            return ['status' => 'counted', 'count' => $count, 'batch_queued' => false];
        }
        $batchSize = (int) $reviewSettings['batch_size'];
        for ($period = 1; $period <= intdiv($count, 10); $period++) {
            if (isset($state['periods'][(string) $period])) continue;
            $query = $pdo->query(
                "SELECT public_id FROM content_items
                 WHERE content_type = 'article' AND status = 'published'
                 ORDER BY published_at DESC, id DESC LIMIT " . $batchSize
            );
            $targetIds = array_values(array_filter(array_map('strval', $query->fetchAll(PDO::FETCH_COLUMN)), 'cms_content_json_id_is_valid'));
            if (count($targetIds) < 10) continue;
            $runId = 'seo-auto-' . str_pad((string) $period, 6, '0', STR_PAD_LEFT);
            $jobPath = $storage['queue'] . '/' . $runId . '.json';
            if (!is_file($jobPath) && !is_link($jobPath)) {
                cms_order_chatgpt_json_write($jobPath, [
                    'schema_version' => 1,
                    'run_id' => $runId,
                    'type' => 'automatic_batch',
                    'scope' => $batchSize === 20 ? 'recent_20' : 'recent_10',
                    'target_ids' => $targetIds,
                    'actor_id' => max(1, $actorId),
                    'status' => 'pending',
                    'attempts' => 0,
                    'publication_count' => $period * 10,
                    'created_at' => gmdate(DATE_ATOM),
                    'updated_at' => gmdate(DATE_ATOM),
                ]);
            }
            $state['periods'][(string) $period] = $runId;
            $lastBatchQueued = true;
        }
        cms_order_chatgpt_json_write($storage['state'], $state);
        return ['status' => 'counted', 'count' => $count, 'batch_queued' => $lastBatchQueued];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Load only the current bounded batch of saved editor findings for its ChatGPT package. */
function cms_seo_review_editor_findings_for_ids(array $contentIds, PDO $pdo): array
{
    $storage = cms_seo_review_storage();
    $directory = $storage['root'] . '/editor-audits';
    if (is_link($directory) || !is_dir($directory)) return [];
    $result = [];
    foreach (array_slice(array_values(array_unique($contentIds)), 0, 10) as $contentId) {
        if (!is_string($contentId) || !cms_content_json_id_is_valid($contentId)) continue;
        $path = $directory . '/' . $contentId . '.json';
        if (is_link($path) || !is_file($path)) continue;
        try {
            $report = cms_order_chatgpt_json_read($path);
            if (($report['schema_version'] ?? null) !== 1
                || ($report['content_id'] ?? '') !== $contentId
                || ($report['status'] ?? '') !== 'queued'
                || !is_array($report['findings'] ?? null)) continue;
            $statement = $pdo->prepare('SELECT title, slug, excerpt, source_hash, seo_title, seo_description, seo_keyword FROM content_items WHERE public_id = :id LIMIT 1');
            $statement->execute(['id' => $contentId]);
            $current = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($current) || !is_string($current['source_hash'] ?? null)
                || !is_string($report['source_sha256'] ?? null)
                || !hash_equals((string) $current['source_hash'], (string) $report['source_sha256'])
                || !is_string($report['source_metadata_sha256'] ?? null)
                || !hash_equals(cms_seo_source_metadata_hash($current), (string) $report['source_metadata_sha256'])) continue;
            $result[$contentId] = array_slice($report['findings'], 0, 100);
        } catch (Throwable) {}
    }
    return $result;
}

/** Mark the editor audit records whose GitHub orders were accepted. */
function cms_seo_review_mark_editor_audits_submitted(array $contentIds, string $runId): void
{
    $storage = cms_seo_review_storage();
    $directory = $storage['root'] . '/editor-audits';
    if (is_link($directory) || !is_dir($directory)) return;
    foreach (array_values(array_unique($contentIds)) as $contentId) {
        if (!is_string($contentId) || !cms_content_json_id_is_valid($contentId)) continue;
        $path = $directory . '/' . $contentId . '.json';
        if (is_link($path) || !is_file($path)) continue;
        try {
            $report = cms_order_chatgpt_json_read($path);
            if (($report['schema_version'] ?? null) !== 1
                || ($report['content_id'] ?? '') !== $contentId
                || ($report['status'] ?? '') !== 'queued'
                || ($report['queue_run_id'] ?? '') !== $runId) continue;
            $report['status'] = 'submitted';
            $report['submitted_at'] = gmdate(DATE_ATOM);
            $report['updated_at'] = gmdate(DATE_ATOM);
            cms_order_chatgpt_json_write($path, $report);
        } catch (Throwable $exception) {
            error_log('SEO editor audit status update failed: ' . get_class($exception));
        }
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
    $pendingFiles = [];
    foreach ($files as $candidatePath) {
        if (is_link($candidatePath) || !is_file($candidatePath)) continue;
        try {
            $candidateJob = cms_order_chatgpt_json_read($candidatePath);
            if (($candidateJob['schema_version'] ?? null) === 1 && in_array(($candidateJob['status'] ?? ''), ['pending', 'retry', 'processing'], true)) {
                $pendingFiles[] = $candidatePath;
            }
        } catch (Throwable) {}
    }
    $processed = 0;
    $failed = 0;
    $waiting = 0;
    foreach (array_slice($pendingFiles, 0, $limit) as $path) {
        if (is_link($path) || !is_file($path)) continue;
        $jobLockPath = $path . '.lock';
        if (is_link($jobLockPath)) { $waiting++; continue; }
        $jobLock = @fopen($jobLockPath, 'c+b');
        if (!is_resource($jobLock)) { $waiting++; continue; }
        if (!flock($jobLock, LOCK_EX | LOCK_NB)) {
            fclose($jobLock);
            $waiting++;
            continue;
        }
        try {
        try {
            $job = cms_order_chatgpt_json_read($path);
        } catch (Throwable) {
            $failed++;
            continue;
        }
        $retryAt = strtotime((string) ($job['retry_at'] ?? ''));
        if ($retryAt !== false && $retryAt > time()) { $waiting++; continue; }
        if (($job['status'] ?? '') === 'processing') {
            $processingAt = strtotime((string) ($job['processing_at'] ?? ''));
            if ($processingAt !== false && time() < $processingAt + 900) { $waiting++; continue; }
        }
        try {
            $scope = (string) ($job['scope'] ?? 'all');
            if (!in_array($scope, ['all', 'recent_10', 'recent_20'], true)) throw new InvalidArgumentException('دامنه ذخیره‌شده بازنگری معتبر نیست.');
            $targetIds = null;
            if (is_array($job['target_ids'] ?? null)) {
                $targetIds = array_values(array_filter($job['target_ids'], 'is_string'));
            } else {
                $limitItems = $scope === 'recent_10' ? 10 : ($scope === 'recent_20' ? 20 : 0);
                $sql = "SELECT public_id FROM content_items WHERE content_type = 'article' AND status = 'published' ORDER BY published_at DESC, id DESC";
                if ($limitItems > 0) $sql .= ' LIMIT ' . $limitItems;
                $statement = $pdo->query($sql);
                $targetIds = array_values(array_filter(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)), 'cms_content_json_id_is_valid'));
                $job['target_ids'] = $targetIds;
            }
            $targetIds = array_values(array_unique(array_filter($targetIds, 'cms_content_json_id_is_valid')));
            if ($targetIds !== []) {
                $placeholders = [];
                $parameters = [];
                foreach ($targetIds as $targetIndex => $targetId) {
                    $placeholder = ':article_target_' . $targetIndex;
                    $placeholders[] = $placeholder;
                    $parameters[$placeholder] = $targetId;
                }
                $articleLookup = $pdo->prepare(
                    "SELECT public_id FROM content_items
                     WHERE content_type = 'article' AND status = 'published'
                       AND public_id IN (" . implode(', ', $placeholders) . ")"
                );
                $articleLookup->execute($parameters);
                $allowedArticleIds = array_fill_keys(array_map('strval', $articleLookup->fetchAll(PDO::FETCH_COLUMN)), true);
                $targetIds = array_values(array_filter($targetIds, static fn(string $id): bool => isset($allowedArticleIds[$id])));
            }
            if ($targetIds === []) throw new RuntimeException('محتوای منتشرشده‌ای برای این دامنه بازنگری وجود ندارد.');
            $job['target_count'] = count($targetIds);
            $job['status'] = 'processing';
            $job['processing_at'] = gmdate(DATE_ATOM);
            $job['updated_at'] = gmdate(DATE_ATOM);
            cms_order_chatgpt_json_write($path, $job);

            $offset = max(0, min(count($targetIds), (int) ($job['next_offset'] ?? 0)));
            $job['order_ids'] = is_array($job['order_ids'] ?? null) ? $job['order_ids'] : [];
            $job['chunk_count'] = max(0, (int) ($job['chunk_count'] ?? 0));
            $job['failed_chunks'] = [];
            $batchRuns = 0;
            $batchFailed = false;
            while ($offset < count($targetIds) && $batchRuns < 3) {
                $targetBatch = array_slice($targetIds, $offset, 10);
                $batchNumber = intdiv($offset, 10) + 1;
                $runId = (string) $job['run_id'] . '-part-' . $batchNumber;
                $result = cms_seo_create_chatgpt_orders($pdo, max(1, (int) ($job['actor_id'] ?? 1)), $targetBatch, [
                    'run_id' => $runId,
                    'type' => (string) ($job['type'] ?? 'manual'),
                    'scope' => $scope,
                    'title' => ($job['type'] ?? '') === 'automatic_batch'
                        ? 'بازنگری دوره‌ای سئو · ۱۰ محتوای اخیر'
                        : (($job['type'] ?? '') === 'editor_audit_batch' ? 'اصلاح ایرادهای ثبت‌شده سئو' : 'بازنگری دستی سئوی سایت'),
                    'editor_audit_findings' => ($job['type'] ?? '') === 'editor_audit_batch' ? cms_seo_review_editor_findings_for_ids($targetBatch, $pdo) : [],
                ]);
                $job['order_ids'] = array_values(array_unique(array_merge($job['order_ids'], $result['created'])));
                $job['chunk_count'] += (int) $result['chunk_count'];
                $job['failed_chunks'] = array_merge($job['failed_chunks'], $result['failed']);
                $batchRuns++;
                if ($result['failed'] !== []) {
                    $batchFailed = true;
                    break;
                }
                $offset += count($targetBatch);
                $job['next_offset'] = $offset;
                $job['status'] = $offset < count($targetIds) ? 'pending' : 'processing';
                $job['updated_at'] = gmdate(DATE_ATOM);
                cms_order_chatgpt_json_write($path, $job);
            }

            if ($batchFailed) {
                $job['attempts'] = min(255, (int) ($job['attempts'] ?? 0) + 1);
                $job['status'] = $job['attempts'] >= 10 ? 'failed' : 'retry';
                $job['retry_at'] = $job['status'] === 'retry' ? gmdate(DATE_ATOM, time() + min(3600, 120 * (2 ** min(4, $job['attempts'] - 1)))) : null;
                $failed++;
            } elseif ($offset >= count($targetIds)) {
                $job['status'] = 'awaiting_deliveries';
                $job['orders_created_at'] = gmdate(DATE_ATOM);
                $processed++;
            } else {
                $job['status'] = 'pending';
                $waiting++;
            }
            $job['next_offset'] = $offset;
            $job['chunk_count'] = count($job['order_ids']);
            $job['updated_at'] = gmdate(DATE_ATOM);
            cms_order_chatgpt_json_write($path, $job);
            if (($job['status'] ?? '') === 'awaiting_deliveries' && ($job['type'] ?? '') === 'editor_audit_batch') {
                try { cms_seo_review_mark_editor_audits_submitted($targetIds, (string) ($job['run_id'] ?? '')); } catch (Throwable $statusException) { error_log('SEO editor audit submission status update failed: ' . get_class($statusException)); }
            }
        } catch (Throwable $exception) {
            $job['attempts'] = min(255, (int) ($job['attempts'] ?? 0) + 1);
            $job['last_error'] = substr($exception->getMessage(), 0, 1200);
            $job['status'] = $job['attempts'] >= 10 ? 'failed' : 'retry';
            $job['retry_at'] = $job['status'] === 'retry' ? gmdate(DATE_ATOM, time() + min(3600, 120 * (2 ** min(4, $job['attempts'] - 1)))) : null;
            $job['updated_at'] = gmdate(DATE_ATOM);
            cms_order_chatgpt_json_write($path, $job);
            $failed++;
        }
        } finally {
            flock($jobLock, LOCK_UN);
            fclose($jobLock);
        }
    }
    return ['processed' => $processed, 'failed' => $failed, 'waiting' => $waiting];
}

/** Move old report files into private year/month partitions without deleting history. */
function cms_seo_review_archive_old_reports(string $directory, int $keep = 1000): int
{
    if ($keep < 1 || $keep > 10000 || is_link($directory) || !is_dir($directory)) {
        throw new InvalidArgumentException('مسیر یا سقف آرشیو گزارش‌های سئو معتبر نیست.');
    }
    $reports = glob($directory . '/seo-report-*.json') ?: [];
    usort($reports, static fn(string $left, string $right): int => (filemtime($right) ?: 0) <=> (filemtime($left) ?: 0));
    $archiveRoot = $directory . '/archive';
    $moved = 0;
    foreach (array_slice($reports, $keep) as $oldReport) {
        if (is_link($oldReport) || !is_file($oldReport)) continue;
        $timestamp = filemtime($oldReport) ?: time();
        $archiveDirectory = $archiveRoot . '/' . gmdate('Y', $timestamp) . '/' . gmdate('m', $timestamp);
        if (is_link($archiveRoot) || is_link(dirname($archiveDirectory))) continue;
        if (!is_dir($archiveDirectory) && !@mkdir($archiveDirectory, 0700, true) && !is_dir($archiveDirectory)) {
            throw new RuntimeException('ساخت آرشیو گزارش‌های قدیمی سئو ممکن نشد.');
        }
        if (is_link($archiveDirectory) || !is_dir($archiveDirectory)) {
            throw new RuntimeException('مسیر ماهانه آرشیو گزارش‌های سئو معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($archiveDirectory, 0700) || ((@fileperms($archiveDirectory) ?: 0) & 0777) !== 0700)) {
            throw new RuntimeException('مجوز آرشیو گزارش‌های سئو امن نشد.');
        }
        $archivePath = $archiveDirectory . '/' . basename($oldReport);
        if (is_link($archivePath) || is_file($archivePath)) continue;
        if (!@rename($oldReport, $archivePath)) {
            throw new RuntimeException('انتقال گزارش قدیمی به آرشیو سئو انجام نشد.');
        }
        $moved++;
    }
    return $moved;
}

/** Persist structured SEO findings separately from editable content operations. */
function cms_seo_review_store_findings(string $orderId, array $item): ?string
{
    $findings = $item['findings'] ?? [];
    if (!is_array($findings) || !array_is_list($findings) || count($findings) > 50) {
        throw new InvalidArgumentException('گزارش یافته‌های سئو ساختار معتبری ندارد.');
    }
    $validated = [];
    foreach ($findings as $finding) {
        if (!is_array($finding)
            || !in_array(($finding['severity'] ?? ''), ['critical', 'high', 'medium', 'low', 'info'], true)
            || !is_string($finding['code'] ?? null) || trim($finding['code']) === '' || strlen($finding['code']) > 80
            || !is_string($finding['issue'] ?? null) || trim($finding['issue']) === '' || strlen($finding['issue']) > 500
            || !is_string($finding['details'] ?? null) || strlen($finding['details']) > 2000
            || !is_string($finding['recommendation'] ?? null) || strlen($finding['recommendation']) > 2000) {
            throw new InvalidArgumentException('یکی از یافته‌های گزارش سئو معتبر نیست.');
        }
        $validated[] = [
            'severity' => $finding['severity'],
            'code' => trim($finding['code']),
            'issue' => trim($finding['issue']),
            'details' => trim($finding['details']),
            'recommendation' => trim($finding['recommendation']),
        ];
    }
    $contentId = (string) ($item['content_id'] ?? '');
    $sourceHash = (string) ($item['source_sha256'] ?? '');
    if (!cms_content_json_id_is_valid($contentId) || preg_match('/\A[a-f0-9]{64}\z/D', $sourceHash) !== 1) {
        throw new InvalidArgumentException('شناسه یا نسخه محتوای گزارش سئو معتبر نیست.');
    }
    $storage = cms_seo_review_storage();
    $directory = $storage['root'] . '/reports';
    if (is_link($directory)) throw new RuntimeException('مسیر گزارش‌های سئو معتبر نیست.');
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت فضای گزارش‌های سئو ممکن نشد.');
    }
    $reportId = 'seo-report-' . substr(hash('sha256', $orderId . ':' . $contentId), 0, 32);
    $path = $directory . '/' . $reportId . '.json';
    if (is_link($path)) throw new RuntimeException('فایل گزارش سئو معتبر نیست.');
    $report = [
        'schema_version' => 1,
        'report_id' => $reportId,
        'order_id' => $orderId,
        'content_id' => $contentId,
        'content_type' => (string) ($item['content_type'] ?? ''),
        'content_title' => (string) ($item['title'] ?? ''),
        'source_sha256' => $sourceHash,
        'findings' => $validated,
        'finding_count' => count($validated),
        'created_at' => gmdate(DATE_ATOM),
    ];
    $report['report_sha256'] = hash('sha256', json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    cms_order_chatgpt_json_write($path, $report);
    cms_seo_review_archive_old_reports($directory, 1000);
    return $reportId;
}

/** Return a bounded page of reports from current storage and monthly archives. */
function cms_seo_review_reports_page(int $limit = 500, int $offset = 0): array
{
    $storage = cms_seo_review_storage();
    $directory = $storage['root'] . '/reports';
    if (is_link($directory) || !is_dir($directory)) return ['reports' => [], 'total' => 0, 'offset' => max(0, $offset), 'limit' => max(1, min(1000, $limit)), 'next_offset' => max(0, $offset), 'has_more' => false];
    $files = glob($directory . '/seo-report-*.json') ?: [];
    foreach (glob($directory . '/archive/*/*/seo-report-*.json') ?: [] as $archivedPath) $files[] = $archivedPath;
    usort($files, static fn(string $left, string $right): int => (filemtime($right) ?: 0) <=> (filemtime($left) ?: 0));
    $safeLimit = max(1, min(1000, $limit));
    $safeOffset = max(0, min(10000000, $offset));
    $total = count($files);
    $reports = [];
    foreach (array_slice($files, $safeOffset, $safeLimit) as $path) {
        if (is_link($path) || !is_file($path)) continue;
        try {
            $report = cms_order_chatgpt_json_read($path);
            if (($report['schema_version'] ?? null) !== 1 || !is_array($report['findings'] ?? null)) continue;
            if (isset($report['report_sha256'])) {
                $savedHash = (string) $report['report_sha256'];
                unset($report['report_sha256']);
                $actualHash = hash('sha256', json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                if (!hash_equals($savedHash, $actualHash)) continue;
                $report['report_sha256'] = $savedHash;
            }
            $reports[] = $report;
        } catch (Throwable) {}
    }
    return ['reports' => $reports, 'total' => $total, 'offset' => $safeOffset, 'limit' => $safeLimit, 'next_offset' => $safeOffset + count($reports), 'has_more' => $safeOffset + count($reports) < $total];
}

/** Return the newest bounded set of structured SEO audit reports. */
function cms_seo_review_recent_reports(int $limit = 30): array
{
    return cms_seo_review_reports_page($limit, 0)['reports'];
}
{
    $storage = cms_seo_review_storage();
    $directory = $storage['root'] . '/reports';
    if (is_link($directory) || !is_dir($directory)) return [];
    $files = glob($directory . '/seo-report-*.json') ?: [];
    foreach (glob($directory . '/archive/*/*/seo-report-*.json') ?: [] as $archivedPath) $files[] = $archivedPath;
    usort($files, static fn(string $left, string $right): int => (filemtime($right) ?: 0) <=> (filemtime($left) ?: 0));
    $reports = [];
    foreach ($files as $path) {
        if (count($reports) >= max(1, min(10000, $limit))) break;
        if (is_link($path) || !is_file($path)) continue;
        try { $reports[] = cms_order_chatgpt_json_read($path); } catch (Throwable) {}
    }
    return $reports;
}

/** Store AI-proposed body/link/alt edits for explicit human approval. */
function cms_seo_review_queue_content_operations(string $orderId, array $item): ?string
{
    $operations = $item['content_operations'] ?? [];
    if (!is_array($operations) || !array_is_list($operations) || $operations === []) return null;
    if (count($operations) > 100) throw new InvalidArgumentException('تعداد اصلاحات پیشنهادی سئو بیش از حد مجاز است.');
    $storage = cms_seo_review_storage();
    $directory = $storage['root'] . '/pending-approvals';
    if (is_link($directory)) throw new RuntimeException('مسیر تأیید اصلاحات سئو امن نیست.');
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) throw new RuntimeException('ساخت صف تأیید اصلاحات سئو ممکن نشد.');
    $validated = [];
    foreach ($operations as $operation) {
        if (!is_array($operation) || !is_array($operation['path'] ?? null) || !array_is_list($operation['path'])
            || count($operation['path']) < 1 || count($operation['path']) > 32
            || !in_array(($operation['operation'] ?? ''), ['replace_internal_link', 'set_alt', 'propose_text_revision', 'propose_external_link'], true)
            || !is_string($operation['old_value'] ?? null) || !is_string($operation['new_value'] ?? null)
            || trim($operation['new_value']) === '' || $operation['old_value'] === $operation['new_value']
            || strlen($operation['old_value']) > 30000 || strlen($operation['new_value']) > 30000
            || preg_match('//u', $operation['old_value']) !== 1 || preg_match('//u', $operation['new_value']) !== 1
            || !is_string($operation['reason'] ?? null) || trim($operation['reason']) === '' || strlen($operation['reason']) > 1000
            || !is_numeric($operation['confidence'] ?? null) || (float) $operation['confidence'] < 0 || (float) $operation['confidence'] > 1) {
            throw new InvalidArgumentException('یکی از اصلاحات پیشنهادی سئو ساختار معتبر ندارد.');
        }
        foreach ($operation['path'] as $segment) {
            if ((!is_string($segment) || $segment === '' || strlen($segment) > 100)
                && (!is_int($segment) || $segment < 0 || $segment > 10000)) {
                throw new InvalidArgumentException('مسیر یکی از اصلاحات پیشنهادی معتبر نیست.');
            }
        }
        $validated[] = [
            'path' => $operation['path'],
            'operation' => $operation['operation'],
            'old_value' => $operation['old_value'],
            'new_value' => $operation['new_value'],
            'reason' => trim($operation['reason']),
            'confidence' => (float) $operation['confidence'],
        ];
    }
    $contentId = (string) ($item['content_id'] ?? '');
    $sourceHash = (string) ($item['source_sha256'] ?? '');
    if (!cms_content_json_id_is_valid($contentId) || preg_match('/\A[a-f0-9]{64}\z/D', $sourceHash) !== 1) {
        throw new InvalidArgumentException('شناسه یا نسخه محتوای اصلاحات معتبر نیست.');
    }
    $autoOperations = [];
    $manualOperations = [];
    foreach ($validated as $operation) {
        if ($operation['operation'] === 'replace_internal_link' && $operation['confidence'] >= 0.98) {
            $autoOperations[] = $operation;
        } else {
            $manualOperations[] = $operation;
        }
    }
    $id = 'seo-change-' . substr(hash('sha256', $orderId . ':' . $contentId . ':' . $sourceHash), 0, 32);
    $path = $directory . '/' . $id . '.json';
    if (!is_file($path) && !is_link($path)) {
        cms_order_chatgpt_json_write($path, [
            'schema_version' => 1,
            'change_id' => $id,
            'order_id' => $orderId,
            'content_id' => $contentId,
            'content_type' => (string) ($item['content_type'] ?? ''),
            'content_title' => (string) ($item['title'] ?? ''),
            'source_sha256' => $sourceHash,
            'operations' => $autoOperations !== [] ? $autoOperations : $manualOperations,
            'manual_operations' => $autoOperations !== [] ? $manualOperations : [],
            'status' => $autoOperations !== [] ? 'pending_auto_apply' : 'pending_approval',
            'created_at' => gmdate(DATE_ATOM),
        ]);
    }
    return $id;
}

/** Enumerate pending content proposals for the SEO admin page. */
function cms_seo_review_pending_operations(int $limit = 50): array
{
    $storage = cms_seo_review_storage();
    $directory = $storage['root'] . '/pending-approvals';
    if (is_link($directory) || !is_dir($directory)) return [];
    $files = glob($directory . '/seo-change-*.json') ?: [];
    rsort($files, SORT_STRING);
    $items = [];
    $maximum = max(1, min(200, $limit));
    foreach ($files as $path) {
        if (count($items) >= $maximum) break;
        if (is_link($path) || !is_file($path)) continue;
        try {
            $item = cms_order_chatgpt_json_read($path);
            if (($item['status'] ?? '') === 'pending_approval') $items[] = $item;
        } catch (Throwable) {}
    }
    return $items;
}

/** Apply a proposal only if the exact source revision and every old value still match. */
function cms_seo_review_apply_content_changes(PDO $pdo, int $actorId, string $changeId): array
{
    if ($actorId < 1 || preg_match('/\Aseo-change-[a-f0-9]{32}\z/D', $changeId) !== 1 || $pdo->inTransaction()) {
        throw new InvalidArgumentException('شناسه تأیید اصلاحات سئو معتبر نیست.');
    }
    $storage = cms_seo_review_storage();
    $path = $storage['root'] . '/pending-approvals/' . $changeId . '.json';
    if (is_link($path) || !is_file($path)) throw new RuntimeException('درخواست اصلاح سئو پیدا نشد.');
    $pending = cms_order_chatgpt_json_read($path);
    if (!in_array(($pending['status'] ?? ''), ['pending_approval', 'pending_auto_apply'], true) || !is_array($pending['operations'] ?? null)) {
        throw new RuntimeException('این اصلاح قبلاً بررسی شده یا ساختار معتبری ندارد.');
    }
    $contentId = (string) ($pending['content_id'] ?? '');
    $type = (string) ($pending['content_type'] ?? '');
    $expectedHash = (string) ($pending['source_sha256'] ?? '');
    if (!cms_content_json_id_is_valid($contentId) || !cms_content_json_type_is_valid($type)
        || preg_match('/\A[a-f0-9]{64}\z/D', $expectedHash) !== 1) {
        throw new RuntimeException('شناسه یا نسخه محتوای اصلاحات معتبر نیست.');
    }
    $autoMode = ($pending['status'] ?? '') === 'pending_auto_apply';
    $sitePackage = cms_seo_build_package($pdo, false);
    $validInternalUrls = array_fill_keys(array_values(array_filter(array_column($sitePackage['site_inventory'] ?? [], 'url'), static fn(mixed $url): bool => is_string($url) && $url !== '')), true);
    $siteSettings = cms_seo_settings_get();
    $validExternalUrls = [];
    foreach ($pending['operations'] as $candidateOperation) {
        if (!is_array($candidateOperation) || ($candidateOperation['operation'] ?? '') !== 'propose_external_link') continue;
        $candidateUrl = (string) ($candidateOperation['new_value'] ?? '');
        $parts = parse_url($candidateUrl);
        $host = is_array($parts) ? strtolower(rtrim((string) ($parts['host'] ?? ''), '.')) : '';
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || $host === '' || $host === 'localhost' || str_ends_with($host, '.local')
            || !str_contains($host, '.') || isset($parts['user']) || isset($parts['pass'])
            || (filter_var($host, FILTER_VALIDATE_IP) !== false
                && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false)) {
            throw new InvalidArgumentException('نشانی لینک خارجی پیشنهادی معتبر یا عمومی نیست.');
        }
        $externalCheck = cms_seo_external_link_check($candidateUrl, (string) ($siteSettings['site_url'] ?? ''));
        if (($externalCheck['status'] ?? '') !== 'reachable') {
            throw new InvalidArgumentException('لینک خارجی پیشنهادی از نظر دسترسی عمومی تأیید نشد.');
        }
        $validExternalUrls[$candidateUrl] = true;
    }
    $saved = null;
    $originalContent = null;
    $committed = false;
    $applied = 0;
    $pdo->beginTransaction();
    try {
        $lookup = $pdo->prepare(
            'SELECT content_type, status, source_hash FROM content_items WHERE public_id = :id LIMIT 1 FOR UPDATE'
        );
        $lookup->execute(['id' => $contentId]);
        $row = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['content_type'] !== $type || $row['status'] !== 'published'
            || !is_string($row['source_hash']) || !hash_equals($expectedHash, $row['source_hash'])) {
            throw new RuntimeException('محتوا پس از تهیه پیشنهاد تغییر کرده است؛ این پیشنهاد منقضی شده و قابل اعمال نیست.');
        }
        $loaded = cms_content_json_load($type, $contentId);
        if (!hash_equals($expectedHash, (string) $loaded['hash'])) throw new RuntimeException('نسخه فایل محتوا با نسخه ثبت‌شده یکسان نیست.');
        $originalContent = $loaded['document']['content'];
        $updatedContent = $originalContent;
        foreach ($pending['operations'] as $operation) {
            if (!is_array($operation) || !is_array($operation['path'] ?? null) || !array_is_list($operation['path'])) {
                throw new InvalidArgumentException('ساختار مسیر اصلاح معتبر نیست.');
            }
            $pathParts = $operation['path'];
            $field = (string) end($pathParts);
            $kind = (string) ($operation['operation'] ?? '');
            $allowedField = match ($kind) {
                'replace_internal_link', 'propose_external_link' => in_array($field, ['href', 'url', 'link', 'permalink'], true),
                'set_alt' => in_array($field, ['alt', 'alt_text', 'image_alt'], true),
                'propose_text_revision' => in_array($field, ['text', 'body', 'paragraph', 'description', 'heading'], true),
                default => false,
            };
            $minimumConfidence = $autoMode ? 0.98 : 0.9;
            if (!$allowedField || (float) ($operation['confidence'] ?? 0) < $minimumConfidence
                || ($autoMode && $kind !== 'replace_internal_link')) {
                throw new InvalidArgumentException('نوع یا اطمینان یکی از اصلاحات برای اعمال تأییدشده نیست.');
            }
            if ($kind === 'replace_internal_link' && !isset($validInternalUrls[(string) $operation['new_value']])) {
                throw new InvalidArgumentException('مقصد لینک داخلی در فهرست واقعی سایت وجود ندارد.');
            }
            if ($kind === 'propose_external_link' && !isset($validExternalUrls[(string) $operation['new_value']])) {
                throw new InvalidArgumentException('لینک خارجی پیشنهادی در مرحله اعتبارسنجی عمومی تأیید نشد.');
            }
            if ($kind === 'set_alt' && (trim((string) $operation['new_value']) === '' || strlen((string) $operation['new_value']) > 500)) {
                throw new InvalidArgumentException('متن جایگزین تصویر معتبر نیست.');
            }
            if ($kind === 'set_alt') {
                $parentNode = $updatedContent;
                foreach (array_slice($pathParts, 0, -1) as $parentSegment) {
                    if (!is_array($parentNode) || !array_key_exists($parentSegment, $parentNode)) {
                        throw new RuntimeException('ساختار تصویر برای اصلاح Alt پیدا نشد.');
                    }
                    $parentNode = $parentNode[$parentSegment];
                }
                if (!is_array($parentNode)
                    || !(isset($parentNode['src']) || isset($parentNode['image_url']) || isset($parentNode['image']) || isset($parentNode['media_id']))) {
                    throw new InvalidArgumentException('فیلد Alt به یک تصویر مشخص در ساختار محتوا متصل نیست.');
                }
            }
            $cursor =& $updatedContent;
            foreach ($pathParts as $index => $segment) {
                if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                    throw new RuntimeException('مسیر اصلاح دیگر در ساختار محتوا وجود ندارد.');
                }
                if ($index === array_key_last($pathParts)) {
                    if (!is_string($cursor[$segment]) || !hash_equals((string) $operation['old_value'], $cursor[$segment])) {
                        throw new RuntimeException('مقدار قبلی اصلاح تغییر کرده است؛ پیشنهاد منقضی شده است.');
                    }
                    $cursor[$segment] = (string) $operation['new_value'];
                } else {
                    $cursor =& $cursor[$segment];
                }
            }
            unset($cursor);
            $applied++;
        }
        if ($applied < 1) throw new RuntimeException('هیچ اصلاح معتبری برای اعمال وجود ندارد.');
        $saved = cms_content_json_save($type, $contentId, $updatedContent, $expectedHash);
        $update = $pdo->prepare(
            'UPDATE content_items SET source_hash = :new_hash, updated_at = CURRENT_TIMESTAMP
             WHERE public_id = :id AND source_hash = :old_hash AND status = :status'
        );
        $update->execute(['new_hash' => $saved['hash'], 'id' => $contentId, 'old_hash' => $expectedHash, 'status' => 'published']);
        if ($update->rowCount() !== 1) throw new RuntimeException('نسخه محتوا هنگام اعمال اصلاح تغییر کرد.');
        if (function_exists('cms_multilingual_queue_source_change')) {
            cms_multilingual_queue_source_change($pdo, $contentId, 'source-edited');
        }
        $pdo->commit();
        $committed = true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!$committed && is_array($saved) && is_array($originalContent)) {
            try {
                $restored = cms_content_json_save($type, $contentId, $originalContent, (string) $saved['hash']);
                $pdo->beginTransaction();
                $repair = $pdo->prepare('UPDATE content_items SET source_hash = :hash WHERE public_id = :id AND source_hash = :old_hash');
                $repair->execute(['hash' => $restored['hash'], 'id' => $contentId, 'old_hash' => $expectedHash]);
                $pdo->commit();
            } catch (Throwable $compensationError) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('SEO content compensation failed for ' . $contentId . ': ' . get_class($compensationError));
            }
        }
        throw $exception;
    }
    if ($autoMode && is_array($pending['manual_operations'] ?? null) && $pending['manual_operations'] !== []) {
        $pending['status'] = 'pending_approval';
        $pending['operations'] = $pending['manual_operations'];
        unset($pending['manual_operations']);
        $pending['source_sha256'] = (string) ($saved['hash'] ?? '');
        $pending['auto_applied_at'] = gmdate(DATE_ATOM);
        $pending['auto_applied_count'] = $applied;
    } else {
        $pending['status'] = 'applied';
        $pending['applied_at'] = gmdate(DATE_ATOM);
        $pending['applied_by'] = $actorId;
        $pending['applied_source_sha256'] = (string) ($saved['hash'] ?? '');
        $pending['applied_count'] = $applied;
        unset($pending['manual_operations']);
    }
    try {
        cms_order_chatgpt_json_write($path, $pending);
    } catch (Throwable $logError) {
        error_log('SEO applied-change receipt could not be updated: ' . get_class($logError));
    }
    return ['status' => $pending['status'], 'count' => $applied, 'source_hash' => (string) ($saved['hash'] ?? '')];
}

/** Apply only pre-classified high-confidence internal-link and image-alt changes. */
function cms_seo_process_auto_content_changes(PDO $pdo, int $limit = 20): array
{
    if ($limit < 1 || $limit > 100 || $pdo->inTransaction()) throw new InvalidArgumentException('محدوده اصلاح خودکار سئو معتبر نیست.');
    $storage = cms_seo_review_storage();
    $directory = $storage['root'] . '/pending-approvals';
    if (is_link($directory) || !is_dir($directory)) return ['applied' => 0, 'needs_review' => 0];
    $files = glob($directory . '/seo-change-*.json') ?: [];
    sort($files, SORT_STRING);
    $applied = 0;
    $needsReview = 0;
    foreach ($files as $path) {
        if ($applied + $needsReview >= $limit || is_link($path) || !is_file($path)) continue;
        try {
            $pending = cms_order_chatgpt_json_read($path);
            if (($pending['status'] ?? '') !== 'pending_auto_apply') continue;
            $result = cms_seo_review_apply_content_changes($pdo, 1, (string) ($pending['change_id'] ?? ''));
            if (in_array(($result['status'] ?? ''), ['applied', 'pending_approval'], true)) $applied++;
        } catch (Throwable $exception) {
            try {
                $pending = cms_order_chatgpt_json_read($path);
                $pending['operations'] = array_values(array_merge(
                    is_array($pending['operations'] ?? null) ? $pending['operations'] : [],
                    is_array($pending['manual_operations'] ?? null) ? $pending['manual_operations'] : []
                ));
                unset($pending['manual_operations']);
                $pending['status'] = 'pending_approval';
                $pending['auto_apply_error'] = substr($exception->getMessage(), 0, 1000);
                $pending['auto_apply_failed_at'] = gmdate(DATE_ATOM);
                cms_order_chatgpt_json_write($path, $pending);
                $needsReview++;
            } catch (Throwable $writeError) {
                error_log('SEO auto-apply failure could not be queued for review: ' . get_class($writeError));
            }
        }
    }
    return ['applied' => $applied, 'needs_review' => $needsReview];
}

/** Reject a pending content proposal without touching the source document. */
function cms_seo_review_reject_content_changes(string $changeId, int $actorId): void
{
    if ($actorId < 1 || preg_match('/\Aseo-change-[a-f0-9]{32}\z/D', $changeId) !== 1) {
        throw new InvalidArgumentException('شناسه اصلاح سئو معتبر نیست.');
    }
    $storage = cms_seo_review_storage();
    $path = $storage['root'] . '/pending-approvals/' . $changeId . '.json';
    if (is_link($path) || !is_file($path)) throw new RuntimeException('درخواست اصلاح سئو پیدا نشد.');
    $pending = cms_order_chatgpt_json_read($path);
    if (($pending['status'] ?? '') !== 'pending_approval') throw new RuntimeException('این پیشنهاد قبلاً بررسی شده است.');
    $pending['status'] = 'rejected';
    $pending['rejected_at'] = gmdate(DATE_ATOM);
    $pending['rejected_by'] = $actorId;
    cms_order_chatgpt_json_write($path, $pending);
}

/** Compact dashboard data; never performs a site-wide content scan. */
function cms_seo_review_dashboard(): array
{
    $storage = cms_seo_review_storage();
    $state = ['published' => [], 'periods' => []];
    if (is_file($storage['state']) && !is_link($storage['state'])) {
        try { $state = cms_order_chatgpt_json_read($storage['state']); } catch (Throwable) {}
    }
    $localOrders = function_exists('cms_order_chatgpt_local_orders') ? cms_order_chatgpt_local_orders('seo') : [];
    $ordersById = [];
    foreach ($localOrders as $order) {
        $orderId = (string) ($order['order_id'] ?? '');
        if ($orderId !== '') $ordersById[$orderId] = (string) ($order['status'] ?? 'unknown');
    }
    $jobs = [];
    foreach (array_slice(glob($storage['queue'] . '/*.json') ?: [], -20) as $path) {
        if (is_link($path) || !is_file($path)) continue;
        try {
            $job = cms_order_chatgpt_json_read($path);
            $statuses = [];
            foreach (($job['order_ids'] ?? []) as $orderId) {
                if (is_string($orderId)) $statuses[$orderId] = $ordersById[$orderId] ?? 'not-found';
            }
            $job['order_statuses'] = $statuses;
            if (($job['status'] ?? '') === 'awaiting_deliveries' && $statuses !== []) {
                $values = array_values($statuses);
                if (count(array_filter($values, static fn(string $status): bool => $status === 'completed')) === count($values)) {
                    $job['status'] = 'completed';
                    $job['completed_at'] = gmdate(DATE_ATOM);
                    cms_order_chatgpt_json_write($path, $job);
                } elseif (count(array_filter($values, static fn(string $status): bool => in_array($status, ['failed', 'needs_revision', 'send_failed'], true))) > 0) {
                    $job['status'] = 'needs_attention';
                }
            }
            $jobs[] = $job;
        } catch (Throwable) {}
    }
    return [
        'published_count' => count($state['published'] ?? []),
        'until_next_batch' => 10 - (count($state['published'] ?? []) % 10),
        'settings' => cms_seo_review_settings_get(),
        'jobs' => array_reverse($jobs),
    ];
}
