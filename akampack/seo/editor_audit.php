<?php
declare(strict_types=1);

require_once __DIR__ . '/review_service.php';

/** Keep editor audit findings outside the public document root. */
function cms_seo_editor_audit_directory(): string
{
    $storage = cms_seo_review_storage();
    $root = $storage['root'] . '/editor-audits';
    if (is_link($root)) throw new RuntimeException('مسیر گزارش‌های سئوی ویرایشگر معتبر نیست.');
    if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
        throw new RuntimeException('ساخت فضای خصوصی گزارش‌های سئو ممکن نشد.');
    }
    $stat = @lstat($root);
    if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0040000) || is_link($root)) {
        throw new RuntimeException('فضای ذخیره گزارش‌های سئو امن نیست.');
    }
    if (PHP_OS_FAMILY !== 'Windows' && (!@chmod($root, 0700) || ((@fileperms($root) ?: 0) & 0777) !== 0700)) {
        throw new RuntimeException('مجوز فضای گزارش‌های سئو امن نشد.');
    }
    return $root;
}

/** Validate and persist one editor-generated SEO audit against the current content revision. */
function cms_seo_editor_audit_save(PDO $pdo, string $contentId, array $report): array
{
    if (!cms_content_json_id_is_valid($contentId) || $pdo->inTransaction()) {
        throw new InvalidArgumentException('شناسه محتوا یا وضعیت پایگاه داده معتبر نیست.');
    }
    $query = $pdo->prepare(
        'SELECT public_id, content_type, title, slug, excerpt, source_hash,
                seo_title, seo_description, seo_keyword
         FROM content_items WHERE public_id = :id LIMIT 1'
    );
    $query->execute(['id' => $contentId]);
    $content = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($content) || !in_array(($content['content_type'] ?? ''), ['page', 'article'], true)) {
        throw new RuntimeException('محتوای موردنظر برای ثبت گزارش سئو پیدا نشد.');
    }
    $contentType = (string) $content['content_type'];
    $metadataSnapshot = $report['source_metadata'] ?? null;
    $currentMetadata = [
        'title' => (string) ($content['title'] ?? ''),
        'slug' => (string) ($content['slug'] ?? ''),
        'excerpt' => (string) ($content['excerpt'] ?? ''),
        'seo_title' => (string) ($content['seo_title'] ?? ''),
        'seo_description' => (string) ($content['seo_description'] ?? ''),
        'seo_keyword' => (string) ($content['seo_keyword'] ?? ''),
    ];
    if (!is_array($metadataSnapshot)) {
        throw new RuntimeException('نسخه فراداده سئو همراه گزارش ارسال نشده است؛ تحلیل را دوباره اجرا کنید.');
    }
    foreach ($currentMetadata as $field => $value) {
        if (!is_string($metadataSnapshot[$field] ?? null) || $metadataSnapshot[$field] !== $value) {
            throw new RuntimeException('فراداده محتوا هنگام تحلیل تغییر کرده است؛ گزارش سئو را دوباره اجرا کنید.');
        }
    }
    $sourceHash = (string) ($report['source_sha256'] ?? '');
    if (preg_match('/\A[a-f0-9]{64}\z/D', $sourceHash) !== 1
        || !is_string($content['source_hash']) || !hash_equals((string) $content['source_hash'], $sourceHash)) {
        throw new RuntimeException('محتوا پس از تحلیل تغییر کرده است؛ دوباره تحلیل را اجرا کنید.');
    }
    $findingsInput = $report['findings'] ?? null;
    if (!is_array($findingsInput) || !array_is_list($findingsInput) || count($findingsInput) > 100) {
        throw new InvalidArgumentException('فهرست ایرادهای سئو معتبر نیست.');
    }
    $findings = [];
    foreach ($findingsInput as $finding) {
        if (!is_array($finding)) throw new InvalidArgumentException('ساختار یکی از ایرادهای سئو معتبر نیست.');
        $severity = (string) ($finding['severity'] ?? '');
        $code = (string) ($finding['code'] ?? '');
        if (!in_array($severity, ['critical', 'high', 'medium', 'low', 'info'], true)
            || preg_match('/\A[a-z0-9_]{2,64}\z/D', $code) !== 1) {
            throw new InvalidArgumentException('شدت یا کد یکی از ایرادهای سئو معتبر نیست.');
        }
        $clean = [];
        foreach (['issue', 'details', 'recommendation'] as $field) {
            $value = $finding[$field] ?? '';
            if (!is_string($value) || strlen($value) > 2000 || preg_match('//u', $value) !== 1) {
                throw new InvalidArgumentException('متن یکی از ایرادهای سئو معتبر نیست.');
            }
            $clean[$field] = trim($value);
        }
        if ($clean['issue'] === '') continue;
        $findings[] = ['severity' => $severity, 'code' => $code] + $clean;
    }
    $score = filter_var($report['score'] ?? null, FILTER_VALIDATE_INT);
    $readability = filter_var($report['readability'] ?? null, FILTER_VALIDATE_INT);
    if ($score === false || $score < 0 || $score > 100 || $readability === false || $readability < 0 || $readability > 100) {
        throw new InvalidArgumentException('امتیازهای گزارش سئو معتبر نیستند.');
    }
    $metrics = [];
    foreach (['word_count', 'keyword_count', 'image_count', 'link_count', 'missing_alt_count'] as $field) {
        $value = filter_var($report[$field] ?? 0, FILTER_VALIDATE_INT);
        if ($value === false || $value < 0 || $value > 1000000) throw new InvalidArgumentException('آمار گزارش سئو معتبر نیست.');
        $metrics[$field] = $value;
    }
    $density = filter_var($report['keyword_density'] ?? 0, FILTER_VALIDATE_FLOAT);
    if ($density === false || $density < 0 || $density > 100) throw new InvalidArgumentException('تراکم کلیدواژه معتبر نیست.');
    $featuredImage = $report['featured_image'] ?? false;
    if (!is_bool($featuredImage)) throw new InvalidArgumentException('وضعیت تصویر شاخص معتبر نیست.');
    if ($contentType === 'page') {
        $allowedPageCodes = [
            'keyword_missing', 'seo_title_missing', 'seo_title_length', 'meta_description_missing', 'meta_description_length',
            'title_alignment', 'slug_alignment', 'keyword_page_title_alignment', 'keyword_seo_title_alignment', 'keyword_meta_alignment',
            'featured_image_missing', 'featured_image_alt_missing', 'featured_image_alt_alignment', 'featured_image_alt_quality',
            'featured_image_alt_generic', 'featured_image_alt_redundant', 'featured_image_alt_stuffing',
            'page_image_alt_missing',
        ];
        foreach ($findings as $finding) {
            if (!in_array($finding['code'], $allowedPageCodes, true)) {
                throw new InvalidArgumentException('گزارش برگه شامل معیارهای مخصوص مقاله است.');
            }
        }
        if ($readability !== 100 || $metrics['word_count'] !== 0 || $metrics['keyword_count'] !== 0 || $metrics['link_count'] !== 0 || (float) $density !== 0.0) {
            throw new InvalidArgumentException('گزارش برگه نباید شامل امتیازدهی محتوایی باشد.');
        }
    }
    $keyword = $report['keyword'] ?? '';
    if (!is_string($keyword) || preg_match('//u', $keyword) !== 1) {
        throw new InvalidArgumentException('کلمه کلیدی گزارش سئو باید متن UTF-8 معتبر باشد.');
    }
    $keywordCharacters = preg_split('//u', $keyword, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($keywordCharacters)) {
        throw new InvalidArgumentException('کلمه کلیدی گزارش سئو قابل پردازش نیست.');
    }
    $keyword = implode('', array_slice($keywordCharacters, 0, 255));
    $record = [
        'schema_version' => 1,
        'content_id' => $contentId,
        'content_type' => $contentType,
        'content_title' => (string) $content['title'],
        'content_slug' => (string) $content['slug'],
        'source_sha256' => $sourceHash,
        'source_metadata_sha256' => cms_seo_source_metadata_hash($content),
        'score' => $score,
        'readability' => $readability,
        'keyword' => $keyword,
        'metrics' => $metrics + ['keyword_density' => $density, 'featured_image' => $featuredImage],
        'findings' => $findings,
        'finding_count' => count($findings),
        'status' => $findings === [] ? 'clear' : 'pending',
        'created_at' => gmdate(DATE_ATOM),
        'updated_at' => gmdate(DATE_ATOM),
    ];
    $path = cms_seo_editor_audit_directory() . '/' . $contentId . '.json';
    if (is_link($path)) throw new RuntimeException('فایل گزارش سئو معتبر نیست.');
    cms_order_chatgpt_json_write($path, $record);
    return $record;
}

/** Return current editor audit reports, newest first. */
function cms_seo_editor_audit_list(int $limit = 200): array
{
    $directory = cms_seo_editor_audit_directory();
    $files = glob($directory . '/*.json') ?: [];
    usort($files, static fn(string $a, string $b): int => (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0));
    $reports = [];
    foreach ($files as $path) {
        if (count($reports) >= max(1, min(10000, $limit))) break;
        if (is_link($path) || !is_file($path)) continue;
        try {
            $report = cms_order_chatgpt_json_read($path);
            if (($report['schema_version'] ?? null) === 1 && is_string($report['content_id'] ?? null)
                && is_array($report['findings'] ?? null)) $reports[] = $report;
        } catch (Throwable) {}
    }
    return $reports;
}

/** Queue all currently pending editor findings for the existing ChatGPT SEO worker. */
function cms_seo_editor_audit_enqueue_all(int $actorId): array
{
    if ($actorId < 1) throw new InvalidArgumentException('شناسه مدیر ثبت‌کننده سفارش معتبر نیست.');
    $reports = cms_seo_editor_audit_list(10000);
    $targetIds = [];
    foreach ($reports as $report) {
        if (($report['status'] ?? '') !== 'pending' || ($report['content_type'] ?? '') !== 'article' || empty($report['findings'])) continue;
        $id = (string) ($report['content_id'] ?? '');
        if (!cms_content_json_id_is_valid($id)) continue;
        $targetIds[] = $id;
    }
    $targetIds = array_values(array_unique($targetIds));
    if ($targetIds === []) throw new RuntimeException('هیچ گزارش دارای ایرادِ ارسال‌نشده‌ای وجود ندارد.');
    $storage = cms_seo_review_storage();
    $lockPath = $storage['root'] . '/queue.lock';
    if (is_link($lockPath)) throw new RuntimeException('قفل صف سفارش‌های سئو معتبر نیست.');
    $lock = @fopen($lockPath, 'c+b');
    if (!is_resource($lock)) throw new RuntimeException('قفل صف سفارش‌های سئو باز نشد.');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('صف سفارش‌های سئو هم‌اکنون در حال تغییر است.');
        $runId = 'seo-editor-audit-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));
        $job = [
            'schema_version' => 1,
            'run_id' => $runId,
            'type' => 'editor_audit_batch',
            'scope' => 'all',
            'target_ids' => $targetIds,
            'actor_id' => $actorId,
            'status' => 'pending',
            'attempts' => 0,
            'target_count' => count($targetIds),
            'created_at' => gmdate(DATE_ATOM),
            'updated_at' => gmdate(DATE_ATOM),
        ];
        $auditDirectory = cms_seo_editor_audit_directory();
        $markedPaths = [];
        try {
            foreach ($targetIds as $id) {
                $path = $auditDirectory . '/' . $id . '.json';
                if (is_link($path) || !is_file($path)) continue;
                $report = cms_order_chatgpt_json_read($path);
                if (($report['status'] ?? '') !== 'pending') continue;
                $report['status'] = 'queued';
                $report['queue_run_id'] = $runId;
                $report['updated_at'] = gmdate(DATE_ATOM);
                cms_order_chatgpt_json_write($path, $report);
                $markedPaths[] = $path;
            }
            cms_order_chatgpt_json_write($storage['queue'] . '/' . $runId . '.json', $job);
        } catch (Throwable $exception) {
            foreach ($markedPaths as $markedPath) {
                try {
                    if (is_link($markedPath) || !is_file($markedPath)) continue;
                    $report = cms_order_chatgpt_json_read($markedPath);
                    if (($report['queue_run_id'] ?? '') !== $runId) continue;
                    $report['status'] = 'pending';
                    unset($report['queue_run_id']);
                    $report['updated_at'] = gmdate(DATE_ATOM);
                    cms_order_chatgpt_json_write($markedPath, $report);
                } catch (Throwable) {}
            }
            throw $exception;
        }
        return ['run_id' => $runId, 'content_count' => count($targetIds), 'status' => 'queued'];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
