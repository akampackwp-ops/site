<?php
declare(strict_types=1);

/** Redirect rules are private, installation-local SEO data. */
function cms_redirect_storage_path(): string
{
    if (!defined('CMS_PRIVATE_PATH') || !is_dir(CMS_PRIVATE_PATH) || is_link(CMS_PRIVATE_PATH)) {
        throw new RuntimeException('فضای خصوصی ریدایرکت در دسترس نیست.');
    }
    $directory = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'seo';
    if (is_link($directory)) throw new RuntimeException('مسیر ذخیره ریدایرکت معتبر نیست.');
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('ساخت فضای ذخیره ریدایرکت ناموفق بود.');
    }
    $real = realpath($directory);
    if ($real === false || is_link($directory) || !is_dir($real) || !is_writable($real)) {
        throw new RuntimeException('فضای ذخیره ریدایرکت امن یا قابل‌نوشتن نیست.');
    }
    return $real . DIRECTORY_SEPARATOR . 'redirects.json';
}

function cms_redirect_normalize_path(string $value): string
{
    $value = trim($value);
    if ($value === '' || strlen($value) > 2048 || preg_match('//u', $value) !== 1
        || str_contains($value, "\\") || str_contains($value, "\0")) {
        throw new InvalidArgumentException('آدرس باید یک مسیر داخلی معتبر باشد.');
    }
    $parts = parse_url($value);
    if (!is_array($parts) || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user'])
        || isset($parts['pass']) || isset($parts['fragment']) || array_key_exists('query', $parts)) {
        throw new InvalidArgumentException('فقط آدرس داخلی سایت قابل ثبت است؛ دامنه یا fragment وارد نکنید.');
    }
    $path = (string) ($parts['path'] ?? '');
    if ($path === '') throw new InvalidArgumentException('مسیر آدرس خالی است.');
    $path = rawurldecode($path);
    if ($path[0] !== '/') $path = '/' . $path;
    if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1 || preg_match('~(?:^|/)\.\.(?:/|$)~', $path) === 1) {
        throw new InvalidArgumentException('مسیر آدرس مجاز نیست.');
    }
    $path = preg_replace('~/+~', '/', $path) ?? $path;
    if ($path !== '/') $path = rtrim($path, '/');
    return $path;
}

function cms_redirect_rules_read(): array
{
    $path = cms_redirect_storage_path();
    if (is_link($path)) throw new RuntimeException('فایل ریدایرکت معتبر نیست.');
    if (!is_file($path)) return [];
    if (!is_readable($path) || filesize($path) > 2_097_152) throw new RuntimeException('فایل ریدایرکت قابل خواندن نیست.');
    $raw = file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data) || ($data['schema'] ?? null) !== 1 || !is_array($data['rules'] ?? null)) {
        throw new RuntimeException('ساختار فایل ریدایرکت معتبر نیست.');
    }
    if (!array_is_list($data['rules'])) {
        throw new RuntimeException('فهرست قوانین ریدایرکت معتبر نیست.');
    }
    $rules = [];
    foreach ($data['rules'] as $rule) {
        if (!is_array($rule) || !is_string($rule['source'] ?? null) || !is_string($rule['target'] ?? null)
            || !in_array($rule['status'] ?? 301, [301, 302], true)
            || !is_bool($rule['enabled'] ?? true) || !is_bool($rule['automatic'] ?? false)
            || (isset($rule['hits']) && (!is_int($rule['hits']) || $rule['hits'] < 0))
            || (isset($rule['updated_at']) && !is_string($rule['updated_at']))) {
            throw new RuntimeException('یکی از قوانین ذخیره‌شده ریدایرکت ساختار معتبری ندارد.');
        }
        try {
            $source = cms_redirect_normalize_path($rule['source']);
            $target = cms_redirect_normalize_path($rule['target']);
        } catch (Throwable $exception) {
            throw new RuntimeException('یکی از مسیرهای ذخیره‌شده ریدایرکت معتبر نیست.', 0, $exception);
        }
        if ($source === $target || isset($rules[$source])) {
            throw new RuntimeException('قوانین ریدایرکت دارای مبدأ تکراری یا حلقه مستقیم هستند.');
        }
        $rules[$source] = [
            'source' => $source, 'target' => $target,
            'status' => (int) ($rule['status'] ?? 301),
            'enabled' => $rule['enabled'] ?? true,
            'automatic' => $rule['automatic'] ?? false,
            'hits' => $rule['hits'] ?? 0,
            'updated_at' => $rule['updated_at'] ?? '',
        ];
    }
    return array_values($rules);
}

function cms_redirect_rules_write(array $rules): void
{
    $path = cms_redirect_storage_path();
    $payload = json_encode(['schema' => 1, 'updated_at' => gmdate(DATE_ATOM), 'rules' => array_values($rules)],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    $temp = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
    $written = @file_put_contents($temp, $payload, LOCK_EX);
    if ($written !== strlen($payload) || !@rename($temp, $path)) {
        @unlink($temp);
        throw new RuntimeException('ذخیره قوانین ریدایرکت انجام نشد.');
    }
    if (PHP_OS_FAMILY !== 'Windows') @chmod($path, 0600);
}

/** Reject a candidate rule when its enabled destination chain can return to its source. */
function cms_redirect_assert_no_cycle(array $rules, string $source, string $target): void
{
    $lookup = [];
    foreach ($rules as $rule) {
        if (($rule['enabled'] ?? false) === true && is_string($rule['source'] ?? null)
            && is_string($rule['target'] ?? null) && $rule['source'] !== $source) {
            $lookup[$rule['source']] = $rule['target'];
        }
    }
    $cursor = $target;
    $visited = [];
    while (true) {
        if ($cursor === $source || isset($visited[$cursor])) {
            throw new InvalidArgumentException('این ریدایرکت باعث ایجاد حلقه یا زنجیره نامعتبر می‌شود.');
        }
        if (!isset($lookup[$cursor])) return;
        $visited[$cursor] = true;
        $cursor = $lookup[$cursor];
    }
}

function cms_redirect_rule_save(string $sourceInput, string $targetInput, int $status = 301, bool $automatic = false): array
{
    if (!in_array($status, [301, 302], true)) throw new InvalidArgumentException('نوع ریدایرکت معتبر نیست.');
    $source = cms_redirect_normalize_path($sourceInput);
    $target = cms_redirect_normalize_path($targetInput);
    if ($source === $target) throw new InvalidArgumentException('مبدأ و مقصد نمی‌توانند یکسان باشند.');
    $rules = cms_redirect_rules_read();
    $existingSource = null;
    foreach ($rules as $rule) {
        if ($rule['source'] === $source) {
            $existingSource = $rule;
            break;
        }
    }
    if ($automatic && is_array($existingSource) && !$existingSource['automatic']) return $existingSource;
    $rules = array_values(array_filter($rules, static fn(array $item): bool => $item['source'] !== $source));

    // Reject cycles by following the enabled destination chain before writing.
    cms_redirect_assert_no_cycle($rules, $source, $target);

    // Keep every older source pointed directly at the newest destination.
    foreach ($rules as &$rule) {
        if ($rule['target'] === $source && $rule['source'] !== $target) {
            // Flatten disabled historical rules too, so re-enabling one never restores a redirect chain.
            $rule['target'] = $target;
            $rule['updated_at'] = gmdate(DATE_ATOM);
        }
    }
    unset($rule);
    $newRule = ['source'=>$source,'target'=>$target,'status'=>$status,'enabled'=>true,'automatic'=>$automatic,
        'hits'=>0,'updated_at'=>gmdate(DATE_ATOM)];
    $rules[] = $newRule;
    cms_redirect_rules_write($rules);
    return $newRule;
}

function cms_redirect_rule_delete(string $sourceInput): void
{
    $source = cms_redirect_normalize_path($sourceInput);
    $rules = array_values(array_filter(cms_redirect_rules_read(), static fn(array $rule): bool => $rule['source'] !== $source));
    cms_redirect_rules_write($rules);
}

function cms_redirect_rule_toggle(string $sourceInput, bool $enabled): void
{
    $source = cms_redirect_normalize_path($sourceInput);
    $rules = cms_redirect_rules_read();
    $found = false;
    foreach ($rules as &$rule) {
        if ($rule['source'] === $source) {
            if ($enabled && !$rule['enabled']) {
                cms_redirect_assert_no_cycle($rules, $source, $rule['target']);
            }
            $rule['enabled'] = $enabled;
            $rule['updated_at'] = gmdate(DATE_ATOM);
            $found = true;
            break;
        }
    }
    unset($rule);
    if (!$found) throw new InvalidArgumentException('قانون ریدایرکت پیدا نشد.');
    cms_redirect_rules_write($rules);
}

/** Save a direct redirect after a published content slug changes. */
function cms_redirect_record_content_slug_change(array $existing, array $metadata, string $targetStatus): void
{
    if (($existing['status'] ?? '') !== 'published' || $targetStatus !== 'published'
        || !is_string($existing['slug'] ?? null) || !is_string($metadata['slug'] ?? null)
        || $existing['slug'] === $metadata['slug']) return;
    $type = (string) ($existing['content_type'] ?? '');
    if (!in_array($type, ['page', 'article'], true)) return;
    $old = $type === 'article' ? '/article/' . $existing['slug'] : '/' . $existing['slug'];
    $new = $type === 'article' ? '/article/' . $metadata['slug'] : '/' . $metadata['slug'];
    cms_redirect_rule_save($old, $new, 301, true);
}

/** Preserve old published article-category archive URLs when a category slug changes. */
function cms_redirect_record_category_slug_change(PDO $pdo, int $categoryId, string $oldSlug, string $newSlug): void
{
    if ($categoryId < 1
        || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $oldSlug) !== 1
        || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $newSlug) !== 1
        || $oldSlug === $newSlug) return;
    $oldBase = '/blog/category/' . $oldSlug;
    $newBase = '/blog/category/' . $newSlug;
    cms_redirect_rule_save($oldBase, $newBase, 301, true);
    $count = $pdo->prepare(
        "SELECT COUNT(*) FROM content_items i
         INNER JOIN content_item_categories r ON r.content_item_id = i.id
         WHERE i.content_type = 'article' AND i.status = 'published' AND r.category_id = :category_id"
    );
    $count->execute(['category_id' => $categoryId]);
    $pages = max(1, (int) ceil((int) $count->fetchColumn() / 12));
    for ($page = 2; $page <= $pages; $page++) {
        cms_redirect_rule_save($oldBase . '/page/' . $page, $newBase . '/page/' . $page, 301, true);
    }
}

/** Read active historical locale-prefix aliases from the public route map. */
function cms_redirect_locale_prefix_aliases(?string $publicRoot = null): array
{
    $publicRoot ??= dirname(__DIR__);
    $published = rtrim($publicRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'published';
    $marker = $published . DIRECTORY_SEPARATOR . '.multilingual-active';
    $path = $published . DIRECTORY_SEPARATOR . 'locale-redirects.html';
    if (is_link($publicRoot) || is_link($published) || is_link($marker) || is_link($path)
        || !is_file($marker) || !is_readable($marker)
        || trim((string) @file_get_contents($marker)) !== 'active'
        || !is_file($path) || !is_readable($path) || filesize($path) > 1_048_576) {
        return [];
    }
    $raw = file_get_contents($path);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($decoded) || array_is_list($decoded)) return [];
    $aliases = [];
    foreach ($decoded as $oldPrefix => $currentPrefix) {
        if (!is_string($oldPrefix) || !is_string($currentPrefix)
            || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $oldPrefix) !== 1
            || preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $currentPrefix) !== 1
            || $oldPrefix === $currentPrefix) {
            continue;
        }
        $aliases[$oldPrefix] = $currentPrefix;
    }
    return $aliases;
}

/** Rebase a redirect destination when both ends belong to a historical locale prefix. */
function cms_redirect_apply_locale_prefix_alias(string $source, string $target, array $aliases): string
{
    $sourceParts = explode('/', trim($source, '/'));
    $targetParts = explode('/', trim($target, '/'));
    $oldPrefix = $sourceParts[0] ?? '';
    if ($oldPrefix === '' || ($targetParts[0] ?? '') !== $oldPrefix
        || !is_string($aliases[$oldPrefix] ?? null)) {
        return $target;
    }
    $currentPrefix = $aliases[$oldPrefix];
    if (preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $currentPrefix) !== 1) return $target;
    $targetParts[0] = $currentPrefix;
    return '/' . implode('/', $targetParts);
}

function cms_redirect_dispatch_request(?string $publicRoot = null): ?array
{
function cms_redirect_dispatch_request(): ?array
{
    $requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (!is_string($requestPath)) return null;
    $base = defined('CMS_BASE_PATH') ? rtrim((string) CMS_BASE_PATH, '/') : '';
    if ($base !== '' && ($requestPath === $base || str_starts_with($requestPath, $base . '/'))) {
        $requestPath = substr($requestPath, strlen($base));
    }
    try { $source = cms_redirect_normalize_path($requestPath === '' ? '/' : $requestPath); }
    catch (Throwable) { return null; }
    try {
        $rules = cms_redirect_rules_read();
    } catch (Throwable $exception) {
        // A corrupt private rule file must not take the public site offline.
        // Keep rule management fail-closed so an administrator can repair it safely.
        error_log('Redirect dispatch skipped: ' . get_class($exception));
        return null;
    }
    foreach ($rules as $rule) {
        if (!$rule['enabled'] || $rule['source'] !== $source) continue;
        if ($rule['target'] === $source) return null;
        $rebasedTarget = cms_redirect_apply_locale_prefix_alias(
            $source,
            $rule['target'],
            cms_redirect_locale_prefix_aliases($publicRoot)
        );
        $targetPath = $rebasedTarget === '/' ? '/' : $rebasedTarget . '/';
        $encodedTarget = implode('/', array_map('rawurlencode', explode('/', $targetPath)));
        $target = $base . $encodedTarget;
        $query = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
        if (is_string($query) && $query !== '') $target .= '?' . $query;
        header('Cache-Control: public, max-age=3600');
        header('X-Redirect-By: Kaveh-CMS');
        return ['location' => $target, 'status' => (int) $rule['status']];
    }
    return null;
}
