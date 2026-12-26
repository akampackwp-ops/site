<?php
declare(strict_types=1);

const CMS_SITE_SYNC_SCHEMA = 1;
const CMS_SITE_SYNC_MAX_BODY = 52428800;
const CMS_SITE_SYNC_MAX_ITEMS = 5000;
const CMS_SITE_SYNC_MAX_CLOCK_SKEW = 300;

/** Private workspace for peer credentials, replay protection, staged packages and history. */
function cms_site_sync_workspace(?string $privateRoot = null): array
{
    $input = $privateRoot ?? (defined('CMS_PRIVATE_PATH') ? (string) CMS_PRIVATE_PATH : '');
    if ($input === '' || is_link($input)) throw new RuntimeException('فضای خصوصی همگام‌سازی معتبر نیست.');
    $private = realpath($input);
    if ($private === false || !is_dir($private) || !is_writable($private)) throw new RuntimeException('فضای خصوصی همگام‌سازی در دسترس نیست.');
    $root = $private . DIRECTORY_SEPARATOR . 'site-sync';
    foreach ([$root, $root . DIRECTORY_SEPARATOR . 'staging', $root . DIRECTORY_SEPARATOR . 'history'] as $dir) {
        if (is_link($dir)) throw new RuntimeException('مسیر همگام‌سازی نمی‌تواند symlink باشد.');
        if (!is_dir($dir) && !@mkdir($dir, 0700)) throw new RuntimeException('ساخت فضای خصوصی همگام‌سازی ناموفق بود.');
        $real = realpath($dir);
        if ($real === false || !cms_site_sync_path_within($real, $private) || !is_dir($real) || !is_writable($real)) {
            throw new RuntimeException('مسیر فضای خصوصی همگام‌سازی معتبر نیست.');
        }
        if (PHP_OS_FAMILY !== 'Windows') @chmod($real, 0700);
    }
    return ['root' => realpath($root), 'staging' => realpath($root . DIRECTORY_SEPARATOR . 'staging'),
        'history' => realpath($root . DIRECTORY_SEPARATOR . 'history'),
        'config' => $root . DIRECTORY_SEPARATOR . 'peer.json',
        'nonces' => $root . DIRECTORY_SEPARATOR . 'nonces.json',
        'baseline' => $root . DIRECTORY_SEPARATOR . 'baseline.json'];
}

function cms_site_sync_path_within(string $path, string $root): bool
{
    $path = rtrim(str_replace('\\', '/', $path), '/');
    $root = rtrim(str_replace('\\', '/', $root), '/');
    if (PHP_OS_FAMILY === 'Windows') { $path = strtolower($path); $root = strtolower($root); }
    return $path === $root || str_starts_with($path, $root . '/');
}

function cms_site_sync_config_read(?string $privateRoot = null): array
{
    $workspace = cms_site_sync_workspace($privateRoot);
    $path = $workspace['config'];
    if (!file_exists($path)) return ['peer_url' => '', 'peer_name' => '', 'shared_secret' => '', 'configured' => false];
    if (is_link($path) || !is_file($path) || filesize($path) > 16384) throw new RuntimeException('فایل اتصال همگام‌سازی معتبر نیست.');
    $data = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new RuntimeException('ساختار اتصال همگام‌سازی معتبر نیست.');
    $url = cms_site_sync_peer_url_validate($data['peer_url'] ?? '');
    $name = is_string($data['peer_name'] ?? null) ? trim($data['peer_name']) : '';
    $secret = $data['shared_secret'] ?? '';
    if (!is_string($secret) || ($secret !== '' && preg_match('/\A[a-f0-9]{64,128}\z/D', $secret) !== 1)) {
        throw new RuntimeException('کلید مشترک همگام‌سازی معتبر نیست.');
    }
    return ['peer_url' => $url, 'peer_name' => substr($name, 0, 120), 'shared_secret' => $secret,
        'configured' => $url !== '' && $secret !== ''];
}

function cms_site_sync_peer_url_validate(mixed $value): string
{
    if (!is_string($value)) throw new InvalidArgumentException('آدرس سایت مقابل معتبر نیست.');
    $value = trim($value);
    if ($value === '') return '';
    if (strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f]/', $value) === 1) throw new InvalidArgumentException('آدرس سایت مقابل معتبر نیست.');
    $parts = parse_url($value);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])) throw new InvalidArgumentException('آدرس سایت مقابل باید فقط شامل مبدأ و مسیر نصب باشد.');
    $scheme = strtolower((string) $parts['scheme']);
    $host = strtolower(trim((string) $parts['host'], '[]'));
    $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    if ($scheme !== 'https' && !($scheme === 'http' && $local)) throw new InvalidArgumentException('برای سایت آنلاین فقط HTTPS مجاز است؛ HTTP فقط برای localhost پذیرفته می‌شود.');
    if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) throw new InvalidArgumentException('درگاه آدرس سایت معتبر نیست.');
    $path = rtrim((string) ($parts['path'] ?? ''), '/');
    if (preg_match('#(?:^|/)(?:api/site-sync\.php|admin)(?:/|$)#i', $path) === 1) throw new InvalidArgumentException('آدرس باید ریشه نصب Kaveh باشد، نه مسیر API یا مدیریت.');
    return rtrim($value, '/');
}

function cms_site_sync_config_save(string $peerUrl, string $peerName, string $secret, ?string $privateRoot = null): void
{
    $url = cms_site_sync_peer_url_validate($peerUrl);
    $peerName = trim($peerName);
    if (strlen($peerName) > 120 || preg_match('//u', $peerName) !== 1) throw new InvalidArgumentException('نام سایت مقابل معتبر نیست.');
    if ($url === '') throw new InvalidArgumentException('آدرس سایت مقابل را وارد کنید.');
    $secret = strtolower($secret);
    if (preg_match('/\A[a-f0-9]{64,128}\z/D', $secret) !== 1) throw new InvalidArgumentException('کلید مشترک باید ۶۴ تا ۱۲۸ نویسه hex باشد.');
    $workspace = cms_site_sync_workspace($privateRoot);
    $payload = json_encode(['peer_url' => $url, 'peer_name' => $peerName, 'shared_secret' => $secret],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $tmp = $workspace['config'] . '.tmp-' . bin2hex(random_bytes(8));
    if (file_put_contents($tmp, $payload, LOCK_EX) !== strlen($payload)) { @unlink($tmp); throw new RuntimeException('ذخیره اتصال همگام‌سازی ناموفق بود.'); }
    if (PHP_OS_FAMILY !== 'Windows') @chmod($tmp, 0600);
    if (is_link($workspace['config']) || !@rename($tmp, $workspace['config'])) { @unlink($tmp); throw new RuntimeException('ثبت امن اتصال همگام‌سازی ناموفق بود.'); }
}

function cms_site_sync_signature(string $secret, string $timestamp, string $nonce, string $body): string
{
    return hash_hmac('sha256', $timestamp . "\n" . $nonce . "\n" . hash('sha256', $body), $secret);
}

/** Verify signed peer requests with a five-minute window and persistent single-use nonces. */
function cms_site_sync_request_authenticate(string $secret, string $timestamp, string $nonce, string $signature, string $body, ?string $privateRoot = null): bool
{
    if (preg_match('/\A[a-f0-9]{64,128}\z/D', $secret) !== 1
        || preg_match('/\A[0-9]{10}\z/D', $timestamp) !== 1
        || preg_match('/\A[a-f0-9]{32}\z/D', $nonce) !== 1
        || preg_match('/\A[a-f0-9]{64}\z/D', $signature) !== 1
        || strlen($body) > CMS_SITE_SYNC_MAX_BODY
        || abs(time() - (int) $timestamp) > CMS_SITE_SYNC_MAX_CLOCK_SKEW
        || !hash_equals(cms_site_sync_signature($secret, $timestamp, $nonce, $body), $signature)) return false;
    $workspace = cms_site_sync_workspace($privateRoot);
    $path = $workspace['nonces'];
    if (is_link($path)) return false;
    $handle = @fopen($path, 'c+b');
    if ($handle === false || !flock($handle, LOCK_EX)) { if (is_resource($handle)) fclose($handle); return false; }
    try {
        $handleInfo = fstat($handle); $pathInfo = @lstat($path);
        if (!is_array($handleInfo) || !is_array($pathInfo) || (($handleInfo['mode'] & 0170000) !== 0100000)
            || (($pathInfo['mode'] & 0170000) !== 0100000) || $handleInfo['dev'] !== $pathInfo['dev']
            || $handleInfo['ino'] !== $pathInfo['ino'] || is_link($path)) return false;
        $raw = stream_get_contents($handle);
        $items = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($items)) $items = [];
        $now = time();
        $items = array_filter($items, static fn($expiry) => is_int($expiry) && $expiry >= $now);
        if (isset($items[$nonce])) return false;
        $items[$nonce] = $now + CMS_SITE_SYNC_MAX_CLOCK_SKEW;
        if (count($items) > 2000) $items = array_slice($items, -1000, null, true);
        $json = json_encode($items, JSON_THROW_ON_ERROR);
        rewind($handle);
        if (!ftruncate($handle, 0) || fwrite($handle, $json) !== strlen($json) || !fflush($handle)) return false;
        return true;
    } catch (Throwable) { return false; }
    finally { flock($handle, LOCK_UN); fclose($handle); }
}

/** Build a safe, deterministic list of changes. Missing items are never deleted automatically. */
function cms_site_sync_diff(array $local, array $remote): array
{
    $normalize = static function (string $type, array $record): array {
        unset($record['created_at'], $record['updated_at'], $record['stored_name'], $record['archive_path']);
        if ($type === 'content' && is_array($record['source_document'] ?? null)) {
            $record['source_document'] = ['content' => $record['source_document']['content'] ?? []];
        }
        if ($type === 'menus' && is_array($record['items'] ?? null)) {
            foreach ($record['items'] as &$item) unset($item['key']);
            unset($item);
        }
        return $record;
    };
    $types = ['categories', 'content', 'menus', 'media', 'site'];
    $changes = [];
    foreach ($types as $type) {
        $left = is_array($local[$type] ?? null) ? $local[$type] : [];
        $right = is_array($remote[$type] ?? null) ? $remote[$type] : [];
        foreach (['local' => $left, 'remote' => $right] as $side => $records) {
            foreach ($records as $key => $record) {
                if (!is_string($key) || !is_array($record)) continue;
                $other = $side === 'local' ? $right : $left;
                $hash = hash('sha256', json_encode($normalize($type, $record), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $otherHash = isset($other[$key]) && is_array($other[$key])
                    ? hash('sha256', json_encode($normalize($type, $other[$key]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) : null;
                if ($otherHash === $hash) continue;
                $changes[] = ['type' => $type, 'key' => $key, 'side' => $side,
                    'state' => $otherHash === null ? 'only-' . $side : 'different',
                    'hash' => $hash, 'label' => cms_site_sync_record_label($type, $record)];
            }
        }
    }
    usort($changes, static fn($a, $b) => [$a['type'], $a['label'], $a['side']] <=> [$b['type'], $b['label'], $b['side']]);
    return $changes;
}

function cms_site_sync_record_label(string $type, array $record): string
{
    $value = match ($type) {
        'content' => $record['title'] ?? $record['slug'] ?? '',
        'categories' => $record['name'] ?? $record['slug'] ?? '',
        'menus' => $record['name'] ?? $record['slug'] ?? '',
        'media' => $record['original_name'] ?? '',
        default => 'تنظیمات سایت',
    };
    return is_string($value) ? mb_substr($value, 0, 160, 'UTF-8') : '';
}

/** Export only content, categories, navigation, public site settings and media; never users or credentials. */
function cms_site_sync_snapshot(PDO $pdo): array
{
    require_once __DIR__ . '/content_json.php';
    require_once __DIR__ . '/media_storage.php';
    $snapshot = ['schema' => CMS_SITE_SYNC_SCHEMA, 'site_id' => defined('CMS_SITE_ID') ? CMS_SITE_ID : '',
        'created_at' => gmdate(DATE_ATOM), 'categories' => [], 'content' => [], 'menus' => [], 'media' => [], 'site' => []];
    try {
        foreach ($pdo->query('SELECT name, slug, description FROM content_categories ORDER BY slug')->fetchAll() as $row) {
            $snapshot['categories'][(string) $row['slug']] = $row;
        }
    } catch (Throwable) { /* Older installations may not have category tables. */ }
    $columns = [];
    try { $columns = $pdo->query("SHOW COLUMNS FROM content_items")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable) {}
    $allowed = ['public_id','content_type','slug','title','excerpt','status','published_at','seo_keyword','seo_title','seo_description','robots'];
    $selected = array_values(array_intersect($allowed, $columns));
    if (in_array('public_id', $selected, true)) {
        foreach ($pdo->query('SELECT ' . implode(',', $selected) . ' FROM content_items ORDER BY public_id')->fetchAll() as $row) {
            $id = (string) ($row['public_id'] ?? '');
            $type = (string) ($row['content_type'] ?? '');
            if (!cms_content_json_id_is_valid($id) || !cms_content_json_type_is_valid($type)) continue;
            $source = cms_content_json_load($type, $id);
            $row['source_document'] = $source['document'];
            $row['categories'] = [];
            try {
                $q = $pdo->prepare('SELECT c.slug FROM content_item_categories ic JOIN content_categories c ON c.id=ic.category_id JOIN content_items i ON i.id=ic.content_item_id WHERE i.public_id=:id ORDER BY c.slug');
                $q->execute(['id' => $id]);
                $row['categories'] = array_values(array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN)));
            } catch (Throwable) {}
            $snapshot['content'][$id] = $row;
        }
    }
    $menuColumns = [];
    try { $menuColumns = $pdo->query('SHOW COLUMNS FROM site_menus')->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable) {}
    $menuAllowed = ['name','slug','status','custom_html','template_key','overlay_enabled','sticky_enabled'];
    $menuSelected = array_values(array_intersect($menuAllowed, $menuColumns));
    if (in_array('slug', $menuSelected, true)) {
        foreach ($pdo->query('SELECT id,' . implode(',', $menuSelected) . ' FROM site_menus ORDER BY slug')->fetchAll() as $menu) {
            $menuId = (int) $menu['id']; $slug = (string) $menu['slug'];
            $items = $pdo->prepare('SELECT id,parent_id,title,link_type,url,content_id,target,status,sort_order FROM site_menu_items WHERE menu_id=:id ORDER BY sort_order,id');
            $items->execute(['id' => $menuId]);
            $rows = $items->fetchAll();
            $idMap = [];
            foreach ($rows as $item) $idMap[(int) $item['id']] = (string) $item['id'];
            $menu['items'] = [];
            foreach ($rows as $item) {
                $contentPublicId = null;
                if (!empty($item['content_id'])) {
                    $lookup = $pdo->prepare('SELECT public_id FROM content_items WHERE id=:id');
                    $lookup->execute(['id' => $item['content_id']]);
                    $contentPublicId = $lookup->fetchColumn() ?: null;
                }
                $parent = !empty($item['parent_id']) ? (string) $item['parent_id'] : null;
                $menu['items'][] = ['key' => (string) array_search((int) $item['id'], array_keys($idMap), true), 'parent_key' => $parent === null ? null : (string) array_search((int) $item['parent_id'], array_keys($idMap), true),
                    'title' => $item['title'], 'link_type' => $item['link_type'] ?? 'static', 'url' => $item['url'],
                    'content_public_id' => $contentPublicId, 'target' => $item['target'], 'status' => $item['status'],
                    'sort_order' => (int) $item['sort_order']];
            }
            unset($menu['id']);
            $snapshot['menus'][$slug] = $menu;
        }
    }
    try {
        $settingsColumns = $pdo->query('SHOW COLUMNS FROM site_settings')->fetchAll(PDO::FETCH_COLUMN);
        $safe = ['site_name','site_tagline','language','timezone','contact_email','contact_phone','primary_menu_slug','footer_html','footer_template_key','footer_menu_slug','favicon_media_public_id'];
        $safe = array_values(array_intersect($safe, $settingsColumns));
        if ($safe !== []) {
            $siteRow = $pdo->query('SELECT ' . implode(',', $safe) . ' FROM site_settings WHERE id=1')->fetch() ?: [];
            if (in_array('default_article_category_id', $settingsColumns, true)) {
                $categoryId = $pdo->query('SELECT default_article_category_id FROM site_settings WHERE id=1')->fetchColumn();
                if ($categoryId !== false && $categoryId !== null) {
                    $categoryQuery = $pdo->prepare('SELECT slug FROM content_categories WHERE id=:id');
                    $categoryQuery->execute(['id' => $categoryId]);
                    $siteRow['default_article_category_slug'] = $categoryQuery->fetchColumn() ?: null;
                }
            }
            $snapshot['site'] = ['settings' => $siteRow];
        }
    } catch (Throwable) {}
    $mediaDirs = cms_media_storage_directories();
    $mediaColumns = [];
    try { $mediaColumns = $pdo->query('SHOW COLUMNS FROM media_items')->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable) {}
    $mediaAllowed = ['public_id','stored_name','original_name','mime_type','file_size','width','height','alt_text','content_sha256'];
    $mediaSelected = array_values(array_intersect($mediaAllowed, $mediaColumns));
    if (in_array('public_id', $mediaSelected, true) && in_array('stored_name', $mediaSelected, true)) {
        foreach ($pdo->query('SELECT ' . implode(',', $mediaSelected) . ' FROM media_items ORDER BY public_id')->fetchAll() as $item) {
            $publicId = (string) $item['public_id']; $stored = (string) $item['stored_name'];
            if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $publicId) !== 1
                || $stored === '' || basename($stored) !== $stored || str_contains($stored, '..')) continue;
            $file = $mediaDirs['public_files'] . DIRECTORY_SEPARATOR . $stored;
            if (is_link($file) || !is_file($file) || (int) filesize($file) !== (int) $item['file_size']) continue;
            $hash = hash_file('sha256', $file);
            if (!is_string($hash) || (isset($item['content_sha256']) && is_string($item['content_sha256']) && $item['content_sha256'] !== '' && !hash_equals($item['content_sha256'], $hash))) continue;
            $item['sha256'] = $hash; $item['archive_path'] = 'media/' . $publicId . '.bin';
            $snapshot['media'][$publicId] = $item;
        }
    }
    return $snapshot;
}


function cms_site_sync_collect_dependencies(array &$data, array &$selected): void
{
    $collect = static function (mixed $value, array &$ids) use (&$collect): void {
        if (is_string($value) && preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $value) === 1) $ids[$value] = true;
        elseif (is_array($value)) foreach ($value as $child) $collect($child, $ids);
    };
    $contentIds = [];
    foreach (array_keys($selected) as $entry) {
        [$type, $key] = array_pad(explode(':', $entry, 2), 2, '');
        if ($type === 'content' && isset($data['content'][$key])) $contentIds[$key] = true;
        if ($type === 'menus' && isset($data['menus'][$key])) {
            foreach (($data['menus'][$key]['items'] ?? []) as $menuItem) if (is_string($menuItem['content_public_id'] ?? null)) {
                $contentIds[$menuItem['content_public_id']] = true;
                $selected['content:' . $menuItem['content_public_id']] = true;
            }
        }
        if ($type === 'site' && $key === 'settings') {
            $siteSettings = $data['site']['settings'] ?? [];
            if (is_string($siteSettings['favicon_media_public_id'] ?? null)) {
                $id = $siteSettings['favicon_media_public_id'];
                if (isset($data['media'][$id])) $selected['media:' . $id] = true;
            }
            if (is_string($siteSettings['default_article_category_slug'] ?? null)) {
                $slug = $siteSettings['default_article_category_slug'];
                if (isset($data['categories'][$slug])) $selected['categories:' . $slug] = true;
            }
        }
    }
    foreach (array_keys($contentIds) as $id) {
        if (!isset($data['content'][$id])) continue;
        foreach (($data['content'][$id]['categories'] ?? []) as $slug) if (isset($data['categories'][$slug])) $selected['categories:' . $slug] = true;
        $ids = []; $collect($data['content'][$id]['source_document'] ?? [], $ids);
        foreach (array_keys($ids) as $mediaId) if (isset($data['media'][$mediaId])) $selected['media:' . $mediaId] = true;
    }
}

function cms_site_sync_package_create(PDO $pdo, array $selection = [], bool $allowOverwrite = false): array
{
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('افزونه ZIP در دسترس نیست.');
    if (count($selection) > CMS_SITE_SYNC_MAX_ITEMS) throw new InvalidArgumentException('تعداد موارد انتخاب‌شده بیش از حد مجاز است.');
    $selected = [];
    foreach ($selection as $key) {
        if (!is_string($key) || preg_match('/\A(categories|content|menus|media|site):[A-Za-z0-9._-]{1,190}\z/D', $key) !== 1) throw new InvalidArgumentException('فهرست انتخاب همگام‌سازی معتبر نیست.');
        $selected[$key] = true;
    }
    $snapshot = cms_site_sync_snapshot($pdo);
    if ($selected !== []) {
        cms_site_sync_collect_dependencies($snapshot, $selected);
        foreach (['categories','content','menus','media'] as $type) foreach (array_keys($snapshot[$type]) as $key) if (!isset($selected[$type . ':' . $key])) unset($snapshot[$type][$key]);
        if (!isset($selected['site:settings'])) $snapshot['site'] = [];
    }
    $workspace = cms_site_sync_workspace();
    $path = $workspace['staging'] . DIRECTORY_SEPARATOR . 'snapshot-' . bin2hex(random_bytes(16)) . '.zip';
    $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($json) > CMS_SITE_SYNC_MAX_BODY) throw new RuntimeException('حجم اطلاعات همگام‌سازی بیش از ۵۰ مگابایت است.');
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) throw new RuntimeException('ساخت بسته همگام‌سازی ممکن نیست.');
    try {
        if (!$zip->addFromString('data.json', $json)) throw new RuntimeException('افزودن اطلاعات به بسته ناموفق بود.');
        $dirs = cms_media_storage_directories();
        foreach ($snapshot['media'] as $item) {
            $source = $dirs['public_files'] . DIRECTORY_SEPARATOR . (string)$item['stored_name'];
            if (is_link($source) || !is_file($source) || !$zip->addFile($source, 'media/' . $item['public_id'] . '.bin')) throw new RuntimeException('افزودن رسانه به بسته ناموفق بود.');
        }
        $manifest = ['format'=>'kaveh-site-sync','schema'=>CMS_SITE_SYNC_SCHEMA,'source_site_id'=>$snapshot['site_id'],
            'created_at'=>gmdate(DATE_ATOM),'selection'=>array_keys($selected),'overwrite'=>$allowOverwrite,'data_sha256'=>hash('sha256',$json),
            'counts'=>array_map('count',['categories'=>$snapshot['categories'],'content'=>$snapshot['content'],'menus'=>$snapshot['menus'],'media'=>$snapshot['media'],'site'=>$snapshot['site']])];
        $manifestJson = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (!$zip->addFromString('manifest.json',$manifestJson) || !$zip->close()) throw new RuntimeException('نهایی‌سازی بسته ناموفق بود.');
    } catch (Throwable $e) { $zip->close(); @unlink($path); throw $e; }
    clearstatcache(true,$path);
    if (!is_file($path) || is_link($path) || filesize($path)>CMS_SITE_SYNC_MAX_BODY) { @unlink($path); throw new RuntimeException('حجم ZIP از سقف ۵۰ مگابایت بیشتر است.'); }
    return ['path'=>$path,'size'=>(int)filesize($path),'manifest'=>$manifest];
}

function cms_site_sync_package_inspect(string $path): array
{
    if (!class_exists(ZipArchive::class) || is_link($path) || !is_file($path) || filesize($path)<1 || filesize($path)>CMS_SITE_SYNC_MAX_BODY) throw new InvalidArgumentException('بسته همگام‌سازی معتبر نیست.');
    $zip = new ZipArchive();
    if ($zip->open($path,ZipArchive::RDONLY)!==true) throw new InvalidArgumentException('فایل ZIP قابل خواندن نیست.');
    try {
        if ($zip->numFiles<2 || $zip->numFiles>CMS_SITE_SYNC_MAX_ITEMS+2) throw new InvalidArgumentException('تعداد فایل‌های بسته مجاز نیست.');
        $manifestRaw=$zip->getFromName('manifest.json'); $json=$zip->getFromName('data.json');
        if (!is_string($manifestRaw)||!is_string($json)||strlen($json)>CMS_SITE_SYNC_MAX_BODY) throw new InvalidArgumentException('ساختار بسته ناقص است.');
        $uncompressedTotal = 0;
        $seenEntries = [];
        for ($entryIndex = 0; $entryIndex < $zip->numFiles; $entryIndex++) {
            $entryStat = $zip->statIndex($entryIndex);
            if (!is_array($entryStat) || !is_string($entryStat['name'] ?? null)) throw new InvalidArgumentException('فهرست فایل‌های بسته معتبر نیست.');
            $entryName = $entryStat['name'];
            if (isset($seenEntries[$entryName])) throw new InvalidArgumentException('نام فایل تکراری در بسته وجود دارد.');
            $seenEntries[$entryName] = true;
            if (!in_array($entryName, ['manifest.json','data.json'], true)
                && preg_match('#\\Amedia/[0-9A-HJKMNP-TV-Z]{26}\\.bin\\z#D', $entryName) !== 1) {
                throw new InvalidArgumentException('بسته شامل مسیر یا فایل غیرمجاز است.');
            }
            if ((int) ($entryStat['size'] ?? -1) < 0 || (int) ($entryStat['size'] ?? 0) > 104857600) {
                throw new InvalidArgumentException('حجم فایل داخل بسته مجاز نیست.');
            }
            $uncompressedTotal += (int) $entryStat['size'];
            if ($uncompressedTotal > 157286400) throw new InvalidArgumentException('حجم بازشده بسته بیش از ۱۵۰ مگابایت است.');
        }
        if (!isset($seenEntries['manifest.json'], $seenEntries['data.json'])) {
            throw new InvalidArgumentException('فایل‌های اصلی بسته پیدا نشدند.');
        }
        $manifest=json_decode($manifestRaw,true,16,JSON_THROW_ON_ERROR); $data=json_decode($json,true,64,JSON_THROW_ON_ERROR);
        if (!is_array($manifest)||($manifest['format']??null)!=='kaveh-site-sync'||($manifest['schema']??null)!==CMS_SITE_SYNC_SCHEMA
            ||!is_bool($manifest['overwrite']??null)||!is_array($manifest['selection']??null)||count($manifest['selection'])>CMS_SITE_SYNC_MAX_ITEMS
            ||!is_string($manifest['source_site_id']??null)||!is_array($data)||($data['schema']??null)!==CMS_SITE_SYNC_SCHEMA
            ||!is_string($data['site_id']??null)||!hash_equals((string)($manifest['data_sha256']??''),hash('sha256',$json))) throw new InvalidArgumentException('نسخه یا صحت بسته معتبر نیست.');
        foreach(['categories','content','menus','media','site'] as $type) if(!is_array($data[$type]??null)||count($data[$type])>CMS_SITE_SYNC_MAX_ITEMS) throw new InvalidArgumentException('ساختار داده‌های بسته معتبر نیست.');
        foreach($data['media'] as $id=>$item) {
            if(!is_string($id)||preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D',$id)!==1||!is_array($item)||($item['public_id']??null)!==$id
                ||($item['archive_path']??null)!=='media/'.$id.'.bin'||preg_match('/\A[a-f0-9]{64}\z/D',(string)($item['sha256']??''))!==1) throw new InvalidArgumentException('مشخصات رسانه معتبر نیست.');
            $stat=$zip->statName($item['archive_path']);
            if(!is_array($stat)||(int)($stat['size']??0)!==(int)($item['file_size']??-1)||(int)$stat['size']>104857600) throw new InvalidArgumentException('حجم رسانه معتبر نیست.');
            $bytes=$zip->getFromName($item['archive_path']);
            if(!is_string($bytes)||!hash_equals($item['sha256'],hash('sha256',$bytes))) throw new InvalidArgumentException('صحت فایل رسانه تأیید نشد.');
        }
        return ['manifest'=>$manifest,'data'=>$data,'zip'=>$zip];
    } catch(Throwable $e) { $zip->close(); throw $e; }
}

function cms_site_sync_package_data(string $path): array
{
    $result=cms_site_sync_package_inspect($path); $result['zip']->close(); unset($result['zip']); return $result;
}

function cms_site_sync_remote_request(string $action, string $body = '', ?string $destination = null): string
{
    $config=cms_site_sync_config_read();
    if(!$config['configured']) throw new RuntimeException('اتصال سایت مقابل تنظیم نشده است.');
    if(!function_exists('curl_init')) throw new RuntimeException('افزونه cURL برای اتصال امن در دسترس نیست.');
    if (strlen($body) > CMS_SITE_SYNC_MAX_BODY) throw new InvalidArgumentException('حجم اطلاعات ارسالی بیش از حد مجاز است.');
    $timestamp=(string)time(); $nonce=bin2hex(random_bytes(16));
    $signature=cms_site_sync_signature($config['shared_secret'],$timestamp,$nonce,$body);
    $url=$config['peer_url'].'/api/site-sync.php';
    $scheme=strtolower((string)parse_url($url,PHP_URL_SCHEME));
    $protocols=$scheme==='https'?CURLPROTO_HTTPS:CURLPROTO_HTTP;
    $ch=curl_init($url);
    if($ch===false) throw new RuntimeException('ساخت اتصال سایت مقابل ناموفق بود.');
    $headers=['X-Kaveh-Sync-Time: '.$timestamp,'X-Kaveh-Sync-Nonce: '.$nonce,'X-Kaveh-Sync-Signature: '.$signature,'X-Kaveh-Sync-Action: '.$action,'Content-Type: application/octet-stream'];
    $response='';
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>false,
        CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$response): int {
            if (strlen($response)+strlen($chunk)>CMS_SITE_SYNC_MAX_BODY) return 0;
            $response.=$chunk;
            return strlen($chunk);
        },
        CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>180,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_PROTOCOLS=>$protocols,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXFILESIZE=>CMS_SITE_SYNC_MAX_BODY]);
    $ok=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $error=curl_error($ch); curl_close($ch);
    if($ok!==true||$status<200||$status>=300) throw new RuntimeException('ارتباط با سایت مقابل ناموفق بود (HTTP '.$status.'). '.substr((string)$error,0,180));
    return $response;
}

function cms_site_sync_history_append(string $action,int $items,string $result): void
{
    if(!in_array($action,['scan','send','receive','configure'],true)||!in_array($result,['success','failed'],true)||$items<0||$items>CMS_SITE_SYNC_MAX_ITEMS)return;
    try {
        $workspace=cms_site_sync_workspace(); $path=$workspace['history'].DIRECTORY_SEPARATOR.gmdate('Y-m').'.jsonl';
        if(is_link($path))return;
        $line=json_encode(['at'=>gmdate(DATE_ATOM),'action'=>$action,'items'=>$items,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if(is_string($line))@file_put_contents($path,$line."\n",FILE_APPEND|LOCK_EX);
    } catch(Throwable $exception) {
        error_log('Kaveh site sync history could not be written: '.get_class($exception));
    }
}


function cms_site_sync_table_columns(PDO $pdo, string $table): array
{
    if (preg_match('/\A[a-z_]+\z/D',$table)!==1) return [];
    try { return $pdo->query('SHOW COLUMNS FROM '.$table)->fetchAll(PDO::FETCH_COLUMN); } catch(Throwable) { return []; }
}

function cms_site_sync_insert_row(PDO $pdo, string $table, array $row): void
{
    if ($row===[] || preg_match('/\A[a-z_]+\z/D',$table)!==1) throw new InvalidArgumentException('رکورد همگام‌سازی معتبر نیست.');
    foreach(array_keys($row) as $key) if(preg_match('/\A[a-z_]+\z/D',$key)!==1) throw new InvalidArgumentException('ستون همگام‌سازی معتبر نیست.');
    $keys=array_keys($row);
    $sql='INSERT INTO '.$table.' ('.implode(',', $keys).') VALUES (:'.implode(',:',$keys).')';
    $pdo->prepare($sql)->execute($row);
}

/** Install selected snapshot records using stable public IDs/slugs; no account or credential table is touched. */
function cms_site_sync_package_apply(PDO $pdo, string $path, int $actorId, bool $allowOverwrite = false): array
{
    if($actorId<1 || $pdo->inTransaction()) throw new InvalidArgumentException('کاربر یا وضعیت پایگاه داده معتبر نیست.');
    $inspected=cms_site_sync_package_inspect($path); $data=$inspected['data']; $zip=$inspected['zip'];
    require_once __DIR__.'/content_json.php'; require_once __DIR__.'/media_storage.php';
    $dirs=cms_media_storage_directories(); $createdFiles=[]; $obsoleteMediaFiles=[]; $createdSources=[]; $updatedSources=[];
    $counts=['categories'=>0,'content'=>0,'menus'=>0,'media'=>0,'site'=>0];
    $cols=static fn(string $table):array=>cms_site_sync_table_columns($pdo,$table);
    try {
        $pdo->beginTransaction();
        if(function_exists('cms_authorization_lock_permission') && !cms_authorization_lock_permission($pdo,$actorId,'settings.manage')) throw new RuntimeException('مجوز همگام‌سازی لغو شده است.');
        foreach($data['media'] as $publicId=>$item) {
            $mediaColumns = $cols('media_items');
            $mediaSelect = 'id,stored_name' . (in_array('content_sha256',$mediaColumns,true) ? ',content_sha256' : '');
            $q=$pdo->prepare('SELECT '.$mediaSelect.' FROM media_items WHERE public_id=:id LIMIT 1'); $q->execute(['id'=>$publicId]); $old=$q->fetch();
            $existingMedia = null;
            if(is_array($old)) {
                $oldStored = (string)$old['stored_name'];
                if ($oldStored === '' || basename($oldStored) !== $oldStored || str_contains($oldStored,'..') || str_contains($oldStored,'/') || str_contains($oldStored,'\\')) throw new RuntimeException('مسیر رسانه فعلی در مقصد معتبر نیست.');
                $oldPath = $dirs['public_files'] . DIRECTORY_SEPARATOR . $oldStored;
                if (realpath(dirname($oldPath)) !== realpath($dirs['public_files'])) throw new RuntimeException('مسیر رسانه فعلی از پوشه مجاز خارج شده است.');
                if (is_link($oldPath)) throw new RuntimeException('فایل رسانه فعلی در مقصد امن نیست.');
                $actualHash = is_file($oldPath) ? hash_file('sha256', $oldPath) : false;
                if (is_string($actualHash) && hash_equals($actualHash, (string) $item['sha256'])) continue;
                if (is_file($oldPath) && !$allowOverwrite) throw new RuntimeException('رسانه متفاوت است؛ جایگزینی آن را صریحاً تأیید کنید.');
                $existingMedia = $old;
            }
            $mime=(string)($item['mime_type']??'');
            $ext=match($mime){'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm',default=>throw new InvalidArgumentException('نوع رسانه پشتیبانی نمی‌شود.')};
            $bytes=$zip->getFromName((string)$item['archive_path']);
            $maxBytes = str_starts_with($mime, 'image/') ? CMS_MEDIA_MAX_BYTES : CMS_MEDIA_MAX_VIDEO_BYTES;
            if(!is_string($bytes)||strlen($bytes)!==(int)$item['file_size']||strlen($bytes)>$maxBytes
                ||!hash_equals((string)$item['sha256'],hash('sha256',$bytes))
                ||(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)!==$mime) throw new InvalidArgumentException('فایل رسانه اعتبارسنجی نشد.');
            $originalName = cms_media_original_name($item['original_name'] ?? null);
            if (strlen((string)($item['alt_text'] ?? '')) > CMS_MEDIA_ALT_MAX_BYTES) throw new InvalidArgumentException('متن جایگزین رسانه بیش از حد مجاز است.');
            $stored='s'.strtolower($publicId).'-'.substr(bin2hex(random_bytes(6)),0,12).'.'.$ext;
            $destination=$dirs['public_files'].DIRECTORY_SEPARATOR.$stored;
            if(file_exists($destination)||is_link($destination)) throw new RuntimeException('نام فایل مقصد رسانه از قبل وجود دارد.');
            $createdFiles[]=$destination;
            if(file_put_contents($destination,$bytes,LOCK_EX)!==strlen($bytes)) throw new RuntimeException('ذخیره فایل رسانه در مقصد ناموفق بود.');
            if(PHP_OS_FAMILY!=='Windows') @chmod($destination,0644);
            $row=['public_id'=>$publicId,'stored_name'=>$stored,'original_name'=>$originalName,'mime_type'=>$mime,
                'file_size'=>(int)$item['file_size'],'width'=>$item['width']??null,'height'=>$item['height']??null,
                'alt_text'=>(string)($item['alt_text']??''),'created_by'=>$actorId];
            if(in_array('content_sha256',$cols('media_items'),true))$row['content_sha256']=$item['sha256'];
            if (is_array($existingMedia)) {
                $updates=array_intersect_key($row,array_flip($cols('media_items')));
                unset($updates['public_id'],$updates['created_by']);
                $sets=array_keys($updates);$updates['id']=(int)$existingMedia['id'];
                $pdo->prepare('UPDATE media_items SET '.implode(',',array_map(static fn($key)=>$key.'=:'.$key,$sets)).' WHERE id=:id')->execute($updates);
                $obsoleteMediaFiles[]=$oldPath;
            } else {
                cms_site_sync_insert_row($pdo,'media_items',array_intersect_key($row,array_flip($cols('media_items'))));
            }
            $counts['media']++;
        }
        $categoryIds=[];
        foreach($data['categories'] as $slug=>$category) {
            if(!is_array($category)||!is_string($slug)||preg_match('/\A[a-z0-9][a-z0-9-]{0,189}\z/D',$slug)!==1)throw new InvalidArgumentException('دسته‌بندی بسته معتبر نیست.');
            $q=$pdo->prepare('SELECT id,name,description FROM content_categories WHERE slug=:slug LIMIT 1');$q->execute(['slug'=>$slug]);$old=$q->fetch();
            if(!is_array($old)){
                $pdo->prepare('INSERT INTO content_categories(name,slug,description) VALUES(:name,:slug,:description)')->execute(['name'=>(string)$category['name'],'slug'=>$slug,'description'=>$category['description']??null]);
                $id=(int)$pdo->lastInsertId();$counts['categories']++;
            }else{
                if(!$allowOverwrite && ($old['name']!==($category['name']??'')||$old['description']!==($category['description']??null)))throw new RuntimeException('تعارض دسته‌بندی وجود دارد؛ جایگزینی را تأیید کنید.');
                $id=(int)$old['id'];$pdo->prepare('UPDATE content_categories SET name=:name,description=:description WHERE id=:id')->execute(['name'=>(string)$category['name'],'description'=>$category['description']??null,'id'=>$id]);
            }
            $categoryIds[$slug]=$id;
        }
        $contentIds=[];
        foreach($data['content'] as $publicId=>$item){
            if(!is_array($item)||!cms_content_json_id_is_valid((string)$publicId)||!is_array($item['source_document']??null))throw new InvalidArgumentException('رکورد محتوا در بسته معتبر نیست.');
            $type=(string)($item['content_type']??'');$doc=$item['source_document'];cms_content_json_validate_document($doc,$type,(string)$publicId);
            $q=$pdo->prepare('SELECT * FROM content_items WHERE public_id=:id LIMIT 1');$q->execute(['id'=>$publicId]);$old=$q->fetch();
            if(is_array($old)){
                if($old['content_type']!==$type)throw new RuntimeException('نوع محتوای هم‌شناسه در مقصد متفاوت است.');
                $source=cms_content_json_load($type,(string)$publicId);
                if(!hash_equals((string)$source['hash'],(string)$old['source_hash']))throw new RuntimeException('فایل محتوای مقصد با دیتابیس همگام نیست؛ ابتدا آن را تعمیر کنید.');
                $incomingHash=hash('sha256',json_encode($doc,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
                $metadataDiffers = $source['document']['content'] !== $doc['content'];
                foreach (['slug','title','excerpt','status','published_at','seo_keyword','seo_title','seo_description','robots'] as $field) {
                    if (array_key_exists($field,$item) && (string)($old[$field] ?? '') !== (string)($item[$field] ?? '')) $metadataDiffers = true;
                }
                if($metadataDiffers&&!$allowOverwrite)throw new RuntimeException('تعارض محتوا وجود دارد؛ جایگزینی را صریحاً تأیید کنید.');
                if($source['document']['content']!==$doc['content']){
                    $saved=cms_content_json_save($type,(string)$publicId,$doc['content'],$source['hash']);
                    $updatedSources[]=['type'=>$type,'id'=>(string)$publicId,'content'=>$source['document']['content']];
                }else $saved=['hash'=>$source['hash'],'relative_path'=>$source['relative_path']];
                $dbId=(int)$old['id'];
                $values=['slug'=>(string)$item['slug'],'title'=>(string)$item['title'],'excerpt'=>$item['excerpt']??null,'status'=>(string)$item['status'],
                    'published_at'=>$item['published_at']??null,'seo_keyword'=>$item['seo_keyword']??null,'seo_title'=>$item['seo_title']??null,
                    'seo_description'=>$item['seo_description']??null,'robots'=>$item['robots']??'index,follow','source_hash'=>$saved['hash']];
                $set=array_values(array_intersect(array_keys($values),$cols('content_items')));
                if($set!==[]){$sql='UPDATE content_items SET '.implode(',',array_map(static fn($k)=>$k.'=:'.$k,$set)).' WHERE id=:id';$values['id']=$dbId;$pdo->prepare($sql)->execute(array_intersect_key($values,array_flip(array_merge($set,['id']))));}
            }else{
                $q=$pdo->prepare('SELECT public_id FROM content_items WHERE content_type=:type AND slug=:slug LIMIT 1');$q->execute(['type'=>$type,'slug'=>(string)$item['slug']]);
                if($q->fetchColumn()!==false)throw new RuntimeException('نامک محتوا در مقصد با مورد دیگری تداخل دارد.');
                $saved=cms_content_json_save($type,(string)$publicId,$doc['content'],null);$createdSources[]=['type'=>$type,'id'=>(string)$publicId,'hash'=>$saved['hash']];
                $row=['public_id'=>$publicId,'content_type'=>$type,'slug'=>(string)$item['slug'],'title'=>(string)$item['title'],'excerpt'=>$item['excerpt']??null,
                    'status'=>(string)$item['status'],'published_at'=>$item['published_at']??null,'source_json_path'=>$saved['relative_path'],'source_hash'=>$saved['hash'],
                    'seo_keyword'=>$item['seo_keyword']??null,'seo_title'=>$item['seo_title']??null,'seo_description'=>$item['seo_description']??null,
                    'robots'=>$item['robots']??'index,follow','author_id'=>$actorId];
                cms_site_sync_insert_row($pdo,'content_items',array_intersect_key($row,array_flip($cols('content_items'))));$dbId=(int)$pdo->lastInsertId();
            }
            $contentIds[$publicId]=$dbId;
            if(isset($categoryIds)&&$cols('content_item_categories')!==[]){
                $pdo->prepare('DELETE FROM content_item_categories WHERE content_item_id=:id')->execute(['id'=>$dbId]);
                foreach(($item['categories']??[]) as $categorySlug)if(isset($categoryIds[$categorySlug]))$pdo->prepare('INSERT INTO content_item_categories(content_item_id,category_id) VALUES(:content,:category)')->execute(['content'=>$dbId,'category'=>$categoryIds[$categorySlug]]);
            }
            $counts['content']++;
        }
        foreach($data['menus'] as $slug=>$menu){
            if(!is_array($menu)||!is_string($slug)||preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/D',$slug)!==1)throw new InvalidArgumentException('منوی بسته معتبر نیست.');
            $q=$pdo->prepare('SELECT id FROM site_menus WHERE slug=:slug LIMIT 1');$q->execute(['slug'=>$slug]);$menuId=$q->fetchColumn();
            $fields=['name'=>(string)$menu['name'],'status'=>(string)$menu['status']];
            foreach(['custom_html','template_key','overlay_enabled','sticky_enabled'] as $k)if(array_key_exists($k,$menu))$fields[$k]=$menu[$k];
            if($menuId===false){$fields['slug']=$slug;cms_site_sync_insert_row($pdo,'site_menus',array_intersect_key($fields,array_flip($cols('site_menus'))));$menuId=(int)$pdo->lastInsertId();}
            else{
                if(!$allowOverwrite)throw new RuntimeException('منویی با همین نامک در مقصد وجود دارد؛ جایگزینی آن را تأیید کنید.');
                $set=array_keys($fields);$fields['id']=(int)$menuId;$pdo->prepare('UPDATE site_menus SET '.implode(',',array_map(static fn($k)=>$k.'=:'.$k,$set)).' WHERE id=:id')->execute($fields);
                $pdo->prepare('DELETE FROM site_menu_items WHERE menu_id=:id')->execute(['id'=>$menuId]);
            }
            $pending=is_array($menu['items']??null)?$menu['items']:[];$mapped=[];$rounds=0;
            while($pending!==[]&&$rounds++<=count($pending)){
                $next=[];
                foreach($pending as $entry){
                    $parent=$entry['parent_key']??null;if($parent!==null&&!isset($mapped[(string)$parent])){$next[]=$entry;continue;}
                    $row=['menu_id'=>(int)$menuId,'parent_id'=>$parent===null?null:$mapped[(string)$parent],'title'=>(string)$entry['title'],
                        'link_type'=>(string)($entry['link_type']??'static'),'url'=>(string)$entry['url'],
                        'content_id'=>is_string($entry['content_public_id']??null)?($contentIds[$entry['content_public_id']]??null):null,
                        'target'=>(string)$entry['target'],'status'=>(string)$entry['status'],'sort_order'=>(int)$entry['sort_order']];
                    cms_site_sync_insert_row($pdo,'site_menu_items',array_intersect_key($row,array_flip($cols('site_menu_items'))));
                    $mapped[(string)$entry['key']]=(int)$pdo->lastInsertId();
                }
                $pending=$next;
            }
            if($pending!==[])throw new InvalidArgumentException('ساختار والد و فرزند منو معتبر نیست.');$counts['menus']++;
        }
        if($data['site']!==[]){
            $siteValues = is_array($data['site']['settings'] ?? null) ? $data['site']['settings'] : [];
            if($siteValues!==[] && !$allowOverwrite)throw new RuntimeException('تنظیمات سایت در مقصد متفاوت است؛ جایگزینی را صریحاً تأیید کنید.');
            $safe=['site_name','site_tagline','language','timezone','contact_email','contact_phone','primary_menu_slug','footer_html','footer_template_key','footer_menu_slug','favicon_media_public_id'];
            $values=array_intersect_key($siteValues,array_flip(array_intersect($safe,$cols('site_settings'))));
            if (isset($siteValues['default_article_category_slug']) && in_array('default_article_category_id',$cols('site_settings'),true)) {
                $categoryQuery=$pdo->prepare('SELECT id FROM content_categories WHERE slug=:slug LIMIT 1');
                $categoryQuery->execute(['slug'=>$siteValues['default_article_category_slug']]);
                $values['default_article_category_id']=$categoryQuery->fetchColumn() ?: null;
            }
            if($values!==[]){$set=array_keys($values);$pdo->prepare('UPDATE site_settings SET '.implode(',',array_map(static fn($k)=>$k.'=:'.$k,$set)).' WHERE id=1')->execute($values);$counts['site']=1;}
        }
        $pdo->commit();
        foreach($obsoleteMediaFiles as $oldFile) if(is_file($oldFile)&&!is_link($oldFile)) @unlink($oldFile);
        $zip->close();
        try { cms_site_sync_history_append('receive',array_sum($counts),'success'); } catch(Throwable $historyError) { error_log('Site sync history append failed: '.get_class($historyError)); }
        return ['counts'=>$counts,'total'=>array_sum($counts)];
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        foreach(array_reverse($updatedSources) as $s){try{$now=cms_content_json_load($s['type'],$s['id']);cms_content_json_save($s['type'],$s['id'],$s['content'],$now['hash']);}catch(Throwable $restore){error_log('Kaveh sync source rollback failed: '.get_class($restore));}}
        foreach($createdSources as $s){try{cms_content_json_discard_created($s['type'],$s['id'],$s['hash']);}catch(Throwable $restore){error_log('Kaveh sync source cleanup failed: '.get_class($restore));}}
        foreach($createdFiles as $file)if(is_file($file)&&!is_link($file))@unlink($file);
        $zip->close();
        try { cms_site_sync_history_append('receive',array_sum($counts),'failed'); } catch(Throwable $historyError) { error_log('Site sync history append failed: '.get_class($historyError)); }
        throw $e;
    }
}


function cms_site_sync_package_filter(string $sourcePath, array $selection, bool $allowOverwrite = false, ?string $privateRoot = null): string
{
    $source=cms_site_sync_package_inspect($sourcePath);$data=$source['data'];$zip=$source['zip'];$selected=[];
    foreach($selection as $key){if(!is_string($key)||preg_match('/\A(categories|content|menus|media|site):[A-Za-z0-9._-]{1,190}\z/D',$key)!==1)throw new InvalidArgumentException('انتخاب موارد دریافت معتبر نیست.');$selected[$key]=true;}
    cms_site_sync_collect_dependencies($data, $selected);
    foreach(['categories','content','menus','media'] as $type)foreach(array_keys($data[$type]) as $key)if(!isset($selected[$type.':'.$key]))unset($data[$type][$key]);
    if(!isset($selected['site:settings']))$data['site']=[];
    $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $workspace=cms_site_sync_workspace($privateRoot);$path=$workspace['staging'].DIRECTORY_SEPARATOR.'selected-'.bin2hex(random_bytes(16)).'.zip';
    $out=new ZipArchive();if($out->open($path,ZipArchive::CREATE|ZipArchive::EXCL)!==true){$zip->close();throw new RuntimeException('ساخت بسته انتخابی ناموفق بود.');}
    try{
        $out->addFromString('data.json',$json);
        foreach($data['media'] as $id=>$item){$bytes=$zip->getFromName((string)$item['archive_path']);if(!is_string($bytes)||!$out->addFromString('media/'.$id.'.bin',$bytes))throw new RuntimeException('کپی رسانه انتخابی ناموفق بود.');}
        $manifest=$source['manifest'];$manifest['selection']=array_keys($selected);$manifest['overwrite']=$allowOverwrite;$manifest['data_sha256']=hash('sha256',$json);
        $out->addFromString('manifest.json',json_encode($manifest,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        if(!$out->close())throw new RuntimeException('ثبت بسته انتخابی ناموفق بود.');
    }catch(Throwable $e){$out->close();@unlink($path);$zip->close();throw $e;}
    $zip->close();if(filesize($path)>CMS_SITE_SYNC_MAX_BODY){@unlink($path);throw new RuntimeException('حجم بسته انتخابی بیش از حد مجاز است.');}
    return $path;
}


/** Remove abandoned private staging ZIPs after a bounded retention period. */
function cms_site_sync_stage_cleanup(?int $now = null): int
{
    $workspace = cms_site_sync_workspace();
    $now ??= time();
    $removed = 0;
    foreach (glob($workspace['staging'] . DIRECTORY_SEPARATOR . '*.zip') ?: [] as $path) {
        if (is_link($path) || !is_file($path) || realpath(dirname($path)) !== $workspace['staging']) continue;
        $modified = @filemtime($path);
        if (!is_int($modified) || $modified > $now || ($now - $modified) < 86400) continue;
        if (@unlink($path)) $removed++;
    }
    return $removed;
}
