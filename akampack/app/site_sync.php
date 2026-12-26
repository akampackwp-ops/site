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
    $handle = @fopen($path, 'c+b');
    if ($handle === false || !flock($handle, LOCK_EX)) { if (is_resource($handle)) fclose($handle); return false; }
    try {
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
    $types = ['categories', 'content', 'menus', 'media', 'site'];
    $changes = [];
    foreach ($types as $type) {
        $left = is_array($local[$type] ?? null) ? $local[$type] : [];
        $right = is_array($remote[$type] ?? null) ? $remote[$type] : [];
        foreach (['local' => $left, 'remote' => $right] as $side => $records) {
            foreach ($records as $key => $record) {
                if (!is_string($key) || !is_array($record)) continue;
                $other = $side === 'local' ? $right : $left;
                $hash = hash('sha256', json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $otherHash = isset($other[$key]) && is_array($other[$key])
                    ? hash('sha256', json_encode($other[$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) : null;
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
                $menu['items'][] = ['key' => (string) $item['id'], 'parent_key' => $parent,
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
        $safe = ['site_name','site_tagline','language','timezone','contact_email','contact_phone','primary_menu_slug','footer_html','footer_template_key','footer_menu_slug'];
        $safe = array_values(array_intersect($safe, $settingsColumns));
        if ($safe !== []) $snapshot['site'] = $pdo->query('SELECT ' . implode(',', $safe) . ' FROM site_settings WHERE id=1')->fetch() ?: [];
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


function cms_site_sync_package_create(PDO $pdo, array $selection = []): array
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
            'created_at'=>gmdate(DATE_ATOM),'selection'=>array_keys($selected),'data_sha256'=>hash('sha256',$json),
            'counts'=>array_map('count',['categories'=>$snapshot['categories'],'content'=>$snapshot['content'],'menus'=>$snapshot['menus'],'media'=>$snapshot['media']])];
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
        $manifest=json_decode($manifestRaw,true,16,JSON_THROW_ON_ERROR); $data=json_decode($json,true,64,JSON_THROW_ON_ERROR);
        if (!is_array($manifest)||($manifest['format']??null)!=='kaveh-site-sync'||($manifest['schema']??null)!==CMS_SITE_SYNC_SCHEMA
            ||!is_array($data)||($data['schema']??null)!==CMS_SITE_SYNC_SCHEMA||!hash_equals((string)($manifest['data_sha256']??''),hash('sha256',$json))) throw new InvalidArgumentException('نسخه یا صحت بسته معتبر نیست.');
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
    $timestamp=(string)time(); $nonce=bin2hex(random_bytes(16));
    $signature=cms_site_sync_signature($config['shared_secret'],$timestamp,$nonce,$body);
    $url=$config['peer_url'].'/api/site-sync.php';
    $ch=curl_init($url);
    if($ch===false) throw new RuntimeException('ساخت اتصال سایت مقابل ناموفق بود.');
    $headers=['X-Kaveh-Sync-Time: '.$timestamp,'X-Kaveh-Sync-Nonce: '.$nonce,'X-Kaveh-Sync-Signature: '.$signature,'X-Kaveh-Sync-Action: '.$action,'Content-Type: application/octet-stream'];
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>180,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS | (str_starts_with($url,'http://localhost')||str_starts_with($url,'http://127.0.0.1')?CURLPROTO_HTTP:0),
        CURLOPT_MAXFILESIZE=>CMS_SITE_SYNC_MAX_BODY]);
    $response=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $error=curl_error($ch); curl_close($ch);
    if(!is_string($response)||$status<200||$status>=300) throw new RuntimeException('ارتباط با سایت مقابل ناموفق بود (HTTP '.$status.'). '.substr((string)$error,0,180));
    return $response;
}

function cms_site_sync_history_append(string $action,int $items,string $result): void
{
    if(!in_array($action,['scan','send','receive','configure'],true)||!in_array($result,['success','failed'],true)||$items<0||$items>CMS_SITE_SYNC_MAX_ITEMS)return;
    $workspace=cms_site_sync_workspace(); $path=$workspace['history'].DIRECTORY_SEPARATOR.gmdate('Y-m').'.jsonl';
    if(is_link($path))return;
    $line=json_encode(['at'=>gmdate(DATE_ATOM),'action'=>$action,'items'=>$items,'result'=>$result],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if(is_string($line))@file_put_contents($path,$line."\n",FILE_APPEND|LOCK_EX);
}
